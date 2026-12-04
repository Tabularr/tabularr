<?php

declare(strict_types=1);

namespace Tests\Integration\Deployment;

use App\Core\Process\ProcessEnvironment;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * bin/check-port.php run against a port this test holds.
 *
 * The Linux packages run the check as root in a log folder the service account owns, so
 * `--no-log` must keep every byte on the console. The plain run is the control that shows
 * the same report does reach the log files.
 */
final class CheckPortScriptTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string REPO_ROOT = __DIR__ . '/../../..';

    /** @var resource|null */
    private $listener = null;

    protected function tearDown(): void
    {
        if (is_resource($this->listener)) {
            fclose($this->listener);
        }
        parent::tearDown();
    }

    public function testNoLogReportsAHeldPortAndWritesNothingUnderTheDataRoot(): void
    {
        $root = $this->dataRoot();
        $port = $this->holdAPort();

        [$code, $output] = $this->check($root, $port, ['--no-log']);

        self::assertSame(3, $code, $output);
        self::assertStringContainsString((string) $port, $output);
        self::assertSame([], glob($root . '/logs/*'), 'The check wrote a log file under the data root.');
        self::assertFileDoesNotExist($root . '/runtime/boot-error.log');
    }

    public function testWithoutNoLogTheSameReportReachesTheLogFolder(): void
    {
        $root = $this->dataRoot();
        $port = $this->holdAPort();

        [$code, $output] = $this->check($root, $port, []);

        self::assertSame(3, $code, $output);
        self::assertNotSame([], glob($root . '/logs/*'));
    }

    /** A data root whose config.json leaves the log folder at its default, `logs/`. */
    private function dataRoot(): string
    {
        $root = $this->createTemporaryDirectory('check-port');
        mkdir($root . '/logs');
        file_put_contents($root . '/config.json', json_encode(['global_config' => ['log_dir' => '']], JSON_THROW_ON_ERROR));

        return $root;
    }

    private function holdAPort(): int
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        self::assertIsResource($listener, $errorMessage ?? "stream_socket_server failed with {$errorCode}.");
        $this->listener = $listener;
        $name = (string) stream_socket_get_name($listener, false);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    /**
     * The held port is passed as the web port, so one listener answers for the whole check.
     *
     * @param list<string> $arguments
     * @return array{int, string}
     */
    private function check(string $root, int $port, array $arguments): array
    {
        $environment = ProcessEnvironment::forChild(['TABULARR_DATA_DIR' => $root]);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $process = proc_open(
            [PHP_BINARY, self::REPO_ROOT . '/bin/check-port.php', '--web-port=' . $port, ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment->getValue(),
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }
}
