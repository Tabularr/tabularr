<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Core\Database\SqlFragment;

/**
 * When a stored wall-clock retry time is due: once it has passed, or once it lies farther ahead
 * than the longest wait its writer sets. A clock that ran ahead and was set right leaves such a
 * time behind, and without the second half the retry waits for the clock to catch up.
 */
final class DueTime
{
    /** A margin for the time between a wait's write and its read, in seconds. */
    private const int MARGIN_SECONDS = 60;

    /**
     * The SQL condition on a naive-UTC `$column` against the bound `$now`, for times whose
     * writer waits at most `$longestWaitSeconds`. The column and the placeholder are this code's
     * own, and the limit is a literal integer.
     */
    public static function condition(string $column, string $now, int $longestWaitSeconds): SqlFragment
    {
        return new SqlFragment('(' . $column . ' <= ' . $now . ' OR ' . self::setBack($column, $now, $longestWaitSeconds)->sql . ')', []);
    }

    /** The half of {@see condition()} that holds a time set while the clock ran ahead, for a time not otherwise due by `$now`. */
    public static function setBack(string $column, string $now, int $longestWaitSeconds): SqlFragment
    {
        return new SqlFragment($column . ' > datetime(' . $now . ", '+" . (max(0, $longestWaitSeconds) + self::MARGIN_SECONDS) . " seconds')", []);
    }

    /** {@see condition()} for a Unix time in PHP. */
    public static function isDue(int $at, int $now, int $longestWaitSeconds): bool
    {
        return $at <= $now || $at > $now + max(0, $longestWaitSeconds) + self::MARGIN_SECONDS;
    }
}
