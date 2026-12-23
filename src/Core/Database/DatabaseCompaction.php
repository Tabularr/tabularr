<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Config\AppDataRoot;

/**
 * Says to every process of this install that Optimize Databases compacts a database now.
 *
 * SQLite lets nothing else write while a `VACUUM` or the rebuild of a search index runs, which
 * takes minutes on a database of several gigabytes, and a writer gives up after
 * {@see \App\Config\SettingsRegistry::SQLITE_BUSY_TIMEOUT_MS}. The compacting process therefore
 * holds an advisory `flock()` on a file in the runtime directory for as long as it compacts, and a
 * process that would write asks here and waits. The operating system releases the lock when its
 * holder ends, so a compaction that is killed leaves nobody waiting. On a data root whose file
 * system keeps no locks, nobody waits, and a writer meets the busy database as it would without
 * this class.
 *
 * {@see SqliteBusyRetry} asks for every write of a command line process, so a task worker, the
 * background runner, and a script wait there. A web request never waits in it, because each page
 * that waited would hold one of the server's few threads. The requests that must not fail ask for
 * themselves: see docs/DATABASE.md "While a database is compacted".
 */
final class DatabaseCompaction
{
    /** The file name inside the runtime directory. */
    public const string FILE_NAME = AppDataRoot::DATABASE_COMPACTION_LOCK;

    /** How often a waiting process asks again, in microseconds. */
    private const int ASK_AGAIN_US = 200_000;

    /** Whether this process compacts, which never waits for itself. */
    private static bool $compactsHere = false;

    /** @param ?string $path The lock file, {@see FILE_NAME} in the runtime directory by default. */
    public function __construct(private readonly ?string $path = null) {}

    /**
     * Runs `$work` while every other process is told to wait.
     *
     * A lock file that cannot be opened runs the work all the same, because the compaction is what
     * was asked for, and the other processes then meet a busy database as they did before.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public function run(\Closure $work): mixed
    {
        $path = $this->path();
        if (!is_dir(dirname($path))) {
            @mkdir(dirname($path), 0775, true);
        }
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            return $work();
        }
        $before = self::$compactsHere;
        try {
            // The askers hold a shared lock for microseconds, so this waits for no longer.
            @flock($handle, LOCK_EX);
            self::$compactsHere = true;
            @touch($path);

            return $work();
        } finally {
            self::$compactsHere = $before;
            @touch($path);
            @flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** Whether another process compacts a database now. */
    public function isUnderWay(): bool
    {
        if (self::$compactsHere) {
            return false;
        }
        $handle = @fopen($this->path(), 'r');
        if ($handle === false) {
            return false;
        }
        try {
            $free = @flock($handle, LOCK_SH | LOCK_NB, $heldByAnother);
            if ($free) {
                @flock($handle, LOCK_UN);
            }

            return !$free && $heldByAnother === 1;
        } finally {
            fclose($handle);
        }
    }

    /** Waits until no compaction is under way, however long that takes, and says so. */
    public function waitUntilOver(): bool
    {
        while ($this->isUnderWay()) {
            usleep(self::ASK_AGAIN_US);
        }

        return true;
    }

    /**
     * Waits for a compaction only while it is younger than `$seconds`, and says whether none is
     * under way.
     *
     * A database of a few hundred megabytes is compacted within that time, so its request goes on
     * as if nothing had been. A larger one is answered at once for the rest of its compaction, so
     * however many requests ask, together they hold the few web workers for `$seconds` once.
     */
    public function waitWhileYoungerThan(int $seconds): bool
    {
        while ($this->isUnderWay()) {
            if (!$this->endedWithin($seconds)) {
                return false;
            }
            usleep(self::ASK_AGAIN_US);
        }

        return true;
    }

    /** Whether a compaction began or ended within the last `$seconds`. */
    public function endedWithin(int $seconds): bool
    {
        $path = $this->path();
        clearstatcache(true, $path);
        $touched = @filemtime($path);

        return $touched !== false && time() - $touched <= $seconds;
    }

    private function path(): string
    {
        return $this->path ?? AppDataRoot::runtimeDir() . '/' . self::FILE_NAME;
    }
}
