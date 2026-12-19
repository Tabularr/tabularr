<?php

declare(strict_types=1);

namespace App\MediaManager\Repositories;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionDataCounter;
use App\Connections\Registry\ConnectionDataKind;
use App\Connections\Registry\ConnectionDataPurge;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionRows;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\MissingConnectionSql;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Merge\MediaTitleOwedMergeRepository;

/**
 * Deletes everything a media manager connection stored: its satellite rows, title names, tags,
 * auto tagging rules, and custom formats, the records of what was read from it, and the answers
 * that it holds no item for a title. Each title that loses a row is owed a merge.
 *
 * Trash restore records stay, because a connection re-added with the same config key gets its
 * old id back and still uses them.
 */
final class MediaManagerDataPurge implements ConnectionDataPurge
{
    /** What a person would miss, and the query that counts it. */
    private const array COUNTS = [
        [ConnectionDataKind::Titles, 'SELECT COUNT(*) AS row_count FROM mediamanager_titles WHERE connection_id = :connection_id'],
        [ConnectionDataKind::Episodes, 'SELECT COUNT(*) AS row_count FROM mediamanager_entries WHERE connection_id = :connection_id'],
        [ConnectionDataKind::Files, 'SELECT COUNT(*) AS row_count FROM mediamanager_files WHERE connection_id = :connection_id'],
        [ConnectionDataKind::AlternateTitles, 'SELECT COUNT(*) AS row_count FROM media_title_names WHERE connection_id = :connection_id'],
        [ConnectionDataKind::Tags, 'SELECT COUNT(*) AS row_count FROM mediamanager_tags WHERE connection_id = :connection_id'],
        [ConnectionDataKind::CustomFormats, 'SELECT COUNT(*) AS row_count FROM mediamanager_custom_formats WHERE connection_id = :connection_id'],
        [ConnectionDataKind::AutoTaggingRules, 'SELECT COUNT(*) AS row_count FROM mediamanager_auto_tag_rules WHERE connection_id = :connection_id'],
    ];

    /** The catalogs, then the records of what was read from the connection. */
    private const array SMALL_TABLES = [
        'DELETE FROM mediamanager_file_custom_formats
          WHERE mediamanager_custom_format_id IN (SELECT id FROM mediamanager_custom_formats WHERE connection_id = :connection_id)',
        'DELETE FROM mediamanager_custom_formats WHERE connection_id = :connection_id',
        'DELETE FROM mediamanager_tags WHERE connection_id = :connection_id',
        'DELETE FROM mediamanager_auto_tag_rules WHERE connection_id = :connection_id',
        'DELETE FROM mediamanager_empty_tag_catalogs WHERE connection_id = :connection_id',
        "DELETE FROM scan_owed_work_items WHERE reason = 'media-manager-path' AND source = CAST(:connection_id AS TEXT)",
        'DELETE FROM mediamanager_released_titles WHERE connection_id = :connection_id',
        'DELETE FROM "runtime"."mediamanager_library_fills" WHERE connection_id = :connection_id',
        'DELETE FROM "runtime"."mediamanager_artist_folders" WHERE connection_id = :connection_id',
    ];

    public function __construct(
        private readonly ConnectionRows $rows,
        private readonly MediaTitleOwedMergeRepository $owedMerges,
    ) {}

    public function clear(int $connectionId): \Generator
    {
        yield from $this->rows->delete('mediamanager_titles', $connectionId, SettingsRegistry::CONNECTION_CLEAR_ROW_CHUNK, fn(array $ids): Result
            => $this->owe('SELECT DISTINCT media_title_id FROM mediamanager_titles WHERE ', 'id', $ids));
        yield from $this->rows->delete('mediamanager_volumes', $connectionId, SettingsRegistry::CONNECTION_CLEAR_ROW_CHUNK, fn(array $ids): Result
            => $this->owe('SELECT DISTINCT v.media_title_id FROM mediamanager_volumes s JOIN media_volumes v ON v.id = s.media_volume_id WHERE ', 's.id', $ids));
        yield from $this->rows->delete('mediamanager_entries', $connectionId, SettingsRegistry::CONNECTION_CLEAR_ROW_CHUNK, fn(array $ids): Result
            => $this->owe('SELECT DISTINCT e.media_title_id FROM mediamanager_entries s JOIN media_entries e ON e.id = s.media_entry_id WHERE ', 's.id', $ids));
        yield from $this->rows->delete('mediamanager_files', $connectionId, SettingsRegistry::CONNECTION_CLEAR_FILE_CHUNK, $this->deleteFileFormats(...));
        yield from $this->rows->delete('media_title_names', $connectionId, SettingsRegistry::CONNECTION_CLEAR_ROW_CHUNK);
        yield $this->rows->execute($connectionId, self::SMALL_TABLES);
        yield $this->clearProbes($connectionId);
    }

    public function countData(int $connectionId): Result
    {
        return ConnectionDataCounter::count($this->rows->runner(), $connectionId, self::COUNTS, LogCategory::forClass(self::class));
    }

    /**
     * @param list<int> $ids
     * @return Result<null>
     */
    private function owe(string $select, string $column, array $ids): Result
    {
        $in = SqlFragment::inList($column, $ids, new SqlPlaceholderAllocator());
        /* sql-identifier: $select and $column are literals of clear() */
        $titles = $this->rows->runner()->fetchColumnList($select . $in->sql, $in->bindings, 'titles losing a source', LogCategory::forClass(self::class));

        return $titles->isFailure() ? $titles : $this->owedMerges->owe(array_map(RowCast::int(...), $titles->getValue()));
    }

    /**
     * @param list<int> $fileIds
     * @return Result<int>
     */
    private function deleteFileFormats(array $fileIds): Result
    {
        $in = SqlFragment::inList('mediamanager_file_id', $fileIds, new SqlPlaceholderAllocator());

        return $this->rows->runner()->execute('DELETE FROM mediamanager_file_custom_formats WHERE ' . $in->sql, $in->bindings, 'clear file custom formats', LogCategory::forClass(self::class));
    }

    /**
     * Deletes the no-item answers of the titles the connection could have answered for: the ones
     * under its library paths, and every title of its kind when no other manager of the kind is
     * left. A title whose answer goes is asked about once at the next scan.
     *
     * @return Result<int>
     */
    private function clearProbes(int $connectionId): Result
    {
        $row = $this->rows->runner()->fetchOne('SELECT COALESCE((SELECT service FROM connection_data_clears WHERE connection_id = connections.id), type) AS type FROM connections WHERE id = :connection_id', [':connection_id' => [$connectionId, SQLITE3_INTEGER]], 'connection type', LogCategory::forClass(self::class));
        if ($row->isFailure()) {
            return $row;
        }
        $kind = ConnectionTypes::find(RowCast::string($row->getValue()['type'] ?? null))?->libraryKind;
        if ($kind === null) {
            return Result::successWithInt(0, 'The connection answers for no kind.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $peers = SqlFragment::inList('peer.type', self::typesOfKind($kind), new SqlPlaceholderAllocator());

        /* sql-identifier: MissingConnectionSql returns literals */
        return $this->rows->inTransaction(fn(): Result => $this->rows->runner()->execute(
            'DELETE FROM mediamanager_title_absences WHERE media_title_id IN (
                 SELECT t.id FROM media_titles t
                  WHERE t.kind = :kind
                    AND (NOT EXISTS (SELECT 1 FROM connections peer WHERE ' . MissingConnectionSql::keepsData('peer') . ' AND peer.id <> :connection_id AND ' . $peers->sql . ')
                         OR EXISTS (SELECT 1 FROM library_paths lp
                                     WHERE lp.media_manager_connection_id = :connection_id AND lp.deleted_at IS NULL
                                       AND substr(t.title_path, 1, length(lp.path) + 1) = lp.path || \'/\')))',
            [':kind' => [$kind->titleKind(), SQLITE3_TEXT], ':connection_id' => [$connectionId, SQLITE3_INTEGER], ...$peers->bindings],
            'clear title absences',
            LogCategory::forClass(self::class),
        ));
    }

    /** @return list<string> */
    private static function typesOfKind(MediaKind $kind): array
    {
        return array_values(array_filter(
            ConnectionRole::MediaManager->types(),
            static fn(string $type): bool => ConnectionTypes::find($type)?->libraryKind === $kind,
        ));
    }
}
