<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;

/**
 * The connections that went missing from config.json without anyone choosing it.
 *
 * {@see ConnectionRepository::syncFromConfig()} marks them. The app does not use them, and
 * nothing clears what they stored until someone chooses Clear Data or adds them again.
 */
class MissingConnections
{
    /** What the app remembers under a config key alone, which another service that takes the key must not inherit. */
    private const array KEYED_READS = [
        'DELETE FROM "runtime"."connection_change_cursors" WHERE connection_config_key = :config_key',
        'DELETE FROM "runtime"."mediamanager_root_reads" WHERE connection_config_key = :config_key',
        'DELETE FROM "runtime"."mediaserver_unmatched_syncs" WHERE connection_config_key = :config_key',
    ];

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly ConnectionDataPurge $purge,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /** @return Result<list<MissingConnection>> by name */
    public function list(): Result
    {
        /* sql-identifier: MissingConnectionSql returns literals */
        $rows = $this->runner->fetchAll(
            "SELECT c.id, c.config_key, c.name, c.type, c.enabled, c.address, c.port, c.ssl, c.base_url, c.web_url,
                    json_extract(c.properties_json, '" . MissingConnectionSql::PATH . "') AS mark
               FROM connections c
              WHERE " . MissingConnectionSql::isMissing('c') . '
              ORDER BY c.name COLLATE NOCASE, c.id',
            [],
            'missing connections',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(MissingConnection::fromRow(...), $rows->getValue()), 'Missing connections read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<MissingConnection|null> */
    public function find(string $configKey): Result
    {
        $listed = $this->list();
        if ($listed->isFailure()) {
            return $listed;
        }
        $found = array_find($listed->getValue(), static fn(MissingConnection $missing): bool => $missing->configKey === $configKey);

        return Result::successWithNullableObject($found, MissingConnection::class, 'Missing connection read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Completes a sync: counts what each newly missing connection holds, which Settings and the
     * health issue then read, and forgets what a key that now names another service remembered.
     * A connection that holds nothing has nothing to ask about, so its mark goes.
     *
     * @param list<string> $retypedKeys
     * @return Result<null>
     */
    public function settle(array $retypedKeys): Result
    {
        foreach ($retypedKeys as $configKey) {
            foreach (self::KEYED_READS as $sql) {
                /* sql-identifier: each statement is a literal of this class, and its value is bound */
                $forgotten = $this->runner->execute($sql, [':config_key' => [$configKey, SQLITE3_TEXT]], 'forget a retyped connection\'s reads', LogCategory::forClass(self::class));
                if ($forgotten->isFailure()) {
                    return $forgotten;
                }
            }
        }
        $listed = $this->list();
        if ($listed->isFailure()) {
            return $listed;
        }
        foreach ($listed->getValue() as $missing) {
            if ($missing->counts !== []) {
                continue;
            }
            $counted = $this->purge->countData($missing->connectionId);
            if ($counted->isFailure()) {
                return $counted;
            }
            $stored = $this->storeCounts($missing->connectionId, $counted->getValue());
            if ($stored->isFailure()) {
                return $stored;
            }
        }

        /** @var Result<null> */
        return Result::success('Missing connections settled.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Gives a missing connection whose own key another service took the key it is added again
     * under, unless another connection has that key.
     *
     * @return Result<bool> whether it has the key now
     */
    public function takeKey(MissingConnection $missing, string $configKey): Result
    {
        $taken = $this->runner->execute(
            'UPDATE connections SET config_key = :config_key
              WHERE id = :id AND NOT EXISTS (SELECT 1 FROM connections other WHERE other.config_key = :config_key)',
            [':config_key' => [$configKey, SQLITE3_TEXT], ':id' => [$missing->connectionId, SQLITE3_INTEGER]],
            'take connection key',
            LogCategory::forClass(self::class),
        );

        return $taken->isFailure() ? $taken : Result::successWithBool($taken->getValue() > 0, 'Connection key taken.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param list<ConnectionDataCount> $counts
     * @return Result<int>
     */
    private function storeCounts(int $connectionId, array $counts): Result
    {
        $held = [];
        foreach ($counts as $count) {
            if ($count->count > 0) {
                $held[$count->kind->name] = ($held[$count->kind->name] ?? 0) + $count->count;
            }
        }
        if ($held === []) {
            return $this->runner->execute(
                "UPDATE connections SET properties_json = json_remove(properties_json, '" . MissingConnectionSql::PATH . "') WHERE id = :id",
                [':id' => [$connectionId, SQLITE3_INTEGER]],
                'missing connection holds nothing',
                LogCategory::forClass(self::class),
            );
        }
        $encoded = Json::encodeValue($held);
        if ($encoded === null) {
            return Result::invalidJsonFailure('Could not encode the counts of a missing connection.')->withCategory(LogCategory::forClass(self::class));
        }

        return $this->runner->execute(
            "UPDATE connections SET properties_json = json_set(properties_json, '" . MissingConnectionSql::PATH . ".counts', json(:counts)) WHERE id = :id",
            [':counts' => [$encoded, SQLITE3_TEXT], ':id' => [$connectionId, SQLITE3_INTEGER]],
            'missing connection counts',
            LogCategory::forClass(self::class),
        );
    }
}
