<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Libraries;

use App\Library\Libraries\LibraryEditLock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class LibraryEditLockTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;

    protected function setUp(): void
    {
        // The lock makes its folder, so the case names one inside a folder that lasts for the test.
        $this->dir = $this->createTemporaryDirectory('library-edit-lock') . '/runtime';
    }

    /** The work runs while the lock is held, its value is handed back, and the lock is let go after it. */
    public function testTheWorkRunsHoldingTheLockAndLetsItGoAfter(): void
    {
        $lock = LibraryEditLock::in($this->dir . '/');

        $heldDuring = $lock->hold(fn(): bool => $this->isHeld());

        self::assertTrue($heldDuring);
        self::assertFalse($this->isHeld());
        self::assertFileExists($this->dir . '/' . LibraryEditLock::FILE_NAME);
    }

    /** A lock file that cannot be opened runs the work unlocked rather than refusing it. */
    public function testALockFileThatCannotBeOpenedRunsTheWorkUnlocked(): void
    {
        mkdir($this->dir . '/' . LibraryEditLock::FILE_NAME, 0775, true);
        try {
            self::assertSame('saved', @LibraryEditLock::in($this->dir)->hold(static fn(): string => 'saved'));
        } finally {
            rmdir($this->dir . '/' . LibraryEditLock::FILE_NAME);
        }
    }

    /** Whether a holder has the lock, which a second handle on its file shows. */
    private function isHeld(): bool
    {
        $handle = fopen($this->dir . '/' . LibraryEditLock::FILE_NAME, 'c');
        self::assertNotFalse($handle);
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                return true;
            }
            flock($handle, LOCK_UN);

            return false;
        } finally {
            fclose($handle);
        }
    }
}
