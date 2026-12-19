<?php

declare(strict_types=1);

namespace App\Library\Statistics;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\RowCast;
use App\Library\Owed\OwedWorkLedger;

/**
 * Dates again the files of each media server connection that was turned off or on, or deleted,
 * so a file's File Added date counts only the media servers in use.
 *
 * The trigger `connections_file_added_in_use` records such a connection in the owed work ledger,
 * as the reason {@see OwedWorkLedger::FILE_ADDED_DATES}, in the transaction of the change, with the
 * place 0, and
 * {@see repay()} dates its files again from that place, {@see SettingsRegistry::FILE_ADDED_DATES_IDS_PER_BATCH} file IDs at a
 * time, each range in a transaction of its own that moves the place on. A batch takes tens of
 * milliseconds, so a scan or a sync never waits long for the write lock, and a stopped run goes
 * on from the place it reached. A connection changed again while the run passes its files is
 * set back to the place 0, which the next batch reads, so its files are all dated again under the
 * latest change. Until the run passes a file, the file keeps the date it had, while its title's
 * date is already right.
 *
 * Rebuild File Added Dates runs it, see {@see \App\Tasks\System\RebuildFileAddedDatesSystemTask}.
 */
class FileAddedDatesOwed
{
    /**
     * The files of one batch: those in the range of file IDs `:from` to `:to` that the connection
     * `:connection` holds a row of. The unary plus keeps the read on the index of
     * `mediaserver_files` on the file, because the index on the connection would read every row
     * the connection holds for each batch.
     */
    public const string FILES_IN_RANGE = 'media_file_id IN (SELECT media_file_id FROM mediaserver_files WHERE media_file_id BETWEEN :from AND :to AND +connection_id = :connection)';

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
        private readonly MonotonicClock $clock,
        private readonly OwedWorkLedger $ledger,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Whether any media server connection still owes its files a new date.
     *
     * @return Result<bool>
     */
    public function anyOwed(): Result
    {
        return $this->runner->exists(
            'SELECT 1 FROM scan_owed_work_items WHERE reason = :reason',
            [':reason' => [OwedWorkLedger::FILE_ADDED_DATES, SQLITE3_TEXT]],
            'any file date owed',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Dates again the files of every connection that owes them, a batch at a time, and logs one
     * line with the count when any connection owed them. It stops at the first failure, or when
     * `$onBatch` returns false, and leaves the place it reached for the next run.
     *
     * @param (callable(int, float): bool)|null $onBatch Called after each batch with the files whose date changed so far and the share of the owed connections' files passed, from 0 to 1. False stops.
     * @return Result<int> The files whose date changed.
     */
    public function repay(?callable $onBatch = null): Result
    {
        $started = $this->clock->now();
        $lastFile = $this->runner->fetchScalarInt('SELECT IFNULL(MAX(id), 0) FROM media_files', [], 'the last file ID', LogCategory::forClass(self::class));
        if ($lastFile->isFailure()) {
            return $lastFile;
        }
        $owedAtStart = $this->runner->fetchScalarInt(
            'SELECT COUNT(*) FROM scan_owed_work_items WHERE reason = :reason',
            [':reason' => [OwedWorkLedger::FILE_ADDED_DATES, SQLITE3_TEXT]],
            'the connections that owe file dates',
            LogCategory::forClass(self::class),
        );
        if ($owedAtStart->isFailure()) {
            return $owedAtStart;
        }
        $changed = 0;
        $settled = 0;
        $connections = [];
        while (true) {
            $batch = null;
            $ran = $this->transactions->runImmediate(function () use ($lastFile, &$batch): bool {
                $batch = $this->batch($lastFile->getValue());

                return $batch !== null;
            }, 'date the files of a media server again');
            if ($ran === false || $batch === null) {
                return Result::databaseFailure('The files of a media server turned on or off could not be dated again: ' . $this->db->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
            if ($batch['connection'] === null) {
                break;
            }
            $connections[$batch['connection']] = true;
            $changed += $batch['changed'];
            $settled += $batch['settled'] ? 1 : 0;
            $passed = $batch['settled'] ? 0.0 : min(1.0, $batch['to'] / max(1, $lastFile->getValue()));
            if ($onBatch !== null && !$onBatch($changed, min(1.0, ($settled + $passed) / max(1, $owedAtStart->getValue(), count($connections))))) {
                break;
            }
        }
        if ($connections !== []) {
            $this->logger->info(sprintf(
                'The File Added date of %s changed after %s turned on or off, or deleted, and the run took %.1f s.',
                CountFormatter::withNoun($changed, 'file', 'files'),
                CountFormatter::withNoun(count($connections), 'media server connection was', 'media server connections were'),
                $this->clock->now() - $started,
            ), LogCategory::forClass(self::class));
        }

        return Result::successWithInt($changed, 'Files dated again.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Dates again one range of one owed connection's files and moves its place on, or settles it
     * once the range passes `$lastFile`. Runs inside the batch's transaction.
     *
     * @return array{connection: int|null, changed: int, to: int, settled: bool}|null Null when a statement failed.
     */
    private function batch(int $lastFile): ?array
    {
        $owed = $this->runner->fetchOne(
            'SELECT subject_id AS connection_id, CAST(detail AS INTEGER) AS after_file_id FROM scan_owed_work_items WHERE reason = :reason ORDER BY subject_id',
            [':reason' => [OwedWorkLedger::FILE_ADDED_DATES, SQLITE3_TEXT]],
            'the next connection that owes file dates',
            LogCategory::forClass(self::class),
        );
        if ($owed->isFailure()) {
            return null;
        }
        $row = $owed->getValue();
        if ($row === null) {
            return ['connection' => null, 'changed' => 0, 'to' => 0, 'settled' => false];
        }
        $connection = RowCast::int($row['connection_id'] ?? null);
        $from = RowCast::int($row['after_file_id'] ?? null) + 1;
        $to = $from + SettingsRegistry::FILE_ADDED_DATES_IDS_PER_BATCH - 1;
        $files = self::FILES_IN_RANGE;
        $range = [
            ':from'       => [$from, SQLITE3_INTEGER],
            ':to'         => [$to, SQLITE3_INTEGER],
            ':connection' => [$connection, SQLITE3_INTEGER],
        ];
        $dated = $this->runner->execute(
            /* sql-identifier: fileServerAddedDatesSql() is literal SQL around the placeholders above */
            'INSERT INTO media_file_server_added_dates (media_file_id, added_at) ' . CurrentSchema::fileServerAddedDatesSql($files) . '
             ON CONFLICT(media_file_id) DO UPDATE SET added_at = excluded.added_at WHERE added_at IS NOT excluded.added_at',
            $range,
            'date the files of a media server again',
            LogCategory::forClass(self::class),
        );
        if ($dated->isFailure()) {
            return null;
        }
        $undated = $this->runner->execute(
            /* sql-identifier: fileServerAddedDatesSql() is literal SQL around the placeholders above */
            'DELETE FROM media_file_server_added_dates WHERE ' . $files . '
               AND media_file_id NOT IN (SELECT media_file_id FROM (' . CurrentSchema::fileServerAddedDatesSql($files) . '))',
            $range,
            'clear the dates no media server in use gives',
            LogCategory::forClass(self::class),
        );
        if ($undated->isFailure()) {
            return null;
        }
        $moved = $to >= $lastFile
            ? $this->runner->execute(
                'DELETE FROM scan_owed_work_items WHERE reason = :reason AND subject_id = :connection',
                [':reason' => [OwedWorkLedger::FILE_ADDED_DATES, SQLITE3_TEXT], ':connection' => [$connection, SQLITE3_INTEGER]],
                'settle the file dates of a connection',
                LogCategory::forClass(self::class),
            )
            : $this->ledger->write(fn(int $seq): Result => $this->runner->execute(
                'UPDATE scan_owed_work_items SET detail = :to, written_seq = :seq WHERE reason = :reason AND subject_id = :connection',
                [
                    ':reason'     => [OwedWorkLedger::FILE_ADDED_DATES, SQLITE3_TEXT],
                    ':connection' => [$connection, SQLITE3_INTEGER],
                    ':to'         => [(string) $to, SQLITE3_TEXT],
                    ':seq'        => [$seq, SQLITE3_INTEGER],
                ],
                'move the place of the file dates on',
                LogCategory::forClass(self::class),
            ), 'move the place of the file dates on');
        if ($moved->isFailure()) {
            return null;
        }

        return ['connection' => $connection, 'changed' => $dated->getValue() + $undated->getValue(), 'to' => $to, 'settled' => $to >= $lastFile];
    }
}
