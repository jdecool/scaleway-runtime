<?php

declare(strict_types=1);

namespace JDecool\ScalewayRuntime\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Runs bin/scaleway-check as a user does, against PHP's built-in server and an scw stand-in found in the PATH.
 */
final class DeploymentCheckTest extends TestCase
{
    private const array FUNCTION = ['id' => 'fn-1', 'name' => 'api', 'namespace_id' => 'ns-1', 'region' => 'fr-par', 'status' => 'ready', 'domain_name' => '127.0.0.1:1', 'error_message' => ''];

    private static Filesystem $filesystem;
    /** @var resource */
    private static mixed $server;
    private static string $serverState;
    private static string $origin;

    private string $state;
    private string $path;

    public static function setUpBeforeClass(): void
    {
        self::$filesystem = new Filesystem();
        self::$serverState = self::temporaryDirectory();
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        self::$origin = 'http://127.0.0.1:'.$port;

        $server = proc_open(
            [\PHP_BINARY, '-S', '127.0.0.1:'.$port, __DIR__.'/Fixtures/DeploymentCheck/router.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['CHECK_STATE_DIR' => self::$serverState],
        );
        self::assertIsResource($server);
        self::$server = $server;
        for ($i = 0; $i < 100 && false === @fsockopen('127.0.0.1', $port); ++$i) {
            usleep(20_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        proc_terminate(self::$server);
        proc_close(self::$server);
        self::$filesystem->remove(self::$serverState);
    }

    protected function setUp(): void
    {
        self::$filesystem->remove(self::$serverState.'/hits');
        $this->state = self::temporaryDirectory();
        // Only the scw stand-in: the real one must never be reached.
        $this->path = $this->state.'/bin';
        mkdir($this->path);
        file_put_contents($this->path.'/scw', '#!'.\PHP_BINARY."\n".file_get_contents(__DIR__.'/Fixtures/DeploymentCheck/scw.php'));
        chmod($this->path.'/scw', 0o755);
        $this->scenario(['namespaces' => [['id' => 'ns-1', 'name' => 'prod']], 'functions' => [self::FUNCTION]]);
    }

    protected function tearDown(): void
    {
        self::$filesystem->remove($this->state);
    }

    public function testExpectedStatusSucceedsWithTheSuccessLine(): void
    {
        self::assertSame([0, '', '200 from '.self::$origin."/status/200 after 1 attempt\n"], $this->check([self::$origin.'/status/200']));
    }

    public function testAttemptsAreRetriedUntilSuccess(): void
    {
        self::assertSame([0, '', '200 from '.self::$origin."/fails-first/2 after 3 attempts\n"], $this->check(['--interval=0.05', self::$origin.'/fails-first/2']));
    }

    public function testTimeoutFailsWithTheLastStatusAndTheTruncatedBody(): void
    {
        [$code, $stderr, $stdout] = $this->check(['--interval=0.2', '--timeout=0.3', self::$origin.'/large']);

        self::assertSame(1, $code);
        self::assertSame('', $stdout);
        self::assertSame('Deployment check of '.self::$origin."/large failed after 2 attempts: status 500 instead of 200.\nBody (first 2 KiB):\n".str_repeat('a', 2048)."\n", $stderr);
    }

    public function testStatusOptionSetsTheExpectedStatus(): void
    {
        self::assertSame(0, $this->check(['--status=404', self::$origin.'/status/404'])[0]);
        self::assertStringContainsString('status 200 instead of 404.', $this->check(['--status=404', '--timeout=0.1', self::$origin.'/status/200'])[1]);
    }

    public function testMethodOptionSetsTheMethod(): void
    {
        self::assertSame(0, $this->check(['--method=POST', self::$origin.'/only-post'])[0]);
        self::assertSame(1, $this->check(['--timeout=0.1', self::$origin.'/only-post'])[0]);
        self::assertSame(0, $this->check(['--method=HEAD', '--status=405', self::$origin.'/only-post'])[0]);
    }

    public function testRequestTimeoutFailsTheAttempt(): void
    {
        [$code, $stderr] = $this->check(['--request-timeout=0.2', '--timeout=0.3', self::$origin.'/slow']);

        self::assertSame(1, $code);
        self::assertMatchesRegularExpression('{failed after 1 attempt: .*timed out}i', $stderr);
    }

    public function testRedirectionsAreFollowedUpToTen(): void
    {
        self::assertSame([0, '', '200 from '.self::$origin."/redirect/10 after 1 attempt\n"], $this->check([self::$origin.'/redirect/10']));
        self::assertStringContainsString('failed after 1 attempt: more than 10 redirections.', $this->check(['--timeout=0.1', self::$origin.'/redirect/11'])[1]);
    }

    public function testSeeOtherIsFollowedWithGet(): void
    {
        self::assertSame(0, $this->check(['--method=POST', self::$origin.'/see-other'])[0]);
    }

    public function testAuthTokenIsSentToTheFirstOriginOnly(): void
    {
        $token = ['SCALEWAY_FUNCTION_AUTH_TOKEN' => 's3cr3t'];

        self::assertSame(1, $this->check(['--timeout=0.1', self::$origin.'/needs-token'])[0]);
        self::assertSame(0, $this->check([self::$origin.'/needs-token'], $token)[0]);
        self::assertSame(0, $this->check([self::$origin.'/same-origin'], $token)[0]);
        self::assertSame(0, $this->check([self::$origin.'/cross-origin'], $token)[0]);
        self::assertStringNotContainsString('s3cr3t', implode('', $this->check(['--timeout=0.1', self::$origin.'/status/500'], $token)));
    }

    /**
     * @param list<string> $arguments
     */
    #[TestWith([[], 'Give exactly one URL or path to check.'])]
    #[TestWith([['/health'], '"/health" is not a full URL: pass one, or a path with --function.'])]
    #[TestWith([['--function=api', 'health'], 'The path "health" must start with "/".'])]
    #[TestWith([['--function=api', 'https://example.com/'], '--function, --namespace and --region apply to a path, not to a full URL.'])]
    #[TestWith([['--region=fr-par', 'https://example.com/'], '--function, --namespace and --region apply to a path, not to a full URL.'])]
    #[TestWith([['--status=99', 'https://example.com/'], '--status must be an HTTP status code, "99" given.'])]
    #[TestWith([['--method=GE T', 'https://example.com/'], '--method must be an HTTP method, "GE T" given.'])]
    #[TestWith([['--timeout=0', 'https://example.com/'], '--timeout must be a positive number of seconds, "0" given.'])]
    #[TestWith([['--interval=-1', 'https://example.com/'], '--interval must be a positive number of seconds, "-1" given.'])]
    #[TestWith([['--verbose', 'https://example.com/'], 'Unknown option "--verbose".'])]
    public function testUsageErrorsAreReported(array $arguments, string $error): void
    {
        [$code, $stderr, $stdout] = $this->check($arguments);

        self::assertSame(1, $code);
        self::assertStringStartsWith($error."\n\nUsage: scaleway-check", $stderr);
        self::assertSame('', $stdout);
    }

    public function testHelpPrintsTheUsage(): void
    {
        [$code, $stderr, $stdout] = $this->check(['--help']);

        self::assertSame([0, ''], [$code, $stderr]);
        self::assertStringStartsWith('Usage: scaleway-check', $stdout);
    }

    public function testFunctionIsResolvedToItsDomain(): void
    {
        [$code, $stderr] = $this->check(['--function=api', '--timeout=0.1', '/health']);

        self::assertSame(1, $code);
        self::assertStringStartsWith('Deployment check of https://127.0.0.1:1/health failed', $stderr);
        self::assertSame("function namespace list -o json\nfunction function list name=api -o json\n", file_get_contents($this->state.'/scw-calls'));
    }

    public function testRegionIsPassedToScw(): void
    {
        $this->check(['--function=api', '--region=nl-ams', '--timeout=0.1', '/health']);

        self::assertSame("function namespace list region=nl-ams -o json\nfunction function list name=api region=nl-ams -o json\n", file_get_contents($this->state.'/scw-calls'));
    }

    public function testFunctionNamesAreComparedExactly(): void
    {
        $this->scenario(['functions' => [['name' => 'api-staging'] + self::FUNCTION]]);

        self::assertSame([1, "No function named \"api\".\n", ''], $this->check(['--function=api', '/health']));
    }

    public function testSeveralMatchesListTheCandidates(): void
    {
        $this->scenario([
            'namespaces' => [['id' => 'ns-1', 'name' => 'prod'], ['id' => 'ns-2', 'name' => 'staging']],
            'functions' => [self::FUNCTION, ['id' => 'fn-2', 'namespace_id' => 'ns-2', 'domain_name' => 'staging.example'] + self::FUNCTION],
        ]);

        self::assertSame([1, <<<'TXT'
            2 functions are named "api": narrow the lookup with --namespace or --region, or pass the URL.
              api  namespace prod  fr-par  127.0.0.1:1
              api  namespace staging  fr-par  staging.example

            TXT, ''], $this->check(['--function=api', '/health']));
    }

    public function testNamespaceNarrowsTheLookup(): void
    {
        $this->scenario([
            'namespaces' => [['id' => 'ns-1', 'name' => 'prod'], ['id' => 'ns-2', 'name' => 'staging']],
            'functions' => [self::FUNCTION, ['id' => 'fn-2', 'namespace_id' => 'ns-2', 'domain_name' => 'staging.example'] + self::FUNCTION],
        ]);

        self::assertStringStartsWith('Deployment check of https://staging.example/health failed', $this->check(['--function=api', '--namespace=staging', '--timeout=0.1', '/health'])[1]);
        self::assertSame([1, "No function named \"api\" in the namespace \"dev\".\n", ''], $this->check(['--function=api', '--namespace=dev', '/health']));
    }

    public function testFunctionIsWaitedForUntilReady(): void
    {
        $this->scenario(['functions' => [['status' => 'pending'] + self::FUNCTION], 'statuses' => ['pending', 'ready']]);

        [$code, $stderr] = $this->check(['--function=api', '--interval=0.05', '--timeout=0.5', '/health']);

        self::assertSame(1, $code);
        self::assertStringStartsWith('Deployment check of https://127.0.0.1:1/health failed', $stderr);
        self::assertStringEndsWith("function function get fn-1 region=fr-par -o json\nfunction function get fn-1 region=fr-par -o json\n", (string) file_get_contents($this->state.'/scw-calls'));
    }

    public function testFunctionNotReadyWithinTheTimeoutFails(): void
    {
        $this->scenario(['functions' => [['status' => 'pending'] + self::FUNCTION], 'statuses' => ['pending']]);

        self::assertSame([1, "The function \"api\" was not ready within 0.2s (last status \"pending\").\n", ''], $this->check(['--function=api', '--interval=0.05', '--timeout=0.2', '/health']));
    }

    public function testFunctionInErrorFailsAtOnce(): void
    {
        $this->scenario(['functions' => [['status' => 'error', 'error_message' => 'image build failed'] + self::FUNCTION]]);

        self::assertSame([1, "The function \"api\" is in error: image build failed\n", ''], $this->check(['--function=api', '/health']));
    }

    public function testFailingScwIsReported(): void
    {
        $this->scenario(['fails' => 'permission denied']);

        self::assertSame([1, "\"scw function namespace list\" failed:\npermission denied\n", ''], $this->check(['--function=api', '/health']));
    }

    public function testMissingScwIsReported(): void
    {
        unlink($this->path.'/scw');

        self::assertStringStartsWith('The scw CLI is not in the PATH', $this->check(['--function=api', '/health'])[1]);
    }

    public function testMissingCurlIsReported(): void
    {
        self::assertSame([1, "The curl PHP extension is required: install or enable ext-curl.\n", ''], $this->check([self::$origin.'/status/200'], [], ['-d', 'disable_functions=curl_init']));
    }

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $env
     * @param list<string>          $phpOptions
     *
     * @return array{int, string, string} exit code, stderr and stdout
     */
    private function check(array $arguments, array $env = [], array $phpOptions = []): array
    {
        $process = proc_open(
            [\PHP_BINARY, ...$phpOptions, __DIR__.'/../bin/scaleway-check', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['PATH' => $this->path, 'CHECK_STATE_DIR' => $this->state] + $env,
        );
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $stderr, $stdout];
    }

    /**
     * @param array<string, mixed> $scenario
     */
    private function scenario(array $scenario): void
    {
        file_put_contents($this->state.'/scenario.json', json_encode($scenario));
    }

    private static function temporaryDirectory(): string
    {
        $directory = sys_get_temp_dir().'/scaleway-check-'.bin2hex(random_bytes(4));
        mkdir($directory);

        return (string) realpath($directory);
    }
}
