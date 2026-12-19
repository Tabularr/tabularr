<?php

declare(strict_types=1);

namespace App\MediaManager\Repositories;

use App\Connections\Registry\ConnectionInUseSql;
use App\Connections\Registry\ConnectionRole;
use App\Core\Database\MainDatabase;
use App\Core\Database\SharedStrings;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteBinder;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Library\TitleNames\TitleName;
use App\Library\TitleNames\TitleNameRepository;
use App\MediaManager\MediaManagerLibraryBindingSql;
use App\MediaManager\Models\MediaManagerTitleEditConnection;
use App\MediaManager\Models\MediaManagerTitleEditTarget;
use App\MediaManager\Models\MediaManagerTitleState;

/**
 * Writes the media-manager per-title satellite, `mediamanager_titles`, which holds the
 * source-specific metadata for the canonical `media_titles` table. There is one row per
 * canonical row per connection, and its `service` is the connection's type.
 *
 * These are regenerable Tier-1 data. The sync rewrites them, the merge reads them and the
 * cleanup paths purge them freely, because they never hold identity.
 *
 * @phpstan-type MediaManagerTitleData = array{
 *     remote_id?: int|null, title?: string|null, slug?: string|null,
 *     title_sort?: string|null, original_title?: string|null, collection?: string|null,
 *     names?: list<TitleName>,
 *     series_type?: string|null, episode_order?: string|null, episode_order_name?: string|null, metadata_language?: string|null,
 *     status?: string|null, year?: int|null, release_date?: string|null, home_release_date?: string|null,
 *     duration?: float|null, tvdb_id?: int|null, tmdb_id?: int|null, imdb_id?: string|null,
 *     tvmaze_id?: int|null,
 *     certification?: string|null,
 *     genres?: array<int, string>, tags?: array<int, int>,
 *     studio?: string|null, original_language?: string|null, summary?: string|null,
 *     monitored?: bool|null, quality_profile?: string|null,
 *     rating_imdb?: float|null, rating_tmdb?: float|null, rating_metacritic?: int|null,
 *     rating_rt_critic?: int|null, rating_community?: float|null,
 *     remote_added_at?: string|null,
 *     sub_type?: string|null, artist_title?: string|null, artist_remote_id?: int|null,
 *     musicbrainz_release_group_id?: string|null, musicbrainz_artist_id?: string|null,
 *     artwork_flags?: int|null
 * }
 */
class MediaManagerTitleRepository
{
    /** Title-scoped regenerable rows are removed before the superseded title satellites. */
    private const array REBIND_DELETES = [
        'DELETE FROM mediamanager_file_custom_formats WHERE mediamanager_file_id IN (
            SELECT mmf.id FROM mediamanager_files mmf
            JOIN media_files mf ON mf.id = mmf.media_file_id
            JOIN media_items mi ON mi.id = mf.media_item_id
            WHERE mi.media_title_id = :media_title_id AND mmf.connection_id IN (%s))',
        'DELETE FROM mediamanager_files WHERE media_file_id IN (
            SELECT mf.id FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id
            WHERE mi.media_title_id = :media_title_id) AND connection_id IN (%s)',
        'DELETE FROM mediamanager_entries WHERE media_entry_id IN (
            SELECT id FROM media_entries WHERE media_title_id = :media_title_id) AND connection_id IN (%s)',
        'DELETE FROM mediamanager_volumes WHERE media_volume_id IN (
            SELECT id FROM media_volumes WHERE media_title_id = :media_title_id) AND connection_id IN (%s)',
        'DELETE FROM media_title_names WHERE media_title_id = :media_title_id AND connection_id IN (%s)',
        'DELETE FROM mediamanager_titles WHERE media_title_id = :media_title_id AND connection_id IN (%s)',
    ];

    /**
     * The deletes of {@see REBIND_DELETES} that take a title's file, episode, and season rows of a
     * connection, which {@see adoptRemoteId()} runs where the title's ID changed.
     */
    private const array FILE_ID_DELETES = [
        self::REBIND_DELETES[0],
        self::REBIND_DELETES[1],
        self::REBIND_DELETES[2],
        self::REBIND_DELETES[3],
    ];

    /** What {@see release()} keeps of a title's row for {@see MediaManagerSatelliteRepository::findAddFacts()}. */
    private const string KEPT_FACTS = 'service, quality_profile, monitored, series_type, genres_json, tvdb_id, tmdb_id, musicbrainz_artist_id, musicbrainz_release_group_id, artist_title';

    /**
     * Each data column {@see upsertTitle()} writes, and the placeholder it binds. The
     * overview's placeholder binds its text, which {@see holdsTitle()} compares with the
     * shared string the column names.
     */
    private const array DATA_COLUMNS = [
        'remote_id'                    => ':remote_id',
        'title'                        => ':title',
        'slug'                         => ':slug',
        'title_sort'                   => ':title_sort',
        'original_title'               => ':original_title',
        'collection'                   => ':collection',
        'status'                       => ':status',
        'year'                         => ':year',
        'release_date'                 => ':release_date',
        'home_release_date'            => ':home_release_date',
        'duration'                     => ':duration',
        'tvdb_id'                      => ':tvdb_id',
        'tmdb_id'                      => ':tmdb_id',
        'imdb_id'                      => ':imdb_id',
        'tvmaze_id'                    => ':tvmaze_id',
        'certification'                => ':certification',
        'genres_json'                  => ':genres',
        'tags_json'                    => ':tags',
        'studio'                       => ':studio',
        'original_language'            => ':original_language',
        'summary_id'                   => ':summary_id',
        'monitored'                    => ':monitored',
        'quality_profile'              => ':quality_profile',
        'rating_imdb'                  => ':rating_imdb',
        'rating_tmdb'                  => ':rating_tmdb',
        'rating_metacritic'            => ':rating_metacritic',
        'rating_rt_critic'             => ':rating_rt_critic',
        'rating_community'             => ':rating_community',
        'remote_added_at'              => ':remote_added_at',
        'album_type'                   => ':sub_type',
        'artist_title'                 => ':artist_title',
        'artist_remote_id'             => ':artist_remote_id',
        'musicbrainz_release_group_id' => ':musicbrainz_release_group_id',
        'musicbrainz_artist_id'        => ':musicbrainz_artist_id',
        'artwork_flags'                => ':artwork_flags',
        'series_type'                  => ':series_type',
        'episode_order'                => ':episode_order',
        'episode_order_name'           => ':episode_order_name',
        'metadata_language'            => ':metadata_language',
    ];

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly TitleNameRepository $titleNameRepository,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Upserts the mediamanager_titles row for a (media_title_id, connection_id) pair, and
     * makes `names` the connection's rows in `media_title_names` for the title.
     *
     * All writes run inside the caller's transaction, so a failed names write rolls the row
     * back with it.
     *
     * @param MediaManagerTitleData $data
     * @return Result<null>
     */
    public function upsertTitle(int $mediaTitleId, int $connectionId, array $data, string $now): Result
    {
        if ($mediaTitleId < 1 || $connectionId < 1) {
            return Result::invalidArgumentFailure('Positive media title and connection IDs are required.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        $summaryId = SharedStrings::intern($this->sqliteStatementRunner, SharedStrings::KIND_OVERVIEW, $data['summary'] ?? null);
        if ($summaryId->isFailure()) {
            return $summaryId;
        }

        $stmt = $this->db->prepare(
            'INSERT INTO mediamanager_titles
                (media_title_id, connection_id, service, remote_id, title, slug,
                 title_sort, original_title, collection, status, year,
                 release_date, home_release_date, duration, tvdb_id, tmdb_id, imdb_id, tvmaze_id, certification, genres_json, tags_json, studio, original_language, summary_id,
                 monitored, quality_profile, rating_imdb, rating_tmdb, rating_metacritic, rating_rt_critic,
                 rating_community, remote_added_at,
                 album_type, artist_title, artist_remote_id, musicbrainz_release_group_id, musicbrainz_artist_id, artwork_flags,
                 series_type, episode_order, episode_order_name, metadata_language,
                 remote_updated_at, created_at, updated_at)
             VALUES
                (:media_title_id, :connection_id, (SELECT type FROM connections WHERE id = :connection_id AND type IN (' . ConnectionRole::MediaManager->sqlLiteral() . ')), :remote_id, :title, :slug,
                 :title_sort, :original_title, :collection, :status, :year,
                 :release_date, :home_release_date, :duration, :tvdb_id, :tmdb_id, :imdb_id, :tvmaze_id, :certification, :genres, :tags, :studio, :original_language, :summary_id,
                 :monitored, :quality_profile, :rating_imdb, :rating_tmdb, :rating_metacritic, :rating_rt_critic,
                 :rating_community, :remote_added_at,
                 :sub_type, :artist_title, :artist_remote_id, :musicbrainz_release_group_id, :musicbrainz_artist_id, :artwork_flags,
                 :series_type, :episode_order, :episode_order_name, :metadata_language,
                 :remote_updated_at, :created_at, :updated_at)
             ON CONFLICT(media_title_id, connection_id) DO UPDATE SET
                remote_id = excluded.remote_id,
                title = excluded.title,
                slug = excluded.slug,
                title_sort = excluded.title_sort,
                original_title = excluded.original_title,
                collection = excluded.collection,
                status = excluded.status,
                year = excluded.year,
                release_date = excluded.release_date,
                home_release_date = excluded.home_release_date,
                duration = excluded.duration,
                tvdb_id = excluded.tvdb_id,
                tmdb_id = excluded.tmdb_id,
                imdb_id = excluded.imdb_id,
                tvmaze_id = excluded.tvmaze_id,
                certification = excluded.certification,
                genres_json = excluded.genres_json,
                tags_json = excluded.tags_json,
                studio = excluded.studio,
                original_language = excluded.original_language,
                summary_id = excluded.summary_id,
                monitored = excluded.monitored,
                quality_profile = excluded.quality_profile,
                rating_imdb = excluded.rating_imdb,
                rating_tmdb = excluded.rating_tmdb,
                rating_metacritic = excluded.rating_metacritic,
                rating_rt_critic = excluded.rating_rt_critic,
                rating_community = excluded.rating_community,
                remote_added_at = excluded.remote_added_at,
                album_type = excluded.album_type,
                artist_title = excluded.artist_title,
                artist_remote_id = excluded.artist_remote_id,
                musicbrainz_release_group_id = excluded.musicbrainz_release_group_id,
                musicbrainz_artist_id = excluded.musicbrainz_artist_id,
                artwork_flags = excluded.artwork_flags,
                series_type = excluded.series_type,
                episode_order = excluded.episode_order,
                episode_order_name = excluded.episode_order_name,
                metadata_language = excluded.metadata_language,
                remote_updated_at = excluded.remote_updated_at,
                updated_at = excluded.updated_at',
        );
        if ($stmt === false) {
            return Result::databaseFailure('upsertTitle prepare failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $stmt->bindValue(':media_title_id', $mediaTitleId, SQLITE3_INTEGER);
        $stmt->bindValue(':connection_id', $connectionId, SQLITE3_INTEGER);
        foreach ($this->titleBindings($data) as $key => [$value, $type]) {
            if ($key !== ':summary_id') {
                $stmt->bindValue($key, $value, $type);
            }
        }
        SqliteBinder::bindIntOrNull($stmt, ':summary_id', $summaryId->getValue());
        $stmt->bindValue(':remote_updated_at', $now, SQLITE3_TEXT);
        $stmt->bindValue(':created_at', $now, SQLITE3_TEXT);
        $stmt->bindValue(':updated_at', $now, SQLITE3_TEXT);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'upsertTitle', LogCategory::forClass(self::class)) === false) {
            return Result::databaseFailure('Failed upsertTitle: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $names = $this->titleNameRepository->replaceNames($mediaTitleId, $connectionId, $data['names'] ?? []);
        if ($names->isFailure()) {
            return $names;
        }

        // The title goes by what this connection holds now, so what an earlier one held it with is done.
        $forgotten = $this->sqliteStatementRunner->execute(
            'DELETE FROM mediamanager_released_titles WHERE media_title_id = :media_title_id',
            [':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'forget what a title held again was last held with',
            LogCategory::forClass(self::class),
        );
        if ($forgotten->isFailure()) {
            return $forgotten;
        }

        $superseded = $this->supersededConnections($mediaTitleId, $connectionId);
        if ($superseded->isFailure()) {
            return $superseded;
        }
        $ids = $superseded->getValue();
        if ($ids !== []) {
            $connections = SqlFragment::placeholders($ids, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            foreach (self::REBIND_DELETES as $sql) {
                /* sql-identifier: REBIND_DELETES contains static SQL and the connection placeholders carry bound ids */
                $deleted = $this->sqliteStatementRunner->execute(
                    sprintf($sql, $connections->sql),
                    [':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER]] + $connections->bindings,
                    'remove superseded title satellites',
                    LogCategory::forClass(self::class),
                );
                if ($deleted->isFailure()) {
                    return $deleted;
                }
            }
        }

        return Result::success('Source title saved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Keeps what the connection holds the title with in `mediamanager_released_titles`, for Add
     * Titles Back to Media Manager. An earlier version also wrote a row for a title the manager did
     * not hold and only looked up. Such a row has no remote ID, and it keeps something only where it
     * names the quality profile of an earlier holding.
     *
     * @return Result<int>
     */
    private function keepFactsOfTheHolding(int $mediaTitleId, int $connectionId): Result
    {
        /* sql-identifier: KEPT_FACTS is a literal column list */
        return $this->sqliteStatementRunner->execute(
            'INSERT OR REPLACE INTO mediamanager_released_titles (media_title_id, connection_id, ' . self::KEPT_FACTS . ', released_at)
             SELECT media_title_id, connection_id, ' . self::KEPT_FACTS . ", :now FROM mediamanager_titles
              WHERE media_title_id = :media_title_id AND connection_id = :connection_id
                AND (trim(COALESCE(remote_id, '')) NOT IN ('', '0') OR trim(COALESCE(quality_profile, '')) <> '')",
            [
                ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
                ':connection_id'  => [$connectionId, SQLITE3_INTEGER],
                ':now'            => [DbClock::now(), SQLITE3_TEXT],
            ],
            'keep what a title was held with',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Removes what one connection holds of a title, once that media manager answered that it lists
     * no title in the title's folder: the title's row of the connection, its names, and the rows of
     * its volumes, entries, and files, as a rebind to another connection removes them. A title is
     * managed by Sonarr, Radarr, or Lidarr only while that manager holds it, so every reader of
     * `mediamanager_titles`, such as Rename Files, agrees once the manager let it go. The title's
     * own identity stays, and {@see keepFactsOfTheHolding()} keeps what it was held with where no
     * reader takes it for a held title. The value says whether any row went, so a caller redraws
     * only a title the manager held until now.
     *
     * The deletes run inside the caller's transaction, so a sync that releases several titles
     * commits all of them or none, and a failed delete leaves no title half released.
     *
     * @return Result<bool>
     */
    public function release(int $mediaTitleId, int $connectionId): Result
    {
        $kept = $this->keepFactsOfTheHolding($mediaTitleId, $connectionId);
        if ($kept->isFailure()) {
            return $kept;
        }
        $connections = SqlFragment::placeholders([$connectionId], new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        $removed = 0;
        foreach (self::REBIND_DELETES as $sql) {
            /* sql-identifier: REBIND_DELETES contains static SQL and the connection placeholders carry bound ids */
            $deleted = $this->sqliteStatementRunner->execute(
                sprintf($sql, $connections->sql),
                [':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER]] + $connections->bindings,
                'remove the title satellites of a connection that no longer holds the title',
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
            $removed += (int) $deleted->getValue();
        }

        return Result::successWithBool($removed > 0, 'The manager no longer holds the title.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Gives the row of a title that a connection holds the connection's own ID of the item it holds
     * the title as, where the row names another. A manager gives its IDs out again once its database
     * is built anew, so a row written before then names another item, and a change sent by that ID
     * would reach it. A title with no row of the connection is left as it is.
     *
     * Where the ID changed, the title's file, episode, and season rows of the connection go, as
     * {@see release()} takes them, because their IDs come from the same database and may name
     * another title's files there, which Release Info sends its edits by. The title row and its
     * names stay, and the next sync that finds the title at its folder writes those rows again.
     * The deletes run inside the caller's transaction.
     *
     * @return Result<bool> whether the row changed
     */
    public function adoptRemoteId(int $mediaTitleId, int $connectionId, string $remoteId): Result
    {
        $updated = $this->sqliteStatementRunner->execute(
            'UPDATE mediamanager_titles SET remote_id = :remote_id WHERE media_title_id = :media_title_id AND connection_id = :connection_id AND remote_id IS NOT :remote_id',
            [
                ':remote_id' => [$remoteId, SQLITE3_TEXT],
                ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
            ],
            'give a held title the ID its manager holds it by',
            LogCategory::forClass(self::class),
        );
        if ($updated->isFailure()) {
            return $updated;
        }
        $changed = (int) $updated->getValue() > 0;
        if ($changed) {
            $connections = SqlFragment::placeholders([$connectionId], new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            foreach (self::FILE_ID_DELETES as $sql) {
                /* sql-identifier: FILE_ID_DELETES contains static SQL and the connection placeholders carry bound ids */
                $deleted = $this->sqliteStatementRunner->execute(
                    sprintf($sql, $connections->sql),
                    [':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER]] + $connections->bindings,
                    'remove the file, episode, and season rows a manager wrote under an old ID of the title',
                    LogCategory::forClass(self::class),
                );
                if ($deleted->isFailure()) {
                    return $deleted;
                }
            }
        }

        return Result::successWithBool($changed, 'The title names the item its manager holds it as.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The titles a connection holds, which a sync compares with the titles it would
     * {@see release()}, so an answer that lists none of them releases nothing. A row without an ID
     * of the manager's own is no holding, see {@see keepFactsOfTheHolding()}.
     *
     * @return Result<list<int>>
     */
    public function heldTitleIds(int $connectionId): Result
    {
        return $this->sqliteStatementRunner->fetchColumnList(
            "SELECT media_title_id FROM mediamanager_titles WHERE connection_id = :connection_id AND trim(COALESCE(remote_id, '')) NOT IN ('', '0')",
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'list the titles a connection holds',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Whether the row for this pair already holds `$data` and a freshness stamp, and the
     * connection's names for the title are `names`, so an {@see upsertTitle()} would change
     * nothing but its timestamps.
     *
     * A withdrawn stamp answers false, so the write that restores it still happens. The
     * values are bound as the upsert binds them, and each column is compared with `IS`, so a
     * stored NULL matches an absent value.
     *
     * @param MediaManagerTitleData $data
     * @return Result<bool>
     */
    public function holdsTitle(int $mediaTitleId, int $connectionId, array $data): Result
    {
        $conditions = [];
        foreach (self::DATA_COLUMNS as $column => $key) {
            $value = SharedStrings::referenceKind('mediamanager_titles', $column) === null ? $column : SharedStrings::valueSql($column);
            $conditions[] = $value . ' IS ' . $key;
        }

        /* sql-identifier: the column names and placeholders are the DATA_COLUMNS literals */
        $rowHeld = $this->sqliteStatementRunner->exists(
            'SELECT 1 FROM mediamanager_titles
              WHERE media_title_id = :media_title_id AND connection_id = :connection_id
                AND remote_updated_at IS NOT NULL
                AND ' . implode(' AND ', $conditions),
            [
                ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
                ':connection_id'  => [$connectionId, SQLITE3_INTEGER],
            ] + $this->titleBindings($data),
            'holdsTitle',
            LogCategory::forClass(self::class),
        );
        if ($rowHeld->isFailure() || $rowHeld->getValue() !== true) {
            return $rowHeld;
        }

        $superseded = $this->supersededConnections($mediaTitleId, $connectionId);
        if ($superseded->isFailure()) {
            return $superseded;
        }
        if ($superseded->getValue() !== []) {
            return Result::successWithBool(false, 'The bound connection supersedes another instance.', LogLevel::Debug);
        }

        return $this->titleNameRepository->holdsNames($mediaTitleId, $connectionId, $data['names'] ?? []);
    }

    /** Other instances of the same service are superseded only by the title's current binding.
     * @return Result<list<int>>
     */
    private function supersededConnections(int $mediaTitleId, int $connectionId): Result
    {
        $binding = MediaManagerLibraryBindingSql::forTitlePath('mt.title_path');
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT old.connection_id FROM mediamanager_titles old
             JOIN media_titles mt ON mt.id = old.media_title_id
             JOIN connections target ON target.id = :connection_id AND target.type = old.service
             WHERE old.media_title_id = :media_title_id AND old.connection_id <> :connection_id
               AND :connection_id = ' . $binding->sql,
            [
                ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
            ] + $binding->bindings,
            'find superseded title connections',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        return Result::successWithArray(array_map(static fn(array $row): int => RowCast::int($row['connection_id']), $rows->getValue()));
    }

    /**
     * Clears the freshness stamp on a title's satellite row, marking its last sync
     * INCOMPLETE so the next quick sync picks it up again.
     *
     * `remote_updated_at` answers when a sync last finished this title in full. The title
     * row is written before its episodes, tracks and files are fetched, so a component fetch
     * that fails afterwards leaves a row that looks synced and is missing entries, and quick
     * sync, which selects on this column, never revisits it; see
     * {@see \App\Connections\Servarr\Clients\ServarrFetchFailureTracker}. The descriptive data that did
     * arrive is kept, and only the claim of freshness is withdrawn.
     *
     * @return Result<int> rows affected
     */
    public function markTitleSyncIncomplete(int $mediaTitleId, int $connectionId): Result
    {
        if ($mediaTitleId < 1 || $connectionId < 1) {
            return Result::invalidArgumentFailure('Positive media title and connection IDs are required.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->sqliteStatementRunner->execute(
            'UPDATE mediamanager_titles SET remote_updated_at = NULL
              WHERE media_title_id = :media_title_id AND connection_id = :connection_id',
            [
                ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
                ':connection_id'  => [$connectionId, SQLITE3_INTEGER],
            ],
            'markTitleSyncIncomplete',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The one of `$titleIds` that holds the connection's row for this remote item, or 0 when
     * none does, so a Lidarr album whose files sit in two folders keeps the title it went to.
     *
     * @param list<int> $titleIds
     * @return Result<int>
     */
    public function findHolderAmong(int $connectionId, string $remoteId, array $titleIds): Result
    {
        $titleIds = array_values(array_unique(array_filter($titleIds, static fn(int $id): bool => $id > 0)));
        if ($connectionId < 1 || $remoteId === '' || $titleIds === []) {
            return Result::successWithInt(0);
        }

        $in = SqlFragment::inList('media_title_id', $titleIds, new SqlPlaceholderAllocator());
        $row = $this->sqliteStatementRunner->fetchOne(
            'SELECT media_title_id FROM mediamanager_titles
              WHERE connection_id = :connection_id AND remote_id = :remote_id AND ' . $in->sql . '
              ORDER BY media_title_id',
            [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':remote_id'     => [$remoteId, SQLITE3_TEXT],
                ...$in->bindings,
            ],
            'findHolderAmong',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }

        $holder = $row->getValue();

        return Result::successWithInt($holder === null ? 0 : RowCast::int($holder['media_title_id'] ?? null));
    }

    /**
     * The row Edit Title addresses for one title on one connection, or null when the
     * connection is off, deleted or holds no remote id for the title.
     *
     * @return Result<MediaManagerTitleEditTarget|null>
     */
    public function findEditTarget(int $mediaTitleId, int $connectionId): Result
    {
        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
        $row = $this->sqliteStatementRunner->fetchOne(
            'SELECT mmt.media_title_id, mmt.connection_id, c.name AS connection_name, c.type,
                    mmt.remote_id, mmt.tags_json, mt.title_path
               FROM mediamanager_titles mmt
               JOIN connections c ON c.id = mmt.connection_id AND ' . ConnectionInUseSql::row('c') . '
               JOIN media_titles mt ON mt.id = mmt.media_title_id
              WHERE mmt.media_title_id = :media_title_id AND mmt.connection_id = :connection_id
                AND mmt.remote_id IS NOT NULL',
            [
                ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
                ':connection_id'  => [$connectionId, SQLITE3_INTEGER],
            ],
            'findEditTarget',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithNullableObject(
            $found === null ? null : MediaManagerTitleEditTarget::fromRow($found),
            MediaManagerTitleEditTarget::class,
            $found === null ? NameMark::fromStars('No connection holds the title for *Edit Title*.') : NameMark::fromStars('Found the *Edit Title* row.'),
            LogLevel::Debug,
        );
    }

    /**
     * Every enabled, undeleted connection holding the title with a remote id, by name, with
     * the conditions of {@see findEditTarget()}.
     *
     * @return Result<list<MediaManagerTitleEditConnection>>
     */
    public function findEditConnections(int $mediaTitleId): Result
    {
        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT mmt.connection_id, c.name AS connection_name, c.type
               FROM mediamanager_titles mmt
               JOIN connections c ON c.id = mmt.connection_id AND ' . ConnectionInUseSql::row('c') . '
              WHERE mmt.media_title_id = :media_title_id AND mmt.remote_id IS NOT NULL
              ORDER BY c.name COLLATE NOCASE, mmt.connection_id',
            [':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'findEditConnections',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(
            array_map(MediaManagerTitleEditConnection::fromRow(...), $rows->getValue()),
            NameMark::fromStars('Read the connections holding the title for *Edit Title*.'),
            LogLevel::Debug,
        );
    }

    /**
     * Writes the values an Edit Title Save answered onto every row of one remote item on one
     * connection, and leaves `tags_json` to the tag mirror.
     *
     * @return Result<int> rows changed
     */
    public function updateEditedFields(int $connectionId, string $remoteId, MediaManagerTitleState $state, string $now): Result
    {
        return $this->sqliteStatementRunner->execute(
            'UPDATE mediamanager_titles
                SET monitored = :monitored, quality_profile = :quality_profile,
                    metadata_language = :metadata_language, episode_order = :episode_order,
                    episode_order_name = :episode_order_name, series_type = :series_type, updated_at = :now
              WHERE connection_id = :connection_id AND remote_id = :remote_id',
            [
                ':monitored'          => self::intOrNull($state->monitored === null ? null : (int) $state->monitored),
                ':quality_profile'    => self::textOrNull($state->qualityProfile),
                ':metadata_language'  => self::textOrNull($state->metadataLanguage),
                ':episode_order'      => self::textOrNull($state->episodeOrder),
                ':episode_order_name' => self::textOrNull($state->episodeOrderName),
                ':series_type'        => self::textOrNull($state->seriesType),
                ':now'                => [$now, SQLITE3_TEXT],
                ':connection_id'      => [$connectionId, SQLITE3_INTEGER],
                ':remote_id'          => [$remoteId, SQLITE3_TEXT],
            ],
            'updateEditedFields',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The bound value of every data column the upsert writes, keyed by placeholder.
     *
     * @param MediaManagerTitleData $data
     * @return array<string, array{0: mixed, 1: int}>
     */
    private function titleBindings(array $data): array
    {
        return [
            ':remote_id'         => self::intOrNull($data['remote_id'] ?? null),
            ':title'             => self::textOrNull($data['title'] ?? null),
            ':slug'              => self::textOrNull($data['slug'] ?? null),
            ':title_sort'        => self::textOrNull($data['title_sort'] ?? null),
            ':original_title'    => self::textOrNull($data['original_title'] ?? null),
            ':collection'        => self::textOrNull($data['collection'] ?? null),
            ':status'            => self::textOrNull($data['status'] ?? null),
            ':year'              => self::intOrNull($data['year'] ?? null),
            ':release_date'      => self::textOrNull($data['release_date'] ?? null),
            ':home_release_date' => self::textOrNull($data['home_release_date'] ?? null),
            ':duration'          => self::floatOrNull(Cast::toFloatOrNull($data['duration'] ?? null)),
            ':tvdb_id'           => self::intOrNull($data['tvdb_id'] ?? null),
            ':tmdb_id'           => self::intOrNull($data['tmdb_id'] ?? null),
            ':imdb_id'           => self::textOrNull($data['imdb_id'] ?? null),
            ':tvmaze_id'         => self::intOrNull($data['tvmaze_id'] ?? null),
            ':certification'     => self::textOrNull($data['certification'] ?? null),
            ':genres'            => [Json::encodeDisplayValue(array_values($data['genres'] ?? [])), SQLITE3_TEXT],
            ':tags'              => [Json::encodeDisplayValue(array_values($data['tags'] ?? [])), SQLITE3_TEXT],
            ':studio'            => self::textOrNull($data['studio'] ?? null),
            ':original_language' => self::textOrNull($data['original_language'] ?? null),
            ':summary_id'        => self::textOrNull(($data['summary'] ?? '') !== '' ? $data['summary'] : null),
            ':monitored'         => self::intOrNull(isset($data['monitored']) ? (int) $data['monitored'] : null),
            ':quality_profile'   => self::textOrNull($data['quality_profile'] ?? null),
            ':rating_imdb'       => self::floatOrNull($data['rating_imdb'] ?? null),
            ':rating_tmdb'       => self::floatOrNull($data['rating_tmdb'] ?? null),
            ':rating_metacritic' => self::intOrNull($data['rating_metacritic'] ?? null),
            ':rating_rt_critic'  => self::intOrNull($data['rating_rt_critic'] ?? null),
            ':rating_community'  => self::floatOrNull($data['rating_community'] ?? null),
            ':remote_added_at'   => self::textOrNull($data['remote_added_at'] ?? null),
            ':sub_type'          => self::textOrNull($data['sub_type'] ?? null),
            ':artist_title'      => self::textOrNull($data['artist_title'] ?? null),
            ':artist_remote_id'  => self::intOrNull($data['artist_remote_id'] ?? null),
            ':musicbrainz_release_group_id' => self::textOrNull($data['musicbrainz_release_group_id'] ?? null),
            ':musicbrainz_artist_id'        => self::textOrNull($data['musicbrainz_artist_id'] ?? null),
            ':artwork_flags'     => self::intOrNull($data['artwork_flags'] ?? null),
            ':series_type'        => self::textOrNull($data['series_type'] ?? null),
            ':episode_order'      => self::textOrNull($data['episode_order'] ?? null),
            ':episode_order_name' => self::textOrNull($data['episode_order_name'] ?? null),
            ':metadata_language'  => self::textOrNull($data['metadata_language'] ?? null),
        ];
    }

    /**
     * How many titles lie at these folders, inside them, or at a title folder around them, each
     * counted once. It is one statement for every folder, and seeks the `title_path` index.
     *
     * @param list<string> $folders
     * @return Result<int>
     */
    public function countTitlesOver(array $folders): Result
    {
        $inside = [];
        $atOrAbove = [];
        foreach ($folders as $folder) {
            $path = PathNormalizer::normalize($folder);
            if ($path === '') {
                continue;
            }
            $inside[$path] = true;
            for ($cut = strlen($path); $cut !== false && $cut > 0; $cut = strrpos(substr($path, 0, $cut), '/')) {
                $atOrAbove[substr($path, 0, $cut)] = true;
            }
        }
        $paths = static fn(array $set): string => Json::encodeStored(array_map(strval(...), array_keys($set))) ?? '[]';

        $counted = $this->sqliteStatementRunner->fetchOne(
            'SELECT COUNT(*) AS titles FROM (
                SELECT t.id FROM json_each(:inside) folder
                 CROSS JOIN media_titles t INDEXED BY idx_media_titles_title_path
                    ON t.title_path >= folder.value || \'/\' AND t.title_path < folder.value || \'0\'
                UNION
                SELECT t.id FROM json_each(:at_or_above) folder
                 CROSS JOIN media_titles t INDEXED BY idx_media_titles_title_path ON t.title_path = folder.value)',
            [':inside' => [$paths($inside), SQLITE3_TEXT], ':at_or_above' => [$paths($atOrAbove), SQLITE3_TEXT]],
            'countTitlesOver',
            LogCategory::forClass(self::class),
        );
        if ($counted->isFailure()) {
            return $counted;
        }

        return Result::successWithInt(RowCast::int($counted->getValue()['titles'] ?? null), 'Titles counted.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return array{0: ?int, 1: int} */
    private static function intOrNull(?int $value): array
    {
        return $value === null ? [null, SQLITE3_NULL] : [$value, SQLITE3_INTEGER];
    }

    /** @return array{0: ?float, 1: int} */
    private static function floatOrNull(?float $value): array
    {
        return $value === null ? [null, SQLITE3_NULL] : [$value, SQLITE3_FLOAT];
    }

    /** @return array{0: ?string, 1: int} */
    private static function textOrNull(?string $value): array
    {
        return $value === null ? [null, SQLITE3_NULL] : [$value, SQLITE3_TEXT];
    }
}
