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

/**
 * The relinks a scan wrote down for the hand-over of an emptied title's matches, in
 * `runtime.scan_owed_handovers`.
 *
 * A scan's relink moves a file from one item to another and writes the pair down in the same
 * transaction, with the start of the scan and a count of the files. {@see EmptiedTitleHandover}
 * works every row the table holds, so the rows a killed scan or a failed hand-over left are
 * worked by the next scan with its own. Tabularr can lose every row, because a lost row costs only
 * the hand-over of a scan that was stopped at that moment.
 */
class OwedHandoverRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Writes down that the scan that started at `$scanStartedAt` moved one more file from item
     * `$fromItemId` to item `$toItemId`.
     *
     * @return Result<int>
     */
    public function note(int $fromItemId, int $toItemId, string $scanStartedAt): Result
    {
        return $this->runner->execute(
            'INSERT INTO "runtime"."scan_owed_handovers" (from_item_id, to_item_id, scan_started_at, files)
             VALUES (:from, :to, :since, 1)
             ON CONFLICT (from_item_id, to_item_id, scan_started_at) DO UPDATE SET files = files + 1',
            [
                ':from'  => [$fromItemId, SQLITE3_INTEGER],
                ':to'    => [$toItemId, SQLITE3_INTEGER],
                ':since' => [$scanStartedAt, SQLITE3_TEXT],
            ],
            'write down a relink the hand-over works',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Every row, in the order the scans started.
     *
     * @return Result<list<OwedHandover>>
     */
    public function all(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT from_item_id, to_item_id, scan_started_at, files FROM "runtime"."scan_owed_handovers"
              ORDER BY scan_started_at, from_item_id, to_item_id',
            [],
            'read the relinks the hand-over owes',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(
            static fn(array $row): OwedHandover => new OwedHandover(
                RowCast::int($row['from_item_id'] ?? null),
                RowCast::int($row['to_item_id'] ?? null),
                RowCast::string($row['scan_started_at'] ?? null),
                RowCast::int($row['files'] ?? null),
            ),
            $rows->getValue(),
        ), 'The relinks the hand-over owes are read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the rows the hand-over settled, 300 to a statement, because a music library's title
     * depth fix relinks every track to an item of its own and leaves a row for each.
     *
     * @param list<OwedHandover> $owed
     * @return Result<int> The rows deleted.
     */
    public function forget(array $owed): Result
    {
        $deleted = 0;
        foreach (array_chunk($owed, 300) as $chunk) {
            $keys = [];
            $bindings = [];
            foreach ($chunk as $index => $one) {
                $keys[] = "(:from{$index}, :to{$index}, :since{$index})";
                $bindings[":from{$index}"] = [$one->fromItemId, SQLITE3_INTEGER];
                $bindings[":to{$index}"] = [$one->toItemId, SQLITE3_INTEGER];
                $bindings[":since{$index}"] = [$one->scanStartedAt, SQLITE3_TEXT];
            }
            $done = $this->runner->execute(
                /* sql-identifier: a run of named placeholders inside constant SQL */
                'DELETE FROM "runtime"."scan_owed_handovers"
                  WHERE (from_item_id, to_item_id, scan_started_at) IN (VALUES ' . implode(', ', $keys) . ')',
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
