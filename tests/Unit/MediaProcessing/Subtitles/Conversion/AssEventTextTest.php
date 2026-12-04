<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Conversion;

use App\MediaProcessing\Subtitles\Conversion\AssEventText;
use PHPUnit\Framework\TestCase;

final class AssEventTextTest extends TestCase
{
    public function testTagsBecomeOverridesAndTheTopTagMovesToTheFront(): void
    {
        self::assertSame('{\an8}{\i1}Top{\i0}\N{\b1}Second{\b0}', AssEventText::fromSrt("<i>Top</i>{\an8}\r\n<B>Second</b>"));
    }

    public function testAFontTagIsDroppedAndOtherAngleBracketsStayText(): void
    {
        self::assertSame('I <3 you', AssEventText::fromSrt('<font color="#fff">I <3 you</font>'));
    }

    public function testRowsSplitOnEveryLineBreakWithoutTheTopTag(): void
    {
        self::assertSame(['One', '{\u1}Two{\u0}', 'Three'], AssEventText::rows("{\an8}One\r<u>Two</u>\nThree"));
    }
}
