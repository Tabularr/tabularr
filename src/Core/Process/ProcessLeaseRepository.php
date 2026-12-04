<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatement;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;

/**
 * The leader lease for every singleton background process, with one holder per
 * {@see LeaseRole} and one row per role in `process_leases`, seeded by the SchemaMigrator.
 *
 * {@see claim()} is the arbiter. It is an atomic UPDATE that succeeds when the lease is
 * already held under the same token, which is a renewal, or when its heartbeat is stale,
 * which takes it over from a dead or absent holder. Two racing processes cannot both win it,
 * because the loser sees `changes() == 0` and exits. The same statement serves the first
 * claim and every heartbeat renewal.
 *
 * The role is a method parameter rather than a constructor one, which keeps this one
 * autowired service serving every consumer instead of two container entries differing by a
 * scalar, which PHP-DI would have to be told about by hand. The `WHERE role = :role`
 * predicate isolates the roles, so a claim touches one row.
 *
 * Every claim and takeover also records the web server the holder belongs to, as
 * {@see ServerProcess}, and a null server records none.
 */
class ProcessLeaseRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase     $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface     $logger,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $this->db,
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Claims or renews the lease for $role atomically, and returns whether this process now
     * holds it.
     *
     * It succeeds when the row is already held by $instanceToken, which is a renewal, or when
     * its heartbeat is older than $staleSeconds, which is a takeover.
     *
     * @return Result<bool>
     */
    public function claim(
        LeaseRole $role,
        string $instanceToken,
        int $pid,
        string $host,
        int $staleSeconds,
        ?ServerProcess $server,
    ): Result {
        $staleCutoff = DbClock::fromTimestamp(time() - max(1, $staleSeconds));
        // A heartbeat this far ahead was written while the clock ran ahead, as ProcessLeaseStatus::isStale() says.
        $aheadCutoff = DbClock::fromTimestamp(time() + max(1, $staleSeconds));

        $stmt = $this->db->prepare(
            "UPDATE process_leases
                SET instance_token = :token,
                    holder_pid = :pid,
                    holder_host = :host,
                    heartbeat_at = :now,
                    server_pid = :server_pid,
                    server_start_mark = :server_start_mark
              WHERE role = :role
                AND (
                    instance_token = :token
                    OR heartbeat_at IS NULL
                    OR heartbeat_at < :stale_cutoff
                    OR heartbeat_at > :ahead_cutoff
                )",
        );
        if ($stmt === false) {
            return Result::databaseFailure(
                'Failed to prepare the ' . $role->value . ' lease claim.',
            )->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':role', $role->value, SQLITE3_TEXT);
        $stmt->bindValue(':token', $instanceToken, SQLITE3_TEXT);
        $stmt->bindValue(':pid', $pid, SQLITE3_INTEGER);
        $stmt->bindValue(':host', $host, SQLITE3_TEXT);
        $stmt->bindValue(':now', DbClock::now(), SQLITE3_TEXT);
        $stmt->bindValue(':stale_cutoff', $staleCutoff, SQLITE3_TEXT);
        $stmt->bindValue(':ahead_cutoff', $aheadCutoff, SQLITE3_TEXT);
        self::bindServer($stmt, $server);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'ProcessLeaseRepository claim') === false) {
            return Result::databaseFailure(
                'Failed to execute the ' . $role->value . ' lease claim.',
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithBool(
            $this->db->changes() > 0,
            'Lease claim evaluated for ' . $role->value . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Takes the lease for $role from a holder that is known to be dead, and returns whether
     * this process now holds it.
     *
     * The UPDATE matches the row only while it still holds exactly what $holder read, so it
     * is a compare-and-swap. Several workers that saw the same dead holder race it, and one
     * wins. A holder that renewed in the meantime changed `heartbeat_at` and keeps its lease.
     *
     * @return Result<bool>
     */
    public function takeOver(
        LeaseRole $role,
        ProcessLeaseStatus $holder,
        string $instanceToken,
        int $pid,
        string $host,
        ?ServerProcess $server,
    ): Result {
        $stmt = $this->db->prepare(
            "UPDATE process_leases
                SET instance_token = :token,
                    holder_pid = :pid,
                    holder_host = :host,
                    heartbeat_at = :now,
                    server_pid = :server_pid,
                    server_start_mark = :server_start_mark
              WHERE role = :role
                AND instance_token = :held_token
                AND holder_pid = :held_pid
                AND holder_host = :held_host
                AND heartbeat_at IS :held_heartbeat",
        );
        if ($stmt === false) {
            return Result::databaseFailure(
                'Failed to prepare the ' . $role->value . ' lease takeover.',
            )->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':role', $role->value, SQLITE3_TEXT);
        $stmt->bindValue(':token', $instanceToken, SQLITE3_TEXT);
        $stmt->bindValue(':pid', $pid, SQLITE3_INTEGER);
        $stmt->bindValue(':host', $host, SQLITE3_TEXT);
        $stmt->bindValue(':now', DbClock::now(), SQLITE3_TEXT);
        $stmt->bindValue(':held_token', $holder->instanceToken, SQLITE3_TEXT);
        $stmt->bindValue(':held_pid', $holder->holderPid, SQLITE3_INTEGER);
        $stmt->bindValue(':held_host', $holder->holderHost, SQLITE3_TEXT);
        $stmt->bindValue(':held_heartbeat', $holder->heartbeatAt, $holder->heartbeatAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        self::bindServer($stmt, $server);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'ProcessLeaseRepository takeOver') === false) {
            return Result::databaseFailure(
                'Failed to execute the ' . $role->value . ' lease takeover.',
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithBool(
            $this->db->changes() > 0,
            'Lease takeover evaluated for ' . $role->value . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Releases the lease when it is still held under this token.
     *
     * It is best-effort on a graceful shutdown, so a successor can take over at once.
     *
     * @return Result<null>
     */
    public function release(LeaseRole $role, string $instanceToken): Result
    {
        $stmt = $this->db->prepare(
            "UPDATE process_leases
                SET instance_token = '', holder_pid = 0, holder_host = '', heartbeat_at = NULL,
                    server_pid = 0, server_start_mark = ''
              WHERE role = :role AND instance_token = :token",
        );
        if ($stmt === false) {
            return Result::databaseFailure(
                'Failed to prepare the ' . $role->value . ' lease release.',
            )->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':role', $role->value, SQLITE3_TEXT);
        $stmt->bindValue(':token', $instanceToken, SQLITE3_TEXT);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'ProcessLeaseRepository release') === false) {
            return Result::databaseFailure(
                'Failed to release the ' . $role->value . ' lease.',
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success(
            'Lease released for ' . $role->value . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<ProcessLeaseStatus> */
    public function read(LeaseRole $role): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT instance_token, holder_pid, holder_host, heartbeat_at, server_pid, server_start_mark
               FROM process_leases WHERE role = :role',
            [':role' => [$role->value, SQLITE3_TEXT]],
            'read',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        if ($row === null) {
            // The migrator seeds the rows, so an absent row reads as an empty lease.
            /** @var Result<ProcessLeaseStatus> $empty */
            $empty = Result::successWithObject(
                new ProcessLeaseStatus('', 0, '', null),
                'Empty lease for ' . $role->value . '.',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
            return $empty;
        }

        /** @var Result<ProcessLeaseStatus> $result */
        $result = Result::successWithObject(
            ProcessLeaseStatus::fromRow($row),
            'Lease read for ' . $role->value . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /** Binds the server a claim records, or none as pid 0 and an empty mark. */
    private static function bindServer(SqliteStatement $stmt, ?ServerProcess $server): void
    {
        $stmt->bindValue(':server_pid', $server === null ? 0 : $server->pid, SQLITE3_INTEGER);
        $stmt->bindValue(':server_start_mark', $server === null ? '' : $server->startMark, SQLITE3_TEXT);
    }
}
