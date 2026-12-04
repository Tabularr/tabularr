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

    /** A lock file that cannot be created runs the count unlocked rather than failing the page. */
    public function testAnUnopenableLockFileRunsTheCountUnlocked(): void
    {
        $file = $this->directory . '/not-a-folder';
        self::assertNotFalse(file_put_contents($file, ''));

        self::assertSame(5, (new FolderCountLock($file))->run('view one', static fn(): int => 5));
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
