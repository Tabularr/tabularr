<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Config\AppDataRoot;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * A token naming which incarnation of the library database is the live one.
 *
 * A restore replaces `tabularr.db` with a different file, through
 * {@see SqliteFileSwap}. Every process that had the old one open keeps reading it, because a
 * rename leaves the old inode to its holders, which is what makes the swap safe and what
 * leaves those processes wrong. There are always several: two FrankenPHP worker threads, the
 * scheduler, the watcher and a task worker mid-drain. They are separate processes and cannot
 * be told anything.
 *
 * This file is bumped once, next to the database, and every long-lived holder compares it
 * against the token it opened with, at the boundaries where it already resets
 * per-unit-of-work state. A mismatch means the open file is stale, and
 * {@see \App\Core\Database\MainDatabase::reopenIfReplaced()} does the rest.
 *
 * The token is a file rather than a row, because a process reading the answer out of
 * `tabularr.db` reads it from its own copy, and a stale copy would report itself as
 * current forever. The signal sits outside every candidate for replacement, and the runtime
 * directory is the only such place they all share.
 *
 * Reading is one `file_get_contents` of 17 bytes on a path the OS has cached, measured well
 * under the cost of the single `PRAGMA user_version` the migration gate does on the same
 * path, and it happens on every request and every scheduler tick. The file is not memoized
 * in-process, because memoizing it is how a worker fails to notice.
 */
final class DatabaseEpoch
{
    /** The file name inside the runtime directory. */
    public const string FILE_NAME = AppDataRoot::DATABASE_EPOCH;

    public function __construct(
        private readonly string $epochPath,
    ) {}

    /** The absolute path of the epoch file, which is the string every process reads. */
    public function path(): string
    {
        return $this->epochPath;
    }

    /**
     * The current token, or `''` when no restore has run.
     *
     * `''` is a real value rather than an error. It is the epoch every process boots into on
     * an installation that has never had its database replaced, and it compares equal to
     * itself like any other token.
     */
    public function current(): string
    {
        $raw = @file_get_contents($this->epochPath);

        return $raw === false ? '' : trim($raw);
    }

    /**
     * Records that the database file has been replaced.
     *
     * It writes a sibling temporary file and renames it, so a reader polling this path sees
     * a complete token. A plain write can be caught mid-flight and hand a worker a truncated
     * string, which compares unequal to both the old and the new epoch and makes it reopen
     * twice.
     *
     * @return Result<null> A failure means holders will not learn about the swap on their
     *                      own, so the caller says that rather than reporting a clean
     *                      restore.
     */
    public function bump(): Result
    {
        $directory = dirname($this->epochPath);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            return Result::fileSystemFailure(sprintf(
                'Could not create the runtime folder "%s".',
                LogText::path($directory),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        $temporaryPath = $this->epochPath . '.' . getmypid() . '.tmp';
        if (@file_put_contents($temporaryPath, bin2hex(random_bytes(8)) . "\n", LOCK_EX) === false) {
            return Result::fileSystemFailure(sprintf(
                'Could not write "%s".',
                LogText::path($temporaryPath),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        if (!@rename($temporaryPath, $this->epochPath)) {
            @unlink($temporaryPath);

            return Result::fileSystemFailure(sprintf(
                'Could not move the new epoch into place at "%s".',
                LogText::path($this->epochPath),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Database epoch bumped.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
