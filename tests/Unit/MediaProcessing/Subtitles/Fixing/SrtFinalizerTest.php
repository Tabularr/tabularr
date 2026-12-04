<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\ConsoleReportPrinter;
use App\MediaProcessing\Subtitles\Fixing\FixReason;
use App\MediaProcessing\Subtitles\Fixing\SrtFile;
use App\MediaProcessing\Subtitles\Fixing\SrtFinalizer;
use App\MediaProcessing\Subtitles\Fixing\SrtLine;
use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerStats;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTextTools;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * SrtFinalizer is SubFixer's last pass: it re-numbers the surviving cues, drops the ones
 * that cleaned out to nothing, tallies the post-fix statistics, and concatenates the SRT
 * text that gets written to disk. These tests pin the numbering, the empty-line removal,
 * and the "new" counters. The interleaved jobs the class's own docblock warns about.
 */
final class SrtFinalizerTest extends TestCase
{
    private SubFixerOptions $config;
    private SrtFinalizer $finalizer;

    protected function setUp(): void
    {
        $this->config = new SubFixerOptions();
        $this->config->MODIFY_LINES_ENABLED = true;

        $printer = self::createStub(ConsoleReportPrinter::class);

        /** @var SubFixerTextTools&MockObject $utils */
        $utils = self::createStub(SubFixerTextTools::class);
        // Deterministic, injective timestamp rendering: "T<ms>".
        $utils->method('convertToSeconds')->willReturnCallback(fn(int $n): string => 'T' . $n);

        $this->finalizer = new SrtFinalizer($this->config, $utils, $printer);
    }

    // Serializes a single cue in SRT shape

    public function testSerializesSingleCue(): void
    {
        $line = $this->createLine(start: 1000, end: 3000, text: 'Hello world', textClean: 'Hello world');
        $srtFile = $this->srtFileWith([$line]);
        $stats = new SubFixerStats();

        $output = $this->finalizer->finalize($srtFile, $stats);

        $this->assertSame("1\nT1000 --> T3000\nHello world\n\n", $output);
        $this->assertSame(1, $stats->newTotalLines);
    }

    // Empties are removed and survivors re-numbered from 1

    public function testRemovesEmptyCueAndRenumbersSurvivor(): void
    {
        $empty = $this->createLine(start: 500, end: 900, text: '', textClean: '');
        $kept = $this->createLine(start: 1000, end: 3000, text: 'Kept', textClean: 'Kept');

        $captured = null;
        $srtFile = $this->srtFileWith([$empty, $kept], $captured);
        $stats = new SubFixerStats();

        $output = $this->finalizer->finalize($srtFile, $stats);

        $this->assertSame(1, $stats->totalEmptyRemoved);
        // The survivor is numbered 1, not 2. The empty never consumed an index.
        $this->assertSame("1\nT1000 --> T3000\nKept\n\n", $output);
        $this->assertSame(1, $stats->newTotalLines);
        // The empty cue is spliced out of the file's line list.
        $this->assertIsArray($captured);
        $this->assertCount(1, $captured);
    }

    public function testARemovedEmptyCueIsKeptAsDroppedWithItsReason(): void
    {
        $empty = $this->createLine(start: 500, end: 900, text: '', textClean: '');
        $kept = $this->createLine(start: 1000, end: 3000, text: 'Kept', textClean: 'Kept');
        $srtFile = $this->createMock(SrtFile::class);
        $srtFile->lines = [$empty, $kept];
        $srtFile->expects(self::once())->method('recordDroppedLine')->with($empty, FixReason::EmptyRemoved);

        $this->finalizer->finalize($srtFile, new SubFixerStats());
    }

    // With MODIFY_LINES disabled, a cue of symbols alone is kept verbatim

    public function testKeepsACueWithNoWordsWhenModifyLinesDisabled(): void
    {
        $this->config->MODIFY_LINES_ENABLED = false;

        $symbols = $this->createLine(start: 500, end: 900, text: '♪', textClean: '');
        $srtFile = $this->srtFileWith([$symbols]);
        $stats = new SubFixerStats();

        $output = $this->finalizer->finalize($srtFile, $stats);

        $this->assertSame(0, $stats->totalEmptyRemoved);
        $this->assertSame("1\nT500 --> T900\n♪\n\n", $output);
        $this->assertSame(1, $stats->newTotalLines);
    }

    // A cue with no text at all would be written as a broken SRT block, so it goes either way

    public function testRemovesACueWithNoTextWhenModifyLinesDisabled(): void
    {
        $this->config->MODIFY_LINES_ENABLED = false;

        $empty = $this->createLine(start: 500, end: 900, text: '', textClean: '');
        $kept = $this->createLine(start: 1000, end: 2000, text: 'Kept', textClean: 'Kept');
        $srtFile = $this->srtFileWith([$empty, $kept]);
        $stats = new SubFixerStats();

        $output = $this->finalizer->finalize($srtFile, $stats);

        $this->assertSame(1, $stats->totalEmptyRemoved);
        $this->assertSame("1\nT1000 --> T2000\nKept\n\n", $output);
    }

    // Post-fix speed counters

    public function testCountsFastAndTooFastCues(): void
    {
        // 100 chars over 2000ms = 50 cps. Past FAST(20) and TOO_FAST(30).
        $line = $this->createLine(start: 0, end: 2000, text: 'x', textClean: 'x', charCount: 100);
        $srtFile = $this->srtFileWith([$line]);
        $stats = new SubFixerStats();

        $this->finalizer->finalize($srtFile, $stats);

        $this->assertSame(1, $stats->newTotalFast);
        $this->assertSame(1, $stats->newTotalTooFast);
    }

    public function testDoesNotCountSlowCueAsFast(): void
    {
        // 10 chars over 2000ms = 5 cps. Under FAST(20).
        $line = $this->createLine(start: 0, end: 2000, text: 'x', textClean: 'x', charCount: 10);
        $srtFile = $this->srtFileWith([$line]);
        $stats = new SubFixerStats();

        $this->finalizer->finalize($srtFile, $stats);

        $this->assertSame(0, $stats->newTotalFast);
        $this->assertSame(0, $stats->newTotalTooFast);
    }

    // Over-long duration counter (non-lyric branch)

    public function testCountsDurationTooLongForNonLyric(): void
    {
        // 9000ms duration > MAX_DURATION(8000), not a lyric.
        $line = $this->createLine(start: 0, end: 3000, text: 'x', textClean: 'x', duration: 9000, isLyric: false);
        $srtFile = $this->srtFileWith([$line]);
        $stats = new SubFixerStats();

        $this->finalizer->finalize($srtFile, $stats);

        $this->assertSame(1, $stats->totalDurationTooLong);
    }

    // Helpers

    /**
     * @param SrtLine[] $lines
     * @param array<int, SrtLine>|null $captured Receives whatever the finalizer hands setLines().
     * @return SrtFile&MockObject
     */
    private function srtFileWith(array $lines, mixed &$captured = null): SrtFile
    {
        /** @var SrtFile&MockObject $srtFile */
        $srtFile = self::createStub(SrtFile::class);
        $srtFile->lines = $lines;
        $srtFile->method('getLines')->willReturn($lines);
        $srtFile->method('setLines')->willReturnCallback(function (array $l) use (&$captured): void {
            $captured = $l;
        });

        return $srtFile;
    }

    /**
     * @return SrtLine&MockObject
     */
    private function createLine(
        int    $start,
        int    $end,
        string $text,
        string $textClean,
        int    $charCount = 0,
        ?int   $duration = null,
        bool   $isLyric = false,
    ): SrtLine {
        /** @var SrtLine&MockObject $line */
        $line = self::createStub(SrtLine::class);

        $trackedText = $text;

        $line->method('setKey')->willReturnCallback(function (int $k): void {});
        $line->method('getText')->willReturnCallback(function () use (&$trackedText): string {
            return $trackedText;
        });
        $line->method('setText')->willReturnCallback(function (string $t) use (&$trackedText): void {
            $trackedText = $t;
        });
        $line->method('getTextClean')->willReturn($textClean);
        $line->method('getStart')->willReturn($start);
        $line->method('getEnd')->willReturn($end);
        $line->method('getCharCount')->willReturn($charCount);
        $line->method('getDuration')->willReturn($duration ?? ($end - $start));
        $line->method('isLyric')->willReturn($isLyric);

        return $line;
    }
}
