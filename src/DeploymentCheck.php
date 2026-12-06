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
        $region = null !== $this->region ? ['region='.$this->region] : [];
        $namespaces = [];
        foreach (array_filter($this->scw(['function', 'namespace', 'list', ...$region]), \is_array(...)) as $namespace) {
            $namespaces[self::string($namespace, 'id')] = self::string($namespace, 'name');
        }
        // Scaleway's name filter is exact today, but nothing documents it: another name must never be checked.
        $candidates = array_values(array_filter(
            array_filter($this->scw(['function', 'function', 'list', 'name='.$name, ...$region]), \is_array(...)),
            fn (array $function): bool => $name === self::string($function, 'name')
                && (null === $this->namespace || $this->namespace === ($namespaces[self::string($function, 'namespace_id')] ?? null)),
        ));

        $where = (null !== $this->namespace ? \sprintf(' in the namespace "%s"', $this->namespace) : '').(null !== $this->region ? \sprintf(' in %s', $this->region) : '');
        if ([] === $candidates) {
            throw new \RuntimeException(\sprintf('No function named "%s"%s.', $name, $where));
        }
        if (\count($candidates) > 1) {
            $lines = array_map(static fn (array $function): string => \sprintf(
                '  %s  namespace %s  %s  %s',
                self::string($function, 'name'),
                $namespaces[self::string($function, 'namespace_id')] ?? self::string($function, 'namespace_id'),
                self::string($function, 'region'),
                self::string($function, 'domain_name'),
            ), $candidates);

            throw new \RuntimeException(\sprintf("%d functions are named \"%s\"%s: narrow the lookup with --namespace or --region, or pass the URL.\n%s", \count($candidates), $name, $where, implode("\n", $lines)));
        }

        $function = $candidates[0];
        while (true) {
            $status = self::string($function, 'status');
            if ('ready' === $status) {
                return self::string($function, 'domain_name');
            }
            if ('error' === $status) {
                throw new \RuntimeException(\sprintf('The function "%s" is in error: %s', $name, self::string($function, 'error_message')));
            }
            if (microtime(true) + $this->interval >= $deadline) {
                throw new \RuntimeException(\sprintf('The function "%s" was not ready within %ss (last status "%s").', $name, $this->timeout, $status));
            }
            usleep((int) ($this->interval * 1_000_000));
            $function = $this->scw(['function', 'function', 'get', self::string($function, 'id'), 'region='.self::string($function, 'region')]);
        }
    }

    /**
     * @param list<string> $arguments
     *
     * @return array<mixed> the decoded JSON output
     */
    private function scw(array $arguments): array
    {
        if (null === self::executable('scw')) {
            throw new \RuntimeException('The scw CLI is not in the PATH: install it (https://github.com/scaleway/scaleway-cli), or pass a full URL.');
        }
        $command = ['scw', ...$arguments, '-o', 'json'];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!\is_resource($process)) {
            throw new \RuntimeException('Could not run scw.');
        }
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        if (0 !== proc_close($process)) {
            throw new \RuntimeException(\sprintf("\"%s\" failed:\n%s", implode(' ', \array_slice($command, 0, -2)), trim($errors.\PHP_EOL.$output)));
        }
        $decoded = json_decode($output, true);
        if (!\is_array($decoded)) {
            throw new \RuntimeException(\sprintf("\"%s\" did not answer JSON:\n%s", implode(' ', \array_slice($command, 0, -2)), $output));
        }

        return $decoded;
    }

    private static function executable(string $name): ?string
    {
        foreach (explode(\PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            if ('' !== $directory && is_file($directory.'/'.$name) && is_executable($directory.'/'.$name)) {
                return $directory.'/'.$name;
            }
        }

        return null;
    }

    private static function origin(string $url): string
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');

        return $scheme.'://'.strtolower($parts['host'] ?? '').':'.($parts['port'] ?? ('https' === $scheme ? 443 : 80));
    }

    /**
     * @param array<mixed> $data
     */
    private static function string(array $data, string $key): string
    {
        return \is_scalar($data[$key] ?? null) ? (string) $data[$key] : '';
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
