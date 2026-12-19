<?php

declare(strict_types=1);

namespace App\Library\Statistics;

/**
 * The single authority for reading when a title or a file joined the library, as a unix epoch.
 *
 * The app's own `created_at` cannot say, because the database was rebuilt long after most
 * of the library arrived, so the sources' dates are stored instead. A title reads its
 * `media_titles.added_at`, which is the earliest date of its media managers and media servers
 * whose connections are in use, and when none dates it, the oldest `file_mtime` of its files.
 * A file reads its media servers' date, then the oldest `file_mtime` of the versions of its line
 * that led to it when no server dates it. A file a task rewrote, or one moved or renamed, still
 * counts toward its title's date and its own with the modified time it had before, so a rewrite
 * never makes a title or a file look newly added.
 * {@see \App\Core\Database\Schema\CurrentSchema::currentAddedDateStatements()} keeps the
 * stored dates and skips a placeholder before 1990.
 *
 * The statistics run, the Title Added field, the title and file panels, the API's titles and
 * the calculated File Added field all read these, so a count on the library band and the table
 * it links to always agree, and no reader works a date out on its own.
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

    /**
     * The reasons a version ended with that name a version which came in its place, as
     * {@see \App\Core\Database\Schema\CurrentSchema::ADDED_DATE_SUCCEEDED_REASONS} lists them
     * for a title's date, written out here because a constant cannot join a list.
     */
    private const string SUCCEEDED_REASONS = "'processed', 'changed', 'renamed', 'moved', 'consumed', 'joined', 'media_manager_upgraded', 'upload_replaced'";

    /**
     * The file's added date: its media servers' date, one primary key seek into
     * `media_file_server_added_dates`, else the oldest modified time of the versions of its line
     * that came one after another up to it, so a file a task rewrote, renamed, or moved keeps the
     * date it was first added. An earlier version that is live, or that ended without a version in
     * its place, such as a file deleted and later found again at the same path, starts the file
     * again, so a file that came back is added on the day it came back. A file with no line reads
     * its own modified time.
     */
    public const string FILE_SQL = 'COALESCE(
            (SELECT mfsad.added_at FROM media_file_server_added_dates mfsad WHERE mfsad.media_file_id = mf.id),
            (SELECT MIN(v.file_mtime) FROM media_files v
              WHERE v.media_item_id = mf.media_item_id AND v.id <= mf.id AND v.file_mtime >= ' . self::SENTINEL_BEFORE_EPOCH . '
                AND (v.id = mf.id OR (v.deleted_at IS NOT NULL AND v.deleted_reason IN (' . self::SUCCEEDED_REASONS . ')))
                AND NOT EXISTS (SELECT 1 FROM media_files b WHERE b.media_item_id = mf.media_item_id AND b.id > v.id AND b.id < mf.id
                                   AND (b.deleted_at IS NULL OR IFNULL(b.deleted_reason, \'\') NOT IN (' . self::SUCCEEDED_REASONS . ')))),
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
