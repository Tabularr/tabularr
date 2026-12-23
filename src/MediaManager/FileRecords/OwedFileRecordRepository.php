<?php

declare(strict_types=1);

namespace App\MediaManager\FileRecords;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Library\Owed\OwedWorkLedger;
use App\Library\Rename\OwedRenameRows;

/**
 * The records of files a run renamed, until each media manager has them again, the rows of the reason
 * {@see OwedWorkLedger::FILE_RECORD} in the owed work ledger. A row names the title folder, so a title's
 * rows are found at once, and {@see OwedRenameRows} holds what it has in common with the rows of
 * unfinished renames.
 */
final readonly class OwedFileRecordRepository
{
    private const string COLUMNS = 'subject_id, source, subject_path, detail';

    /**
     * The index a read of one path seeks. The ledger is a queue that is empty most of the time, so the
     * statistics SQLite keeps for it are often those of a table of one row, and on them SQLite would read
     * the rows of the reason in the order of their IDs, to save sorting the one row it expects. A run
     * reads one path for each file it renames, so without the index each read goes through every record
     * the run wrote before it: 5.2 ms a file, and 279 seconds of a move of tens of thousands of files on a lab copy.
     */
    private const string PATH_INDEX = 'idx_scan_owed_work_items_path';

    private SqliteStatementRunner $runner;

    private SqliteConnection $db;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private OwedWorkLedger $ledger,
        public OwedRenameRows $rows,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Writes the rows down together, where one with a number takes the place of the row with that number.
     * They are on the disk before the caller renames the files, so a power cut after a rename finds them.
     *
     * @param list<OwedFileRecord> $files
     * @return Result<null>
     */
    public function write(array $files): Result
    {
        $category = LogCategory::forClass(self::class);
        $details = [];
        foreach ($files as $file) {
            $json = Json::encodeStored($file->stored());
            if ($json === null) {
                return Result::invalidJsonFailure('The record of a renamed file could not be written as JSON: ' . json_last_error_msg())->withCategory($category);
            }
            $details[] = $json;
        }
        $what = 'write down the records of renamed files';
        // One savepoint around them all, so a stop leaves every row of the files or none.
        $written = $this->db->withSyncedCommits(fn(): Result => $this->ledger->write(function (int $seq) use ($files, $details, $what, $category): Result {
            foreach ($files as $index => $file) {
                $row = $index === 0
                    ? $this->insert($seq, $file, $details[$index], $what, $category)
                    : $this->ledger->write(fn(int $next): Result => $this->insert($next, $file, $details[$index], $what, $category), $what);
                if ($row->isFailure()) {
                    return $row;
                }
            }

            return Result::success();
        }, $what));

        return $written->isFailure() ? $written : Result::success(count($files) . ' records of renamed files written down.', LogLevel::Debug)->withCategory($category);
    }

    /** @return Result<mixed> */
    private function insert(int $seq, OwedFileRecord $file, string $detail, string $what, string $category): Result
    {
        if ($file->id > 0) {
            $gone = $this->rows->delete($file->id);
            if ($gone->isFailure()) {
                return $gone;
            }
        }

        return $this->runner->execute(
            "INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
             VALUES (:reason, :title_path, :seq, :new_path, :detail, datetime('now'), :seq)",
            [
                ':reason'     => [OwedWorkLedger::FILE_RECORD, SQLITE3_TEXT],
                ':title_path' => [$file->titlePath, SQLITE3_TEXT],
                ':seq'        => [$seq, SQLITE3_INTEGER],
                ':new_path'   => [$file->newPath, SQLITE3_TEXT],
                ':detail'     => [$detail, SQLITE3_TEXT],
            ],
            $what,
            $category,
        );
    }

    /**
     * Every row, oldest first, a run's that is still at work included.
     *
     * @return Result<list<OwedFileRecord>>
     */
    public function all(): Result
    {
        return $this->read('', []);
    }

    /**
     * The rows of one title folder, oldest first.
     *
     * @return Result<list<OwedFileRecord>>
     */
    public function ofTitle(string $titlePath): Result
    {
        return $this->read('AND source = :title_path', [':title_path' => [$titlePath, SQLITE3_TEXT]]);
    }

    /**
     * The row of the file that has the path since its last rename, or null.
     *
     * @return Result<OwedFileRecord|null>
     */
    public function at(string $path): Result
    {
        $rows = $this->read('AND subject_path = :path', [':path' => [$path, SQLITE3_TEXT]], self::PATH_INDEX);
        if ($rows->isFailure()) {
            return $rows;
        }
        $found = $rows->getValue();

        return Result::successWithNullableObject($found[count($found) - 1] ?? null, OwedFileRecord::class, 'The record of a renamed file is read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<string, array{mixed, int}> $params
     * @param string $index the index the read must seek, empty to leave the choice to SQLite
     * @return Result<list<OwedFileRecord>>
     */
    private function read(string $where, array $params, string $index = ''): Result
    {
        /* sql-identifier: the two conditions and the index are constants of this class with bound values */
        $rows = $this->runner->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM scan_owed_work_items' . ($index === '' ? '' : ' INDEXED BY ' . $index) . ' WHERE reason = :reason ' . $where . ' ORDER BY subject_id',
            [':reason' => [OwedWorkLedger::FILE_RECORD, SQLITE3_TEXT]] + $params,
            'read the records of renamed files',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(OwedFileRecord::fromRow(...), $rows->getValue()), 'The records of renamed files are read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
