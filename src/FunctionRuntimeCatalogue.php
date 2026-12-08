<?php

declare(strict_types=1);

namespace JDecool\ScalewayRuntime;

use Composer\Semver\VersionParser;

/**
 * The PHP version and the extensions measured on each supported Function Runtime, named and versioned as Composer sees
 * them there, generated from the probe's output (see docs/probe-results.md#function-runtime-catalogue), and published
 * as JSON for applications to download (see docs/adr/0013-publish-the-catalogue-for-download-into-the-application.md).
 *
 * @phpstan-type FunctionRuntime array{measuredAt: string, php: string, extensions: array<string, string>}
 */
final readonly class FunctionRuntimeCatalogue
{
    public const string FILE = __DIR__.'/../resources/function-runtimes.php';

    public const string URL = 'https://jdecool.github.io/scaleway-runtime/function-runtimes.json';

    // At the root of the application, committed with it so that the check stays reproducible.
    public const string APPLICATION_FILE = 'function-runtimes.json';

    public const string SHIPPED = 'shipped with jdecool/scaleway-runtime';

    // Part of the public contract of the published JSON: bump it on any change older packages could misread.
    public const int SCHEMA_VERSION = 1;

    /**
     * @param array<string, FunctionRuntime> $functionRuntimes by name, as "php84"
     * @param array<string, string>          $sources          where each measurement comes from, by name, when not shipped with the package
     */
    public function __construct(
        public array $functionRuntimes,
        private array $sources = [],
    ) {
    }

    public static function load(): self
    {
        /** @var array<string, FunctionRuntime> $functionRuntimes */
        $functionRuntimes = require self::FILE;

        return new self($functionRuntimes);
    }

    /**
     * The most recent measurement of each Function Runtime, between the shipped catalogue and the one the application
     * downloaded: an old download must not hide a fresher measurement that a later version of the package ships.
     */
    public static function forApplication(string $appDir): self
    {
        $catalogue = self::load();
        $file = $appDir.'/'.self::APPLICATION_FILE;
        if (!is_file($file)) {
            return $catalogue;
        }

        $functionRuntimes = $catalogue->functionRuntimes;
        $sources = [];
        foreach (self::fromJson((string) file_get_contents($file), self::APPLICATION_FILE)->functionRuntimes as $name => $functionRuntime) {
            // Validated dates in UTC compare as strings.
            if ($functionRuntime['measuredAt'] > ($functionRuntimes[$name]['measuredAt'] ?? '')) {
                $functionRuntimes[$name] = $functionRuntime;
                $sources[$name] = self::APPLICATION_FILE;
            }
        }
        ksort($functionRuntimes);

        return new self($functionRuntimes, $sources);
    }

    /**
     * Downloads the published catalogue into the application, written only once validated, so that a failure leaves
     * the previous file as it was.
     */
    public static function download(string $appDir, string $url = self::URL): self
    {
        set_error_handler(static function (int $level, string $message) use (&$error): bool {
            $error = $message;

            return true;
        });
        try {
            $json = file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 30]]));
        } finally {
            restore_error_handler();
        }
        if (false === $json) {
            throw new \RuntimeException(\sprintf('Cannot download the Function Runtime Catalogue from %s: %s', $url, \is_string($error) ? trim($error) : 'unknown error'));
        }
        $catalogue = self::fromJson($json, $url);

        $file = $appDir.'/'.self::APPLICATION_FILE;
        $temporary = $file.'.'.bin2hex(random_bytes(4));
        if (false === file_put_contents($temporary, $catalogue->toJson()) || !rename($temporary, $file)) {
            @unlink($temporary);

            throw new \RuntimeException(\sprintf('Cannot write "%s".', $file));
        }

        return $catalogue;
    }

    /**
     * Reads a published catalogue, refusing anything but the exact shape, types and versions the check relies on.
     */
    public static function fromJson(string $json, string $source): self
    {
        $invalid = static fn (string $reason): \UnexpectedValueException => new \UnexpectedValueException(\sprintf('The Function Runtime Catalogue of %s is invalid: %s', $source, $reason));
        try {
            $data = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw $invalid('not JSON, '.$e->getMessage().'.');
        }
        if (!\is_array($data) || ([] !== $data && array_is_list($data))) {
            throw $invalid('not a JSON object.');
        }
        if (\is_int($data['schemaVersion'] ?? null) && self::SCHEMA_VERSION !== $data['schemaVersion']) {
            throw new \UnexpectedValueException(\sprintf('The Function Runtime Catalogue of %s has schema version %d, unknown to this version of jdecool/scaleway-runtime: update it with "composer update jdecool/scaleway-runtime".', $source, $data['schemaVersion']));
        }
        if (['schemaVersion', 'functionRuntimes'] !== array_keys($data) || !\is_int($data['schemaVersion']) || !\is_array($data['functionRuntimes']) || [] === $data['functionRuntimes']) {
            throw $invalid(\sprintf('it must hold exactly "schemaVersion" %d and a non-empty "functionRuntimes" object.', self::SCHEMA_VERSION));
        }

        $parser = new VersionParser();
        $isVersion = static function (string $version) use ($parser): bool {
            try {
                return '' !== $parser->normalize($version);
            } catch (\UnexpectedValueException) {
                return false;
            }
        };
        $functionRuntimes = [];
        foreach ($data['functionRuntimes'] as $name => $functionRuntime) {
            if (!\is_string($name) || 1 !== preg_match('/^php\d+$/D', $name)) {
                throw $invalid(\sprintf('"%s" is not a Function Runtime name, as "php84".', $name));
            }
            if (!\is_array($functionRuntime) || ['measuredAt', 'php', 'extensions'] !== array_keys($functionRuntime)) {
                throw $invalid(\sprintf('%s must hold exactly "measuredAt", "php" and "extensions".', $name));
            }
            ['measuredAt' => $measuredAt, 'php' => $php, 'extensions' => $extensions] = $functionRuntime;
            // Formatting back refuses dates PHP would roll over, as "2026-13-45".
            if (!\is_string($measuredAt) || $measuredAt !== (\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $measuredAt) ?: null)?->format('Y-m-d\TH:i:s\Z')) {
                throw $invalid(\sprintf('the "measuredAt" of %s must be a UTC date, as "2026-12-08T05:40:21Z".', $name));
            }
            if (!\is_string($php) || !$isVersion($php)) {
                throw $invalid(\sprintf('the "php" of %s must be a version string.', $name));
            }
            if (!\is_array($extensions) || ([] !== $extensions && array_is_list($extensions))) {
                throw $invalid(\sprintf('the "extensions" of %s must be an object.', $name));
            }
            $versions = [];
            foreach ($extensions as $extension => $version) {
                if (!\is_string($extension) || 1 !== preg_match('/^ext-[a-z0-9_-]+$/D', $extension) || !\is_string($version) || !$isVersion($version)) {
                    throw $invalid(\sprintf('the extension "%s" of %s must be named "ext-*" and have a version string.', $extension, $name));
                }
                $versions[$extension] = $version;
            }
            $functionRuntimes[$name] = ['measuredAt' => $measuredAt, 'php' => $php, 'extensions' => $versions];
        }

        return new self($functionRuntimes, array_fill_keys(array_keys($functionRuntimes), $source));
    }

    /**
     * The published JSON: see docs/compatibility-check.md#the-function-runtime-catalogue.
     */
    public function toJson(): string
    {
        return json_encode([
            'schemaVersion' => self::SCHEMA_VERSION,
            // An object even when empty, as JSON readers other than PHP expect.
            'functionRuntimes' => array_map(static fn (array $functionRuntime): array => array_replace($functionRuntime, ['extensions' => (object) $functionRuntime['extensions']]), $this->functionRuntimes),
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * @return FunctionRuntime
     */
    public function get(string $name): array
    {
        return $this->functionRuntimes[$name] ?? throw new \InvalidArgumentException(\sprintf('"%s" is not a measured Function Runtime: use %s.', $name, implode(' or ', array_keys($this->functionRuntimes))));
    }

    /**
     * Where the measurement of a Function Runtime comes from, to name it in the check's report.
     */
    public function source(string $name): string
    {
        return $this->sources[$name] ?? self::SHIPPED;
    }

    /**
     * Turns the outputs of the probe's "runtime" mode into the catalogue file. PHP and its extensions get the names and
     * versions of Composer's PlatformRepository, so that constraints are evaluated as Scaleway's "composer install" does.
     *
     * @param list<string> $probeOutputs
     */
    public static function generate(array $probeOutputs): string
    {
        $parser = new VersionParser();
        $functionRuntimes = [];
        foreach ($probeOutputs as $json) {
            $measurement = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
            if (!\is_array($measurement) || !\is_string($measuredAt = $measurement['measuredAt'] ?? null) || !\is_string($php = $measurement['phpVersion'] ?? null) || !\is_array($extensions = $measurement['extensions'] ?? null)) {
                throw new \UnexpectedValueException('A probe output must hold "measuredAt", "phpVersion" and "extensions".');
            }
            // Scaleway names its Function Runtimes after the PHP minor version.
            if (1 !== preg_match('/^(\d+)\.(\d+)\./', $php, $match)) {
                throw new \UnexpectedValueException(\sprintf('"%s" is not a PHP version.', $php));
            }
            $name = 'php'.$match[1].$match[2];
            if (isset($functionRuntimes[$name])) {
                throw new \UnexpectedValueException(\sprintf('Two probe outputs measure %s: keep one.', $name));
            }

            $versions = [];
            foreach ($extensions as $extension => $version) {
                // Composer does not register these two as packages.
                if (\in_array($extension, ['Core', 'standard'], true)) {
                    continue;
                }
                $versions['ext-'.str_replace(' ', '-', strtolower((string) $extension))] = self::composerVersion($parser, \is_string($version) ? $version : '0');
            }
            ksort($versions);

            $functionRuntimes[$name] = [
                'measuredAt' => $measuredAt,
                'php' => self::composerPhpVersion($parser, $php),
                'extensions' => $versions,
            ];
        }
        ksort($functionRuntimes);

        return "<?php\n\ndeclare(strict_types=1);\n\n// Generated by probe/catalogue.php from tests/Fixtures/FunctionRuntimes: do not edit by hand.\n\nreturn ".self::export($functionRuntimes, '').";\n";
    }

    /**
     * What changed since an older catalogue, one line each, for the pull request a new measurement opens.
     * Empty when only the measurement dates changed: the Function Runtimes still are as recorded.
     *
     * @return list<string>
     */
    public function changes(self $old): array
    {
        $changes = [];
        foreach (array_diff_key($old->functionRuntimes, $this->functionRuntimes) as $name => $_) {
            $changes[] = $name.': no longer measured';
        }
        foreach ($this->functionRuntimes as $name => $new) {
            $previous = $old->functionRuntimes[$name] ?? null;
            if (null === $previous) {
                $changes[] = \sprintf('%s: new Function Runtime, PHP %s with %d extensions', $name, $new['php'], \count($new['extensions']));
                continue;
            }
            $lines = $previous['php'] === $new['php'] ? [] : [\sprintf('%s: PHP %s -> %s', $name, $previous['php'], $new['php'])];
            foreach ($new['extensions'] + $previous['extensions'] as $extension => $_) {
                $before = $previous['extensions'][$extension] ?? null;
                $after = $new['extensions'][$extension] ?? null;
                $lines[] = match (true) {
                    null === $before => \sprintf('%s: + %s %s', $name, $extension, $after),
                    null === $after => \sprintf('%s: - %s', $name, $extension),
                    $before !== $after => \sprintf('%s: %s %s -> %s', $name, $extension, $before, $after),
                    default => null,
                };
            }
            $lines = array_values(array_filter($lines));
            if ([] !== $lines) {
                $changes = [...$changes, ...$lines, \sprintf('%s: measured %s -> %s', $name, $previous['measuredAt'], $new['measuredAt'])];
            }
        }

        return $changes;
    }

    /**
     * Composer keeps a parseable PHP_VERSION whole, so that "8.5.0-RC1" stays a pre-release, and cuts the others, as
     * "8.4.28-1+deb12", before their first "~", "+" or "-".
     */
    private static function composerPhpVersion(VersionParser $parser, string $version): string
    {
        try {
            $parser->normalize($version);

            return $version;
        } catch (\UnexpectedValueException) {
            return (string) preg_replace('/^([^~+-]+).*$/', '$1', $version);
        }
    }

    /**
     * Composer's fallback for a version it cannot parse, as "mysqlnd 8.4.28": its leading digits, or "0".
     */
    private static function composerVersion(VersionParser $parser, string $version): string
    {
        try {
            $parser->normalize($version);

            return $version;
        } catch (\UnexpectedValueException) {
            return 1 === preg_match('/^(\d+\.\d+\.\d+(?:\.\d+)?)/', $version, $match) ? $match[1] : '0';
        }
    }

    /**
     * @param array<mixed> $values
     */
    private static function export(array $values, string $indent): string
    {
        $lines = [];
        foreach ($values as $key => $value) {
            $lines[] = $indent.'    '.var_export($key, true).' => '.(\is_array($value) ? self::export($value, $indent.'    ') : var_export($value, true)).',';
        }

        return "[\n".implode("\n", $lines)."\n".$indent.']';
    }
}
