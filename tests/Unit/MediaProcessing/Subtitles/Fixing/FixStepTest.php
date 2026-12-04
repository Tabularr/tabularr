<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\FixReason;
use App\MediaProcessing\Subtitles\Fixing\FixStep;
use PHPUnit\Framework\TestCase;

final class FixStepTest extends TestCase
{
    public function testAddingTheTopTagIsAPositionChangeAlone(): void
    {
        self::assertSame(FixStep::POSITION, FixStep::aspectsOfText('[door creaks]', '{\an8}[door creaks]'));
    }

    public function testChangingTheWordsIsATextChange(): void
    {
        self::assertSame(FixStep::TEXT, FixStep::aspectsOfText('[engine revving]', '[Engine revving]'));
    }

    public function testBothChangesAreBothAspects(): void
    {
        self::assertSame(
            FixStep::TEXT | FixStep::POSITION,
            FixStep::aspectsOfText('{\an8}[engine revving]', '[Engine revving]'),
        );
    }

    public function testLineEndingsAndOuterBlanksAreNotAChange(): void
    {
        self::assertSame(0, FixStep::aspectsOfText("One\r\nTwo ", "One\nTwo"));
        self::assertSame("One\nTwo", FixStep::words("{\\an8}One\r\nTwo "));
        self::assertTrue(FixStep::isTop('{\an8}Up here'));
        self::assertFalse(FixStep::isTop('Down here'));
    }

    public function testTouchesReadsTheMask(): void
    {
        $step = new FixStep(FixReason::UncrowdedLowered, FixStep::POSITION | FixStep::TIMING);

        self::assertTrue($step->touches(FixStep::TIMING));
        self::assertTrue($step->touches(FixStep::TEXT | FixStep::POSITION));
        self::assertFalse($step->touches(FixStep::TEXT | FixStep::STRUCTURE));
    }
}
