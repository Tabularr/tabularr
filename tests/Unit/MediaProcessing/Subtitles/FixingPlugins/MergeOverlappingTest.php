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
use App\MediaProcessing\Subtitles\FixingPlugins\MergeOverlapping;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * MergeOverlapping folds a cue into the next ONLY when their timings overlap
 * (this cue ends after the next one starts). The tests assert that intent: an
 * overlap triggers a merge (line removed, text joined, stats bumped, isMerged
 * set); a clean gap leaves both cues untouched.
 */
final class MergeOverlappingTest extends TestCase
{
    private SubFixerOptions $config;
    private ConsoleReportPrinter $printer;

    /** @var SrtFile&Stub */
    private SrtFile $srtFile;

    private SubFixerStats $stats;
    private MergeOverlapping $plugin;

    /** @var array<int, SrtLine> Captured final array handed to setLines(). */
    private array $finalLines = [];

    protected function setUp(): void
    {
        $this->config = new SubFixerOptions(); // MODIFY_LINES_ENABLED defaults on

        $this->printer = self::createStub(ConsoleReportPrinter::class);

        /** @var SubFixerTextTools&MockObject $utils */
        $utils = self::createStub(SubFixerTextTools::class);
        /** @var SrtLineFactory&MockObject $srtLineFactory */
        $srtLineFactory = self::createStub(SrtLineFactory::class);

        $this->plugin = new MergeOverlapping($this->config, $this->printer, new FixReportCollector(), $utils, $srtLineFactory);

        $this->srtFile = self::createStub(SrtFile::class);
        $this->stats = new SubFixerStats();
        $this->plugin->newFileInit($this->srtFile, $this->stats);
    }

    // Overlap. Merge

    public function testRunMergesOverlappingPair(): void
    {
        // line1 ends at 6000, line2 starts at 5000 to 1000ms overlap.
        $line1 = $this->createLine(1000, 6000, 'Hello there', 11);
        $line2 = $this->createLine(5000, 9000, 'how are you now', 15);
        $this->configureLines([$line1, $line2]);

        $this->plugin->run();

        // The two cues collapse into one.
        $this->assertCount(1, $this->finalLines);
        $this->assertSame(1, $this->stats->totalMergedOverlapping);
        $this->assertTrue($this->isMerged($line1));
        $this->assertStringContainsString('Hello there', $line1->getText());
        $this->assertStringContainsString('how are you now', $line1->getText());
    }

    // No overlap. No merge

    public function testRunLeavesNonOverlappingPairUntouched(): void
    {
        // line1 ends at 4000, line2 starts at 5000. Clean 1000ms gap.
        $line1 = $this->createLine(1000, 4000, 'Hello there', 11);
        $line2 = $this->createLine(5000, 9000, 'how are you now', 15);
        $this->configureLines([$line1, $line2]);

        $this->plugin->run();

        $this->assertCount(2, $this->finalLines);
        $this->assertSame(0, $this->stats->totalMergedOverlapping);
        $this->assertFalse($this->isMerged($line1));
    }

    // Excluded cue types are never merged

    public function testRunSkipsWhenLineIsLyric(): void
    {
        $line1 = $this->createLine(1000, 6000, 'Hello there', 11, isLyric: true);
        $line2 = $this->createLine(5000, 9000, 'how are you now', 15);
        $this->configureLines([$line1, $line2]);

        $this->plugin->run();

        $this->assertCount(2, $this->finalLines);
        $this->assertSame(0, $this->stats->totalMergedOverlapping);
    }

    /** A sign at the top shares the screen with the dialogue below, so neither merges. */
    public function testRunSkipsWhenEitherLineIsAtTheTop(): void
    {
        foreach ([[true, false], [false, true]] as [$firstTop, $secondTop]) {
            $line1 = $this->createLine(1000, 6000, 'NORTH RIDGE', 11, isAn8: $firstTop);
            $line2 = $this->createLine(5000, 9000, 'how are you now', 15, isAn8: $secondTop);
            $this->configureLines([$line1, $line2]);

            $this->plugin->run();

            $this->assertCount(2, $this->finalLines);
            $this->assertSame(0, $this->stats->totalMergedOverlapping);
        }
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

    private function isMerged(SrtLine $line): bool
    {
        return $this->mergedFlags[spl_object_id($line)] ?? false;
    }

    /** @var array<int, bool> */
    private array $mergedFlags = [];

    /**
     * @return SrtLine&MockObject
     */
    private function createLine(
        int    $start,
        int    $end,
        string $text,
        int    $charCount,
        bool   $isLyric = false,
        bool   $isSdh = false,
        bool   $isParenthesis = false,
        bool   $hasNote = false,
        bool   $containsSdhOrParenthesis = false,
        bool   $isDashDialog = false,
        bool   $isSentenceEnd = false,
        bool   $isAn8 = false,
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
        $line->method('getCharPerSec')->willReturn(10.0);
        $line->method('getIdealDuration')->willReturn(2000);
        $line->method('getBreaksCount')->willReturn(1);
        $line->method('isLyric')->willReturn($isLyric);
        $line->method('isSdh')->willReturn($isSdh);
        $line->method('isParenthesis')->willReturn($isParenthesis);
        $line->method('hasNote')->willReturn($hasNote);
        $line->method('containsSdhOrParenthesis')->willReturn($containsSdhOrParenthesis);
        $line->method('isDashDialog')->willReturn($isDashDialog);
        $line->method('isSentenceEnd')->willReturn($isSentenceEnd);
        $line->method('isAn8')->willReturn($isAn8);
        $line->method('setCannotBreak')->willReturnCallback(function (bool $v) {});
        $line->method('setCannotSplit')->willReturnCallback(function (bool $v) {});
        $line->method('setMerged')->willReturnCallback(function (bool $v) use ($line) {
            $this->mergedFlags[spl_object_id($line)] = $v;
        });

        return $line;
    }
}
