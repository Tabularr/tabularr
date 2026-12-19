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

    public function testARowThatAddsAFileBesideItsSourceReplacesOnlyWhatWasAtThatName(): void
    {
        $rows = [
            // Convert Embedded Picture Subtitles to SRT Files adds an SRT file, and the video stays.
            new StagedOutput(1, 10, 'ocr', 41, '/tv/a.mkv', 3_580_000_000, 1, [
                new StagedFile('/tv/.tmp/a.1a2b3c4d.srt', '/tv/a.en.srt', StagedFileRole::Beside),
            ], 69_350, '2026-12-01 10:00:00'),
            // The same, where an SRT file was already at that name, which Accept sends to the trash.
            new StagedOutput(2, 11, 'ocr', 42, '/tv/b.mkv', 2_000_000_000, 1, [
                new StagedFile('/tv/.tmp/b.1a2b3c4d.srt', '/tv/b.en.srt', StagedFileRole::Beside, sourceSize: 50_000),
            ], 60_000, '2026-12-01 11:00:00'),
            // A conversion replaces its source.
            new StagedOutput(3, 12, 'convert', 43, '/tv/c.mp4', 90_000, 1, [
                new StagedFile('/tv/.tmp/c.mkv', '/tv/c.mkv', StagedFileRole::Replacement),
            ], 80_000, '2026-12-01 12:00:00'),
        ];
        $table = self::tableHolding($rows);

        self::assertSame([0, 50_000, 90_000], array_map(static fn(StagedOutput $row): int => $row->replacedBytes(), $rows));
        $summary = self::assertSucceeded($table->waitingSummary());
        self::assertSame(140_000, $summary->originalBytes, 'the videos the SRT files are added beside stay, so no total counts them');
        self::assertSame(140_000, $summary->outputBytes, 'the outputs count only the rows that replace a file, as the originals do');
        self::assertSame(69_350, $summary->addedBytes, 'the SRT file added beside its video has a total of its own');
        self::assertSame(2, $summary->replacingRows);

        // An added row sorts by the size it adds, the size its column leads with.
        $bySize = self::assertSucceeded($table->waitingPage(new WaitingRowsFilter(), WaitingRowsOrder::Size, true, 1, 25));
        self::assertSame([3, 1, 2], array_map(static fn(StagedOutput $row): int => $row->id, $bySize['rows']));
        $byShare = self::assertSucceeded($table->waitingPage(new WaitingRowsFilter(), WaitingRowsOrder::Percent, false, 1, 25));
        self::assertSame([3, 2, 1], array_map(static fn(StagedOutput $row): int => $row->id, $byShare['rows']), 'a row with no original has no share, so it sorts last');
    }
}
