<?php

declare(strict_types=1);

namespace App\Library\RecentChanges;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Library\Owed\OwedWorkLedger;

/**
 * The connections whose recent changes a run of Get Recent Changes from Managers and Servers, or a
 * scan, could not read, kept as rows of the owed work ledger under
 * {@see OwedWorkLedger::RECENT_CHANGES_READ}.
 *
 * A change that names a new folder is known only once the connection's changes are read, so a
 * connection that did not answer holds back the scan of every such folder until a read of it
 * comes. While the task's schedule is off, no run comes, so the connection monitor's check that
 * sees the connection answer again starts one run for it while it is owed a read, see
 * {@see \App\Tasks\System\OwedRecentChangesReadLauncher}. A read of the connection that saves its
 * cursor settles the debt, whichever run or scan made it.
 *
 * `due_at` is the time such a run was started for the debt, so the monitor's next check starts no
 * second run for it, and a read that fails again owes the connection anew with no start time.
 */
class OwedRecentChangesReads
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly OwedWorkLedger $ledger,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Owes a read of each connection, by its config key, and clears the start time of one already
     * owed, because the run that was started for it could not read it either.
     *
     * @param list<string> $connectionKeys
     * @return Result<null>
     */
    public function owe(array $connectionKeys, ?string $now = null): Result
    {
        if ($connectionKeys === []) {
            /** @var Result<null> */
            return Result::success('No read owed.', LogLevel::Debug)->withCategory(self::category());
        }
        $now ??= DbClock::now();

        return $this->ledger->write(function (int $seq) use ($connectionKeys, $now): Result {
            foreach (array_values(array_unique($connectionKeys)) as $key) {
                $written = $this->runner->execute(
                    "INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, written_at, written_seq)
                     VALUES (:reason, :source, 0, '', :now, :seq)
                     ON CONFLICT(reason, source, subject_id, subject_path) DO UPDATE SET due_at = NULL, written_at = excluded.written_at, written_seq = excluded.written_seq",
                    [
                        ':reason' => [OwedWorkLedger::RECENT_CHANGES_READ, SQLITE3_TEXT],
                        ':source' => [$key, SQLITE3_TEXT],
                        ':now'    => [$now, SQLITE3_TEXT],
                        ':seq'    => [$seq, SQLITE3_INTEGER],
                    ],
                    'owe a read of recent changes',
                    self::category(),
                );
                if ($written->isFailure()) {
                    return $written;
                }
            }

            /** @var Result<null> */
            return Result::success('Reads of recent changes owed.', LogLevel::Debug)->withCategory(self::category());
        }, 'owe reads of recent changes');
    }

    /**
     * Settles the read owed of a connection, after a read of its changes saved its cursor.
     *
     * @return Result<null>
     */
    public function settle(string $connectionKey): Result
    {
        $deleted = $this->runner->execute(
            'DELETE FROM scan_owed_work_items WHERE reason = :reason AND source = :source',
            [':reason' => [OwedWorkLedger::RECENT_CHANGES_READ, SQLITE3_TEXT], ':source' => [$connectionKey, SQLITE3_TEXT]],
            'settle a read of recent changes',
            self::category(),
        );
        if ($deleted->isFailure()) {
            return $deleted;
        }

        /** @var Result<null> */
        return Result::success('Read of recent changes settled.', LogLevel::Debug)->withCategory(self::category());
    }

    /**
     * Marks the read owed of a connection as started by a run for it, and answers whether it was
     * owed and not started yet, so of two checks that see the connection answer only one starts a
     * run.
     *
     * @return Result<bool>
     */
    public function start(string $connectionKey, ?string $now = null): Result
    {
        $started = $this->runner->executeReturning(
            'UPDATE scan_owed_work_items SET due_at = :now WHERE reason = :reason AND source = :source AND due_at IS NULL RETURNING source',
            [
                ':reason' => [OwedWorkLedger::RECENT_CHANGES_READ, SQLITE3_TEXT],
                ':source' => [$connectionKey, SQLITE3_TEXT],
                ':now'    => [$now ?? DbClock::now(), SQLITE3_TEXT],
            ],
            'start an owed read of recent changes',
            self::category(),
        );
        if ($started->isFailure()) {
            return $started;
        }

        return Result::successWithBool($started->getValue() !== [], 'Owed read of recent changes looked up.', LogLevel::Debug)->withCategory(self::category());
    }

    /**
     * Gives a read owed back when the run started for it could not be queued, so the next check
     * that sees the connection answer starts one.
     *
     * @return Result<null>
     */
    public function unstart(string $connectionKey): Result
    {
        $updated = $this->runner->execute(
            'UPDATE scan_owed_work_items SET due_at = NULL WHERE reason = :reason AND source = :source',
            [':reason' => [OwedWorkLedger::RECENT_CHANGES_READ, SQLITE3_TEXT], ':source' => [$connectionKey, SQLITE3_TEXT]],
            'give back an owed read of recent changes',
            self::category(),
        );
        if ($updated->isFailure()) {
            return $updated;
        }

        /** @var Result<null> */
        return Result::success('Owed read of recent changes given back.', LogLevel::Debug)->withCategory(self::category());
    }

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
