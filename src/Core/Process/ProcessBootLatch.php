<?php

declare(strict_types=1);

namespace App\Core\Process;

/**
 * Grants one claim per operating-system process, using a marker file.
 *
 * A static bool would not do. FrankenPHP worker mode is one process running many PHP
 * threads, and each thread executes `web/index.php` from the top with its own copy of every
 * PHP global: its own statics, its own container and its own `$GLOBALS`. It is the property
 * behind {@see \App\Core\Diagnostics\AppMemoryProbe}'s per-thread arena figure, and it means a
 * `static bool $done` deduplicates nothing across the pool, so a `worker num 2` deployment
 * would log its startup banner twice and a larger pool once per thread. Threads share a PID,
 * so the PID is the identity a durable marker keys on.
 *
 * The one-request-per-execution runtimes fall out correctly. PHP's built-in dev server and
 * FrankenPHP's classic mode both re-execute the entry script inside a long-lived process, so
 * the second request finds its own PID in the marker and the banner does not repeat.
 * Restarting the server changes the PID and the banner appears again, which is when an
 * operator wants it.
 *
 * The failure direction is to claim rather than suppress. Every path that cannot establish
 * the marker, whether an unwritable directory, a locked file or a PID PHP would not report,
 * returns true. A banner printed twice is noise, and a banner that never prints is a boot
 * diagnostic the operator was told to expect and cannot find.
 *
 * PID reuse after a restart can suppress one banner. It needs the new process to land on the
 * exact PID of the one that wrote the marker, and it costs one log block, which is cheaper
 * than carrying a liveness check.
 *
 * {@see claimAs()} keys the same marker on any identity, which
 * {@see \App\Core\Lifecycle\LaunchLatch} uses for one claim per launch.
 */
final class ProcessBootLatch
{
    public function __construct(
        private readonly string $markerPath,
    ) {}

    /**
     * Claims the once-per-process slot.
     *
     * @param int $pid This process's ID, normally from {@see getmypid()}.
     * @return bool True for the first caller in this process, and false afterwards.
     */
    public function claim(int $pid): bool
    {
        if ($pid < 1) {
            // There is no usable identity to record, so the claim succeeds.
            return true;
        }

        return $this->claimAs((string) $pid);
    }

    /**
     * The process ID the marker records, which is the web server's, because the web server is the
     * process that claims the slot when it logs its startup banner, or null when the marker holds
     * no process ID.
     */
    public function claimedPid(): ?int
    {
        $recorded = @file_get_contents($this->markerPath);
        if (!is_string($recorded) || preg_match('/^\d+$/D', trim($recorded)) !== 1) {
            return null;
        }
        $pid = (int) trim($recorded);

        return $pid > 0 ? $pid : null;
    }

    /**
     * Claims the slot for `$identity`.
     *
     * @return bool True unless the marker already records `$identity`.
     */
    public function claimAs(string $identity): bool
    {
        $directory = dirname($this->markerPath);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            return true;
        }

        // 'c+' creates the file when it is absent and never truncates on open, so the
        // existing PID survives long enough to be compared under the lock.
        $handle = @fopen($this->markerPath, 'c+');
        if ($handle === false) {
            return true;
        }

        try {
            if (!@flock($handle, LOCK_EX)) {
                return true;
            }

            $recorded = trim((string) stream_get_contents($handle));
            if ($recorded === $identity) {
                return false;
            }

            @ftruncate($handle, 0);
            @rewind($handle);
            @fwrite($handle, $identity);
            @fflush($handle);

            return true;
        } finally {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }
}
