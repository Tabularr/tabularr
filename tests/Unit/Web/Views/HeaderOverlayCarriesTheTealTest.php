<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The shade over the title header and the library header is a dark slate in every theme, and
 * the teal shows on it twice: as a glow from the top left corner and as a wash along the whole
 * top edge of the band that fades to nothing at 70% of the band's height. The poster sits on
 * the corner and hides the glow's strongest part, which is why the wash along the top edge
 * carries the teal across the rest of the band.
 *
 * The light theme draws the same shape five points stronger, because the page around the
 * header is light and the teal stands out less there. Its own teal is darker and grayer and
 * barely shows on the dark band, so its glow takes the dark theme's teal through
 * `--header-glow`, and the sheet under a tab keeps the light theme's own teal.
 */
final class HeaderOverlayCarriesTheTealTest extends TestCase
{
    private const string THEMES = 'web/assets/css/themes/';

    private const string DARK_SLATE = 'linear-gradient(90deg, color-mix(in oklab, var(--bg-surface) 92%, transparent) 0%, color-mix(in oklab, var(--bg-surface) 80%, transparent) 50%, color-mix(in oklab, var(--bg-surface) 35%, transparent) 100%)';

    /** @return iterable<string, array{string}> */
    public static function darkThemes(): iterable
    {
        yield 'the dark theme' => ['dark.css'];
        yield 'the dark half of the auto theme' => ['auto.css'];
    }

    #[DataProvider('darkThemes')]
    public function testTheDarkHeaderGlowsFromTheCornerAndTheTopEdgeOverTheSlate(string $theme): void
    {
        self::assertSame([
            'radial-gradient(70% 120% at 0% 0%, color-mix(in oklab, var(--accent) 35%, transparent), transparent 70%)',
            'linear-gradient(180deg, color-mix(in oklab, var(--accent) 28%, transparent) 0, transparent 70%) top / 100% var(--media-panel-band, 122px) no-repeat',
            self::DARK_SLATE,
        ], self::layers(self::token($theme, '--header-overlay')), $theme);
    }

    public function testTheLightHeaderGlowsFivePointsStrongerWithTheDarkThemesTeal(): void
    {
        self::assertSame([
            'radial-gradient(70% 120% at 0% 0%, color-mix(in oklab, var(--header-glow) 40%, transparent), transparent 70%)',
            'linear-gradient(180deg, color-mix(in oklab, var(--header-glow) 33%, transparent) 0, transparent 70%) top / 100% var(--media-panel-band, 122px) no-repeat',
            'linear-gradient(90deg, color-mix(in oklab, var(--header-band-ground) 92%, transparent) 0%, color-mix(in oklab, var(--header-band-ground) 80%, transparent) 50%, color-mix(in oklab, var(--header-band-ground) 35%, transparent) 100%) top / 100% 122px no-repeat',
            'linear-gradient(90deg, color-mix(in oklab, var(--accent) 92%, transparent) 0%, color-mix(in oklab, var(--accent) 80%, transparent) 50%, color-mix(in oklab, var(--bg-surface) 35%, transparent) 100%) bottom / 100% calc(100% - 122px) no-repeat',
        ], self::layers(self::token('light.css', '--header-overlay')));
    }

    public function testTheLightThemesHeaderGlowIsTheDarkThemesTeal(): void
    {
        self::assertSame(self::token('dark.css', '--accent'), self::token('light.css', '--header-glow'));
        self::assertNotSame(self::token('dark.css', '--accent'), self::token('light.css', '--accent'), 'the light theme keeps its own teal everywhere else');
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

    /**
     * The background layers of a value, split at the commas that stand outside every parenthesis.
     *
     * @return list<string>
     */
    private static function layers(string $value): array
    {
        $layers = [];
        $depth = 0;
        $current = '';
        foreach (str_split($value) as $character) {
            $depth += match ($character) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };
            if ($character === ',' && $depth === 0) {
                $layers[] = trim($current);
                $current = '';
                continue;
            }
            $current .= $character;
        }
        $layers[] = trim($current);

        return $layers;
    }
}
