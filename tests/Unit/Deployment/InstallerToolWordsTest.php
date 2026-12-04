<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * The tools page of the Windows Setup names each tool with what Tabularr uses it for, MediaInfo
 * first because every library scan needs it, and says in two lines what a tool found on the
 * computer means and how to download Tabularr's own copy instead.
 */
final class InstallerToolWordsTest extends TestCase
{
    private const string ISS = __DIR__ . '/../../../deploy/windows/installer/tabularr.iss';

    public function testEachToolSaysWhatItIsForWithMediaInfoFirst(): void
    {
        preg_match_all('/^Name: "tools\\\\(\w+)"; Description: "([^"]*)"/m', self::iss(), $rows, PREG_SET_ORDER);

        self::assertSame(['mediainfo', 'ffmpeg', 'mkvtoolnix'], array_column($rows, 1));
        self::assertMatchesRegularExpression('/\AMediaInfo - Reading file details \(\d+ MB\)\z/', $rows[0][2]);
        self::assertMatchesRegularExpression('/\AFFmpeg - Conversion and playback \(\d+ MB\)\z/', $rows[1][2]);
        self::assertMatchesRegularExpression('/\AMKVToolNix - Editing and extracting \(\d+ MB\)\z/', $rows[2][2]);
    }

    public function testTheNoteForAToolFoundOnTheComputerIsTwoLines(): void
    {
        self::assertStringContainsString(
            "Note := Note + 'Found on this computer: {#AppName} uses that copy.' + #13#10\n"
            . "      + 'To download {#AppName}''s own copy instead, check its box above.';",
            self::iss(),
        );
    }

    private static function iss(): string
    {
        $text = file_get_contents(self::ISS);
        self::assertIsString($text);

        return $text;
    }
}
