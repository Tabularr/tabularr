<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Web\Services\ChangedFolderScanLock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** {@see ChangedFolderScanLock} runs the work it is given under a lock file in the runtime directory. */
final class ChangedFolderScanLockTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private static function isFree(string $path): bool
    {
        $probe = fopen($path, 'c');
        self::assertIsResource($probe);
        $free = flock($probe, LOCK_EX | LOCK_NB);
        fclose($probe);

        return $free;
    }

    public function testRunsTheWorkHoldingTheLockAndLetsItGo(): void
    {
        $path = $this->createTemporaryDirectory('changed-folder-scan') . '/runtime/' . ChangedFolderScanLock::FILE_NAME;
        $freeDuringWork = null;

        (new ChangedFolderScanLock($path))->run(static function () use ($path, &$freeDuringWork): void {
            $freeDuringWork = self::isFree($path);
        });

        self::assertFalse($freeDuringWork, 'Another handle took the lock while the work ran.');
        self::assertTrue(self::isFree($path), 'The lock outlived the work.');
    }

    /** Work that throws lets the lock go, or every later check would wait for it. */
    public function testWorkThatThrowsLetsTheLockGo(): void
    {
        $path = $this->createTemporaryDirectory('changed-folder-scan') . '/' . ChangedFolderScanLock::FILE_NAME;
        $work = self::createStub(\Countable::class);
        $work->method('count')->willThrowException(new \RuntimeException('the work failed'));
        $this->expectExceptionMessage('the work failed');

        try {
            (new ChangedFolderScanLock($path))->run(static function () use ($work): void {
                $work->count();
            });
        } finally {
            self::assertTrue(self::isFree($path));
        }
    }
}
