<?php

declare(strict_types=1);

namespace App\MediaManager\Repositories;

use App\Config\Model\LibraryKind;
use App\Config\Model\MediaKind;
use App\Config\Model\SonarrSeriesType;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionInUseSql;
use App\Connections\Registry\ConnectionRole;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\PathScopeColumn;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\SharedStrings;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteBinder;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Database\UpsertChangeGuard;
use App\Core\Files\FileTypeService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\TitleHistory\TitleChangeCause;
use App\Library\TitleHistory\TitleHistory;
use App\Library\TitleTags\Remote\HeldTagLink;
use App\Library\TitleTags\Remote\RemoteAutoTagRule;
use App\MediaManager\MediaManagerLibraryBindingSql;
use App\MediaManager\MediaManagerUnlistedFileReason;
use App\MediaManager\MediaManagerWinningRow;
use App\MediaManager\Models\MediaManagerFileRecord;
use App\MediaManager\Models\MediaManagerPathConnection;
use App\MediaManager\Models\MediaManagerTitleAddFacts;

/**
 * Handles every read and write of the media manager satellites.
 *
 * It reads the media_titles and media_entries rows that need syncing and writes what a media
 * manager reports about them into the `mediamanager_*` tables. The Servarr sync is its writer,
 * and this class keeps the schema out of that sync.
 *
 * @phpstan-type MediaTitleRow = array{
 *     id: int,
 *     title_path: string,
 *     connection_id: int|null,
 *     remote_id: string|null,
 *     tags: string|null,
 *     title: string|null,
 *     release_date: string|null,
 *     release_year: int|null,
 *     original_language: string|null,
 *     status: string|null,
 *     duration: float|null,
 *     tvdb_id: int|null,
 *     tmdb_id: int|null,
 *     imdb_id: string|null,
 *     tvmaze_id: int|null,
 *     slug: string|null,
 *     certification: string|null,
 *     genres: string|null,
 *     remote_updated_at: string|null,
 *     musicbrainz_artist_id: string|null,
 *     musicbrainz_release_group_id?: string|null,
 *     artist_remote_id?: string|null
 * }
 */
class MediaManagerSatelliteRepository
{
    /** The stamps an entry row takes when one of its values changed. */
    private const string CHANGED_ROW_STAMP = 'remote_updated_at = excluded.remote_updated_at, updated_at = excluded.updated_at';

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly VersionedCache $cache,
        private readonly MediaIdentityRepository $mediaIdentityRepository,
        private readonly ResultHandler $resultHandler,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    // Reads.

    /**
     * Resolves the media manager connection for a file or title path by querying the library_paths
     * and connections tables, where the longest prefix match wins.
     *
     * Returns the typed {@see MediaManagerPathConnection} covering the path, or null when no
     * active library_path with a linked, enabled media manager covers it. A work folder's path
     * never answers, because Servarr does not manage a work folder. A read of the rows that fails
     * is logged, which makes it an Events row, and also answers null, so the caller falls back to
     * the connection the library registry names for the path.
     */
    public function resolveMediaManagerConnectionForPath(string $path): ?MediaManagerPathConnection
    {
        // Separators are normalized, so stored Linux-style paths compare correctly.
        $normalizedPath = PathNormalizer::normalize($path);

        $connections = $this->getLibraryPathConnections()->log($this->resultHandler, __METHOD__);
        if ($connections->isFailure()) {
            return null;
        }
        foreach ($connections->getValue() as $entry) {
            $candidate = $entry->candidatePath;
            if ($normalizedPath === $candidate || str_starts_with($normalizedPath, $candidate . '/')) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * All active library_path to media manager rows, sorted longest path first.
     *
     * Cached through {@see VersionedCache} under {@see CacheNamespace::LIBRARY_PATHS}, the
     * namespace {@see \App\Library\Libraries\LibraryPathCache} uses.
     * {@see \App\Library\Libraries\LibraryRepository} bumps it on a library-path write, and
     * {@see \App\Library\Services\LibrariesAndConnectionsSave::saveConnections()} bumps it when the
     * connections behind these paths change.
     *
     * A plain instance field memoized on first read does not work here, because under
     * FrankenPHP worker mode this object outlives the request, so an edited connection with
     * a new API key, a disabled server or a changed port stays invisible to every sync until
     * the worker restarts.
     *
     * A read that fails is returned as the failure and never kept, so the next read asks the
     * database again, and no caller mistakes it for a library that no media manager covers.
     *
     * @return Result<list<MediaManagerPathConnection>>
     */
    public function getLibraryPathConnections(): Result
    {
        $failure = null;
        $entries = $this->cache->get(
            CacheNamespace::LIBRARY_PATHS,
            'mediamanager_path_connections',
            function () use (&$failure): ?array {
                $read = $this->loadLibraryPathConnections();
                if ($read->isFailure()) {
                    $failure = $read;

                    return null;
                }

                return $read->getValue();
            },
            static fn(?array $entries): bool => $entries !== null,
        );
        if (!is_array($entries)) {
            return $failure ?? Result::databaseFailure('The library paths of the media managers could not be read.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray($entries, 'Read the library paths of the media managers.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<list<MediaManagerPathConnection>> */
    private function loadLibraryPathConnections(): Result
    {
        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT lp.path, lp.media_type,
                    s.id, s.config_key, s.name, s.type, s.address, s.port, s.ssl, s.base_url, s.api_key
             FROM library_paths lp
             INNER JOIN libraries l ON l.id = lp.library_id AND l.kind = :kind
             INNER JOIN connections s ON s.id = lp.media_manager_connection_id AND ' . ConnectionInUseSql::canBeAskedRow('s') . '
             WHERE lp.deleted_at IS NULL
             ORDER BY length(lp.path) DESC',
            [':kind' => [LibraryKind::Library->value, SQLITE3_TEXT]],
            'getLibraryPathConnections',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $entries = [];
        foreach ($fetchResult->getValue() as $row) {
            $entry = MediaManagerPathConnection::fromRow($row);
            if ($entry->candidatePath === '') {
                continue;
            }

            $entries[] = $entry;
        }

        return Result::successWithArray($entries, 'Read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Looks up the `connections.id` primary key for a config_key.
     */
    /** @return Result<int> */
    public function getConnectionIdByConfigKey(string $configKey): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT id FROM connections WHERE config_key = :config_key AND deleted_at IS NULL',
            [':config_key' => [$configKey, SQLITE3_TEXT]],
            'getConnectionIdByConfigKey',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        if ($row === null) {
            return Result::successWithInt(0, 'No connection for config_key=' . $configKey, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt(RowCast::int($row['id']), 'Connection resolved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Finds the media_titles row for an exact title folder path.
     *
     * It decides whether a moved or renamed folder is itself a Servarr title root rather
     * than a season subfolder or a plain library folder. A non-null row with a positive
     * remote id means the folder's new location is pushed to Servarr rather than only
     * rescanned.
     *
     * Pass `$connectionId` whenever the id will be used to write. Without it the
     * `mediamanager_titles` row is picked by `ORDER BY connection_id LIMIT 1`, meaning whichever
     * connection synced the title first. Servarr ids are per instance, so on a two-instance
     * setup, the common HD and 4K pair, that id can belong to a different instance than the
     * caller's context. That is harmless for a read that looks the title up and is a
     * different title entirely for a delete. Constrained to one connection, a title synced
     * only elsewhere reads as never synced, which is the safe answer.
     *
     * @param int|null $connectionId Restrict the mediamanager_titles row to this `connections`
     *                               id. Null keeps the first-connection-wins behavior.
     * @return Result<array{
     *     id: int,
     *     servarr_title_id: int,
     *     servarr_artist_id: int|null,
     *     foreign_album_id: string|null,
     *     connection_id: int|null
     * }|null>
     */
    public function findTitleByPath(string $titlePath, ?int $connectionId = null): Result
    {
        $normalized = PathNormalizer::normalize($titlePath);

        $params = [':title_path' => [$normalized, SQLITE3_TEXT]];
        $connectionPlaceholder = null;
        if ($connectionId !== null) {
            $connectionPlaceholder = ':connection_id';
            $params[':connection_id'] = [$connectionId, SQLITE3_INTEGER];
        }

        /* sql-identifier: the winning subquery uses a static correlation and an optional bound placeholder name */
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT mt.id, st.remote_id, st.artist_remote_id,
                    st.musicbrainz_release_group_id, st.connection_id
             FROM media_titles mt
             LEFT JOIN mediamanager_titles st
                    ON st.id = '
            . MediaManagerWinningRow::titleWinningIdSubquery('mt.id', $connectionPlaceholder, everyConnection: true) . '
             WHERE mt.title_path = :title_path',
            $params,
            'findTitleByPath',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        if ($row === null) {
            /** @var Result<array{id: int, servarr_title_id: int, servarr_artist_id: int|null, foreign_album_id: string|null, connection_id: int|null}|null> */
            return Result::success('No title found for path: ' . $normalized, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // The keys are the Servarr API's vocabulary, because every caller builds an API path
        // from them. The remote ids are TEXT columns read back as the ints Servarr issues.
        /** @var Result<array{id: int, servarr_title_id: int, servarr_artist_id: int|null, foreign_album_id: string|null, connection_id: int|null}|null> */
        return Result::successWithArray([
            'id'               => RowCast::int($row['id']),
            'servarr_title_id' => RowCast::int($row['remote_id'] ?? 0),
            'servarr_artist_id' => RowCast::nullableInt($row['artist_remote_id'] ?? null),
            'foreign_album_id' => RowCast::nullableString($row['musicbrainz_release_group_id'] ?? null),
            'connection_id'    => RowCast::nullableInt($row['connection_id'] ?? null),
        ], 'Title resolved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The folder of the title that holds the live file at `$path`, or the path itself when it is a
     * title folder, and null when it is neither.
     *
     * @return Result<string|null>
     */
    public function findTitlePathOf(string $path): Result
    {
        $normalized = PathNormalizer::normalize($path);
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT mt.title_path FROM media_titles mt WHERE mt.title_path = :path
             UNION ALL
             SELECT mt.title_path
               FROM media_files mf
               JOIN media_items mi ON mi.id = mf.media_item_id
               JOIN media_titles mt ON mt.id = mi.media_title_id
              WHERE mf.file_path = :path AND mf.deleted_at IS NULL',
            [':path' => [$normalized, SQLITE3_TEXT]],
            'findTitlePathOf',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }
        $row = $fetchResult->getValue();
        if ($row === null) {
            /** @var Result<string|null> */
            return Result::success('No title holds ' . $normalized . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString(RowCast::string($row['title_path']), 'Title folder found.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What a media manager last held each title with, for adding the title back: its winning
     * `mediamanager_titles` row, or, when there is none, what
     * {@see MediaManagerTitleRepository::release()} kept as the manager let the title go. A row
     * without a quality profile, which an earlier version wrote for a title the manager only looked
     * up, gives way to one with a profile. A title
     * no media manager held has no entry. A connection that is off or deleted counts, because it is
     * the one that last held the title, and adding to it is refused with a reason that names it.
     *
     * What a manager let go counts only while the title's library is not bound to another one,
     * because a title bound to another connection goes by what that connection holds.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, MediaManagerTitleAddFacts>> keyed by media_titles id
     */
    public function findAddFacts(array $titleIds): Result
    {
        $binding = MediaManagerLibraryBindingSql::forTitlePath('mt.title_path');
        $facts = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $in = SqlFragment::inList('mt.id', $chunk, new SqlPlaceholderAllocator('title'));
            /* sql-identifier: the winning subquery uses a static correlation and no placeholder, and the binding is a static fragment */
            $rows = $this->sqliteStatementRunner->fetchAll(
                'SELECT mt.id AS media_title_id, st.connection_id, st.service, st.quality_profile, st.monitored,
                        st.genres_json, st.tvdb_id, st.tmdb_id, st.musicbrainz_artist_id,
                        st.musicbrainz_release_group_id, st.artist_title, st.series_type, 0 AS released, NULL AS released_at
                 FROM media_titles mt
                 JOIN mediamanager_titles st ON st.id = ' . MediaManagerWinningRow::titleWinningIdSubquery('mt.id', everyConnection: true) . '
                 WHERE ' . $in->sql . '
                 UNION ALL
                 SELECT mt.id, r.connection_id, r.service, r.quality_profile, r.monitored,
                        r.genres_json, r.tvdb_id, r.tmdb_id, r.musicbrainz_artist_id,
                        r.musicbrainz_release_group_id, r.artist_title, r.series_type, 1, r.released_at
                 FROM media_titles mt
                 JOIN mediamanager_released_titles r ON r.media_title_id = mt.id
                 WHERE ' . $in->sql . ' AND r.connection_id = COALESCE(' . $binding->sql . ', r.connection_id)
                 ORDER BY 1, released, released_at DESC, connection_id',
                $in->bindings + $binding->bindings,
                __METHOD__,
                LogCategory::forClass(self::class),
            )->log($this->resultHandler, __METHOD__);
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $titleId = RowCast::int($row['media_title_id']);
                if (isset($facts[$titleId]) && $facts[$titleId]->qualityProfile !== '') {
                    continue;
                }
                $facts[$titleId] = self::addFacts($titleId, $row);
            }
        }

        return Result::successWithArray($facts, 'Read the media manager facts of ' . CountFormatter::withNoun(count($facts), 'title', 'titles') . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @param array<string, mixed> $row */
    private static function addFacts(int $titleId, array $row): MediaManagerTitleAddFacts
    {
        $genres = Json::decodeArrayOrEmpty(RowCast::string($row['genres_json'] ?? null));

        return new MediaManagerTitleAddFacts(
            $titleId,
            RowCast::int($row['connection_id']),
            RowCast::string($row['service'] ?? null),
            trim(RowCast::string($row['quality_profile'] ?? null)),
            RowCast::int($row['monitored'] ?? 0) === 1,
            array_values(array_filter(array_map(Cast::toString(...), $genres), static fn(string $genre): bool => $genre !== '')),
            RowCast::nullableInt($row['tvdb_id'] ?? null),
            RowCast::nullableInt($row['tmdb_id'] ?? null),
            RowCast::nullableString($row['musicbrainz_artist_id'] ?? null),
            RowCast::nullableString($row['musicbrainz_release_group_id'] ?? null),
            RowCast::string($row['artist_title'] ?? null),
            SonarrSeriesType::of($row['series_type'] ?? null),
        );
    }

    /**
     * Album titles whose folder is an immediate child of an artist folder.
     *
     * The bounded half-open range uses the title_path index, and PHP applies the direct-child
     * test, because SQL only has to bound the candidate slice rather than parse path
     * segments.
     *
     * @return Result<list<string>>
     */
    public function findAlbumTitlePathsUnderFolder(string $folder): Result
    {
        $normalized = rtrim(PathNormalizer::normalize($folder), '/');
        if ($normalized === '') {
            return Result::successWithArray([]);
        }

        $lower = $normalized . '/';
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            "SELECT title_path
               FROM media_titles
              WHERE kind = :album_kind
                AND title_path >= :lower
                AND title_path < :upper",
            [
                ':album_kind' => [MediaKind::Music->titleKind(), SQLITE3_TEXT],
                ':lower' => [$lower, SQLITE3_TEXT],
                ':upper' => [$normalized . '0', SQLITE3_TEXT],
            ],
            'findAlbumTitlePathsUnderFolder',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $paths = [];
        foreach ($fetchResult->getValue() as $row) {
            $candidate = RowCast::string($row['title_path'] ?? null);
            $relative = substr($candidate, strlen($lower));
            if ($relative !== '' && !str_contains($relative, '/')) {
                $paths[] = $candidate;
            }
        }

        return Result::successWithArray($paths);
    }

    /**
     * The media_titles rows a quick sync handles: those with no satellite row on their bound connection,
     * and those whose satellite row carries no freshness stamp because their last sync did
     * not complete. Optionally filtered to rows whose title_path starts with
     * $directoryPrefix.
     *
     * @return array<int, MediaTitleRow>
     */
    public function findTitlesNeedingSync(?string $directoryPrefix = null): array
    {
        return $this->queryTitles(needsSyncOnly: true, directoryPrefix: $directoryPrefix);
    }

    /**
     * The live titles at exactly these paths, whatever satellite rows they already hold.
     *
     * The scan hands over the titles whose file set it changed, and each needs its files
     * matched again even when its own row is complete. A path that names no title selects
     * nothing, and a title below a path is not selected, because the paths are titles rather
     * than directories.
     *
     * @param list<string> $titlePaths
     * @return array<int, MediaTitleRow>
     */
    public function findTitlesAtPaths(array $titlePaths): array
    {
        $rows = [];
        foreach (PathScopeCondition::chunks([], $titlePaths, PathScopeColumn::TitlePath) as $scope) {
            foreach ($this->queryTitles(needsSyncOnly: false, directoryPrefix: null, scope: $scope) as $row) {
                $rows[$row['id']] = $row;
            }
        }

        return array_values($rows);
    }

    /**
     * The title folders at or under a folder that have a live media file, which a pass compares
     * with the titles it asked a media manager about, to tell whether it asked about every one.
     *
     * @return Result<list<string>>
     */
    public function titlePathsWithFilesUnder(string $folder): Result
    {
        $scope = PathScopeCondition::chunks([$folder], [], PathScopeColumn::TitlePath)[0] ?? null;
        if ($scope === null) {
            return Result::successWithArray([]);
        }

        // It carries `/* bulk-read-allow */` because it returns one path per title of one library
        // folder. The rows stream.
        $titlePaths = [];
        $read = $this->sqliteStatementRunner->fetchUntil(
            /* sql-identifier: the scope is a path predicate with every value bound */
            'SELECT /* bulk-read-allow */ title_path FROM media_titles
              WHERE (' . $scope->sql . ')
                AND EXISTS (SELECT 1 FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                             WHERE mi.media_title_id = media_titles.id AND mf.deleted_at IS NULL)',
            $scope->bindings,
            'titlePathsWithFilesUnder',
            static function (array $row) use (&$titlePaths): bool {
                $titlePaths[] = RowCast::string($row['title_path'] ?? null);

                return true;
            },
            LogCategory::forClass(self::class),
        );

        return $read->isFailure() ? $read : Result::successWithArray($titlePaths);
    }

    /**
     * The titles a connection of `$services` holds by a remote id that have a live media file
     * among `$mediaFileIds` the connection lists no file row for, with that connection's
     * config key. A file that accompanies the media, such as a sidecar subtitle, never gets a
     * file row of its own, so it is not counted. Nor is a file the service cannot list, by
     * {@see MediaManagerUnlistedFileReason}, because no rescan would list it.
     *
     * It is one statement for every id. The ids arrive as one JSON array, and the
     * `CROSS JOIN`s pin the drive from each id to its file, its title and the media manager's
     * rows, so no planner statistics can start it from `mediamanager_titles` and join down to
     * every file. `NOT INDEXED` leaves the rowid seek as the only way into `media_files`,
     * because the zero counts an empty table's `ANALYZE` records make scanning a partial
     * index look free. It reads 138,000 ids in about 0.7 s.
     *
     * @param list<int> $mediaFileIds
     * @param list<string> $services connection types, such as `radarr`
     * @return Result<list<array{title_path: string, config_key: string}>>
     */
    public function findTitlesWithUnlistedFiles(array $mediaFileIds, array $services): Result
    {
        $ids = array_values(array_unique(array_filter($mediaFileIds, static fn(int $id): bool => $id > 0)));
        $services = array_values(array_unique($services));
        $mediaExtensions = FileTypeService::primaryMediaExtensions();
        if ($ids === [] || $services === [] || $mediaExtensions === []) {
            return Result::successWithArray([]);
        }

        $allocator = new SqlPlaceholderAllocator();
        $types = SqlBoundValues::of($services, $allocator, SQLITE3_TEXT);
        $extensions = SqlFragment::placeholders($mediaExtensions, $allocator, SQLITE3_TEXT);
        $reason = MediaManagerUnlistedFileReason::sql();
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow: the titles of the files in :file_ids */ DISTINCT t.title_path AS title_path, c.config_key AS config_key
               FROM json_each(:file_ids) changed
              CROSS JOIN media_files mf NOT INDEXED ON mf.id = changed.value
              CROSS JOIN media_items mi ON mi.id = mf.media_item_id
              CROSS JOIN media_titles t ON t.id = mi.media_title_id
              CROSS JOIN mediamanager_titles s ON s.media_title_id = t.id
              CROSS JOIN connections c ON c.id = s.connection_id
              WHERE mf.deleted_at IS NULL
                AND lower(mf.file_extension) IN (' . $extensions->sql . ')
                AND s.service IN (' . $types->sql . ')
                AND COALESCE(s.remote_id, \'\') <> \'\'
                AND NOT EXISTS (SELECT 1 FROM mediamanager_files f
                                 WHERE f.media_file_id = mf.id AND f.connection_id = s.connection_id)
                AND (' . $reason->sql . ') IS NULL
              ORDER BY t.title_path',
            [':file_ids' => [Json::encodeValue($ids) ?? '[]', SQLITE3_TEXT], ...$types->bindings, ...$extensions->bindings, ...$reason->bindings],
            'findTitlesWithUnlistedFiles',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }

        $titles = [];
        foreach ($fetch->getValue() as $row) {
            $titlePath = RowCast::string($row['title_path'] ?? null);
            $configKey = RowCast::string($row['config_key'] ?? null);
            if ($titlePath !== '' && $configKey !== '') {
                $titles[$titlePath . "\0" . $configKey] = ['title_path' => $titlePath, 'config_key' => $configKey];
            }
        }

        return Result::successWithArray(array_values($titles));
    }

    /**
     * The album titles under a library path that hold neither a row of its media manager
     * connection nor an absence row, so no pass has matched them or found the service without
     * them. An album whose owed read no pass has made yet is left out, because nothing has
     * asked the media manager about it, which is every album of a first scan still running.
     *
     * It is a bounded indexed aggregate for the Status page: a seek of the title path range,
     * and one autoindex and one rowid lookup per album. It took about 2 ms warm and 10 ms cold over
     * the 4,600 albums of the 144,000-file copy on 2026-11-14.
     *
     * @return Result<int>
     */
    public function countUnansweredAlbumTitles(string $libraryPath, int $connectionId): Result
    {
        $scope = PathScopeCondition::chunks([PathNormalizer::normalize($libraryPath)], [], PathScopeColumn::TitlePath)[0] ?? null;
        if ($scope === null || $connectionId < 1) {
            return Result::successWithInt(0, 'No album scope.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        /* sql-identifier: the scope is a PathScopeCondition fragment with every value bound */
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT COUNT(*) AS unanswered FROM media_titles mt'
            . ' WHERE (' . $scope->sql . ') AND mt.kind = :album_kind'
            . ' AND NOT EXISTS (SELECT 1 FROM mediamanager_titles s'
            . ' WHERE s.media_title_id = mt.id AND s.connection_id = :connection_id)'
            . ' AND NOT EXISTS (SELECT 1 FROM mediamanager_title_absences p WHERE p.media_title_id = mt.id)'
            . ' AND NOT EXISTS (SELECT 1 FROM scan_owed_work_items o'
            . " WHERE o.reason = 'media-manager-read' AND o.subject_path = mt.title_path AND o.attempts = 0)",
            $scope->bindings + [
                ':album_kind'    => [MediaKind::Music->titleKind(), SQLITE3_TEXT],
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
            ],
            'countUnansweredAlbumTitles',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        return Result::successWithInt(RowCast::int($fetchResult->getValue()['unanswered'] ?? 0), 'Counted unanswered albums.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every live media_titles row, for a force sync. Optionally filtered to rows whose
     * title_path starts with $directoryPrefix.
     *
     * @return array<int, MediaTitleRow>
     */
    public function findAllTitles(?string $directoryPrefix = null): array
    {
        return $this->queryTitles(needsSyncOnly: false, directoryPrefix: $directoryPrefix);
    }

    /**
     * The albums one Lidarr connection holds a row of, by title, with the artist and the release
     * group each was held under, as Lidarr and as MusicBrainz name them, or none when they cannot be
     * read.
     *
     * @return array<int, array{title_path: string, artist_id: int, artist_mbid: string, release_group: string}>
     */
    public function findHeldAlbums(int $connectionId): array
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT s.media_title_id, mt.title_path, s.artist_remote_id, s.musicbrainz_artist_id, s.musicbrainz_release_group_id
               FROM mediamanager_titles s
               JOIN media_titles mt ON mt.id = s.media_title_id
              WHERE s.connection_id = :connection_id',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'findHeldAlbums',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            $this->logger->warning('findHeldAlbums failed: ' . $rows->getMessage(), LogCategory::forClass(self::class));
            return [];
        }
        $held = [];
        foreach ($rows->getValue() as $row) {
            $held[RowCast::int($row['media_title_id'] ?? null)] = [
                'title_path'    => RowCast::string($row['title_path'] ?? null),
                'artist_id'     => RowCast::int($row['artist_remote_id'] ?? null),
                'artist_mbid'   => strtolower(trim(RowCast::string($row['musicbrainz_artist_id'] ?? null))),
                'release_group' => strtolower(trim(RowCast::string($row['musicbrainz_release_group_id'] ?? null))),
            ];
        }

        return $held;
    }

    /**
     * Every distinct local artist folder, which is the parent of each album title's path.
     *
     * {@see \App\Connections\Servarr\Resolution\LidarrArtistResolver} uses it to tell a Lidarr artist
     * whose `path` corresponds to something on disk from one whose does not, which orders its
     * track-file probe. It is streamed rather than fetched whole, because the album titles
     * are library-sized, 4,600 on a production server, while their distinct parents are
     * about 740, and only the parents are kept.
     *
     * The music title kind, `album`, is the music discriminator and the only music kind in
     * the schema. A music sub-kind widens here and nowhere else.
     *
     * @return array<string, true> normalized folder path to true
     */
    public function findMusicArtistFolders(): array
    {
        /** @var array<string, true> $folders */
        $folders = [];

        $result = $this->sqliteStatementRunner->fetchUntil(
            'SELECT DISTINCT title_path FROM media_titles WHERE kind = :album_kind',
            [':album_kind' => [MediaKind::Music->titleKind(), SQLITE3_TEXT]],
            'findMusicArtistFolders',
            function (array $row) use (&$folders): bool {
                $titlePath = RowCast::string($row['title_path'] ?? null);
                if ($titlePath !== '') {
                    $folders[PathNormalizer::normalize(dirname($titlePath))] = true;
                }
                return true;
            },
            LogCategory::forClass(self::class),
        );

        if ($result->isFailure()) {
            $this->logger->warning('findMusicArtistFolders failed: ' . $result->getMessage(), LogCategory::forClass(self::class));
            return [];
        }

        return $folders;
    }

    /**
     * The distinct MusicBrainz album artist id values the live files of each title carry in
     * their tags, keyed by title id. A value can hold several ids, as Picard writes `a / b`.
     *
     * It is the Lidarr resolver's tier T2 before the merge has written
     * `media_titles.musicbrainz_artist_id`, which a first scan does only after its media manager
     * passes. A failed read returns what it read, and the resolver's other tiers still run.
     *
     * @param list<int> $titleIds
     * @return array<int, list<string>>
     */
    public function findTagAlbumArtistIds(array $titleIds): array
    {
        $ids = array_values(array_unique(array_filter($titleIds, static fn(int $id): bool => $id > 0)));
        /** @var array<int, list<string>> $byTitle */
        $byTitle = [];
        foreach (array_chunk($ids, SettingsRegistry::PATH_SCOPE_CHUNK_MAX_ENTRIES) as $chunk) {
            $in = SqlBoundValues::of(array_values($chunk), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            // The join order is pinned from the title's items to its files to their tags,
            // so the read stays proportional to the titles asked about.
            $result = $this->sqliteStatementRunner->fetchAll(
                'SELECT DISTINCT mi.media_title_id AS title_id, mm.musicbrainz_album_artist_id AS artist_ids
                   FROM media_items mi
                  CROSS JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
                  CROSS JOIN mediainfo_music_tags mm ON mm.media_file_id = mf.id
                  WHERE mi.media_title_id IN (' . $in->sql . ')
                    AND COALESCE(mm.musicbrainz_album_artist_id, \'\') <> \'\'',
                $in->bindings,
                'findTagAlbumArtistIds',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                $this->logger->warning('findTagAlbumArtistIds failed: ' . $result->getMessage(), LogCategory::forClass(self::class));
                return $byTitle;
            }
            foreach ($result->getValue() as $row) {
                $titleId = RowCast::int($row['title_id'] ?? null);
                $value = RowCast::string($row['artist_ids'] ?? null);
                if ($titleId > 0 && $value !== '') {
                    $byTitle[$titleId][] = $value;
                }
            }
        }

        return $byTitle;
    }

    // Writes.

    /**
     * Updates media_titles.title_path after a title folder was moved or renamed on disk, so
     * this app's record follows the folder as
     * {@see \App\Connections\Servarr\Updates\ServarrProcessor::syncTitleFolderPath()} pushes the
     * new path to Servarr.
     *
     * @return Result<int> Rows affected.
     */
    public function updateTitlePathById(int $id, string $newTitlePath, string $now): Result
    {
        return $this->recordedAsTabularr(fn(): Result => $this->writeTitlePathById($id, $newTitlePath, $now), 'updateTitlePathById');
    }

    /**
     * The write of {@see updateTitlePathById()}.
     *
     * @return Result<int> Rows affected.
     */
    private function writeTitlePathById(int $id, string $newTitlePath, string $now): Result
    {
        $stmt = $this->db->prepare('UPDATE media_titles SET title_path = :title_path, updated_at = :updated_at WHERE id = :id');
        if ($stmt === false) {
            return Result::databaseFailure(sprintf(
                'updateTitlePathById prepare failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            ))->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':title_path', PathNormalizer::normalize($newTitlePath), SQLITE3_TEXT);
        $stmt->bindValue(':updated_at', $now, SQLITE3_TEXT);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'updateTitlePathById', LogCategory::forClass(self::class)) === false) {
            return Result::databaseFailure(sprintf(
                'updateTitlePathById execute failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        $rowsAffected = $this->db->changes();
        $this->logger->debug('Updated media_titles.title_path id=' . $id . ' → ' . LogText::path($newTitlePath), LogCategory::forClass(self::class));

        return Result::successWithInt($rowsAffected);
    }

    /**
     * Re-roots every album title below a moved artist folder in one bounded write. An album whose new
     * folder another title holds keeps its path and is logged as an error, and the others move.
     *
     * @return Result<int> Rows affected.
     */
    public function updateAlbumTitlePathsUnderFolder(
        string $oldFolder,
        string $newFolder,
        string $now,
    ): Result {
        $old = rtrim(PathNormalizer::normalize($oldFolder), '/');
        $new = rtrim(PathNormalizer::normalize($newFolder), '/');
        if ($old === '' || $new === '' || PathNormalizer::equalsOnDisk($old, $new)) {
            return Result::successWithInt(0);
        }

        return $this->recordedAsTabularr(fn(): Result => $this->writeAlbumTitlePathsUnderFolder($old, $new, $now), 'updateAlbumTitlePathsUnderFolder');
    }

    /**
     * The write of {@see updateAlbumTitlePathsUnderFolder()}, with both folders normalized.
     *
     * @return Result<int> Rows affected.
     */
    private function writeAlbumTitlePathsUnderFolder(string $old, string $new, string $now): Result
    {
        $stmt = $this->db->prepare(
            "UPDATE OR IGNORE media_titles
                SET title_path = :new_prefix || substr(title_path, length(:old_prefix) + 1),
                    updated_at = :updated_at
              WHERE kind = :album_kind
                AND title_path >= :lower
                AND title_path < :upper",
        );
        if ($stmt === false) {
            return Result::databaseFailure(sprintf(
                'updateAlbumTitlePathsUnderFolder prepare failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        $stmt->bindValue(':album_kind', MediaKind::Music->titleKind(), SQLITE3_TEXT);
        $stmt->bindValue(':new_prefix', $new, SQLITE3_TEXT);
        $stmt->bindValue(':old_prefix', $old, SQLITE3_TEXT);
        $stmt->bindValue(':updated_at', $now, SQLITE3_TEXT);
        $stmt->bindValue(':lower', $old . '/', SQLITE3_TEXT);
        $stmt->bindValue(':upper', $old . '0', SQLITE3_TEXT);

        if ($this->sqliteStatementRunner->executeWrite(
            $stmt,
            'updateAlbumTitlePathsUnderFolder',
            LogCategory::forClass(self::class),
        ) === false) {
            return Result::databaseFailure(sprintf(
                'updateAlbumTitlePathsUnderFolder execute failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        $rowsAffected = $this->db->changes();
        $this->logger->debug(sprintf(
            'Updated %s: %s → %s',
            CountFormatter::withNoun($rowsAffected, 'album title path', 'album title paths'),
            $old,
            $new,
        ), LogCategory::forClass(self::class));

        return Result::successWithInt($rowsAffected);
    }

    /**
     * Runs a write of title folders and names it Tabularr's in the Title History with the run this
     * process belongs to, so the folder row a task such as Rename Title Folders to Match Media
     * Manager writes leads to the run's log. The trigger's own row names no run.
     *
     * @param callable(): Result<int> $write
     * @return Result<int>
     */
    private function recordedAsTabularr(callable $write, string $context): Result
    {
        return $this->transactions->runSavepoint(fn(): Result => TitleHistory::recordOn($this->sqliteStatementRunner, TitleChangeCause::tabularr(), $write), $context);
    }

    /**
     * Upserts the mediamanager_entries satellite carrying this connection's Servarr-owned data,
     * being the remote id, title, release_date and duration. The merge materializes the
     * canonical entry descriptive columns, so nothing here writes to those, and `air_date`
     * maps to `release_date`.
     *
     * `$createIdentity` decides who may mint a volume or entry with no file. Sonarr passes
     * true and everything else leaves it false.
     *
     * With it false this matches only: an episode or track the app holds no file for is
     * skipped, and the entry appears later when a scan creates it through
     * {@see \App\Library\Identity\MediaItemIdentityResolver::resolveItemIdForEntries()}.
     *
     * With it true the volume and entry are found or created, so an unaired or
     * not-yet-downloaded episode becomes a real file-less `media_entries` row. That is what
     * makes the Entries Missing and Completion columns mean anything, because they are
     * computed as `title_entries` minus `title_filled`; see
     * {@see \App\MediaTable\Fields\CalculatedFieldCatalog}. While `media_entries` could hold only
     * entries that had files, every title in the library reported 0 missing and 100%
     * complete.
     *
     * Creating these rows leaves unreachable series entries behind, tens of thousands of them measured,
     * unless the purge can reach them. `purgeFileIds()` widens its candidate set to the
     * file-less entries and volumes of the titles in scope; see docs/MEDIA_IDENTITY.md, "The
     * candidate set is the scope". They are reaped with everything else.
     *
     * Music matches only. A Lidarr discography would mint an entry for every track of every
     * album the artist released, which is a much larger dataset than the episodes of a
     * followed show.
     *
     * The row keeps `season` and `episode` as the media manager's own numbers, which the
     * canonical volume and entry are found by.
     *
     * @param array<string, mixed> $data Keys: remote_id, season, episode, name,
     *                                    duration, air_date, monitored, absolute_number, summary,
     *                                    musicbrainz_track_id, musicbrainz_recording_id, explicit,
     *                                    remote_file_id (Sonarr's episodeFileId, 0 for none)
     * @param bool $createIdentity Whether a missing canonical volume or entry may be created.
     * @return int The entry whose row changed, or 0 when none did.
     */
    public function upsertEpisode(int $mediaTitleId, int $connectionId, array $data, string $now, bool $createIdentity = false): int
    {
        $season = isset($data['season']) ? Cast::toInt($data['season']) : null;
        $episode = isset($data['episode']) ? Cast::toInt($data['episode']) : null;

        if ($season === null || $episode === null || $connectionId < 1 || $mediaTitleId < 1) {
            return 0;
        }

        $volumeId = $createIdentity
            ? $this->mediaIdentityRepository->findOrCreateMediaVolume($mediaTitleId, $season, $now)
            : $this->findVolumeId($mediaTitleId, $season);
        if ($volumeId < 1) {
            return 0;
        }
        $entryId = $createIdentity
            ? ($this->mediaIdentityRepository->findOrCreateMediaEntry($mediaTitleId, $volumeId, $episode, $now) ?? 0)
            : $this->findEntryId($volumeId, $episode);
        if ($entryId < 1) {
            return 0;
        }
        $written = $this->writeEntryRow($entryId, $connectionId, ['volume_number' => $season, 'entry_number' => $episode] + $data, $now);
        if ($written === null) {
            return 0;
        }

        if ($createIdentity) {
            $absoluteNumber = isset($data['absolute_number'])
                ? Cast::toIntOrNull($data['absolute_number'])
                : null;
            $write = $this->mediaIdentityRepository->setMediaEntryAbsoluteNumber(
                $entryId,
                $absoluteNumber !== null && $absoluteNumber > 0 ? $absoluteNumber : null,
                false,
            );
            if ($write->isFailure()) {
                $this->logger->warning($write->getMessage(), LogCategory::forClass(self::class));
            }
        }

        return $written > 0 ? $entryId : 0;
    }

    /**
     * Upserts a Lidarr track's row onto an entry the caller already resolved, the track of the
     * file Lidarr links to it. Never creates identity.
     *
     * @param array<string, mixed> $data the keys {@see upsertEpisode()} takes, without season or episode,
     *                                    and the track's own disc and track numbers as volume_number and entry_number
     * @return int|null The rows written, 0 for a row that already held the data, or null when the write failed.
     */
    public function upsertTrack(int $mediaEntryId, int $connectionId, array $data, string $now): ?int
    {
        if ($mediaEntryId < 1 || $connectionId < 1) {
            return null;
        }

        return $this->writeEntryRow($mediaEntryId, $connectionId, $data, $now);
    }

    /**
     * The entry each of an album's live files sits on, keyed by the remote file id the
     * connection gave the file. A file on more than one entry, or on none, is left out.
     *
     * @return array<string, int>
     */
    public function trackEntryIdsByRemoteFileId(int $mediaTitleId, int $connectionId): array
    {
        $result = $this->sqliteStatementRunner->fetchAll(
            'SELECT mmf.remote_file_id AS remote_file_id, MIN(mei.media_entry_id) AS entry_id
               FROM media_items mi
               JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
               JOIN mediamanager_files mmf ON mmf.media_file_id = mf.id AND mmf.connection_id = :connection_id
               JOIN media_entry_items mei ON mei.media_item_id = mi.id
              WHERE mi.media_title_id = :title_id
              GROUP BY mmf.remote_file_id
             HAVING COUNT(DISTINCT mei.media_entry_id) = 1',
            [':title_id' => [$mediaTitleId, SQLITE3_INTEGER], ':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'trackEntryIdsByRemoteFileId',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return [];
        }
        $entries = [];
        foreach ($result->getValue() as $row) {
            $entries[Cast::toString($row['remote_file_id'] ?? '')] = Cast::toInt($row['entry_id'] ?? 0);
        }

        return $entries;
    }

    /**
     * Deletes a connection's rows on an album's entries that a complete track pass did not
     * write, such as a track an earlier number join left behind.
     *
     * @param list<int> $writtenEntryIds
     * @return int the rows deleted
     */
    public function deleteTrackRowsExcept(int $mediaTitleId, int $connectionId, array $writtenEntryIds): int
    {
        $bindings = [':title_id' => [$mediaTitleId, SQLITE3_INTEGER], ':connection_id' => [$connectionId, SQLITE3_INTEGER]];
        $keep = '';
        if ($writtenEntryIds !== []) {
            $in = SqlFragment::placeholders(array_values(array_unique($writtenEntryIds)), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            $bindings += $in->bindings;
            $keep = ' AND media_entry_id NOT IN (' . $in->sql . ')';
        }
        /* sql-identifier: the kept ids are a run of bound placeholders */
        $deleted = $this->sqliteStatementRunner->execute(
            'DELETE FROM mediamanager_entries
              WHERE connection_id = :connection_id
                AND media_entry_id IN (SELECT id FROM media_entries WHERE media_title_id = :title_id)' . $keep,
            $bindings,
            'deleteTrackRowsExcept',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);

        return $deleted->isSuccess() ? $deleted->getValue() : 0;
    }

    /**
     * Takes the record of a file off each episode row of a title that the connection lists no longer,
     * after a read of its whole episode list, so no row still claims a file the connection has on
     * another episode by now, see {@see \App\MediaManager\SonarrFilePlacement}.
     *
     * @param list<string> $listed The `<season>:<episode>` of every episode the connection lists.
     * @return Result<list<int>> The entries whose rows lost a record.
     */
    public function dropFileRecordsExcept(int $mediaTitleId, int $connectionId, array $listed, string $now): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT mme.id, mme.media_entry_id, mme.volume_number, mme.entry_number
               FROM media_entries me
              CROSS JOIN mediamanager_entries mme ON mme.media_entry_id = me.id AND mme.connection_id = :connection_id
              WHERE me.media_title_id = :title_id AND mme.remote_file_id IS NOT NULL',
            [':title_id' => [$mediaTitleId, SQLITE3_INTEGER], ':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'the episodes whose rows name a file record',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $held = array_fill_keys($listed, true);
        $gone = [];
        foreach ($rows->getValue() as $row) {
            if (!isset($held[RowCast::int($row['volume_number'] ?? null) . ':' . RowCast::int($row['entry_number'] ?? null)])) {
                $gone[RowCast::int($row['id'] ?? null)] = RowCast::int($row['media_entry_id'] ?? null);
            }
        }
        foreach (array_chunk(array_keys($gone), SettingsRegistry::CONNECTION_CLEAR_ROW_CHUNK) as $ids) {
            $in = SqlFragment::placeholders($ids, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            /* sql-identifier: the ids are a run of bound placeholders */
            $dropped = $this->sqliteStatementRunner->execute(
                'UPDATE mediamanager_entries SET remote_file_id = NULL, updated_at = :now WHERE id IN (' . $in->sql . ')',
                $in->bindings + [':now' => [$now, SQLITE3_TEXT]],
                'drop the file records of episodes no longer listed',
                LogCategory::forClass(self::class),
            );
            if ($dropped->isFailure()) {
                return $dropped;
            }
        }

        return Result::successWithArray(array_values($gone), 'File records of episodes no longer listed dropped.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the file rows of one connection for the live files of a title that the connection
     * no longer lists, after a read of the title that listed `$listedFileIds` whole. A file whose
     * record Sonarr dropped while the file stays on disk is then one Sonarr does not manage, so its
     * own file name is its evidence again. A row whose file record the connection still lists stays,
     * because the connection keeps a record's ID when it renames or moves the file, and the library
     * scan sees the new path only later. Only `mediamanager_files` rows go, and the file's
     * `media_files` row and the title's identity chain stay.
     *
     * @param list<int> $listedFileIds The media file ids of the files the connection listed.
     * @param list<string> $listedRecordIds The ids of every file record the connection listed.
     * @return Result<list<int>> The media file ids whose rows were deleted.
     */
    public function deleteFileRowsOfTitleExcept(int $mediaTitleId, int $connectionId, array $listedFileIds, array $listedRecordIds = []): Result
    {
        $bindings = [':title_id' => [$mediaTitleId, SQLITE3_INTEGER], ':connection_id' => [$connectionId, SQLITE3_INTEGER]];
        $keep = '';
        $allocator = new SqlPlaceholderAllocator();
        if ($listedFileIds !== []) {
            $in = SqlFragment::placeholders(array_values(array_unique($listedFileIds)), $allocator, SQLITE3_INTEGER);
            $bindings += $in->bindings;
            $keep = ' AND mmf.media_file_id NOT IN (' . $in->sql . ')';
        }
        if ($listedRecordIds !== []) {
            $records = SqlFragment::placeholders(array_values(array_unique($listedRecordIds)), $allocator, SQLITE3_TEXT);
            $bindings += $records->bindings;
            $keep .= ' AND COALESCE(mmf.remote_file_id, \'\') NOT IN (' . $records->sql . ')';
        }
        /* sql-identifier: the listed ids are runs of bound placeholders */
        $found = $this->sqliteStatementRunner->fetchAll(
            'SELECT mmf.media_file_id AS media_file_id
               FROM mediamanager_files mmf
               JOIN media_files mf ON mf.id = mmf.media_file_id AND mf.deleted_at IS NULL
               JOIN media_items mi ON mi.id = mf.media_item_id
              WHERE mi.media_title_id = :title_id AND mmf.connection_id = :connection_id' . $keep,
            $bindings,
            'deleteFileRowsOfTitleExcept read',
            LogCategory::forClass(self::class),
        );
        if ($found->isFailure()) {
            return Result::databaseFailure($found->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $dropped = array_values(array_map(static fn(array $row): int => RowCast::int($row['media_file_id'] ?? null), $found->getValue()));
        if ($dropped === []) {
            return Result::successWithArray([], 'The connection lists every file of the title it has a row for.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $ids = SqlFragment::placeholders($dropped, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        /* sql-identifier: the dropped ids are a run of bound placeholders */
        $deleted = $this->sqliteStatementRunner->execute(
            'DELETE FROM mediamanager_files WHERE connection_id = :connection_id AND media_file_id IN (' . $ids->sql . ')',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]] + $ids->bindings,
            'deleteFileRowsOfTitleExcept',
            LogCategory::forClass(self::class),
        );
        if ($deleted->isFailure()) {
            return Result::databaseFailure($deleted->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray($dropped, sprintf('Deleted the rows of %s the connection no longer lists.', CountFormatter::withNoun(count($dropped), 'file', 'files')), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes one entry's row for a connection, interning its overview in the caller's
     * transaction. Returns null when any step failed, which it has logged. A row whose values
     * all equal the stored ones is not written, so a repeat read keeps its stamps and answers 0.
     *
     * @param array<string, mixed> $data
     */
    private function writeEntryRow(int $entryId, int $connectionId, array $data, string $now): ?int
    {
        // The caller's transaction holds the interned overview and the row together.
        $summaryId = SharedStrings::intern(
            $this->sqliteStatementRunner,
            SharedStrings::KIND_OVERVIEW,
            isset($data['summary']) ? Cast::toStringOrNull($data['summary']) : null,
        )->log($this->resultHandler, __METHOD__);
        if ($summaryId->isFailure()) {
            return null;
        }

        /* sql-identifier: UpsertChangeGuard assigns literal column names */
        $stmt = $this->db->prepare(
            'INSERT INTO mediamanager_entries
                (media_entry_id, connection_id, service, remote_id, volume_number, entry_number, title, release_date, duration,
                 monitored, absolute_number, summary_id,
                 musicbrainz_track_id, musicbrainz_recording_id, explicit,
                 remote_updated_at, created_at, updated_at, remote_file_id)
             VALUES (:mid, :conn, (SELECT type FROM connections WHERE id = :conn AND type IN (' . ConnectionRole::MediaManager->sqlLiteral() . ')), :seid,
                 :volume_number, :entry_number, :title,
                 :release_date, :duration, :monitored, :absnum, :summary_id,
                 :ftid, :frid, :explicit, :sua, :now, :now, :remote_file_id)
             ON CONFLICT(media_entry_id, connection_id) DO UPDATE ' . UpsertChangeGuard::set(
                'mediamanager_entries',
                UpsertChangeGuard::incoming([
                    'remote_id', 'volume_number', 'entry_number', 'title', 'release_date', 'duration', 'monitored', 'absolute_number',
                    'summary_id', 'musicbrainz_track_id', 'musicbrainz_recording_id', 'explicit', 'remote_file_id',
                ]),
                self::CHANGED_ROW_STAMP,
            ),
        );
        if ($stmt === false) {
            $this->logger->error('upsertEpisode(satellite) prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return null;
        }
        $stmt->bindValue(':mid', $entryId, SQLITE3_INTEGER);
        $stmt->bindValue(':conn', $connectionId, SQLITE3_INTEGER);
        SqliteBinder::bindIntOrNull($stmt, ':seid', isset($data['remote_id']) ? Cast::toInt($data['remote_id']) : null);
        SqliteBinder::bindIntOrNull($stmt, ':volume_number', Cast::toIntOrNull($data['volume_number'] ?? null));
        SqliteBinder::bindIntOrNull($stmt, ':entry_number', Cast::toIntOrNull($data['entry_number'] ?? null));
        SqliteBinder::bindTextOrNull($stmt, ':title', isset($data['name']) ? Cast::toStringOrNull($data['name']) : null);
        SqliteBinder::bindTextOrNull($stmt, ':release_date', isset($data['air_date']) ? Cast::toStringOrNull($data['air_date']) : null);
        SqliteBinder::bindFloatOrNull($stmt, ':duration', Cast::toFloatOrNull($data['duration'] ?? null));
        SqliteBinder::bindBoolAsIntOrNull($stmt, ':monitored', isset($data['monitored']) ? (bool) $data['monitored'] : null);
        SqliteBinder::bindIntOrNull($stmt, ':absnum', isset($data['absolute_number']) ? Cast::toInt($data['absolute_number']) : null);
        SqliteBinder::bindIntOrNull($stmt, ':summary_id', $summaryId->getValue());
        // Music-only entry columns. They are NULL for a Sonarr or Radarr episode and the
        // Lidarr track sync populates them.
        SqliteBinder::bindTextOrNull($stmt, ':ftid', isset($data['musicbrainz_track_id']) ? Cast::toStringOrNull($data['musicbrainz_track_id']) : null);
        SqliteBinder::bindTextOrNull($stmt, ':frid', isset($data['musicbrainz_recording_id']) ? Cast::toStringOrNull($data['musicbrainz_recording_id']) : null);
        SqliteBinder::bindBoolAsIntOrNull($stmt, ':explicit', isset($data['explicit']) ? (bool) $data['explicit'] : null);
        // The record of the file Sonarr has on the episode, NULL for an episode with no file and for a track.
        SqliteBinder::bindIntOrNull($stmt, ':remote_file_id', Cast::toInt($data['remote_file_id'] ?? null) > 0 ? Cast::toInt($data['remote_file_id'] ?? null) : null);
        $stmt->bindValue(':sua', $now, SQLITE3_TEXT);
        $stmt->bindValue(':now', $now, SQLITE3_TEXT);
        $written = $this->sqliteStatementRunner->executePreparedWrite($stmt, 'upsertEpisode(satellite)', LogCategory::forClass(self::class));
        if ($written->isFailure()) {
            $this->logger->error('Failed upsertEpisode(satellite): ' . $written->getMessage(), LogCategory::forClass(self::class));
            return null;
        }

        return $written->getValue();
    }

    /**
     * Upserts the mediamanager_volumes satellite row for a (media_volume, connection) pair,
     * carrying the season-level `monitored` from the Sonarr series payload, the season's own
     * number, and Sonarr's figures of it, which a Lidarr disc has none of. It never creates a
     * canonical media_volumes row, because the caller passes only ids that exist, and it writes an
     * existing row only when a value changed. It answers whether it wrote one.
     *
     * @param array{volume_number?: int|null, episode_file_count?: int|null, total_episode_count?: int|null, size_on_disk?: int|null} $figures
     */
    public function upsertVolume(int $mediaVolumeId, int $connectionId, ?bool $monitored, string $now, array $figures = []): bool
    {
        if ($mediaVolumeId < 1 || $connectionId < 1) {
            return false;
        }
        /* sql-identifier: UpsertChangeGuard assigns literal column names */
        $stmt = $this->db->prepare(
            'INSERT INTO mediamanager_volumes
                (media_volume_id, connection_id, service, monitored, volume_number, episode_file_count, total_episode_count, size_on_disk, created_at, updated_at)
             VALUES (:g, :conn, (SELECT type FROM connections WHERE id = :conn AND type IN (' . ConnectionRole::MediaManager->sqlLiteral() . ')),
                 :monitored, :volume_number, :episode_file_count, :total_episode_count, :size_on_disk, :now, :now)
             ON CONFLICT(media_volume_id, connection_id) DO UPDATE '
                . UpsertChangeGuard::set('mediamanager_volumes', UpsertChangeGuard::incoming(['monitored', 'volume_number', 'episode_file_count', 'total_episode_count', 'size_on_disk'])),
        );
        if ($stmt === false) {
            $this->logger->error('upsertVolume prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return false;
        }
        $stmt->bindValue(':g', $mediaVolumeId, SQLITE3_INTEGER);
        $stmt->bindValue(':conn', $connectionId, SQLITE3_INTEGER);
        SqliteBinder::bindBoolAsIntOrNull($stmt, ':monitored', $monitored);
        foreach (['volume_number', 'episode_file_count', 'total_episode_count', 'size_on_disk'] as $figure) {
            SqliteBinder::bindIntOrNull($stmt, ':' . $figure, $figures[$figure] ?? null);
        }
        $stmt->bindValue(':now', $now, SQLITE3_TEXT);
        $written = $this->sqliteStatementRunner->executePreparedWrite($stmt, 'upsertVolume', LogCategory::forClass(self::class));
        if ($written->isFailure()) {
            $this->logger->error('Failed upsertVolume: ' . $written->getMessage(), LogCategory::forClass(self::class));
            return false;
        }

        return $written->getValue() > 0;
    }

    /**
     * The existing media_volumes id for ($mediaTitleId, $season) on the title's own edition, which
     * is the one Sonarr and Lidarr read, or 0 when none exists. It
     * is a pure lookup, because creation is the caller's explicit choice, made by passing
     * `$createIdentity` to {@see upsertEpisode()} or by the Sonarr branch of the seasons
     * sync. Every other caller matches only.
     */
    public function findVolumeId(int $mediaTitleId, int $season): int
    {
        $fetch = $this->sqliteStatementRunner->fetchOne(
            "SELECT id FROM media_volumes WHERE media_title_id = :t AND number = :n AND edition = ''",
            [':t' => [$mediaTitleId, SQLITE3_INTEGER], ':n' => [$season, SQLITE3_INTEGER]],
            'findVolumeId',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure() || $fetch->getValue() === null) {
            return 0;
        }
        return RowCast::int($fetch->getValue()['id'] ?? null);
    }

    /**
     * The media_volumes id for ($mediaTitleId, $season), creating the row when absent.
     *
     * The Sonarr seasons sync alone uses it. It is kept here rather than reached for from
     * {@see MediaIdentityRepository} in the sync service, so the Servarr domain keeps one
     * door to the schema.
     */
    public function findOrCreateVolumeId(int $mediaTitleId, int $season, string $now): int
    {
        if ($mediaTitleId < 1) {
            return 0;
        }

        return $this->mediaIdentityRepository->findOrCreateMediaVolume($mediaTitleId, $season, $now);
    }

    /**
     * Finds the media_entries row for ($volumeId, $number), or 0 when the app holds no such
     * entry. It is a pure lookup and the match-only half of {@see upsertEpisode()}, used by
     * every caller that must not mint identity for an episode or track with no local file,
     * music above all.
     */
    private function findEntryId(int $volumeId, int $number): int
    {
        $fetch = $this->sqliteStatementRunner->fetchOne(
            'SELECT id FROM media_entries WHERE media_volume_id = :g AND number = :n',
            [':g' => [$volumeId, SQLITE3_INTEGER], ':n' => [$number, SQLITE3_INTEGER]],
            'findEntryId',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure() || $fetch->getValue() === null) {
            return 0;
        }

        return RowCast::int($fetch->getValue()['id'] ?? null);
    }


    /**
     * The stored name of each tag of one connection, by the id the media manager gives it. Empty
     * when the read failed, which is logged.
     *
     * @return array<int, string>
     */
    public function mediaTagNames(int $connectionId): array
    {
        return $this->namesByRemoteId(
            'SELECT remote_tag_id AS remote_id, name FROM mediamanager_tags WHERE connection_id = :connection_id',
            $connectionId,
            'mediaTagNames',
        );
    }

    /**
     * The stored name of each custom format of one connection, by the id the media manager gives
     * it. Empty when the read failed, which is logged.
     *
     * @return array<int, string>
     */
    public function customFormatNames(int $connectionId): array
    {
        return $this->namesByRemoteId(
            'SELECT remote_id, name FROM mediamanager_custom_formats WHERE connection_id = :connection_id',
            $connectionId,
            'customFormatNames',
        );
    }

    /**
     * @param literal-string $sql a query of `remote_id` and `name` by `:connection_id`
     * @return array<int, string>
     */
    private function namesByRemoteId(string $sql, int $connectionId, string $context): array
    {
        /* sql-identifier: a literal query of the two callers above */
        $fetch = $this->sqliteStatementRunner->fetchAll($sql, [':connection_id' => [$connectionId, SQLITE3_INTEGER]], $context, LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
        if ($fetch->isFailure()) {
            return [];
        }
        $names = [];
        foreach ($fetch->getValue() as $row) {
            $names[Cast::toInt($row['remote_id'] ?? 0)] = RowCast::string($row['name'] ?? null);
        }

        return $names;
    }

    /**
     * Upserts the mediamanager_tags rows of one connection, whose `service` is the
     * connection's type.
     *
     * A failed write stops at that tag and returns the failure, so a caller that prunes the
     * catalog afterwards can roll back rather than prune against a catalog that did not update.
     * Every catalog name passes through here, and a tag that holds its name already is not written
     * again. This is where a new name for a linked tag id logs the one warning that its link is
     * held, as {@see HeldTagLink} says.
     *
     * @param array<int, array<string, mixed>> $tags
     * @return Result<int> tags written
     */
    public function upsertMediaTags(int $connectionId, array $tags): Result
    {
        $heldBefore = $this->heldTagLinks($connectionId);
        $stmt = $this->db->prepare(
            'INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name)
             VALUES (:connection_id, (SELECT type FROM connections WHERE id = :connection_id AND type IN (' . ConnectionRole::MediaManager->sqlLiteral() . ')), :remote_tag_id, :name)
             ON CONFLICT(connection_id, remote_tag_id)
             DO UPDATE SET name = excluded.name
             WHERE mediamanager_tags.name IS NOT excluded.name',
        );
        if ($stmt === false) {
            return Result::databaseFailure('upsertMediaTags prepare failed: ' . $this->db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        $written = 0;
        foreach ($tags as $tag) {
            $id = isset($tag['id']) ? Cast::toInt($tag['id']) : 0;
            $name = trim(Cast::toString($tag['label'] ?? ''));
            if ($id <= 0 || $name === '') {
                continue;
            }

            $stmt->bindValue(':connection_id', $connectionId, SQLITE3_INTEGER);
            $stmt->bindValue(':remote_tag_id', (string) $id, SQLITE3_TEXT);
            $stmt->bindValue(':name', $name, SQLITE3_TEXT);
            if ($this->sqliteStatementRunner->executeWrite($stmt, 'upsertMediaTags', LogCategory::forClass(self::class)) === false) {
                return Result::databaseFailure(sprintf(
                    'The tag %s of connection %d could not be written: %s',
                    LogText::name($name),
                    $connectionId,
                    $this->db->lastErrorMsg(),
                ))->withCategory(LogCategory::forClass(self::class));
            }
            $written++;
        }
        if ($heldBefore !== null) {
            $this->warnOfNewlyHeldTagLinks($connectionId, $heldBefore);
        }

        return Result::successWithInt($written, sprintf('%s written for connection %d.', CountFormatter::withNoun($written, 'tag', 'tags'), $connectionId), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Each held tag link of one connection by mapping id, or null when they could not be read,
     * which the runner logged.
     *
     * @return array<int, array{tag: string, connection: string, key: string, kept: string, app: string, empty: bool}>|null
     */
    private function heldTagLinks(int $connectionId): ?array
    {
        /* sql-identifier: HeldTagLink builds the held test from the literal alias it is given */
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT m.id, t.label, c.name AS connection_name, m.remote_key, m.remote_name, '
                . HeldTagLink::columnsSql('m') . '
               FROM tag_mappings m
               JOIN tags t ON t.id = m.tag_id
               JOIN connections c ON c.id = m.connection_id
              WHERE m.connection_id = :connection_id AND ' . HeldTagLink::isHeldSql('m'),
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'held tag links',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            return null;
        }

        $held = [];
        foreach ($rows->getValue() as $row) {
            $held[RowCast::int($row['id'] ?? null)] = [
                'tag' => RowCast::string($row['label'] ?? null),
                'connection' => RowCast::string($row['connection_name'] ?? null),
                'key' => RowCast::string($row['remote_key'] ?? null),
                'kept' => RowCast::string($row['remote_name'] ?? null),
                'app' => RowCast::string($row['app_name'] ?? null),
                'empty' => RowCast::bool($row['app_empty'] ?? null),
            ];
        }

        return $held;
    }

    /**
     * Logs one warning for each link held now that was not held under the same name before, so a
     * new name reads once in Events however often the catalog is written.
     *
     * @param array<int, array{tag: string, connection: string, key: string, kept: string, app: string, empty: bool}> $before
     */
    private function warnOfNewlyHeldTagLinks(int $connectionId, array $before): void
    {
        foreach ($this->heldTagLinks($connectionId) ?? [] as $mappingId => $link) {
            if (($before[$mappingId]['app'] ?? null) === $link['app']) {
                continue;
            }
            $this->logger->warning(
                HeldTagLink::message($link['tag'], $link['connection'], $link['key'], $link['app'], $link['kept'], $link['empty']),
                LogCategory::forClass(HeldTagLink::class),
            );
        }
    }

    /**
     * Records whether a tag refresh read the connection's app with no tags at all, which counts
     * one more answer in a row, or with tags, which ends the row. The answer that makes the
     * count reach {@see HeldTagLink::EMPTY_ANSWERS_BEFORE_HOLD} holds each link to one of the
     * app's tag numbers and logs the one warning for each, as a prune that empties a number does.
     *
     * @return Result<int> rows written
     */
    public function recordTagCatalogAnswer(int $connectionId, bool $empty): Result
    {
        if (!$empty) {
            return $this->sqliteStatementRunner->execute(
                'DELETE FROM mediamanager_empty_tag_catalogs WHERE connection_id = :connection_id',
                [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
                'end the row of empty tag catalog answers',
                LogCategory::forClass(self::class),
            );
        }

        $heldBefore = $this->heldTagLinks($connectionId);
        $counted = $this->sqliteStatementRunner->execute(
            'INSERT INTO mediamanager_empty_tag_catalogs (connection_id, answers, answered_at)
             VALUES (:connection_id, 1, :now)
             ON CONFLICT(connection_id) DO UPDATE SET answers = answers + 1, answered_at = excluded.answered_at',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':now' => [DbClock::now(), SQLITE3_TEXT]],
            'count an empty tag catalog answer',
            LogCategory::forClass(self::class),
        );
        if ($counted->isSuccess() && $heldBefore !== null) {
            $this->warnOfNewlyHeldTagLinks($connectionId, $heldBefore);
        }

        return $counted;
    }

    /**
     * Drops the tag catalog rows of one connection whose ids its app no longer answers with.
     *
     * An empty `$keepIds` empties the connection's catalog, which is what an app with no
     * tags answers. A linked tag number that leaves a catalog that still lists other tags logs
     * the one warning that its link is held, as {@see HeldTagLink} says.
     *
     * @param list<string> $keepIds
     * @return Result<int> rows deleted
     */
    public function pruneMediaTags(int $connectionId, array $keepIds): Result
    {
        $heldBefore = $this->heldTagLinks($connectionId);
        $bindings = [':connection_id' => [$connectionId, SQLITE3_INTEGER]];
        $placeholders = [];
        foreach (array_values($keepIds) as $index => $id) {
            $placeholder = ':keep' . $index;
            $placeholders[] = $placeholder;
            $bindings[$placeholder] = [$id, SQLITE3_TEXT];
        }
        $keepSql = $placeholders === []
            ? ''
            : ' AND remote_tag_id NOT IN (' . implode(', ', $placeholders) . ')';

        /* sql-identifier: a run of named placeholders, one per bound tag id */
        $pruned = $this->sqliteStatementRunner->execute(
            'DELETE FROM mediamanager_tags WHERE connection_id = :connection_id' . $keepSql,
            $bindings,
            'pruneMediaTags',
            LogCategory::forClass(self::class),
        );
        // A linked tag number that left the catalog holds its link, as a new name does.
        if ($pruned->isSuccess() && $pruned->getValue() > 0 && $heldBefore !== null) {
            $this->warnOfNewlyHeldTagLinks($connectionId, $heldBefore);
        }

        return $pruned;
    }

    /**
     * Writes `roles_json` for each tag of one connection named in `$rolesByTagId`, and only
     * where the encoded roles differ, so a refresh that finds nothing new writes no row.
     *
     * @param array<array-key, array<string, list<array{id: int, name: string}>>> $rolesByTagId remote tag id to settings by `RemoteTagRole` value
     * @return Result<int> rows changed
     */
    public function writeMediaTagRoles(int $connectionId, array $rolesByTagId): Result
    {
        $stmt = $this->db->prepare(
            'UPDATE mediamanager_tags SET roles_json = :roles_json
              WHERE connection_id = :connection_id AND remote_tag_id = :remote_tag_id AND roles_json IS NOT :roles_json',
        );
        if ($stmt === false) {
            return Result::databaseFailure('writeMediaTagRoles prepare failed: ' . $this->db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        $changed = 0;
        foreach ($rolesByTagId as $tagId => $roles) {
            $encoded = Json::encodeValue($roles === [] ? new \stdClass() : $roles);
            if ($encoded === null) {
                return Result::invalidArgumentFailure(sprintf('The roles of tag %s could not be encoded.', $tagId), LogLevel::Error)
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $stmt->bindValue(':roles_json', $encoded, SQLITE3_TEXT);
            $stmt->bindValue(':connection_id', $connectionId, SQLITE3_INTEGER);
            $stmt->bindValue(':remote_tag_id', (string) $tagId, SQLITE3_TEXT);
            if ($this->sqliteStatementRunner->executeWrite($stmt, 'writeMediaTagRoles', LogCategory::forClass(self::class)) === false) {
                return Result::databaseFailure(sprintf(
                    'The roles of tag %s of connection %d could not be written: %s',
                    $tagId,
                    $connectionId,
                    $this->db->lastErrorMsg(),
                ))->withCategory(LogCategory::forClass(self::class));
            }
            $changed += $this->db->changes();
        }

        return Result::successWithInt($changed, sprintf('%s changed for connection %d.', CountFormatter::withNoun($changed, 'tag role row', 'tag role rows'), $connectionId), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Makes the stored auto tagging rules of one connection equal `$rules`.
     *
     * An unchanged rule is not written and a rule the app no longer has is deleted. A failed
     * write returns before the delete, so the caller's transaction rolls back.
     *
     * @param list<RemoteAutoTagRule> $rules
     * @return Result<int> rows changed
     */
    public function replaceAutoTagRules(int $connectionId, array $rules): Result
    {
        $stmt = $this->db->prepare(
            'INSERT INTO mediamanager_auto_tag_rules (connection_id, remote_rule_id, name, remove_automatically, tag_ids_json)
             VALUES (:connection_id, :remote_rule_id, :name, :remove_automatically, :tag_ids_json)
             ON CONFLICT(connection_id, remote_rule_id) DO UPDATE SET
                 name = excluded.name,
                 remove_automatically = excluded.remove_automatically,
                 tag_ids_json = excluded.tag_ids_json
             WHERE name IS NOT excluded.name
                OR remove_automatically IS NOT excluded.remove_automatically
                OR tag_ids_json IS NOT excluded.tag_ids_json',
        );
        if ($stmt === false) {
            return Result::databaseFailure('replaceAutoTagRules prepare failed: ' . $this->db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        $changed = 0;
        $bindings = [':connection_id' => [$connectionId, SQLITE3_INTEGER]];
        $placeholders = [];
        foreach ($rules as $index => $rule) {
            $stmt->bindValue(':connection_id', $connectionId, SQLITE3_INTEGER);
            $stmt->bindValue(':remote_rule_id', $rule->remoteRuleId, SQLITE3_INTEGER);
            $stmt->bindValue(':name', $rule->name, SQLITE3_TEXT);
            $stmt->bindValue(':remove_automatically', $rule->removeAutomatically ? 1 : 0, SQLITE3_INTEGER);
            $stmt->bindValue(':tag_ids_json', (string) Json::encodeValue($rule->tagIds), SQLITE3_TEXT);
            if ($this->sqliteStatementRunner->executeWrite($stmt, 'replaceAutoTagRules', LogCategory::forClass(self::class)) === false) {
                return Result::databaseFailure(sprintf(
                    'The auto tagging rule %s of connection %d could not be written: %s',
                    LogText::name($rule->name),
                    $connectionId,
                    $this->db->lastErrorMsg(),
                ))->withCategory(LogCategory::forClass(self::class));
            }
            $changed += $this->db->changes();
            $placeholder = ':keep' . $index;
            $placeholders[] = $placeholder;
            $bindings[$placeholder] = [$rule->remoteRuleId, SQLITE3_INTEGER];
        }
        $keepSql = $placeholders === []
            ? ''
            : ' AND remote_rule_id NOT IN (' . implode(', ', $placeholders) . ')';

        /* sql-identifier: a run of named placeholders, one per kept rule id */
        $deleted = $this->sqliteStatementRunner->execute(
            'DELETE FROM mediamanager_auto_tag_rules WHERE connection_id = :connection_id' . $keepSql,
            $bindings,
            'replaceAutoTagRules prune',
            LogCategory::forClass(self::class),
        );
        if ($deleted->isFailure()) {
            return $deleted;
        }
        $changed += $deleted->getValue();

        return Result::successWithInt($changed, sprintf('%s changed for connection %d.', CountFormatter::withNoun($changed, 'auto tagging rule row', 'auto tagging rule rows'), $connectionId), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The names of one connection's stored auto tagging rules that hold a tag, in name order.
     *
     * `$removingOnly` keeps the rules that remove tags automatically, the only ones that take a
     * tag off a title.
     *
     * @return Result<list<string>>
     */
    public function autoTagRuleNames(int $connectionId, string $tagId, bool $removingOnly): Result
    {
        $fetched = $this->sqliteStatementRunner->fetchAll(
            'SELECT name FROM mediamanager_auto_tag_rules r
              WHERE r.connection_id = :connection_id
                AND (:removing_only = 0 OR r.remove_automatically = 1)
                AND EXISTS (SELECT 1 FROM json_each(r.tag_ids_json) je WHERE CAST(je.value AS TEXT) = :tag_id)
              ORDER BY name',
            [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':removing_only' => [$removingOnly ? 1 : 0, SQLITE3_INTEGER],
                ':tag_id'        => [$tagId, SQLITE3_TEXT],
            ],
            'autoTagRuleNames',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }

        return Result::successWithArray(
            array_values(array_map(static fn(array $row): string => RowCast::string($row['name'] ?? null), $fetched->getValue())),
            'Read the auto tagging rules naming a tag.',
            LogLevel::Debug,
        );
    }

    /**
     * Whether one connection has any stored auto tagging rule, which can change a title's tags
     * when the title's own fields change.
     *
     * @return Result<bool>
     */
    public function hasAutoTagRules(int $connectionId): Result
    {
        $row = $this->sqliteStatementRunner->fetchOne(
            'SELECT 1 AS found FROM mediamanager_auto_tag_rules WHERE connection_id = :connection_id',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'hasAutoTagRules',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }

        return Result::successWithBool($row->getValue() !== null, 'Read whether the connection has auto tagging rules.', LogLevel::Debug);
    }

    /**
     * Recounts, for each tag of one connection, the titles here whose `tags_json` carries it.
     *
     * Only rows whose count changes are written. A title stored twice with the tag counts
     * once, and a column that is not JSON counts as no tags.
     *
     * @return Result<int> rows whose count changed
     */
    public function refreshMediaTagTitleCounts(int $connectionId): Result
    {
        return $this->sqliteStatementRunner->execute(
            "WITH counts(remote_tag_id, n) AS MATERIALIZED (
                 SELECT CAST(j.value AS TEXT), COUNT(DISTINCT m.media_title_id)
                   FROM mediamanager_titles m
                   JOIN json_each(CASE WHEN json_valid(m.tags_json) THEN m.tags_json ELSE '[]' END) j
                  WHERE m.connection_id = :connection_id
                  GROUP BY CAST(j.value AS TEXT))
             UPDATE mediamanager_tags
                SET title_count = COALESCE((SELECT c.n FROM counts c WHERE c.remote_tag_id = mediamanager_tags.remote_tag_id), 0)
              WHERE connection_id = :connection_id
                AND title_count IS NOT COALESCE((SELECT c.n FROM counts c WHERE c.remote_tag_id = mediamanager_tags.remote_tag_id), 0)",
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'refreshMediaTagTitleCounts',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Upserts the mediamanager_custom_formats rows of one connection.
     *
     * Name always updates. include_when_renaming updates only when the payload carries it.
     * A file-walk payload omits the flag so a later list fetch is not overwritten with 0.
     * A format that already holds the name and the flag is not written again, because every
     * media manager sync sends the whole catalog.
     *
     * @param array<int, array{id: int, name: string, include_when_renaming?: int}> $customFormats
     */
    public function upsertServarrCustomFormats(int $connectionId, array $customFormats): void
    {
        if ($customFormats === []) {
            return;
        }

        $withFlag = $this->db->prepare(
            'INSERT INTO mediamanager_custom_formats (connection_id, remote_id, name, include_when_renaming)
             VALUES (:conn, :sid, :sname, :sflag)
             ON CONFLICT(connection_id, remote_id)
             DO UPDATE SET name = excluded.name, include_when_renaming = excluded.include_when_renaming
             WHERE mediamanager_custom_formats.name IS NOT excluded.name
                OR mediamanager_custom_formats.include_when_renaming IS NOT excluded.include_when_renaming',
        );
        if ($withFlag === false) {
            $this->logger->error('upsertServarrCustomFormats prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return;
        }

        $withoutFlag = $this->db->prepare(
            'INSERT INTO mediamanager_custom_formats (connection_id, remote_id, name, include_when_renaming)
             VALUES (:conn, :sid, :sname, 0)
             ON CONFLICT(connection_id, remote_id)
             DO UPDATE SET name = excluded.name
             WHERE mediamanager_custom_formats.name IS NOT excluded.name',
        );
        if ($withoutFlag === false) {
            $this->logger->error('upsertServarrCustomFormats prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return;
        }

        foreach ($customFormats as $cf) {
            $id = $cf['id'];
            $name = trim($cf['name']);
            if ($id <= 0 || $name === '') {
                continue;
            }

            $hasFlag = array_key_exists('include_when_renaming', $cf);
            $stmt = $hasFlag ? $withFlag : $withoutFlag;
            $stmt->bindValue(':conn', $connectionId, SQLITE3_INTEGER);
            $stmt->bindValue(':sid', $id, SQLITE3_INTEGER);
            $stmt->bindValue(':sname', $name, SQLITE3_TEXT);
            if ($hasFlag) {
                $stmt->bindValue(':sflag', $cf['include_when_renaming'] !== 0 ? 1 : 0, SQLITE3_INTEGER);
            }
            if ($this->sqliteStatementRunner->executeWrite($stmt, 'upsertServarrCustomFormats', LogCategory::forClass(self::class)) === false) {
                $this->logger->error('Failed custom format upsert: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
                return;
            }
        }
    }

    /**
     * Deletes the custom formats of one connection that its complete catalog no longer lists,
     * so a format deleted remotely stops resolving a stored file id to a name.
     *
     * A failure is logged and the stale rows stay until the next catalog sync, as the
     * upserts beside it do.
     *
     * @param list<int> $keepIds every custom format id the connection answered with
     */
    public function pruneServarrCustomFormats(int $connectionId, array $keepIds): void
    {
        $bindings = [':conn' => [$connectionId, SQLITE3_INTEGER]];
        $placeholders = [];
        foreach ($keepIds as $index => $id) {
            $placeholder = ':keep' . $index;
            $placeholders[] = $placeholder;
            $bindings[$placeholder] = [$id, SQLITE3_INTEGER];
        }
        $keepSql = $placeholders === []
            ? ''
            : ' AND remote_id NOT IN (' . implode(', ', $placeholders) . ')';

        /* sql-identifier: a run of named placeholders, one per bound custom format id */
        $pruned = $this->sqliteStatementRunner->execute(
            'DELETE FROM mediamanager_custom_formats WHERE connection_id = :conn' . $keepSql,
            $bindings,
            'pruneServarrCustomFormats',
            LogCategory::forClass(self::class),
        );
        if ($pruned->isFailure()) {
            $this->logger->error('Failed custom format prune: ' . $pruned->getMessage(), LogCategory::forClass(self::class));
        }
    }

    /**
     * @return Result<list<string>>
     */
    public function listCustomFormatNames(): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT name FROM mediamanager_custom_formats',
            [],
            'listCustomFormatNames',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $names = [];
        foreach ($fetchResult->getValue() as $row) {
            $name = trim(RowCast::string($row['name'] ?? null));
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return Result::successWithArray($names);
    }

    /**
     * Upserts a mediamanager_files row keyed on media_file_id, owned by one connection, and
     * answers whether the row or its custom formats changed.
     *
     * A row that already holds every value is left as it is, `updated_at` included, so the
     * answer is SQLite's own count of written rows. A failed write answers false and is logged.
     *
     * @param array<string, mixed> $data Keys: remote_file_id, remote_added_at, release_group,
     *                                         languages, quality_name, quality_source,
     *                                         quality_resolution, custom_formats,
     *                                         custom_format_score, quality_cutoff_not_met,
     *                                         edition
     */
    public function upsertFile(int $mediaFileId, int $connectionId, array $data, string $now): bool
    {
        $stmt = $this->db->prepare(
            'INSERT INTO mediamanager_files
                (media_file_id, connection_id, service, remote_file_id, remote_added_at,
                 release_group, languages_json, quality_name, quality_source, quality_resolution,
                 custom_format_score, quality_cutoff_not_met, edition,
                 created_at, updated_at)
             VALUES
                (:media_file_id, :connection_id, (SELECT type FROM connections WHERE id = :connection_id AND type IN (' . ConnectionRole::MediaManager->sqlLiteral() . ')),
                 :remote_file_id, :remote_added_at, :release_group, :languages,
                 :quality_name, :quality_source, :quality_resolution,
                 :custom_format_score, :quality_cutoff_not_met, :edition, :created_at, :updated_at)
             ON CONFLICT(media_file_id)
             DO UPDATE SET
                 connection_id          = excluded.connection_id,
                 service                = excluded.service,
                 remote_file_id         = excluded.remote_file_id,
                 remote_added_at        = excluded.remote_added_at,
                 release_group          = excluded.release_group,
                 languages_json         = excluded.languages_json,
                 quality_name           = excluded.quality_name,
                 quality_source         = excluded.quality_source,
                 quality_resolution     = excluded.quality_resolution,
                 custom_format_score    = excluded.custom_format_score,
                 quality_cutoff_not_met = excluded.quality_cutoff_not_met,
                 edition                = excluded.edition,
                 updated_at             = excluded.updated_at
             WHERE connection_id IS NOT excluded.connection_id
                OR service IS NOT excluded.service
                OR remote_file_id IS NOT excluded.remote_file_id
                OR remote_added_at IS NOT excluded.remote_added_at
                OR release_group IS NOT excluded.release_group
                OR languages_json IS NOT excluded.languages_json
                OR quality_name IS NOT excluded.quality_name
                OR quality_source IS NOT excluded.quality_source
                OR quality_resolution IS NOT excluded.quality_resolution
                OR custom_format_score IS NOT excluded.custom_format_score
                OR quality_cutoff_not_met IS NOT excluded.quality_cutoff_not_met
                OR edition IS NOT excluded.edition',
        );
        if ($stmt === false) {
            $this->logger->error('upsertFile prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return false;
        }
        $stmt->bindValue(':media_file_id', $mediaFileId, SQLITE3_INTEGER);
        $stmt->bindValue(':connection_id', $connectionId, SQLITE3_INTEGER);
        $stmt->bindValue(':created_at', $now, SQLITE3_TEXT);

        $stmt->bindValue(':remote_file_id', Cast::toString($data['remote_file_id'] ?? ''), SQLITE3_TEXT);
        $stmt->bindValue(':remote_added_at', $data['remote_added_at'] ?? null, SQLITE3_TEXT);
        $stmt->bindValue(':release_group', $data['release_group'] ?? null, SQLITE3_TEXT);
        $stmt->bindValue(':languages', Json::encodeDisplayValue(is_array($data['languages'] ?? null) ? $data['languages'] : []), SQLITE3_TEXT);
        $stmt->bindValue(':quality_name', $data['quality_name'] ?? null, SQLITE3_TEXT);
        $stmt->bindValue(':quality_source', $data['quality_source'] ?? null, SQLITE3_TEXT);
        SqliteBinder::bindIntOrNull($stmt, ':quality_resolution', isset($data['quality_resolution']) ? Cast::toInt($data['quality_resolution']) : null);
        $stmt->bindValue(':custom_format_score', Cast::toInt($data['custom_format_score'] ?? 0), SQLITE3_INTEGER);
        $stmt->bindValue(':quality_cutoff_not_met', (int) (bool) ($data['quality_cutoff_not_met'] ?? false), SQLITE3_INTEGER);
        $stmt->bindValue(':edition', $data['edition'] ?? null, SQLITE3_TEXT);
        $stmt->bindValue(':updated_at', $now, SQLITE3_TEXT);
        $written = $this->sqliteStatementRunner->executePreparedWrite($stmt, 'upsertFile(upsert)', LogCategory::forClass(self::class));
        if ($written->isFailure()) {
            $this->logger->error('Failed upsertFile: ' . $written->getMessage(), LogCategory::forClass(self::class));
            return false;
        }

        $formatsChanged = $this->replaceFileCustomFormats($mediaFileId, is_array($data['custom_formats'] ?? null) ? $data['custom_formats'] : []);

        return $written->getValue() > 0 || $formatsChanged;
    }

    /**
     * Replaces a file's `mediamanager_file_custom_formats` rows with the remote ids in
     * `$customFormatIds`, in that order, unless the rows already hold that list.
     *
     * Each id names the `mediamanager_custom_formats` row of the file's own connection. An id with
     * no such row is skipped, which the sync never causes, because it writes the formats a
     * title's files carry before the files. Most files of a sync are unchanged, and the read
     * that proves it costs a fraction of the delete and insert it saves. It answers whether it
     * replaced the rows.
     *
     * @param array<mixed> $customFormatIds
     */
    private function replaceFileCustomFormats(int $mediaFileId, array $customFormatIds): bool
    {
        $ids = Json::encodeDisplayValue(array_map(static fn(mixed $id): int => Cast::toInt($id), array_values($customFormatIds)));
        /* sql-identifier: the subquery is a constant of MediaManagerFileCustomFormatSql over the mmf alias */
        $stored = $this->sqliteStatementRunner->fetchOne(
            'SELECT ' . MediaManagerFileCustomFormatSql::remoteIdsJson('mmf') . ' AS ids FROM mediamanager_files mmf WHERE mmf.media_file_id = :media_file_id',
            [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'replaceFileCustomFormats(read)',
            LogCategory::forClass(self::class),
        );
        if ($stored->isSuccess() && RowCast::string($stored->getValue()['ids'] ?? null) === $ids) {
            return false;
        }

        $deleted = $this->sqliteStatementRunner->execute(
            'DELETE FROM mediamanager_file_custom_formats
              WHERE mediamanager_file_id = (SELECT id FROM mediamanager_files WHERE media_file_id = :media_file_id)',
            [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'replaceFileCustomFormats(delete)',
            LogCategory::forClass(self::class),
        );
        if ($deleted->isFailure()) {
            $this->logger->error('Failed replaceFileCustomFormats: ' . $deleted->getMessage(), LogCategory::forClass(self::class));
            return false;
        }
        if ($customFormatIds === []) {
            return true;
        }

        $inserted = $this->sqliteStatementRunner->execute(
            'INSERT INTO mediamanager_file_custom_formats (mediamanager_file_id, mediamanager_custom_format_id, position)
             SELECT mmf.id, cf.id, MIN(ids.key) + 1
               FROM mediamanager_files mmf
               JOIN json_each(:ids) ids
               JOIN mediamanager_custom_formats cf ON cf.connection_id = mmf.connection_id AND cf.remote_id = ids.value
              WHERE mmf.media_file_id = :media_file_id
              GROUP BY cf.id',
            [
                ':ids'           => [$ids, SQLITE3_TEXT],
                ':media_file_id' => [$mediaFileId, SQLITE3_INTEGER],
            ],
            'replaceFileCustomFormats(insert)',
            LogCategory::forClass(self::class),
        );
        if ($inserted->isFailure()) {
            $this->logger->error('Failed replaceFileCustomFormats: ' . $inserted->getMessage(), LogCategory::forClass(self::class));
        }

        return true;
    }

    /**
     * Finds a live media_file id by any of the full file paths a remote path could mean.
     *
     * The list comes from {@see \App\Config\Model\PathMapper::toLocalCandidates()}, so
     * it is short, one entry per configured route and one when nothing is configured, and at
     * most one entry exists as a row, because a file sits under one of this machine's routes
     * to the server's tree. It is one query rather than one per candidate, because this runs
     * once per file in the library.
     *
     * @param list<string> $paths
     * @return Result<int> the id, or 0 when none of the candidates is a live file
     */
    public function findMediaFileIdAmongPaths(array $paths): Result
    {
        $paths = array_values(array_unique(array_filter($paths, static fn(string $p): bool => $p !== '')));
        if ($paths === []) {
            return Result::successWithInt(0, 'No candidate paths to resolve.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if (count($paths) === 1) {
            return $this->findMediaFileIdByPath($paths[0]);
        }

        $in = SqlFragment::placeholders($paths, new SqlPlaceholderAllocator(), SQLITE3_TEXT);

        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT id FROM media_files WHERE file_path IN (' . $in->sql . ') AND deleted_at IS NULL',
            $in->bindings,
            'findMediaFileIdAmongPaths',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        if ($row === null) {
            return Result::successWithInt(0, 'No media file found for any candidate path.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt(RowCast::int($row['id']), 'Media file ID resolved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether any of the paths is a file this app indexed and has since retired, through a
     * move, a rename or a removal, with no live file there now.
     *
     * {@see \App\Connections\Servarr\Services\ServarrSyncService} asks it of a file record that matched
     * no live file. A yes means the path mapping found the right place and the media manager's
     * record predates the change.
     *
     * @param list<string> $paths
     * @return Result<bool>
     */
    public function holdsRetiredFileAmongPaths(array $paths): Result
    {
        $paths = array_values(array_unique(array_filter($paths, static fn(string $p): bool => $p !== '')));
        if ($paths === []) {
            return Result::successWithBool(false, 'No candidate paths to check.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $in = SqlFragment::placeholders($paths, new SqlPlaceholderAllocator(), SQLITE3_TEXT);

        return $this->sqliteStatementRunner->exists(
            'SELECT 1 FROM media_files retired
              WHERE retired.file_path IN (' . $in->sql . ') AND retired.deleted_at IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM media_files live
                                 WHERE live.file_path = retired.file_path AND live.deleted_at IS NULL)',
            $in->bindings,
            'holdsRetiredFileAmongPaths',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Whether a title stands at any of the paths, compared byte for byte as `title_path` is
     * stored.
     *
     * @param list<string> $paths
     * @return Result<bool>
     */
    public function holdsTitleAmongPaths(array $paths): Result
    {
        $paths = array_values(array_unique(array_filter($paths, static fn(string $p): bool => $p !== '')));
        if ($paths === []) {
            return Result::successWithBool(false, 'No candidate paths to check.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $in = SqlFragment::placeholders($paths, new SqlPlaceholderAllocator(), SQLITE3_TEXT);

        return $this->sqliteStatementRunner->exists(
            'SELECT 1 FROM media_titles WHERE title_path IN (' . $in->sql . ')',
            $in->bindings,
            'holdsTitleAmongPaths',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Finds a live media_file id by its full file path.
     */
    /** @return Result<int> */
    public function findMediaFileIdByPath(string $path): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT id FROM media_files WHERE file_path = :path AND deleted_at IS NULL',
            [':path' => [$path, SQLITE3_TEXT]],
            'findMediaFileIdByPath',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        if ($row === null) {
            return Result::successWithInt(0, 'No media file found for path.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt(RowCast::int($row['id']), 'Media file ID resolved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Resolves a file path to the canonical media_title_id that owns it, walking media_files
     * into media_items into media_titles. The Lidarr artist sync uses it to pin each album,
     * grouped by trackfile.albumId, to its local media_title. Album folder names drift and
     * file paths do not, so this path join is the album-to-title link that decides; see
     * docs/MEDIA_MANAGERS.md "How a Lidarr album finds its artist". Returns 0 when no live
     * file matches or the file has no media_item or title.
     *
     * @return Result<int>
     */
    public function findTitleIdByFilePath(string $path): Result
    {
        return $this->findTitleIdAmongFilePaths([$path]);
    }

    /**
     * {@see findTitleIdByFilePath()} over every local path a Lidarr track file could mean.
     *
     * The album-to-title link is a path join, so it inherits the path-mapping problem: on a
     * machine that reaches the library through a mapped drive, the raw Lidarr path matches
     * nothing and every album fails to pin.
     *
     * @param list<string> $paths
     * @return Result<int>
     */
    public function findTitleIdAmongFilePaths(array $paths): Result
    {
        $paths = array_values(array_unique(array_filter($paths, static fn(string $p): bool => $p !== '')));
        if ($paths === []) {
            return Result::successWithInt(0, 'No candidate paths to resolve.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $in = SqlFragment::placeholders($paths, new SqlPlaceholderAllocator(), SQLITE3_TEXT);

        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT mi.media_title_id AS title_id
               FROM media_files mf
               JOIN media_items mi ON mi.id = mf.media_item_id
              WHERE mf.file_path IN (' . $in->sql . ') AND mf.deleted_at IS NULL',
            $in->bindings,
            'findTitleIdAmongFilePaths',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        if ($row === null) {
            return Result::successWithInt(0, 'No title found for file path.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt(RowCast::int($row['title_id'] ?? null), 'Title ID resolved from file path.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The live files of the given titles, for a path lookup that compares spellings in PHP.
     *
     * It feeds {@see \App\MediaManager\Models\TitleFileSpellings} when a file record's exact
     * path matched nothing. The read is bounded by the `media_title_id` list, which is one
     * series or film, or the albums of one artist.
     *
     * @param list<int> $titleIds
     * @return Result<list<array{media_file_id: int, media_title_id: int, file_path: string}>>
     */
    public function liveFilesOfTitles(array $titleIds): Result
    {
        $titleIds = array_values(array_unique(array_filter($titleIds, static fn(int $id): bool => $id > 0)));
        if ($titleIds === []) {
            return Result::successWithArray([], 'No titles to read files of.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $in = SqlBoundValues::of($titleIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT mf.id AS media_file_id, mi.media_title_id AS media_title_id, mf.file_path AS file_path
               FROM media_items mi
               JOIN media_files mf ON mf.media_item_id = mi.id
              WHERE mi.media_title_id IN (' . $in->sql . ') AND mf.deleted_at IS NULL',
            $in->bindings,
            'liveFilesOfTitles',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $files = [];
        foreach ($fetchResult->getValue() as $row) {
            $files[] = [
                'media_file_id' => RowCast::int($row['media_file_id'] ?? null),
                'media_title_id' => RowCast::int($row['media_title_id'] ?? null),
                'file_path' => RowCast::string($row['file_path'] ?? null),
            ];
        }

        return Result::successWithArray($files, 'Live files of titles read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Fetches the mediamanager_files row for a given media_file_id, or null if none exists.
     *
     * Casting happens once, at this repository boundary, through
     * {@see MediaManagerFileRecord::fromRow()}, so callers read typed properties rather than
     * re-deriving them from a raw column map. `SELECT *` is correct here, because the model
     * maps every column and the diagnostic XML dump renders all of them. The custom formats
     * come from `mediamanager_file_custom_formats` as `custom_formats_json`.
     */
    public function findFileByMediaFileId(int $mediaFileId): ?MediaManagerFileRecord
    {
        /* sql-identifier: the subquery is a constant of MediaManagerFileCustomFormatSql over the mmf alias */
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT mmf.*, ' . MediaManagerFileCustomFormatSql::remoteIdsJson('mmf') . ' AS custom_formats_json'
            . ' FROM mediamanager_files mmf WHERE mmf.media_file_id = :media_file_id',
            [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'findFileByMediaFileId',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return null;
        }

        $row = $fetchResult->getValue();

        if ($row === null) {
            return null;
        }
        $decoded = MediaManagerFileRecord::fromRow($row)->log($this->resultHandler, __METHOD__);
        return $decoded->isSuccess() ? $decoded->getValue() : null;
    }

    /** Refreshes only release fields on the verified connection and file match.
     * @param array{release_group: ?string, quality_name: ?string, quality_source: ?string, quality_resolution: ?int, edition: ?string} $data
     * @return Result<int>
     */
    public function refreshReleaseSnapshot(int $mediaFileId, int $connectionId, int $remoteId, array $data): Result
    {
        return $this->sqliteStatementRunner->execute(
            'UPDATE mediamanager_files SET release_group = :release_group, quality_name = :quality_name,
                quality_source = :quality_source, quality_resolution = :quality_resolution, edition = :edition, updated_at = :now
             WHERE media_file_id = :id AND connection_id = :connection AND remote_file_id = :remote',
            [':release_group' => [$data['release_group'], $data['release_group'] === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':quality_name' => [$data['quality_name'], $data['quality_name'] === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':quality_source' => [$data['quality_source'], $data['quality_source'] === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':quality_resolution' => [$data['quality_resolution'], $data['quality_resolution'] === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':edition' => [$data['edition'], $data['edition'] === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':now' => [DbClock::now(), SQLITE3_TEXT], ':id' => [$mediaFileId, SQLITE3_INTEGER],
                ':connection' => [$connectionId, SQLITE3_INTEGER], ':remote' => [(string) $remoteId, SQLITE3_TEXT]],
            'refreshReleaseSnapshot',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Carries a mediamanager_files row forward from an old media_file_id to a new one
     * after a rename/move mints a fresh media_files row for the same content.
     *
     * A file-mutating task's rename produces a new media_file_id; see
     * {@see \App\Tasks\Batch\Processors\OutputFileReconciler}. mediamanager_files is keyed on
     * media_file_id, so the new row otherwise shows blank Servarr columns until the next full
     * sync, and that sync can repopulate them only once Sonarr or Radarr has finished
     * rescanning to the new path, which is asynchronous. A rename leaves the file content
     * unchanged, so its quality, languages and custom-format metadata are still valid and are
     * copied across at once.
     *
     * The carried remote_file_id may be superseded when Sonarr or Radarr re-imports the file
     * under its new name. The next sync overwrites this row, matched by path, and corrects
     * it, so the self-healing holds. It does nothing when the source has no row, the
     * destination has one, or the ids are equal or invalid.
     *
     * @return Result<int>  Rows inserted, 0 or 1.
     */
    public function carryOverFile(int $oldMediaFileId, int $newMediaFileId, string $now): Result
    {
        if ($oldMediaFileId < 1 || $newMediaFileId < 1 || $oldMediaFileId === $newMediaFileId) {
            return Result::successWithInt(0, 'carryOverFile no-op (invalid IDs).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $stmt = $this->db->prepare(
            'INSERT INTO mediamanager_files
                (media_file_id, connection_id, service, remote_file_id, remote_added_at,
                 release_group, languages_json,
                 quality_name, quality_source, quality_resolution,
                 custom_format_score, quality_cutoff_not_met, edition, created_at, updated_at)
             SELECT
                 :new_id, connection_id, service, remote_file_id, remote_added_at,
                 release_group, languages_json,
                 quality_name, quality_source, quality_resolution,
                 custom_format_score, quality_cutoff_not_met, edition, :now, :now
             FROM mediamanager_files
             WHERE media_file_id = :old_id
               AND NOT EXISTS (SELECT 1 FROM mediamanager_files WHERE media_file_id = :new_id)',
        );
        if ($stmt === false) {
            return Result::databaseFailure(sprintf(
                'carryOverFile prepare failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            ))->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':new_id', $newMediaFileId, SQLITE3_INTEGER);
        $stmt->bindValue(':old_id', $oldMediaFileId, SQLITE3_INTEGER);
        $stmt->bindValue(':now', $now, SQLITE3_TEXT);
        if ($this->sqliteStatementRunner->executeWrite($stmt, 'carryOverFile', LogCategory::forClass(self::class)) === false) {
            return Result::databaseFailure(sprintf(
                'carryOverFile execute failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        $inserted = $this->db->changes();
        if ($inserted > 0) {
            $formats = $this->sqliteStatementRunner->execute(
                'INSERT INTO mediamanager_file_custom_formats (mediamanager_file_id, mediamanager_custom_format_id, position)
                 SELECT new.id, link.mediamanager_custom_format_id, link.position
                   FROM mediamanager_files old
                   JOIN mediamanager_file_custom_formats link ON link.mediamanager_file_id = old.id
                   JOIN mediamanager_files new ON new.media_file_id = :new_id
                  WHERE old.media_file_id = :old_id',
                [':new_id' => [$newMediaFileId, SQLITE3_INTEGER], ':old_id' => [$oldMediaFileId, SQLITE3_INTEGER]],
                'carryOverFile(custom formats)',
                LogCategory::forClass(self::class),
            );
            if ($formats->isFailure()) {
                return $formats;
            }
            $this->logger->debug(sprintf(
                'Carried mediamanager_files forward media_file_id %d → %d.',
                $oldMediaFileId,
                $newMediaFileId,
            ), LogCategory::forClass(self::class));
        }

        return Result::successWithInt($inserted);
    }

    // Private.

    /**
     * `$scope`, when given, replaces the prefix as the path predicate.
     *
     * @return array<int, MediaTitleRow>
     */
    private function queryTitles(bool $needsSyncOnly, ?string $directoryPrefix, ?SqlFragment $scope = null): array
    {
        // Servarr-owned fields, external ids included, come from the mediamanager_titles
        // satellite, whose winning row is the lowest connection_id. A title with no satellite
        // row, where st.id IS NULL, still needs a first sync.
        //
        // mt.musicbrainz_artist_id is the local MusicBrainz artist id from the file tags
        // rather than a Servarr value. It lets the Lidarr resolver match an album to an
        // artist by identity when the folder name cannot; see LidarrArtistResolver, tier T2.
        // mt.musicbrainz_release_group_id holds the tags' release group id until a media
        // manager supplies one, and the resolver's release group tier asks Lidarr by it.
        // st.artist_remote_id is the Lidarr artist an earlier read found the album under, which
        // a later read walks first, so it needs no artist list.
        $sql = 'SELECT mt.id, mt.title_path, mt.musicbrainz_artist_id, mt.musicbrainz_release_group_id,
                       st.connection_id, st.remote_id, st.artist_remote_id, st.tags_json AS tags,
                       st.title, st.release_date, st.year AS release_year,
                       st.original_language, st.status, st.duration,
                       st.tvdb_id, st.tmdb_id, st.imdb_id, st.tvmaze_id,
                       st.slug, st.certification, st.genres_json AS genres, st.remote_updated_at
                FROM media_titles mt
                LEFT JOIN mediamanager_titles st
                       ON st.id = ' . MediaManagerWinningRow::titleWinningIdSubquery('mt.id', everyConnection: true);

        $conditions = [];
        $params = [];
        if ($needsSyncOnly) {
            // Never synced, meaning no satellite row, or last synced incompletely. A title
            // whose episode, track or file fetch failed after its row was written has its
            // stamp cleared by MediaManagerTitleRepository::markTitleSyncIncomplete(), and this
            // brings it back. Without the second clause such a title looks fresh and only a
            // manual Force Update fills the gap.
            //
            // The incomplete check is an EXISTS over all the title's satellite rows rather
            // than a test on `st`, because `st` is only the winning row at the lowest
            // connection_id while the stamp is withdrawn on the row of whichever connection
            // failed. On a title decorated by two connections where the higher-id one failed,
            // reading `st` alone sees a fresh stamp and never re-picks it. It seeks the
            // UNIQUE(media_title_id, connection_id) autoindex.
            //
            // The third clause follows a rebind. A title whose library path is now bound to a
            // connection without a row for it, or that still holds a row from another instance
            // of the bound service, is synced again, and that write removes the other row. It
            // runs one binding lookup per title, about 0.1 s across 13,800 titles.
            $conditions[] = '(st.id IS NULL OR EXISTS ('
                . 'SELECT 1 FROM mediamanager_titles s_inc'
                . ' WHERE s_inc.media_title_id = mt.id AND s_inc.remote_updated_at IS NULL)'
                . ' OR EXISTS (SELECT 1 FROM connections bound_connection'
                . ' WHERE bound_connection.id = ' . MediaManagerLibraryBindingSql::forTitlePath('mt.title_path')->sql
                . ' AND (NOT EXISTS (SELECT 1 FROM mediamanager_titles bound_title'
                . ' WHERE bound_title.media_title_id = mt.id AND bound_title.connection_id = bound_connection.id)'
                . ' OR EXISTS (SELECT 1 FROM mediamanager_titles superseded_title'
                . ' WHERE superseded_title.media_title_id = mt.id AND superseded_title.connection_id <> bound_connection.id'
                . ' AND superseded_title.service = bound_connection.type))))';
            $params += MediaManagerLibraryBindingSql::forTitlePath('mt.title_path')->bindings;
        }
        if ($scope !== null) {
            $conditions[] = '(' . $scope->sql . ')';
            $params += $scope->bindings;
        } elseif ($directoryPrefix !== null) {
            // A half-open range rather than `title_path LIKE :prefix_slash`. LIKE is
            // case-insensitive by default and idx_media_titles_title_path is BINARY, so the
            // LIKE form scans all 13,800 titles for a scope a covering-index seek answers. It is
            // the bug class the media_files scopes have; see PathScopeCondition.
            $scope = PathScopeCondition::chunks([$directoryPrefix], [], PathScopeColumn::TitlePath)[0] ?? null;
            if ($scope !== null) {
                $conditions[] = '(' . $scope->sql . ')';
                $params += $scope->bindings;
            }
        }

        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }

        /* sql-identifier: the WHERE is a literal predicate list built above, with every value bound */
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            $sql,
            $params,
            'queryTitles',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return [];
        }

        // The SELECT column list above matches the MediaTitleRow shape, and it is asserted
        // here, in the one place that owns the query, so callers get the typed shape rather
        // than re-annotating a loose array<string, mixed> at every call site.
        /** @var array<int, MediaTitleRow> $rows */
        $rows = $fetchResult->getValue();

        if ($rows === [] && $directoryPrefix !== null) {
            $this->logger->debug(sprintf(
                'queryTitles returned 0 rows. prefix="%s"',
                LogText::path(PathNormalizer::normalize($directoryPrefix)),
            ), LogCategory::forClass(self::class));
        }

        return $rows;
    }

    // Deletes.

    /**
     * Hard-deletes the mediamanager_files rows for a media_file_id.
     *
     * @return Result<int>  Rows affected.
     */
    public function deleteByMediaFileId(int $mediaFileId): Result
    {
        $stmt = $this->db->prepare('DELETE FROM mediamanager_files WHERE media_file_id = :id');
        if ($stmt === false) {
            return Result::databaseFailure(sprintf(
                'deleteByMediaFileId prepare failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            ))->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':id', $mediaFileId, SQLITE3_INTEGER);
        if ($this->sqliteStatementRunner->executeWrite($stmt, 'deleteByMediaFileId', LogCategory::forClass(self::class)) === false) {
            return Result::databaseFailure(sprintf(
                'deleteByMediaFileId execute failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        $deleted = $this->db->changes();
        if ($deleted > 0) {
            $this->logger->debug('Deleted mediamanager_files rows for media_file_id=' . $mediaFileId . ' count=' . $deleted, LogCategory::forClass(self::class));
        }

        return Result::successWithInt($deleted);
    }

    /**
     * Batch hard-deletes mediamanager_files rows for multiple media_file_ids.
     *
     * Chunked at 500 ids per statement to stay within SQLite limits.
     *
     * @param int[] $mediaFileIds
     * @return Result<int>  Total rows affected.
     */
    public function deleteByMediaFileIds(array $mediaFileIds): Result
    {
        if ($mediaFileIds === []) {
            return Result::successWithInt(0);
        }

        $totalDeleted = 0;
        foreach (array_chunk($mediaFileIds, 500) as $chunk) {
            $run = SqlFragment::positional(count($chunk));
            $stmt = $this->db->prepare("DELETE FROM mediamanager_files WHERE media_file_id IN ({$run->sql})");
            if ($stmt === false) {
                return Result::databaseFailure(sprintf(
                    'deleteByMediaFileIds batch prepare failed (%d): %s',
                    $this->db->lastErrorCode(),
                    $this->db->lastErrorMsg(),
                ))->withCategory(LogCategory::forClass(self::class));
            }
            foreach (array_values($chunk) as $i => $id) {
                $stmt->bindValue($i + 1, $id, SQLITE3_INTEGER);
            }
            if ($this->sqliteStatementRunner->executeWrite($stmt, 'deleteByMediaFileIds', LogCategory::forClass(self::class)) === false) {
                return Result::databaseFailure(sprintf(
                    'deleteByMediaFileIds batch execute failed (%d): %s',
                    $this->db->lastErrorCode(),
                    $this->db->lastErrorMsg(),
                ))->withCategory(LogCategory::forClass(self::class));
            }
            $totalDeleted += $this->db->changes();
        }

        if ($totalDeleted > 0) {
            $this->logger->debug('Batch-deleted mediamanager_files: ' . $totalDeleted . ' rows for ' . count($mediaFileIds) . ' media_file_ids.', LogCategory::forClass(self::class));
        }

        return Result::successWithInt($totalDeleted);
    }

    /**
     * Hard-deletes mediamanager_files rows for soft-deleted media_files within the given directory
     * and file scopes, excluding restored_from_missing rows.
     *
     * It mirrors {@see \App\MediaInfo\Database\MediaInfoRepository::cleanupDeletedRowsInScope()}
     * for the mediamanager_files table.
     *
     * @param array<int, string> $directoryScopes
     * @param array<int, string> $fileScopes
     * @return Result<int>  Total rows affected.
     */
    public function deleteByScope(array $directoryScopes, array $fileScopes): Result
    {
        $scopeChunks = PathScopeCondition::chunks($directoryScopes, $fileScopes);
        if ($scopeChunks === []) {
            return Result::successWithInt(0);
        }

        $deleted = 0;
        foreach ($scopeChunks as $scope) {
            $stmt = $this->db->prepare(
                'DELETE FROM mediamanager_files
             WHERE media_file_id IN (
                 SELECT id FROM media_files' . PathScopeCondition::DELETED_SCOPE_INDEX_HINT . '
                 WHERE deleted_at IS NOT NULL
                   AND deleted_reason != :restored_reason
                   AND (' . $scope->sql . ')
             )',
            );
            if ($stmt === false) {
                return Result::databaseFailure(sprintf(
                    'deleteByScope prepare failed (%d): %s',
                    $this->db->lastErrorCode(),
                    $this->db->lastErrorMsg(),
                ))->withCategory(LogCategory::forClass(self::class));
            }
            $stmt->bindValue(':restored_reason', 'restored_from_missing', SQLITE3_TEXT);
            foreach ($scope->bindings as $key => [$value, $type]) {
                $stmt->bindValue($key, $value, $type);
            }

            if ($this->sqliteStatementRunner->executeWrite($stmt, 'deleteByScope', LogCategory::forClass(self::class)) === false) {
                return Result::databaseFailure(sprintf(
                    'deleteByScope execute failed (%d): %s',
                    $this->db->lastErrorCode(),
                    $this->db->lastErrorMsg(),
                ))->withCategory(LogCategory::forClass(self::class));
            }

            $deleted += $this->db->changes();
        }

        $this->logger->debug('deleteByScope completed: ' . $deleted . ' rows deleted for mediamanager_files.', LogCategory::forClass(self::class));

        return Result::successWithInt($deleted);
    }

    // SqliteStatementRunner and SqliteBinder own the statement execution and binding helpers,
    // and {@see PathScopeCondition} owns the scan-scope predicate.
}
