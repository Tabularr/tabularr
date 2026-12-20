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
 * The relinks a scan wrote down for the hand-over of an emptied title's matches, the rows of the
 * reason {@see OwedWorkLedger::TITLE_HANDOVER} in the owed work ledger.
 *
 * A scan's relink moves a file's line from one title to another and writes the pair down in the same
 * transaction, with the start of the scan and a count of the files. {@see EmptiedTitleHandover}
 * works every row the ledger holds, so the rows a killed scan or a failed hand-over left are
 * worked by the next scan with its own. A row names the scan as its source, the title the files left
 * as its subject, and the line that holds them now, as text, as its path, so one scan's pair is one row.
 */
class OwedHandoverRepository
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
     * Writes down that the scan that started at `$scanStartedAt` moved one more file from title
     * `$fromTitleId` to line `$toItemId`.
     *
     * @return Result<int>
     */
    public function note(int $fromTitleId, int $toItemId, string $scanStartedAt): Result
    {
        return $this->ledger->write(fn(int $seq): Result => $this->runner->execute(
            "INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
             VALUES (:reason, :since, :from, CAST(:to AS TEXT), '1', strftime('%Y-%m-%d %H:%M:%S', 'now'), :seq)
             ON CONFLICT (reason, source, subject_id, subject_path)
             DO UPDATE SET detail = CAST(CAST(detail AS INTEGER) + 1 AS TEXT), written_seq = excluded.written_seq",
            [
                ':reason' => [OwedWorkLedger::TITLE_HANDOVER, SQLITE3_TEXT],
                ':from'   => [$fromTitleId, SQLITE3_INTEGER],
                ':to'     => [$toItemId, SQLITE3_INTEGER],
                ':since'  => [$scanStartedAt, SQLITE3_TEXT],
                ':seq'    => [$seq, SQLITE3_INTEGER],
            ],
            'write down a relink the hand-over works',
            LogCategory::forClass(self::class),
        ), 'write down a relink the hand-over works');
    }

    /**
     * Every row, in the order the scans started.
     *
     * @return Result<list<OwedHandover>>
     */
    public function all(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT subject_id AS from_title_id, CAST(subject_path AS INTEGER) AS to_item_id, source AS scan_started_at, CAST(detail AS INTEGER) AS files
               FROM scan_owed_work_items WHERE reason = :reason
              ORDER BY source, subject_id, CAST(subject_path AS INTEGER)',
            [':reason' => [OwedWorkLedger::TITLE_HANDOVER, SQLITE3_TEXT]],
            'read the relinks the hand-over owes',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(
            static fn(array $row): OwedHandover => new OwedHandover(
                RowCast::int($row['from_title_id'] ?? null),
                RowCast::int($row['to_item_id'] ?? null),
                RowCast::string($row['scan_started_at'] ?? null),
                RowCast::int($row['files'] ?? null),
            ),
            $rows->getValue(),
        ), 'The relinks the hand-over owes are read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the rows the hand-over settled, 300 to a statement, because a music library's title
     * depth fix relinks every track and leaves a row for each.
     *
     * @param list<OwedHandover> $owed
     * @return Result<int> The rows deleted.
     */
    public function forget(array $owed): Result
    {
        $deleted = 0;
        foreach (array_chunk($owed, 300) as $chunk) {
            $keys = [];
            $bindings = [':reason' => [OwedWorkLedger::TITLE_HANDOVER, SQLITE3_TEXT]];
            foreach ($chunk as $index => $one) {
                $keys[] = "(:from{$index}, CAST(:to{$index} AS TEXT), :since{$index})";
                $bindings[":from{$index}"] = [$one->fromTitleId, SQLITE3_INTEGER];
                $bindings[":to{$index}"] = [$one->toItemId, SQLITE3_INTEGER];
                $bindings[":since{$index}"] = [$one->scanStartedAt, SQLITE3_TEXT];
            }
            $done = $this->runner->execute(
                /* sql-identifier: a run of named placeholders inside constant SQL */
                'DELETE FROM scan_owed_work_items
                  WHERE reason = :reason AND (subject_id, subject_path, source) IN (VALUES ' . implode(', ', $keys) . ')',
                $bindings,
                'forget the relinks the hand-over settled',
                LogCategory::forClass(self::class),
            );
            if ($done->isFailure()) {
                return $done;
            }
            $deleted += $done->getValue();
        }

        return Result::successWithInt($deleted, $deleted . ' relinks the hand-over settled are forgotten.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
