<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Library\TitleTags\Models\TitleTag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One palette of 20 design tokens, written out in FIVE places: PHP
 * ({@see TitleTag::COLOR_TOKENS}), JavaScript (`COLOR_SWATCHES` in
 * color-picker.js), and a `--style-*` custom property in each of the three theme
 * stylesheets. Adding a 21st color means touching all five, and every way of getting
 * that wrong is quiet:
 *
 *  - In JS but not PHP. The picker offers a swatch, and saving it is REJECTED.
 *    {@see \App\Library\TitleTags\TitleTagService} validates the stored color
 *    against COLOR_TOKENS, so the user picks a color and gets a validation error
 *    for a color that is visibly in the palette.
 *  - In PHP but not JS. The token is storable and valid, but no swatch offers it,
 *    so it is unreachable except by hand-editing.
 *  - In both but missing from a theme. `var(--style-teal)` resolves to nothing and
 *    the chip falls back to the accent color. It works in the theme you developed in
 *    and silently loses its color in the other, which is the hardest of the three to
 *    notice and the one most likely to ship.
 *
 * The JS side already asserts its own count and uniqueness; nothing compared the five
 * copies to each other until now.
 */
final class TitleTagColorPaletteTest extends TestCase
{
    private const string COLOR_PICKER_JS = 'web/assets/js/app/color-picker.js';

    /** Every theme that has to define a value for each token. */
    private const array THEME_STYLESHEETS = [
        'light' => 'web/assets/css/themes/light.css',
        'dark'  => 'web/assets/css/themes/dark.css',
        'auto'  => 'web/assets/css/themes/auto.css',
    ];

    /**
     * A Colorful chip of a palette color takes its fill from `--title-tag-<color>-fill`, which
     * `TitleTag::cssFill()` names. A theme without it paints the chip neutral. A Soft pill takes
     * `--<token>-fill`, and a Solid one `--<token>-solid` under `--<token>-content`.
     */
    #[DataProvider('themeStylesheets')]
    public function testEveryPaletteTokenHasAFillInTheTheme(string $theme, string $path): void
    {
        $css = $this->readRepoFile($path);

        $missing = [];
        foreach (TitleTag::COLOR_TOKENS as $token) {
            foreach (['fill', 'solid', 'content'] as $part) {
                if (preg_match('/--' . preg_quote($token, '/') . '-' . $part . '\s*:/', $css) !== 1) {
                    $missing[] = $token . '-' . $part;
                }
            }
            $fill = substr((string) TitleTag::cssFill($token), strlen('var('), -1);
            if (preg_match('/' . preg_quote($fill, '/') . '\s*:/', $css) !== 1) {
                $missing[] = $fill;
            }
        }

        self::assertSame([], $missing, sprintf('The %s theme does not define: %s.', $theme, implode(', ', $missing)));
    }

    /** Only a palette token has a fill of its own. tag-chip.css derives every other one. */
    public function testOnlyAPaletteTokenHasAFill(): void
    {
        self::assertSame('var(--title-tag-red-fill)', TitleTag::cssFill('style-red'));
        self::assertSame('var(--title-tag-black-fill)', TitleTag::cssFill(' style-black '));
        self::assertNull(TitleTag::cssFill('#ff8800'));
        self::assertNull(TitleTag::cssFill('aquamarine'));
        self::assertNull(TitleTag::cssFill('style-mauve'));
        self::assertNull(TitleTag::cssFill(''));
        self::assertNull(TitleTag::cssFill(null));
    }

    /**
     * Same tokens, same ORDER. Order is not incidental. The picker lays its swatches out
     * by it, so the two lists disagreeing on order means the grid the user sees is not the
     * one the palette describes.
     */
    public function testThePhpAndJavascriptPalettesAreIdentical(): void
    {
        self::assertSame(
            TitleTag::COLOR_TOKENS,
            $this->javascriptSwatches(),
            'The PHP palette and the color picker have drifted. A token in only one is '
            . 'either an unreachable color or a swatch the save path rejects.',
        );
    }

    /**
     * Each token must resolve to a real custom property in EVERY theme. `cssColor()` emits
     * `var(--<token>)` without a fallback, so an undefined property is not an error. The
     * declaration is simply invalid at computed-value time and the chip inherits.
     */
    #[DataProvider('themeStylesheets')]
    public function testEveryPaletteTokenIsDefinedInTheTheme(string $theme, string $path): void
    {
        $css = $this->readRepoFile($path);

        $missing = [];
        foreach (TitleTag::COLOR_TOKENS as $token) {
            if (preg_match('/--' . preg_quote($token, '/') . '\s*:/', $css) !== 1) {
                $missing[] = $token;
            }
        }

        self::assertSame(
            [],
            $missing,
            sprintf(
                'The %s theme defines no value for: %s. Chips using those tokens lose their '
                . 'color in this theme only.',
                $theme,
                implode(', ', $missing),
            ),
        );
    }

    /** @return array<string, array{string, string}> */
    public static function themeStylesheets(): array
    {
        $cases = [];
        foreach (self::THEME_STYLESHEETS as $theme => $path) {
            $cases[$theme] = [$theme, $path];
        }

        return $cases;
    }

    /**
     * A duplicate would render two identical swatches, and, because the picker keys its
     * selected state by token. Clicking either would highlight both.
     */
    public function testThePaletteHasNoDuplicates(): void
    {
        self::assertSame(
            TitleTag::COLOR_TOKENS,
            array_values(array_unique(TitleTag::COLOR_TOKENS)),
            'The palette lists a token twice.',
        );
    }

    /**
     * Tokens are bare names, never `var(...)` or a hex. cssColor() wraps them itself, so a
     * token stored with the wrapper already applied would emit `var(--var(--style-red))`.
     */
    public function testTokensAreBareNamesThatCssColorCanWrap(): void
    {
        foreach (TitleTag::COLOR_TOKENS as $token) {
            self::assertMatchesRegularExpression('/^style-[a-z]+$/', $token, $token . ' is not a bare token name.');
            self::assertSame('var(--' . $token . ')', TitleTag::cssColor($token));
        }
    }

    /** The title tag editor's open grid offers the fixed colors the shared picker does. */
    public function testThePhpAndJavascriptFixedColorsAreIdentical(): void
    {
        $source = $this->readRepoFile(self::COLOR_PICKER_JS);

        if (preg_match('/const FIXED_SWATCHES = \[(.*?)\];/', $source, $match) !== 1) {
            self::fail('FIXED_SWATCHES was not found in ' . self::COLOR_PICKER_JS . '.');
        }
        self::assertGreaterThan(0, preg_match_all('/\["(#[0-9a-f]{6})", "(\w+)"\]/', $match[1], $pairs));
        self::assertSame(TitleTag::FIXED_COLORS, array_combine($pairs[2], $pairs[1]));
    }

    /** The floor. Both sides are read from source, so an empty read must not pass. */
    public function testBothPalettesWereActuallyRead(): void
    {
        self::assertGreaterThanOrEqual(15, count(TitleTag::COLOR_TOKENS));
        self::assertGreaterThanOrEqual(15, count($this->javascriptSwatches()));
    }

    /** @return list<string> */
    private function javascriptSwatches(): array
    {
        $source = $this->readRepoFile(self::COLOR_PICKER_JS);

        if (preg_match('/export const COLOR_SWATCHES\s*=\s*\[(.*?)\];/s', $source, $match) !== 1) {
            self::fail('COLOR_SWATCHES was not found in ' . self::COLOR_PICKER_JS . '; the scan has collapsed.');
        }

        preg_match_all('/"([^"]+)"/', $match[1], $tokens);

        return $tokens[1];
    }

    private function readRepoFile(string $relativePath): string
    {
        $path = dirname(__DIR__, 4) . '/' . $relativePath;
        $source = file_get_contents($path);
        self::assertIsString($source, 'Could not read ' . $relativePath);

        return $source;
    }
}
