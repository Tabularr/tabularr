<?php

declare(strict_types=1);

namespace App\MediaServer\Support;

use App\Core\Database\Schema\CurrentSchema;
use App\MediaServer\MediaServerService;

/**
 * Whether a media server row repeats an NFO file Tabularr wrote, as SQL. The answer is Tabularr's
 * judgment of the row, not what the server gave, so it lives in a table of its own beside each table
 * of server rows, {@see TABLES}, which holds the id of each row that repeats a file and nothing for
 * any other, and a row that repeats a file gives the merge nothing. Each table hangs off its server
 * row with `ON DELETE CASCADE`, so a server row's deletion takes its mark. See docs/NFO_FILES.md
 * "The loop".
 *
 * A server that names in an item's GUID where its values come from echoes the file where the GUID
 * says so. Any other echoes it in a library that reads NFO files, which one that does not say is taken
 * to do. A file is an echo's while its bytes are the ones Tabularr wrote, and once it is gone, because
 * a server keeps what it read. One somebody changed is theirs.
 *
 * The fragments are static SQL text over a caller's literal alias, with no bound value.
 */
final class MediaServerNfoEcho
{
    /**
     * The table that marks the rows of each table of server rows that repeat a file, by the table of
     * rows. Each holds one column, {@see ROW}, the id of a marked row.
     *
     * @var array<string, string>
     */
    public const array TABLES = CurrentSchema::NFO_ECHO_TABLES;

    /** The column of each table of {@see TABLES} that holds the id of a marked row. */
    public const string ROW = CurrentSchema::NFO_ECHO_ROW;

    /** The file under `f` holds what Tabularr wrote, or is gone. */
    public const string WRITTEN = '(f.written_hash IS NOT NULL AND (f.content_hash IS NULL OR f.content_hash = f.written_hash))';

    /**
     * The SQL boolean for a `mediaserver_titles` row. An album's file counts for a server that reads
     * album files alone, because one that does not cannot repeat it.
     */
    public static function titlePredicate(string $alias): string
    {
        $title = $alias . '.media_title_id';

        return self::boolean($alias, static fn(MediaServerService $service): string => self::titleFile($title, $service->readsAlbumNfo()), self::titleFile($title, false));
    }

    /** The SQL boolean for a `mediaserver_volumes` row, which only a server that says where its values come from can be. */
    public static function volumePredicate(string $alias): string
    {
        return self::boolean($alias, '', self::titleFile('(SELECT v.media_title_id FROM media_volumes v WHERE v.id = ' . $alias . '.media_volume_id)', false));
    }

    /**
     * The SQL boolean for a `mediaserver_entries` row. A server whose GUID says the values come from an
     * NFO file repeats the series' as well, where the episode has no file of its own any more.
     */
    public static function entryPredicate(string $alias): string
    {
        $file = ' FROM nfo_entries ne JOIN nfo_files f ON f.id = ne.nfo_file_id WHERE ne.media_entry_id = ' . $alias . '.media_entry_id AND ';
        $written = 'EXISTS (SELECT 1' . $file . self::WRITTEN . ')';
        $title = self::titleFile('(SELECT e.media_title_id FROM media_entries e WHERE e.id = ' . $alias . '.media_entry_id)', false);

        return self::boolean($alias, $written, $written . ' OR (' . $title . ' AND NOT EXISTS (SELECT 1' . $file . 'f.deleted_at IS NULL))');
    }

    /**
     * The SQL boolean for a `mediaserver_titles` or `mediaserver_entries` row whose server reads NFO files
     * where it holds the item, whoever wrote them. A tag Tabularr filled into a file is an echo there.
     *
     * @param string $notAlbum A code-built condition that the file is no album's, which a server that reads
     *        no `album.nfo` must meet too, or '' where the file is never one.
     */
    public static function readsPredicate(string $alias, string $notAlbum = ''): string
    {
        return $notAlbum === ''
            ? self::boolean($alias, '1')
            : self::boolean($alias, static fn(MediaServerService $service): string => $service->readsAlbumNfo() ? '1' : $notAlbum);
    }

    /**
     * The predicate every reader adds whose values go back into the merge, with its leading space:
     * the row under `$alias` of `$table`, a table of server rows, repeats no file.
     */
    public static function usedPredicate(string $alias, string $table): string
    {
        return ' AND NOT ' . self::markedSql($alias, $table);
    }

    /** The SQL boolean that the row under `$alias` of `$table`, a table of server rows, repeats a file Tabularr wrote. */
    public static function markedSql(string $alias, string $table): string
    {
        return 'EXISTS (SELECT 1 FROM ' . self::TABLES[$table] . ' _ne WHERE _ne.' . self::ROW . ' = ' . $alias . '.id)';
    }

    private static function titleFile(string $titleId, bool $albums): string
    {
        return 'EXISTS (SELECT 1 FROM nfo_files f WHERE f.media_title_id = ' . $titleId . ' AND f.role_kind IN ' . ($albums ? "('movie', 'series', 'album')" : "('movie', 'series')") . ' AND ' . self::WRITTEN . ')';
    }

    /**
     * @param string|\Closure(MediaServerService): string $written The condition for a server whose GUIDs say nothing, or '' where none of its rows may be an echo.
     * @param string|null $saidWritten The condition for one whose GUIDs say it, where it is another.
     */
    private static function boolean(string $alias, string|\Closure $written, ?string $saidWritten = null): string
    {
        $said = [];
        foreach (MediaServerService::cases() as $service) {
            $prefixes = $service->nfoGuidPrefixes();
            $condition = is_string($written) ? $written : $written($service);
            if ($prefixes === []) {
                if ($condition !== '') {
                    $said[] = '(' . $alias . '.service = ' . $service->sqlLiteral() . ' AND COALESCE((SELECT l.reads_nfo FROM mediaserver_libraries l'
                        . ' WHERE l.connection_id = ' . $alias . '.connection_id AND l.remote_library_id = ' . $alias . '.remote_library_id), 1) = 1 AND (' . $condition . '))';
                }
                continue;
            }
            $begins = array_map(static fn(string $prefix): string => 'substr(' . $alias . '.guid, 1, ' . strlen($prefix) . ") = '" . $prefix . "'", $prefixes);
            $said[] = '(' . $alias . '.service = ' . $service->sqlLiteral() . ' AND (' . implode(' OR ', $begins) . ') AND (' . ($saidWritten ?? $condition) . '))';
        }

        return '(CASE WHEN ' . ($said === [] ? '0' : implode(' OR ', $said)) . ' THEN 1 ELSE 0 END)';
    }
}
