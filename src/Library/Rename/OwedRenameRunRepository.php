<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\Owed\OwedWorkLedger;

/**
 * The runs of the tasks that write an Undo list, the rows of the reason {@see OwedWorkLedger::RENAME_RUN}
 * in the owed work ledger.
 *
 * A run writes its row before its first file and deletes it once it ended whole, when the library lists
 * every file the run renamed by its new name. A run that ends in between, because its worker was ended or
 * the computer stopped, leaves its row, and Finish Stopped Renames reads the run's Undo list and has the
 * library follow each rename the disk shows made, see
 * {@see \App\Tasks\Batch\Processors\StoppedRunLists}. A row's id is the number of the ledger's write that
 * made it, which the ledger never gives twice.
 */
final class OwedRenameRunRepository
{
    private const string COLUMNS = "subject_id AS id, json_extract(detail, '$.worker_pid') AS worker_pid,
                    json_extract(detail, '$.worker_start_mark') AS worker_start_mark, json_extract(detail, '$.written_at') AS written_at, detail";

    private readonly SqliteStatementRunner $runner;

    private readonly SqliteConnection $db;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly OwedWorkLedger $ledger,
        public readonly OwedRenameRows $rows,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Writes down that the run of job `$jobId`, by the process `$writer`, may rename files from here on, with
     * the volume each of the library folders `$libraryFolders` is on, and gives the row's id. A library
     * folder that is the empty mount point of a share later is on another volume than the one kept here.
     *
     * @param list<string> $libraryFolders
     * @return Result<int>
     */
    public function write(int $jobId, ProcessIdentity $writer, int $now, array $libraryFolders = []): Result
    {
        $category = LogCategory::forClass(self::class);
        $note = Json::encodeStored(['job_id' => $jobId] + $this->rows->noteOf($libraryFolders)->stored());
        if ($note === null) {
            return Result::invalidJsonFailure('The run could not be written as JSON: ' . json_last_error_msg())->withCategory($category);
        }
        // The row is on the disk before the first file moves, so a power cut after the move finds it.
        $rows = $this->db->withSyncedCommits(fn(): Result => $this->ledger->write(fn(int $seq): Result => $this->runner->executeReturning(
            "INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
             VALUES (:reason, '', :seq, '',
                     json_patch(:note, json_object('worker_pid', :worker_pid, 'worker_start_mark', :worker_start_mark, 'written_at', :now)),
                     datetime(:now, 'unixepoch'), :seq)
             RETURNING subject_id AS id",
            [
                ':reason'            => [OwedWorkLedger::RENAME_RUN, SQLITE3_TEXT],
                ':seq'               => [$seq, SQLITE3_INTEGER],
                ':note'              => [$note, SQLITE3_TEXT],
                ':worker_pid'        => [$writer->pid, SQLITE3_INTEGER],
                ':worker_start_mark' => [$writer->startMark, SQLITE3_TEXT],
                ':now'               => [$now, SQLITE3_INTEGER],
            ],
            'write down a run that renames files',
            $category,
        ), 'write down a run that renames files'));
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithInt(RowCast::int($rows->getValue()[0]['id'] ?? 0), 'The run that renames files is written down.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * Hands the row on with no process, as a run whose worker ended leaves it, for a run that threw in a
     * worker that goes on to other runs, so the next Finish Stopped Renames reads the run's list.
     *
     * @return Result<null>
     */
    public function handOver(int $id): Result
    {
        $changed = $this->runner->execute(
            "UPDATE scan_owed_work_items SET detail = json_set(detail, '$.worker_pid', 0, '$.worker_start_mark', '')
              WHERE reason = :reason AND subject_id = :id",
            [':reason' => [OwedWorkLedger::RENAME_RUN, SQLITE3_TEXT], ':id' => [$id, SQLITE3_INTEGER]],
            'hand a stopped run that renames files on',
            LogCategory::forClass(self::class),
        );
        if ($changed->isFailure()) {
            return $changed;
        }

        return Result::success('The run of row ' . $id . ' is handed on, so the next pass over stopped renames reads its list.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every row, oldest first. A run that is still at work has its row here too, so a caller asks
     * {@see OwedRenameRun::$writer} whether the run ended.
     *
     * @return Result<list<OwedRenameRun>>
     */
    public function all(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM scan_owed_work_items WHERE reason = :reason ORDER BY subject_id',
            [':reason' => [OwedWorkLedger::RENAME_RUN, SQLITE3_TEXT]],
            'read the runs that rename files',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(OwedRenameRun::fromRow(...), $rows->getValue()), 'The runs that rename files are read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
