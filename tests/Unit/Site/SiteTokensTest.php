<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;

/**
 * Holds each color token of `site.css` to its token in the app's themes.
 *
 * A change to the app's palette fails here until the site follows it. A token whose value
 * is derived from other site tokens is not checked, and a color of the site's own is named
 * in `SITE_OWN` with its reason.
 */
final class SiteTokensTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** @var array<string, string> Each dark site token and the dark.css token it carries. */
    private const array DARK = [
        '--bg'             => '--bg-main',
        '--bg-deeper'      => '--bg-deeper',
        '--surface'        => '--bg-surface',
        '--elevated'       => '--bg-elevated',
        '--border'         => '--border',
        '--text'           => '--text',
        '--emphasis'       => '--text-emphasis',
        '--muted'          => '--text-muted',
        '--accent'         => '--accent',
        '--accent-hover'   => '--accent-hover',
        // The mockups chose the plain teal for links on dark.
        '--accent-text'    => '--accent',
        '--accent-content' => '--accent-content',
        '--filled'         => '--ctl-primary-bg',
        '--filled-hover'   => '--ctl-primary-bg-hover',
        '--filled-content' => '--ctl-primary-text',
        '--gold'           => '--accent2',
        '--gold-bright'    => '--accent2',
        '--highlight'      => '--accent-highlight',
        '--danger'         => '--danger-text',
        '--neutral'        => '--neutral',
        // A caution is the app's warning, and gold is for stars.
        '--caution'        => '--warning-text',
    ];

    /**
     * Each light site token and the light.css token it carries. The site's pages sit one
     * step lighter than the app's, so a surface takes the app's next tier up.
     *
     * @var array<string, string>
     */
    private const array LIGHT = [
        '--bg-deeper'      => '--bg-main',
        '--surface'        => '--bg-elevated',
        '--elevated'       => '--bg-surface',
        '--border'         => '--border-muted',
        '--text'           => '--text',
        '--emphasis'       => '--text-emphasis',
        '--muted'          => '--text-muted',
        '--accent'         => '--accent',
        '--accent-hover'   => '--accent-hover',
        '--accent-text'    => '--accent-text',
        '--accent-content' => '--accent-content',
        '--filled-hover'   => '--ctl-primary-bg-hover',
        '--gold-bright'    => '--accent2',
        '--highlight'      => '--accent-highlight',
        '--danger'         => '--danger',
        '--neutral'        => '--neutral',
        '--caution'        => '--warning-text',
    ];

    /**
     * Colors the app has no token for: the code block, dark in both themes, the light page,
     * which is lighter than any app tier, and the light gold. The site sets text in that gold,
     * so it stays deep enough to read, while the app's light gold colors only icons.
     */
    private const array SITE_OWN = [
        'dark'  => ['--code-bg', '--code-text'],
        'light' => ['--bg', '--code-bg', '--code-text', '--gold'],
    ];

    public function testEveryDarkColorIsTheAppsDarkToken(): void
    {
        $this->assertTheme(
            'dark',
            $this->block($this->css('site/public/assets/site.css'), ':root,\s*:root\[data-theme="dark"\]'),
            $this->block($this->css('web/assets/css/themes/dark.css'), '\[data-theme="dark"\]'),
            self::DARK,
        );
    }

    public function testEveryLightColorIsTheAppsLightToken(): void
    {
        $this->assertTheme(
            'light',
            $this->block($this->css('site/public/assets/site.css'), ':root\[data-theme="light"\]'),
            $this->block($this->css('web/assets/css/themes/light.css'), ':root'),
            self::LIGHT,
        );
    }

    /**
     * The primary button is the app's filled teal with white text in both themes, as the app's
     * own primary buttons are, so the dark website shows no lighter teal with dark text.
     */
    public function testThePrimaryButtonIsTheAppsPrimaryControlInBothThemes(): void
    {
        $css  = $this->css('site/public/assets/site.css');
        $dark = $this->block($css, ':root,\s*:root\[data-theme="dark"\]');
        $themes = [
            'dark'  => [$dark, $this->block($this->css('web/assets/css/themes/dark.css'), '\[data-theme="dark"\]')],
            'light' => [array_merge($dark, $this->block($css, ':root\[data-theme="light"\]')), $this->block($this->css('web/assets/css/themes/light.css'), ':root')],
        ];

        foreach ($themes as $theme => [$site, $app]) {
            foreach (['--filled' => '--ctl-primary-bg', '--filled-hover' => '--ctl-primary-bg-hover', '--filled-content' => '--ctl-primary-text'] as $token => $appToken) {
                self::assertSame($this->resolve($app, $appToken), $this->resolve($site, $token), "In {$theme}, the site's {$token} is not the app's {$appToken}.");
            }
        }

        self::assertSame(1, preg_match('/\.btn\.primary\s*\{([^}]*)\}/', $css, $rule), 'site.css has no .btn.primary rule.');
        self::assertStringContainsString('color: var(--filled-content)', $rule[1] ?? '', 'The primary button takes its text color from --filled-content.');
    }

    public function testTheComparisonResolvesRelativeColorsAndUnits(): void
    {
        $app = ['--accent' => 'oklch(0.6 0.1 185)', '--hover' => 'oklch(from var(--accent) 0.55 0.097 h)', '--alias' => 'var(--hover)'];

        self::assertSame([0.55, 0.097, 185.0], $this->resolve($app, '--alias'));
        self::assertSame([0.165, 0.007, 250.0], $this->oklch('oklch(16.5% 0.007 250)'));
        self::assertSame([1.0, 0.0, 0.0], $this->oklch('oklch(100% 0 none)'));
    }

    /**
     * @param array<string, string> $site
     * @param array<string, string> $app
     * @param array<string, string> $map
     */
    private function assertTheme(string $theme, array $site, array $app, array $map): void
    {
        $checked  = 0;
        $problems = [];
        foreach ($site as $token => $value) {
            if (!str_starts_with($value, 'oklch(') || str_contains($value, 'var(')) {
                continue;
            }
            if (in_array($token, self::SITE_OWN[$theme], true)) {
                continue;
            }
            if (!isset($map[$token])) {
                $problems[] = "{$token} has a literal color and no app token in the {$theme} map";
                continue;
            }

            $expected = $this->resolve($app, $map[$token]);
            if ($this->oklch($value) !== $expected) {
                $problems[] = sprintf('%s is %s, and the app\'s %s is oklch(%s)', $token, $value, $map[$token], implode(' ', $expected));
            }
            $checked++;
        }

        foreach (array_keys($map) as $token) {
            if (!isset($site[$token])) {
                $problems[] = "{$token} is in the {$theme} map and not in site.css";
            }
        }

        self::assertGreaterThanOrEqual(10, $checked, "Too few {$theme} tokens compared, so this gate is checking nothing.");
        self::assertSame([], $problems, implode("\n", $problems));
    }

    /**
     * @param array<string, string> $tokens
     * @return array{0: float, 1: float, 2: float}
     */
    private function resolve(array $tokens, string $name, int $depth = 0): array
    {
        $value = $tokens[$name] ?? null;
        self::assertNotNull($value, "The app has no token {$name}.");
        self::assertLessThan(10, $depth, "{$name} refers to itself.");

        if (preg_match('/^var\((--[\w-]+)\)$/', $value, $m) === 1) {
            return $this->resolve($tokens, $m[1], $depth + 1);
        }
        if (preg_match('/^oklch\(from var\((--[\w-]+)\)\s+(\S+)\s+(\S+)\s+(\S+)\)$/', $value, $m) === 1) {
            $base  = $this->resolve($tokens, $m[1], $depth + 1);
            $parts = [];
            foreach ([2 => 'l', 3 => 'c', 4 => 'h'] as $i => $keyword) {
                self::assertDoesNotMatchRegularExpression('/calc/', $m[$i], "{$name} computes its color, which this test cannot follow.");
                $parts[] = $m[$i] === $keyword ? $base[$i - 2] : $this->number($m[$i]);
            }

            return [$parts[0], $parts[1], $parts[2]];
        }

        return $this->oklch($value);
    }

    /**
     * @return array{0: float, 1: float, 2: float}
     */
    private function oklch(string $value): array
    {
        self::assertMatchesRegularExpression('/^oklch\(\S+ \S+ \S+\)$/', $value, "{$value} is not a plain oklch() color.");
        preg_match('/^oklch\((\S+) (\S+) (\S+)\)$/', $value, $m);

        return [$this->number($m[1] ?? ''), $this->number($m[2] ?? ''), $this->number($m[3] ?? '')];
    }

    private function number(string $part): float
    {
        if ($part === 'none') {
            return 0.0;
        }
        $number = str_ends_with($part, '%') ? (float) substr($part, 0, -1) / 100 : (float) $part;

        return round($number, 6);
    }

    private function css(string $file): string
    {
        $css = file_get_contents(self::ROOT . '/' . $file);
        self::assertIsString($css, "{$file} has moved.");

        return (string) preg_replace('~/\*.*?\*/~s', '', $css);
    }

    /**
     * The custom properties of the first rule whose selector matches, the last value of each.
     *
     * @return array<string, string>
     */
    private function block(string $css, string $selector): array
    {
        self::assertSame(1, preg_match('~(?:^|\})\s*' . $selector . '\s*\{([^}]*)\}~', $css, $m), "No rule for {$selector}.");

        preg_match_all('/(--[\w-]+)\s*:\s*([^;]+);/', $m[1], $declarations, PREG_SET_ORDER);
        $tokens = [];
        foreach ($declarations as $declaration) {
            $tokens[$declaration[1]] = trim((string) preg_replace('/\s+/', ' ', $declaration[2]));
        }

        return $tokens;
    }
}
