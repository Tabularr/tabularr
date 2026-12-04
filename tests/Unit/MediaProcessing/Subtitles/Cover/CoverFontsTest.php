<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cover;

use App\MediaProcessing\Subtitles\Cover\CoverBoxStyle;
use App\MediaProcessing\Subtitles\Cover\CoverFonts;
use App\Tasks\User\Subtitles\CoverBurnedInSubtitles;
use PHPUnit\Framework\TestCase;

/** The cover's font suggestions, and the faces the preview draws them with. */
final class CoverFontsTest extends TestCase
{
    private const string FACES_MODULE = '/web/assets/js/app/subtitle-fonts.js';

    public function testEverySuggestionIsAValidFontThePreviewDraws(): void
    {
        foreach (CoverFonts::SUGGESTIONS as $suggestion) {
            self::assertSame(1, preg_match(CoverBoxStyle::FONT_PATTERN, $suggestion['value']), $suggestion['value']);
            self::assertNotSame('', CoverFonts::previewFamily($suggestion['value']), $suggestion['value']);
            self::assertNotSame('', $suggestion['description'], $suggestion['value']);
        }
        self::assertSame('Arial', CoverFonts::SUGGESTIONS[0]['value']);
        self::assertSame(CoverBurnedInSubtitles::DEFAULTS['cover_font'], CoverFonts::SUGGESTIONS[0]['value']);
    }

    public function testThePreviewDrawsArialWithLiberationSansAndNamesNoFaceForAnUnknownFont(): void
    {
        self::assertSame('Liberation Sans', CoverFonts::previewFamily(' ARIAL '));
        self::assertSame(CoverFonts::FALLBACK, CoverFonts::previewFamily('Liberation Sans'));
        self::assertSame('', CoverFonts::previewFamily('Comic Neue'));
    }

    public function testTheFontOptionOffersTheSuggestions(): void
    {
        $font = array_values(array_filter(CoverBurnedInSubtitles::COVER_SCHEMA, static fn(array $field): bool => $field['key'] === 'cover_font'));

        self::assertSame(CoverFonts::SUGGESTIONS, $font[0]['suggestions'] ?? null);
    }

    public function testTheFacesModuleMapsTheSameNamesToFilesThatExist(): void
    {
        $root = dirname(__DIR__, 5);
        $module = (string) file_get_contents($root . self::FACES_MODULE);
        $faces = self::block($module, '/SUBTITLE_FONT_FACES = Object\.freeze\(\{(.*?)\}\);/s');
        $aliases = self::block($module, '/const ALIASES = Object\.freeze\(\{(.*?)\}\);/s');
        preg_match_all('/"([a-z ]+)": \[/', $faces, $families);
        preg_match_all('/(\w+): "/', $aliases, $aliased);
        $names = [...$families[1], ...$aliased[1]];
        sort($names);
        $expected = CoverFonts::previewNames();
        sort($expected);

        self::assertSame($expected, $names);
        preg_match_all('#DIR \+ "([^"]+)"#', $faces, $bundled);
        preg_match_all('#"(/assets/[^"]+)"#', $faces, $shipped);
        $paths = [
            ...array_map(static fn(string $file): string => '/web/assets/fonts/subtitles/' . $file, $bundled[1]),
            ...array_map(static fn(string $file): string => '/web' . $file, $shipped[1]),
        ];
        self::assertCount(6, $paths);
        foreach ($paths as $path) {
            self::assertFileExists($root . $path);
        }
    }

    /** The first group of a pattern that has to match the module. */
    private static function block(string $module, string $pattern): string
    {
        self::assertSame(1, preg_match($pattern, $module, $match), $pattern);

        return $match[1] ?? '';
    }
}
