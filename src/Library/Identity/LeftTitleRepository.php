<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Owed\OwedWorkLedger;

/**
 * The titles that files left for another title, the rows of the reason {@see OwedWorkLedger::TITLE_LEFT}
 * in the owed work ledger.
 *
 * A file's line goes along to the title the file moved to, with every earlier version, so the title it
 * left holds nothing that says where the file went. The note is written in the transaction that moves
 * the line, and {@see TitleMerges} reads it to find a title that moved to another folder with all of its
 * files. A row is read for {@see TitleMergeRepository::SUCCESSOR_DAYS} days and then forgotten.
 */
class LeftTitleRepository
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
     * Writes down that line `$lineId` left title `$titleId` at `$now`, with the row `$fileId` the file had
     * last then. A line that left the title before takes the new row and time.
     *
     * @return Result<int>
     */
    public function note(int $titleId, int $lineId, int $fileId, string $now): Result
    {
        return $this->ledger->write(fn(int $seq): Result => $this->runner->execute(
            "INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
             VALUES (:reason, '', :title, CAST(:line AS TEXT), CAST(:file AS TEXT), :now, :seq)
             ON CONFLICT (reason, source, subject_id, subject_path)
             DO UPDATE SET detail = excluded.detail, written_at = excluded.written_at, written_seq = excluded.written_seq",
            [
                ':reason' => [OwedWorkLedger::TITLE_LEFT, SQLITE3_TEXT],
                ':title'  => [$titleId, SQLITE3_INTEGER],
                ':line'   => [$lineId, SQLITE3_INTEGER],
                ':file'   => [$fileId, SQLITE3_INTEGER],
                ':now'    => [$now, SQLITE3_TEXT],
                ':seq'    => [$seq, SQLITE3_INTEGER],
            ],
            'write down the title a file left',
            LogCategory::forClass(self::class),
        ), 'write down the title a file left');
    }

    /**
     * The titles files left at or after `$since` that hold no live file and are merged into no title.
     *
     * @return Result<list<int>>
     */
    public function findEmptiedSince(string $since): Result
    {
        $read = $this->runner->fetchColumnList(
            "SELECT /* bulk-read-allow: the titles that emptied in the last days, a handful */ t.id FROM media_titles t
              WHERE t.id IN (SELECT subject_id FROM scan_owed_work_items WHERE reason = :reason AND written_at >= :since)
                AND t.merged_into_id IS NULL AND t.title_path <> ''
                AND NOT EXISTS (SELECT 1 FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                                 WHERE mi.media_title_id = t.id AND mf.deleted_at IS NULL)
              ORDER BY t.id",
            [':reason' => [OwedWorkLedger::TITLE_LEFT, SQLITE3_TEXT], ':since' => [$since, SQLITE3_TEXT]],
            'find the titles files left',
            LogCategory::forClass(self::class),
        );

        return $read->isFailure() ? $read : Result::successWithArray(array_map(RowCast::int(...), $read->getValue()), 'The titles files left are read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The last row each file had in the folder of title `$titleId`, which it left, with the title the file is
     * in now. A file that came back to the title is left out, and so is one that is still in that folder,
     * because its title changed there and it moved nowhere. The note names the row the file had when its line
     * changed titles, and that is a row of the new folder already where a run recorded the move and was
     * stopped before it gave the title its new folder.
     *
     * @return Result<list<array{id: int, extension: string, reason: string, deleted_at: string, successors: list<int>}>>
     */
    public function findFilesThatLeft(int $titleId): Result
    {
        $read = $this->runner->fetchAll(
            'SELECT /* bulk-read-allow: the lines that left one title, one row for each */ mf.id, mf.file_extension, mf.deleted_reason, mf.deleted_at, mi.media_title_id
               FROM scan_owed_work_items o
               JOIN media_titles t ON t.id = o.subject_id
               JOIN media_items mi ON mi.id = CAST(o.subject_path AS INTEGER) AND mi.media_title_id <> o.subject_id
               JOIN media_files mf ON mf.id = (SELECT MAX(p.id) FROM media_files p
                                                WHERE p.media_item_id = mi.id AND p.id <= CAST(o.detail AS INTEGER)
                                                  AND (p.file_path = t.title_path OR substr(p.file_path, 1, length(t.title_path) + 1) = t.title_path || \'/\'))
                                  AND mf.deleted_at IS NOT NULL
              WHERE o.reason = :reason AND o.subject_id = :title ORDER BY mf.id',
            [':reason' => [OwedWorkLedger::TITLE_LEFT, SQLITE3_TEXT], ':title' => [$titleId, SQLITE3_INTEGER]],
            'read the files that left a title',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray(array_map(static fn(array $row): array => [
            'id'         => RowCast::int($row['id'] ?? null),
            'extension'  => strtolower(RowCast::string($row['file_extension'] ?? null)),
            'reason'     => RowCast::string($row['deleted_reason'] ?? null),
            'deleted_at' => RowCast::string($row['deleted_at'] ?? null),
            'successors' => [RowCast::int($row['media_title_id'] ?? null)],
        ], $read->getValue()), 'The files that left a title are read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the rows written before `$before`, which no scan reads any more.
     *
     * @return Result<int> The rows deleted.
     */
    public function forgetBefore(string $before): Result
    {
        return $this->runner->execute(
            'DELETE FROM scan_owed_work_items WHERE reason = :reason AND written_at < :before',
            [':reason' => [OwedWorkLedger::TITLE_LEFT, SQLITE3_TEXT], ':before' => [$before, SQLITE3_TEXT]],
            'forget the titles files left long ago',
            LogCategory::forClass(self::class),
        );
    }
}
