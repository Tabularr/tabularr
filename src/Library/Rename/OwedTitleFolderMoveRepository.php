<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Config\SettingsRegistry;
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
 * The title folders that runs asked Sonarr or Radarr to move, the rows of the reason
 * {@see OwedWorkLedger::TITLE_FOLDER_MOVE} in the owed work ledger.
 *
 * A run writes a row before it sends the request and deletes it once the title has its new folder in
 * the library. A run that ends in between leaves the row, and Finish Stopped Renames has the library
 * follow the folder when the disk shows it moved, see
 * {@see \App\Tasks\Batch\Processors\StoppedTitleFolderMoves}.
 */
final class OwedTitleFolderMoveRepository
{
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
     * Writes down that the process `$writer` is about to ask for the move of `$oldPath` to `$newPath`, with
     * the volume each of the library folders `$libraryFolders` is on, and gives the row's id. The first
     * attempt to finish the row is due half a minute after `$now`, because Sonarr and Radarr can still be
     * moving the folder when the run is stopped.
     *
     * @param list<string> $libraryFolders
     * @return Result<int>
     */
    public function write(string $oldPath, string $newPath, ProcessIdentity $writer, int $now, array $libraryFolders = []): Result
    {
        $category = LogCategory::forClass(self::class);
        $detail = Json::encodeStored([
            'new_path' => $newPath,
            'worker_pid' => $writer->pid,
            'worker_start_mark' => $writer->startMark,
            'retry_at' => $now + SettingsRegistry::STOPPED_RENAME_FIRST_RETRY_SECONDS,
        ] + $this->rows->noteOf($libraryFolders)->stored());
        if ($detail === null) {
            return Result::invalidJsonFailure('The move of the title folder could not be written as JSON: ' . json_last_error_msg())->withCategory($category);
        }
        // The row is on the disk before the request goes, so a power cut after the move finds it.
        $rows = $this->db->withSyncedCommits(fn(): Result => $this->ledger->write(fn(int $seq): Result => $this->runner->executeReturning(
            "INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
             VALUES (:reason, '', :seq, :old_path, json(:detail), datetime(:now, 'unixepoch'), :seq)
             RETURNING subject_id AS id",
            [
                ':reason'   => [OwedWorkLedger::TITLE_FOLDER_MOVE, SQLITE3_TEXT],
                ':seq'      => [$seq, SQLITE3_INTEGER],
                ':old_path' => [$oldPath, SQLITE3_TEXT],
                ':detail'   => [$detail, SQLITE3_TEXT],
                ':now'      => [$now, SQLITE3_INTEGER],
            ],
            'write down the move of a title folder',
            $category,
        ), 'write down the move of a title folder'));
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithInt(RowCast::int($rows->getValue()[0]['id'] ?? 0), 'The move of the title folder is written down.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * Every row, oldest first, those of runs still at work included, so a caller asks
     * {@see OwedTitleFolderMove::$writer} whether the run that wrote it ended.
     *
     * @return Result<list<OwedTitleFolderMove>>
     */
    public function all(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT subject_id AS id, subject_path AS old_path, detail FROM scan_owed_work_items WHERE reason = :reason ORDER BY subject_id',
            [':reason' => [OwedWorkLedger::TITLE_FOLDER_MOVE, SQLITE3_TEXT]],
            'read the unfinished moves of title folders',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(OwedTitleFolderMove::fromRow(...), $rows->getValue()), 'The unfinished moves of title folders are read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
