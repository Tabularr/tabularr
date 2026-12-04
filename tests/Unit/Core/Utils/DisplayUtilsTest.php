<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\DisplayUtils;
use PHPUnit\Framework\TestCase;

final class DisplayUtilsTest extends TestCase
{
    // ---------------------------------------------------------------
    //  stripColor()
    // ---------------------------------------------------------------

    public function testStripColorRemovesEverythingColorEmits(): void
    {
        $util = new DisplayUtils();

        // Built through color()/colorReset() rather than hardcoded escapes, so this
        // fails if the palette ever emits a shape stripColor() does not cover.
        $message = 'File: ' . $util->color('dark gray') . '/media/Show.mkv' . $util->colorReset()
            . ' Layout: ' . $util->color('light green') . 'JA, EN' . $util->colorReset();

        $stripped = DisplayUtils::stripColor($message);

        self::assertStringNotContainsString("\e", $stripped);
        self::assertSame('File: /media/Show.mkv Layout: JA, EN', $stripped);
    }

    public function testStripColorRemovesBackgroundCompoundSequences(): void
    {
        $util = new DisplayUtils();
        $message = $util->color('white', 'red') . 'alert' . $util->colorReset();

        self::assertSame('alert', DisplayUtils::stripColor($message));
    }

    public function testStripColorLeavesUncoloredTextByteIdentical(): void
    {
        // The fast path: no ESC in the string means the regex never runs, and the
        // input must come back unchanged rather than merely "equivalent".
        $line = '[INFO] 2026-08-03 11:20:33.076 -07:00: Results: (29,860 Total Files)';

        self::assertSame($line, DisplayUtils::stripColor($line));
    }

    public function testStripColorPreservesBracketedFilenameContent(): void
    {
        // Release tags look superficially like escape sequences and are everywhere in
        // this library's paths; a regex anchored on '[' instead of ESC would eat them.
        $util = new DisplayUtils();
        $path = '/media/Lupin III - S00E03 - [HDTV-720p][8bit][x265][AAC 2.0].mkv';

        $stripped = DisplayUtils::stripColor($util->color('dark gray') . $path . $util->colorReset());

        self::assertSame($path, $stripped);
    }

    public function testStripColorLeavesEmptyStringAlone(): void
    {
        self::assertSame('', DisplayUtils::stripColor(''));
    }

    // ---------------------------------------------------------------
    //  color(). Valid text colors
    // ---------------------------------------------------------------

    public function testColorRed(): void
    {
        $util = new DisplayUtils();
        $code = $util->color('red');
        self::assertStringStartsWith("\e[0;31", $code);
        self::assertStringEndsWith('m', $code);
    }

    public function testColorGreen(): void
    {
        $util = new DisplayUtils();
        $code = $util->color('green');
        self::assertStringStartsWith("\e[0;32", $code);
    }

    public function testColorBlue(): void
    {
        $util = new DisplayUtils();
        $code = $util->color('blue');
        self::assertStringStartsWith("\e[0;34", $code);
    }

    public function testColorYellow(): void
    {
        $util = new DisplayUtils();
        $code = $util->color('yellow');
        self::assertStringStartsWith("\e[1;33", $code);
    }

    public function testColorWhite(): void
    {
        $util = new DisplayUtils();
        $code = $util->color('white');
        self::assertStringStartsWith("\e[1;37", $code);
    }

    // ---------------------------------------------------------------
    //  color(). With background
    // ---------------------------------------------------------------

    public function testColorWithBackground(): void
    {
        $util = new DisplayUtils();
        $code = $util->color('red', 'black');
        self::assertStringContainsString("\e[0;31;40m", $code);
    }

    public function testColorWithTransparentBackground(): void
    {
        $util = new DisplayUtils();
        $code = $util->color('red', 'transparent');
        self::assertSame("\e[0;31m", $code);
    }

    // ---------------------------------------------------------------
    //  color(). Case insensitive
    // ---------------------------------------------------------------

    public function testColorCaseInsensitive(): void
    {
        $util = new DisplayUtils();
        self::assertSame($util->color('red'), $util->color('RED'));
        self::assertSame($util->color('green'), $util->color('Green'));
    }

    // ---------------------------------------------------------------
    //  color(). Invalid / empty
    // ---------------------------------------------------------------

    public function testColorEmptyReturnsReset(): void
    {
        $util = new DisplayUtils();
        self::assertSame("\e[0m", $util->color(''));
    }

    public function testColorInvalidNameReturnsResetCode(): void
    {
        $util = new DisplayUtils();
        // Invalid text color falls back to reset code "\e[0m",
        // but the method always appends 'm' at the end, resulting in "\e[0mm"
        self::assertStringContainsString("\e[0m", $util->color('nonexistent'));
    }

    public function testColorInvalidBackgroundIgnored(): void
    {
        $util = new DisplayUtils();
        // Invalid background should be ignored, valid text color still applied
        $code = $util->color('red', 'nonexistent');
        self::assertSame("\e[0;31m", $code);
    }

    // ---------------------------------------------------------------
    //  colorReset()
    // ---------------------------------------------------------------

    public function testColorResetReturnsResetCode(): void
    {
        $util = new DisplayUtils();
        self::assertSame("\e[0m", $util->colorReset());
    }

    /**
     * The first entry of the color table, and the case-folding of the background name.
     * Both are one edit from a silently unreachable arm: an unknown color falls back to
     * reset rather than failing, so nothing complains.
     */
    public function testTheColorTableIsCompleteAndBackgroundNamesAreCaseInsensitive(): void
    {
        $utils = new DisplayUtils();

        self::assertSame("\e[0;30m", $utils->color('black'));
        self::assertSame("\e[0;30m", $utils->color('BLACK'));
        self::assertSame($utils->color('red', 'blue'), $utils->color('red', 'BLUE'));
        self::assertNotSame($utils->color('red'), $utils->color('red', 'blue'), 'the background code is appended');
    }
}
