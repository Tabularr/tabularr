<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeRename;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\Owed\OwedWorkLedger;

/**
 * What Reorder Files was asked for and has not queued yet, the rows of the reason
 * {@see OwedWorkLedger::REORDER_RENAME} in the owed work ledger.
 *
 * Each choice merges the series in transactions of its own, and the launch of the rename writes the main
 * database and runtime.db, so no one transaction holds them all. The row is written before the first choice and deleted once the rename is queued, so a
 * process killed in between leaves it, and {@see \App\Web\Services\ReorderRenameDuty} finishes it.
 */
class OwedReorderRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory, private readonly OwedWorkLedger $ledger)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Writes down what was asked for and gives the row's id.
     *
     * @return Result<int>
     */
    public function write(OwedReorder $reorder): Result
    {
        $category = LogCategory::forClass(self::class);
        $detail = Json::encodeStored($reorder->stored());
        if ($detail === null) {
            return Result::invalidJsonFailure('The choices could not be written as JSON: ' . json_last_error_msg())->withCategory($category);
        }
        $rows = $this->ledger->write(fn(int $seq): Result => $this->runner->executeReturning(
            "INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
             VALUES (:reason, '', :seq, :title_path, json(:detail), datetime(:written_at, 'unixepoch'), :seq)
             RETURNING subject_id AS id",
            [
                ':reason'     => [OwedWorkLedger::REORDER_RENAME, SQLITE3_TEXT],
                ':seq'        => [$seq, SQLITE3_INTEGER],
                ':title_path' => [$reorder->titlePath, SQLITE3_TEXT],
                ':detail'     => [$detail, SQLITE3_TEXT],
                ':written_at' => [$reorder->writtenAt, SQLITE3_INTEGER],
            ],
            'write down what a person reorders',
            $category,
        ), 'write down what a person reorders');
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithInt(RowCast::int($rows->getValue()[0]['id'] ?? 0), 'What the person reorders is written down.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * Deletes a row once its rename is queued, or once its choices were taken back.
     *
     * @return Result<int>
     */
    public function delete(int $id): Result
    {
        return $this->runner->execute(
            'DELETE FROM scan_owed_work_items WHERE reason = :reason AND subject_id = :id',
            [':reason' => [OwedWorkLedger::REORDER_RENAME, SQLITE3_TEXT], ':id' => [$id, SQLITE3_INTEGER]],
            'delete what a person reordered',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Every row, oldest first, one a request still works on included.
     *
     * @return Result<list<OwedReorder>>
     */
    public function all(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT subject_id AS id, subject_path AS title_path, detail FROM scan_owed_work_items WHERE reason = :reason ORDER BY subject_id',
            [':reason' => [OwedWorkLedger::REORDER_RENAME, SQLITE3_TEXT]],
            'read what is not reordered yet',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(OwedReorder::fromRow(...), $rows->getValue()), 'What is not reordered yet is read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
