<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\DatabaseRecoveryLock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** {@see DatabaseRecoveryLock} runs the work it is given under a lock file in the runtime directory. */
final class DatabaseRecoveryLockTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testRunsTheWorkAndReturnsItsValueHoldingTheLock(): void
    {
        $runtime = $this->createTemporaryDirectory('recovery-lock') . '/runtime';
        $lockPath = $runtime . '/' . DatabaseRecoveryLock::FILE_NAME;

        $heldDuringWork = DatabaseRecoveryLock::in($runtime)->run(static function () use ($lockPath): bool {
            $probe = fopen($lockPath, 'c');
            self::assertIsResource($probe);
            $free = flock($probe, LOCK_EX | LOCK_NB);
            fclose($probe);

            return !$free;
        });

        self::assertTrue($heldDuringWork, 'Another handle cannot take the lock while the work runs.');
        $after = fopen($lockPath, 'c');
        self::assertIsResource($after);
        self::assertTrue(flock($after, LOCK_EX | LOCK_NB), 'The lock is released when the work returns.');
        fclose($after);
    }
}
