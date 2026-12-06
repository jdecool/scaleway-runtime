<?php

declare(strict_types=1);

namespace JDecool\ScalewayRuntime;

/**
 * Finds and follows Scaleway functions through the scw CLI, which already resolves the credentials, profiles and
 * regions the Scaleway API would need (see docs/adr/0011-check-deployments-over-http-waiting-for-ready.md).
 */
final readonly class ScalewayCli
{
    /**
     * @param ?string $region   passed to the scw calls that are not about a known function, null for scw's default
     * @param float   $interval seconds between two status polls
     */
    public function __construct(
        private ?string $region,
        private float $interval,
    ) {
    }

    /**
     * @return array<string, string> the names of the namespaces, by id
     */
    public function namespaces(): array
    {
        $namespaces = [];
        foreach (array_filter($this->run(['function', 'namespace', 'list', ...$this->region()]), \is_array(...)) as $namespace) {
            $namespaces[self::field($namespace, 'id')] = self::field($namespace, 'name');
        }

        return $namespaces;
    }

    /**
     * @param ?string               $namespace  the name of the namespace to look in, null for any
     * @param array<string, string> $namespaces as namespaces() answers them
     * @param string                $narrowing  how the user can narrow an ambiguous lookup
     *
     * @return ?array<mixed> the function, null when none has that name
     */
    public function find(string $name, ?string $namespace, array $namespaces, string $narrowing): ?array
    {
        // Scaleway's name filter is exact today, but nothing documents it: another function must never be picked.
        $candidates = array_values(array_filter(
            array_filter($this->run(['function', 'function', 'list', 'name='.$name, ...$this->region()]), \is_array(...)),
            static fn (array $function): bool => $name === self::field($function, 'name')
                && (null === $namespace || $namespace === ($namespaces[self::field($function, 'namespace_id')] ?? null)),
        ));
        if (\count($candidates) > 1) {
            $lines = array_map(static fn (array $function): string => \sprintf(
                '  %s  namespace %s  %s  %s',
                self::field($function, 'name'),
                $namespaces[self::field($function, 'namespace_id')] ?? self::field($function, 'namespace_id'),
                self::field($function, 'region'),
                self::field($function, 'domain_name'),
            ), $candidates);

            throw new \RuntimeException(\sprintf("%d functions are named \"%s\"%s: %s.\n%s", \count($candidates), $name, $this->where($namespace), $narrowing, implode("\n", $lines)));
        }

        return $candidates[0] ?? null;
    }

    /**
     * Polls the function until it is ready, failing at once when it is in error.
     *
     * @param array<mixed> $function as scw last answered it
     * @param float        $deadline microtime(true) after which to give up
     * @param float        $budget   the seconds the deadline gives, for the error message
     *
     * @return array<mixed> the ready function
     */
    public function waitUntilReady(array $function, float $deadline, float $budget): array
    {
        $name = self::field($function, 'name');
        while (true) {
            $status = self::field($function, 'status');
            if ('ready' === $status) {
                return $function;
            }
            if ('error' === $status) {
                throw new \RuntimeException(\sprintf('The function "%s" is in error: %s', $name, self::field($function, 'error_message')));
            }
            if (microtime(true) + $this->interval >= $deadline) {
                $error = self::field($function, 'error_message');

                throw new \RuntimeException(\sprintf('The function "%s" was not ready within %ss (last status "%s")%s.', $name, $budget, $status, '' !== $error ? ': '.$error : ''));
            }
            usleep((int) ($this->interval * 1_000_000));
            $function = $this->run(['function', 'function', 'get', self::field($function, 'id'), 'region='.self::field($function, 'region')]);
        }
    }

    /**
     * @param list<string> $arguments
     *
     * @return array<mixed> the decoded JSON output
     */
    public function run(array $arguments): array
    {
        if (null === self::executable('scw')) {
            throw new \RuntimeException('The scw CLI is not in the PATH: install it (https://github.com/scaleway/scaleway-cli).');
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
        // "scw function deploy" writes its workflow steps on stdout before the JSON, even with "-o json".
        $lines = preg_split('/\R/', trim($output)) ?: [];
        $decoded = json_decode($output, true) ?? json_decode((string) end($lines), true);
        if (!\is_array($decoded)) {
            throw new \RuntimeException(\sprintf("\"%s\" did not answer JSON:\n%s", implode(' ', \array_slice($command, 0, -2)), $output));
        }

        return $decoded;
    }

    /**
     * @return list<string> the region argument of the scw calls, empty for scw's default
     */
    public function region(): array
    {
        return null !== $this->region ? ['region='.$this->region] : [];
    }

    /**
     * @return string where a lookup looked, for the error messages
     */
    public function where(?string $namespace): string
    {
        return (null !== $namespace ? \sprintf(' in the namespace "%s"', $namespace) : '').(null !== $this->region ? \sprintf(' in %s', $this->region) : '');
    }

    /**
     * @param array<mixed> $data
     */
    public static function field(array $data, string $key): string
    {
        return \is_scalar($data[$key] ?? null) ? (string) $data[$key] : '';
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
}
