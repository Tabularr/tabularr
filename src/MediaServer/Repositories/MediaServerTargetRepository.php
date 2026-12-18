<?php

declare(strict_types=1);

namespace App\MediaServer\Repositories;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\SqlBoundList;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Extensions\FileTypeService;
use App\Library\Identity\MediaItemKind;
use App\Library\Identity\SameIdentitySql;
use App\MediaServer\MediaServerService;
use App\MediaServer\Sync\MediaServerServedPaths;

/**
 * Resolves the canonical identity a remote media-server item maps onto, and answers the
 * scope questions a sync asks about the app's own library. It reads the `media_*` chain
 * and writes nothing.
 *
 * @phpstan-type MediaServerFileTarget = array{
 *     media_file_id: int, media_title_id: int, media_entry_ids: list<int>,
 *     primary_media_entry_id: int|null, media_volume_id: int|null
 * }
 * @phpstan-type MediaServerRemoteItem = array{remote_id: string, library_type: string|null, remote_library_id: string|null}
 * @phpstan-type MediaServerInScopeTitle = array{title: string|null, kind: string|null, title_path: string|null, remote_items: list<MediaServerRemoteItem>, tvdb_id?: int|null, tmdb_id?: int|null}
 */
class MediaServerTargetRepository
{
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase                                $mainDatabase,
        SqliteRunnerFactory                         $sqliteRunnerFactory,
        private readonly LoggerInterface            $logger,
        private readonly ScanExclusionPolicyFactory $exclusionPolicyFactory,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * {@see resolveFileTarget()} over every local path a remote path could mean, taking
     * the first that resolves.
     *
     * The candidates come from
     * {@see \App\Config\Model\PathMapper::toLocalCandidates()} and are mutually
     * exclusive in practice: a file lives under one of the routes this machine has to the
     * server's tree, and the others do not exist as rows. Asking about the first one only
     * indexes part of a library and drops the rest.
     *
     * @param list<string> $localPathCandidates
     * @return array{media_file_id: int, media_title_id: int, media_entry_ids: list<int>, primary_media_entry_id: int|null, media_volume_id: int|null}|null
     */
    public function resolveFileTargetAmong(array $localPathCandidates): ?array
    {
        foreach ($localPathCandidates as $candidate) {
            $target = $this->resolveFileTarget($candidate);
            if ($target !== null) {
                return $target;
            }
        }

        return null;
    }

    /**
     * Resolves the canonical identity chain behind a local file path.
     *
     * A Tier-B file has no target here, by definition. The rule that such a file is indexed
     * and never given a mediainfo, Servarr or media-server row is answered in this one
     * method for all three media servers, because Plex, Jellyfin and Emby all reach a local
     * file through it, and guarding the two sync services separately would give two chances
     * to miss a call site. Returning null is the path every caller already handles for a
     * remote part that nothing local matches, so the suppression needs no new branch
     * downstream.
     *
     * The check runs before the query for the reason it does in
     * {@see \App\Connections\Servarr\Services\ServarrSyncService::syncFiles()}: the row is not going to
     * be written, so its id is not worth a round trip.
     *
     * @return array{media_file_id: int, media_title_id: int, media_entry_ids: list<int>, primary_media_entry_id: int|null, media_volume_id: int|null}|null
     */
    public function resolveFileTarget(string $localPath): ?array
    {
        if ($this->exclusionPolicyFactory->current()->suppressesEnrichment($localPath)) {
            $this->logger->debug('Enrichment suppressed by library exclusion rule: ' . LogText::path($localPath), LogCategory::forClass(self::class));
            return null;
        }

        $fetch = $this->sqliteStatementRunner->fetchOne(
            'SELECT mf.id AS media_file_id, mi.media_title_id,
                    COALESCE((SELECT json_group_array(x) FROM (SELECT mei_all.media_entry_id AS x FROM media_entry_items mei_all WHERE mei_all.media_item_id = mi.id ORDER BY mei_all.position)), "[]") AS media_entry_ids,
                    (SELECT mei_primary.media_entry_id FROM media_entry_items mei_primary WHERE mei_primary.media_item_id = mi.id AND mei_primary.position = 1 LIMIT 1) AS primary_media_entry_id,
                    me.media_volume_id
               FROM media_files mf
               JOIN media_items mi ON mi.id = mf.media_item_id
               LEFT JOIN media_entry_items mei ON mei.media_item_id = mi.id AND mei.position = 1
               LEFT JOIN media_entries me ON me.id = mei.media_entry_id
              WHERE mf.file_path = :path AND mf.deleted_at IS NULL',
            [':path' => [$localPath, SQLITE3_TEXT]],
            'resolveFileTarget',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return null;
        }
        $row = $fetch->getValue();
        if ($row === null) {
            return null;
        }
        $mediaFileId = RowCast::int($row['media_file_id'] ?? null);
        $mediaTitleId = RowCast::int($row['media_title_id'] ?? null);
        if ($mediaFileId < 1 || $mediaTitleId < 1) {
            return null;
        }
        $entryIds = Json::decodeValue(RowCast::string($row['media_entry_ids'] ?? '[]'), $jsonError);
        if ($jsonError !== null || !is_array($entryIds)) {
            $this->logger->warning(StoredJsonProblem::row('media_entry_items aggregate', 'media_entry_ids', $mediaFileId, $jsonError ?? 'Expected an array or object.', 'no entry IDs'), LogCategory::forClass(self::class));
        }
        $entryIds = is_array($entryIds) ? array_values(array_filter(array_map(static fn(mixed $id): int => Cast::toInt($id), $entryIds), static fn(int $id): bool => $id > 0)) : [];
        $primaryId = ($row['primary_media_entry_id'] ?? null) !== null ? RowCast::int($row['primary_media_entry_id']) : null;
        $groupId = ($row['media_volume_id'] ?? null) !== null ? RowCast::int($row['media_volume_id']) : null;

        return [
            'media_file_id'         => $mediaFileId,
            'media_title_id'        => $mediaTitleId,
            'media_entry_ids'       => $entryIds,
            'primary_media_entry_id' => $primaryId !== null && $primaryId > 0 ? $primaryId : null,
            'media_volume_id'       => $groupId !== null && $groupId > 0 ? $groupId : null,
        ];
    }

    /**
     * The entry numbered `$entryNumber` in the volume, or null. With `$volumeNumber`, the volume
     * must carry that number too, so a track the server places on another disc names none.
     */
    public function findEntryIdByVolumeAndNumber(int $volumeId, int $entryNumber, ?int $volumeNumber = null): ?int
    {
        if ($volumeId < 1 || $entryNumber < 1) {
            return null;
        }
        $fetch = $this->sqliteStatementRunner->fetchOne(
            'SELECT me.id FROM media_entries me
              WHERE me.media_volume_id = :volume_id AND me.number = :number
                AND (:volume_number IS NULL OR EXISTS (SELECT 1 FROM media_volumes mv WHERE mv.id = me.media_volume_id AND mv.number = :volume_number))',
            [
                ':volume_id'     => [$volumeId, SQLITE3_INTEGER],
                ':number'        => [$entryNumber, SQLITE3_INTEGER],
                ':volume_number' => $volumeNumber === null ? [null, SQLITE3_NULL] : [$volumeNumber, SQLITE3_INTEGER],
            ],
            'findEntryIdByVolumeAndNumber',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure() || $fetch->getValue() === null) {
            return null;
        }

        return RowCast::int($fetch->getValue()['id'] ?? null);
    }

    /**
     * How many sets of episodes hold an entry, or how many lines of a video or audio file where
     * `$copiesCountOnce` is false, because a side file's line holds no file of its own on the server,
     * or 0 when the read failed. The copies of one set of episodes each have a line of versions of
     * their own, and they count once, because {@see SameIdentitySql} groups them. A track's entry
     * counts each item, because two files on one track number can be two songs.
     */
    public function countItemsOnEntry(int $entryId, bool $copiesCountOnce = true): int
    {
        $count = $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT COUNT(*) FROM media_entry_items l JOIN media_items i ON i.id = l.media_item_id
              WHERE l.media_entry_id = :entry_id AND i.kind <> \'' . MediaItemKind::COMPANION . '\'
                AND (:each_item = 1
                     OR NOT EXISTS (SELECT 1 FROM media_entry_items lo JOIN media_items o ON o.id = lo.media_item_id
                                     WHERE lo.media_entry_id = :entry_id AND o.id < i.id AND o.kind <> \'' . MediaItemKind::COMPANION . '\'
                                       AND ' . SameIdentitySql::condition('o', 'i')->sql . '))',
            [':entry_id' => [$entryId, SQLITE3_INTEGER], ':each_item' => [$copiesCountOnce ? 0 : 1, SQLITE3_INTEGER]],
            'countItemsOnEntry',
            LogCategory::forClass(self::class),
        );

        return $count->isSuccess() ? $count->getValue() : 0;
    }

    /**
     * Whether entry `$entryId` holds a row of connection `$connectionId` under another remote ID
     * than `$remoteId` whose episode number is the entry's own, which a leaf that names the entry by
     * its number left there, or null when the read failed. See
     * {@see \App\MediaServer\Sync\MediaServerSatelliteWriter::selectCanonicalEntry()}.
     */
    public function entryHoldsARowNamingIt(int $connectionId, int $entryId, string $remoteId): ?bool
    {
        $found = $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT EXISTS (SELECT 1 FROM mediaserver_entries mse JOIN media_entries me ON me.id = mse.media_entry_id
                             WHERE mse.media_entry_id = :entry_id AND mse.connection_id = :connection_id
                               AND mse.remote_id IS NOT :remote_id AND mse.entry_number = me.number)',
            [
                ':entry_id'      => [$entryId, SQLITE3_INTEGER],
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':remote_id'     => [$remoteId, SQLITE3_TEXT],
            ],
            'entryHoldsARowNamingIt',
            LogCategory::forClass(self::class),
        );

        return $found->isSuccess() ? $found->getValue() === 1 : null;
    }

    /** The folder of a canonical title, or null when it has none or the read failed. */
    public function titlePath(int $mediaTitleId): ?string
    {
        $fetch = $this->sqliteStatementRunner->fetchOne(
            'SELECT title_path FROM media_titles WHERE id = :id',
            [':id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'titlePath',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure() || $fetch->getValue() === null) {
            return null;
        }
        $path = RowCast::string($fetch->getValue()['title_path'] ?? '');

        return trim($path) === '' ? null : $path;
    }

    /**
     * How many of the server items given Tabularr first stored after it last recorded the
     * library's incremental baseline, which is when it last wrote the library's
     * `mediaserver_libraries` row. Such an item was not among the items the baseline counted,
     * because the baseline is recorded only when the app's rows match the server's items.
     *
     * An item counts when it has a file row and every row of it, its file rows and its title or
     * entry row, was first stored after that write. The title and entry rows are keyed by the
     * item's own id and keep the time they were first stored, but a file row is keyed by the
     * server's media source id, which Emby changes when a file changes in place, so a file row
     * alone would take a touched item for a new one.
     *
     * The library row's `updated_at` is the run marker of the run that recorded the baseline, or of
     * a later run that wrote the row again, and a row's `created_at` is the run marker of the run
     * that first stored it, so both are this host's clock. A later write of the library row only
     * moves the bound later, which counts fewer items and errs toward a full walk. An item
     * Tabularr does not track has no file row and is not counted. A failed read counts none.
     *
     * @param list<string> $remoteIds the item ids, as the walk read them
     */
    public function countItemsFirstStoredAfter(int $connectionId, string $libraryId, array $remoteIds): int
    {
        $count = 0;
        foreach (array_chunk(array_values(array_unique($remoteIds)), 500) as $chunk) {
            $ids = SqlFragment::inList('f.remote_id', $chunk, new SqlPlaceholderAllocator());
            $fetch = $this->sqliteStatementRunner->fetchAll(
                'SELECT COUNT(*) AS moved_in FROM (
                    SELECT f.remote_id, MIN(f.created_at) AS first_stored, MAX(l.updated_at) AS baseline_at
                      FROM mediaserver_files f
                      JOIN mediaserver_libraries l ON l.connection_id = f.connection_id AND l.remote_library_id = :library
                     WHERE f.connection_id = :cid AND ' . $ids->sql . '
                     GROUP BY f.remote_id
                 ) item
                 WHERE item.first_stored > item.baseline_at
                   AND NOT EXISTS (SELECT 1 FROM mediaserver_titles t
                                    WHERE t.connection_id = :cid AND t.remote_id = item.remote_id AND t.created_at <= item.baseline_at)
                   AND NOT EXISTS (SELECT 1 FROM mediaserver_entries e
                                    WHERE e.connection_id = :cid AND e.remote_id = item.remote_id AND e.created_at <= item.baseline_at)',
                $ids->bindings + [':cid' => [$connectionId, SQLITE3_INTEGER], ':library' => [$libraryId, SQLITE3_TEXT]],
                'countItemsFirstStoredAfter',
                LogCategory::forClass(self::class),
            );
            if ($fetch->isFailure()) {
                return 0;
            }
            $count += RowCast::int($fetch->getValue()[0]['moved_in'] ?? null);
        }

        return $count;
    }

    /**
     * The canonical title of each volume id given, keyed by volume id. A volume that no longer
     * exists is absent, and a failed read is empty, so the caller holds those rows.
     *
     * @param list<int> $volumeIds
     * @return array<int, int>
     */
    public function titleIdsOfVolumes(array $volumeIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($volumeIds)), 500) as $chunk) {
            $volumes = SqlFragment::inList('id', $chunk, new SqlPlaceholderAllocator());
            $fetch = $this->sqliteStatementRunner->fetchAll(
                'SELECT id, media_title_id FROM media_volumes WHERE ' . $volumes->sql,
                $volumes->bindings,
                'titleIdsOfVolumes',
                LogCategory::forClass(self::class),
            );
            if ($fetch->isFailure()) {
                return [];
            }
            foreach ($fetch->getValue() as $row) {
                $out[RowCast::int($row['id'] ?? null)] = RowCast::int($row['media_title_id'] ?? null);
            }
        }

        return $out;
    }

    /**
     * Matches a canonical title by external id, for title levels that carry no file such as
     * Plex show and artist rows. The precedence is tmdb, then tvdb, then imdb.
     *
     * Only a title whose folder lies under a served path matches. The same id can sit on a
     * copy of one show in two library paths, and the first row would bind the server's show
     * to the copy in a path that does not name it.
     */
    public function resolveTitleIdByGuids(?int $tmdbId, ?int $tvdbId, ?string $imdbId, MediaServerServedPaths $servedPaths): ?int
    {
        $clauses = [];
        if ($tmdbId !== null && $tmdbId > 0) {
            $clauses[] = ['tmdb_id = :v', [$tmdbId, SQLITE3_INTEGER]];
        }
        if ($tvdbId !== null && $tvdbId > 0) {
            $clauses[] = ['tvdb_id = :v', [$tvdbId, SQLITE3_INTEGER]];
        }
        if ($imdbId !== null && trim($imdbId) !== '') {
            $clauses[] = ['imdb_id = :v', [trim($imdbId), SQLITE3_TEXT]];
        }
        foreach ($clauses as [$where, $binding]) {
            $fetch = $this->sqliteStatementRunner->fetchAll(
                'SELECT id, title_path FROM media_titles WHERE ' . $where . ' ORDER BY id',
                [':v' => $binding],
                'resolveTitleIdByGuids',
                LogCategory::forClass(self::class),
            );
            if ($fetch->isFailure()) {
                continue;
            }
            foreach ($fetch->getValue() as $row) {
                $id = RowCast::int($row['id'] ?? null);
                if ($id > 0 && $servedPaths->holds(RowCast::string($row['title_path'] ?? ''))) {
                    $servedPaths->rememberTitle($id, true);
                    return $id;
                }
            }
        }
        return null;
    }

    /**
     * Resolves the tracked titles whose files live under one of `$scopePaths`, each with
     * every remote item this connection holds for it. This is the in-scope title set a
     * scoped pass targets rather than walking a whole library; see docs/MEDIA_SERVERS.md "How
     * the app reads a server". Each scope path is matched both
     * exactly and as a subtree, through {@see PathScopeCondition}.
     *
     * A title can hold several remote items. The same folder can be a location of two server
     * libraries, and a server can split one title into two items in one library. A targeted
     * pass that knows only one of them refreshes one and its sweep deletes the other; see
     * docs/MEDIA_SERVERS.md "How the app reads a server". A title the connection has
     * never synced carries an empty list.
     *
     * Remote items are deduplicated by `remote_id` and ordered by library, then by remote id
     * as an integer and then as text, so the order is the same across query plans and scope
     * chunks. A null, empty or `'0'` remote id or library id is a placeholder rather than an
     * identifier.
     *
     * Spelling the path predicate as `mf.file_path = :p OR mf.file_path LIKE :px ESCAPE '\'`,
     * one OR-group per path, has two faults. LIKE is planner-invisible against the BINARY
     * `file_path` b-trees, so resolving one scope walks every live row, at 152 ms on the live
     * library whether the scope is one folder or the Movies root. And the groups are not
     * chunked, so a scope past SQLite's expression-depth cap fails to prepare and the scoped
     * pass resolves no titles.
     *
     * `title_path` is the only handle an unresolved title offers to
     * {@see \App\MediaServer\Support\MediaServerScopeDispatch}, which narrows the fallback
     * walk to the library that contains it.
     *
     * @param list<string> $scopePaths
     * @return array<int, MediaServerInScopeTitle> keyed by media_title_id
     */
    public function resolveInScopeTitles(int $connectionId, MediaServerService $service, array $scopePaths): array
    {
        $scopeChunks = PathScopeCondition::chunks($scopePaths, []);
        if ($scopeChunks === []) {
            return [];
        }

        $rows = [];
        foreach ($scopeChunks as $scope) {
            $fetch = $this->sqliteStatementRunner->fetchAll(
                'SELECT /* bulk-read-allow: one row per title and remote item under the scope paths, read by the media server worker */ DISTINCT mi.media_title_id AS media_title_id,
                        pt.remote_id   AS remote_id,
                        pt.library_type AS library_type,
                        pt.remote_library_id  AS remote_library_id,
                        mt.title_path  AS title_path, mt.title AS title, mt.kind AS kind,
                        mt.tvdb_id AS tvdb_id, mt.tmdb_id AS tmdb_id
                   FROM media_files mf' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT . '
                   JOIN media_items mi ON mi.id = mf.media_item_id
                   LEFT JOIN media_titles mt ON mt.id = mi.media_title_id
                   LEFT JOIN mediaserver_titles pt
                          ON pt.media_title_id = mi.media_title_id
                         AND pt.connection_id  = :cid
                         AND pt.service        = ' . $service->sqlLiteral() . '
                  WHERE mf.deleted_at IS NULL
                    AND (' . $scope->sql . ')',
                $scope->bindings + [':cid' => [$connectionId, SQLITE3_INTEGER]],
                'resolveInScopeTitles',
                LogCategory::forClass(self::class),
            );
            if ($fetch->isFailure()) {
                return [];
            }
            foreach ($fetch->getValue() as $row) {
                $rows[] = $row;
            }
        }

        /** @var array<int, array{title: string|null, kind: string|null, title_path: string|null, remote_items: array<string, MediaServerRemoteItem>, tvdb_id: int|null, tmdb_id: int|null}> $collected */
        $collected = [];
        foreach ($rows as $row) {
            $mediaTitleId = RowCast::int($row['media_title_id'] ?? null);
            if ($mediaTitleId < 1) {
                continue;
            }
            $titlePath = self::identifierOrNull($row['title_path'] ?? null, false);
            $collected[$mediaTitleId] ??= [
                'title'        => self::identifierOrNull($row['title'] ?? null, false),
                'kind'         => self::identifierOrNull($row['kind'] ?? null, false),
                'title_path'   => $titlePath,
                'remote_items' => [],
                'tvdb_id'      => self::positiveIdOrNull($row['tvdb_id'] ?? null),
                'tmdb_id'      => self::positiveIdOrNull($row['tmdb_id'] ?? null),
            ];

            $remoteId = self::identifierOrNull($row['remote_id'] ?? null, true);
            if ($remoteId === null) {
                continue;
            }
            // Keyed by the remote id as a string key so a nested scope's repeats collapse.
            // PHP coerces a numeric key to int, so the value carries the id and the key is
            // never read back.
            $collected[$mediaTitleId]['remote_items'][$remoteId] = [
                'remote_id'         => $remoteId,
                'library_type'      => self::identifierOrNull($row['library_type'] ?? null, false),
                'remote_library_id' => self::identifierOrNull($row['remote_library_id'] ?? null, true),
            ];
        }

        $out = [];
        foreach ($collected as $mediaTitleId => $title) {
            $items = array_values($title['remote_items']);
            usort($items, self::compareRemoteItems(...));
            $out[$mediaTitleId] = ['title' => $title['title'], 'kind' => $title['kind'], 'title_path' => $title['title_path'], 'remote_items' => $items, 'tvdb_id' => $title['tvdb_id'], 'tmdb_id' => $title['tmdb_id']];
        }

        return $out;
    }

    /**
     * The files a walk of each library reads, keyed by remote library id. A show or album
     * counts its `leaf_count`, and a movie counts one. A library with no title row is absent.
     * Reading `leaf_count` costs 0.12 to 0.19 s per connection on the reference library, against
     * 0.24 to 2.0 s for counting `mediaserver_files`, and differs from that count by under 1%.
     *
     * @param list<string> $libraryIds
     * @return array<array-key, int> a numeric library id arrives as an int key
     */
    public function libraryFileCounts(int $connectionId, array $libraryIds): array
    {
        if ($libraryIds === []) {
            return [];
        }
        $libraries = SqlFragment::inList('remote_library_id', $libraryIds, new SqlPlaceholderAllocator());
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT remote_library_id, SUM(MAX(COALESCE(leaf_count, 0), 1)) AS files
               FROM mediaserver_titles
              WHERE connection_id = :cid AND ' . $libraries->sql . '
              GROUP BY remote_library_id',
            $libraries->bindings + [':cid' => [$connectionId, SQLITE3_INTEGER]],
            'libraryFileCounts',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return [];
        }

        $out = [];
        foreach ($fetch->getValue() as $row) {
            $out[RowCast::string($row['remote_library_id'] ?? null)] = RowCast::int($row['files'] ?? null);
        }

        return $out;
    }

    /**
     * Orders remote items by library, then by remote id as an integer and then as text. The
     * id comparison matches the shared-file winner in
     * {@see MediaServerFileRepository::upsertFile()}.
     *
     * @param MediaServerRemoteItem $a
     * @param MediaServerRemoteItem $b
     */
    private static function compareRemoteItems(array $a, array $b): int
    {
        return [$a['remote_library_id'] ?? '', Cast::toInt($a['remote_id']), $a['remote_id']]
            <=> [$b['remote_library_id'] ?? '', Cast::toInt($b['remote_id']), $b['remote_id']];
    }

    /** A provider id column's value, or null where it holds none, zero, or less. */
    private static function positiveIdOrNull(mixed $value): ?int
    {
        $id = RowCast::int($value);
        return $id > 0 ? $id : null;
    }

    /**
     * A stored identifier as a non-empty string, or null. With `$zeroIsNull` a `'0'` is also
     * null, because a remote or library id of 0 is a placeholder the server never issues.
     */
    private static function identifierOrNull(mixed $value, bool $zeroIsNull): ?string
    {
        if ($value === null) {
            return null;
        }
        $string = RowCast::string($value);
        if ($string === '' || ($zeroIsNull && $string === '0')) {
            return null;
        }

        return $string;
    }

    /**
     * Whether any live media_file under $localPrefix was created after $since. This is the
     * app-side staleness signal for the library watermark gate: a library unchanged on the
     * server still needs a walk when the app started tracking files beneath it after the
     * last walk, through a new library path or a scan that registered files the server
     * indexed long ago. Matched-only decoration happens during a walk, so without this check
     * those titles never gain satellite rows.
     *
     * Spelled as a full scan the read costs 93 ms each time, and the path index answers the
     * same question in 0.02 ms once the predicate is spelled as a range.
     *
     * `$counts` is asked about each such file by its path, when the caller can leave some out,
     * and only a file it says yes to counts. The rows are read one at a time and the read stops
     * at the first file that counts. {@see \App\MediaServer\Sync\MediaServerWalkCover::counts()}
     * is that question for a server whose change feed a scan read up to the present.
     *
     * @param ?\Closure(string): bool $counts whether a file counts, by its path, or null when every file does
     */
    public function hasLiveFilesAddedSince(string $localPrefix, string $since, ?\Closure $counts = null): bool
    {
        if ($since === '') {
            return false;
        }
        $scopeChunks = PathScopeCondition::chunks([$localPrefix], []);
        if ($scopeChunks === []) {
            return false;
        }
        $scope = $scopeChunks[0];

        if ($counts === null) {
            $fetch = $this->sqliteStatementRunner->fetchOne(
                'SELECT 1 AS hit FROM media_files' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT
                . ' WHERE deleted_at IS NULL AND created_at > :since AND (' . $scope->sql . ')',
                $scope->bindings + [':since' => [$since, SQLITE3_TEXT]],
                'hasLiveFilesAddedSince',
                LogCategory::forClass(self::class),
            );

            return $fetch->isSuccess() && $fetch->getValue() !== null;
        }

        $hit = false;
        $read = $this->sqliteStatementRunner->fetchUntil(
            'SELECT file_path FROM media_files' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT
            . ' WHERE deleted_at IS NULL AND created_at > :since AND (' . $scope->sql . ')',
            $scope->bindings + [':since' => [$since, SQLITE3_TEXT]],
            'hasLiveFilesAddedSince',
            static function (array $row) use ($counts, &$hit): bool {
                $hit = $counts(Cast::toString($row['file_path'] ?? ''));

                return !$hit;
            },
            LogCategory::forClass(self::class),
        );

        return $read->isSuccess() && $hit;
    }

    /**
     * How many live media files Tabularr indexes under the folders, which prices a walk of a
     * server library whose size no earlier read stored, see
     * {@see \App\MediaServer\Support\MediaServerScopeCost::walkCostsLess()}. Folders of one
     * library do not hold each other, so no file counts twice. A read that fails counts nothing,
     * which prices the walk at its fixed cost alone.
     *
     * @param list<string> $folders
     */
    public function liveFileCount(array $folders): int
    {
        $total = 0;
        foreach (PathScopeCondition::chunks($folders, []) as $scope) {
            $fetch = $this->sqliteStatementRunner->fetchOne(
                'SELECT COUNT(*) AS c FROM media_files' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT
                . ' WHERE deleted_at IS NULL AND (' . $scope->sql . ')',
                $scope->bindings,
                'liveFileCount',
                LogCategory::forClass(self::class),
            );
            if ($fetch->isFailure()) {
                return 0;
            }
            $total += RowCast::int($fetch->getValue()['c'] ?? 0);
        }

        return $total;
    }

    /**
     * Whether any live media file under $localPrefix that Tabularr started tracking after
     * $since holds no satellite row of this connection and may be an item the server saved
     * before `$savedWatermark`. This is the incremental walk's coverage check.
     *
     * {@see hasLiveFilesAddedSince()} asks whether the app started tracking anything new
     * here, which a filtered walk cannot act on, because a file the app registered yesterday
     * may correspond to a server item saved years ago and `MinDateLastSaved` never returns
     * it. Asking here whether any of it is still undecorated keeps the check from firing on
     * every scan that adds files: newly added files are usually new on the server too, so
     * the filtered pass decorated them and this returns false.
     *
     * Two kinds of file are left out, because a full walk cannot find a row for either. A file
     * that accompanies media, such as a subtitle, an NFO file, or an image, never gets a server
     * row, so only the extensions of {@see FileTypeService::primaryMediaExtensions()} count. A
     * file whose mtime is newer than `$savedWatermark` by more than
     * {@see SettingsRegistry::MEDIASERVER_WALK_NEW_FILE_CLOCK_MARGIN_SECONDS} was written after
     * the watermark, so the server cannot have saved it before the watermark, and the filtered
     * walk lists every item saved since. The mtime is when the file was written and not when it
     * reached the folder, so a file moved in with an old mtime still counts, and so does one
     * whose mtime is later than `$now` by more than the margin, which no clock wrote truthfully.
     * A file {@see recordFileAbsences()} kept is left out the same way against the watermark of
     * the walk that proved it absent, so it stays out after later walks move the watermark past
     * its mtime, until the server lists it.
     *
     * `$counts` is asked about each such file by its path, when the caller can leave out more,
     * and only a file it says yes to counts. The rows are read one at a time and the read stops
     * at the first file that counts, so a long list of files that do not count costs a read of
     * them and nothing more. {@see \App\MediaServer\Sync\MediaServerWalkCover::counts()} is
     * that question for a server whose change feed a scan read up to the present.
     *
     * A file the server does not have and that still counts stays undecorated, and the full walk
     * it triggers advances `last_walked_at` past the file's `created_at`, which takes it out of
     * scope. One full walk and then quiet is the self-limiting property this check depends on.
     *
     * @param int $savedWatermark the library's stored watermark, in the server's clock
     * @param int $now this host's time, as a unix epoch
     * @param ?\Closure(string): bool $counts whether a file still counts, by its path, or null when every file does
     */
    public function hasUndecoratedFilesAddedSince(int $connectionId, MediaServerService $service, string $localPrefix, string $since, int $savedWatermark, int $now, ?\Closure $counts = null): bool
    {
        $hit = false;
        $read = $this->eachUndecoratedFileAddedSince(
            $connectionId,
            $service,
            $localPrefix,
            $since,
            $savedWatermark,
            $now,
            static function (string $filePath) use ($counts, &$hit): bool {
                if ($counts === null || $counts($filePath)) {
                    $hit = true;
                }

                return !$hit;
            },
        );

        // A read that failed counts nothing, as the check did when it asked for one row, and the
        // runner has logged why.
        return $read !== null && $read->isSuccess() && $hit;
    }

    /**
     * The titles that hold a file {@see hasUndecoratedFilesAddedSince()} counts, keyed by title
     * id, for a check that reads those titles again in place of the whole library. `$counts`
     * leaves out a file as it does there.
     *
     * @param ?\Closure(string): bool $counts whether a file still counts, by its path, or null when every file does
     * @return Result<array<int, true>>
     */
    public function titlesWithUndecoratedFilesAddedSince(int $connectionId, MediaServerService $service, string $localPrefix, string $since, int $savedWatermark, int $now, ?\Closure $counts = null): Result
    {
        $titles = [];
        $read = $this->eachUndecoratedFileAddedSince(
            $connectionId,
            $service,
            $localPrefix,
            $since,
            $savedWatermark,
            $now,
            static function (string $filePath, int $titleId) use ($counts, &$titles): bool {
                if ($titleId > 0 && ($counts === null || $counts($filePath))) {
                    $titles[$titleId] = true;
                }

                return true;
            },
        );
        if ($read !== null && $read->isFailure()) {
            return $read;
        }

        return Result::successWithArray($titles);
    }

    /**
     * Hands `$onFile` the path and title of each file {@see hasUndecoratedFilesAddedSince()}
     * describes, until it returns false. Returns null when there is nothing to read.
     *
     * @param callable(string, int): bool $onFile
     * @return Result<mixed>|null
     */
    private function eachUndecoratedFileAddedSince(int $connectionId, MediaServerService $service, string $localPrefix, string $since, int $savedWatermark, int $now, callable $onFile): ?Result
    {
        if ($since === '') {
            return null;
        }
        $scopeChunks = PathScopeCondition::chunks([$localPrefix], []);
        if ($scopeChunks === []) {
            return null;
        }
        $scope = $scopeChunks[0];
        $margin = SettingsRegistry::MEDIASERVER_WALK_NEW_FILE_CLOCK_MARGIN_SECONDS;
        $extensionBindings = [];
        foreach (FileTypeService::primaryMediaExtensions() as $index => $extension) {
            $extensionBindings[':ext' . $index] = [$extension, SQLITE3_TEXT];
        }

        /* sql-identifier: the IN list is placeholders built above, with every value bound */
        return $this->sqliteStatementRunner->fetchUntil(
            'SELECT mf.file_path AS file_path, mi.media_title_id AS media_title_id FROM media_files mf' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT
            . ' JOIN media_items mi ON mi.id = mf.media_item_id'
            . ' WHERE mf.deleted_at IS NULL AND mf.created_at > :since AND (' . $scope->sql . ')'
            . ' AND lower(mf.file_extension) IN (' . implode(', ', array_keys($extensionBindings)) . ')'
            . ' AND (mf.file_mtime > :not_yet OR (mf.file_mtime <= :written_through AND NOT EXISTS (
                    SELECT 1 FROM "runtime"."mediaserver_file_absences" fa
                     WHERE fa.connection_id = :cid
                       AND fa.media_file_id = mf.id
                       AND mf.file_mtime    > fa.read_from + :margin
                )))'
            . ' AND NOT EXISTS (
                    SELECT 1 FROM mediaserver_files msf
                     WHERE msf.media_file_id = mf.id
                       AND msf.connection_id = :cid
                       AND msf.service       = ' . $service->sqlLiteral() . '
                )',
            $scope->bindings + $extensionBindings + [
                ':since'           => [$since, SQLITE3_TEXT],
                ':cid'             => [$connectionId, SQLITE3_INTEGER],
                ':written_through' => [$savedWatermark + $margin, SQLITE3_INTEGER],
                ':not_yet'         => [$now + $margin, SQLITE3_INTEGER],
                ':margin'          => [$margin, SQLITE3_INTEGER],
            ],
            'undecoratedFilesAddedSince',
            static fn(array $row): bool => $onFile(Cast::toString($row['file_path'] ?? ''), RowCast::int($row['media_title_id'] ?? null)),
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The id of the newest media file Tabularr tracks, or 0 when it tracks none. A file with a
     * greater id was tracked after this was read, because ids only grow.
     *
     * @return Result<int>
     */
    public function newestMediaFileId(): Result
    {
        return $this->sqliteStatementRunner->fetchScalarInt('SELECT MAX(id) FROM media_files', [], 'newestMediaFileId', LogCategory::forClass(self::class));
    }

    /**
     * Ends every file absence of one connection. The no-match check calls it when it is raised,
     * because a walk whose paths matched no file proves no file absent.
     *
     * @return Result<int> the rows ended
     */
    public function forgetFileAbsences(int $connectionId): Result
    {
        return $this->sqliteStatementRunner->execute(
            'DELETE FROM "runtime"."mediaserver_file_absences" WHERE connection_id = :cid',
            [':cid' => [$connectionId, SQLITE3_INTEGER]],
            'forgetFileAbsences',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Keeps, in `runtime.mediaserver_file_absences`, each live media file under $localPrefix
     * that a proven filtered walk of this connection has just found without an item, when
     * Tabularr tracked the file after `$since` and before the walk's listing started, which a
     * file id no greater than `$trackedThroughId` says, and wrote it after `$savedWatermark`, the watermark the walk read from, by more than
     * {@see SettingsRegistry::MEDIASERVER_WALK_NEW_FILE_CLOCK_MARGIN_SECONDS}.
     *
     * Such a walk proves the server had not scanned the file. Its item cannot be older than the
     * file's bytes, so it would have been saved after the watermark, and the walk listed every item
     * saved since while Tabularr already tracked the file. Every proven walk after it reads from
     * the watermark the one before it took, so an item the server saves later is listed by one of
     * them, and {@see hasUndecoratedFilesAddedSince()} leaves the file out until then rather than
     * only until the watermark passes its mtime. A file Tabularr tracked after the listing started
     * is not kept, because the listing may have passed its item before Tabularr tracked it. The
     * bound is a file id rather than a time, because a scan tracks its new files and walks within
     * the same second, which a time of whole seconds cannot order. A row that
     * exists keeps its older watermark, and the rows of files the server lists now or that are no
     * longer live go first.
     *
     * @param int $savedWatermark the watermark the walk read from, in the server's clock
     * @param int $trackedThroughId the newest media file id when the walk's listing started, see {@see newestMediaFileId()}
     * @param int $now this host's time, as a unix epoch
     * @return Result<int> the rows kept
     */
    public function recordFileAbsences(int $connectionId, MediaServerService $service, string $localPrefix, string $since, int $savedWatermark, int $trackedThroughId, int $now): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($since === '') {
            return Result::successWithInt(0, 'No full walk yet, so no file absence is kept.', LogLevel::Debug)->withCategory($category);
        }
        $scopeChunks = PathScopeCondition::chunks([$localPrefix], []);
        if ($scopeChunks === []) {
            return Result::successWithInt(0, 'No path to keep file absences under.', LogLevel::Debug)->withCategory($category);
        }
        $scope = $scopeChunks[0];
        $margin = SettingsRegistry::MEDIASERVER_WALK_NEW_FILE_CLOCK_MARGIN_SECONDS;
        $extensionBindings = [];
        foreach (FileTypeService::primaryMediaExtensions() as $index => $extension) {
            $extensionBindings[':ext' . $index] = [$extension, SQLITE3_TEXT];
        }

        $forgot = $this->sqliteStatementRunner->execute(
            'DELETE FROM "runtime"."mediaserver_file_absences"
              WHERE connection_id = :cid
                AND (EXISTS (SELECT 1 FROM mediaserver_files msf
                              WHERE msf.media_file_id = mediaserver_file_absences.media_file_id
                                AND msf.connection_id = :cid
                                AND msf.service       = ' . $service->sqlLiteral() . ')
                  OR NOT EXISTS (SELECT 1 FROM media_files mf
                                  WHERE mf.id = mediaserver_file_absences.media_file_id
                                    AND mf.deleted_at IS NULL))',
            [':cid' => [$connectionId, SQLITE3_INTEGER]],
            'recordFileAbsences',
            $category,
        );
        if ($forgot->isFailure()) {
            return $forgot;
        }

        /* sql-identifier: the IN list is placeholders built above, with every value bound */
        return $this->sqliteStatementRunner->execute(
            'INSERT OR IGNORE INTO "runtime"."mediaserver_file_absences" (connection_id, media_file_id, read_from, proven_at)
             SELECT :cid, mf.id, :read_from, :proven_at FROM media_files mf' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT
            . ' WHERE mf.deleted_at IS NULL AND mf.created_at > :since AND mf.id <= :tracked_through AND (' . $scope->sql . ')'
            . ' AND lower(mf.file_extension) IN (' . implode(', ', array_keys($extensionBindings)) . ')'
            . ' AND mf.file_mtime > :written_through AND mf.file_mtime <= :not_yet'
            . ' AND NOT EXISTS (
                    SELECT 1 FROM mediaserver_files msf
                     WHERE msf.media_file_id = mf.id
                       AND msf.connection_id = :cid
                       AND msf.service       = ' . $service->sqlLiteral() . '
                )',
            $scope->bindings + $extensionBindings + [
                ':cid'             => [$connectionId, SQLITE3_INTEGER],
                ':read_from'       => [$savedWatermark, SQLITE3_INTEGER],
                ':proven_at'       => [DbClock::fromTimestamp($now), SQLITE3_TEXT],
                ':since'           => [$since, SQLITE3_TEXT],
                ':tracked_through' => [$trackedThroughId, SQLITE3_INTEGER],
                ':written_through' => [$savedWatermark + $margin, SQLITE3_INTEGER],
                ':not_yet'         => [$now + $margin, SQLITE3_INTEGER],
            ],
            'recordFileAbsences',
            $category,
        );
    }

    /**
     * Every album title with at least one live file under `$scopePaths`, as
     * `media_title_id => title_path`.
     *
     * The coverage check for an artist-scoped music pass, and the reason that pass may
     * exist. Its filter is tag-based, keyed on which artist is credited on the album, while
     * the app's scope is folder-based, keyed on which directory the files sit in. The two
     * disagree when an album is filed under an artist's folder and credited to somebody
     * else, and when the server split an artist into two entities. Both failures return
     * fewer items with an HTTP 200.
     *
     * The pass therefore states in advance which titles it must come home with, and
     * {@see \App\Connections\Jellyfin\Services\JellyfinFamilySyncService} walks the library in full
     * when any is missing. It is album grain, because the canonical music title is the
     * album, so this is the unit the scoped pass reports touching with no path arithmetic in
     * between. That matters because a multi-disc album's tracks live one directory below its
     * title path and a folder-string comparison would call every one of them a miss.
     *
     * @param list<string> $scopePaths
     * @return array<int, string>
     */
    public function albumTitleIdsInScope(array $scopePaths): array
    {
        $scopeChunks = PathScopeCondition::chunks($scopePaths, []);
        if ($scopeChunks === []) {
            return [];
        }

        $out = [];
        foreach ($scopeChunks as $scope) {
            $fetch = $this->sqliteStatementRunner->fetchAll(
                'SELECT /* bulk-read-allow: one row per album under the scope paths */ DISTINCT mt.id AS media_title_id, mt.title_path AS title_path
                   FROM media_files mf' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT . '
                   JOIN media_items mi ON mi.id = mf.media_item_id
                   JOIN media_titles mt ON mt.id = mi.media_title_id
                  WHERE mf.deleted_at IS NULL
                    AND mt.kind = :album_kind
                    AND (' . $scope->sql . ')',
                [':album_kind' => [MediaKind::Music->titleKind(), SQLITE3_TEXT]] + $scope->bindings,
                'albumTitleIdsInScope',
                LogCategory::forClass(self::class),
            );
            if ($fetch->isFailure()) {
                // A failed lookup must not read as nothing expected, which would let a
                // scoped pass declare perfect coverage of an empty set. Callers read [] as
                // an answer they cannot vouch for and walk instead.
                return [];
            }
            foreach ($fetch->getValue() as $row) {
                $id = RowCast::int($row['media_title_id'] ?? null);
                if ($id > 0) {
                    $out[$id] = RowCast::string($row['title_path'] ?? null);
                }
            }
        }

        return $out;
    }

    /**
     * The server's id of each of these titles in one of its libraries, as the connection's last
     * read stored it, keyed by title id. A title the connection holds in no row of that library
     * is left out, and so is every title when the read fails, which the caller reads as titles it
     * has no id for.
     *
     * @param list<int> $titleIds
     * @return array<int, list<string>>
     */
    public function storedIdsInLibrary(int $connectionId, string $remoteLibraryId, array $titleIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $in = SqlFragment::inList('media_title_id', $chunk, new SqlPlaceholderAllocator());
            /* sql-identifier: the IN list is a SqlFragment run of bound placeholders */
            $fetch = $this->sqliteStatementRunner->fetchAll(
                'SELECT media_title_id, remote_id FROM mediaserver_titles
                  WHERE connection_id = :cid AND remote_library_id = :library AND ' . $in->sql,
                [':cid' => [$connectionId, SQLITE3_INTEGER], ':library' => [$remoteLibraryId, SQLITE3_TEXT], ...$in->bindings],
                'storedIdsInLibrary',
                LogCategory::forClass(self::class),
            );
            if ($fetch->isFailure()) {
                return [];
            }
            foreach ($fetch->getValue() as $row) {
                $remoteId = RowCast::string($row['remote_id'] ?? null);
                if ($remoteId !== '') {
                    $out[RowCast::int($row['media_title_id'] ?? null)][] = $remoteId;
                }
            }
        }

        return $out;
    }

    /**
     * The mtime of each title's oldest live file, keyed by title id, over every live file of
     * the title rather than only those in a pass's scope, because a scope can name one file of
     * an album. A title with no live file is absent, and a failed read is empty, so the caller
     * takes every title as one the server may hold.
     *
     * @param list<int> $titleIds
     * @return array<int, int>
     */
    public function oldestLiveFileMtimes(array $titleIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $titles = SqlBoundList::in('mi.media_title_id', $chunk, new SqlPlaceholderAllocator());
            $fetch = $this->sqliteStatementRunner->fetchAll(
                'SELECT mi.media_title_id AS media_title_id, MIN(mf.file_mtime) AS oldest
                   FROM media_items mi
                   JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
                  WHERE ' . $titles->sql . '
                  GROUP BY mi.media_title_id',
                $titles->bindings,
                'oldestLiveFileMtimes',
                LogCategory::forClass(self::class),
            );
            if ($fetch->isFailure()) {
                return [];
            }
            foreach ($fetch->getValue() as $row) {
                $out[RowCast::int($row['media_title_id'] ?? null)] = RowCast::int($row['oldest'] ?? null);
            }
        }

        return $out;
    }

    /**
     * Each album of `$titleIds` with a live track this connection holds no file row of, keyed by
     * title id, with the mtime of the oldest such track, the mtime of the newest live track the
     * connection does hold a file row of, which is null when it holds none, and the server's ID
     * of one track the connection holds a file row of in each folder that holds a missing track,
     * which is null when such a folder holds none. A track is a file of a primary media
     * extension, so a cover image no server lists is not one. With `$trackedAfter`, the
     * library's last full walk, a track Tabularr tracked before it does not count as missing. A
     * failed read is null, which the caller takes as an answer it cannot vouch for.
     *
     * @param list<int> $titleIds
     * @return array<int, array{oldest: int, newest_listed: int|null, listed_beside: list<string>|null}>|null
     */
    public function albumsWithUnlistedTracks(int $connectionId, array $titleIds, ?string $trackedAfter = null): ?array
    {
        $since = $trackedAfter !== null && $trackedAfter !== '' ? $trackedAfter : null;
        /** @var array<int, array<string, array{missing: int|null, listed: string|null}>> $folders */
        $folders = [];
        /** @var array<int, int> $newestListed */
        $newestListed = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 400) as $chunk) {
            $allocator = new SqlPlaceholderAllocator();
            $titles = SqlBoundList::in('mi.media_title_id', $chunk, $allocator);
            $extensions = SqlFragment::inList('lower(mf.file_extension)', FileTypeService::primaryMediaExtensions(), $allocator);
            $fetch = $this->sqliteStatementRunner->fetchAll(
                'SELECT mi.media_title_id AS media_title_id, mf.file_path AS file_path, mf.file_mtime AS file_mtime,
                        mf.created_at AS created_at, f.remote_id AS remote_id
                   FROM media_items mi
                   JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
                   LEFT JOIN mediaserver_files f ON f.media_file_id = mf.id AND f.connection_id = :cid
                  WHERE ' . $titles->sql . '
                    AND ' . $extensions->sql . '
                  ORDER BY mf.id',
                [':cid' => [$connectionId, SQLITE3_INTEGER]] + $titles->bindings + $extensions->bindings,
                'albumsWithUnlistedTracks',
                LogCategory::forClass(self::class),
            );
            if ($fetch->isFailure()) {
                return null;
            }
            foreach ($fetch->getValue() as $row) {
                $titleId = RowCast::int($row['media_title_id'] ?? null);
                $folder = dirname(PathNormalizer::toUnix(RowCast::string($row['file_path'] ?? null)));
                $mtime = RowCast::int($row['file_mtime'] ?? null);
                $remoteId = RowCast::nullableString($row['remote_id'] ?? null);
                $slot = $folders[$titleId][$folder] ?? ['missing' => null, 'listed' => null];
                if ($remoteId !== null && $remoteId !== '') {
                    $slot['listed'] ??= $remoteId;
                    $newestListed[$titleId] = max($newestListed[$titleId] ?? $mtime, $mtime);
                } elseif ($since === null || RowCast::string($row['created_at'] ?? null) > $since) {
                    $slot['missing'] = min($slot['missing'] ?? $mtime, $mtime);
                }
                $folders[$titleId][$folder] = $slot;
            }
        }
        $out = [];
        foreach ($folders as $titleId => $byFolder) {
            $oldest = null;
            $beside = [];
            foreach ($byFolder as $slot) {
                if ($slot['missing'] === null) {
                    continue;
                }
                $oldest = min($oldest ?? $slot['missing'], $slot['missing']);
                $beside = $beside === null || $slot['listed'] === null ? null : [...$beside, $slot['listed']];
            }
            if ($oldest !== null) {
                $out[$titleId] = ['oldest' => $oldest, 'newest_listed' => $newestListed[$titleId] ?? null, 'listed_beside' => $beside];
            }
        }

        return $out;
    }

    /**
     * Each show this connection holds a title row of in one library, keyed by the server's id
     * for the show, with its title, the episode count the server gave when Tabularr last read
     * the show, the time the server gave as the show's last update then, as Unix seconds in the
     * server's clock, and how many of the server's episodes Tabularr holds a file row of for it.
     *
     * The rows are this server's file rows of the title's live files in the library, counted
     * by the server's episode id, so a file in two versions counts once, as the server counts
     * its episode once. A file Tabularr's own scan finds deleted loses its file rows in the
     * same transaction, see {@see \App\Library\Cleanup\RegenerableFileDataCleaner::purgeByScope()},
     * so it stops counting without a read of the server. A failed read is null, which the
     * caller takes as no count at all.
     *
     * @return array<array-key, array{media_title_id: int, leaf_count: int|null, updated: int|null, rows: int}>|null a numeric
     *         remote id arrives as an int key
     */
    public function showEpisodeRows(int $connectionId, string $libraryId): ?array
    {
        $bindings = [':cid' => [$connectionId, SQLITE3_INTEGER], ':lib' => [$libraryId, SQLITE3_TEXT]];
        $titles = $this->sqliteStatementRunner->fetchAll(
            'SELECT remote_id, media_title_id, leaf_count, remote_updated_at
               FROM mediaserver_titles
              WHERE connection_id = :cid AND remote_library_id = :lib AND remote_id IS NOT NULL AND remote_id != \'\'',
            $bindings,
            'showEpisodeRows',
            LogCategory::forClass(self::class),
        );
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow: one row per series of one media server library */ mi.media_title_id AS media_title_id, COUNT(DISTINCT f.remote_id) AS episodes
               FROM mediaserver_files f
               JOIN media_files mf ON mf.id = f.media_file_id AND mf.deleted_at IS NULL
               JOIN media_items mi ON mi.id = mf.media_item_id
              WHERE f.connection_id = :cid AND f.remote_library_id = :lib
              GROUP BY mi.media_title_id',
            $bindings,
            'showEpisodeRows',
            LogCategory::forClass(self::class),
        );
        if ($titles->isFailure() || $rows->isFailure()) {
            return null;
        }
        $episodesByTitle = [];
        foreach ($rows->getValue() as $row) {
            $episodesByTitle[RowCast::int($row['media_title_id'] ?? null)] = RowCast::int($row['episodes'] ?? null);
        }
        $out = [];
        foreach ($titles->getValue() as $row) {
            $titleId = RowCast::int($row['media_title_id'] ?? null);
            $out[RowCast::string($row['remote_id'] ?? null)] = [
                'media_title_id' => $titleId,
                'leaf_count'     => RowCast::nullableInt($row['leaf_count'] ?? null),
                'updated'        => DbClock::parse(RowCast::string($row['remote_updated_at'] ?? null)),
                'rows'           => $episodesByTitle[$titleId] ?? 0,
            ];
        }

        return $out;
    }

    /**
     * The time the server gave as each of the episodes `$remoteIds` last updated, when Tabularr
     * last read it, as Unix seconds in the server's clock, keyed by the server's id for the
     * episode. An episode Tabularr holds no row of, or whose row holds no time, is left out, and
     * a failed read is null.
     *
     * @param list<string> $remoteIds
     * @return array<array-key, int>|null a numeric remote id arrives as an int key
     */
    public function entryUpdateStamps(int $connectionId, array $remoteIds): ?array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($remoteIds)), 500) as $chunk) {
            $ids = SqlFragment::inList('remote_id', $chunk, new SqlPlaceholderAllocator());
            $fetch = $this->sqliteStatementRunner->fetchAll(
                // One row for each id of a chunk of at most 500 ids, because (connection_id, remote_id) is unique.
                'SELECT remote_id, remote_updated_at FROM mediaserver_entries /* bulk-read-allow */ WHERE connection_id = :cid AND ' . $ids->sql,
                [':cid' => [$connectionId, SQLITE3_INTEGER], ...$ids->bindings],
                'entryUpdateStamps',
                LogCategory::forClass(self::class),
            );
            if ($fetch->isFailure()) {
                return null;
            }
            foreach ($fetch->getValue() as $row) {
                $stamp = DbClock::parse(RowCast::string($row['remote_updated_at'] ?? null));
                if ($stamp !== null) {
                    $out[RowCast::string($row['remote_id'] ?? null)] = $stamp;
                }
            }
        }

        return $out;
    }

    /**
     * The title whose folder is one of `$localPaths` and holds a live file, or null. The check
     * of each show reads a show it holds no row of only when Tabularr tracks a title in its
     * folder, because a server library can hold folders Tabularr never scans.
     *
     * @param list<string> $localPaths
     */
    public function liveTitleIdAtAnyPath(array $localPaths): ?int
    {
        if ($localPaths === []) {
            return null;
        }
        $paths = SqlFragment::inList('t.title_path', $localPaths, new SqlPlaceholderAllocator());
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT t.id AS id
               FROM media_titles t
              WHERE ' . $paths->sql . '
                AND EXISTS (SELECT 1 FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL WHERE mi.media_title_id = t.id)
              LIMIT 1',
            $paths->bindings,
            'liveTitleIdAtAnyPath',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure() || $fetch->getValue() === []) {
            return null;
        }

        return RowCast::int($fetch->getValue()[0]['id'] ?? null);
    }
}
