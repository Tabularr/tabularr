<?php

declare(strict_types=1);

namespace App\Nfo\Source;

use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerNfoEcho;

/**
 * Keeps a tag Tabularr filled into somebody else's NFO file from speaking for itself. See docs/NFO_FILES.md
 * "Fill Missing Tags".
 *
 * The file's own tags count as any NFO file's do. A filled one gives nothing as the NFO source, and nothing
 * through a media server that reads the file, because that server only repeats it. {@see NfoOwnRow} gives it
 * last, as it gives a written file's value. An album's file holds its studio as `label` and `studio`, and
 * either filled masks the field.
 */
final class NfoFilledMask
{
    /** The column of each media server's row that says it reads NFO files where it holds the item. */
    public const string READS = '_reads_nfo';

    /** The other tag of an album's file that holds a field, which Jellyfin reads where the merge reads the first. */
    private const array ALBUM_ALSO = ['studio' => 'studio'];

    /**
     * The select columns and joins of a title's filled file, its title row being `mt`.
     *
     * @return array{select: list<string>, join: string}
     */
    public static function titleSql(): array
    {
        return [
            'select' => ['filled.id AS filled_file_id', 'filled.filled_json AS filled_json', "'' AS filled_key"],
            'join'   => "\n                LEFT JOIN nfo_files filled ON filled.id = (SELECT f.id FROM nfo_files f WHERE f.media_title_id = mt.id"
                . " AND f.role_kind IN ('movie', 'series', 'album') AND f.filled_json IS NOT NULL AND f.deleted_at IS NULL"
                . " ORDER BY substr(f.file_path, -10) = '/movie.nfo', f.file_path LIMIT 1)",
        ];
    }

    /**
     * The select columns and joins of an episode's filled file, its episode row being `me`.
     *
     * @return array{select: list<string>, join: string}
     */
    public static function entrySql(): array
    {
        return [
            'select' => ['filledf.id AS filled_file_id', 'filledf.filled_json AS filled_json', "'s' || filledne.volume_number || 'e' || filledne.entry_number AS filled_key"],
            'join'   => "\n                LEFT JOIN nfo_entries filledne ON filledne.id = (SELECT ne.id FROM nfo_entries ne JOIN nfo_files f ON f.id = ne.nfo_file_id"
                . ' WHERE ne.media_entry_id = me.id AND f.filled_json IS NOT NULL AND f.deleted_at IS NULL ORDER BY ne.id LIMIT 1)'
                . "\n                LEFT JOIN nfo_files filledf ON filledf.id = filledne.nfo_file_id",
        ];
    }

    /**
     * The column that says whether the server row under `$alias` reads NFO files, for `$prefix`. A title's
     * server that reads no album's file reads none of a filled album's, the title's filled file being `filled`.
     */
    public static function readsColumn(string $alias, string $prefix, bool $title = false): string
    {
        return MediaServerNfoEcho::readsPredicate($alias, $title ? "filled.role_kind <> 'album'" : '') . ' AS ' . $prefix . self::READS;
    }

    /**
     * The row without the filled tags' values as the NFO source and as the servers that read the file.
     *
     * @param array<string, mixed> $row
     * @param array<string, array{0: string, 1: string}> $fields {@see NfoOwnRow::TITLE} or {@see NfoOwnRow::ENTRY}
     * @param array<string, array<string, string>> $sourceColumns the merge's columns of each field, by source
     * @return array<string, mixed>
     */
    public static function masked(array $row, array $fields, array $sourceColumns): array
    {
        $tags = self::tags($row);
        if ($tags === []) {
            return $row;
        }
        $theFile = ($row['nfo_file_id'] ?? null) !== null && ($row['nfo_file_id'] ?? null) === ($row['filled_file_id'] ?? null);
        $album = $fields === NfoOwnRow::TITLE && is_string($row['title_kind'] ?? null) && $row['title_kind'] === MediaKind::Music->titleKind();
        if ($fields === NfoOwnRow::TITLE) {
            $fields = NfoOwnRow::titleFields(is_string($row['title_kind'] ?? null) ? $row['title_kind'] : null);
        }
        foreach ($fields as $field => [, $tag]) {
            $other = $album ? self::ALBUM_ALSO[$field] ?? '' : '';
            if (!isset($tags[$tag]) && ($other === '' || !isset($tags[$other]))) {
                continue;
            }
            foreach ($sourceColumns[$field] ?? [] as $source => $column) {
                if ($source === MetadataSource::NFO ? $theFile : self::readsFile($row, $source, $column)) {
                    $row[$column] = null;
                }
            }
        }

        return $row;
    }

    /**
     * The tags of the row's block that Tabularr filled, with the source of each.
     *
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    public static function tags(array $row): array
    {
        $json = $row['filled_json'] ?? null;
        $decoded = is_string($json) ? Json::decodeStored($json, $problem) : null;
        $key = is_string($row['filled_key'] ?? null) ? $row['filled_key'] : '';
        $block = is_array($decoded) && is_array($decoded[$key] ?? null) ? $decoded[$key] : [];
        $tags = [];
        foreach ($block as $tag => $record) {
            $tags[(string) $tag] = is_array($record) && is_string($record['source'] ?? null) ? $record['source'] : '';
        }

        return $tags;
    }

    /** @param array<string, mixed> $row */
    private static function readsFile(array $row, string $source, string $column): bool
    {
        if (MediaServerService::tryFrom($source) === null) {
            return false;
        }
        $prefix = substr($column, 0, (int) strpos($column, '_'));

        return RowCast::int($row[$prefix . self::READS] ?? null) === 1;
    }
}
