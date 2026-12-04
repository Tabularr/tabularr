<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Web\Query\FolderCountLock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * One request at a time counts a view, see {@see FolderCountLock}. Another handle on the view's
 * lock file stands for the other web worker, which opens the file on its own.
 */
final class FolderCountLockTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('folder-count-lock');
    }

    public function testTheCountRunsWhileTheLockIsHeldAndTheLockIsFreeAfterwards(): void
    {
        $lock = new FolderCountLock($this->directory);

        $heldDuringTheCount = $lock->run('view one', fn(): bool => !$this->otherWorkerCanTakeTheLock());

        self::assertTrue($heldDuringTheCount, 'The other worker could count the view while this one counted it.');
        self::assertTrue($this->otherWorkerCanTakeTheLock(), 'The lock stayed held after the count.');
    }

    public function testTheCountsResultIsReturned(): void
    {
        self::assertSame(['files' => 3], (new FolderCountLock($this->directory))->run('view one', static fn(): array => ['files' => 3]));
    }

    /** The lock file of the views stays among a fixed few files however many views are counted. */
    public function testManyViewsShareAFewLockFiles(): void
    {
        $lock = new FolderCountLock($this->directory);
        for ($view = 0; $view < 200; $view++) {
            $lock->run('view ' . $view, static fn(): null => null);
        }

        self::assertLessThanOrEqual(FolderCountLock::STRIPES, count(glob($this->directory . '/folder-count-*.lock') ?: []));
    }

    /**
     * Two different views wait for each other only when their keys share a lock file, so the
     * files are many enough that two views open at once seldom do. "view one" and "view 7" shared
     * one of 16 files.
     */
    public function testTwoViewsWhoseKeysSharedOneOfSixteenFilesDoNotWaitForEachOther(): void
    {
        $lock = new FolderCountLock($this->directory, 0.3);
        $lock->run('view one', static fn(): null => null);
        $files = glob($this->directory . '/folder-count-*.lock') ?: [];
        self::assertCount(1, $files);
        $otherWorker = fopen($files[0], 'c');
        self::assertNotFalse($otherWorker);
        self::assertTrue(flock($otherWorker, LOCK_EX | LOCK_NB));

        try {
            $started = hrtime(true);
            $lock->run('view 7', static fn(): null => null);
            $waited = (hrtime(true) - $started) / 1e9;
        } finally {
            flock($otherWorker, LOCK_UN);
            fclose($otherWorker);
        }

        self::assertLessThan(0.2, $waited, 'A request for another view waited for the count of "view one".');
    }

    /** A lock file that cannot be created runs the count unlocked rather than failing the page. */
    public function testAnUnopenableLockFileRunsTheCountUnlocked(): void
    {
        $file = $this->directory . '/not-a-folder';
        self::assertNotFalse(file_put_contents($file, ''));

        self::assertSame(5, (new FolderCountLock($file))->run('view one', static fn(): int => 5));
    }

    /**
     * A count that never finishes, or a worker that hangs while it holds the lock, keeps the page
     * waiting only for the time limit, after which the request counts the view by itself.
     */
    public function testAWaitForACountThatNeverFinishesEndsAtTheTimeLimit(): void
    {
        $lock = new FolderCountLock($this->directory, 0.3);
        $lock->run('view one', static fn(): null => null);
        $files = glob($this->directory . '/folder-count-*.lock') ?: [];
        self::assertCount(1, $files);
        $otherWorker = fopen($files[0], 'c');
        self::assertNotFalse($otherWorker);
        self::assertTrue(flock($otherWorker, LOCK_EX | LOCK_NB));

        try {
            $started = hrtime(true);
            $counted = $lock->run('view one', static fn(): int => 7);
            $waited = (hrtime(true) - $started) / 1e9;
        } finally {
            flock($otherWorker, LOCK_UN);
            fclose($otherWorker);
        }

        self::assertSame(7, $counted);
        self::assertGreaterThanOrEqual(0.3, $waited, 'The request counted before the time limit while another worker held the lock.');
        self::assertLessThan(2.0, $waited, 'The request kept waiting past the time limit.');
    }

    /** A lock the other worker lets go of within the time limit is taken at once, with no wait for the whole limit. */
    public function testALockReleasedWithinTheTimeLimitIsTakenThen(): void
    {
        $lock = new FolderCountLock($this->directory, 10.0);
        $started = hrtime(true);
        $lock->run('view one', static fn(): null => null);

        self::assertLessThan(1.0, (hrtime(true) - $started) / 1e9);
    }

    private function otherWorkerCanTakeTheLock(): bool
    {
        $files = glob($this->directory . '/folder-count-*.lock') ?: [];
        self::assertCount(1, $files);
        $handle = fopen($files[0], 'c');
        self::assertNotFalse($handle);
        try {
            $taken = flock($handle, LOCK_EX | LOCK_NB);
            if ($taken) {
                flock($handle, LOCK_UN);
            }

            return $taken;
        } finally {
            fclose($handle);
        }
    }
}
