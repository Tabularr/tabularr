<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\DolbyVision;

use App\MediaProcessing\DolbyVision\DoviToolSummary;
use PHPUnit\Framework\TestCase;

/** The summaries below are what dovi_tool 2.3.4 printed on lab guest 1396 for the test files. */
final class DoviToolSummaryTest extends TestCase
{
    public function testReadsTheFramesAndWhetherAProfile7LayerIsFull(): void
    {
        $fel = DoviToolSummary::parse("Parsing RPU file...\n\nSummary:\n  Frames: 72\n  Profile: 7 (FEL)\n  DM version: 1 (CM v2.9)\n");
        $mel = DoviToolSummary::parse("Summary:\n  Frames: 259\n  Profile: 7 (MEL)\n");
        $p8 = DoviToolSummary::parse("Summary:\n  Frames: 72\n  Profile: 8\n  DM version: 2 (CM v4.0)\n");

        self::assertEquals(new DoviToolSummary(72, 7, true), $fel);
        self::assertEquals(new DoviToolSummary(259, 7, false), $mel);
        self::assertEquals(new DoviToolSummary(72, 8, false), $p8);
    }

    public function testAnswersNullForOutputWithoutASummary(): void
    {
        self::assertNull(DoviToolSummary::parse('Error: No enhancement layer was found in input file'));
        self::assertNull(DoviToolSummary::parse("  Frames: 72\n"));
    }
}
