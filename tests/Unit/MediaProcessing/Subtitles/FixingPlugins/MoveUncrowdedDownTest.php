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
use App\MediaProcessing\Subtitles\FixingPlugins\MoveUncrowdedDown;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * MoveUncrowdedDown strips the `{\an8}` "move up" tag off an AN8 cue (bringing it back
 * down to the bottom of the screen), and, when the cue only mildly overlaps a
 * neighbor. Trims the offending neighbor's end so they no longer collide.
 */
#[AllowMockObjectsWithoutExpectations]
final class MoveUncrowdedDownTest extends TestCase
{
    private SubFixerOptions $config;
    private ConsoleReportPrinter $printer;

    /** @var SrtFile&MockObject */
    private SrtFile $srtFile;

    private MoveUncrowdedDown $plugin;

    protected function setUp(): void
    {
        $this->config = new SubFixerOptions();
        $this->config->BRING_UNCROWDED_DOWN_ENABLED = true;

        $this->printer = self::createStub(ConsoleReportPrinter::class);

        /** @var SubFixerTextTools&MockObject $utils */
        $utils = self::createStub(SubFixerTextTools::class);
        /** @var SrtLineFactory&MockObject $srtLineFactory */
        $srtLineFactory = self::createStub(SrtLineFactory::class);

        $this->plugin = new MoveUncrowdedDown($this->config, $this->printer, new FixReportCollector(), $utils, $srtLineFactory);

        $this->srtFile = $this->createMock(SrtFile::class);
        $this->plugin->newFileInit($this->srtFile, new SubFixerStats());
    }

    // Strips the {\an8} tag off an eligible AN8 line

    public function testStripsAn8TagFromEligibleLine(): void
    {
        $line = $this->createLine('{\an8}Hello there', isAn8: true);
        $this->srtFile->method('getLines')->willReturn([$line]);
        $this->srtFile->expects($this->once())->method('setLines');

        $this->plugin->run();

        $this->assertSame('Hello there', $line->getText());
    }

    // Disabled. Tag stays

    public function testDoesNothingWhenBringUncrowdedDownDisabled(): void
    {
        $this->config->BRING_UNCROWDED_DOWN_ENABLED = false;

        $line = $this->createLine('{\an8}Hello there', isAn8: true);
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertSame('{\an8}Hello there', $line->getText());
    }

    // Non-AN8 line untouched

    public function testSkipsNonAn8Line(): void
    {
        $line = $this->createLine('{\an8}Hello there', isAn8: false);
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertSame('{\an8}Hello there', $line->getText());
    }

    // Overlap too large. Left up

    public function testSkipsWhenOverlapExceedsMoveUpThreshold(): void
    {
        // MIN_OVERLAPPING_MOVE_UP is 500; an overlap of 600 means the cue is
        // genuinely crowded and must stay up, so the tag is NOT stripped.
        $line = $this->createLine('{\an8}Stay up', isAn8: true, isOverlapping: true, overlappingPrev: 600);
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertSame('{\an8}Stay up', $line->getText());
    }

    // Mild prev-overlap. Previous neighbor's end trimmed

    public function testTrimsPreviousNeighborEndOnMildOverlap(): void
    {
        $prev = $this->createLine('Earlier', isAn8: false, start: 0, end: 2000, duration: 2000);
        $line = $this->createLine(
            '{\an8}Down',
            isAn8: true,
            start: 1000,
            end: 3000,
            duration: 2000,
            isOverlapping: true,
            overlappingPrev: 100,
            overlappingNext: 0,
        );

        $lines = [$prev, $line];
        $this->srtFile->method('getLines')->willReturn($lines);

        $this->plugin->run();

        // prev.end pulled back to line.start - GAP_BETWEEN_LINES (25) = 975
        $this->assertSame(975, $prev->getEnd());
        // and the tag comes off the moved cue
        $this->assertSame('Down', $line->getText());
    }

    // Helpers

    /**
     * @return SrtLine&MockObject
     */
    private function createLine(
        string $text,
        bool   $isAn8,
        bool   $isOverlapping = false,
        int    $overlappingPrev = 0,
        int    $overlappingNext = 0,
        int    $start = 0,
        int    $end = 2000,
        int    $duration = 2000,
    ): SrtLine {
        /** @var SrtLine&MockObject $line */
        $line = self::createStub(SrtLine::class);

        $trackedText = $text;
        $trackedEnd = $end;

        $line->method('getKey')->willReturn(0);
        $line->method('setKey')->willReturnCallback(function (int $k): void {});
        $line->method('getText')->willReturnCallback(function () use (&$trackedText): string {
            return $trackedText;
        });
        $line->method('setText')->willReturnCallback(function (string $t) use (&$trackedText): void {
            $trackedText = $t;
        });
        $line->method('getEnd')->willReturnCallback(function () use (&$trackedEnd): int {
            return $trackedEnd;
        });
        $line->method('setEnd')->willReturnCallback(function (int $e) use (&$trackedEnd): void {
            $trackedEnd = $e;
        });
        $line->method('getStart')->willReturn($start);
        $line->method('getDuration')->willReturn($duration);
        $line->method('isAn8')->willReturn($isAn8);
        $line->method('isOverlapping')->willReturn($isOverlapping);
        $line->method('getOverlappingPrev')->willReturn($overlappingPrev);
        $line->method('getOverlappingNext')->willReturn($overlappingNext);

        return $line;
    }
}
