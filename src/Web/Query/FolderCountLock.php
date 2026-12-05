<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\AppDataRoot;

/**
 * Lets one request at a time count a folder view that has no kept count, so the other web
 * worker waits for that count rather than counting the same files again.
 *
 * The browser asks for a view's first two pages at once, and each web worker takes one. With no
 * kept count both used to count the whole view: on a live server, three times in one day after
 * a library change, both workers spent about 0.2 to 0.4 s each counting the same 215,000 files.
 * The request that waits reads the count the other one stored as soon as it gets the lock.
 *
 * It is an advisory `flock()` on one of {@see self::STRIPES} files in the runtime directory, which
 * the view's count key picks, so the files stay a bounded few however many views are counted, and
 * two views open at once seldom share one. Two views that share a file wait for each other once,
 * and the later one then counts its own view. The OS releases a lock whose holder died, and a
 * request waits for a live holder only up to {@see self::WAIT_SECONDS}, after which it counts by
 * itself, so a count that hangs never holds the page. `$work` reads the stored count first, which
 * the holder stored if it finished during the wait, and counts only when it finds none, so a wait
 * costs a count only when the other count is still running. A lock file that cannot be opened runs
 * the count unlocked, because counting twice is the only cost.
 *
 * The lock is never taken again while held: the count it guards runs SQL alone.
 */
class FolderCountLock
{
    /** How many lock files the count keys share. */
    public const int STRIPES = 256;

    /**
     * How long a request waits for another worker's count before it counts by itself. Most counts
     * of a large library end within a few seconds, and a request that waits longer only counts the
     * view as it did before this lock.
     */
    public const float WAIT_SECONDS = 5.0;

    /** How often a waiting request tries the lock again, in microseconds. */
    private const int RETRY_MICROSECONDS = 20_000;

    public function __construct(
        private readonly string $directory,
        private readonly float $waitSeconds = self::WAIT_SECONDS,
    ) {}

    public static function atDefaultPath(): self
    {
        return new self(AppDataRoot::runtimeDir());
    }

    /**
     * Runs `$work` while holding the lock of `$countKey`, after waiting for any other holder up
     * to the time limit, and returns what it returns. Past the time limit `$work` runs unlocked.
     * `$work` reads the count stored under the key before it counts, see the class description.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public function run(string $countKey, \Closure $work): mixed
    {
        $held = $this->hold($countKey);
        try {
            return $work();
        } finally {
            $held?->release();
        }
    }

    /**
     * Runs `$work` while holding the lock of `$key`, after waiting for any other holder up to the
     * time limit, and runs `$otherwise` instead when the limit passes first, so two requests never
     * both run `$work`. A lock file that cannot be opened runs `$work` unlocked, as {@see run()}
     * does. A cache that one worker builds uses it, and the request that waited past the limit
     * reads without the cache rather than build it a second time.
     *
     * @template T
     * @param \Closure(): T $work
     * @param \Closure(): T $otherwise
     * @return T
     */
    public function runAlone(string $key, \Closure $work, \Closure $otherwise): mixed
    {
        $held = $this->hold($key);
        if ($held !== null && !$held->locked) {
            $held->release();

            return $otherwise();
        }
        try {
            return $work();
        } finally {
            $held?->release();
        }
    }

    /**
     * Takes the lock of `$key`, waiting for any other holder up to the time limit, and returns the
     * held lock, which the caller releases, or null when the lock file cannot be opened. A lock
     * that was not free within the limit is returned with `locked` false, and holds nothing. A
     * request that answers before it builds, as the first block of a Flat view does, holds the lock
     * from before its answer until the build ends, so a request that comes meanwhile waits for what
     * the build stores. The lock is let go when the held lock is released or destroyed, so a request
     * that fails before its build never keeps it.
     */
    public function hold(string $key): ?HeldFolderCountLock
    {
        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0o775, true);
        }
        $stripe = hexdec(substr(hash('sha256', $key), 0, 4)) % self::STRIPES;
        $handle = @fopen($this->directory . '/folder-count-' . $stripe . '.lock', 'c');
        if ($handle === false) {
            return null;
        }

        $deadline = hrtime(true) + (int) ($this->waitSeconds * 1e9);
        while (!($locked = flock($handle, LOCK_EX | LOCK_NB)) && hrtime(true) < $deadline) {
            usleep(self::RETRY_MICROSECONDS);
        }

        return new HeldFolderCountLock($handle, $locked);
    }
}
