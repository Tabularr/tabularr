<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeRename;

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
use App\Core\Files\FileTypeService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Core\Utils\TitleYear;
use App\MetadataProvider\Support\MetadataProviderNumberingRow;
use App\MetadataProvider\Support\MetadataProviderWinningRow;

/** Reads what a rename to an episode order needs of a series: its files, who holds it, and the order its provider's list is in. */
class EpisodeRenameRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, SqliteRunnerFactory $runnerFactory, LoggerInterface $logger)
    {
        $this->runner = $runnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The titles the live files at these paths belong to.
     *
     * @param list<string> $paths
     * @return Result<list<int>>
     */
    public function titleIdsOf(array $paths): Result
    {
        $ids = [];
        foreach (array_chunk($paths, SettingsRegistry::WATCH_HISTORY_LOOKUP_BATCH_SIZE) as $chunk) {
            $in = SqlBoundList::in('mf.file_path', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchColumnList(
                'SELECT DISTINCT mi.media_title_id FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id WHERE mf.deleted_at IS NULL AND ' . $in->sql,
                $in->bindings,
                'titles of files',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $id) {
                $ids[RowCast::int($id)] = true;
            }
        }

        return Result::successWithArray(array_keys($ids), 'Titles of files read.', LogLevel::Debug);
    }

    /**
     * The titles of these folders.
     *
     * @param list<string> $titlePaths
     * @return Result<list<int>>
     */
    public function titleIdsAt(array $titlePaths): Result
    {
        $ids = [];
        foreach (array_chunk($titlePaths, SettingsRegistry::WATCH_HISTORY_LOOKUP_BATCH_SIZE) as $chunk) {
            $in = SqlFragment::inList('title_path', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchColumnList('SELECT id FROM media_titles WHERE ' . $in->sql, $in->bindings, 'titles of folders', LogCategory::forClass(self::class));
            if ($rows->isFailure()) {
                return $rows;
            }
            array_push($ids, ...array_map(RowCast::int(...), $rows->getValue()));
        }

        return Result::successWithArray($ids, 'Titles of folders read.', LogLevel::Debug);
    }

    /**
     * The folders among these whose title is a series.
     *
     * @param list<string> $titlePaths
     * @return Result<list<string>>
     */
    public function seriesFoldersAmong(array $titlePaths): Result
    {
        $folders = [];
        foreach (array_chunk($titlePaths, SettingsRegistry::WATCH_HISTORY_LOOKUP_BATCH_SIZE) as $chunk) {
            $in = SqlFragment::inList('title_path', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll(
                'SELECT title_path FROM media_titles WHERE kind = :series_kind AND ' . $in->sql,
                [':series_kind' => [MediaKind::Series->titleKind(), SQLITE3_TEXT], ...$in->bindings],
                'series among folders',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $folders[] = RowCast::string($row['title_path'] ?? null);
            }
        }

        return Result::successWithArray(array_values(array_intersect($titlePaths, $folders)), 'Series among folders read.', LogLevel::Debug);
    }

    /**
     * The series with a live file among these files or below these folders.
     *
     * @param list<int> $mediaFileIds
     * @param list<string> $folders
     * @return Result<list<int>>
     */
    public function seriesOf(array $mediaFileIds, array $folders): Result
    {
        $ids = [];
        $allocator = new SqlPlaceholderAllocator();
        $scopes = array_map(static fn(array $chunk): SqlFragment => SqlFragment::inList('mf.id', $chunk, $allocator), array_chunk($mediaFileIds, SettingsRegistry::WATCH_HISTORY_LOOKUP_BATCH_SIZE));
        foreach (array_map(PathNormalizer::normalize(...), $folders) as $folder) {
            [$low, $high] = PathNormalizer::prefixRange($folder);
            $from = $allocator->next();
            $to = $allocator->next();
            $scopes[] = new SqlFragment("mf.file_path >= {$from} AND mf.file_path < {$to}", [$from => [$low, SQLITE3_TEXT], $to => [$high, SQLITE3_TEXT]]);
        }
        foreach ($scopes as $scope) {
            $rows = $this->runner->fetchColumnList(
                'SELECT /* bulk-read-allow: one id per series */ DISTINCT mi.media_title_id FROM media_files mf
                   JOIN media_items mi ON mi.id = mf.media_item_id
                   JOIN media_titles mt ON mt.id = mi.media_title_id AND mt.kind = :kind
                  WHERE mf.deleted_at IS NULL AND ' . $scope->sql,
                $scope->bindings + [':kind' => [MediaKind::Series->titleKind(), SQLITE3_TEXT]],
                'series of a selection',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $id) {
                $ids[RowCast::int($id)] = true;
            }
        }

        return Result::successWithArray(array_keys($ids), 'Series of a selection read.', LogLevel::Debug);
    }

    /**
     * A title's name, folder, and kind, empty when the app has no such title.
     *
     * @return Result<array{title?: string, titlePath?: string, kind?: string}>
     */
    public function title(int $titleId): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT title, release_year, title_path, kind FROM media_titles WHERE id = :id',
            [':id' => [$titleId, SQLITE3_INTEGER]],
            'title to rename',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $title = $row->getValue();
        $year = RowCast::int($title['release_year'] ?? null);

        return Result::successWithArray($title === null ? [] : [
            'title'     => TitleYear::name(RowCast::string($title['title'] ?? null), $year),
            'titlePath' => RowCast::string($title['title_path'] ?? null),
            'kind'      => RowCast::string($title['kind'] ?? null),
        ], 'Title read.', LogLevel::Debug);
    }

    /**
     * Where a series is now: the title it is, or the one it was merged into, as a folder renamed to a
     * name without its year or ID is found as another title and merged, with that title's folder. It is
     * empty when no live file of the series is left.
     *
     * @return Result<array{titleId?: int, titlePath?: string}>
     */
    public function whereNow(int $titleId): Result
    {
        $row = $this->runner->fetchOne(
            'WITH RECURSIVE kept(id) AS (
                SELECT :id
                UNION
                SELECT t.merged_into_id FROM kept k JOIN media_titles t ON t.id = k.id WHERE t.merged_into_id IS NOT NULL)
             SELECT mt.id, mt.title_path
               FROM kept k JOIN media_titles mt ON mt.id = k.id
              WHERE mt.merged_into_id IS NULL
                AND EXISTS (SELECT 1 FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id WHERE mi.media_title_id = mt.id AND mf.deleted_at IS NULL)',
            [':id' => [$titleId, SQLITE3_INTEGER]],
            'where a series is now',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $title = $row->getValue();

        return Result::successWithArray($title === null ? [] : [
            'titleId'   => RowCast::int($title['id'] ?? null),
            'titlePath' => RowCast::string($title['title_path'] ?? null),
        ], 'The place of the series is read.', LogLevel::Debug);
    }

    /**
     * The entry of a title at the same season and number as each of these entries of another title.
     *
     * @param list<int> $entryIds
     * @return Result<array<int, int>> By the entry asked about, without those the title has none for.
     */
    public function entriesAt(int $titleId, array $entryIds): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT was.id AS was, now.id AS now
               FROM json_each(:entries) asked
               CROSS JOIN media_entries was ON was.id = asked.value
               JOIN media_volumes was_in ON was_in.id = was.media_volume_id
               JOIN media_volumes now_in ON now_in.media_title_id = :title AND now_in.number IS was_in.number
               JOIN media_entries now ON now.media_volume_id = now_in.id AND now.number IS was.number',
            [':entries' => [(string) Json::encodeValue($entryIds), SQLITE3_TEXT], ':title' => [$titleId, SQLITE3_INTEGER]],
            'entries at the same numbers',
            LogCategory::forClass(self::class),
        );

        if ($rows->isFailure()) {
            return $rows;
        }
        $entries = [];
        foreach ($rows->getValue() as $row) {
            $entries[RowCast::int($row['was'] ?? null)] = RowCast::int($row['now'] ?? null);
        }

        return Result::successWithArray($entries, 'Entries at the same numbers read.', LogLevel::Debug);
    }

    /**
     * The video files of a series with the episodes each holds. A file without a season, such as a
     * trailer, is left out.
     *
     * @return Result<list<EpisodeRenameFile>> By path.
     */
    public function files(int $titleId): Result
    {
        // CROSS JOIN keeps the read inside the title, as the episode map's own read does.
        $rows = $this->runner->fetchAll(
            'SELECT mf.id, mf.media_item_id, mf.file_path, mf.file_extension, mv.number AS season_number, me.number, me.id AS entry_id,
                    (SELECT json_group_array(s.media_entry_id) FROM media_entry_item_spans s WHERE s.media_item_id = mei.media_item_id
                        AND s.ended_at = (SELECT MAX(l.ended_at) FROM media_entry_item_spans l WHERE l.media_item_id = mei.media_item_id)) AS came_from
               FROM media_entries me
              CROSS JOIN media_entry_items mei ON mei.media_entry_id = me.id
               JOIN media_volumes mv ON mv.id = me.media_volume_id AND mv.number IS NOT NULL
               JOIN media_files mf ON mf.media_item_id = mei.media_item_id AND mf.deleted_at IS NULL
              WHERE me.media_title_id = :media_title_id
              ORDER BY mf.file_path, mei.position',
            [':media_title_id' => [$titleId, SQLITE3_INTEGER]],
            'files to rename',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $primary = array_fill_keys(FileTypeService::primaryMediaExtensions(), true);
        $held = [];
        foreach ($rows->getValue() as $row) {
            if (!isset($primary[strtolower(RowCast::string($row['file_extension'] ?? null))])) {
                continue;
            }
            $path = RowCast::string($row['file_path'] ?? null);
            $held[$path]['id'] = RowCast::int($row['id'] ?? null);
            $held[$path]['item'] = RowCast::int($row['media_item_id'] ?? null);
            $held[$path]['season'] = RowCast::int($row['season_number'] ?? null);
            $held[$path]['episodes'][] = RowCast::int($row['number'] ?? null);
            $held[$path]['entries'][] = RowCast::int($row['entry_id'] ?? null);
            $held[$path]['from'] = array_map(Cast::toInt(...), array_values(Json::decodeArrayOrEmpty(RowCast::string($row['came_from'] ?? null))));
            $held[$path]['numbers'][] = [RowCast::int($row['season_number'] ?? null), RowCast::int($row['number'] ?? null)];
        }
        $files = [];
        foreach ($held as $path => $file) {
            $files[] = new EpisodeRenameFile($file['id'], (string) $path, $file['season'], $file['episodes'], $file['entries'], mediaItemId: $file['item'], numbers: $file['numbers'], cameFrom: $file['from']);
        }

        return Result::successWithArray($files, 'Files read.', LogLevel::Debug);
    }

    /**
     * The media managers that hold each of these titles, by type. A row without the manager's id
     * of the title holds only what the manager's lookup knows of a title it does not hold, as after
     * a person deleted the series in Sonarr, so it names no manager.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, list<string>>> By title, a title no manager holds left out.
     */
    public function managersOf(array $titleIds): Result
    {
        return $this->servicesOf('mediamanager_titles', $titleIds, " AND s.remote_id IS NOT NULL AND s.remote_id <> ''");
    }

    /**
     * The media servers that hold each of these titles, by type.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, list<string>>> By title, a title no server holds left out.
     */
    public function serversOf(array $titleIds): Result
    {
        return $this->servicesOf('mediaserver_titles', $titleIds);
    }

    /**
     * What each media server in use calls these series, by connection key.
     *
     * @param list<int> $titleIds
     * @return Result<array<string, array<string, array{title: string, titleId: int}>>> The series by connection and by the server's id.
     */
    public function seriesOnServers(array $titleIds): Result
    {
        $series = [];
        foreach (array_chunk($titleIds, SettingsRegistry::WATCH_HISTORY_LOOKUP_BATCH_SIZE) as $chunk) {
            $in = SqlFragment::inList('s.media_title_id', $chunk, new SqlPlaceholderAllocator());
            /* sql-identifier: ConnectionInUseSql and the winning row builders give static SQL over literal aliases */
            $rows = $this->runner->fetchAll(
                "SELECT c.config_key, s.remote_id, s.media_title_id, COALESCE(NULLIF(s.title, ''), mt.title) AS title
                   FROM mediaserver_titles s
                   JOIN connections c ON c.id = s.connection_id AND c.deleted_at IS NULL
                   JOIN media_titles mt ON mt.id = s.media_title_id
                  WHERE s.remote_id IS NOT NULL AND " . ConnectionInUseSql::predicate('s.connection_id') . ' AND ' . $in->sql . '
                  ORDER BY c.config_key, s.remote_id',
                $in->bindings,
                'series on the media servers',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $series[RowCast::string($row['config_key'] ?? null)][RowCast::string($row['remote_id'] ?? null)] = [
                    'title'   => RowCast::string($row['title'] ?? null),
                    'titleId' => RowCast::int($row['media_title_id'] ?? null),
                ];
            }
        }

        return Result::successWithArray($series, 'Series on the media servers read.', LogLevel::Debug);
    }

    /**
     * The provider type whose stored order Tabularr numbers a series by, `$tvdb` or `$tmdb`, as
     * {@see MetadataProviderNumberingRow} decides it for every read of that order.
     *
     * @return Result<string>
     */
    public function numberedBy(int $titleId, string $tmdb, string $tvdb): Result
    {
        /* sql-identifier: the winning rows and the numbering rule are literal SQL over literal aliases */
        $row = $this->runner->fetchOne(
            'SELECT CASE WHEN ' . MetadataProviderNumberingRow::byTvdbSql('p', 'v') . ' THEN :tvdb ELSE :tmdb END AS service
               FROM media_titles mt
               LEFT JOIN metadataprovider_titles p ON p.id = ' . MetadataProviderWinningRow::episodesFirstRowIdSql('mt.id', ':tmdb') . '
               LEFT JOIN metadataprovider_titles v ON v.id = ' . MetadataProviderWinningRow::episodesFirstRowIdSql('mt.id', ':tvdb') . '
              WHERE mt.id = :media_title_id',
            [':media_title_id' => [$titleId, SQLITE3_INTEGER], ':tmdb' => [$tmdb, SQLITE3_TEXT], ':tvdb' => [$tvdb, SQLITE3_TEXT]],
            'provider a series is numbered by',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }

        $service = RowCast::string(($row->getValue() ?? [])['service'] ?? null);

        return Result::successWithString($service !== '' ? $service : $tmdb, 'Provider the series is numbered by read.', LogLevel::Debug);
    }

    /**
     * The order the provider's stored list of a series is in, empty where it holds none.
     *
     * @return Result<array{connectionId?: int, order?: string, name?: string, request?: string, fellBack?: bool}>
     */
    public function providerList(int $titleId, string $service): Result
    {
        /* sql-identifier: connectionIsOn() is literal SQL over a literal column */
        $row = $this->runner->fetchOne(
            'SELECT connection_id, episode_order, episode_order_name, episode_order_request, episode_order_fell_back
               FROM metadataprovider_titles
              WHERE media_title_id = :media_title_id AND service = :service AND episodes_fetched_at IS NOT NULL
                AND ' . MetadataProviderWinningRow::connectionIsOn('connection_id') . '
              ORDER BY connection_id, id',
            [':media_title_id' => [$titleId, SQLITE3_INTEGER], ':service' => [$service, SQLITE3_TEXT]],
            'provider list to rename to',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $list = $row->getValue();

        return Result::successWithArray($list === null ? [] : [
            'connectionId' => RowCast::int($list['connection_id'] ?? null),
            'order'        => RowCast::string($list['episode_order'] ?? null),
            'name'         => RowCast::string($list['episode_order_name'] ?? null),
            'request'      => RowCast::string($list['episode_order_request'] ?? null),
            'fellBack'     => RowCast::int($list['episode_order_fell_back'] ?? null) === 1,
        ], 'Provider list read.', LogLevel::Debug);
    }

    /**
     * @param 'mediamanager_titles'|'mediaserver_titles' $table
     * @param list<int> $titleIds
     * @param string $held A literal condition on the row that holds the title, '' for none.
     * @return Result<array<int, list<string>>>
     */
    private function servicesOf(string $table, array $titleIds, string $held = ''): Result
    {
        $services = [];
        foreach (array_chunk($titleIds, SettingsRegistry::WATCH_HISTORY_LOOKUP_BATCH_SIZE) as $chunk) {
            $in = SqlFragment::inList('s.media_title_id', $chunk, new SqlPlaceholderAllocator());
            /* sql-identifier: $table is one of the two literals above, and $held a literal of managersOf() */
            $rows = $this->runner->fetchAll(
                'SELECT DISTINCT s.media_title_id, s.service FROM ' . $table . ' s
                   JOIN connections c ON c.id = s.connection_id AND c.deleted_at IS NULL
                  WHERE ' . $in->sql . $held . ' ORDER BY s.media_title_id, s.service',
                $in->bindings,
                'services that hold a title',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $services[RowCast::int($row['media_title_id'] ?? null)][] = RowCast::string($row['service'] ?? null);
            }
        }

        return Result::successWithArray($services, 'Services read.', LogLevel::Debug);
    }
}
