<?php

declare(strict_types=1);

namespace JDecool\ScalewayRuntime;

/**
 * Runs a Deployment Check: Scaleway reports a deployment whose "composer install" failed as ready, and only calling a
 * route of the function shows that it cannot serve.
 * See docs/adr/0011-check-deployments-over-http-waiting-for-ready.md.
 */
final readonly class DeploymentCheck
{
    public const string USAGE = <<<'TXT'
        Usage: scaleway-check [options] https://<domain>/<path>
               scaleway-check [options] --function=<name> [--namespace=<namespace>] [--region=<region>] /<path>

        Options:
          --function=<name>             Scaleway function whose domain is resolved through the scw CLI
          --namespace=<namespace>       Name of the function's namespace, to narrow the lookup
          --region=<region>             Region of the function (default: scw's default region)
          --status=<code>               HTTP status that counts as a success (default: 200)
          --method=<method>             HTTP method, sent without body (default: GET)
          --timeout=<seconds>           Overall budget, waiting for "ready" included (default: 60)
          --interval=<seconds>          Delay between two attempts or status polls (default: 2)
          --request-timeout=<seconds>   Maximum duration of one HTTP attempt (default: 10)
          -h, --help                    Print this help

        A private function is called with the SCALEWAY_FUNCTION_AUTH_TOKEN environment variable as X-Auth-Token.
        TXT;

    private const int MAX_REDIRECTS = 10;
    private const int BODY_LIMIT = 2048;

    private string $target;
    private ?string $function;
    private ?string $namespace;
    private ?string $region;
    private int $status;
    private string $method;
    private float $timeout;
    private float $interval;
    private float $requestTimeout;

    /**
     * @param list<string> $arguments the command line arguments, without the script name
     * @param resource     $stdout
     * @param resource     $stderr
     *
     * @throws \InvalidArgumentException on a usage error
     */
    public function __construct(
        array $arguments,
        private ?string $authToken,
        private mixed $stdout,
        private mixed $stderr,
    ) {
        $options = [];
        $positional = [];
        foreach ($arguments as $argument) {
            if (1 === preg_match('/^--(function|namespace|region|status|method|timeout|interval|request-timeout)=(.*)$/s', $argument, $match)) {
                if (isset($options[$match[1]])) {
                    throw new \InvalidArgumentException(\sprintf('--%s is given twice.', $match[1]));
                }
                $options[$match[1]] = $match[2];
            } elseif (str_starts_with($argument, '-')) {
                throw new \InvalidArgumentException(\sprintf('Unknown option "%s".', $argument));
            } else {
                $positional[] = $argument;
            }
        }
        if (1 !== \count($positional)) {
            throw new \InvalidArgumentException('Give exactly one URL or path to check.');
        }
        $this->target = $positional[0];
        $this->function = self::nonEmpty($options, 'function');
        $this->namespace = self::nonEmpty($options, 'namespace');
        $this->region = self::nonEmpty($options, 'region');

        if (1 === preg_match('{^https?://}i', $this->target)) {
            if (null !== $this->function || null !== $this->namespace || null !== $this->region) {
                throw new \InvalidArgumentException('--function, --namespace and --region apply to a path, not to a full URL.');
            }
        } else {
            if (null === $this->function) {
                throw new \InvalidArgumentException(\sprintf('"%s" is not a full URL: pass one, or a path with --function.', $this->target));
            }
            if (!str_starts_with($this->target, '/')) {
                throw new \InvalidArgumentException(\sprintf('The path "%s" must start with "/".', $this->target));
            }
        }

        $status = $options['status'] ?? '200';
        if (1 !== preg_match('/^[1-5]\d\d$/D', $status)) {
            throw new \InvalidArgumentException(\sprintf('--status must be an HTTP status code, "%s" given.', $status));
        }
        $this->status = (int) $status;
        $this->method = $options['method'] ?? 'GET';
        // RFC 9110 token.
        if (1 !== preg_match("/^[!#$%&'*+.^_`|~0-9A-Za-z-]+$/D", $this->method)) {
            throw new \InvalidArgumentException(\sprintf('--method must be an HTTP method, "%s" given.', $this->method));
        }
        $this->timeout = self::seconds($options, 'timeout', '60');
        $this->interval = self::seconds($options, 'interval', '2');
        $this->requestTimeout = self::seconds($options, 'request-timeout', '10');
    }

    /**
     * Writes the success line to stdout, and every failure to stderr.
     */
    public function run(): bool
    {
        if (!\function_exists('curl_init')) {
            return $this->fail('The curl PHP extension is required: install or enable ext-curl.');
        }
        $deadline = microtime(true) + $this->timeout;

        try {
            $url = null === $this->function ? $this->target : 'https://'.$this->resolve($this->function, $deadline).$this->target;
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage());
        }

        $attempts = 0;
        while (true) {
            ++$attempts;
            [$status, $body, $error] = $this->attempt($url, $deadline);
            if ($this->status === $status) {
                fwrite($this->stdout, \sprintf('%d from %s after %d %s', $status, $url, $attempts, 1 === $attempts ? 'attempt' : 'attempts').\PHP_EOL);

                return true;
            }
            if (microtime(true) + $this->interval >= $deadline) {
                break;
            }
            usleep((int) ($this->interval * 1_000_000));
        }

        $last = null !== $error ? $error : \sprintf('status %d instead of %d', $status, $this->status);
        $message = \sprintf('Deployment check of %s failed after %d %s: %s.', $url, $attempts, 1 === $attempts ? 'attempt' : 'attempts', $last);
        if (null === $error && '' !== $body) {
            $message .= \PHP_EOL.'Body'.(\strlen($body) > self::BODY_LIMIT ? ' (first 2 KiB)' : '').':'.\PHP_EOL.substr($body, 0, self::BODY_LIMIT);
        }

        return $this->fail($message);
    }

    /**
     * @return array{int, string, ?string} the final status, its body, and the error that prevented any status
     */
    private function attempt(string $url, float $deadline): array
    {
        $origin = self::origin($url);
        $method = $this->method;
        for ($redirects = 0;; ++$redirects) {
            $curl = curl_init($url);
            $headers = [];
            // Sent only to the first origin: a redirection elsewhere must not receive the credential.
            if (null !== $this->authToken && self::origin($url) === $origin) {
                $headers[] = 'X-Auth-Token: '.$this->authToken;
            }
            curl_setopt_array($curl, [
                \CURLOPT_CUSTOMREQUEST => $method,
                \CURLOPT_NOBODY => 'HEAD' === $method,
                \CURLOPT_HTTPHEADER => $headers,
                \CURLOPT_RETURNTRANSFER => true,
                \CURLOPT_FOLLOWLOCATION => false,
                \CURLOPT_SSL_VERIFYPEER => true,
                \CURLOPT_SSL_VERIFYHOST => 2,
                \CURLOPT_PROTOCOLS => \CURLPROTO_HTTP | \CURLPROTO_HTTPS,
                \CURLOPT_USERAGENT => 'scaleway-check',
                \CURLOPT_TIMEOUT_MS => max(1, (int) (min($this->requestTimeout, $deadline - microtime(true)) * 1000)),
            ]);
            $body = curl_exec($curl);
            if (!\is_string($body)) {
                return [0, '', curl_error($curl)];
            }
            $status = curl_getinfo($curl, \CURLINFO_RESPONSE_CODE);
            $location = curl_getinfo($curl, \CURLINFO_REDIRECT_URL);
            if (!\is_string($location) || '' === $location || $status < 300 || $status >= 400) {
                return [$status, $body, null];
            }
            if (self::MAX_REDIRECTS === $redirects) {
                return [$status, $body, \sprintf('more than %d redirections', self::MAX_REDIRECTS)];
            }
            $url = $location;
            if (303 === $status) {
                $method = 'GET';
            }
        }
    }

    /**
     * Finds the function by its exact name, then waits for it to be ready, so that the previous version of a function
     * being deployed is not the one checked.
     *
     * @return string the function's domain
     */
    private function resolve(string $name, float $deadline): string
    {
        $scw = new ScalewayCli($this->region, $this->interval);
        $function = $scw->find($name, $this->namespace, $scw->namespaces(), 'narrow the lookup with --namespace or --region, or pass the URL')
            ?? throw new \RuntimeException(\sprintf('No function named "%s"%s.', $name, $scw->where($this->namespace)));

        return ScalewayCli::field($scw->waitUntilReady($function, $deadline, $this->timeout), 'domain_name');
    }

    private static function origin(string $url): string
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');

        return $scheme.'://'.strtolower($parts['host'] ?? '').':'.($parts['port'] ?? ('https' === $scheme ? 443 : 80));
    }

    /**
     * @param array<string, string> $options
     */
    private static function nonEmpty(array $options, string $name): ?string
    {
        if (!isset($options[$name])) {
            return null;
        }
        if ('' === $options[$name]) {
            throw new \InvalidArgumentException(\sprintf('--%s needs a value.', $name));
        }

        return $options[$name];
    }

    /**
     * @param array<string, string> $options
     */
    private static function seconds(array $options, string $name, string $default): float
    {
        $value = $options[$name] ?? $default;
        if (1 !== preg_match('/^\d+(\.\d+)?$/D', $value) || (float) $value <= 0) {
            throw new \InvalidArgumentException(\sprintf('--%s must be a positive number of seconds, "%s" given.', $name, $value));
        }

        return (float) $value;
    }

    private function fail(string $message): bool
    {
        fwrite($this->stderr, $message.\PHP_EOL);

        return false;
    }
}
