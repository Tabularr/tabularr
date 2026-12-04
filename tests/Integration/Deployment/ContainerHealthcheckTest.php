<?php

declare(strict_types=1);

namespace Tests\Integration\Deployment;

use App\Core\Process\ProcessEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * deploy/docker/healthcheck.php against a server that answers `/api/health` the way the app
 * does in each gate state.
 *
 * The app answers 503 while it waits for a person, with a body that says why. The check
 * names that reason, while a migration that is running answers 200 and stays healthy. A 503
 * whose body is not the app's is reported by its status code.
 */
final class ContainerHealthcheckTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{0: int, 1: string, 2: int, 3: string, 4?: string, 5?: bool, 6?: string}> */
    public static function gateStates(): iterable
    {
        yield 'serving'           => [200, 'idle', 0, ''];
        yield 'migrating'         => [200, 'running', 0, ''];
        yield 'a failed step'     => [503, 'failed', 1, 'Tabularr is waiting for you, because a database update failed. Open it to see what to do.'];
        yield 'a database too old' => [503, 'too_old', 1, 'Tabularr is waiting for you, because the database is older than this release updates.'];
        yield 'a newer database'  => [503, 'too_new', 1, 'Tabularr is waiting for you, because the database comes from a newer release of Tabularr.'];
        yield 'a data folder the app cannot use' => [503, 'idle', 1, 'Tabularr cannot use its data folder. Settings → Status names the folder and the cause.', 'failed'];
        yield 'a config that is too new' => [503, 'config_incompatible', 1, 'Tabularr is not serving (config_incompatible). Open it to see what to do.'];
        yield 'a config saved with a byte order mark' => [200, 'idle', 0, '', 'ok', true];
        yield 'a 503 from something else' => [503, 'failed', 1, 'Tabularr answered with HTTP 503 at http://127.0.0.1:', 'ok', false, 'another-app'];
    }

    #[DataProvider('gateStates')]
    public function testTheCheckFailsOnlyOnAGateThatWaitsForAPerson(int $code, string $status, int $exitCode, string $reason, string $storage = 'ok', bool $byteOrderMark = false, string $service = 'tabularr'): void
    {
        $root = $this->createTemporaryDirectory('healthcheck');
        $port = $this->freePort();
        // A byte order mark the check could not read would send it to the default port, where nothing answers.
        file_put_contents($root . '/config.json', ($byteOrderMark ? "\xEF\xBB\xBF" : '') . json_encode(['global_config' => ['server.port' => $port]], JSON_THROW_ON_ERROR));
        mkdir($root . '/web');
        file_put_contents(
            $root . '/web/index.php',
            '<?php http_response_code(' . $code . '); header("Content-Type: application/json"); echo json_encode(["ok" => ' . var_export($code === 200, true)
            . ', "service" => ' . var_export($service, true) . ', "status" => '
            . var_export($status, true) . ', "storage" => ' . var_export($storage, true) . ']);',
        );

        $server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root . '/web', $root . '/web/index.php'],
            [1 => ['file', $root . '/server.out', 'w'], 2 => ['file', $root . '/server.err', 'w']],
            $pipes,
        );
        self::assertIsResource($server);

        try {
            $this->waitForPort($port);
            [$exit, $stdout, $stderr] = $this->runCheck($root);
        } finally {
            proc_terminate($server);
            proc_close($server);
        }

        self::assertSame($exitCode, $exit, $stderr);
        self::assertSame('', $stdout, 'The check prints nothing to stdout, a deprecation notice included.');
        if ($reason === '') {
            self::assertSame('', $stderr);

            return;
        }
        self::assertStringContainsString($reason, $stderr);
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function parks(): iterable
    {
        yield 'a refused start' => ['refused', 'Tabularr did not start. Fix what the container\'s log names, then restart the container.'];
        yield 'a shutdown from the menu' => ['shutdown', 'Tabularr was shut down from its menu. Restart the container to start it.'];
    }

    /** A parked container is unhealthy at once, with no wait for an answer. */
    #[DataProvider('parks')]
    public function testAParkedContainerIsUnhealthyAtOnce(string $why, string $reason): void
    {
        $root = $this->createTemporaryDirectory('healthcheck-parked');
        $this->writeProcess($root, 1, ['/usr/bin/tini', '--', '/app/deploy/docker/entrypoint.sh']);
        $this->writeProcess($root, 7, ['/bin/sh', '/app/deploy/docker/entrypoint.sh', 'parked', $why]);
        file_put_contents($root . '/config.json', json_encode(['global_config' => ['server.port' => $this->freePort()]], JSON_THROW_ON_ERROR));

        $started = microtime(true);
        [$exit, $stdout, $stderr] = $this->runCheck($root, 60);

        self::assertSame(1, $exit);
        self::assertSame('', $stdout);
        self::assertSame('healthcheck: ' . $reason . "\n", $stderr);
        self::assertLessThan(30, microtime(true) - $started, 'The park is known without waiting for an answer.');
    }

    /** A process that only holds the word is not a park, so the silence is waited out and reported. */
    public function testSilenceIsReportedAfterItsPatience(): void
    {
        $root = $this->createTemporaryDirectory('healthcheck-silent');
        $this->writeProcess($root, 1, ['/usr/bin/tini', '--', '/app/deploy/docker/entrypoint.sh']);
        $this->writeProcess($root, 9, ['grep', 'parked']);
        $port = $this->freePort();
        file_put_contents($root . '/config.json', json_encode(['global_config' => ['server.port' => $port]], JSON_THROW_ON_ERROR));

        [$exit, $stdout, $stderr] = $this->runCheck($root);

        self::assertSame(1, $exit);
        self::assertSame('', $stdout);
        self::assertSame("healthcheck: Tabularr does not answer at http://127.0.0.1:{$port}/api/health\n", $stderr);
    }

    /** @return iterable<string, array{0: mixed, 1: string}> */
    public static function configuredPorts(): iterable
    {
        yield 'a port of its own' => [8181, "8181\n"];
        yield 'none' => [null, "7676\n"];
        yield 'one out of range' => [70000, "7676\n"];
    }

    /**
     * The entrypoint names the port Tabularr listens on inside the container from this answer, so it
     * reads config.json as the check does and asks nothing.
     */
    #[DataProvider('configuredPorts')]
    public function testThePortArgumentPrintsThePortItWouldAsk(mixed $configured, string $expected): void
    {
        $root = $this->createTemporaryDirectory('healthcheck-port');
        $global = $configured === null ? [] : ['server.port' => $configured];
        file_put_contents($root . '/config.json', json_encode(['global_config' => $global], JSON_THROW_ON_ERROR));

        $started = microtime(true);
        [$exit, $stdout, $stderr] = $this->runCheck($root, 30, ['--port']);

        self::assertSame(0, $exit, $stderr);
        self::assertSame($expected, $stdout);
        self::assertSame('', $stderr);
        self::assertLessThan(10, microtime(true) - $started, 'Nothing answers on that port, so a wait means it asked.');
    }

    /** A server that comes up while the check waits is healthy. */
    public function testASlowStartIsWaitedFor(): void
    {
        $root = $this->createTemporaryDirectory('healthcheck-slow');
        $port = $this->freePort();
        file_put_contents($root . '/config.json', json_encode(['global_config' => ['server.port' => $port]], JSON_THROW_ON_ERROR));
        file_put_contents($root . '/slow.php', '<?php usleep(1500000);'
            . '$server = stream_socket_server("tcp://127.0.0.1:' . $port . '");'
            . '$client = stream_socket_accept($server, 30); fread($client, 4096);'
            . 'fwrite($client, "HTTP/1.0 200 OK\r\n\r\n{}"); fclose($client);');
        $server = proc_open([PHP_BINARY, $root . '/slow.php'], [1 => ['file', $root . '/slow.out', 'w'], 2 => ['file', $root . '/slow.err', 'w']], $pipes);
        self::assertIsResource($server);

        try {
            [$exit, , $stderr] = $this->runCheck($root, 30);
        } finally {
            proc_terminate($server);
            proc_close($server);
        }

        self::assertSame(0, $exit, $stderr);
    }

    /** @param list<string> $arguments */
    private function writeProcess(string $root, int $pid, array $arguments): void
    {
        mkdir($root . '/proc/' . $pid, 0o777, true);
        file_put_contents($root . '/proc/' . $pid . '/cmdline', implode("\0", $arguments) . "\0");
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string, string}
     */
    private function runCheck(string $dataRoot, int $patienceSeconds = 1, array $arguments = []): array
    {
        $environment = ProcessEnvironment::forChild([
            'TABULARR_DATA_DIR'                 => $dataRoot,
            'APP_HEALTHCHECK_PATIENCE' => (string) $patienceSeconds,
            'APP_HEALTHCHECK_PROC'     => $dataRoot . '/proc',
        ]);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $check = proc_open(
            // No php.ini, so a notice the host's ini raises at startup is not the check's, and
            // every notice shown, as the image's PHP shows them, so a deprecation is output.
            // URL reads are off, as the image's php.ini sets them.
            [PHP_BINARY, '-n', '-d', 'error_reporting=-1', '-d', 'display_errors=1', '-d', 'allow_url_fopen=0', dirname(__DIR__, 3) . '/deploy/docker/healthcheck.php', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment->getValue(),
        );
        self::assertIsResource($check);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($check), $stdout, $stderr];
    }

    private function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    private function waitForPort(int $port): void
    {
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $connection = @fsockopen('127.0.0.1', $port, $errorCode, $errorMessage, 0.2);
            if (is_resource($connection)) {
                fclose($connection);

                return;
            }
            usleep(50_000);
        }

        self::fail('The stand-in server did not listen on port ' . $port . '.');
    }
}
