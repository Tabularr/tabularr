<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionInUseSql;

/**
 * Selects the satellite id with the lowest connection id, giving older connections precedence.
 * Each table is unique by canonical id and connection id, so this pick is deterministic.
 * Every winning-row site reuses these fragments so the merge, filters and details cannot pick different rows.
 *
 * Only a connection that is on and not deleted wins, so a media manager connection that is turned off
 * gives the merge, the Media Table, a rename, the statistics, and matching nothing while its rows stay.
 * A read that shows a connection's own rows, as the Sources tab does for a source that is off, passes
 * `$everyConnection`. See docs/METADATA_SOURCES.md "A connection that is off".
 */
final class MediaManagerWinningRow
{
    /**
     * The winning `mediamanager_titles.id` for a canonical title expression such as `mt.id`.
     * @param string|null $connectionPlaceholder A bound placeholder name, including its colon, rather than a connection value.
     * @param bool $everyConnection Whether a connection that is off or deleted may win too, which only a read of a connection's own rows passes.
     */
    public static function titleWinningIdSubquery(string $idExpr, ?string $connectionPlaceholder = null, bool $everyConnection = false): string
    {
        return self::winningIdSubquery('mediamanager_titles', 'media_title_id', $idExpr, $connectionPlaceholder, $everyConnection);
    }

    /**
     * The winning `mediamanager_volumes.id` for a canonical volume expression such as `mvo.id`.
     * @param string|null $connectionPlaceholder A bound placeholder name, including its colon, rather than a connection value.
     * @param bool $everyConnection Whether a connection that is off or deleted may win too, which only a read of a connection's own rows passes.
     */
    public static function volumeWinningIdSubquery(string $idExpr, ?string $connectionPlaceholder = null, bool $everyConnection = false): string
    {
        return self::winningIdSubquery('mediamanager_volumes', 'media_volume_id', $idExpr, $connectionPlaceholder, $everyConnection);
    }

    /**
     * The winning `mediamanager_entries.id` for a canonical entry expression such as `me.id`.
     * @param string|null $connectionPlaceholder A bound placeholder name, including its colon, rather than a connection value.
     * @param bool $everyConnection Whether a connection that is off or deleted may win too, which only a read of a connection's own rows passes.
     */
    public static function entryWinningIdSubquery(string $idExpr, ?string $connectionPlaceholder = null, bool $everyConnection = false): string
    {
        return self::winningIdSubquery('mediamanager_entries', 'media_entry_id', $idExpr, $connectionPlaceholder, $everyConnection);
    }

    /**
     * The condition that a media manager in use lists the media file `$fileIdExpr`, such as
     * `mf.id`, which for a series' file means Sonarr imported it onto the episode of the entry the
     * file is on. Such a file is on the episode Sonarr has it on, whatever its own name says, see
     * docs/METADATA_PROVIDERS.md "A file Sonarr manages".
     */
    public static function listsFile(string $fileIdExpr): string
    {
        return '(' . $fileIdExpr . ' IS NOT NULL AND EXISTS (SELECT 1 FROM mediamanager_files lf WHERE lf.media_file_id = ' . $fileIdExpr
            . ' AND ' . ConnectionInUseSql::predicate('lf.connection_id') . '))';
    }

    /** Static SQL identifiers and expressions come from the caller, and connection values stay bound outside this builder. */
    private static function winningIdSubquery(string $table, string $canonicalColumn, string $idExpr, ?string $connectionPlaceholder, bool $everyConnection): string
    {
        $connectionFilter = ($connectionPlaceholder === null ? '' : ' AND s.connection_id = ' . $connectionPlaceholder)
            . ($everyConnection ? '' : ' AND ' . ConnectionInUseSql::predicate('s.connection_id'));

        return '(SELECT s.id FROM ' . $table . ' s WHERE s.' . $canonicalColumn . ' = ' . $idExpr
            . $connectionFilter . ' ORDER BY s.connection_id LIMIT 1)';
    }
}
