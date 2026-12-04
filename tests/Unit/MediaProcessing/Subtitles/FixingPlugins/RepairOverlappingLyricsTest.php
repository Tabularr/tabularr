<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\FixingPlugins;

use App\MediaProcessing\Subtitles\Fixing\ConsoleReportPrinter;
use App\MediaProcessing\Subtitles\Fixing\FixReportCollector;
use App\MediaProcessing\Subtitles\Fixing\SrtFile;
use App\MediaProcessing\Subtitles\Fixing\SrtLine;
use App\MediaProcessing\Subtitles\Fixing\SrtLineFactory;
use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerStats;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTextTools;
use App\MediaProcessing\Subtitles\FixingPlugins\RepairOverlappingLyrics;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * RepairOverlappingLyrics finds the next same-position lyric cue ahead of a lyric that
 * runs past it, and pulls the earlier lyric's end back to just before the next one starts
 * (minus GAP_BETWEEN_LINES). Non-lyrics, the final cue, and non-overlapping pairs are
 * skipped; a next-lyric on the opposite AN8 position is not considered a match.
 */
final class RepairOverlappingLyricsTest extends TestCase
{
    private SubFixerOptions $config;

    /** @var SrtFile&Stub */
    private SrtFile $srtFile;

    private SubFixerStats $stats;
    private RepairOverlappingLyrics $plugin;

    protected function setUp(): void
    {
        $this->config = new SubFixerOptions();

        $printer = self::createStub(ConsoleReportPrinter::class);
        /** @var SubFixerTextTools&MockObject $utils */
        $utils = self::createStub(SubFixerTextTools::class);
        /** @var SrtLineFactory&MockObject $srtLineFactory */
        $srtLineFactory = self::createStub(SrtLineFactory::class);

        $this->plugin = new RepairOverlappingLyrics($this->config, $printer, new FixReportCollector(), $utils, $srtLineFactory);

        $this->srtFile = self::createStub(SrtFile::class);
        $this->stats = new SubFixerStats();
        $this->plugin->newFileInit($this->srtFile, $this->stats);
    }

    // Repairs an overlapping lyric pair

    public function testRepairsOverlappingLyric(): void
    {
        $first = $this->createLine(0, isLyric: true, start: 1000, end: 3000);
        $next = $this->createLine(1, isLyric: true, start: 2000, end: 4000);
        $this->srtFile->method('getLines')->willReturn([$first, $next]);

        $this->plugin->run();

        // end pulled to next.start (2000) - GAP_BETWEEN_LINES (25)
        $this->assertSame(1975, $first->getEnd());
        $this->assertSame(1, $this->stats->totalRepairedOverlapping);
    }

    // Non-lyric untouched

    public function testSkipsNonLyricLine(): void
    {
        $first = $this->createLine(0, isLyric: false, start: 1000, end: 3000);
        $next = $this->createLine(1, isLyric: true, start: 2000, end: 4000);
        $this->srtFile->method('getLines')->willReturn([$first, $next]);

        $this->plugin->run();

        $this->assertSame(3000, $first->getEnd());
        $this->assertSame(0, $this->stats->totalRepairedOverlapping);
    }

    // No overlap. Nothing to repair

    public function testSkipsWhenNoOverlap(): void
    {
        // first ends at 1800, next starts at 2000. No overlap.
        $first = $this->createLine(0, isLyric: true, start: 1000, end: 1800);
        $next = $this->createLine(1, isLyric: true, start: 2000, end: 4000);
        $this->srtFile->method('getLines')->willReturn([$first, $next]);

        $this->plugin->run();

        $this->assertSame(1800, $first->getEnd());
        $this->assertSame(0, $this->stats->totalRepairedOverlapping);
    }

    // The final cue is never a repair candidate

    public function testSkipsFinalLyricLine(): void
    {
        $only = $this->createLine(0, isLyric: true, start: 1000, end: 3000);
        $this->srtFile->method('getLines')->willReturn([$only]);

        $this->plugin->run();

        $this->assertSame(3000, $only->getEnd());
        $this->assertSame(0, $this->stats->totalRepairedOverlapping);
    }

    // Opposite AN8 position is not a matching next-lyric

    public function testDoesNotRepairAgainstOppositePositionLyric(): void
    {
        // first is bottom (AN8 false); the only forward lyric is top (AN8 true), so it is
        // not on the same visual line and must not be treated as the overlapping partner.
        $first = $this->createLine(0, isLyric: true, start: 1000, end: 3000, isAn8: false);
        $next = $this->createLine(1, isLyric: true, start: 2000, end: 4000, isAn8: true);
        $this->srtFile->method('getLines')->willReturn([$first, $next]);

        $this->plugin->run();

        $this->assertSame(3000, $first->getEnd());
        $this->assertSame(0, $this->stats->totalRepairedOverlapping);
    }

    // Helpers

    /**
     * @return SrtLine&MockObject
     */
    private function createLine(
        int  $key,
        bool $isLyric,
        int  $start,
        int  $end,
        bool $isAn8 = false,
    ): SrtLine {
        /** @var SrtLine&MockObject $line */
        $line = self::createStub(SrtLine::class);

        $trackedEnd = $end;
        $trackedKey = $key;

        $line->method('getKey')->willReturnCallback(function () use (&$trackedKey): int {
            return $trackedKey;
        });
        $line->method('setKey')->willReturnCallback(function (int $k) use (&$trackedKey): void {
            $trackedKey = $k;
        });
        $line->method('getStart')->willReturn($start);
        $line->method('getEnd')->willReturnCallback(function () use (&$trackedEnd): int {
            return $trackedEnd;
        });
        $line->method('setEnd')->willReturnCallback(function (int $e) use (&$trackedEnd): void {
            $trackedEnd = $e;
        });
        $line->method('isLyric')->willReturn($isLyric);
        $line->method('isAn8')->willReturn($isAn8);

        return $line;
    }
}
