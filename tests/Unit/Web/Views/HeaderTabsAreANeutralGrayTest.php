<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The tabs along the bottom of a header's artwork, such as the title header's, are a dark, neutral
 * gray, so the light theme's tabs do not read as black among its softer colors and the band's blue
 * adds no color under them. The dark themes take a darker gray than the light theme, because their
 * band beside the tabs is about as light as the light theme's gray over a dark picture, so that
 * gray would blend into it.
 */
final class HeaderTabsAreANeutralGrayTest extends TestCase
{
    private const string THEMES = 'web/assets/css/themes/';

    private const string LIGHT_GRAY = 'oklch(0.21 0.004 250)';

    private const string DARK_GRAY = 'oklch(0.15 0.004 250)';

    /** @return iterable<string, array{string, string}> */
    public static function themes(): iterable
    {
        yield 'the light theme' => ['light.css', self::LIGHT_GRAY];
        yield 'the dark theme' => ['dark.css', self::DARK_GRAY];
        yield 'the dark half of the auto theme' => ['auto.css', self::DARK_GRAY];
    }

    #[Test]
    #[DataProvider('themes')]
    public function theHeaderTabsAreTheThemesNeutralGray(string $theme, string $gray): void
    {
        self::assertSame($gray, self::token($theme, '--header-tab-bg'), $theme);
    }

    /**
     * The dark themes' band lays --bg-surface over the artwork at 92% beside the tabs, so the
     * tabs' gray is well below the surface's lightness there, or the tabs blend into the band
     * over a dark picture.
     */
    #[Test]
    public function theDarkThemesGrayIsWellBelowTheBand(): void
    {
        preg_match('/oklch\(([\d.]+)(%?) /', self::token('dark.css', '--bg-surface'), $surface);
        preg_match('/oklch\(([\d.]+) /', self::DARK_GRAY, $gray);
        $surfaceLightness = (float) ($surface[1] ?? 0) / (($surface[2] ?? '') === '%' ? 100 : 1);
        self::assertGreaterThanOrEqual(0.06, $surfaceLightness - (float) ($gray[1] ?? 1));
    }

    /**
     * Each gray is at most as colored as the dark themes' deepest ground and leans the same way,
     * so it carries no hue of its own.
     */
    #[Test]
    #[DataProvider('themes')]
    public function theGrayIsAsNeutralAsTheDeepestGround(string $theme, string $gray): void
    {
        preg_match('/oklch\(([\d.]+)%? ([\d.]+) (\d+)\)/', self::token('dark.css', '--bg-deeper'), $deeper);
        preg_match('/oklch\(([\d.]+) ([\d.]+) (\d+)\)/', $gray, $parts);
        self::assertLessThanOrEqual((float) ($deeper[2] ?? 0), (float) ($parts[2] ?? 1), $theme);
        self::assertSame($deeper[3] ?? null, $parts[3] ?? null, $theme);
    }

    /** The value of the first declaration of the token in the theme file, with its whitespace collapsed. */
    private static function token(string $theme, string $name): string
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/' . self::THEMES . $theme);
        $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        if (preg_match('/(?:^|[;{\s])' . preg_quote($name, '/') . ':\s*([^;]+);/', $css, $match) !== 1) {
            self::fail($name . ' is not declared in ' . $theme);
        }

        return trim((string) preg_replace('/\s+/', ' ', $match[1]));
    }
}
