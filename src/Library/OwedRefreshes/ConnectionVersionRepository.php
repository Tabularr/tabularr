<?php

declare(strict_types=1);

namespace App\Library\OwedRefreshes;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;

/**
 * SQL owner of `connection_versions`, the version each connection was last seen at.
 *
 * The monitor reads one row per probe and writes only when the version or the met refreshes
 * change, so an unchanged service adds no commit to the main database.
 */
class ConnectionVersionRepository
{
    private const string CATEGORY = self::class;

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase        $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface     $logger,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * The row of `$connectionKey`, or null for a connection added after the table.
     *
     * @return Result<ConnectionVersion|null>
     */
    public function find(string $connectionKey): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT version, met_refreshes_json FROM connection_versions WHERE connection_config_key = :key',
            [':key' => [$connectionKey, SQLITE3_TEXT]],
            'find ' . $connectionKey,
            LogCategory::forClass(self::CATEGORY),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }
        $row = $fetchResult->getValue();
        if ($row === null) {
            return Result::successWithNullableObject(null, ConnectionVersion::class, 'No version row for ' . $connectionKey . '.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $jsonError = null;
        $decoded = Json::decodeValue(RowCast::string($row['met_refreshes_json'] ?? '[]'), $jsonError);
        $keys = [];
        foreach (is_array($decoded) ? $decoded : [] as $key) {
            $value = Cast::toString($key);
            if ($value !== '') {
                $keys[] = $value;
            }
        }
        $row = new ConnectionVersion(RowCast::string($row['version'] ?? ''), array_values(array_unique($keys)));

        return Result::successWithNullableObject(
            $row,
            ConnectionVersion::class,
            $jsonError === null ? 'Version row read for ' . $connectionKey . '.' : StoredJsonProblem::row('connection_versions', 'met_refreshes_json', $connectionKey, $jsonError, 'no met refreshes'),
            $jsonError === null ? LogLevel::Debug : LogLevel::Warning,
        )->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Stores the version and met refreshes of `$connectionKey`, stamped now.
     *
     * @return Result<int> the number of rows written
     */
    public function save(string $connectionKey, ConnectionVersion $row): Result
    {
        $keys = $row->metRefreshKeys;
        sort($keys);

        return $this->sqliteStatementRunner->execute(
            'INSERT INTO connection_versions (connection_config_key, version, met_refreshes_json, seen_at)
             VALUES (:key, :version, :met, :seen_at)
             ON CONFLICT(connection_config_key) DO UPDATE SET
                 version = excluded.version,
                 met_refreshes_json = excluded.met_refreshes_json,
                 seen_at = excluded.seen_at',
            [
                ':key'     => [$connectionKey, SQLITE3_TEXT],
                ':version' => [$row->version, SQLITE3_TEXT],
                ':met'     => [(string) Json::encodeValue(array_values(array_unique($keys))), SQLITE3_TEXT],
                ':seen_at' => [DbClock::now(), SQLITE3_TEXT],
            ],
            'save ' . $connectionKey,
            LogCategory::forClass(self::CATEGORY),
        );
    }
}
