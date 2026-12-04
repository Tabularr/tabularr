<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Backup\BackupRunLock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A running backup holds the lock, and a settle runs only when no backup holds it. Each call
 * opens the file anew, so two calls in one process stand for two processes, as `flock()`
 * locks an open file and not a process.
 */
final class BackupRunLockTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private BackupRunLock $lock;

    protected function setUp(): void
    {
        $this->lock = BackupRunLock::in($this->createTemporaryDirectory('backup-run-lock') . '/runtime');
    }

    public function testASettleRunsWhenNoBackupRuns(): void
    {
        self::assertSame('settled', $this->lock->whenNoneRuns(static fn(): string => 'settled'));
    }

    public function testASettleWaitsForNoBackupThatRuns(): void
    {
        $lock = $this->lock;
        $settled = $lock->whileRunning(static fn(): ?string => $lock->whenNoneRuns(static fn(): string => 'settled'));

        self::assertNull($settled, 'A settle ran while a backup held the lock.');
    }

    public function testTwoBackupsRunAtOnce(): void
    {
        $lock = $this->lock;

        self::assertSame('both', $lock->whileRunning(static fn(): string => $lock->whileRunning(static fn(): string => 'both')));
    }

    public function testABackupThatEndsFreesTheLockEvenWhenItFails(): void
    {
        $this->expectException(\DivisionByZeroError::class);
        try {
            $this->lock->whileRunning(static fn(): int => intdiv(1, 0));
        } finally {
            self::assertSame('settled', $this->lock->whenNoneRuns(static fn(): string => 'settled'));
        }
    }
}
