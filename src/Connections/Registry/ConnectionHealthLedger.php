<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;

/**
 * SQL owner and state machine for `runtime.connection_health_states` and
 * `runtime.connection_outages`.
 *
 * Once a connection is available, two failed probes in a row move it to unavailable, which
 * writes a Lost event, and one success restores it with a Restored event. A connection that
 * has never answered is held unavailable after the same failed probes in a row, as
 * `never_answered`, so tasks stop asking it and waiting for its time limit, but it writes no
 * event, because events describe changes Tabularr saw and it never had the connection. Its
 * outage counts from its first failed probe, and its first answer makes it available, again
 * with no event. Each row keeps the latest failed probe's message, so Settings can say why a
 * connection is unavailable.
 *
 * Each outage the monitor finds is a row of `connection_outages` too, from the last probe the
 * connection answered before it to the probe that saw it answer again, so a run that met the
 * connection down can be told from one that met another fault, even once the connection is back.
 * {@see \App\Tasks\Jobs\AwaitedOutageRepository} compares the two.
 */
class ConnectionHealthLedger
{
    private const string STATUS_UNKNOWN = 'unknown';
    private const string STATUS_AVAILABLE = 'available';
    private const string STATUS_UNAVAILABLE = 'unavailable';
    private const string STATUS_NEVER_ANSWERED = 'never_answered';

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface $logger,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Apply one probe result and return the change of what the monitor holds, if any.
     *
     * @param string|null $failure null when the probe succeeded, else the failure it returned
     * @return Result<ConnectionHealthTransition>
     */
    public function observe(
        string $connectionId,
        string $fingerprint,
        ?string $failure,
        string $checkedAt,
        int $failureThreshold,
    ): Result {
        $reachable = $failure === null;
        $read = $this->runner->fetchOne(
            'SELECT fingerprint, status, consecutive_failures, state_changed_at, last_answered_at
               FROM "runtime"."connection_health_states"
              WHERE connection_config_key = :connection_id',
            [':connection_id' => [$connectionId, SQLITE3_TEXT]],
            'connection health read',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        $row = $read->getValue();
        $status = self::STATUS_UNKNOWN;
        $failures = 0;
        $stateChangedAt = null;
        $transition = ConnectionHealthTransition::None;
        $answeredAt = null;

        if ($row === null || RowCast::string($row['fingerprint'] ?? null) !== $fingerprint) {
            $status = $reachable ? self::STATUS_AVAILABLE : self::STATUS_UNKNOWN;
            $failures = $reachable ? 0 : 1;
            $stateChangedAt = $checkedAt;
        } else {
            $status = RowCast::string($row['status'] ?? null);
            $failures = RowCast::int($row['consecutive_failures'] ?? null);
            $stateChangedAt = RowCast::nullableString($row['state_changed_at'] ?? null);
            $answeredAt = RowCast::nullableString($row['last_answered_at'] ?? null);
            [$status, $failures, $stateChangedAt, $transition] = $this->advance(
                $status,
                $failures,
                $reachable,
                $checkedAt,
                max(1, $failureThreshold),
                $stateChangedAt,
            );
        }

        // The outage is written before the state, so a stop between the two leaves a state whose next
        // probe writes the outage again, which changes nothing.
        $outage = match (true) {
            $reachable => $this->endOutages($connectionId, $checkedAt),
            in_array($status, [self::STATUS_UNAVAILABLE, self::STATUS_NEVER_ANSWERED], true) => $this->keepOutage($connectionId, $fingerprint, $answeredAt ?? '', $checkedAt),
            default => Result::success(),
        };
        if ($outage->isFailure()) {
            return $outage;
        }

        $write = $this->runner->execute(
            'INSERT INTO "runtime"."connection_health_states" (
                    connection_config_key, fingerprint, status, consecutive_failures,
                    last_checked_at, state_changed_at, failure_message, last_answered_at
                ) VALUES (
                    :connection_id, :fingerprint, :status, :failures,
                    :checked_at, :state_changed_at, :failure_message, :answered_at
                )
                ON CONFLICT(connection_config_key) DO UPDATE SET
                    fingerprint = excluded.fingerprint,
                    status = excluded.status,
                    consecutive_failures = excluded.consecutive_failures,
                    last_checked_at = excluded.last_checked_at,
                    state_changed_at = excluded.state_changed_at,
                    failure_message = excluded.failure_message,
                    last_answered_at = excluded.last_answered_at',
            [
                ':connection_id' => [$connectionId, SQLITE3_TEXT],
                ':fingerprint' => [$fingerprint, SQLITE3_TEXT],
                ':status' => [$status, SQLITE3_TEXT],
                ':failures' => [$failures, SQLITE3_INTEGER],
                ':checked_at' => [$checkedAt, SQLITE3_TEXT],
                ':state_changed_at' => [$stateChangedAt, $stateChangedAt === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':failure_message' => [$failure, $failure === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':answered_at' => [$reachable ? $checkedAt : $answeredAt, $reachable || $answeredAt !== null ? SQLITE3_TEXT : SQLITE3_NULL],
            ],
            'connection health write',
            LogCategory::forClass(self::class),
        );
        if ($write->isFailure()) {
            return $write;
        }

        return Result::successWithObject(
            $transition,
            'Connection health observed.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes the outage the monitor just found, or nothing when it is written already. `$after` is
     * when the connection last answered before it, '' when it never did. An outage of the settings
     * the connection had before ends here, and outages that ended long ago are deleted.
     *
     * @return Result<int>
     */
    private function keepOutage(string $connectionId, string $fingerprint, string $after, string $checkedAt): Result
    {
        $bindings = [
            ':connection_id' => [$connectionId, SQLITE3_TEXT],
            ':fingerprint' => [$fingerprint, SQLITE3_TEXT],
            ':checked_at' => [$checkedAt, SQLITE3_TEXT],
        ];
        $open = $this->runner->fetchOne(
            'SELECT 1 FROM "runtime"."connection_outages"
              WHERE connection_config_key = :connection_id AND fingerprint = :fingerprint AND ended_at IS NULL',
            array_slice($bindings, 0, 2),
            'connection outage read',
            LogCategory::forClass(self::class),
        );
        if ($open->isFailure()) {
            return $open;
        }
        if ($open->getValue() !== null) {
            return Result::successWithInt(0, 'The outage is written already.', LogLevel::Debug);
        }
        $ended = $this->endOutages($connectionId, $checkedAt);
        if ($ended->isFailure()) {
            return $ended;
        }
        $old = $this->runner->execute(
            'DELETE FROM "runtime"."connection_outages" WHERE ended_at < datetime(:checked_at, :kept)',
            [':checked_at' => [$checkedAt, SQLITE3_TEXT], ':kept' => ['-' . SettingsRegistry::CONNECTION_OUTAGE_KEPT_DAYS . ' days', SQLITE3_TEXT]],
            'connection outage prune',
            LogCategory::forClass(self::class),
        );
        if ($old->isFailure()) {
            return $old;
        }

        return $this->runner->execute(
            'INSERT INTO "runtime"."connection_outages" (connection_config_key, fingerprint, answered_before, found_at)
             VALUES (:connection_id, :fingerprint, :after, :checked_at)',
            [...$bindings, ':after' => [$after, SQLITE3_TEXT]],
            'connection outage write',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Ends the outages of a connection that answered at `$at`, or that the monitor asks no more.
     *
     * @return Result<int>
     */
    private function endOutages(string $connectionId, string $at): Result
    {
        return $this->runner->execute(
            'UPDATE "runtime"."connection_outages" SET ended_at = :at
              WHERE connection_config_key = :connection_id AND ended_at IS NULL',
            [':connection_id' => [$connectionId, SQLITE3_TEXT], ':at' => [$at, SQLITE3_TEXT]],
            'connection outage end',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The outage of each given connection the monitor holds unavailable now, by id.
     *
     * A row whose fingerprint no longer matches the connection describes an address or key
     * the user has since changed, so it is left out until the monitor probes the new one.
     *
     * @param list<Connection> $connections
     * @return Result<array<string, ConnectionOutage>>
     */
    public function outages(array $connections): Result
    {
        $held = $this->heldAs([self::STATUS_UNAVAILABLE, self::STATUS_NEVER_ANSWERED], $connections);
        if ($held->isFailure()) {
            return $held;
        }

        $outages = [];
        foreach ($held->getValue() as $row) {
            $outages[RowCast::string($row['connection_config_key'] ?? null)] = new ConnectionOutage(
                RowCast::string($row['state_changed_at'] ?? null),
                RowCast::string($row['failure_message'] ?? null),
            );
        }

        return Result::successWithArray(
            $outages,
            'Unavailable connections read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The ids of the given connections the monitor holds available now, under the same
     * fingerprint rule as {@see outages()}. A connection it has not asked yet is not one.
     *
     * @param list<Connection> $connections
     * @return Result<list<string>>
     */
    public function answering(array $connections): Result
    {
        $held = $this->heldAs([self::STATUS_AVAILABLE], $connections);
        if ($held->isFailure()) {
            return $held;
        }

        return Result::successWithArray(
            array_map(static fn(array $row): string => RowCast::string($row['connection_config_key'] ?? null), $held->getValue()),
            'Available connections read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether the monitor saw the connection answer after `$since`, a {@see \App\Core\Utils\DbClock}
     * time: it holds it available, its latest probe answered, and that probe is later than
     * `$since`. A run that met the connection down at `$since` asks it again on this answer.
     *
     * @return Result<bool>
     */
    public function answeredSince(Connection $connection, string $since): Result
    {
        $read = $this->runner->fetchOne(
            'SELECT fingerprint, consecutive_failures, last_checked_at
               FROM "runtime"."connection_health_states"
              WHERE connection_config_key = :connection_id
                AND status = :available',
            [
                ':connection_id' => [$connection->id, SQLITE3_TEXT],
                ':available' => [self::STATUS_AVAILABLE, SQLITE3_TEXT],
            ],
            'connection health answer read',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }
        $row = $read->getValue();
        $answered = $row !== null
            && RowCast::string($row['fingerprint'] ?? null) === self::fingerprint($connection)
            && RowCast::int($row['consecutive_failures'] ?? null) === 0
            && strcmp(RowCast::string($row['last_checked_at'] ?? null), $since) > 0;

        return Result::successWithBool($answered, 'Connection answer read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The row of each given connection held as one of `$statuses`, without the rows that
     * describe settings the connection no longer has.
     *
     * @param non-empty-list<string> $statuses
     * @param list<Connection> $connections
     * @return Result<list<array<string, mixed>>>
     */
    private function heldAs(array $statuses, array $connections): Result
    {
        $byId = [];
        foreach ($connections as $connection) {
            $byId[$connection->id] = $connection;
        }
        if ($byId === []) {
            return Result::successWithArray([], 'No connection to read.', LogLevel::Debug);
        }

        $allocator = new SqlPlaceholderAllocator();
        $in = SqlFragment::inList('connection_config_key', array_keys($byId), $allocator);
        $held = SqlFragment::inList('status', $statuses, $allocator);
        $read = $this->runner->fetchAll(
            'SELECT connection_config_key, fingerprint, state_changed_at, failure_message
               FROM "runtime"."connection_health_states"
              WHERE ' . $held->sql . '
                AND ' . $in->sql,
            [...$held->bindings, ...$in->bindings],
            'connection health state read',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        $rows = [];
        foreach ($read->getValue() as $row) {
            $id = RowCast::string($row['connection_config_key'] ?? null);
            $connection = $byId[$id] ?? null;
            if ($connection !== null && RowCast::string($row['fingerprint'] ?? null) === self::fingerprint($connection)) {
                $rows[] = $row;
            }
        }

        return Result::successWithArray(
            $rows,
            'Connection health states read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The settings a probe result depends on. A change to any of them starts the
     * connection's state over, because the old state described another address or key.
     */
    public static function fingerprint(Connection $connection): string
    {
        return hash('sha256', implode("\0", [
            strtolower($connection->type),
            strtolower(trim($connection->address)),
            (string) $connection->port,
            $connection->ssl ? '1' : '0',
            trim($connection->baseUrl, '/'),
            $connection->apiKey,
        ]));
    }

    /**
     * Remove state for disabled, unusable, unsupported, or deleted connections, and end their
     * outages, because the monitor asks them no more.
     *
     * @param list<string> $connectionIds
     * @return Result<int>
     */
    public function pruneExcept(array $connectionIds): Result
    {
        $at = [DbClock::now(), SQLITE3_TEXT];
        if ($connectionIds === []) {
            $ended = $this->runner->execute(
                'UPDATE "runtime"."connection_outages" SET ended_at = :at WHERE ended_at IS NULL',
                [':at' => $at],
                'connection outage end all',
                LogCategory::forClass(self::class),
            );
            if ($ended->isFailure()) {
                return $ended;
            }

            return $this->runner->execute(
                'DELETE FROM "runtime"."connection_health_states"',
                [],
                'connection health prune all',
                LogCategory::forClass(self::class),
            );
        }

        $in = SqlFragment::placeholders(array_values(array_unique($connectionIds)), new SqlPlaceholderAllocator(), SQLITE3_TEXT);
        $ended = $this->runner->execute(
            'UPDATE "runtime"."connection_outages" SET ended_at = :at
              WHERE ended_at IS NULL AND connection_config_key NOT IN (' . $in->sql . ')',
            [':at' => $at, ...$in->bindings],
            'connection outage end of unasked connections',
            LogCategory::forClass(self::class),
        );
        if ($ended->isFailure()) {
            return $ended;
        }

        return $this->runner->execute(
            'DELETE FROM "runtime"."connection_health_states"
              WHERE connection_config_key NOT IN (' . $in->sql . ')',
            $in->bindings,
            'connection health prune',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * @return array{string, int, string|null, ConnectionHealthTransition}
     */
    private function advance(
        string $status,
        int $failures,
        bool $reachable,
        string $checkedAt,
        int $failureThreshold,
        ?string $stateChangedAt,
    ): array {
        if ($reachable) {
            if ($status === self::STATUS_UNAVAILABLE) {
                return [self::STATUS_AVAILABLE, 0, $checkedAt, ConnectionHealthTransition::Restored];
            }
            if ($status === self::STATUS_UNKNOWN || $status === self::STATUS_NEVER_ANSWERED) {
                return [self::STATUS_AVAILABLE, 0, $checkedAt, $status === self::STATUS_UNKNOWN ? ConnectionHealthTransition::None : ConnectionHealthTransition::FirstAnswered];
            }

            return [self::STATUS_AVAILABLE, 0, $stateChangedAt, ConnectionHealthTransition::None];
        }

        if ($status === self::STATUS_UNKNOWN || $status === self::STATUS_NEVER_ANSWERED) {
            $failures = min($failureThreshold, $failures + 1);
            if ($failures < $failureThreshold) {
                return [self::STATUS_UNKNOWN, $failures, $stateChangedAt, ConnectionHealthTransition::None];
            }

            return [self::STATUS_NEVER_ANSWERED, $failures, $stateChangedAt, $status === self::STATUS_UNKNOWN ? ConnectionHealthTransition::NeverAnswered : ConnectionHealthTransition::None];
        }
        if ($status === self::STATUS_UNAVAILABLE) {
            return [self::STATUS_UNAVAILABLE, $failureThreshold, $stateChangedAt, ConnectionHealthTransition::None];
        }

        $failures++;
        if ($failures < $failureThreshold) {
            return [self::STATUS_AVAILABLE, $failures, $stateChangedAt, ConnectionHealthTransition::None];
        }

        return [self::STATUS_UNAVAILABLE, $failureThreshold, $checkedAt, ConnectionHealthTransition::Lost];
    }
}
