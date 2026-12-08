<?php

declare(strict_types=1);

namespace JDecool\ScalewayRuntime;

/**
 * Deploys the code of the Application to a Scaleway function through the scw CLI, creating the function when it does
 * not exist, and leaves its Function Configuration to Terraform or the console.
 * See docs/adr/0012-deploy-code-with-scw-leaving-the-configuration-to-terraform.md.
 */
final readonly class Deployer
{
    public const string USAGE = <<<'TXT'
        Usage: scaleway-deploy --function=<name> --runtime=<runtime> [--namespace=<namespace>] [--region=<region>] [--check=/<path>]

        Options:
          --function=<name>         Scaleway function to deploy, created when it does not exist
          --runtime=<runtime>       Function Runtime of the function: php84 or php85
          --namespace=<namespace>   Name of an existing namespace, to narrow the lookup and to create the function in
          --region=<region>         Region of the function (default: scw's default region)
          --check=/<path>           Path to run a Deployment Check on once the function is ready
          -h, --help                Print this help

        Only the code is deployed: environment variables, secrets, CRON triggers and the rest of the function's
        configuration stay with Terraform or the console.
        A private function is checked with the SCALEWAY_FUNCTION_AUTH_TOKEN environment variable as X-Auth-Token.
        TXT;

    public const string HANDLER = 'handler.handle';

    private string $function;
    private string $runtime;
    private ?string $namespace;
    private ?string $region;
    private ?string $checkPath;

    /**
     * @param list<string>                $arguments    the command line arguments, without the script name
     * @param string                      $appDir       the application to package
     * @param \Closure(string $url): bool $check        runs a Deployment Check on that URL
     * @param resource                    $stdout
     * @param resource                    $stderr
     * @param float                       $interval     seconds between two status polls
     * @param float                       $readyTimeout seconds a deployment has to become ready
     *
     * @throws \InvalidArgumentException on a usage error
     */
    public function __construct(
        array $arguments,
        private string $appDir,
        private \Closure $check,
        private mixed $stdout,
        private mixed $stderr,
        private float $interval = 2,
        private float $readyTimeout = 300,
    ) {
        $options = [];
        foreach ($arguments as $argument) {
            if (1 !== preg_match('/^--(function|runtime|namespace|region|check)=(.*)$/s', $argument, $match)) {
                throw new \InvalidArgumentException(str_starts_with($argument, '-') ? \sprintf('Unknown option "%s".', $argument) : \sprintf('Unexpected argument "%s".', $argument));
            }
            if (isset($options[$match[1]])) {
                throw new \InvalidArgumentException(\sprintf('--%s is given twice.', $match[1]));
            }
            if ('' === $match[2]) {
                throw new \InvalidArgumentException(\sprintf('--%s needs a value.', $match[1]));
            }
            $options[$match[1]] = $match[2];
        }
        $this->function = $options['function'] ?? throw new \InvalidArgumentException('--function is required.');
        $this->runtime = $options['runtime'] ?? throw new \InvalidArgumentException('--runtime is required.');
        FunctionRuntimeCatalogue::forApplication($this->appDir)->get($this->runtime);
        $this->namespace = $options['namespace'] ?? null;
        $this->region = $options['region'] ?? null;
        $this->checkPath = $options['check'] ?? null;
        if (null !== $this->checkPath && !str_starts_with($this->checkPath, '/')) {
            throw new \InvalidArgumentException(\sprintf('The path "%s" of --check must start with "/".', $this->checkPath));
        }
    }

    /**
     * Writes one progress line per step to stderr, the success line to stdout, and every failure to stderr.
     */
    public function run(): bool
    {
        $scw = new ScalewayCli($this->region, $this->interval);
        $directory = sys_get_temp_dir().'/scaleway-deploy-'.bin2hex(random_bytes(4));

        try {
            $namespaces = $scw->namespaces();
            $namespaceId = null === $this->namespace ? null : $this->namespaceId($namespaces, $scw);
            $function = $scw->find($this->function, $this->namespace, $namespaces, 'narrow the lookup with --namespace or --region');
            if (null === $function) {
                $this->progress(\sprintf('No function named "%s"%s: creating it in %s.', $this->function, $scw->where($this->namespace), null !== $this->namespace ? 'that namespace' : 'the namespace scw names after it'));
            } else {
                $runtime = ScalewayCli::field($function, 'runtime');
                if ($this->runtime !== $runtime) {
                    throw new \RuntimeException(\sprintf('The function "%s" runs on %s, not %s: nothing was deployed. Changing its runtime is a configuration change, which can delete its CRON triggers: make it with Terraform or the console.', $this->function, $runtime, $this->runtime));
                }
                // Deploying without the namespace of the function found would create another function in a namespace named after it.
                $namespaceId = ScalewayCli::field($function, 'namespace_id');
                $this->progress(\sprintf('Found the function "%s" in the namespace "%s" (%s).', $this->function, $namespaces[$namespaceId] ?? $namespaceId, ScalewayCli::field($function, 'region')));
            }

            $this->progress(\sprintf('Packaging the Application for %s.', $this->runtime));
            mkdir($directory);
            $zip = $directory.'/function.zip';
            try {
                new Packager($this->appDir, $this->stderr)->package($zip, $this->runtime);
            } catch (\RuntimeException $e) {
                throw new \RuntimeException('Packaging failed: '.$e->getMessage(), 0, $e);
            }

            if (null !== $function && self::HANDLER !== ScalewayCli::field($function, 'handler')) {
                $this->progress(\sprintf('Setting the handler to %s, applied by the deployment.', self::HANDLER));
                $scw->run(['function', 'function', 'update', ScalewayCli::field($function, 'id'), 'handler='.self::HANDLER, 'redeploy=false', 'region='.ScalewayCli::field($function, 'region')]);
            }

            $this->progress('Deploying the zip with "scw function deploy".');
            $deployed = $scw->run(['function', 'deploy', 'name='.$this->function, 'runtime='.$this->runtime, 'zip-file='.$zip, ...(null !== $namespaceId ? ['namespace-id='.$namespaceId] : []), ...$scw->region()]);
            if ('' === ScalewayCli::field($deployed, 'id')) {
                throw new \RuntimeException("\"scw function deploy\" did not answer the deployed function:\n".json_encode($deployed));
            }

            $this->progress('Waiting for the function to be ready.');
            $deployed = $scw->waitUntilReady($deployed, microtime(true) + $this->readyTimeout, $this->readyTimeout);
            if (null === $function && self::HANDLER !== ScalewayCli::field($deployed, 'handler')) {
                $this->progress(\sprintf('Setting the handler to %s, and waiting for the function to be ready again.', self::HANDLER));
                $deployed = $scw->run(['function', 'function', 'update', ScalewayCli::field($deployed, 'id'), 'handler='.self::HANDLER, 'region='.ScalewayCli::field($deployed, 'region')]);
                $deployed = $scw->waitUntilReady($deployed, microtime(true) + $this->readyTimeout, $this->readyTimeout);
            }
            $url = 'https://'.ScalewayCli::field($deployed, 'domain_name');
            if (null === $function) {
                $this->progress('The function was created without environment variables nor secrets: set APP_SECRET and SCALEWAY_HOST before production, and SCALEWAY_CRON_SECRET for Command Invocations (see docs/configuration.md).');
            }

            if (null !== $this->checkPath) {
                $this->progress(\sprintf('Checking %s%s.', $url, $this->checkPath));
                if (!($this->check)($url.$this->checkPath)) {
                    return false;
                }
            }
        } catch (\RuntimeException $e) {
            fwrite($this->stderr, $e->getMessage().\PHP_EOL);

            return false;
        } finally {
            if (is_file($directory.'/function.zip')) {
                unlink($directory.'/function.zip');
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }

        fwrite($this->stdout, \sprintf('Deployed %s (%s) to %s', $this->function, $this->runtime, $url).\PHP_EOL);

        return true;
    }

    /**
     * @param array<string, string> $namespaces
     */
    private function namespaceId(array $namespaces, ScalewayCli $scw): string
    {
        $ids = array_keys($namespaces, $this->namespace, true);
        if ([] === $ids) {
            throw new \RuntimeException(\sprintf('No namespace named "%s"%s: create it with Terraform or the console, or leave --namespace out.', $this->namespace, $scw->where(null)));
        }
        if (\count($ids) > 1) {
            throw new \RuntimeException(\sprintf('%d namespaces are named "%s"%s: narrow the lookup with --region.', \count($ids), $this->namespace, $scw->where(null)));
        }

        return (string) $ids[0];
    }

    private function progress(string $line): void
    {
        fwrite($this->stderr, $line.\PHP_EOL);
    }
}
