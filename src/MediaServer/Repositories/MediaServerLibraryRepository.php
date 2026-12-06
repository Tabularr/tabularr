<?php

declare(strict_types=1);

namespace App\MediaServer\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\MediaServer\MediaServerService;
use App\MediaServer\ValueObjects\MediaServerLibraryState;

/**
 * Writes and reads `mediaserver_libraries`, the registry of a connection's remote
 * libraries with their freshness watermark and incremental baseline. See
 * docs/MEDIA_SERVERS.md "How the app reads a server".
 */
class MediaServerLibraryRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase                     $mainDatabase,
        SqliteRunnerFactory              $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    // The library registry and freshness watermark. See docs/MEDIA_SERVERS.md "How the app
    // reads a server".
    //
    // The pair speaks in {@see MediaServerLibraryState}, which carries a TEXT `remote_library_id`
    // and three opaque version stamps each service fills as it can. The id is TEXT because
    // Jellyfin's are 32 hex characters and cast to 0 as ints, and an int key drops every
    // Jellyfin row from the map.

    /**
     * Loads a connection's stored per-library freshness watermarks, keyed by
     * `remote_library_id`. The plain-scan gate reads these once per connection and skips
     * walking a library whose stored {@see MediaServerLibraryState} still matches the
     * one the server currently reports.
     *
     * Keys are `array-key` rather than `string`, because PHP coerces a numeric-string array
     * key to int, so Plex's `'17'` arrives as int `17` while Jellyfin's 32-hex id stays a
     * string. Lookups are unaffected, since PHP normalizes the subscript the same way, and
     * declaring `array<string, …>` would be a type the array does not have.
     *
     * @return array<array-key, MediaServerLibraryState>
     */
    public function getLibraryStates(int $connectionId): array
    {
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT remote_library_id, uuid, title, library_type, remote_updated_at, remote_scanned_at, remote_content_changed_at,
                    last_walked_at, remote_saved_watermark, walked_entry_total
               FROM mediaserver_libraries WHERE connection_id = :cid',
            [':cid' => [$connectionId, SQLITE3_INTEGER]],
            'getLibraryStates',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return [];
        }
        $out = [];
        foreach ($fetch->getValue() as $row) {
            // Keyed by the TEXT remote_library_id verbatim: Plex's numeric strings, Emby's numeric
            // strings and Jellyfin's 32-hex ids alike.
            $libraryId = trim(RowCast::string($row['remote_library_id'] ?? null));
            if ($libraryId === '') {
                continue;
            }
            $out[$libraryId] = new MediaServerLibraryState(
                libraryId             : $libraryId,
                uuid                  : RowCast::nullableString($row['uuid'] ?? null),
                title                 : RowCast::nullableString($row['title'] ?? null),
                libraryType           : RowCast::nullableString($row['library_type'] ?? null),
                remoteUpdatedAt       : RowCast::nullableInt($row['remote_updated_at'] ?? null),
                remoteScannedAt       : RowCast::nullableInt($row['remote_scanned_at'] ?? null),
                remoteContentChangedAt: RowCast::nullableInt($row['remote_content_changed_at'] ?? null),
                lastWalkedAt          : RowCast::nullableString($row['last_walked_at'] ?? null),
                remoteSavedWatermark  : RowCast::nullableInt($row['remote_saved_watermark'] ?? null),
                walkedEntryTotal      : RowCast::nullableInt($row['walked_entry_total'] ?? null),
            );
        }
        return $out;
    }

    /**
     * Persists a library's freshness watermark after a complete walk. It is keyed on
     * (connection_id, remote_library_id), the INSERT preserves `created_at`, and the ON CONFLICT
     * branch refreshes everything else. The stamp trio is stored verbatim, because those are
     * opaque version stamps. Callers advance this only when the library's walk finished with
     * no failed page. An episode order the listing could not read keeps the stored one.
     *
     * @return Result<int>
     */
    public function upsertLibraryState(int $connectionId, MediaServerService $service, MediaServerLibraryState $state, string $now): Result
    {
        return $this->sqliteStatementRunner->execute(
            'INSERT INTO mediaserver_libraries
                (connection_id, service, remote_library_id, uuid, title, library_type,
                 remote_updated_at, remote_scanned_at, remote_content_changed_at,
                 last_walked_at, remote_saved_watermark, walked_entry_total, reads_nfo, episode_order, created_at, updated_at)
             VALUES
                (:cid, :service, :sid, :uuid, :title, :type, :updated, :scanned, :changed, :now, :mark, :entries, :nfo, :order, :now, :now)
             ON CONFLICT(connection_id, remote_library_id) DO UPDATE SET
                uuid = excluded.uuid, title = excluded.title, library_type = excluded.library_type,
                remote_updated_at = excluded.remote_updated_at, remote_scanned_at = excluded.remote_scanned_at,
                remote_content_changed_at = excluded.remote_content_changed_at,
                last_walked_at = excluded.last_walked_at,
                remote_saved_watermark = excluded.remote_saved_watermark,
                walked_entry_total = excluded.walked_entry_total,
                reads_nfo = excluded.reads_nfo,
                episode_order = COALESCE(excluded.episode_order, mediaserver_libraries.episode_order),
                updated_at = excluded.updated_at',
            [
                ':cid'     => [$connectionId, SQLITE3_INTEGER],
                ':service' => [$service->value, SQLITE3_TEXT],
                ':sid'     => [$state->libraryId, SQLITE3_TEXT],
                ':uuid'    => $this->nullableBinding($state->uuid, SQLITE3_TEXT),
                ':title'   => $this->nullableBinding($state->title, SQLITE3_TEXT),
                ':type'    => $this->nullableBinding($state->libraryType, SQLITE3_TEXT),
                ':updated' => $this->nullableBinding($state->remoteUpdatedAt, SQLITE3_INTEGER),
                ':scanned' => $this->nullableBinding($state->remoteScannedAt, SQLITE3_INTEGER),
                ':changed' => $this->nullableBinding($state->remoteContentChangedAt, SQLITE3_INTEGER),
                ':mark'    => $this->nullableBinding($state->remoteSavedWatermark, SQLITE3_INTEGER),
                ':entries' => $this->nullableBinding($state->walkedEntryTotal, SQLITE3_INTEGER),
                ':nfo'     => $this->nullableBinding($state->readsNfo === null ? null : (int) $state->readsNfo, SQLITE3_INTEGER),
                ':order'   => $this->nullableBinding($state->episodeOrder, SQLITE3_TEXT),
                ':now'     => [$now, SQLITE3_TEXT],
            ],
            'upsertLibraryState',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Refreshes display metadata from the server's lightweight library listing
     * without claiming that the library itself was walked.
     *
     * It is UPDATE-only, because a listing does not establish a complete satellite baseline
     * for a previously unseen library. The UUID, the remote stamps, the incremental baseline
     * and `last_walked_at` stay owned by a successful full walk. This narrow write lets Scan
     * and Update learn a remote rename without turning that cosmetic change into an
     * item-by-item refresh.
     *
     * It writes only a row whose title, type, NFO setting, or episode order differs, because every
     * pass reads the listing, and `updated_at` then stays the time a walk last wrote the row, which
     * {@see MediaServerTargetRepository::countItemsFirstStoredAfter()} reads as the time the
     * incremental baseline was recorded. A listing that could not read the episode order keeps the
     * stored one, as {@see upsertLibraryState()} does.
     *
     * @return Result<int>
     */
    public function updateLibraryDisplayMetadata(int $connectionId, MediaServerLibraryState $state, string $now): Result
    {
        return $this->sqliteStatementRunner->execute(
            'UPDATE mediaserver_libraries
                SET title = :title,
                    library_type = :type,
                    reads_nfo = :nfo,
                    episode_order = COALESCE(:order, episode_order),
                    updated_at = :now
              WHERE connection_id = :cid AND remote_library_id = :sid
                AND (title IS NOT :title OR library_type IS NOT :type OR reads_nfo IS NOT :nfo
                     OR (:order IS NOT NULL AND episode_order IS NOT :order))',
            [
                ':title' => $this->nullableBinding($state->title, SQLITE3_TEXT),
                ':type'  => $this->nullableBinding($state->libraryType, SQLITE3_TEXT),
                ':nfo'   => $this->nullableBinding($state->readsNfo === null ? null : (int) $state->readsNfo, SQLITE3_INTEGER),
                ':order' => $this->nullableBinding($state->episodeOrder, SQLITE3_TEXT),
                ':now'   => [$now, SQLITE3_TEXT],
                ':cid'   => [$connectionId, SQLITE3_INTEGER],
                ':sid'   => [$state->libraryId, SQLITE3_TEXT],
            ],
            'updateLibraryDisplayMetadata',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Advances the incremental baseline alone. It is the narrow counterpart to
     * {@see upsertLibraryState()} and the only write path a filtered walk may take.
     *
     * The narrowness is the point rather than an optimization. `upsertLibraryState()`'s ON
     * CONFLICT branch refreshes `last_walked_at` and the whole `remote_*` stamp trio, so a
     * filtered walk calling it would claim the library was seen in full at $now having
     * fetched only the changed items. The app-scope staleness check acts on that claim, so
     * the claim would suppress a full walk needed for newly tracked files.
     *
     * UPDATE rather than upsert, because with no row there is no baseline to advance and
     * inventing one writes a watermark for a library nothing walked.
     *
     * @return Result<int>
     */
    public function updateIncrementalBaseline(int $connectionId, string $libraryId, int $remoteSavedWatermark, int $walkedEntryTotal, string $now): Result
    {
        return $this->sqliteStatementRunner->execute(
            'UPDATE mediaserver_libraries
                SET remote_saved_watermark = :mark,
                    walked_entry_total     = :entries,
                    updated_at             = :now
              WHERE connection_id = :cid AND remote_library_id = :sid',
            [
                ':mark'    => [$remoteSavedWatermark, SQLITE3_INTEGER],
                ':entries' => [$walkedEntryTotal, SQLITE3_INTEGER],
                ':now'     => [$now, SQLITE3_TEXT],
                ':cid'     => [$connectionId, SQLITE3_INTEGER],
                ':sid'     => [$libraryId, SQLITE3_TEXT],
            ],
            'updateIncrementalBaseline',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Stores the stamps of a library that a check of each show read every changed show of, and
     * leaves `last_walked_at` as the last full walk wrote it, because the check reads again the
     * files Tabularr tracked since then that no row of the server names yet. Only a row a full
     * walk wrote is updated, because the check runs only on a library walked in full before. The
     * stamps' `remoteSavedWatermark` is the newest change the check saw, in the server's clock,
     * from which the next check asks, and a full walk clears it again.
     *
     * @return Result<int>
     */
    public function updateCheckedStamps(int $connectionId, MediaServerLibraryState $stamps, string $now): Result
    {
        return $this->sqliteStatementRunner->execute(
            'UPDATE mediaserver_libraries
                SET remote_updated_at         = :updated,
                    remote_scanned_at         = :scanned,
                    remote_content_changed_at = :changed,
                    remote_saved_watermark    = :mark,
                    updated_at                = :now
              WHERE connection_id = :cid AND remote_library_id = :sid',
            [
                ':updated' => $this->nullableBinding($stamps->remoteUpdatedAt, SQLITE3_INTEGER),
                ':scanned' => $this->nullableBinding($stamps->remoteScannedAt, SQLITE3_INTEGER),
                ':changed' => $this->nullableBinding($stamps->remoteContentChangedAt, SQLITE3_INTEGER),
                ':mark'    => $this->nullableBinding($stamps->remoteSavedWatermark, SQLITE3_INTEGER),
                ':now'     => [$now, SQLITE3_TEXT],
                ':cid'     => [$connectionId, SQLITE3_INTEGER],
                ':sid'     => [$stamps->libraryId, SQLITE3_TEXT],
            ],
            'updateCheckedStamps',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Deletes the connection's `mediaserver_libraries` rows whose `remote_library_id` is not among
     * the currently reported set, which are the libraries removed from the server.
     *
     * It is safe on a scoped scan pass, because the library list from
     * `GET /library/sections` is complete whatever the scan scope, and scope limits only
     * which libraries are walked, so a scoped scan does not delete an untouched library's
     * registry row. An empty reported set removes no row, because a server that reports no
     * library is more likely starting or refusing the key than emptied, and a removed row takes
     * with it the stamps that let the next scan read a library's changes rather than the whole
     * library. It removes only these registry rows, and the rows a
     * removed library left in the satellite tables go in the sweep of a pass that sweeps, which
     * {@see MediaServerSweepRepository::removedLibraryIds()} names.
     *
     * @param list<string> $reportedLibraryIds
     * @return Result<int>
     */
    public function pruneLibrariesNotIn(int $connectionId, array $reportedLibraryIds): Result
    {
        $ids = self::distinctLibraryIds($reportedLibraryIds);
        if ($ids === []) {
            return Result::successWithInt(0, 'The server listed no library, so no library record was removed.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $placeholders = [];
        $bindings = [':cid' => [$connectionId, SQLITE3_INTEGER]];
        foreach ($ids as $i => $id) {
            $key = ':s' . $i;
            $placeholders[] = $key;
            $bindings[$key] = [$id, SQLITE3_TEXT];
        }
        /* sql-identifier: a run of named placeholders, one per bound library id */
        return $this->sqliteStatementRunner->execute(
            'DELETE FROM mediaserver_libraries WHERE connection_id = :cid AND remote_library_id NOT IN (' . implode(',', $placeholders) . ')',
            $bindings,
            'pruneLibrariesNotIn',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The ids of the connection's libraries whose default episode order a read has stored, an
     * empty one included, which a library that has no such setting answers. A scan that reaches a
     * library of shows without holding it whole reads the order only of a library this leaves out,
     * so a later scan asks nothing new. See docs/MEDIA_SERVERS.md "Episode orders".
     *
     * @return Result<list<string>>
     */
    public function librariesWithEpisodeOrder(int $connectionId): Result
    {
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT remote_library_id FROM mediaserver_libraries WHERE connection_id = :cid AND episode_order IS NOT NULL',
            [':cid' => [$connectionId, SQLITE3_INTEGER]],
            'librariesWithEpisodeOrder',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }

        return Result::successWithArray(
            array_values(array_map(static fn(array $row): string => RowCast::string($row['remote_library_id'] ?? ''), $fetch->getValue())),
            'librariesWithEpisodeOrder',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * De-duplicates a walked-library-id list, dropping blanks. Library ids are TEXT, so the
     * filter is a non-empty-string test rather than `$id > 0`, and `'0'` is not a valid
     * library id for any supported service.
     *
     * @param list<string> $libraryIds
     * @return list<string>
     */
    public static function distinctLibraryIds(array $libraryIds): array
    {
        return array_values(array_unique(array_filter(
            $libraryIds,
            static fn(string $id): bool => trim($id) !== '' && trim($id) !== '0',
        )));
    }

    /**
     * Builds a `[value, type]` binding tuple for {@see SqliteStatementRunner::execute()},
     * collapsing null to a real `SQLITE3_NULL` bind so a null int is stored as NULL
     * rather than being coerced to 0.
     *
     * @return array{0: mixed, 1: int}
     */
    private function nullableBinding(int|string|null $value, int $type): array
    {
        return $value === null ? [null, SQLITE3_NULL] : [$value, $type];
    }
}
