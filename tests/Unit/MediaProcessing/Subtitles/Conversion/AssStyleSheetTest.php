<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Conversion;

use App\MediaProcessing\Subtitles\Conversion\AssStyleSheet;
use PHPUnit\Framework\TestCase;

final class AssStyleSheetTest extends TestCase
{
    private const string FORMAT = 'Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding';

    public function testAssStylesGiveItalicsAndTheNumpadTopRow(): void
    {
        $sheet = AssStyleSheet::fromHeader("[Script Info]\nPlayResY: 360\n\n[V4+ Styles]\n" . self::FORMAT . "\n"
            . "Style: Default,Roboto,26,&H00FFFFFF,&H000000FF,&H00000000,&H00000000,-1,0,0,0,100,100,0,0,1,1.3,0,2,20,20,23,1\n"
            . "Style: Top Italics,Roboto,26,&H00FFFFFF,&H000000FF,&H00000000,&H00000000,0,-1,0,0,100,100,0,0,1,1.3,0,8,20,20,23,1\n");

        self::assertSame(['italic' => false, 'top' => false], $sheet->get('Default'));
        self::assertSame(['italic' => true, 'top' => true], $sheet->get('top italics'));
        self::assertSame(['italic' => true, 'top' => true], $sheet->get('*Top Italics'));
        self::assertSame(['italic' => false, 'top' => false], $sheet->get('Missing'));
    }

    public function testSsaStylesUseTheLegacyTopRow(): void
    {
        $sheet = AssStyleSheet::fromHeader("[V4 Styles]\nFormat: Name, Fontname, Fontsize, Bold, Italic, Alignment\n"
            . "Style: Sign,Arial,20,0,1,6\nStyle: Low,Arial,20,0,0,2\n");

        self::assertSame(['italic' => true, 'top' => true], $sheet->get('Sign'));
        self::assertSame(['italic' => false, 'top' => false], $sheet->get('Low'));
    }

    public function testTopRows(): void
    {
        self::assertSame([7, 8, 9], array_values(array_filter(range(1, 11), AssStyleSheet::isTopNumpad(...))));
        self::assertSame([5, 6, 7], array_values(array_filter(range(1, 11), AssStyleSheet::isTopLegacy(...))));
    }
}
