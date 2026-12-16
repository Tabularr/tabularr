<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use Closure;

/**
 * Keeps a minimum gap between consecutive outbound requests that share a key.
 *
 * Plex turns each partial-scan request into queued work, so a burst of them is serviced
 * badly, and spacing the requests is the whole mechanism. It is not a debounce: the first
 * request for a key never waits, and nothing is merged, reordered or dropped.
 *
 * The gap spans processes, because the flood does. Every task runs in its own
 * `bin/task-worker.php`, and `tasks.max_parallel_workers` lets up to four run at once. Deleting
 * twelve titles is twelve jobs, and a burst of watched changes is one scan job per title
 * folder. Timing state held on the instance paces each job against itself and lets the
 * workers flood the server in parallel, pacing the case that never floods and missing the
 * case that does.
 *
 * The instant therefore lives in a file, and the wait happens under an exclusive `flock()`
 * on it. That is the primitive and the reasoning
 * {@see \App\Core\Database\Migration\MigrationLock} uses: the gap has to be observable to a
 * process that shares nothing else with this one, and it has to be released by the operating
 * system if the holder dies mid-request. A value held in memory satisfies neither, and one
 * held in the database would make every notification a write.
 *
 * The lock is held across the wait and the request, so one request per server is in flight
 * machine-wide. That is the point rather than a side effect, because two workers that each
 * waited their turn and then fired together would keep the letter of the gap and none of
 * its purpose.
 *
 * A gap of 0 takes no lock and touches no file. Holding one there would put a queue in front
 * of the setting whose meaning is to not queue these.
 *
 * The failure direction is to pace in this process rather than not at all. A lock file that
 * cannot be created or opened falls back to per-process timing and warns once. Degraded
 * pacing is worth having, and refusing to notify because a lock file could not be opened
 * would turn a permissions problem into a feature that stopped.
 *
 * The waiting is synchronous, which is acceptable because every caller of {@see pace()} runs in
 * a task worker. Nothing on the web request path may pace, and the background runner uses
 * {@see paceNow()}, which does not wait.
 */
final class RequestPacer
{
    /**
     * Timing for keys whose lock file could not be opened, on the degraded path only.
     *
     * @var array<string, int>
     */
    private array $fallbackFinishedAt = [];

    /** @var array<string, true> Keys already warned about, so the warning is one per key. */
    private array $warnedKeys = [];

    /** @var Closure(): int */
    private readonly Closure $now;

    /** @var Closure(int): void */
    private readonly Closure $sleep;

    /**
     * The clock is wall-clock microseconds rather than a monotonic reading.
     *
     * A monotonic counter is the better choice for a duration inside one process and the
     * wrong one here, because `hrtime()` counts from an unspecified per-boot origin, so a
     * value another process wrote, or the same process wrote before a reboot, has no meaning
     * to the reader. The file outlives both.
     *
     * Both seams are optional constructor parameters rather than overridable methods, so a
     * test observes the durations that were asked for without spending them. PHP-DI leaves
     * optional parameters at their defaults, so autowiring produces the real pair. The lock
     * directory is required, because an optional one would let a mis-wired container fall
     * back to per-process pacing.
     *
     * @param (callable(): int)|null $now Wall-clock microseconds since the epoch.
     * @param (callable(int): void)|null $sleep Sleeps for the given number of microseconds.
     */
    public function __construct(
        private readonly string $lockDirectory,
        private readonly LoggerInterface $logger,
        ?callable $now = null,
        ?callable $sleep = null,
    ) {
        $this->now = $now !== null
            ? Closure::fromCallable($now)
            : static fn(): int => (int) floor(microtime(true) * 1_000_000);
        $this->sleep = $sleep !== null
            ? Closure::fromCallable($sleep)
            : static function (int $microseconds): void {
                usleep($microseconds);
            };
    }

    /**
     * Run $operation once whatever remains of $gapMs since $key's previous operation
     * finished has passed, and report how long that took.
     *
     * The finish instant is recorded even when $operation throws, because a request that
     * failed still occupied the server and a failing server is least able to take the next
     * request at once. The exception still reaches the caller.
     *
     * Never call this re-entrantly for one key. `flock()` is per handle, so a second handle
     * opened inside $operation waits on the first forever, in this process. That is the
     * deadlock {@see \App\Core\Database\Migration\MigrationLock} carries a depth counter to
     * avoid.
     *
     * @param callable(): void $operation
     * @return int Microseconds waited before the operation ran, or 0 when it did not wait.
     * @phpstan-impure
     */
    public function pace(string $key, int $gapMs, callable $operation): int
    {
        // Off means no lock, no file and no waiting. The lock is held across the request, so
        // keeping it at a gap of 0 would serialize every worker's requests to that server
        // machine-wide, and an instruction to send them back to back must not introduce a
        // queue.
        if ($gapMs <= 0) {
            $operation();

            return 0;
        }

        $handle = $this->openLock($key);
        if ($handle === null) {
            return $this->paceWithinThisProcess($key, $gapMs, $operation);
        }

        try {
            $waited = $this->waitOut($this->remainingMicroseconds($this->readInstant($handle), $gapMs));

            try {
                $operation();
            } finally {
                $this->recordFinish($handle);
            }

            return $waited;
        } finally {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    /**
     * Run $operation when the gap has passed and no other process holds the key, and report
     * whether it ran. It never waits, for a caller that must not.
     *
     * @param callable(): void $operation
     */
    public function paceNow(string $key, int $gapMs, callable $operation): bool
    {
        if ($gapMs <= 0) {
            $operation();

            return true;
        }

        $handle = $this->openLock($key, LOCK_EX | LOCK_NB, $isHeld);
        if ($handle === null) {
            if ($isHeld || $this->remainingMicroseconds($this->fallbackFinishedAt[$key] ?? null, $gapMs) > 0) {
                return false;
            }
            $this->paceWithinThisProcess($key, $gapMs, $operation);

            return true;
        }

        try {
            if ($this->remainingMicroseconds($this->readInstant($handle), $gapMs) > 0) {
                return false;
            }
            try {
                $operation();
            } finally {
                $this->recordFinish($handle);
            }

            return true;
        } finally {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    /**
     * Take the key's lock, or report that there is none to take.
     *
     * @param int<0, 7> $operation
     * @param bool|null $isHeld Whether another process holds the lock, which a lock that waits never finds.
     * @param-out bool $isHeld
     * @return resource|null
     */
    private function openLock(string $key, int $operation = LOCK_EX, ?bool &$isHeld = null)
    {
        $isHeld = false;
        if (!is_dir($this->lockDirectory)
            && !@mkdir($this->lockDirectory, 0775, true)
            && !is_dir($this->lockDirectory)) {
            $this->warnOnce($key, 'the pacing folder could not be created');

            return null;
        }

        // Hashed, so a key that is a URL cannot become a path. The file holds one integer,
        // and its name only has to be stable and unique for the key.
        $path = $this->lockDirectory . '/' . sha1($key) . '.lock';

        // 'c+' creates the file when absent and never truncates on open, so the recorded
        // instant survives to be read under the lock.
        $handle = @fopen($path, 'c+');
        if ($handle === false) {
            $this->warnOnce($key, 'the pacing lock file could not be opened');

            return null;
        }

        if (!@flock($handle, $operation, $wouldBlock)) {
            @fclose($handle);
            if ($wouldBlock === 1) {
                $isHeld = true;

                return null;
            }
            $this->warnOnce($key, 'the pacing lock could not be taken');

            return null;
        }

        return $handle;
    }

    /**
     * The instant this key's last request finished, or null when there was none.
     *
     * An empty, garbage or non-positive file reads as no previous request rather than as an
     * instant of zero, which would make the next request wait out a gap measured from 1970.
     *
     * @param resource $handle
     */
    private function readInstant($handle): ?int
    {
        @rewind($handle);
        $raw = trim((string) @stream_get_contents($handle));
        if ($raw === '' || !ctype_digit($raw)) {
            return null;
        }

        $instant = (int) $raw;

        return $instant > 0 ? $instant : null;
    }

    /** @param resource $handle */
    private function recordFinish($handle): void
    {
        @ftruncate($handle, 0);
        @rewind($handle);
        @fwrite($handle, (string) ($this->now)());
        @fflush($handle);
    }

    /**
     * What is left of the gap, in microseconds.
     *
     * A negative elapsed time means the clock went backwards or the stored instant is in the
     * future, from a corrected system clock or a file written by a host that disagrees.
     * Neither leaves anything trustworthy to subtract, so the whole gap is waited rather than
     * none of it, erring towards the setting the user chose.
     *
     * $gapMs is positive at every call site, because {@see pace()} returns before either of
     * them once the gap is off. A guard for it here would read as though the off case
     * arrived, and the early return is the one place that decides it.
     */
    private function remainingMicroseconds(?int $previous, int $gapMs): int
    {
        if ($previous === null) {
            return 0;
        }

        $gapMicroseconds = $gapMs * 1_000;
        $elapsed = ($this->now)() - $previous;
        if ($elapsed < 0) {
            return $gapMicroseconds;
        }

        return max(0, $gapMicroseconds - $elapsed);
    }

    private function waitOut(int $microseconds): int
    {
        if ($microseconds <= 0) {
            return 0;
        }

        ($this->sleep)($microseconds);

        return $microseconds;
    }

    /**
     * The degraded path, where the gap holds within this process and not beyond it.
     *
     * @param callable(): void $operation
     */
    private function paceWithinThisProcess(string $key, int $gapMs, callable $operation): int
    {
        $waited = $this->waitOut(
            $this->remainingMicroseconds($this->fallbackFinishedAt[$key] ?? null, $gapMs),
        );

        try {
            $operation();
        } finally {
            $this->fallbackFinishedAt[$key] = ($this->now)();
        }

        return $waited;
    }

    /**
     * One warning per key per process.
     *
     * The key is never named, because it is a server's base URL and log redaction is not
     * this class's job. The reason and the directory are enough to act on.
     */
    private function warnOnce(string $key, string $reason): void
    {
        if (isset($this->warnedKeys[$key])) {
            return;
        }
        $this->warnedKeys[$key] = true;

        $this->logger->warning(sprintf(
            'Spacing media server requests within this process only: %s under %s. '
            . 'Other task workers will not wait behind it.',
            $reason,
            LogText::path($this->lockDirectory),
        ), LogCategory::forClass(self::class));
    }
}
