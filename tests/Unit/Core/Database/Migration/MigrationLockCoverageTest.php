<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration;

use App\Config\AppDataRoot;
use App\Core\Database\Migration\MigrationLock;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\AwaitsProcessOutput;
use Tests\Support\Process\LockOfAnEndedProcess;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins lock ownership through independent processes and disposable lock files. */
final class MigrationLockCoverageTest extends TestCase
{
    use AwaitsProcessOutput;
    use CreatesTemporaryDirectories;

    /** Every wait here ends on a condition, so this ceiling only decides how long a broken child may hang. */
    private const int CHILD_TIMEOUT_SECONDS = 120;

    private string $path;
    private string|false $previousDataDir;
    /** @var list<Process> */
    private array $children = [];

    protected function setUp(): void
    {
        $root = $this->createTemporaryDirectory('migration-lock-coverage');
        $this->path = $root . '/nested/migration.lock';
        $this->previousDataDir = getenv('TABULARR_DATA_DIR');
        putenv('TABULARR_DATA_DIR=' . $root);
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        foreach ($this->children as $child) {
            $child->stop();
        }
        putenv($this->previousDataDir === false ? 'TABULARR_DATA_DIR' : 'TABULARR_DATA_DIR=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
    }

    public function testDefaultPathUsesThePinnedRuntimeDirectory(): void
    {
        self::assertSame(AppDataRoot::runtimeDir() . '/migration.lock', MigrationLock::atDefaultPath()->path());
    }

    public function testADeadHolderLeavesAnAcquirableFile(): void
    {
        $holder = $this->holder();
        $holder->stop();
        LockOfAnEndedProcess::awaitFreed($this->path);
        $lock = new MigrationLock($this->path);
        try {
            self::assertSame([false, true], [$lock->isHeldByAnother(), $lock->acquire()]);
        } finally {
            $lock->release();
        }
    }

    public function testALiveHolderIsReportedAndItsExitReleasesTheLock(): void
    {
        $holder = $this->holder();
        $lock = new MigrationLock($this->path);
        self::assertTrue($lock->isHeldByAnother());
        $holder->stop();
        LockOfAnEndedProcess::awaitFreed($this->path);
        self::assertFalse($lock->isHeldByAnother());
    }

    public function testNestedInstancesReleaseOnlyAfterTheOuterHolder(): void
    {
        $outer = new MigrationLock($this->path);
        $inner = new MigrationLock($this->path);
        try {
            self::assertSame([true, true, false], [$outer->acquire(), $inner->acquire(), $inner->isHeldByAnother()]);
            $inner->release();
            self::assertFalse($outer->isHeldByAnother());
            self::assertSame('held', $this->probe());
            $outer->release();
            self::assertSame('free', $this->probe());
            $inner->release();
        } finally {
            $inner->release();
            $outer->release();
        }
    }

    public function testAcquireWaitsForTheLiveHolder(): void
    {
        $holder = $this->holder();
        $autoload = dirname(__DIR__, 5) . '/vendor/autoload.php';
        $code = 'require $argv[1]; $lock = new App\Core\Database\Migration\MigrationLock($argv[2]);'
            . 'fwrite(STDOUT, "waiting\n"); fflush(STDOUT); $ok = $lock->acquire();'
            . 'fwrite(STDOUT, $ok ? "acquired" : "failed"); $lock->release();';
        $waiter = new Process([PHP_BINARY, '-r', $code, $autoload, $this->path]);
        $waiter->setTimeout(self::CHILD_TIMEOUT_SECONDS);
        $this->children[] = $waiter;
        $waiter->start();
        $this->awaitOutput($waiter, 'waiting');
        usleep(50000);
        self::assertSame("waiting\n", $waiter->getOutput());
        $holder->stop();
        $waiter->wait();
        self::assertSame("waiting\nacquired", $waiter->getOutput());
    }

    public function testAnUnopenablePathFailsWithoutClaimingOwnership(): void
    {
        $root = $this->createTemporaryDirectory('migration-lock-blocked');
        file_put_contents($root . '/file', 'blocks directory creation');
        foreach ([$root . '/file/migration.lock', $root] as $path) {
            $lock = new MigrationLock($path);
            self::assertSame([false, false], [$lock->acquire(), $lock->isHeldByAnother()]);
            $lock->release();
        }
    }

    /** Starts a holder that remains alive until the test stops it. */
    private function holder(): Process
    {
        $code = 'mkdir(dirname($argv[1]), 0777, true); $h = fopen($argv[1], "c");'
            . 'flock($h, LOCK_EX); fwrite(STDOUT, "ready\n"); fflush(STDOUT); fgets(STDIN);';
        $process = new Process([PHP_BINARY, '-r', $code, $this->path], input: new \Symfony\Component\Process\InputStream());
        $process->setTimeout(self::CHILD_TIMEOUT_SECONDS);
        $this->children[] = $process;
        $process->start();
        $this->awaitOutput($process, 'ready');

        return $process;
    }

    /** Reads ownership without sharing the parent's reentrant depth. */
    private function probe(): string
    {
        $code = '$h = fopen($argv[1], "c"); fwrite(STDOUT, flock($h, LOCK_EX | LOCK_NB) ? "free" : "held");';
        $process = new Process([PHP_BINARY, '-r', $code, $this->path]);
        $process->setTimeout(self::CHILD_TIMEOUT_SECONDS);
        $process->mustRun();

        return $process->getOutput();
    }
}
