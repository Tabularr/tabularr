<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The app draws its text in the two IBM Plex faces it serves, and nothing names a third.
 *
 * fonts.css declares IBM Plex Sans and IBM Plex Mono from files under
 * web/assets/fonts/ibm-plex, and tokens.css names them in --font-ui and --font-mono. Every
 * other stylesheet sets a family through one of the two tokens or inherits one, so a face
 * that differs per machine cannot creep back. The exceptions are Font Awesome's icon face
 * and the subtitle convert preview, which draws a subtitle in that subtitle's own font.
 *
 * Every weight a stylesheet asks for is one a face provides. The browser would otherwise
 * draw the nearest weight, since the shells set `font-synthesis: none`, and the text would
 * look lighter or heavier than its rule says.
 */
final class BundledFontsTest extends TestCase
{
    private const string FONTS_CSS = '/web/assets/css/app/fonts.css';

    private const string FONT_DIR = '/web/assets/fonts/ibm-plex';

    /** The families a declaration may name besides the two tokens, keyed by file. */
    private const array FAMILY_EXCEPTIONS = [
        'row-status.css' => ['"Font Awesome 6 Free", sans-serif'],
        'posters-view.css' => ['"Font Awesome 6 Free", sans-serif'],
        'subtitle-step-convert.css' => ['Arial, sans-serif', 'var(--cv-font, Arial), sans-serif'],
    ];

    /** Plex Mono's static files: the upright weights, and the one italic. */
    private const array MONO_WEIGHTS = ['normal' => ['400', '500', '600', '700'], 'italic' => ['400']];

    public function testEveryFaceNamesAWoff2FileThatExists(): void
    {
        $faces = self::faces();
        self::assertCount(37, $faces, 'fonts.css declares twelve Plex Sans subsets and twenty-five Plex Mono subsets.');

        foreach ($faces as $face) {
            $path = self::projectRoot() . '/web/assets/css/app/' . $face['src'];
            self::assertFileExists($path, $face['src'] . ' is declared but not bundled.');
            self::assertStringStartsWith('wOF2', (string) file_get_contents($path, length: 4), $face['src'] . ' is not a woff2 file.');
        }
    }

    public function testEveryBundledFileIsDeclared(): void
    {
        $declared = array_map(static fn(array $face): string => basename($face['src']), self::faces());
        $bundled = array_map('basename', glob(self::projectRoot() . self::FONT_DIR . '/*.woff2') ?: []);
        sort($declared);
        sort($bundled);

        self::assertSame($bundled, $declared, 'A font file under ' . self::FONT_DIR . ' is not declared in fonts.css, or one is declared twice.');
        self::assertFileExists(self::projectRoot() . self::FONT_DIR . '/LICENSE.txt', 'The SIL Open Font License ships with the faces.');
    }

    public function testFontsCssDeclaresOnlyTheTwoPlexFamilies(): void
    {
        $families = array_values(array_unique(array_column(self::faces(), 'family')));
        sort($families);

        self::assertSame(['"IBM Plex Mono"', '"IBM Plex Sans"'], $families);
    }

    public function testTheLayoutPreloadsTheLatinFaceOfPlexSansUnderTheUrlFontsCssUses(): void
    {
        $layout = (string) file_get_contents(self::projectRoot() . '/src/Web/Views/layout.php');
        if (preg_match('~<link rel="preload" as="font" type="font/woff2" href="(/assets/fonts/[^"]+)" crossorigin>~', $layout, $match) !== 1) {
            self::fail('layout.php preloads no font.');
        }

        $latin = array_values(array_filter(
            self::faces(),
            static fn(array $face): bool => $face['family'] === '"IBM Plex Sans"' && $face['style'] === 'normal' && str_contains($face['range'], 'U+0020-007E'),
        ));
        self::assertCount(1, $latin);
        self::assertSame($match[1], self::resolve('/assets/css/app/', $latin[0]['src']));
    }

    public function testOnlyTheTokensNameAFaceAndBothNamePlexFirst(): void
    {
        $tokens = (string) file_get_contents(self::projectRoot() . '/web/assets/css/app/tokens.css');
        self::assertSame(1, preg_match('/--font-ui:\s*"IBM Plex Sans",/', $tokens));
        self::assertSame(1, preg_match('/--font-mono:\s*"IBM Plex Mono",/', $tokens));

        $definitions = [];
        foreach (self::stylesheets() as $name => $css) {
            if (preg_match_all('/(--font-[a-z-]+)\s*:/', $css, $matches) > 0) {
                foreach ($matches[1] as $token) {
                    $definitions[] = $name . ' ' . $token;
                }
            }
        }
        self::assertSame(['tokens.css --font-ui', 'tokens.css --font-mono'], $definitions);
    }

    public function testEveryFamilyIsATokenOrInherited(): void
    {
        $offenders = [];
        foreach (self::stylesheets() as $name => $css) {
            foreach (self::familyOffenders($name, $css) as $offender) {
                $offenders[] = $name . ': ' . $offender;
            }
        }

        self::assertSame([], $offenders, 'Set a family through var(--font-ui) or var(--font-mono), or inherit it.');
    }

    /** The scanner reports a planted family and passes the spellings the stylesheets use. */
    #[DataProvider('familySpellings')]
    public function testTheFamilyScannerDetectsAThirdFace(string $file, string $css, bool $expected): void
    {
        self::assertSame($expected, self::familyOffenders($file, $css) !== []);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function familySpellings(): iterable
    {
        yield 'the interface token' => ['a.css', '.a { font-family: var(--font-ui); }', false];
        yield 'the mono token' => ['a.css', '.a { font-family: var(--font-mono); }', false];
        yield 'inherited' => ['a.css', '.a { font-family: inherit; }', false];
        yield 'a shorthand with a token' => ['a.css', '.a { font: 600 var(--text-micro) var(--font-mono); }', false];
        yield 'an inherited shorthand' => ['a.css', '.a { font: inherit; }', false];
        yield 'a commented face' => ['a.css', '/* font-family: Consolas; */ .a { color: red; }', false];
        yield 'an allowlisted face' => ['row-status.css', '.a { font-family: "Font Awesome 6 Free", sans-serif; }', false];
        yield 'a named face' => ['a.css', '.a { font-family: Consolas, monospace; }', true];
        yield 'a token with a fallback' => ['a.css', '.a { font-family: var(--font-mono, monospace); }', true];
        yield 'a generic family' => ['a.css', '.a { font-family: monospace; }', true];
        yield 'a shorthand with a face' => ['a.css', '.a { font: 12px "Segoe UI"; }', true];
        yield 'an exception in another file' => ['a.css', '.a { font-family: Arial, sans-serif; }', true];
    }

    public function testEveryWeightIsAWeightAFaceProvides(): void
    {
        $offenders = [];
        foreach (self::stylesheets() as $name => $css) {
            foreach (self::rules($css) as $body) {
                $weight = self::property($body, 'font-weight');
                if ($weight === null || in_array($weight, ['inherit', 'normal', 'bold'], true)) {
                    continue;
                }
                if (isset(self::FAMILY_EXCEPTIONS[$name]) && self::property($body, 'font-family') !== null) {
                    continue;
                }
                if (!ctype_digit($weight) || (int) $weight < 100 || (int) $weight > 700) {
                    $offenders[] = $name . ': ' . $weight . ' is outside Plex Sans, which draws 100 to 700';
                }

                $isMono = str_contains((string) self::property($body, 'font-family'), '--font-mono');
                $style = self::property($body, 'font-style') === 'italic' ? 'italic' : 'normal';
                if ($isMono && !in_array($weight, self::MONO_WEIGHTS[$style], true)) {
                    $offenders[] = $name . ': ' . $weight . ' ' . $style . ' is not a Plex Mono file';
                }
            }
        }

        self::assertSame([], $offenders);
    }

    public function testEveryMonoWeightTheTestAllowsIsBundled(): void
    {
        $bundled = [];
        foreach (self::faces() as $face) {
            if ($face['family'] === '"IBM Plex Mono"') {
                $bundled[$face['style']][] = $face['weight'];
            }
        }
        $bundled = array_map(static fn(array $weights): array => array_values(array_unique($weights)), $bundled);

        self::assertSame(self::MONO_WEIGHTS, $bundled);
    }

    /** @return list<string> the declarations in `$css` that name a face other than the two tokens */
    private static function familyOffenders(string $file, string $css): array
    {
        $allowed = ['var(--font-ui)', 'var(--font-mono)', 'inherit', ...(self::FAMILY_EXCEPTIONS[$file] ?? [])];
        $offenders = [];
        preg_match_all('/(?<![\w-])font(-family)?\s*:\s*([^;}]+)/', self::withoutComments($css), $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $value = trim($match[2]);
            if ($match[1] === '' && $value !== 'inherit') {
                // The family is the last part of the `font` shorthand.
                $value = preg_match('/(var\(--font-[a-z]+\))$/', $value, $family) === 1 ? $family[1] : $value;
            }
            if (!in_array($value, $allowed, true)) {
                $offenders[] = $match[0];
            }
        }

        return $offenders;
    }

    /** @return list<array{family: string, style: string, weight: string, src: string, range: string}> */
    private static function faces(): array
    {
        $css = self::withoutComments((string) file_get_contents(self::projectRoot() . self::FONTS_CSS));
        $faces = [];
        preg_match_all('/@font-face\s*\{([^}]*)\}/', $css, $blocks);
        foreach ($blocks[1] as $body) {
            preg_match('/url\("([^"]+)"\)/', $body, $src);
            $faces[] = [
                'family' => (string) self::property($body, 'font-family'),
                'style' => (string) self::property($body, 'font-style'),
                'weight' => (string) self::property($body, 'font-weight'),
                'src' => $src[1] ?? '',
                'range' => (string) self::property($body, 'unicode-range'),
            ];
        }

        return $faces;
    }

    /** @return array<string, string> every app and theme stylesheet but fonts.css, by file name */
    private static function stylesheets(): array
    {
        $root = self::projectRoot() . '/web/assets/css';
        $sheets = [];
        foreach ([...(glob($root . '/app/*.css') ?: []), ...(glob($root . '/themes/*.css') ?: [])] as $path) {
            if (basename($path) !== 'fonts.css') {
                $sheets[basename($path)] = self::withoutComments((string) file_get_contents($path));
            }
        }
        self::assertGreaterThan(100, count($sheets), 'The guard must read the live stylesheets.');

        return $sheets;
    }

    /** @return list<string> the body of every rule that holds no nested rule */
    private static function rules(string $css): array
    {
        preg_match_all('/\{([^{}]*)\}/', $css, $matches);

        return $matches[1];
    }

    private static function property(string $body, string $name): ?string
    {
        return preg_match('/(?<![\w-])' . preg_quote($name, '/') . '\s*:\s*([^;]+)/', $body, $match) === 1 ? trim($match[1]) : null;
    }

    private static function withoutComments(string $css): string
    {
        return (string) preg_replace('~/\*.*?\*/~s', '', $css);
    }

    /** Resolves `$relative` against the directory `$base` the way a browser resolves a URL. */
    private static function resolve(string $base, string $relative): string
    {
        if (str_starts_with($relative, '/')) {
            return $relative;
        }
        $parts = explode('/', rtrim($base, '/'));
        foreach (explode('/', $relative) as $segment) {
            if ($segment === '..') {
                array_pop($parts);
            } elseif ($segment !== '.') {
                $parts[] = $segment;
            }
        }

        return implode('/', $parts);
    }

    private static function projectRoot(): string
    {
        return dirname(__DIR__, 4);
    }
}
