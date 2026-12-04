<?php

declare(strict_types=1);

namespace App\Core\Database\Schema;

use App\Core\Cache\CacheVersionRepository;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * The one owner of the cache-table DDL inside the main library database.
 *
 * Three cache tables live in tabularr.db, each named `cache_*` in at most
 * three words:
 *
 *  - `cache_versions` holds the cross-worker invalidation counters that
 *    {@see CacheVersionRepository} reads and writes, one row per namespace.
 *  - `cache_folder_counts` holds the media table's cached totals that
 *    {@see \App\Library\Libraries\FolderGroupCountCacheRepository} reads and writes.
 *  - `cache_library_totals` holds the one row of whole-library totals that
 *    {@see \App\Library\Statistics\LibraryTotalsCache} reads and writes.
 *
 * The version counters stay with the main database because a reset could reuse a version
 * number while a worker still holds a stale entry. Folder counts and library totals stay with
 * the source rows and the `library_file_generations` they are stamped with, so a restore
 * carries counts and stamps that match.
 *
 * They are created with an idempotent `CREATE TABLE IF NOT EXISTS`, the sanctioned exception
 * to SchemaMigrator's version-gated DDL under docs/CODING_STANDARDS.md "SQL & Database
 * Handling". A discardable cache table has no data to migrate, so it carries no
 * SCHEMA_VERSION bump. {@see \App\Core\Database\Migration\SchemaMigrator} calls {@see ensure()}
 * on every boot.
 */
class CacheSchema
{
    public function __construct(private readonly LoggerInterface $logger) {}

    /**
     * Ensures the cache tables exist in the main database.
     *
     * @param SqliteConnection $main The shared main library-database connection.
     * @return Result<null>
     */
    public function ensure(SqliteConnection $main): Result
    {
        $createVersions = $main->exec('CREATE TABLE IF NOT EXISTS cache_versions (
                namespace  TEXT PRIMARY KEY,
                version    INTEGER NOT NULL DEFAULT 0,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )');
        if ($createVersions === false) {
            $this->logger->error('Failed to create cache_versions: ' . $main->lastErrorMsg(), LogCategory::forClass(self::class));
            return Result::databaseFailure(
                'Failed to create cache_versions: ' . $main->lastErrorMsg(),
            )->withCategory(LogCategory::forClass(self::class));
        }

        $createFolderCounts = $main->exec('CREATE TABLE IF NOT EXISTS cache_folder_counts (
                cache_key   TEXT PRIMARY KEY,
                total_files INTEGER NOT NULL,
                total_dirs  INTEGER NOT NULL,
                stamp       INTEGER NOT NULL,
                computed_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )');
        if ($createFolderCounts === false) {
            $this->logger->error('Failed to create cache_folder_counts: ' . $main->lastErrorMsg(), LogCategory::forClass(self::class));
            return Result::databaseFailure(
                'Failed to create cache_folder_counts: ' . $main->lastErrorMsg(),
            )->withCategory(LogCategory::forClass(self::class));
        }

        $createLibraryTotals = $main->exec('CREATE TABLE IF NOT EXISTS cache_library_totals (
                id          INTEGER PRIMARY KEY CHECK (id = 1),
                stamp       INTEGER NOT NULL,
                files       INTEGER NOT NULL,
                bytes       INTEGER NOT NULL,
                titles      INTEGER NOT NULL,
                titles_json TEXT NOT NULL,
                computed_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )');
        if ($createLibraryTotals === false) {
            $this->logger->error('Failed to create cache_library_totals: ' . $main->lastErrorMsg(), LogCategory::forClass(self::class));
            return Result::databaseFailure(
                'Failed to create cache_library_totals: ' . $main->lastErrorMsg(),
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Cache tables ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

}
