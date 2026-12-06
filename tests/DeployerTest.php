<?php

declare(strict_types=1);

namespace JDecool\ScalewayRuntime\Tests;

use JDecool\ScalewayRuntime\Deployer;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Deploys a packaged application against an scw stand-in found in the PATH: the real scw must never be reached.
 */
final class DeployerTest extends TestCase
{
    private const array FUNCTION = ['id' => 'fn-1', 'name' => 'api', 'namespace_id' => 'ns-1', 'region' => 'fr-par', 'runtime' => 'php85', 'handler' => 'handler.handle', 'status' => 'ready', 'domain_name' => 'api.example', 'error_message' => ''];
    private const array CREATED = ['id' => 'fn-9', 'namespace_id' => 'ns-9', 'handler' => 'handler.handle', 'domain_name' => 'new.example'] + self::FUNCTION;

    private Filesystem $filesystem;
    private string $state;
    private string $appDir;
    private string|false $path;
    /** @var list<string> */
    private array $checked = [];

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->state = (string) realpath(sys_get_temp_dir()).'/scaleway-deployer-test-'.bin2hex(random_bytes(4));
        $this->appDir = $this->state.'/app';
        $this->filesystem->mirror(__DIR__.'/Fixtures/PackagedApp', $this->appDir);
        $this->filesystem->dumpFile($this->state.'/bin/scw', '#!'.\PHP_BINARY."\n".file_get_contents(__DIR__.'/Fixtures/scw.php'));
        chmod($this->state.'/bin/scw', 0o755);
        $this->path = getenv('PATH');
        putenv('PATH='.$this->state.'/bin');
        putenv('CHECK_STATE_DIR='.$this->state);
        $this->scenario(['namespaces' => [['id' => 'ns-1', 'name' => 'prod'], ['id' => 'ns-9', 'name' => 'api']], 'functions' => [self::FUNCTION]]);
    }

    protected function tearDown(): void
    {
        putenv(false === $this->path ? 'PATH' : 'PATH='.$this->path);
        putenv('CHECK_STATE_DIR');
        $this->filesystem->remove($this->state);
    }

    public function testExistingFunctionIsDeployedInItsNamespace(): void
    {
        [$success, $stderr, $stdout] = $this->deploy(['--function=api', '--runtime=php85']);

        self::assertTrue($success, $stderr);
        self::assertSame("Deployed api (php85) to https://api.example\n", $stdout);
        self::assertStringContainsString("Found the function \"api\" in the namespace \"prod\" (fr-par).\nPackaging the Application for php85.\n", $stderr);
        self::assertStringEndsWith("Deploying the zip with \"scw function deploy\".\nWaiting for the function to be ready.\n", $stderr);
        self::assertSame(['function namespace list', 'function function list name=api', 'function deploy name=api runtime=php85 zip-file=<zip> namespace-id=ns-1'], $this->scwCalls());
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($this->state.'/deployed.zip'));
        self::assertNotFalse($zip->locateName('handler.php'));
    }

    public function testMissingFunctionIsCreatedWithTheVariablesHint(): void
    {
        $this->scenario(['namespaces' => [['id' => 'ns-1', 'name' => 'prod']], 'deployed' => self::CREATED]);

        [$success, $stderr, $stdout] = $this->deploy(['--function=api', '--runtime=php85']);

        self::assertTrue($success, $stderr);
        self::assertSame("Deployed api (php85) to https://new.example\n", $stdout);
        self::assertStringStartsWith("No function named \"api\": creating it in the namespace scw names after it.\n", $stderr);
        self::assertStringContainsString('set APP_SECRET and SCALEWAY_HOST before production, and SCALEWAY_CRON_SECRET for Command Invocations', $stderr);
        self::assertSame('function deploy name=api runtime=php85 zip-file=<zip>', $this->scwCalls()[2]);
    }

    public function testNamespaceNarrowsTheLookupAndReceivesTheCreatedFunction(): void
    {
        $this->scenario(['namespaces' => [['id' => 'ns-1', 'name' => 'prod'], ['id' => 'ns-2', 'name' => 'staging']], 'functions' => [self::FUNCTION], 'deployed' => self::CREATED]);

        [$success, $stderr] = $this->deploy(['--function=api', '--runtime=php85', '--namespace=staging', '--region=nl-ams']);

        self::assertTrue($success, $stderr);
        self::assertStringStartsWith("No function named \"api\" in the namespace \"staging\" in nl-ams: creating it in that namespace.\n", $stderr);
        self::assertSame(['function namespace list region=nl-ams', 'function function list name=api region=nl-ams', 'function deploy name=api runtime=php85 zip-file=<zip> namespace-id=ns-2 region=nl-ams'], $this->scwCalls());
    }

    public function testUnknownNamespaceFailsBeforePackaging(): void
    {
        [$success, $stderr, $stdout] = $this->deploy(['--function=api', '--runtime=php85', '--namespace=dev']);

        self::assertFalse($success);
        self::assertSame("No namespace named \"dev\": create it with Terraform or the console, or leave --namespace out.\n", $stderr);
        self::assertSame('', $stdout);
        self::assertSame(['function namespace list'], $this->scwCalls());
    }

    public function testSeveralMatchesListTheCandidates(): void
    {
        $this->scenario([
            'namespaces' => [['id' => 'ns-1', 'name' => 'prod'], ['id' => 'ns-2', 'name' => 'staging']],
            'functions' => [self::FUNCTION, ['id' => 'fn-2', 'namespace_id' => 'ns-2', 'domain_name' => 'staging.example'] + self::FUNCTION],
        ]);

        self::assertSame([false, <<<'TXT'
            2 functions are named "api": narrow the lookup with --namespace or --region.
              api  namespace prod  fr-par  api.example
              api  namespace staging  fr-par  staging.example

            TXT, ''], $this->deploy(['--function=api', '--runtime=php85']));
        self::assertNotContains('function deploy', array_map(static fn (string $call): string => substr($call, 0, 15), $this->scwCalls()));
    }

    public function testRuntimeMismatchDeploysNothing(): void
    {
        [$success, $stderr] = $this->deploy(['--function=api', '--runtime=php84']);

        self::assertFalse($success);
        self::assertStringStartsWith('The function "api" runs on php85, not php84: nothing was deployed.', $stderr);
        self::assertSame(['function namespace list', 'function function list name=api'], $this->scwCalls());
    }

    public function testPackagingRefusalDeploysNothing(): void
    {
        unlink($this->appDir.'/composer.lock');

        [$success, $stderr] = $this->deploy(['--function=api', '--runtime=php85']);

        self::assertFalse($success);
        self::assertStringContainsString('Packaging failed: "composer.lock" is missing', $stderr);
        self::assertSame(['function namespace list', 'function function list name=api'], $this->scwCalls());
    }

    public function testIncompatiblePlatformRequirementDeploysNothing(): void
    {
        $this->requireExtension('ext-review-absent');

        [$success, $stderr] = $this->deploy(['--function=api', '--runtime=php85']);

        self::assertFalse($success);
        self::assertStringContainsString('INCOMPATIBLE  ext-review-absent', $stderr);
        self::assertStringContainsString('Packaging failed: php85 does not meet the Platform Requirements above', $stderr);
        self::assertSame(['function namespace list', 'function function list name=api'], $this->scwCalls());
    }

    public function testTemporaryZipIsDeletedWhateverTheOutcome(): void
    {
        $before = $this->temporaryDirectories();
        $this->deploy(['--function=api', '--runtime=php85']);
        $this->scenario(['functions' => [self::FUNCTION], 'fails' => 'quota exceeded', 'failingCommand' => 'function deploy']);
        [$success, $stderr] = $this->deploy(['--function=api', '--runtime=php85']);

        self::assertFalse($success);
        self::assertStringEndsWith('"scw function deploy name=api runtime=php85 zip-file='.$this->zipArgument()." namespace-id=ns-1\" failed:\nquota exceeded\n", $stderr);
        self::assertSame($before, $this->temporaryDirectories());
    }

    public function testDifferentHandlerOfAnExistingFunctionIsSetBeforeTheDeployment(): void
    {
        $this->scenario(['namespaces' => [['id' => 'ns-1', 'name' => 'prod']], 'functions' => [['handler' => 'index.handle'] + self::FUNCTION]]);

        [$success, $stderr] = $this->deploy(['--function=api', '--runtime=php85']);

        self::assertTrue($success, $stderr);
        self::assertSame(['function namespace list', 'function function list name=api', 'function function update fn-1 handler=handler.handle redeploy=false region=fr-par', 'function deploy name=api runtime=php85 zip-file=<zip> namespace-id=ns-1'], $this->scwCalls());
    }

    public function testDifferentHandlerOfACreatedFunctionIsSetOnceReady(): void
    {
        $this->scenario(['namespaces' => [], 'deployed' => ['handler' => 'index.handle'] + self::CREATED, 'statuses' => ['ready']]);

        [$success, $stderr] = $this->deploy(['--function=api', '--runtime=php85']);

        self::assertTrue($success, $stderr);
        self::assertSame(['function namespace list', 'function function list name=api', 'function deploy name=api runtime=php85 zip-file=<zip>', 'function function update fn-9 handler=handler.handle region=fr-par', 'function function get fn-9 region=fr-par'], $this->scwCalls());
        self::assertStringContainsString("Setting the handler to handler.handle, and waiting for the function to be ready again.\n", $stderr);
    }

    public function testDeploymentIsWaitedForUntilReady(): void
    {
        $this->scenario(['namespaces' => [['id' => 'ns-1', 'name' => 'prod']], 'functions' => [self::FUNCTION], 'deployed' => ['status' => 'pending'] + self::FUNCTION, 'statuses' => ['pending', 'ready']]);

        [$success, $stderr] = $this->deploy(['--function=api', '--runtime=php85']);

        self::assertTrue($success, $stderr);
        self::assertSame(['function function get fn-1 region=fr-par', 'function function get fn-1 region=fr-par'], \array_slice($this->scwCalls(), 3));
    }

    public function testDeploymentInErrorFailsWithItsMessage(): void
    {
        $this->scenario(['functions' => [self::FUNCTION], 'deployed' => ['status' => 'error', 'error_message' => 'image build failed'] + self::FUNCTION]);

        [$success, $stderr, $stdout] = $this->deploy(['--function=api', '--runtime=php85']);

        self::assertFalse($success);
        self::assertStringEndsWith("The function \"api\" is in error: image build failed\n", $stderr);
        self::assertSame('', $stdout);
    }

    public function testDeploymentNotReadyWithinTheBudgetFails(): void
    {
        $this->scenario(['functions' => [self::FUNCTION], 'deployed' => ['status' => 'pending', 'error_message' => 'still building'] + self::FUNCTION, 'statuses' => ['pending']]);

        [$success, $stderr] = $this->deploy(['--function=api', '--runtime=php85']);

        self::assertFalse($success);
        self::assertStringEndsWith("The function \"api\" was not ready within 2s (last status \"pending\"): still building.\n", $stderr);
    }

    public function testCheckRunsOnTheDeployedDomain(): void
    {
        [$success, $stderr, $stdout] = $this->deploy(['--function=api', '--runtime=php85', '--check=/health']);

        self::assertTrue($success, $stderr);
        self::assertSame(['https://api.example/health'], $this->checked);
        self::assertStringEndsWith("Checking https://api.example/health.\n", $stderr);
        self::assertSame("Deployed api (php85) to https://api.example\n", $stdout);
    }

    public function testFailedCheckFailsTheDeployment(): void
    {
        [$success, , $stdout] = $this->deploy(['--function=api', '--runtime=php85', '--check=/health'], checkPasses: false);

        self::assertFalse($success);
        self::assertSame('', $stdout);
    }

    public function testMissingScwIsReported(): void
    {
        unlink($this->state.'/bin/scw');

        self::assertSame([false, "The scw CLI is not in the PATH: install it (https://github.com/scaleway/scaleway-cli).\n", ''], $this->deploy(['--function=api', '--runtime=php85']));
    }

    /**
     * @param list<string> $arguments
     */
    #[TestWith([[], '--function is required.'])]
    #[TestWith([['--function=api'], '--runtime is required.'])]
    #[TestWith([['--function=api', '--runtime=php83'], '"php83" is not a measured Function Runtime: use php84 or php85.'])]
    #[TestWith([['--function=api', '--runtime=php85', '--check=health'], 'The path "health" of --check must start with "/".'])]
    #[TestWith([['--function=api', '--runtime=php85', '--function=web'], '--function is given twice.'])]
    #[TestWith([['--function=', '--runtime=php85'], '--function needs a value.'])]
    #[TestWith([['--function=api', '--runtime=php85', '--handler=index.handle'], 'Unknown option "--handler=index.handle".'])]
    #[TestWith([['--function=api', '--runtime=php85', 'function.zip'], 'Unexpected argument "function.zip".'])]
    public function testUsageErrorsAreReported(array $arguments, string $error): void
    {
        [$code, $stderr, $stdout] = $this->binary($arguments);

        self::assertSame(1, $code);
        self::assertStringStartsWith($error."\n\nUsage: scaleway-deploy", $stderr);
        self::assertSame('', $stdout);
    }

    public function testHelpPrintsTheUsage(): void
    {
        [$code, $stderr, $stdout] = $this->binary(['--help']);

        self::assertSame([0, ''], [$code, $stderr]);
        self::assertStringStartsWith('Usage: scaleway-deploy', $stdout);
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{bool, string, string} success, stderr and stdout
     */
    private function deploy(array $arguments, bool $checkPasses = true): array
    {
        $stdout = fopen('php://memory', 'w+');
        $stderr = fopen('php://memory', 'w+');
        self::assertNotFalse($stdout);
        self::assertNotFalse($stderr);
        $check = function (string $url) use ($checkPasses): bool {
            $this->checked[] = $url;

            return $checkPasses;
        };
        $success = new Deployer($arguments, $this->appDir, $check, $stdout, $stderr, 0.05, 2)->run();

        return [$success, (string) stream_get_contents($stderr, null, 0), (string) stream_get_contents($stdout, null, 0)];
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string, string} exit code, stderr and stdout
     */
    private function binary(array $arguments): array
    {
        $process = proc_open([\PHP_BINARY, __DIR__.'/../bin/scaleway-deploy', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PATH' => $this->state.'/bin']);
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $stderr, $stdout];
    }

    /**
     * @return list<string> the scw calls, without "-o json", the temporary zip path written <zip>
     */
    private function scwCalls(): array
    {
        $calls = file($this->state.'/scw-calls', \FILE_IGNORE_NEW_LINES) ?: [];

        return array_map(static fn (string $call): string => preg_replace(['/ -o json$/', '/zip-file=\S+/'], ['', 'zip-file=<zip>'], $call) ?? $call, $calls);
    }

    private function zipArgument(): string
    {
        preg_match('/zip-file=(\S+)/', (string) file_get_contents($this->state.'/scw-calls'), $match);

        return $match[1] ?? '';
    }

    /**
     * @return list<string>
     */
    private function temporaryDirectories(): array
    {
        return glob(sys_get_temp_dir().'/scaleway-deploy-*') ?: [];
    }

    private function requireExtension(string $extension): void
    {
        $lock = json_decode((string) file_get_contents($this->appDir.'/composer.lock'), true);
        self::assertIsArray($lock);
        \assert(\is_array($lock['packages']) && \is_array($lock['packages'][0]));
        $lock['packages'][0]['require'] = [$extension => '*'];
        file_put_contents($this->appDir.'/composer.lock', json_encode($lock));
    }

    /**
     * @param array<string, mixed> $scenario
     */
    private function scenario(array $scenario): void
    {
        file_put_contents($this->state.'/scenario.json', json_encode($scenario));
        $this->filesystem->remove([$this->state.'/scw-calls', $this->state.'/polls']);
    }
}
