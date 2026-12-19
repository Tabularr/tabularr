<?php

declare(strict_types=1);

namespace App\Library\Statistics;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\StoredJsonProblem;

/**
 * Owns every rule about the per-library statistics blob persisted in the
 * `runtime.cache_library_statistics` payload: how it is read, written, invalidated, and
 * when it counts as stale.
 *
 * The blob is a materialized computation rather than a cache. A system task warms it in
 * a subprocess, it has to survive process restarts, and it is shared across processes.
 * {@see \App\Core\Cache\VersionedCache} holds in-memory payloads invalidated by
 * cross-worker version bumps, which cannot outlive the worker that computed them. See
 * CODING_STANDARDS.md, "Caching & cross-worker invalidation".
 *
 * The TTL arrives per call and never as instance state. The app runs under FrankenPHP
 * worker mode, where instances persist across requests, so a TTL held on the instance
 * would let one request govern every later request in that worker. This object holds
 * only readonly dependencies and no run state.
 *
 * Not final, because the library-maintenance controller's unit test doubles it.
 */
class LibraryStatisticsCache
{
    /**
     * The shape of a stored payload. A payload of another version is a miss for both reads, so a
     * change to what a payload holds is bumped here and every library's statistics are computed
     * again. It is 13 since a file's File Added date follows the earlier versions of its line, so a
     * file a task rewrote keeps the date it was first added on, because a payload of 12 counts such a
     * file in the month of its rewrite in the Files and Storage views of the Added chart and among
     * the files added recently.
     */
    private const int PAYLOAD_VERSION = 13;

    /**
     * Set on a stored payload by {@see markAllStale()}. {@see load()} treats it as a miss
     * whatever the TTL says, {@see loadRaw()} still serves it, and {@see save()} writes a
     * payload without it.
     */
    private const string MARKED_STALE_KEY = '_marked_stale';

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase                  $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory              $sqliteRunnerFactory,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Loads cached stats only when they are within the given TTL, and null when they are
     * missing or stale. $ttlSeconds is required, for the reason given on
     * {@see LibraryStatisticsService::getStats()}.
     *
     * @return array<string, mixed>|null
     */
    public function load(int $libraryId, int $ttlSeconds): ?array
    {
        $fetchResult = $this->runner->fetchOne(
            'SELECT ls.payload_json FROM "runtime"."cache_library_statistics" ls JOIN libraries l ON l.id = ls.library_id WHERE ls.library_id = :id AND l.deleted_at IS NULL',
            [':id' => [$libraryId, SQLITE3_INTEGER]],
            'load',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return null;
        }
        $row = $fetchResult->getValue();
        if ($row === null || empty($row['payload_json'])) {
            return null;
        }
        /** @var array{payload_json: string} $row */

        $data = Json::decodeStored((string) $row['payload_json'], $jsonError);
        if ($jsonError !== null || !is_array($data)) {
            $this->logger->debug(StoredJsonProblem::row('runtime.cache_library_statistics', 'payload_json', $libraryId, $jsonError ?? 'Expected an array or object.', 'a cache miss'), LogCategory::forClass(self::class));
        }
        if (!is_array($data) || Cast::toInt($data['_payload_version'] ?? 0) !== self::PAYLOAD_VERSION) {
            return null;
        }
        /** @var array{computed_at: string} $data */

        if (!empty($data[self::MARKED_STALE_KEY])) {
            return null;
        }

        $computedAt = (string) ($data['computed_at'] ?? '');
        if ($computedAt === '') {
            return null;
        }

        $age = time() - (int) strtotime($computedAt);
        if ($age > max(SettingsRegistry::LIBRARY_STATS_MIN_TTL_SECONDS, $ttlSeconds)) {
            return null;
        }

        return $data;
    }

    /**
     * Loads cached stats whatever the TTL says, and returns null only when no cache row
     * exists. It serves stale data at once so the panel renders instantly.
     *
     * @return array<string, mixed>|null
     */
    public function loadRaw(int $libraryId): ?array
    {
        $fetchResult = $this->runner->fetchOne(
            'SELECT ls.payload_json FROM "runtime"."cache_library_statistics" ls JOIN libraries l ON l.id = ls.library_id WHERE ls.library_id = :id AND l.deleted_at IS NULL',
            [':id' => [$libraryId, SQLITE3_INTEGER]],
            'loadRaw',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return null;
        }
        $row = $fetchResult->getValue();
        if ($row === null || empty($row['payload_json'])) {
            return null;
        }
        /** @var array{payload_json: string} $row */

        $data = Json::decodeStored((string) $row['payload_json'], $jsonError);
        if ($jsonError !== null || !is_array($data)) {
            $this->logger->debug(StoredJsonProblem::row('runtime.cache_library_statistics', 'payload_json', $libraryId, $jsonError ?? 'Expected an array or object.', 'a cache miss'), LogCategory::forClass(self::class));
        }
        if (!is_array($data)
            || Cast::toInt($data['_payload_version'] ?? 0) !== self::PAYLOAD_VERSION
            || empty($data['computed_at'])) {
            return null;
        }
        /** @var array<string, mixed> $data */

        return $data;
    }

    /** @param array<string, mixed> $stats
     * @return Result<null>
     */
    public function save(int $libraryId, array $stats): Result
    {
        unset($stats[self::MARKED_STALE_KEY]);
        $stats['_payload_version'] = self::PAYLOAD_VERSION;
        $json = Json::encodeStored($stats, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === null) {
            return Result::invalidJsonFailure('Could not encode library statistics for storage.');
        }
        $stmt = $this->db->prepare('INSERT INTO "runtime"."cache_library_statistics" (library_id, payload_json) VALUES (:id, :stats) ON CONFLICT(library_id) DO UPDATE SET payload_json = excluded.payload_json');
        if ($stmt === false) {
            $this->logger->error('save prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return Result::databaseFailure('Could not prepare library statistics storage.');
        }
        $stmt->bindValue(':stats', $json, SQLITE3_TEXT);
        $stmt->bindValue(':id', $libraryId, SQLITE3_INTEGER);
        if ($this->runner->executeWrite($stmt, 'LibraryStatisticsCache save') === false) {
            return Result::databaseFailure('Could not store library statistics.');
        }
        return Result::success();
    }

    /**
     * Marks every library's stored statistics stale and keeps the numbers. The panel then
     * shows them with its stale state and starts its own recalculation, under that
     * launch's cool-down, so a caller here starts no run.
     *
     * @return Result<null>
     */
    public function markAllStale(): Result
    {
        $stmt = $this->db->prepare('UPDATE "runtime"."cache_library_statistics" SET payload_json = json_set(payload_json, :path, 1) WHERE json_valid(payload_json)');
        if ($stmt === false) {
            $this->logger->error('markAllStale prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return Result::databaseFailure('Could not prepare marking library statistics stale.');
        }
        $stmt->bindValue(':path', '$.' . self::MARKED_STALE_KEY, SQLITE3_TEXT);
        if ($this->runner->executeWrite($stmt, 'LibraryStatisticsCache markAllStale') === false) {
            return Result::databaseFailure('Could not mark library statistics stale.');
        }
        return Result::success();
    }

    /**
     * Marks the stored statistics of the libraries `$libraryIds` stale and keeps the numbers, as
     * {@see markAllStale()} does for every library. A path moved between two libraries changes
     * the figures of those two and no other.
     *
     * @param list<int> $libraryIds
     * @return Result<int> the payloads marked
     */
    public function markStale(array $libraryIds): Result
    {
        if ($libraryIds === []) {
            return Result::successWithInt(0, 'No library to mark stale.');
        }
        $in = SqlFragment::placeholders(array_values(array_unique($libraryIds)), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

        return $this->runner->execute(
            'UPDATE "runtime"."cache_library_statistics" SET payload_json = json_set(payload_json, :path, 1)
              WHERE json_valid(payload_json) AND library_id IN (' . $in->sql . ')',
            [':path' => ['$.' . self::MARKED_STALE_KEY, SQLITE3_TEXT], ...$in->bindings],
            'LibraryStatisticsCache markStale',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Invalidates the statistics cache for one library, such as after a scan.
     */
    public function invalidate(int $libraryId): void
    {
        $this->logger->debug('invalidate: libraryId=' . $libraryId, LogCategory::forClass(self::class));
        $stmt = $this->db->prepare('DELETE FROM "runtime"."cache_library_statistics" WHERE library_id = :id');
        if ($stmt === false) {
            $this->logger->error('invalidate prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return;
        }
        $stmt->bindValue(':id', $libraryId, SQLITE3_INTEGER);
        $this->runner->executeWrite($stmt, 'LibraryStatisticsCache invalidate');
    }
}
