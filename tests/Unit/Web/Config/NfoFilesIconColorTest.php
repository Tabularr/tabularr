<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Config\SettingsRegistry;
use App\Web\Config\Icon;
use PHPUnit\Framework\TestCase;

/**
 * The NFO Files icon takes the color the media table gives an .nfo file, so the source of NFO
 * files reads as that file on Settings → Metadata, in Setup, in the menus, and in the detail
 * panel. The icon carries a class of its own, which the browser's copy of the icon catalog
 * carries too, and the class paints the `--file-nfo` token, which holds the map's color.
 */
final class NfoFilesIconColorTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    public function testTheIconCarriesTheNfoFileColorEverywhereItIsDrawn(): void
    {
        self::assertSame('fa-solid fa-file-code file-icon--nfo', Icon::NfoFiles->classes());
        self::assertStringContainsString('<i class="fa-solid fa-file-code file-icon--nfo x"', Icon::NfoFiles->html('x'));
        self::assertStringContainsString('"nfo-files": "fa-solid fa-file-code file-icon--nfo"', self::read('web/assets/js/app/icons.js'));
        self::assertSame('fa-solid fa-file-lines', Icon::ViewLog->classes());
    }

    public function testTheClassPaintsTheTokenThatHoldsTheMediaTablesNfoColor(): void
    {
        self::assertMatchesRegularExpression('/\.file-icon--nfo\s*\{\s*color:\s*var\(--file-nfo\);\s*\}/', self::read('web/assets/css/app/table.css'));
        if (preg_match('/--file-nfo:\s*oklch\(([\d.]+)%\s+([\d.]+)\s+([\d.]+)deg\);/', self::read('web/assets/css/app/tokens.css'), $token) !== 1) {
            self::fail('tokens.css declares --file-nfo as an oklch() color.');
        }
        if (preg_match('/-#([0-9a-f]{6})$/', SettingsRegistry::FILE_ICON_DEFAULT_MAP['nfo'], $mapped) !== 1) {
            self::fail('The media table gives an .nfo file a color of its own.');
        }

        $drawn = self::oklchToRgb((float) $token[1] / 100, (float) $token[2], (float) $token[3]);
        foreach (str_split($mapped[1], 2) as $channel => $hex) {
            self::assertEqualsWithDelta(hexdec($hex), $drawn[$channel], 1.0, 'The token draws the color of an .nfo file in the media table.');
        }
    }

    /** @return list<float> the sRGB channels, 0 to 255, of an OKLCH color */
    private static function oklchToRgb(float $lightness, float $chroma, float $hue): array
    {
        $a = $chroma * cos(deg2rad($hue));
        $b = $chroma * sin(deg2rad($hue));
        $l = ($lightness + 0.3963377774 * $a + 0.2158037573 * $b) ** 3;
        $m = ($lightness - 0.1055613458 * $a - 0.0638541728 * $b) ** 3;
        $s = ($lightness - 0.0894841775 * $a - 1.2914855480 * $b) ** 3;
        $linear = [
            4.0767416621 * $l - 3.3077115913 * $m + 0.2309699292 * $s,
            -1.2684380046 * $l + 2.6097574011 * $m - 0.3413193965 * $s,
            -0.0041960863 * $l - 0.7034186147 * $m + 1.7076147010 * $s,
        ];

        return array_map(static fn(float $c): float => 255 * ($c <= 0.0031308 ? 12.92 * $c : 1.055 * $c ** (1 / 2.4) - 0.055), $linear);
    }

    private static function read(string $path): string
    {
        $text = file_get_contents(self::ROOT . '/' . $path);
        self::assertIsString($text);

        return $text;
    }
}
