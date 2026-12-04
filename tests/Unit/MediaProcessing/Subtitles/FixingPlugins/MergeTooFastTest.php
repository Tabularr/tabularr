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
use App\MediaProcessing\Subtitles\FixingPlugins\MergeTooFast;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * MergeTooFast joins a cue with the next when at least one of them reads too
 * fast (chars/sec over the threshold) and they are close enough in time. The
 * tests pin that intent: a fast cue with a small gap merges; two comfortably
 * slow cues are left alone; a fast cue separated by a large gap is skipped.
 */
final class MergeTooFastTest extends TestCase
{
    private SubFixerOptions $config;
    private ConsoleReportPrinter $printer;

    /** @var SrtFile&Stub */
    private SrtFile $srtFile;

    private SubFixerStats $stats;
    private MergeTooFast $plugin;

    /** @var array<int, SrtLine> */
    private array $finalLines = [];

    /** @var array<int, bool> */
    private array $mergedFlags = [];

    protected function setUp(): void
    {
        $this->config = new SubFixerOptions(); // MODIFY_LINES_ENABLED on; MERGE_OVER_CHAR_PER_SEC = 20

        $this->printer = self::createStub(ConsoleReportPrinter::class);

        /** @var SubFixerTextTools&MockObject $utils */
        $utils = self::createStub(SubFixerTextTools::class);
        /** @var SrtLineFactory&MockObject $srtLineFactory */
        $srtLineFactory = self::createStub(SrtLineFactory::class);

        $this->plugin = new MergeTooFast($this->config, $this->printer, new FixReportCollector(), $utils, $srtLineFactory);

        $this->srtFile = self::createStub(SrtFile::class);
        $this->stats = new SubFixerStats();
        $this->plugin->newFileInit($this->srtFile, $this->stats);
    }

    // Fast + close. Merge

    public function testRunMergesWhenOneLineIsTooFastAndCloseEnough(): void
    {
        // line1 reads 25 cps (> 20 threshold); gap to line2 is 500ms (< 2000 max).
        $line1 = $this->createLine(1000, 5000, 'Hello there', 11, charPerSec: 25.0);
        $line2 = $this->createLine(5500, 9000, 'how are you now', 15, charPerSec: 10.0);
        $this->configureLines([$line1, $line2]);

        $this->plugin->run();

        $this->assertCount(1, $this->finalLines);
        $this->assertSame(1, $this->stats->totalMergedTooFast);
        $this->assertTrue($this->mergedFlags[spl_object_id($line1)] ?? false);
        $this->assertStringContainsString('Hello there', $line1->getText());
        $this->assertStringContainsString('how are you now', $line1->getText());
    }

    // Both slow. No merge

    public function testRunLeavesTwoSlowLinesUntouched(): void
    {
        $line1 = $this->createLine(1000, 5000, 'Hello there', 11, charPerSec: 10.0);
        $line2 = $this->createLine(5500, 9000, 'how are you now', 15, charPerSec: 12.0);
        $this->configureLines([$line1, $line2]);

        $this->plugin->run();

        $this->assertCount(2, $this->finalLines);
        $this->assertSame(0, $this->stats->totalMergedTooFast);
    }

    // Fast but too far apart. Skip

    public function testRunSkipsWhenGapExceedsMax(): void
    {
        // Fast line, but line2 starts 3000ms after line1 ends (> 2000 MERGE_MAX_GAP).
        $line1 = $this->createLine(1000, 5000, 'Hello there', 11, charPerSec: 25.0);
        $line2 = $this->createLine(8000, 12000, 'how are you now', 15, charPerSec: 10.0);
        $this->configureLines([$line1, $line2]);

        $this->plugin->run();

        $this->assertCount(2, $this->finalLines);
        $this->assertSame(0, $this->stats->totalMergedTooFast);
    }

    // Helpers

    /** @param SrtLine[] $lines */
    private function configureLines(array $lines): void
    {
        $working = $lines;
        $this->srtFile->method('getLines')->willReturnCallback(function () use (&$working) {
            return $working;
        });
        $this->srtFile->method('setLines')->willReturnCallback(function (array $l) use (&$working): void {
            /** @var array<int, SrtLine> $l */
            $working = $l;
            $this->finalLines = array_values($l);
        });
    }

    /**
     * @return SrtLine&MockObject
     */
    private function createLine(
        int    $start,
        int    $end,
        string $text,
        int    $charCount,
        float  $charPerSec,
        bool   $isLyric = false,
        bool   $isSdh = false,
        bool   $isParenthesis = false,
        bool   $hasNote = false,
        bool   $containsSdhOrParenthesis = false,
        bool   $isDashDialog = false,
        bool   $isSentenceEnd = false,
    ): SrtLine {
        /** @var SrtLine&MockObject $line */
        $line = self::createStub(SrtLine::class);

        $trackedText = $text;
        $trackedEnd = $end;

        $line->method('setKey')->willReturnCallback(function (int $k) {});
        $line->method('getStart')->willReturn($start);
        $line->method('getEnd')->willReturnCallback(function () use (&$trackedEnd) {
            return $trackedEnd;
        });
        $line->method('setEnd')->willReturnCallback(function (int $e) use (&$trackedEnd) {
            $trackedEnd = $e;
        });
        $line->method('getText')->willReturnCallback(function () use (&$trackedText) {
            return $trackedText;
        });
        $line->method('setText')->willReturnCallback(function (string $t) use (&$trackedText) {
            $trackedText = $t;
        });
        $line->method('getTextClean')->willReturn($text);
        $line->method('getTextCleanKeepSymbols')->willReturn($text);
        $line->method('getCharCount')->willReturn($charCount);
        $line->method('getCharPerSec')->willReturn($charPerSec);
        $line->method('getIdealDuration')->willReturn(2000);
        $line->method('getBreaksCount')->willReturn(1);
        $line->method('isLyric')->willReturn($isLyric);
        $line->method('isSdh')->willReturn($isSdh);
        $line->method('isParenthesis')->willReturn($isParenthesis);
        $line->method('hasNote')->willReturn($hasNote);
        $line->method('containsSdhOrParenthesis')->willReturn($containsSdhOrParenthesis);
        $line->method('isDashDialog')->willReturn($isDashDialog);
        $line->method('isSentenceEnd')->willReturn($isSentenceEnd);
        $line->method('setCannotBreak')->willReturnCallback(function (bool $v) {});
        $line->method('setCannotSplit')->willReturnCallback(function (bool $v) {});
        $line->method('setMerged')->willReturnCallback(function (bool $v) use ($line) {
            $this->mergedFlags[spl_object_id($line)] = $v;
        });

        return $line;
    }
}
