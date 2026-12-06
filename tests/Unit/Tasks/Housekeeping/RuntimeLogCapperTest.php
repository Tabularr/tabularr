<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Housekeeping;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\DirectoryTools;
use App\Tasks\Housekeeping\RuntimeLogCapper;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The backstop for the raw stdout logs under the runtime directory.
 *
 * {@see \App\Core\Logging\ConsoleOutput} is what actually stops these growing; this only
 * has to be true when that fails. The property worth pinning is that it TRUNCATES rather
 * than unlinks or renames. A detached child holds the file open for hours, and on POSIX
 * a rename takes the writer's descriptor with it, leaving the replacement empty forever
 * while the renamed file keeps growing.
 */
final class RuntimeLogCapperTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = $this->createTemporaryDirectory('runtimecap') . '/runtimecap';
        mkdir($this->root . '/runtime/background', 0777, true);
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
        parent::tearDown();
    }

    /** The capper names the log of the webhook jobs as their launcher writes it, which a task cannot import. */
    public function testTheWebhookJobLogIsTheOneItsLauncherWrites(): void
    {
        self::assertSame(\App\Web\Setup\SetupWebhookJobLauncher::LOG_FILE, RuntimeLogCapper::SETUP_WEBHOOK_JOB_LOG);
    }

    public function testAnOversizedRuntimeLogIsTruncatedInPlace(): void
    {
        $log = $this->writeLog('runtime/worker-bootstrap.log', SettingsRegistry::RUNTIME_LOG_MAX_BYTES + 1024);

        $result = $this->capper()->run();

        self::assertTrue($result->isSuccess());
        self::assertFileExists($log, 'The file must survive — a live child owns this descriptor.');
        self::assertSame(0, filesize($log));
        self::assertGreaterThan(0, $result->getValue(), 'The reclaimed byte count is the return value.');
    }

    /** A log below the cap is left completely alone. This is not a log rotator. */
    public function testALogUnderTheCapIsUntouched(): void
    {
        $log = $this->writeLog('runtime/worker-bootstrap.log', 1024);

        self::assertTrue($this->capper()->run()->isSuccess());

        self::assertSame(1024, filesize($log));
    }

    public function testTheExactCapSurvivesAndLaterOversizedLogsAddTheirReclaimedBytes(): void
    {
        $cap = SettingsRegistry::RUNTIME_LOG_MAX_BYTES;
        $exact = $this->writeLog('runtime/worker-bootstrap.log', $cap);
        $first = $this->writeLog('runtime/background/background-runner.log', $cap + 11);
        $second = $this->writeLog('runtime/migrate.log', $cap + 23);

        $result = $this->capper()->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(2 * $cap + 34, $result->getValue());
        self::assertSame($cap, filesize($exact));
        self::assertSame(0, filesize($first));
        self::assertSame(0, filesize($second));
    }

    /** Every redirect target is covered, not just the famous one. */
    public function testEveryRawRedirectTargetIsCapped(): void
    {
        $worker = $this->writeLog('runtime/worker-bootstrap.log', SettingsRegistry::RUNTIME_LOG_MAX_BYTES + 1);
        $background = $this->writeLog('runtime/background/background-runner.log', SettingsRegistry::RUNTIME_LOG_MAX_BYTES + 1);
        $migrate = $this->writeLog('runtime/migrate.log', SettingsRegistry::RUNTIME_LOG_MAX_BYTES + 1);
        $embeddedText = $this->writeLog('runtime/embedded-text-extract.log', SettingsRegistry::RUNTIME_LOG_MAX_BYTES + 1);

        self::assertTrue($this->capper()->run()->isSuccess());

        self::assertSame(0, filesize($worker));
        self::assertSame(0, filesize($background));
        self::assertSame(0, filesize($migrate));
        self::assertSame(0, filesize($embeddedText));
    }

    /**
 * Only the named files. The runtime directory also holds state. The database
 * epoch, the power-intent marker, the boot latch. And a rule written as
 * "runtime/*.log" would eventually reach something nobody meant it to.
 */
    public function testAnUnrelatedRuntimeFileIsNeverTruncated(): void
    {
        $other = $this->writeLog('runtime/something-else.log', SettingsRegistry::RUNTIME_LOG_MAX_BYTES + 1);

        self::assertTrue($this->capper()->run()->isSuccess());

        self::assertGreaterThan(0, filesize($other), 'Only the named redirect targets are capped.');
    }

    /** Windows per-job bootstrap logs expire on age; one per job would grow forever. */
    public function testExpiredPerJobBootstrapLogsAreDeleted(): void
    {
        mkdir($this->root . '/runtime/task-worker', 0777, true);
        $old = $this->root . '/runtime/task-worker/worker-101.log';
        $fresh = $this->root . '/runtime/task-worker/worker-102.log';
        file_put_contents($old, 'old');
        file_put_contents($fresh, 'fresh');
        touch($old, time() - SettingsRegistry::WORKER_BOOTSTRAP_LOG_TTL_SECONDS - 3600);

        self::assertTrue($this->capper()->run()->isSuccess());

        self::assertFileDoesNotExist($old);
        self::assertFileExists($fresh, 'A recent job log may still be read by the reaper.');
    }

    /**
     * On Windows a child writes to a `.part` file of its own beside its log, which the
     * `cmd.exe` that started it appends to the log when the child ends. A cancelled task ends
     * that `cmd.exe` with the rest of its tree, so the file stays, and an old one is deleted
     * like an old job log. A recent one may belong to a child that still runs.
     */
    public function testExpiredOutputFilesBesideTheLogsAreDeleted(): void
    {
        mkdir($this->root . '/runtime/task-worker', 0777, true);
        $old = [
            $this->root . '/runtime/task-worker/worker-101.log.0123456789abcdef.part',
            $this->root . '/runtime/' . RuntimeLogCapper::SETUP_WEBHOOK_JOB_LOG . '.fedcba9876543210.part',
        ];
        $fresh = $this->root . '/runtime/task-worker/worker-102.log.00112233aabbccdd.part';
        foreach ([...$old, $fresh] as $path) {
            file_put_contents($path, 'output');
        }
        foreach ($old as $path) {
            touch($path, time() - SettingsRegistry::WORKER_BOOTSTRAP_LOG_TTL_SECONDS - 3600);
        }

        self::assertTrue($this->capper()->run()->isSuccess());

        foreach ($old as $path) {
            self::assertFileDoesNotExist($path);
        }
        self::assertFileExists($fresh, 'A recent output file may belong to a child that still runs.');
    }

    /** Nothing to do is a success, not a failure. A fresh install has none of these. */
    public function testAnEmptyRuntimeDirectoryIsASuccess(): void
    {
        $result = $this->capper()->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
    }

    private function capper(): RuntimeLogCapper
    {
        $logger = self::createStub(LoggerInterface::class);

        return new RuntimeLogCapper(new DirectoryTools($logger), $logger);
    }

    private function writeLog(string $relative, int $bytes): string
    {
        $path = $this->root . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, str_repeat('x', $bytes));

        return $path;
    }
}
