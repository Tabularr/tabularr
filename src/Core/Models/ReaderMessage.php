<?php

declare(strict_types=1);

namespace App\Core\Models;

use App\Core\Database\SqliteBusyRetry;

/**
 * The text of a Result that an answer shows to a reader.
 *
 * A database failure carries SQLite's own text, which belongs in the log, so a reader gets one
 * shared sentence in its place. A failure the reader can act on keeps a sentence of its own.
 * A database failure marked {@see MessageAudience::Reader} and every other Result read as they
 * are.
 */
final class ReaderMessage
{
    public const string DATABASE_ERROR = 'The database reported an error. The log has the reason.';
    public const string DATABASE_BUSY = 'The database is busy with other work. Try again in a moment.';
    public const string DATABASE_DISK_FULL = 'The disk that holds the database is full. Free some space there and try again.';
    public const string DATABASE_READ_ONLY = 'The database is read-only. Check the permissions of its file, its folder, and its -wal and -shm files.';

    private const int MAX_CAUSE_DEPTH = 5;

    /**
     * The text a reader sees. A Result that carries its paths apart, through
     * {@see Result::withPathMessage()}, has them spelled by `$spellPath` when the answer passes
     * one, as the web layer passes its path display so a path reads as the Libraries page
     * shows it.
     *
     * @param Result<mixed> $result
     * @param (\Closure(string): string)|null $spellPath
     */
    public static function of(Result $result, ?\Closure $spellPath = null): string
    {
        if (!$result->isDatabaseFailure() || $result->getFailureReason() === MessageAudience::Reader) {
            $paths = $result->getPathMessage();

            return $paths !== null && $spellPath !== null ? $paths->spelled($spellPath) : $result->getMessage();
        }

        $text = self::withCauses($result);

        return match (true) {
            SqliteBusyRetry::isDiskFullError(0, $text)      => self::DATABASE_DISK_FULL,
            SqliteBusyRetry::isBusyOrLockedError(0, $text)  => self::DATABASE_BUSY,
            SqliteBusyRetry::isReadOnlyError(0, $text)      => self::DATABASE_READ_ONLY,
            default                                         => self::DATABASE_ERROR,
        };
    }

    /**
     * Whether `$result` is a database failure whose own text, or a cause's, says SQLite found the
     * bytes of a database file wrong, so a reader decides from this failure and not from an
     * earlier one's damage report whether to speak of damage.
     *
     * @param Result<mixed> $result
     */
    public static function isDamage(Result $result): bool
    {
        return $result->isDatabaseFailure() && SqliteBusyRetry::isDamageError(0, self::withCauses($result));
    }

    /**
     * Whether `$result` or a cause says that the disk ran out of space, so a caller can name the
     * full disk as the reason in place of the system's own words.
     *
     * @param Result<mixed> $result
     */
    public static function isDiskFull(Result $result): bool
    {
        return preg_match('/\b(disk is full|database or disk is full|no space left|not enough space|disk full)\b/i', self::withCauses($result)) === 1;
    }

    /** @param Result<mixed> $result */
    private static function withCauses(Result $result): string
    {
        $text = $result->getMessage();
        $cause = $result->getCause();
        for ($depth = 0; $cause !== null && $depth < self::MAX_CAUSE_DEPTH; $depth++) {
            $text .= "\n" . $cause->getMessage();
            $cause = $cause->getCause();
        }

        return $text;
    }
}
