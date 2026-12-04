<?php

declare(strict_types=1);

namespace App\Library\Statistics;

/**
 * The single authority for reading when a title or a file joined the library, as a unix epoch.
 *
 * The app's own `created_at` cannot say, because the database was rebuilt long after most
 * of the library arrived, so the sources' dates are stored instead. A title reads its
 * `media_titles.added_at`, and a file reads its media servers' date, then its `file_mtime`
 * when no server dates it. {@see \App\Core\Database\Schema\CurrentSchema::addedDateStatements()}
 * keeps the stored dates and skips a source's placeholder before 1990.
 *
 * The statistics run, the Title Added field and the calculated File Added field all read
 * these, so a count on the library band and the table it links to always agree.
 * {@see TITLE_SQL} reads `mt` and {@see FILE_SQL} reads `mf`, the aliases the media table
 * query, its title-grain sort and the statistics queries all use.
 */
final class LibraryAddedDates
{
    /** A `file_mtime` before 1990, as a unix epoch, is a placeholder rather than a date. */
    public const int SENTINEL_BEFORE_EPOCH = 631_152_000;

    /** How far back "recently added" reaches on the library band. */
    public const int RECENT_DAYS = 30;

    /** The title's added date. */
    public const string TITLE_SQL = 'mt.added_at';

    /** The file's added date, one primary key seek into `media_file_server_added_dates`. */
    public const string FILE_SQL = 'COALESCE(
            (SELECT mfsad.added_at FROM media_file_server_added_dates mfsad WHERE mfsad.media_file_id = mf.id),
            CASE WHEN mf.file_mtime >= ' . self::SENTINEL_BEFORE_EPOCH . ' THEN mf.file_mtime END)';

    /** The unix epoch {@see RECENT_DAYS} ago, where "recently added" starts. */
    public static function recentSince(): int
    {
        return time() - self::RECENT_DAYS * 86400;
    }

    /**
     * The Monday that starts the week holding an epoch, as `YYYY-MM-DD`, in SQL. A week runs
     * Monday to Sunday, and the chart sums weeks into the month and the year of that Monday.
     */
    public static function weekStartSql(string $epochExpression): string
    {
        return "date({$epochExpression}, 'unixepoch', 'weekday 0', '-6 days')";
    }

    /** The calendar month holding an epoch, as `YYYY-MM`, in SQL. Months and years are cut in UTC. */
    public static function monthSql(string $epochExpression): string
    {
        return "strftime('%Y-%m', {$epochExpression}, 'unixepoch')";
    }
}
