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
use App\MediaProcessing\Subtitles\FixingPlugins\MergeRepeatingLines;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * MergeRepeatingLines collapses two consecutive cues with identical text (compared
 * case-insensitively) into one. Splicing the duplicate out and stretching the survivor's
 * end time over it. Provided the gap is small. AN8 and dialogue cues are tracked as two
 * independent streams so a repeated dialogue line is never merged into an AN8 one.
 */
final class MergeRepeatingLinesTest extends TestCase
{
    private SubFixerOptions $config;

    /** @var SrtFile&Stub */
    private SrtFile $srtFile;

    private SubFixerStats $stats;
    private MergeRepeatingLines $plugin;

    protected function setUp(): void
    {
        $this->config = new SubFixerOptions();

        $printer = self::createStub(ConsoleReportPrinter::class);
        /** @var SubFixerTextTools&MockObject $utils */
        $utils = self::createStub(SubFixerTextTools::class);
        /** @var SrtLineFactory&MockObject $srtLineFactory */
        $srtLineFactory = self::createStub(SrtLineFactory::class);

        $this->plugin = new MergeRepeatingLines($this->config, $printer, new FixReportCollector(), $utils, $srtLineFactory);

        $this->srtFile = self::createStub(SrtFile::class);
        $this->stats = new SubFixerStats();
        $this->plugin->newFileInit($this->srtFile, $this->stats);
    }

    // Merges a repeated dialogue cue

    public function testMergesConsecutiveDuplicateDialogueLines(): void
    {
        $first = $this->createLine('Hello', start: 1000, end: 2000);
        $second = $this->createLine('Hello', start: 2100, end: 3000);

        $captured = $this->captureLines([$first, $second]);

        $this->plugin->run();

        $this->assertSame(1, $this->stats->totalMergedDuplicate);
        // duplicate spliced out, one survivor
        $this->assertCount(1, $captured());
        // survivor's end stretched over the duplicate
        $this->assertSame(3000, $first->getEnd());
    }

    // Case-insensitive text comparison

    public function testMergeIsCaseInsensitive(): void
    {
        $first = $this->createLine('Hello', start: 1000, end: 2000);
        $second = $this->createLine('HELLO', start: 2100, end: 3000);

        $this->captureLines([$first, $second]);

        $this->plugin->run();

        $this->assertSame(1, $this->stats->totalMergedDuplicate);
    }

    // Different text. Left alone

    public function testDoesNotMergeDifferentText(): void
    {
        $first = $this->createLine('Hello', start: 1000, end: 2000);
        $second = $this->createLine('Goodbye', start: 2100, end: 3000);

        $captured = $this->captureLines([$first, $second]);

        $this->plugin->run();

        $this->assertSame(0, $this->stats->totalMergedDuplicate);
        $this->assertCount(2, $captured());
    }

    // Gap too large. Not a repeat, left alone

    public function testDoesNotMergeWhenGapExceedsMaxGap(): void
    {
        // SPLIT_MERGE_MAX_GAP is 2000ms; a 3000ms gap is two separate utterances.
        $first = $this->createLine('Hello', start: 1000, end: 2000);
        $second = $this->createLine('Hello', start: 5000, end: 6000);

        $captured = $this->captureLines([$first, $second]);

        $this->plugin->run();

        $this->assertSame(0, $this->stats->totalMergedDuplicate);
        $this->assertCount(2, $captured());
    }

    // AN8 and dialogue streams are independent

    public function testDoesNotMergeAcrossAn8AndDialogueStreams(): void
    {
        // Same text, small gap, but one is AN8 and one is dialogue, so each is the
        // first cue of its own stream and there is nothing to merge into.
        $dialogue = $this->createLine('Hello', start: 1000, end: 2000, isAn8: false);
        $an8 = $this->createLine('Hello', start: 2100, end: 3000, isAn8: true);

        $captured = $this->captureLines([$dialogue, $an8]);

        $this->plugin->run();

        $this->assertSame(0, $this->stats->totalMergedDuplicate);
        $this->assertCount(2, $captured());
    }

    // Helpers

    /**
     * Wires the mock's getLines()/setLines() and returns a getter yielding whatever the
     * plugin last handed to setLines() (the survivors after splicing).
     *
     * @param SrtLine[] $lines
     * @return callable(): array<int, SrtLine>
     */
    private function captureLines(array $lines): callable
    {
        $result = $lines;
        $this->srtFile->method('getLines')->willReturn($lines);
        $this->srtFile->method('setLines')->willReturnCallback(function (array $l) use (&$result): void {
            /** @var array<int, SrtLine> $l */
            $result = $l;
        });
        /** @var \Closure(): array<int, SrtLine> $getter */
        $getter = function () use (&$result): array {
            return $result;
        };

        return $getter;
    }

    /**
     * @return SrtLine&MockObject
     */
    private function createLine(
        string $text,
        int    $start,
        int    $end,
        bool   $isAn8 = false,
        bool   $isSdh = false,
        float  $charPerSec = 20.0,
    ): SrtLine {
        /** @var SrtLine&MockObject $line */
        $line = self::createStub(SrtLine::class);

        $trackedEnd = $end;

        $line->method('getKey')->willReturn(0);
        $line->method('setKey')->willReturnCallback(function (int $k): void {});
        $line->method('getText')->willReturn($text);
        $line->method('getStart')->willReturn($start);
        $line->method('getEnd')->willReturnCallback(function () use (&$trackedEnd): int {
            return $trackedEnd;
        });
        $line->method('setEnd')->willReturnCallback(function (int $e) use (&$trackedEnd): void {
            $trackedEnd = $e;
        });
        $line->method('isAn8')->willReturn($isAn8);
        $line->method('isSdh')->willReturn($isSdh);
        // charPerSec >= TARGET (15) keeps the "slow line" merge-skip clause false, so the
        // duplicate-text path is what decides the merge in these tests.
        $line->method('getCharPerSec')->willReturn($charPerSec);

        return $line;
    }
}
