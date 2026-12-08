<?php

declare(strict_types=1);

namespace JDecool\ScalewayRuntime\Tests;

use JDecool\ScalewayRuntime\FunctionRuntimeCatalogue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class FunctionRuntimeCatalogueTest extends TestCase
{
    /** @var list<string> */
    private array $appDirs = [];

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->appDirs);
    }

    public function testCommittedCatalogueIsGeneratedFromTheProbeOutputs(): void
    {
        $files = glob(__DIR__.'/Fixtures/FunctionRuntimes/*.json') ?: [];
        self::assertNotEmpty($files);

        self::assertSame(
            FunctionRuntimeCatalogue::generate(array_map(static fn (string $file): string => (string) file_get_contents($file), $files)),
            file_get_contents(FunctionRuntimeCatalogue::FILE),
            'resources/function-runtimes.php is out of date: run "php probe/catalogue.php".',
        );
    }

    public function testMeasuredFunctionRuntimesAreSupported(): void
    {
        $catalogue = FunctionRuntimeCatalogue::load();

        self::assertSame(['php84', 'php85'], array_keys($catalogue->functionRuntimes));
        self::assertMatchesRegularExpression('/^8\.4\.\d+$/', $catalogue->get('php84')['php']);
    }

    public function testNamesAndVersionsAreComposers(): void
    {
        $catalogue = self::generated([
            'measuredAt' => '2026-11-22T11:47:13Z',
            'phpVersion' => '8.4.28-1+deb12',
            'extensions' => [
                'Core' => '8.4.28',
                'standard' => '8.4.28',
                'Zend OPcache' => '8.4.28',
                'PDO_OCI' => '1.2.0',
                'mysqlnd' => 'mysqlnd 8.4.28',
                'oddity' => '1.2.3 build 4',
                'unversioned' => false,
                'igbinary' => '3.2.17RC1',
            ],
        ]);

        self::assertSame([
            'php84' => [
                'measuredAt' => '2026-11-22T11:47:13Z',
                'php' => '8.4.28',
                'extensions' => [
                    'ext-igbinary' => '3.2.17RC1',
                    'ext-mysqlnd' => '0',
                    'ext-oddity' => '1.2.3',
                    'ext-pdo_oci' => '1.2.0',
                    'ext-unversioned' => '0',
                    'ext-zend-opcache' => '8.4.28',
                ],
            ],
        ], $catalogue->functionRuntimes);
    }

    public function testParseablePhpVersionIsKeptWhole(): void
    {
        $catalogue = self::generated(['measuredAt' => '2026-11-22T11:47:13Z', 'phpVersion' => '8.5.0-RC1', 'extensions' => []]);

        self::assertSame('8.5.0-RC1', $catalogue->get('php85')['php']);
    }

    public function testTwoMeasurementsOfTheSameFunctionRuntimeAreRefused(): void
    {
        $measurement = json_encode(['measuredAt' => '2026-11-22T11:47:13Z', 'phpVersion' => '8.4.28', 'extensions' => []], \JSON_THROW_ON_ERROR);

        $this->expectExceptionMessage('Two probe outputs measure php84: keep one.');

        FunctionRuntimeCatalogue::generate([$measurement, str_replace('8.4.28', '8.4.29', $measurement)]);
    }

    public function testIncompleteMeasurementIsRefused(): void
    {
        $this->expectExceptionMessage('A probe output must hold "measuredAt", "phpVersion" and "extensions".');

        FunctionRuntimeCatalogue::generate(['{"phpVersion": "8.4.28"}']);
    }

    public function testUnmeasuredFunctionRuntimeIsRefused(): void
    {
        $this->expectExceptionMessage('"php83" is not a measured Function Runtime: use php84 or php85.');

        FunctionRuntimeCatalogue::load()->get('php83');
    }

    public function testChangesListWhatANewMeasurementChanged(): void
    {
        $old = new FunctionRuntimeCatalogue([
            'php83' => ['measuredAt' => '2026-11-14T10:00:00Z', 'php' => '8.3.30', 'extensions' => []],
            'php84' => ['measuredAt' => '2026-11-14T10:00:00Z', 'php' => '8.4.27', 'extensions' => ['ext-amqp' => '2.2.0', 'ext-ctype' => '8.4.27', 'ext-redis' => '6.3.0']],
            'php85' => ['measuredAt' => '2026-11-14T10:00:00Z', 'php' => '8.5.13', 'extensions' => ['ext-redis' => '6.3.0']],
        ]);
        $new = new FunctionRuntimeCatalogue([
            'php84' => ['measuredAt' => '2026-11-29T10:00:00Z', 'php' => '8.4.29', 'extensions' => ['ext-ctype' => '8.4.29', 'ext-foo' => '1.2.0', 'ext-redis' => '6.3.0']],
            'php85' => ['measuredAt' => '2026-11-29T10:00:00Z', 'php' => '8.5.13', 'extensions' => ['ext-redis' => '6.3.0']],
            'php86' => ['measuredAt' => '2026-11-29T10:00:00Z', 'php' => '8.6.0', 'extensions' => ['ext-redis' => '6.3.0']],
        ]);

        self::assertSame([
            'php83: no longer measured',
            'php84: PHP 8.4.27 -> 8.4.29',
            'php84: ext-ctype 8.4.27 -> 8.4.29',
            'php84: + ext-foo 1.2.0',
            'php84: - ext-amqp',
            'php84: measured 2026-11-14T10:00:00Z -> 2026-11-29T10:00:00Z',
            'php86: new Function Runtime, PHP 8.6.0 with 1 extensions',
        ], $new->changes($old));
    }

    public function testNewMeasurementDatesAloneAreNoChange(): void
    {
        $catalogue = FunctionRuntimeCatalogue::load();
        $remeasured = new FunctionRuntimeCatalogue(array_map(static fn (array $functionRuntime): array => ['measuredAt' => '2099-01-01T00:00:00Z'] + $functionRuntime, $catalogue->functionRuntimes));

        self::assertSame([], $remeasured->changes($catalogue));
    }

    public function testPublishedJsonCarriesTheSchemaVersionAndEveryMeasurement(): void
    {
        $catalogue = new FunctionRuntimeCatalogue(['php84' => ['measuredAt' => '2026-11-22T11:47:13Z', 'php' => '8.4.28', 'extensions' => ['ext-ctype' => '8.4.28']]]);

        self::assertSame(<<<'JSON'
            {
                "schemaVersion": 1,
                "functionRuntimes": {
                    "php84": {
                        "measuredAt": "2026-11-22T11:47:13Z",
                        "php": "8.4.28",
                        "extensions": {
                            "ext-ctype": "8.4.28"
                        }
                    }
                }
            }

            JSON, $catalogue->toJson());
    }

    public function testPublishedJsonReadsBackAsTheShippedCatalogue(): void
    {
        $catalogue = FunctionRuntimeCatalogue::load();

        self::assertSame($catalogue->functionRuntimes, FunctionRuntimeCatalogue::fromJson($catalogue->toJson(), 'test')->functionRuntimes);
    }

    public function testMeasurementWithoutExtensionsIsPublishedAsAnObject(): void
    {
        $json = new FunctionRuntimeCatalogue(['php84' => ['measuredAt' => '2026-11-22T11:47:13Z', 'php' => '8.4.28', 'extensions' => []]])->toJson();

        self::assertStringContainsString('"extensions": {}', $json);
        self::assertSame([], FunctionRuntimeCatalogue::fromJson($json, 'test')->get('php84')['extensions']);
    }

    public function testUnknownSchemaVersionAsksToUpdateThePackage(): void
    {
        $this->expectExceptionMessage('The Function Runtime Catalogue of test has schema version 2, unknown to this version of jdecool/scaleway-runtime: update it with "composer update jdecool/scaleway-runtime".');

        FunctionRuntimeCatalogue::fromJson('{"schemaVersion": 2, "functionRuntimes": "anything"}', 'test');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidJson(): iterable
    {
        $valid = ['measuredAt' => '2026-11-22T11:47:13Z', 'php' => '8.4.28', 'extensions' => ['ext-ctype' => '8.4.28']];
        $encode = static fn (mixed $catalogue): string => json_encode($catalogue, \JSON_THROW_ON_ERROR);

        yield 'not JSON' => ['<html>'];
        yield 'not an object' => ['"php84"'];
        yield 'a list' => ['[1]'];
        yield 'an empty object' => ['{}'];
        yield 'no schema version' => [$encode(['functionRuntimes' => ['php84' => $valid]])];
        yield 'schema version as a string' => [$encode(['schemaVersion' => '1', 'functionRuntimes' => ['php84' => $valid]])];
        yield 'unexpected key' => [$encode(['schemaVersion' => 1, 'functionRuntimes' => ['php84' => $valid], 'extra' => true])];
        yield 'no Function Runtime' => [$encode(['schemaVersion' => 1, 'functionRuntimes' => []])];
        yield 'Function Runtimes as a list' => [$encode(['schemaVersion' => 1, 'functionRuntimes' => [$valid]])];
        yield 'invalid Function Runtime name' => [$encode(['schemaVersion' => 1, 'functionRuntimes' => ['node22' => $valid]])];
        yield 'missing key' => [$encode(['schemaVersion' => 1, 'functionRuntimes' => ['php84' => ['php' => '8.4.28', 'extensions' => []]]])];
        yield 'unexpected Function Runtime key' => [$encode(['schemaVersion' => 1, 'functionRuntimes' => ['php84' => $valid + ['source' => 'x']]])];
        yield 'invalid date' => [$encode(['schemaVersion' => 1, 'functionRuntimes' => ['php84' => ['measuredAt' => 'yesterday'] + $valid]])];
        yield 'impossible date' => [$encode(['schemaVersion' => 1, 'functionRuntimes' => ['php84' => ['measuredAt' => '2026-13-45T00:00:00Z'] + $valid]])];
        yield 'date with an offset' => [$encode(['schemaVersion' => 1, 'functionRuntimes' => ['php84' => ['measuredAt' => '2026-11-22T11:47:13+00:00'] + $valid]])];
        yield 'invalid PHP version' => [$encode(['schemaVersion' => 1, 'functionRuntimes' => ['php84' => ['php' => 'eight'] + $valid]])];
        yield 'PHP version as a number' => [$encode(['schemaVersion' => 1, 'functionRuntimes' => ['php84' => ['php' => 8.4] + $valid]])];
        yield 'extensions as a list' => [$encode(['schemaVersion' => 1, 'functionRuntimes' => ['php84' => ['extensions' => ['8.4.28']] + $valid]])];
        yield 'extension without ext- prefix' => [$encode(['schemaVersion' => 1, 'functionRuntimes' => ['php84' => ['extensions' => ['ctype' => '8.4.28']] + $valid]])];
        yield 'invalid extension version' => [$encode(['schemaVersion' => 1, 'functionRuntimes' => ['php84' => ['extensions' => ['ext-ctype' => 'latest']] + $valid]])];
    }

    #[DataProvider('invalidJson')]
    public function testInvalidJsonIsRefused(string $json): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessageMatches('/^The Function Runtime Catalogue of test is invalid: /');

        FunctionRuntimeCatalogue::fromJson($json, 'test');
    }

    public function testShippedCatalogueIsUsedWithoutApplicationFile(): void
    {
        $catalogue = FunctionRuntimeCatalogue::forApplication($this->appDir());

        self::assertSame(FunctionRuntimeCatalogue::load()->functionRuntimes, $catalogue->functionRuntimes);
        self::assertSame(FunctionRuntimeCatalogue::SHIPPED, $catalogue->source('php84'));
    }

    public function testNewerMeasurementOfTheApplicationFileWins(): void
    {
        $shipped = FunctionRuntimeCatalogue::load()->get('php84');
        $newer = ['measuredAt' => '2099-01-01T00:00:00Z', 'php' => '8.4.99', 'extensions' => []];
        $appDir = $this->appDir(new FunctionRuntimeCatalogue(['php84' => $newer, 'php86' => $newer]));

        $catalogue = FunctionRuntimeCatalogue::forApplication($appDir);

        self::assertSame($newer, $catalogue->get('php84'));
        self::assertSame('function-runtimes.json', $catalogue->source('php84'));
        self::assertSame('function-runtimes.json', $catalogue->source('php86'));
        self::assertSame(FunctionRuntimeCatalogue::SHIPPED, $catalogue->source('php85'));
        self::assertNotSame($shipped, $catalogue->get('php84'));
    }

    public function testNewerShippedMeasurementWinsOverAnOldApplicationFile(): void
    {
        $appDir = $this->appDir(new FunctionRuntimeCatalogue(['php84' => ['measuredAt' => '2026-01-01T00:00:00Z', 'php' => '8.4.1', 'extensions' => []]]));

        $catalogue = FunctionRuntimeCatalogue::forApplication($appDir);

        self::assertSame(FunctionRuntimeCatalogue::load()->get('php84'), $catalogue->get('php84'));
        self::assertSame(FunctionRuntimeCatalogue::SHIPPED, $catalogue->source('php84'));
    }

    public function testInvalidApplicationFileIsRefused(): void
    {
        $appDir = $this->appDir();
        file_put_contents($appDir.'/function-runtimes.json', '{"schemaVersion": 1}');

        $this->expectExceptionMessage('The Function Runtime Catalogue of function-runtimes.json is invalid: ');

        FunctionRuntimeCatalogue::forApplication($appDir);
    }

    public function testDownloadWritesTheValidatedCatalogueIntoTheApplication(): void
    {
        $published = new FunctionRuntimeCatalogue(['php84' => ['measuredAt' => '2099-01-01T00:00:00Z', 'php' => '8.4.99', 'extensions' => []]]);
        $source = $this->appDir().'/published.json';
        file_put_contents($source, $published->toJson());
        $appDir = $this->appDir();

        $downloaded = FunctionRuntimeCatalogue::download($appDir, $source);

        self::assertSame($published->functionRuntimes, $downloaded->functionRuntimes);
        self::assertSame($published->toJson(), file_get_contents($appDir.'/function-runtimes.json'));
    }

    public function testFailedDownloadLeavesTheApplicationFileUntouched(): void
    {
        $appDir = $this->appDir();
        file_put_contents($appDir.'/function-runtimes.json', 'previous');

        try {
            FunctionRuntimeCatalogue::download($appDir, $appDir.'/missing.json');
            self::fail('The download must fail.');
        } catch (\RuntimeException $e) {
            self::assertStringStartsWith(\sprintf('Cannot download the Function Runtime Catalogue from %s/missing.json: ', $appDir), $e->getMessage());
        }
        self::assertSame('previous', file_get_contents($appDir.'/function-runtimes.json'));
    }

    public function testInvalidDownloadLeavesTheApplicationFileUntouched(): void
    {
        $appDir = $this->appDir();
        file_put_contents($appDir.'/function-runtimes.json', 'previous');
        file_put_contents($appDir.'/published.json', '{"schemaVersion": 2}');

        try {
            FunctionRuntimeCatalogue::download($appDir, $appDir.'/published.json');
            self::fail('The download must be refused.');
        } catch (\UnexpectedValueException $e) {
            self::assertStringContainsString('schema version 2', $e->getMessage());
        }
        self::assertSame('previous', file_get_contents($appDir.'/function-runtimes.json'));
        self::assertSame(['function-runtimes.json', 'published.json'], array_values(array_diff(scandir($appDir) ?: [], ['.', '..'])));
    }

    /**
     * A temporary application directory, removed after the test, holding the catalogue file when given one.
     */
    private function appDir(?FunctionRuntimeCatalogue $applicationFile = null): string
    {
        $dir = sys_get_temp_dir().'/scaleway-runtime-'.bin2hex(random_bytes(4));
        new Filesystem()->mkdir($dir);
        $this->appDirs[] = $dir;
        if (null !== $applicationFile) {
            file_put_contents($dir.'/function-runtimes.json', $applicationFile->toJson());
        }

        return $dir;
    }

    /**
     * @param array<string, mixed> $measurement
     */
    private static function generated(array $measurement): FunctionRuntimeCatalogue
    {
        $file = tempnam(sys_get_temp_dir(), 'catalogue');
        self::assertNotFalse($file);
        try {
            file_put_contents($file, FunctionRuntimeCatalogue::generate([json_encode($measurement, \JSON_THROW_ON_ERROR)]));
            /** @var array<string, array{measuredAt: string, php: string, extensions: array<string, string>}> $functionRuntimes */
            $functionRuntimes = require $file;

            return new FunctionRuntimeCatalogue($functionRuntimes);
        } finally {
            unlink($file);
        }
    }
}
