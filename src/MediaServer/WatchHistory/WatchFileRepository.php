<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

use App\Config\SettingsRegistry;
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
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Core\Utils\TitleYear;
use App\MetadataProvider\EpisodeMap\EpisodeMatchState;
use App\MetadataProvider\Support\ShownTitleIdentity;

/** Reads which files the library holds for a saved mark, and what a media server calls them. */
class WatchFileRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, SqliteRunnerFactory $runnerFactory, LoggerInterface $logger)
    {
        $this->runner = $runnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The live files at these paths.
     *
     * @param list<string> $paths
     * @return Result<array<string, WatchFile>> by path
     */
    public function atPaths(array $paths): Result
    {
        return $this->files('mf.file_path', $paths);
    }

    /**
     * The live files of these titles.
     *
     * @param list<int> $titleIds
     * @return Result<array<string, WatchFile>> by path
     */
    public function ofTitles(array $titleIds): Result
    {
        return $this->files('mi.media_title_id', $titleIds);
    }

    /**
     * What a connection calls the items of these files, by path. They are where to look, and the
     * server's answer says whether the item still has the file.
     *
     * @param list<int> $mediaItemIds
     * @return Result<array<int, list<string>>> the server's ids by media item
     */
    public function remoteIds(string $connectionKey, array $mediaItemIds): Result
    {
        $ids = [];
        foreach (array_chunk($mediaItemIds, SettingsRegistry::WATCH_HISTORY_LOOKUP_BATCH_SIZE) as $chunk) {
            foreach ([
                'SELECT mf.media_item_id, s.remote_id FROM media_files mf
                  CROSS JOIN mediaserver_files s ON s.media_file_id = mf.id
                  WHERE mf.deleted_at IS NULL AND s.connection_id IN (SELECT id FROM connections WHERE config_key = :connection_key AND deleted_at IS NULL) AND ',
                'SELECT mf.media_item_id, s.remote_id FROM media_entry_items mf
                  CROSS JOIN mediaserver_entries s ON s.media_entry_id = mf.media_entry_id
                  WHERE s.connection_id IN (SELECT id FROM connections WHERE config_key = :connection_key AND deleted_at IS NULL) AND ',
            ] as $sql) {
                $in = SqlBoundList::in('mf.media_item_id', $chunk, new SqlPlaceholderAllocator());
                /* sql-identifier: two literal statements */
                $rows = $this->runner->fetchAll($sql . $in->sql, $in->bindings + [':connection_key' => [$connectionKey, SQLITE3_TEXT]], 'watch history remote ids', LogCategory::forClass(self::class));
                if ($rows->isFailure()) {
                    return $rows;
                }
                foreach ($rows->getValue() as $row) {
                    $id = RowCast::string($row['remote_id'] ?? null);
                    if ($id !== '') {
                        $ids[RowCast::int($row['media_item_id'] ?? null)][] = $id;
                    }
                }
            }
        }

        return Result::successWithArray(array_map(static fn(array $list): array => array_values(array_unique($list)), $ids), '', LogLevel::Debug);
    }

    /**
     * The names of the titles given that the app still has.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, string>>
     */
    public function titleNames(array $titleIds): Result
    {
        $names = [];
        foreach (array_chunk($titleIds, SettingsRegistry::WATCH_HISTORY_LOOKUP_BATCH_SIZE) as $chunk) {
            $in = SqlFragment::inList('mt.id', $chunk, new SqlPlaceholderAllocator());
            /* sql-identifier: the year is ShownTitleIdentity's code-built SQL, and the ids are a bound placeholder run */
            $rows = $this->runner->fetchAll(
                'SELECT mt.id, mt.title, ' . ShownTitleIdentity::titleYearSql() . ' AS release_year FROM media_titles mt WHERE ' . $in->sql,
                $in->bindings,
                'watch history titles',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $year = RowCast::int($row['release_year'] ?? null);
                $names[RowCast::int($row['id'] ?? null)] = TitleYear::name(RowCast::string($row['title'] ?? null), $year);
            }
        }
        asort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return Result::successWithArray($names, '', LogLevel::Debug);
    }

    /**
     * The live files whose `$column` holds one of `$values`, read in chunks of bound values.
     *
     * @param 'mf.file_path'|'mi.media_title_id' $column
     * @param list<int|string> $values
     * @return Result<array<string, WatchFile>>
     */
    private function files(string $column, array $values): Result
    {
        $rows = [];
        foreach (array_chunk($values, SettingsRegistry::WATCH_HISTORY_LOOKUP_BATCH_SIZE) as $chunk) {
            $in = SqlBoundList::in($column, $chunk, new SqlPlaceholderAllocator());
            /* sql-identifier: $column is one of the two literals above */
            $found = $this->runner->fetchAll(
                'SELECT mf.file_path, mf.media_item_id, mi.media_title_id
                   FROM media_files mf
                   JOIN media_items mi ON mi.id = mf.media_item_id
                  WHERE mf.deleted_at IS NULL AND ' . $in->sql,
                $in->bindings,
                'watch history files',
                LogCategory::forClass(self::class),
            );
            if ($found->isFailure()) {
                return $found;
            }
            $rows = [...$rows, ...$found->getValue()];
        }
        $episodes = $this->episodes(array_values(array_unique(array_map(static fn(array $row): int => RowCast::int($row['media_item_id'] ?? null), $rows))));
        if ($episodes->isFailure()) {
            return $episodes;
        }
        $files = [];
        foreach ($rows as $row) {
            $path = RowCast::string($row['file_path'] ?? null);
            $itemId = RowCast::int($row['media_item_id'] ?? null);
            $files[$path] = new WatchFile($path, RowCast::int($row['media_title_id'] ?? null), $itemId, $episodes->getValue()[$itemId] ?? []);
        }

        return Result::successWithArray($files, '', LogLevel::Debug);
    }

    /**
     * The episodes of each item in its order, each with the provider ids the map is sure of.
     *
     * @param list<int> $itemIds
     * @return Result<array<int, list<array<string, list<string>>>>>
     */
    private function episodes(array $itemIds): Result
    {
        /** @var array<int, array<int, array<string, list<string>>>> $byItem */
        $byItem = [];
        foreach (array_chunk($itemIds, SettingsRegistry::WATCH_HISTORY_LOOKUP_BATCH_SIZE) as $chunk) {
            $allocator = new SqlPlaceholderAllocator();
            $in = SqlBoundList::in('mei.media_item_id', $chunk, $allocator);
            $states = SqlFragment::inList('m.state', [EpisodeMatchState::Sure->value, EpisodeMatchState::Person->value], $allocator);
            $rows = $this->runner->fetchAll(
                'SELECT mei.media_item_id, mei.media_entry_id, m.service, m.provider_id, m.provider_ids_json
                   FROM media_entry_items mei
                   LEFT JOIN metadataprovider_entry_matches m ON m.media_entry_id = mei.media_entry_id AND ' . $states->sql . '
                  WHERE ' . $in->sql . '
                  ORDER BY mei.media_item_id, mei.position',
                $in->bindings + $states->bindings,
                'watch history episodes',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $entryId = RowCast::int($row['media_entry_id'] ?? null);
                $itemId = RowCast::int($row['media_item_id'] ?? null);
                $byItem[$itemId][$entryId] ??= [];
                $service = RowCast::string($row['service'] ?? null);
                if ($service !== '') {
                    $ids = Json::decodeArrayOrEmpty(RowCast::string($row['provider_ids_json'] ?? null));
                    $byItem[$itemId][$entryId][$service] = array_values(array_unique(array_filter(
                        [RowCast::string($row['provider_id'] ?? null), ...array_map(strval(...), array_filter($ids, is_scalar(...)))],
                        static fn(string $id): bool => $id !== '',
                    )));
                }
            }
        }

        return Result::successWithArray(array_map(array_values(...), $byItem), '', LogLevel::Debug);
    }
}
