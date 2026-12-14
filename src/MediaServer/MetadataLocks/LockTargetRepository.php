<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundList;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\EpisodeGuard\ShownEpisodeKind;

/** Reads what the media servers call the episodes and movies of chosen files, as of their last syncs. */
class LockTargetRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Every item the enabled servers of these types hold for an episode or a movie of one of these
     * files. An episode or a movie with several files can have an item for each, and the item's own
     * page says which. A movie's item is its title's, which the server reads as one.
     *
     * @param list<string> $paths
     * @param list<string> $types
     * @return Result<list<LockTarget>>
     */
    public function ofFiles(array $paths, array $types): Result
    {
        $targets = [];
        foreach (array_chunk($types === [] ? [] : $paths, SettingsRegistry::METADATA_LOCK_BATCH_SIZE) as $chunk) {
            $allocator = new SqlPlaceholderAllocator();
            $in = SqlBoundList::in('mf.file_path', $chunk, $allocator);
            $of = SqlFragment::inList('c.type', $types, $allocator);
            /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
            $rows = $this->runner->fetchAll(
                'SELECT DISTINCT c.id AS connection_id, c.config_key, mf.file_path, s.remote_id, s.guid, s.title, s.volume_number, s.entry_number, s.shown_episode,
                        EXISTS (SELECT 1 FROM mediaserver_titles t WHERE t.media_title_id = mt.id AND t.connection_id = s.connection_id
                                   AND t.remote_library_id IS s.remote_library_id AND t.matched_another_work = 1) AS another_work
                   FROM media_files mf
                   JOIN media_items mi ON mi.id = mf.media_item_id
                   JOIN media_titles mt ON mt.id = mi.media_title_id AND mt.kind = :kind
                   JOIN media_entry_items mei ON mei.media_item_id = mi.id
                   JOIN mediaserver_entries s ON s.media_entry_id = mei.media_entry_id
                   JOIN connections c ON c.id = s.connection_id AND ' . ConnectionInUseSql::row('c') . '
                  WHERE ' . $in->sql . ' AND mf.deleted_at IS NULL AND ' . $of->sql . "
                    AND s.remote_id IS NOT NULL AND s.remote_id <> ''
                  UNION ALL
                 SELECT DISTINCT c.id, c.config_key, mf.file_path, s.remote_id, s.guid, s.title, 0, 0, NULL, s.matched_another_work
                   FROM media_files mf
                   JOIN media_items mi ON mi.id = mf.media_item_id
                   JOIN media_titles mt ON mt.id = mi.media_title_id AND mt.kind = :movie
                   JOIN mediaserver_titles s ON s.media_title_id = mt.id
                   JOIN connections c ON c.id = s.connection_id AND " . ConnectionInUseSql::row('c') . "
                  WHERE " . $in->sql . ' AND mf.deleted_at IS NULL AND ' . $of->sql . "
                    AND s.remote_id IS NOT NULL AND s.remote_id <> ''
                  ORDER BY connection_id, file_path, remote_id",
                $in->bindings + $of->bindings + [':kind' => [MediaKind::Series->titleKind(), SQLITE3_TEXT], ':movie' => [MediaKind::Movie->titleKind(), SQLITE3_TEXT]],
                'media server items of files',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $targets[] = new LockTarget(
                    RowCast::int($row['connection_id'] ?? null),
                    RowCast::string($row['config_key'] ?? null),
                    RowCast::string($row['file_path'] ?? null),
                    RowCast::string($row['remote_id'] ?? null),
                    RowCast::string($row['guid'] ?? null),
                    RowCast::string($row['title'] ?? null),
                    RowCast::int($row['volume_number'] ?? null),
                    RowCast::int($row['entry_number'] ?? null),
                    ShownEpisodeKind::tryFrom(RowCast::string($row['shown_episode'] ?? null)),
                    RowCast::int($row['another_work'] ?? null) === 1,
                );
            }
        }

        return Result::successWithArray($targets, '', LogLevel::Debug);
    }

    /**
     * What the enabled servers of these types call the series or the movie of a title folder, matched
     * right or not. A server that shows two folders as one series has it under one of their titles
     * alone, and the locks kept of the other's episodes name it.
     *
     * @param list<string> $types
     * @return Result<list<array{connectionId: int, connectionKey: string, showId: string}>>
     */
    public function showsOfTitle(string $titlePath, array $types): Result
    {
        if ($types === []) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $of = SqlFragment::inList('c.type', $types, new SqlPlaceholderAllocator());
        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
        $rows = $this->runner->fetchAll(
            "SELECT c.id AS connection_id, c.config_key, s.remote_id
               FROM (SELECT t.connection_id, t.remote_id
                       FROM media_titles mt
                       JOIN mediaserver_titles t ON t.media_title_id = mt.id
                      WHERE mt.title_path = :title_path AND mt.kind IN (:kind, :movie) AND t.remote_id IS NOT NULL AND t.remote_id <> ''
                      UNION
                     SELECT k.connection_id, k.show_remote_id
                       FROM media_titles mt
                       JOIN media_entries me ON me.media_title_id = mt.id
                       JOIN mediaserver_entries e ON e.media_entry_id = me.id
                       JOIN mediaserver_field_locks k ON k.connection_id = e.connection_id AND k.remote_id = e.remote_id
                      WHERE mt.title_path = :title_path AND mt.kind = :kind) s
               JOIN connections c ON c.id = s.connection_id AND " . ConnectionInUseSql::row('c') . "
              WHERE " . $of->sql . '
              ORDER BY c.id, s.remote_id',
            $of->bindings + [':title_path' => [$titlePath, SQLITE3_TEXT], ':kind' => [MediaKind::Series->titleKind(), SQLITE3_TEXT], ':movie' => [MediaKind::Movie->titleKind(), SQLITE3_TEXT]],
            'media server series or movie of a folder',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(static fn(array $row): array => [
            'connectionId'  => RowCast::int($row['connection_id'] ?? null),
            'connectionKey' => RowCast::string($row['config_key'] ?? null),
            'showId'        => RowCast::string($row['remote_id'] ?? null),
        ], $rows->getValue()), '', LogLevel::Debug);
    }

    /**
     * The folder of a series or a movie, '' for a title that is neither.
     *
     * @return Result<string>
     */
    public function titlePath(int $titleId): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT title_path FROM media_titles WHERE id = :id AND kind IN (:kind, :movie)',
            [':id' => [$titleId, SQLITE3_INTEGER], ':kind' => [MediaKind::Series->titleKind(), SQLITE3_TEXT], ':movie' => [MediaKind::Movie->titleKind(), SQLITE3_TEXT]],
            'folder of a series or a movie',
            LogCategory::forClass(self::class),
        );

        return $row->isFailure() ? $row : Result::successWithString(is_array($row->getValue()) ? RowCast::string($row->getValue()['title_path'] ?? null) : '', '', LogLevel::Debug);
    }

    /**
     * The libraries of a server that hold these series or movies as items other than these, by name.
     *
     * @param non-empty-list<string> $showIds
     * @return Result<list<string>>
     */
    public function otherLibraries(int $connectionId, array $showIds): Result
    {
        $allocator = new SqlPlaceholderAllocator();
        $in = SqlFragment::inList('s.remote_id', $showIds, $allocator);
        $same = SqlFragment::inList('o.remote_id', $showIds, $allocator);
        $rows = $this->runner->fetchAll(
            "SELECT DISTINCT COALESCE(NULLIF(l.title, ''), o.remote_library_id) AS library
               FROM mediaserver_titles s
               JOIN mediaserver_titles o ON o.connection_id = s.connection_id AND o.guid = s.guid AND NOT (" . $same->sql . ')
               LEFT JOIN mediaserver_libraries l ON l.connection_id = o.connection_id AND l.remote_library_id = o.remote_library_id
              WHERE s.connection_id = :connection_id AND ' . $in->sql . " AND s.guid LIKE 'plex://%'
              ORDER BY library",
            $in->bindings + $same->bindings + [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'other libraries of a series',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_values(array_filter(
            array_map(static fn(array $row): string => RowCast::string($row['library'] ?? null), $rows->getValue()),
            static fn(string $library): bool => $library !== '',
        )), '', LogLevel::Debug);
    }
}
