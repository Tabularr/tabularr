<?php

declare(strict_types=1);

namespace App\Core\Cache;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * Owns persistence for the cache version tokens in the `cache_versions` table of the main
 * library database, one row per namespace.
 *
 * The version map is read whole once per request. A namespace is incremented by a
 * single-statement `INSERT ... ON CONFLICT DO UPDATE ... RETURNING version` upsert, which
 * SQLite applies atomically, so concurrent workers never lose an increment and each bump
 * returns the value its own write produced. {@see CacheSchema} creates the table.
 */
class CacheVersionRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase     $mainDatabase,
        private readonly LoggerInterface     $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $this->db,
            $this->logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Loads all namespace versions from the `cache_versions` table.
     *
     * An empty table yields an empty map so every namespace reads as version 0.
     *
     * @return Result<array<string,int>>
     */
    public function getAllVersions(): Result
    {
        $result = $this->sqliteStatementRunner->fetchAll(
            'SELECT namespace, version FROM cache_versions',
            [],
            'getAllVersions',
            LogCategory::forClass(self::class),
        );

        if ($result->isFailure()) {
            return $result;
        }

        $versions = [];
        foreach ($result->getValue() as $row) {
            $versions[RowCast::string($row['namespace'] ?? '')] = RowCast::int($row['version'] ?? null);
        }

        return Result::successWithArray($versions, 'Version map loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Increments a namespace version atomically and returns the new count.
     *
     * The row is created at version 1 on the first bump and incremented afterwards. One
     * upsert statement writes the row and returns its new version.
     *
     * @return Result<int>
     */
    public function bump(string $namespace): Result
    {
        // Namespace keys are lowercase and underscores. The value is a bound parameter
        // rather than a concatenated path, so this is consistency rather than safety.
        if (!preg_match('/^[a-z_]+$/', $namespace)) {
            return Result::invalidArgumentFailure(
                "Invalid namespace: '{$namespace}'.",
                LogLevel::Error,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $upsert = $this->sqliteStatementRunner->executeReturning(
            "INSERT INTO cache_versions (namespace, version, updated_at)
             VALUES (:namespace, 1, CURRENT_TIMESTAMP)
             ON CONFLICT(namespace) DO UPDATE SET
                 version    = version + 1,
                 updated_at = CURRENT_TIMESTAMP
             RETURNING version",
            [':namespace' => [$namespace, SQLITE3_TEXT]],
            'bump',
            LogCategory::forClass(self::class),
        );

        if ($upsert->isFailure()) {
            return $upsert;
        }

        $row = $upsert->getValue()[0] ?? null;
        if ($row === null) {
            return Result::databaseFailure(
                "Bumping '{$namespace}' returned no row.",
            )->withCategory(LogCategory::forClass(self::class));
        }

        $version = RowCast::int($row['version'] ?? null);

        return Result::successWithInt(
            $version,
            "Bumped '{$namespace}' → {$version}.",
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }
}
