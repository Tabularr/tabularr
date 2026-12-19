<?php

declare(strict_types=1);

namespace App\Core\Lifecycle;

use App\Core\Process\ProcessBootLatch;

/**
 * Lets one process of a launch claim a key, so a condition that every process of one start
 * meets is reported by one of them.
 *
 * Every process of a launch inherits the same {@see LaunchId}: the web workers, the
 * background runner and every task worker. A claim records that id in a marker named for the
 * key, through {@see ProcessBootLatch::claimAs()}, and a later claim that finds the same id
 * has lost. A run with no launch id, such as `php -S` in development, claims every time,
 * because nothing says two of its processes belong to one start. A marker that cannot be
 * read or written claims too.
 *
 * {@see once()} runs work once for each launch, such as the database work a web worker's boot
 * does for the launch, which a worker restarted by Release Idle Memory would otherwise repeat.
 */
final class LaunchLatch
{
    /** @param string $directory Where the markers live, under the data root's runtime directory. */
    public function __construct(
        private readonly string $directory,
    ) {}

    /** Whether this process is the first of the current launch to claim `$key`. */
    public function claim(string $key): bool
    {
        $launch = LaunchId::current();
        if ($launch === '') {
            return true;
        }

        return (new ProcessBootLatch($this->directory . '/' . sha1($key)))->claimAs($launch);
    }

    /**
     * Runs `$work` unless it already finished in the current launch, and says whether it ran.
     *
     * The marker stays locked while the work runs, so a process of the same launch that asks
     * meanwhile waits until the work has ended and then skips it, rather than going on as though
     * the work were done. The marker records the launch only when `$work` returns true, so work
     * that failed runs again at the next boot of the same launch. A run with no launch id, and a
     * marker that cannot be opened or locked, run the work every time, which is what every boot
     * did before.
     *
     * @param callable(): bool $work returns whether the work finished
     */
    public function once(string $key, callable $work): bool
    {
        $launch = LaunchId::current();
        if ($launch === '') {
            $work();

            return true;
        }

        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            $work();

            return true;
        }
        // 'c+' creates the file when it is absent and never truncates on open, so the launch it
        // records survives until it is compared under the lock.
        $handle = @fopen($this->directory . '/' . sha1($key), 'c+');
        if ($handle === false) {
            $work();

            return true;
        }

        try {
            if (!@flock($handle, LOCK_EX)) {
                $work();

                return true;
            }
            if (trim((string) stream_get_contents($handle)) === $launch) {
                return false;
            }
            if ($work()) {
                @ftruncate($handle, 0);
                @rewind($handle);
                @fwrite($handle, $launch);
                @fflush($handle);
            }

            return true;
        } finally {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }
}
