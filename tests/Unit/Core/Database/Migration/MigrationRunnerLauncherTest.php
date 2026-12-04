<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration;

use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationRunnerLauncher;
use App\Core\Database\Migration\MigrationRunnerStartClaim;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The two answers {@see MigrationRunnerLauncher::ensureRunning()} gives without spawning a
 * runner. The spawn itself starts a real process, which a unit test does not do.
 */
final class MigrationRunnerLauncherTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('migration-runner-launcher');
    }

    public function testARunnerStartedInsideTheWindowIsNotStartedAgain(): void
    {
        $claim = new MigrationRunnerStartClaim($this->root . '/started', 15);
        self::assertNull($claim->claim(time()));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('info');

        $result = (new MigrationRunnerLauncher($logger, new MigrationLock($this->root . '/migration.lock'), $claim))
            ->ensureRunning();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertStringContainsString('has not taken the migration lock yet', $result->getMessage());
    }

    public function testAHeldLockLeavesTheStartRecordAlone(): void
    {
        $lockPath = $this->root . '/migration.lock';
        $holder = fopen($lockPath, 'c');
        self::assertIsResource($holder);
        self::assertTrue(flock($holder, LOCK_EX));

        try {
            $claim = new MigrationRunnerStartClaim($this->root . '/started', 15);
            $result = (new MigrationRunnerLauncher(
                self::createStub(LoggerInterface::class),
                new MigrationLock($lockPath),
                $claim,
            ))->ensureRunning();

            self::assertTrue($result->isSuccess());
            self::assertSame('A migration runner is already active.', $result->getMessage());
            self::assertFileDoesNotExist(
                $this->root . '/started',
                'A running runner is answered by the lock, and recording a start would delay its replacement.',
            );
        } finally {
            flock($holder, LOCK_UN);
            fclose($holder);
        }
    }
}
