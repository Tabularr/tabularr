<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\MetadataProvider\EpisodeMap\EpisodeMapTitles;
use App\MetadataProvider\Support\TitleIdConflicts;

/**
 * The reads and writes that hand an emptied title's matches to the new titles that took its
 * files, for {@see EmptiedTitleHandover}. Each write copies a row only where the new title holds
 * none of its own for the same connection, so what a source already answered about the new title
 * stays as it is. The choices and tags are carried by {@see TitleFoldRepository}, which a fold
 * uses for the same parts.
 */
class TitleHandoverRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The title of each item.
     *
     * @param list<int> $itemIds
     * @return Result<array<int, int>> item id => title id
     */
    public function titlesOfItems(array $itemIds): Result
    {
        $read = $this->fetchByIds(
            $itemIds,
            static fn(string $in): string => "SELECT id, media_title_id AS value FROM media_items WHERE id IN ($in)",
            [],
            'findTitlesOfHandedOverItems',
        );
        if ($read->isFailure()) {
            return $read;
        }
        $titles = [];
        foreach ($read->getValue() as $row) {
            $titles[RowCast::int($row['id'] ?? null)] = RowCast::int($row['value'] ?? null);
        }

        return Result::successWithArray($titles);
    }

    /**
     * The folder of each title.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, string>> title id => title path
     */
    public function titlePaths(array $titleIds): Result
    {
        $read = $this->fetchByIds(
            $titleIds,
            static fn(string $in): string => "SELECT id, title_path AS value FROM media_titles WHERE id IN ($in)",
            [],
            'findPathsOfHandedOverTitles',
        );
        if ($read->isFailure()) {
            return $read;
        }
        $paths = [];
        foreach ($read->getValue() as $row) {
            $paths[RowCast::int($row['id'] ?? null)] = RowCast::string($row['value'] ?? null);
        }

        return Result::successWithArray($paths);
    }

    /**
     * The titles of `$titleIds` that hold no live file.
     *
     * @param list<int> $titleIds
     * @return Result<list<int>>
     */
    public function titlesWithoutLiveFiles(array $titleIds): Result
    {
        return $this->idsOf($this->fetchByIds(
            $titleIds,
            static fn(string $in): string => "SELECT t.id FROM media_titles t
              WHERE t.id IN ($in)
                AND NOT EXISTS (SELECT 1 FROM media_items i JOIN media_files f ON f.media_item_id = i.id
                                 WHERE i.media_title_id = t.id AND f.deleted_at IS NULL)",
            [],
            'findEmptiedTitles',
        ));
    }

    /**
     * The titles of `$titleIds` made at or after `$since`, which are the titles a scan that
     * started then made.
     *
     * @param list<int> $titleIds
     * @return Result<list<int>>
     */
    public function titlesMadeSince(array $titleIds, string $since): Result
    {
        return $this->idsOf($this->fetchByIds(
            $titleIds,
            static fn(string $in): string => "SELECT id FROM media_titles WHERE id IN ($in) AND created_at >= :since",
            [':since' => [$since, SQLITE3_TEXT]],
            'findTitlesMadeByTheScan',
        ));
    }

    /**
     * Whether the emptied title went whole to the new title: every file row the emptied title
     * still holds, a deleted one included, lies in the new title's folder, and no title other than
     * these two holds a live file in the emptied title's folder. A relink names only the files one
     * scan moved, so a title split by two scans, or one whose other files a removed library took
     * away, would otherwise look as if it went whole to the title one scan saw.
     *
     * @return Result<bool>
     */
    public function wentWholeTo(int $fromTitleId, int $toTitleId): Result
    {
        $read = $this->runner->fetchOne(
            "SELECT
               (SELECT title_path FROM media_titles WHERE id = :from) AS from_path,
               (SELECT title_path FROM media_titles WHERE id = :to) AS to_path,
               EXISTS (SELECT 1 FROM media_items i JOIN media_files f ON f.media_item_id = i.id
                        JOIN media_titles nt ON nt.id = :to
                        WHERE i.media_title_id = :from
                          AND NOT (f.file_path > nt.title_path || '/' AND f.file_path < nt.title_path || '0')) AS outside,
               EXISTS (SELECT 1 FROM media_titles ft JOIN media_titles ot
                          ON ot.title_path > ft.title_path || '/' AND ot.title_path < ft.title_path || '0'
                        JOIN media_items i ON i.media_title_id = ot.id
                        JOIN media_files f ON f.media_item_id = i.id AND f.deleted_at IS NULL
                        WHERE ft.id = :from AND ot.id NOT IN (:from, :to)) AS shared",
            [':from' => [$fromTitleId, SQLITE3_INTEGER], ':to' => [$toTitleId, SQLITE3_INTEGER]],
            'findWhetherATitleWentWhole',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }
        $row = $read->getValue() ?? [];
        // A title with no folder cannot say which titles lie in it, so it goes whole to none.
        $whole = RowCast::string($row['from_path'] ?? null) !== ''
            && RowCast::string($row['to_path'] ?? null) !== ''
            && RowCast::int($row['outside'] ?? null) === 0
            && RowCast::int($row['shared'] ?? null) === 0;

        return Result::successWithBool($whole);
    }

    /**
     * Gives the new title a copy of each media manager row of the emptied title, a Sonarr, Radarr,
     * or Lidarr match, for each connection the new title holds no row of, and of what a manager
     * that let the emptied title go held it with.
     *
     * @return Result<int> The rows copied.
     */
    public function carryMediaManagerRows(int $fromTitleId, int $toTitleId, string $now): Result
    {
        $columns = 'connection_id, service, remote_id, title, slug, title_sort, original_title, status, year, release_date, duration,
                    tvdb_id, tmdb_id, imdb_id, certification, genres_json, tags_json, studio, original_language, monitored, quality_profile,
                    rating_imdb, rating_tmdb, rating_metacritic, rating_rt_critic, rating_community, album_type, artist_title, artist_remote_id,
                    musicbrainz_release_group_id, musicbrainz_artist_id, artwork_flags, remote_added_at, remote_updated_at, created_at,
                    tvmaze_id, episode_order, episode_order_name, metadata_language, summary_id, home_release_date, collection, series_type';

        $released = 'connection_id, service, quality_profile, monitored, series_type, genres_json, tvdb_id, tmdb_id,
                     musicbrainz_artist_id, musicbrainz_release_group_id, artist_title, released_at';
        $kept = $this->runner->execute(
            "INSERT OR IGNORE INTO mediamanager_released_titles (media_title_id, $released)
             SELECT :to, $released FROM mediamanager_released_titles WHERE media_title_id = :from",
            [':from' => [$fromTitleId, SQLITE3_INTEGER], ':to' => [$toTitleId, SQLITE3_INTEGER]],
            'carry what a released title was held with',
            LogCategory::forClass(self::class),
        );
        if ($kept->isFailure()) {
            return $kept;
        }

        return $this->runner->execute(
            "INSERT OR IGNORE INTO mediamanager_titles (media_title_id, updated_at, $columns)
             SELECT :to, :now, $columns FROM mediamanager_titles WHERE media_title_id = :from",
            [':from' => [$fromTitleId, SQLITE3_INTEGER], ':to' => [$toTitleId, SQLITE3_INTEGER], ':now' => [$now, SQLITE3_TEXT]],
            'carryMediaManagerRows',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Gives the new title a copy of each metadata provider record of the emptied title, a TMDB or
     * TheTVDB match, for each connection the new title holds no record of.
     *
     * @return Result<int> The records copied.
     */
    public function carryProviderRecords(int $fromTitleId, int $toTitleId, string $now): Result
    {
        $columns = 'connection_id, service, provider_id, match_kind, match_source, match_scheme, match_external_id, match_score,
                    title, original_title, year, release_date, original_language, original_language_code, origin_countries_json,
                    spoken_languages_json, status, duration, certification, genres_json, studio, rating_tmdb, tvdb_id, tmdb_id, imdb_id,
                    fetched_at, failed_at, failure, created_at, episode_order, episode_order_name, episode_order_request,
                    episode_order_source, episode_order_fell_back, episode_orders_json, episodes_fetched_at, episodes_failure';
        $bindings = [':from' => [$fromTitleId, SQLITE3_INTEGER], ':to' => [$toTitleId, SQLITE3_INTEGER]];
        // The connections the new title already holds a record of keep that record and what the
        // episode map worked out for it, so only a copied record takes the emptied title's.
        $held = $this->runner->fetchColumnList(
            'SELECT connection_id FROM metadataprovider_titles WHERE media_title_id = :to',
            [':to' => [$toTitleId, SQLITE3_INTEGER]],
            'carryProviderRecords held',
            LogCategory::forClass(self::class),
        );
        if ($held->isFailure()) {
            return $held;
        }
        $copied = $this->runner->execute(
            "INSERT OR IGNORE INTO metadataprovider_titles (media_title_id, updated_at, $columns)
             SELECT :to, :now, $columns FROM metadataprovider_titles WHERE media_title_id = :from",
            $bindings + [':now' => [$now, SQLITE3_TEXT]],
            'carryProviderRecords',
            LogCategory::forClass(self::class),
        );
        if ($copied->isFailure()) {
            return $copied;
        }
        $heldIds = Json::encodeValue(array_map(RowCast::int(...), $held->getValue())) ?? '[]';
        // Whether the record's IDs conflict with the title's other sources goes with the copy.
        /* sql-identifier: the table is a literal of TitleIdConflicts, and every value is bound */
        $conflicts = $this->runner->execute(
            'INSERT OR IGNORE INTO ' . TitleIdConflicts::TABLE . ' (media_title_id, connection_id)
             SELECT :to, c.connection_id FROM ' . TitleIdConflicts::TABLE . ' c
              WHERE c.media_title_id = :from AND c.connection_id <> ' . TitleIdConflicts::NFO_FILE . '
                AND c.connection_id IN (SELECT connection_id FROM metadataprovider_titles WHERE media_title_id = :from)
                AND c.connection_id NOT IN (SELECT value FROM json_each(:held))',
            $bindings + [':held' => [$heldIds, SQLITE3_TEXT]],
            'carryProviderRecords id conflict',
            LogCategory::forClass(self::class),
        );
        if ($conflicts->isFailure()) {
            return $conflicts;
        }
        // Whether the files fit the record's order goes with the copy, and the episode map counts the
        // rest again for the new title, because it holds other files.
        /* sql-identifier: the map's table is a literal of EpisodeMapTitles, and every value is bound */
        $fit = $this->runner->execute(
            'INSERT OR IGNORE INTO ' . EpisodeMapTitles::TABLE . ' (provider_title_id, episodes_fit)
             SELECT t.id, m.episodes_fit
               FROM metadataprovider_titles f
               JOIN ' . EpisodeMapTitles::TABLE . ' m ON m.provider_title_id = f.id AND m.episodes_fit IS NOT NULL
               JOIN metadataprovider_titles t ON t.media_title_id = :to AND t.connection_id = f.connection_id
              WHERE f.media_title_id = :from AND f.connection_id NOT IN (SELECT value FROM json_each(:held))',
            $bindings + [':held' => [$heldIds, SQLITE3_TEXT]],
            'carryProviderRecords episode fit',
            LogCategory::forClass(self::class),
        );

        return $fit->isFailure() ? $fit : $copied;
    }

    /**
     * Points each media server row of the emptied title at the new title, for each connection the
     * new title holds no row of. A media server keys its row by the item it holds, so the row
     * cannot be copied, and the caller moves it only when every file of the emptied title went to
     * this one new title, which then holds every file the server's item describes.
     *
     * @return Result<int> The rows moved.
     */
    public function moveMediaServerRows(int $fromTitleId, int $toTitleId, string $now): Result
    {
        return $this->runner->execute(
            'UPDATE mediaserver_titles SET media_title_id = :to, updated_at = :now
              WHERE media_title_id = :from
                AND connection_id NOT IN (SELECT connection_id FROM mediaserver_titles WHERE media_title_id = :to)',
            [':from' => [$fromTitleId, SQLITE3_INTEGER], ':to' => [$toTitleId, SQLITE3_INTEGER], ':now' => [$now, SQLITE3_TEXT]],
            'moveMediaServerRows',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Runs a read over `$ids` 500 at a time, because SQLite caps the bound values of one statement.
     *
     * @param list<int> $ids
     * @param \Closure(string): string $sql Builds the statement around the run of placeholders.
     * @param array<string, array{mixed, int}> $bindings
     * @return Result<list<array<string, mixed>>>
     */
    private function fetchByIds(array $ids, \Closure $sql, array $bindings, string $name): Result
    {
        $rows = [];
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            $in = SqlFragment::placeholders($chunk, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            /* sql-identifier: a run of named placeholders inside constant SQL */
            $read = $this->runner->fetchAll($sql($in->sql), [...$in->bindings, ...$bindings], $name, LogCategory::forClass(self::class));
            if ($read->isFailure()) {
                return $read;
            }
            array_push($rows, ...$read->getValue());
        }

        return Result::successWithArray($rows);
    }

    /**
     * The `id` column of a read, in ascending order.
     *
     * @param Result<list<array<string, mixed>>> $read
     * @return Result<list<int>>
     */
    private function idsOf(Result $read): Result
    {
        if ($read->isFailure()) {
            return $read;
        }
        $ids = array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $read->getValue());
        sort($ids);

        return Result::successWithArray($ids);
    }
}
