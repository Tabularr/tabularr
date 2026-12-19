<?php

declare(strict_types=1);

namespace App\MediaServer\Repositories;

use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SharedStrings;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteBinder;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Database\UpsertChangeGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerNfoEcho;
use App\MediaServer\Support\MediaServerWinningRow;

/**
 * Writes and reads `mediaserver_titles`, one row per canonical title per media-server
 * connection. docs/APP_COMPONENTS.md "Media-server satellite columns" lists the canonical
 * unit of every column.
 *
 * @phpstan-type MediaServerShowOrder = array{episode_order: string|null, episode_order_group: string|null,
 *     remote_episode_order: string|null, remote_episode_order_name: string|null, remote_episode_orders_json: string|null}
 * @phpstan-type MediaServerTitleData = array{
 *     remote_id: string, guid?: string|null, slug?: string|null,
 *     remote_library_id?: string|null, library_type?: string|null,
 *     tmdb_id?: int|null, tvdb_id?: int|null, imdb_id?: string|null,
 *     tvmaze_id?: int|null,
 *     title?: string|null, title_sort?: string|null, original_title?: string|null,
 *     studio?: string|null, content_rating?: string|null, year?: int|null,
 *     originally_available_at?: string|null, summary?: string|null, tagline?: string|null,
 *     rating_critic?: float|null, rating_audience?: float|null,
 *     rating_imdb?: float|null, rating_tmdb?: float|null,
 *     rating_rt_critic?: int|null, rating_rt_audience?: int|null,
 *     from_listing?: bool,
 *     genres?: array<int, string>, labels?: array<int, string>|null, collections?: array<int, string>|null,
 *     leaf_count?: int|null, child_count?: int|null, has_trailer?: bool|null,
 *     artist_title?: string|null, artist_remote_id?: string|null,
 *     remote_added_at?: string|null, remote_updated_at?: string|null,
 *     artwork_flags?: int|null, keeps_episode_order?: bool, episode_order?: string|null,
 *     episode_order_group?: string|null, remote_episode_order?: string|null,
 *     remote_episode_order_name?: string|null, remote_episode_orders_json?: string|null
 * }
 */
class MediaServerTitleRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(
        MainDatabase                     $mainDatabase,
        SqliteRunnerFactory              $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Upserts a mediaserver_titles row keyed on (connection_id, remote_id). A known guid
     * under a new remote_id updates in place, which the caller handles by passing the
     * remote_id it received, and guid drift is tolerated by overwriting guid.
     *
     * The overview is interned in `shared_strings` in the same transaction as the row. An
     * existing row is written only when a value differs, and a written row and an unchanged
     * one are both recorded in {@see MediaServerSeenRows}, as
     * {@see MediaServerFileRepository::upsertFile()} says.
     * With `$updates` false an existing row is left as it is and recorded the same way.
     *
     * @param MediaServerTitleData $data
     * @return Result<int>
     */
    public function upsertTitle(int $connectionId, MediaServerService $service, ?int $mediaTitleId, array $data, string $now, bool $updates = true): Result
    {
        return $this->transactions->runSavepoint(
            fn(): Result => $this->writeTitle($connectionId, $service, $mediaTitleId, $data, $now, $updates),
            'upsertTitle',
        );
    }

    /**
     * @param MediaServerTitleData $data
     * @return Result<int>
     */
    private function writeTitle(int $connectionId, MediaServerService $service, ?int $mediaTitleId, array $data, string $now, bool $updates): Result
    {
        $summaryId = SharedStrings::intern($this->sqliteStatementRunner, SharedStrings::KIND_OVERVIEW, $data['summary'] ?? null);
        if ($summaryId->isFailure()) {
            return $summaryId;
        }

        /* sql-identifier: titleUpdate() assigns literal column names */
        $stmt = $this->db->prepare(
            'INSERT INTO mediaserver_titles
                (media_title_id, connection_id, service, remote_library_id, library_type, remote_id, guid, slug,
                 tmdb_id, tvdb_id, imdb_id, tvmaze_id, title, title_sort, original_title, studio, content_rating, year,
                 originally_available_at, summary_id, tagline, rating_critic, rating_audience, rating_imdb, rating_tmdb,
                 rating_rt_critic, rating_rt_audience, genres_json, labels_json, collections_json, leaf_count, child_count, has_trailer,
                 artist_title, artist_remote_id, artwork_flags, remote_added_at, remote_updated_at,
                 episode_order, episode_order_group, remote_episode_order, remote_episode_order_name, remote_episode_orders_json, created_at, updated_at)
             VALUES
                (:media_title_id, :connection_id, :service, :remote_library_id, :library_type, :remote_id, :guid, :slug,
                 :tmdb_id, :tvdb_id, :imdb_id, :tvmaze_id, :title, :title_sort, :original_title, :studio, :content_rating, :year,
                 :originally_available_at, :summary_id, :tagline, :rating_critic, :rating_audience, :rating_imdb, :rating_tmdb,
                 :rating_rt_critic, :rating_rt_audience, :genres, COALESCE(:labels, json_array()), COALESCE(:collections, json_array()), :leaf_count, :child_count, :has_trailer,
                 :artist_title, :artist_remote_id, :artwork_flags, :remote_added_at, :remote_updated_at,
                 :episode_order, :episode_order_group, :remote_episode_order, :remote_episode_order_name, :remote_episode_orders_json, :created_at, :updated_at)
             ON CONFLICT(connection_id, remote_id) DO UPDATE ' . self::titleUpdate(),
        );
        if ($stmt === false) {
            $this->logger->error('upsertTitle prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return Result::databaseFailure('upsertTitle prepare failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        SqliteBinder::bindIntOrNull($stmt, ':media_title_id', $mediaTitleId !== null && $mediaTitleId > 0 ? $mediaTitleId : null);
        $stmt->bindValue(':connection_id', $connectionId, SQLITE3_INTEGER);
        $stmt->bindValue(':service', $service->value, SQLITE3_TEXT);
        SqliteBinder::bindTextOrNull($stmt, ':remote_library_id', $data['remote_library_id'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':library_type', $data['library_type'] ?? null);
        $stmt->bindValue(':remote_id', $data['remote_id'], SQLITE3_TEXT);
        SqliteBinder::bindTextOrNull($stmt, ':guid', $data['guid'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':slug', $data['slug'] ?? null);
        SqliteBinder::bindIntOrNull($stmt, ':tmdb_id', $data['tmdb_id'] ?? null);
        SqliteBinder::bindIntOrNull($stmt, ':tvdb_id', $data['tvdb_id'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':imdb_id', $data['imdb_id'] ?? null);
        SqliteBinder::bindIntOrNull($stmt, ':tvmaze_id', $data['tvmaze_id'] ?? null);
        // An item fetched without its preferences says nothing about the show's order, so its
        // row keeps the stored one.
        $stmt->bindValue(':keeps_episode_order', ($data['keeps_episode_order'] ?? false) ? 1 : 0, SQLITE3_INTEGER);
        SqliteBinder::bindTextOrNull($stmt, ':episode_order', $data['episode_order'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':episode_order_group', $data['episode_order_group'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':remote_episode_order', $data['remote_episode_order'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':remote_episode_order_name', $data['remote_episode_order_name'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':remote_episode_orders_json', $data['remote_episode_orders_json'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':title', $data['title'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':title_sort', $data['title_sort'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':original_title', $data['original_title'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':studio', $data['studio'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':content_rating', $data['content_rating'] ?? null);
        SqliteBinder::bindIntOrNull($stmt, ':year', $data['year'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':originally_available_at', $data['originally_available_at'] ?? null);
        SqliteBinder::bindIntOrNull($stmt, ':summary_id', $summaryId->getValue());
        SqliteBinder::bindTextOrNull($stmt, ':tagline', $data['tagline'] ?? null);
        SqliteBinder::bindFloatOrNull($stmt, ':rating_critic', $data['rating_critic'] ?? null);
        SqliteBinder::bindFloatOrNull($stmt, ':rating_audience', $data['rating_audience'] ?? null);
        SqliteBinder::bindFloatOrNull($stmt, ':rating_imdb', $data['rating_imdb'] ?? null);
        SqliteBinder::bindFloatOrNull($stmt, ':rating_tmdb', $data['rating_tmdb'] ?? null);
        SqliteBinder::bindIntOrNull($stmt, ':rating_rt_critic', $data['rating_rt_critic'] ?? null);
        SqliteBinder::bindIntOrNull($stmt, ':rating_rt_audience', $data['rating_rt_audience'] ?? null);
        // A listing carries no provider ratings and only the first two genres, so a row
        // written from one keeps the stored ratings and genres, as it keeps its labels, and
        // the enrichment pass writes them.
        $stmt->bindValue(':from_listing', ($data['from_listing'] ?? false) ? 1 : 0, SQLITE3_INTEGER);
        $genresJson = Json::encodeDisplayValue(array_values($data['genres'] ?? []));
        if ($genresJson === null) {
            return Result::invalidJsonFailure('Could not encode mediaserver_titles.genres_json as JSON: ' . json_last_error_msg());
        }

        $stmt->bindValue(':genres', $genresJson, SQLITE3_TEXT);
        // A null `labels` or `collections` keeps the stored list, because the Plex listing
        // carries neither Label[] nor Collection[] and the enrichment pass writes them.
        // Membership of a Plex label is read from here.
        SqliteBinder::bindTextOrNull($stmt, ':labels', self::tagListOrKeep($data, 'labels'));
        SqliteBinder::bindTextOrNull($stmt, ':collections', self::tagListOrKeep($data, 'collections'));
        SqliteBinder::bindIntOrNull($stmt, ':leaf_count', $data['leaf_count'] ?? null);
        SqliteBinder::bindIntOrNull($stmt, ':child_count', $data['child_count'] ?? null);
        SqliteBinder::bindBoolAsIntOrNull($stmt, ':has_trailer', $data['has_trailer'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':artist_title', $data['artist_title'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':artist_remote_id', $data['artist_remote_id'] ?? null);
        SqliteBinder::bindIntOrNull($stmt, ':artwork_flags', $data['artwork_flags'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':remote_added_at', $data['remote_added_at'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':remote_updated_at', $data['remote_updated_at'] ?? null);
        $stmt->bindValue(':created_at', $now, SQLITE3_TEXT);
        $stmt->bindValue(':updates', $updates ? 1 : 0, SQLITE3_INTEGER);
        $stmt->bindValue(':updated_at', $now, SQLITE3_TEXT);

        $result = $this->sqliteStatementRunner->executePreparedWrite($stmt, 'upsertTitle', LogCategory::forClass(self::class));
        if ($result->isFailure()) {
            $this->logger->error('Failed upsertTitle: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return $result;
        }
        // An item fetched with its preferences read the show's order, so the row says when.
        if ($updates && !($data['keeps_episode_order'] ?? false)) {
            $stamped = $this->stampEpisodeOrderRead($connectionId, $data['remote_id'], $now);
            if ($stamped->isFailure()) {
                return $stamped;
            }
        }
        // A written row is recorded too, because a pass on the same connection that writes it
        // again stamps it with its own marker, and this pass would then take it for stale.
        $seen = MediaServerSeenRows::record($this->sqliteStatementRunner, 'mediaserver_titles', $connectionId, $data['remote_id'], $now);

        return $seen->isFailure() ? $seen : $result;
    }

    /**
     * The `DO UPDATE` of {@see writeTitle()}. A null `labels` or `collections` keeps the
     * stored list, `from_listing` keeps the stored provider ratings and genres, an item that
     * moved to another show Plex has not read keeps the show it held, as {@see identityKeeps()}
     * says, and every other column takes the incoming value. A cleared `:updates` leaves the row
     * as it is.
     */
    private static function titleUpdate(): string
    {
        return UpsertChangeGuard::set('mediaserver_titles', [
            ...UpsertChangeGuard::incoming(['media_title_id', 'remote_library_id', 'library_type']),
            ...self::identityKeeps(),
            ...UpsertChangeGuard::incoming([
                'tmdb_id', 'tvdb_id', 'imdb_id', 'tvmaze_id',
                'studio', 'content_rating', 'originally_available_at', 'summary_id', 'tagline',
                'rating_critic', 'rating_audience',
            ]),
            ...self::listingKeeps(),
            'labels_json'      => 'COALESCE(:labels, mediaserver_titles.labels_json)',
            'collections_json' => 'COALESCE(:collections, mediaserver_titles.collections_json)',
            ...UpsertChangeGuard::incoming([
                'leaf_count', 'child_count', 'has_trailer', 'artist_title', 'artist_remote_id',
                'artwork_flags', 'remote_added_at', 'remote_updated_at',
            ]),
            ...self::episodeOrderKeeps(),
        ], onlyWhen: ':updates = 1');
    }

    /**
     * The assignments of the show an item names, its GUID, slug, titles, and year, each keeping the
     * stored value while the item moved to a show Plex has not read. A Plex item matched to another
     * show takes that show's GUID and title at once, but keeps the IDs of the show before until Plex
     * reads the new show's metadata, which a Plex that cannot reach its metadata service never does.
     * Those IDs say nothing of the new show, so the row keeps the GUID and the title they came with,
     * which lets Set Episode Order see that the item moved, see
     * {@see \App\MediaServer\EpisodeOrders\OrderTarget::stillHolds()}, and keeps the other
     * show's name out of the title. The new show is told by its title or its year, because a remake
     * often carries its original's title. A write whose IDs changed, or that keeps the title and year
     * under a new GUID, as when Plex gives a show a new GUID of its own, writes every column. Where
     * Plex gives the same show a new GUID and another year, this keeps the old ones too, and the sync
     * then writes the new ones through {@see takeShow()} once
     * {@see \App\MediaServer\EpisodeOrders\SameShowCheck} found the list of the show's order
     * holds episodes of the series.
     *
     * @return array<string, string>
     */
    private static function identityKeeps(): array
    {
        $moved = "mediaserver_titles.guid LIKE 'plex://%' AND excluded.guid LIKE 'plex://%'"
            . ' AND excluded.guid <> mediaserver_titles.guid'
            . ' AND (excluded.title IS NOT mediaserver_titles.title OR excluded.year IS NOT mediaserver_titles.year)'
            . " AND (mediaserver_titles.tmdb_id > 0 OR mediaserver_titles.tvdb_id > 0 OR COALESCE(mediaserver_titles.imdb_id, '') <> '')"
            . ' AND excluded.tmdb_id IS mediaserver_titles.tmdb_id AND excluded.tvdb_id IS mediaserver_titles.tvdb_id'
            . ' AND excluded.imdb_id IS mediaserver_titles.imdb_id';
        $assignments = [];
        foreach (['guid', 'slug', 'title', 'title_sort', 'original_title', 'year'] as $column) {
            $assignments[$column] = 'CASE WHEN ' . $moved . ' THEN mediaserver_titles.' . $column . ' ELSE excluded.' . $column . ' END';
        }

        return $assignments;
    }

    /**
     * The four provider rating assignments and the genre list, each keeping the stored value
     * while `:from_listing` is set.
     *
     * @return array<string, string>
     */
    private static function listingKeeps(): array
    {
        $assignments = [];
        foreach (['rating_imdb', 'rating_tmdb', 'rating_rt_critic', 'rating_rt_audience', 'genres_json'] as $column) {
            $assignments[$column] = 'CASE WHEN :from_listing = 1 THEN mediaserver_titles.' . $column . ' ELSE excluded.' . $column . ' END';
        }

        return $assignments;
    }

    /**
     * The episode order assignments, each keeping the stored value while
     * `:keeps_episode_order` is set.
     *
     * @return array<string, string>
     */
    private static function episodeOrderKeeps(): array
    {
        $assignments = [];
        foreach (['episode_order', 'episode_order_group', 'remote_episode_order', 'remote_episode_order_name', 'remote_episode_orders_json'] as $column) {
            $assignments[$column] = 'CASE WHEN :keeps_episode_order = 1 THEN mediaserver_titles.' . $column . ' ELSE excluded.' . $column . ' END';
        }

        return $assignments;
    }

    /**
     * The JSON list to write for a tag-name key, or null to keep the stored one. An absent
     * key writes an empty list and an explicit null keeps what the row holds.
     *
     * @param MediaServerTitleData $data
     * @param 'labels'|'collections' $key
     */
    private static function tagListOrKeep(array $data, string $key): ?string
    {
        if (array_key_exists($key, $data) && $data[$key] === null) {
            return null;
        }

        return Json::encodeDisplayValue(array_values($data[$key] ?? []));
    }

    // Enrichment updates: the post-walk back-fill from full metadata.
    //
    // The section walk writes each satellite row from a summary listing item, and the
    // enrichment pass re-fetches the same items as full metadata and fills the columns that
    // summary could not carry. These are UPDATEs rather than upserts, because the row exists
    // already, the walk having just written it, and enrichment must not create one for a
    // title, entry or file the walk did not match, which would breach matched-only. A key
    // that no longer resolves updates nothing.
    //
    // Each one writes only when a value differs, and then stamps `updated_at` with the run
    // marker the walk used. The walk's upsert of the same row already counts it as seen.

    /**
     * Fills the `mediaserver_titles` columns that live only on full metadata, being the
     * provider ratings, the whole genre list, the Label and Collection tag-name arrays and a
     * show's own episode order, when one differs. A null `$episodeOrder` keeps the stored order.
     * Everything else on the row was written from the listing and is left alone. It answers
     * whether a row changed.
     *
     * @param array{rating_imdb: float|null, rating_tmdb: float|null, rating_rt_critic: int|null, rating_rt_audience: int|null, genres: list<string>, labels: list<string>, collections: list<string>} $data
     * @param MediaServerShowOrder|null $episodeOrder
     */
    public function updateTitleEnrichment(int $connectionId, string $remoteId, array $data, string $now, ?array $episodeOrder = null): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE mediaserver_titles SET
                rating_imdb = :rating_imdb, rating_tmdb = :rating_tmdb,
                rating_rt_critic = :rating_rt_critic, rating_rt_audience = :rating_rt_audience,
                genres_json = :genres, labels_json = :labels, collections_json = :collections,
                episode_order = CASE WHEN :keeps_episode_order = 1 THEN episode_order ELSE :episode_order END,
                episode_order_group = CASE WHEN :keeps_episode_order = 1 THEN episode_order_group ELSE :episode_order_group END,
                remote_episode_order = CASE WHEN :keeps_episode_order = 1 THEN remote_episode_order ELSE :remote_episode_order END,
                remote_episode_order_name = CASE WHEN :keeps_episode_order = 1 THEN remote_episode_order_name ELSE :remote_episode_order_name END,
                remote_episode_orders_json = CASE WHEN :keeps_episode_order = 1 THEN remote_episode_orders_json ELSE :remote_episode_orders_json END,
                updated_at = :updated_at
             WHERE connection_id = :connection_id AND remote_id = :remote_id
               AND (rating_imdb IS NOT :rating_imdb OR rating_tmdb IS NOT :rating_tmdb
                    OR rating_rt_critic IS NOT :rating_rt_critic OR rating_rt_audience IS NOT :rating_rt_audience
                    OR genres_json IS NOT :genres OR labels_json IS NOT :labels OR collections_json IS NOT :collections
                    OR (:keeps_episode_order = 0 AND (episode_order IS NOT :episode_order OR episode_order_group IS NOT :episode_order_group
                        OR remote_episode_order IS NOT :remote_episode_order OR remote_episode_order_name IS NOT :remote_episode_order_name
                        OR remote_episode_orders_json IS NOT :remote_episode_orders_json)))',
        );
        if ($stmt === false) {
            $this->logger->error('updateTitleEnrichment prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return false;
        }

        SqliteBinder::bindFloatOrNull($stmt, ':rating_imdb', $data['rating_imdb']);
        SqliteBinder::bindFloatOrNull($stmt, ':rating_tmdb', $data['rating_tmdb']);
        SqliteBinder::bindIntOrNull($stmt, ':rating_rt_critic', $data['rating_rt_critic']);
        SqliteBinder::bindIntOrNull($stmt, ':rating_rt_audience', $data['rating_rt_audience']);
        $stmt->bindValue(':genres', Json::encodeDisplayValue(array_values($data['genres'])), SQLITE3_TEXT);
        $stmt->bindValue(':labels', Json::encodeDisplayValue(array_values($data['labels'])), SQLITE3_TEXT);
        $stmt->bindValue(':collections', Json::encodeDisplayValue(array_values($data['collections'])), SQLITE3_TEXT);
        $stmt->bindValue(':keeps_episode_order', $episodeOrder === null ? 1 : 0, SQLITE3_INTEGER);
        SqliteBinder::bindTextOrNull($stmt, ':episode_order', $episodeOrder['episode_order'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':episode_order_group', $episodeOrder['episode_order_group'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':remote_episode_order', $episodeOrder['remote_episode_order'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':remote_episode_order_name', $episodeOrder['remote_episode_order_name'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':remote_episode_orders_json', $episodeOrder['remote_episode_orders_json'] ?? null);
        $stmt->bindValue(':updated_at', $now, SQLITE3_TEXT);
        $stmt->bindValue(':connection_id', $connectionId, SQLITE3_INTEGER);
        $stmt->bindValue(':remote_id', $remoteId, SQLITE3_TEXT);

        $written = $this->sqliteStatementRunner->executePreparedWrite($stmt, 'updateTitleEnrichment', LogCategory::forClass(self::class));
        if ($written->isFailure()) {
            $this->logger->error('Failed updateTitleEnrichment: ' . $written->getMessage(), LogCategory::forClass(self::class));
            return false;
        }
        // The read time is no change of the show, so it is written on its own and the answer
        // says only whether the show's values changed.
        if ($episodeOrder !== null) {
            $stamped = $this->stampEpisodeOrderRead($connectionId, $remoteId, $now);
            if ($stamped->isFailure()) {
                $this->logger->error('Failed to stamp the episode order read of ' . $remoteId . ': ' . $stamped->getMessage(), LogCategory::forClass(self::class));
            }
        }

        return $written->getValue() > 0;
    }

    /**
     * The GUID an item's row kept where the sync's write gave it another, '' where the row holds
     * the GUID the write gave. Only {@see identityKeeps()} keeps a GUID, while the item moved to a
     * show Plex has not read, so a GUID answered here is one a sync held back.
     *
     * @return Result<string>
     */
    public function keptGuid(int $connectionId, string $remoteId, string $guid): Result
    {
        $row = $this->sqliteStatementRunner->fetchOne(
            "SELECT guid FROM mediaserver_titles
              WHERE connection_id = :connection_id AND remote_id = :remote_id AND COALESCE(guid, '') <> '' AND guid <> :guid",
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':remote_id' => [$remoteId, SQLITE3_TEXT], ':guid' => [$guid, SQLITE3_TEXT]],
            'kept guid of a title',
            LogCategory::forClass(self::class),
        );

        return $row->isFailure() ? $row : Result::successWithString(RowCast::string(($row->getValue() ?? [])['guid'] ?? null), '', LogLevel::Debug);
    }

    /**
     * Writes the show a sync found the item's new GUID names, its GUID, slug, titles, and year from
     * the sync's `$data`, over a row that still holds the GUID `$kept`, which {@see identityKeeps()}
     * held back. A sync writes it only once Plex's list of the item's order showed the new GUID is
     * the same show, see {@see \App\MediaServer\EpisodeOrders\SameShowCheck}. It answers how many
     * rows it wrote, 0 where the row holds another GUID by then.
     *
     * @param MediaServerTitleData $data
     * @return Result<int>
     */
    public function takeShow(int $connectionId, string $remoteId, string $kept, array $data, string $now): Result
    {
        $bindings = [
            ':now'           => [$now, SQLITE3_TEXT],
            ':connection_id' => [$connectionId, SQLITE3_INTEGER],
            ':remote_id'     => [$remoteId, SQLITE3_TEXT],
            ':kept'          => [$kept, SQLITE3_TEXT],
        ];
        foreach (['guid', 'slug', 'title', 'title_sort', 'original_title', 'year'] as $column) {
            $value = $data[$column] ?? null;
            $bindings[':' . $column] = [$value, match (true) {
                $value === null => SQLITE3_NULL,
                is_int($value)  => SQLITE3_INTEGER,
                default         => SQLITE3_TEXT,
            }];
        }

        return $this->sqliteStatementRunner->execute(
            'UPDATE mediaserver_titles
                SET guid = :guid, slug = :slug, title = :title, title_sort = :title_sort, original_title = :original_title, year = :year, updated_at = :now
              WHERE connection_id = :connection_id AND remote_id = :remote_id AND guid = :kept',
            $bindings,
            'take the show of a new guid',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Stamps the time Tabularr read the order a show is in. It is written on its own, so a row
     * whose values are all unchanged stays unwritten by the upsert, and a show read again only
     * moves this time.
     *
     * @return Result<int>
     */
    private function stampEpisodeOrderRead(int $connectionId, string $remoteId, string $now): Result
    {
        return $this->sqliteStatementRunner->execute(
            'UPDATE mediaserver_titles SET episode_order_read_at = :now
              WHERE connection_id = :connection_id AND remote_id = :remote_id AND episode_order_read_at IS NOT :now',
            [':now' => [$now, SQLITE3_TEXT], ':connection_id' => [$connectionId, SQLITE3_INTEGER], ':remote_id' => [$remoteId, SQLITE3_TEXT]],
            'stampEpisodeOrderRead',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The item that wins the title for one service, by {@see MediaServerWinningRow}: its
     * connection and remote id, or an empty array when no used item holds the title. `echoes` says
     * whether its values are an NFO file's that Tabularr wrote, see {@see MediaServerNfoEcho}.
     *
     * @return Result<array{connection_id: int, remote_id: string, echoes: bool}|array{}>
     */
    public function winningItem(MediaServerService $service, int $mediaTitleId): Result
    {
        /* sql-identifier: MediaServerWinningRow builds the subquery from the service catalog and a literal alias */
        $fetch = $this->sqliteStatementRunner->fetchOne(
            'SELECT connection_id, remote_id, ' . MediaServerNfoEcho::titlePredicate('mediaserver_titles') . ' AS echoes FROM mediaserver_titles WHERE id = '
            . MediaServerWinningRow::titleWinningIdSubquery(':id', $service),
            [':id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'winningItem',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }
        $row = $fetch->getValue();
        if ($row === null) {
            return Result::successWithArray([]);
        }

        return Result::successWithArray([
            'connection_id' => RowCast::int($row['connection_id'] ?? null),
            'remote_id'     => RowCast::string($row['remote_id'] ?? null),
            'echoes'        => RowCast::int($row['echoes'] ?? null) === 1,
        ]);
    }

    /**
     * Whether the connection holds a title row in the server library `$libraryId`. A walk asks it
     * when none of the library's files matched a tracked file, to know whether the library still
     * holds titles whose rows its title pass must write again, as after a library scan found every
     * file of those titles gone. A failed read answers true, so the walk reads the titles rather
     * than leave their rows to the sweep.
     */
    public function holdsTitlesIn(int $connectionId, string $libraryId): bool
    {
        $found = $this->sqliteStatementRunner->exists(
            'SELECT 1 FROM mediaserver_titles WHERE connection_id = :cid AND remote_library_id = :lib',
            [':cid' => [$connectionId, SQLITE3_INTEGER], ':lib' => [$libraryId, SQLITE3_TEXT]],
            'title rows in a server library',
            LogCategory::forClass(self::class),
        );

        return $found->isFailure() || $found->getValue();
    }

    /**
     * The titles a connection holds a title, a season, or an episode of in the given libraries.
     *
     * @param list<string> $libraryIds
     * @return Result<list<int>>
     */
    public function titleIdsInLibraries(int $connectionId, array $libraryIds): Result
    {
        $allocator = new SqlPlaceholderAllocator();
        $titles = SqlFragment::inList('remote_library_id', $libraryIds, $allocator);
        $volumes = SqlFragment::inList('s.remote_library_id', $libraryIds, $allocator);
        $entries = SqlFragment::inList('s.remote_library_id', $libraryIds, $allocator);
        /* sql-identifier: three IN lists, each a SqlFragment of bound placeholders */
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow: one id per title in the walked libraries, read by the media server worker */ media_title_id FROM mediaserver_titles WHERE connection_id = :connection_id AND media_title_id IS NOT NULL AND ' . $titles->sql . '
             UNION SELECT v.media_title_id FROM mediaserver_volumes s JOIN media_volumes v ON v.id = s.media_volume_id WHERE s.connection_id = :connection_id AND ' . $volumes->sql . '
             UNION SELECT e.media_title_id FROM mediaserver_entries s JOIN media_entries e ON e.id = s.media_entry_id WHERE s.connection_id = :connection_id AND ' . $entries->sql,
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ...$titles->bindings, ...$volumes->bindings, ...$entries->bindings],
            'titles in libraries',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $ids = array_map(static fn(array $row): int => RowCast::int($row['media_title_id'] ?? null), $rows->getValue());

        return Result::successWithArray(array_values(array_filter($ids, static fn(int $id): bool => $id > 0)), '', LogLevel::Debug);
    }

    /**
     * Each media server item of a title, with its connection's key, its library, its own ID on the
     * server, and the TMDB and
     * TheTVDB IDs the server holds for it, which say what the server matched the title to. A
     * connection that is off holds none here, because nothing would ask it to refresh the title.
     *
     * @return Result<list<array{connection: string, libraryId: string, remoteId: string, tmdbId: string, tvdbId: string}>>
     */
    public function itemsOfTitle(int $mediaTitleId): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT c.config_key, t.remote_library_id, t.remote_id, t.tmdb_id, t.tvdb_id FROM mediaserver_titles t JOIN connections c ON c.id = t.connection_id WHERE t.media_title_id = :media_title_id AND +t.connection_id IN ' . ConnectionInUseSql::IN_USE_IDS,
            [':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'media server items of a title',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $items = array_map(static fn(array $row): array => [
            'connection'   => RowCast::string($row['config_key'] ?? null),
            'libraryId'    => RowCast::string($row['remote_library_id'] ?? null),
            'remoteId'     => RowCast::string($row['remote_id'] ?? null),
            'tmdbId'       => RowCast::int($row['tmdb_id'] ?? null) > 0 ? (string) RowCast::int($row['tmdb_id'] ?? null) : '',
            'tvdbId'       => RowCast::int($row['tvdb_id'] ?? null) > 0 ? (string) RowCast::int($row['tvdb_id'] ?? null) : '',
        ], $rows->getValue());

        return Result::successWithArray($items, 'Media server items of a title read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The connection's own IDs of the items of the titles at these folders, as its server held
     * them at its last reading, so a metadata refresh of one item names the title by its own ID.
     * A folder of no title, or of a title the server does not hold, adds none.
     *
     * @param list<string> $titlePaths title folders, as `media_titles.title_path` holds them
     * @return Result<list<string>>
     */
    public function heldItemIds(string $connectionKey, array $titlePaths): Result
    {
        $titlePaths = array_values(array_unique(array_filter($titlePaths, static fn(string $path): bool => $path !== '')));
        if ($titlePaths === []) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $allocator = new SqlPlaceholderAllocator();
        $in = SqlFragment::inList('mt.title_path', $titlePaths, $allocator);
        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT DISTINCT t.remote_id FROM media_titles mt
               JOIN mediaserver_titles t ON t.media_title_id = mt.id
               JOIN connections c ON c.id = t.connection_id
              WHERE ' . $in->sql . ' AND c.config_key = :connection_key AND ' . ConnectionInUseSql::row('c') . ' AND t.remote_id <> \'\'
              ORDER BY t.remote_id',
            [...$in->bindings, ':connection_key' => [$connectionKey, SQLITE3_TEXT]],
            'items a media server holds of titles by folder',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(
            array_map(static fn(array $row): string => RowCast::string($row['remote_id'] ?? null), $rows->getValue()),
            'Items the server holds read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The kind of each title the connection's server held at its last reading, by the title's
     * folder, for the folders given, so a library scan request can tell a title the server reads
     * alone from a folder it reaches only through its whole library. A folder of no title, or of a
     * title the server does not hold, has no entry.
     *
     * @param list<string> $titlePaths title folders, as `media_titles.title_path` holds them
     * @return Result<array<string, string>> title folder => `media_titles.kind`
     */
    public function heldTitleKinds(string $connectionKey, array $titlePaths): Result
    {
        $titlePaths = array_values(array_unique(array_filter($titlePaths, static fn(string $path): bool => $path !== '')));
        if ($titlePaths === []) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $allocator = new SqlPlaceholderAllocator();
        $in = SqlFragment::inList('mt.title_path', $titlePaths, $allocator);
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT mt.title_path, mt.kind FROM media_titles mt
              WHERE ' . $in->sql . '
                AND EXISTS (SELECT 1 FROM mediaserver_titles t JOIN connections c ON c.id = t.connection_id
                             WHERE t.media_title_id = mt.id AND c.config_key = :connection_key)',
            [...$in->bindings, ':connection_key' => [$connectionKey, SQLITE3_TEXT]],
            'titles a media server holds by folder',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $kinds = [];
        foreach ($rows->getValue() as $row) {
            $kinds[RowCast::string($row['title_path'] ?? null)] = RowCast::string($row['kind'] ?? null);
        }

        return Result::successWithArray($kinds, 'Titles the server holds read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Maps this connection's satellite TITLE rows from their remote id to the canonical
     * `media_title_id`, for the ids given.
     *
     * The incremental walk's parent-grain pass needs it. An album or series edited with no
     * change to any of its tracks is returned by a `MinDateLastSaved` walk of the parent
     * grain, and the child pass never saw it, so the in-memory child-to-title map built this
     * run does not contain it. Its satellite row does, and that link was established by an
     * earlier walk, which is the established fact the targeted path's `$knownTitleId` relies
     * on.
     *
     * An id with no row is absent from the result, because no tracked child matched it and
     * matched-only decoration has nothing to write.
     *
     * @param list<string> $remoteIds
     * @return array<string, int> remote id to media_title_id
     */
    public function resolveTitleIdsByRemoteIds(int $connectionId, MediaServerService $service, array $remoteIds): array
    {
        $clean = [];
        foreach ($remoteIds as $remoteId) {
            $trimmed = trim($remoteId);
            if ($trimmed !== '' && !in_array($trimmed, $clean, true)) {
                $clean[] = $trimmed;
            }
        }
        if ($clean === []) {
            return [];
        }

        $out = [];
        // Chunked well under SQLite's 999-variable ceiling, because a prepare() failure on
        // an over-long IN list reads here as no album matching, which has the shape of a
        // legitimately empty answer.
        foreach (array_chunk($clean, 400) as $chunk) {
            $placeholders = [];
            $bindings = [':cid' => [$connectionId, SQLITE3_INTEGER]];
            foreach ($chunk as $i => $remoteId) {
                $key = ':r' . $i;
                $placeholders[] = $key;
                $bindings[$key] = [$remoteId, SQLITE3_TEXT];
            }

            /* sql-identifier: a run of named placeholders, one per bound remote id */
            $fetch = $this->sqliteStatementRunner->fetchAll(
                'SELECT remote_id, media_title_id FROM mediaserver_titles
                  WHERE connection_id = :cid
                    AND service = ' . $service->sqlLiteral() . '
                    AND remote_id IN (' . implode(', ', $placeholders) . ')',
                $bindings,
                'resolveTitleIdsByRemoteIds',
                LogCategory::forClass(self::class),
            );
            if ($fetch->isFailure()) {
                return [];
            }
            foreach ($fetch->getValue() as $row) {
                $remoteId = trim(RowCast::string($row['remote_id'] ?? null));
                $titleId = RowCast::int($row['media_title_id'] ?? null);
                if ($remoteId !== '' && $titleId > 0) {
                    $out[$remoteId] = $titleId;
                }
            }
        }

        return $out;
    }
}
