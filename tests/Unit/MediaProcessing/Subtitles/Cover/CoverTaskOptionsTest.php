<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cover;

use App\MediaProcessing\Subtitles\Cover\CoverBoxStyle;
use App\MediaProcessing\Subtitles\Cover\CoverTaskOptions;
use App\MediaProcessing\Subtitles\Cover\CoverTextOptions;
use App\MediaProcessing\Subtitles\Cover\CoverTimingOptions;
use PHPUnit\Framework\TestCase;

final class CoverTaskOptionsTest extends TestCase
{
    /** The task's defaults and the engine's defaults are one cover, from either side. */
    public function testTheDefaultsAreTheEngineDefaults(): void
    {
        foreach ([[], CoverTaskOptions::DEFAULTS] as $options) {
            self::assertEquals(new CoverTimingOptions(), CoverTaskOptions::timing($options));
            self::assertEquals(new CoverTextOptions(), CoverTaskOptions::text($options));
            self::assertEquals(new CoverBoxStyle(), CoverTaskOptions::style($options));
            self::assertTrue(CoverTaskOptions::fixFirst($options));
            self::assertTrue(CoverTaskOptions::keepOriginal($options));
        }
    }

    public function testEveryKeyIsReadIntoItsField(): void
    {
        $options = [
            CoverTaskOptions::FIX_FIRST => false,
            CoverTaskOptions::START_EARLIER => 150,
            CoverTaskOptions::END_LATER => '250',
            CoverTaskOptions::CLOSE_GAPS => false,
            CoverTaskOptions::CLOSE_GAPS_UP_TO => 800,
            CoverTaskOptions::GAP_LEFT => 40,
            CoverTaskOptions::INCLUDE_TOP_LINES => true,
            CoverTaskOptions::LINE_PADDING => false,
            CoverTaskOptions::PADDING_WIDTH => 2,
            CoverTaskOptions::FONT => ' Verdana ',
            CoverTaskOptions::FONT_SIZE => 22.5,
            CoverTaskOptions::BOLD => false,
            CoverTaskOptions::BOX_PADDING => 4.5,
            CoverTaskOptions::BOX_COLOR => '#102030',
            CoverTaskOptions::BOX_OPACITY => 80,
            CoverTaskOptions::TEXT_COLOR => '#FFFF00',
            CoverTaskOptions::BOTTOM_MARGIN => 40,
            CoverTaskOptions::KEEP_ORIGINAL => false,
        ];

        self::assertEquals(new CoverTimingOptions(150, 250, false, 800, 40, true), CoverTaskOptions::timing($options));
        self::assertEquals(new CoverTextOptions(false, 2), CoverTaskOptions::text($options));
        self::assertEquals(new CoverBoxStyle('Verdana', 22.5, false, 4.5, '#102030', 80, '#FFFF00', 40), CoverTaskOptions::style($options));
        self::assertFalse(CoverTaskOptions::fixFirst($options));
        self::assertFalse(CoverTaskOptions::keepOriginal($options));
    }

    public function testANegativeTimeReadsAsZero(): void
    {
        $timing = CoverTaskOptions::timing([CoverTaskOptions::START_EARLIER => -300, CoverTaskOptions::GAP_LEFT => -1]);

        self::assertSame(0, $timing->startEarlierMs);
        self::assertSame(0, $timing->gapLeftMs);
    }

    public function testEveryKeyStartsWithThePrefix(): void
    {
        foreach (array_keys(CoverTaskOptions::DEFAULTS) as $key) {
            self::assertStringStartsWith('cover_', $key);
        }
    }
}
