<?php

declare(strict_types=1);

namespace Tests\Support\Process;

/**
 * Waits until Windows has freed the file lock of a process a test ended.
 *
 * Windows frees the locks of an ended process on its own, and says in the documentation of
 * `LockFile` that the time this takes depends on the available system resources. So on a busy
 * computer the lock can still be held for a moment after the process is gone, and a test that asks
 * about the lock at once is told that the ended process holds it. Linux and macOS free the lock
 * before the end of the process can be seen, so there is nothing to wait for there.
 */
final class LockOfAnEndedProcess
{
    /** After this the lock counts as held for good, and the test's own assertion says so. */
    private const float MOST_SECONDS = 60.0;

    public static function awaitFreed(string $path): void
    {
        $handle = fopen($path, 'r+');
        if ($handle === false) {
            throw new \RuntimeException('Could not open the lock file ' . $path . '.');
        }
        $until = hrtime(true) / 1e9 + self::MOST_SECONDS;
        while (!flock($handle, LOCK_EX | LOCK_NB) && hrtime(true) / 1e9 < $until) {
            usleep(5_000);
        }
        // Closing the handle gives the lock back.
        fclose($handle);
    }
}
