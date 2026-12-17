<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\WaitingRowsFilter;
use App\Tasks\Staging\WaitingRowsOrder;
use PHPUnit\Framework\TestCase;

/**
 * The SQL that sums, filters, sorts, and pages the rows waiting in Staged Files, so the page reads
 * and decodes only the rows it shows, counts the bytes Accept replaces as each row counts them.
 */
final class WaitingRowsSqlTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use \Tests\Support\Staging\WaitingRowsTable;

    public function testTheSumOfTheBytesAcceptReplacesIsEachRowsOwnCount(): void
    {
        $rows = [
            // A split sends its original to the trash, which the row's size already counts.
            new StagedOutput(1, 10, 'split', 41, '/tv/a.mkv', 1000, 1, [
                new StagedFile('/tv/.tmp/a1.mkv', '/tv/a1.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 0.0, 1.0),
                new StagedFile('/tv/a.mkv', '/trash/a.mkv', StagedFileRole::Archive, OutputKind::Trash, sourceSize: 1000),
            ], 900, '2026-12-01 10:00:00'),
            // A join's part 1 is the original, and part 2 is replaced too.
            new StagedOutput(2, 11, 'join', 42, '/films/b pt1.mkv', 500, 1, [
                new StagedFile('/films/.tmp/b.mkv', '/films/b.mkv', StagedFileRole::Joined),
                new StagedFile('/films/b pt1.mkv', '/trash/b pt1.mkv', StagedFileRole::ReplacedPart, OutputKind::Trash, sourceSize: 500),
                new StagedFile('/films/b pt2.mkv', '/trash/b pt2.mkv', StagedFileRole::Archive, OutputKind::Trash, sourceSize: 700),
            ], 1150, '2026-12-01 11:00:00'),
            // A cover replaces the cover at its name and sends its subtitle, the original, to the trash.
            new StagedOutput(3, 12, 'cover', 43, '/tv/c.en.srt', 200, 1, [
                new StagedFile('/tv/.tmp/c.ass', '/tv/c.en.ass', StagedFileRole::Beside, sourceSize: 680),
                new StagedFile('/tv/c.en.srt', '/trash/c.en.srt', StagedFileRole::Archive, OutputKind::Trash, sourceSize: 200),
            ], 700, '2026-12-01 12:00:00', reviewReason: 'Check the style'),
        ];
        $table = self::tableHolding($rows);

        $summary = self::assertSucceeded($table->waitingSummary());
        self::assertSame(array_sum(array_map(static fn(StagedOutput $row): int => $row->replacedBytes(), $rows)), $summary->originalBytes);
        self::assertSame([1000, 1200, 880], array_map(static fn(StagedOutput $row): int => $row->replacedBytes(), $rows));
        self::assertSame([3, 2750, 1], [$summary->count, $summary->outputBytes, $summary->needsLook]);
        self::assertSame(0, self::assertSucceeded($table->waitingSummary([3 => true]))->needsLook, 'a row its own run installs needs no look');

        $bySize = self::assertSucceeded($table->waitingPage(new WaitingRowsFilter(), WaitingRowsOrder::Size, true, 1, 25));
        self::assertSame([2, 1, 3], array_map(static fn(StagedOutput $row): int => $row->id, $bySize['rows']));
        $found = self::assertSucceeded($table->waitingPage(new WaitingRowsFilter(search: 'c.en.ass'), WaitingRowsOrder::Date, true, 1, 25));
        self::assertSame([3], array_map(static fn(StagedOutput $row): int => $row->id, $found['rows']), 'the name of a file a row puts in place matches');
        $notTrash = self::assertSucceeded($table->waitingPage(new WaitingRowsFilter(search: 'pt2'), WaitingRowsOrder::Date, true, 1, 25));
        self::assertSame(0, $notTrash['total'], 'a file the row sends to the trash does not');
    }
}
