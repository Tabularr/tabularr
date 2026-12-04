<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;

/**
 * A name the manual sets apart as *Name*, which the website draws as `.ui-name`, stands out from
 * the text around it in both themes. In the dark theme its brighter color does that at weight 400,
 * but in the light theme the name's color and the text's are close, so the name is set at
 * weight 500 there and stays at 400 in the dark theme.
 */
final class SiteUiNameWeightTest extends TestCase
{
    private const string CSS = __DIR__ . '/../../../site/public/assets/site.css';

    public function testANameIsSetAtWeight500InTheLightThemeAnd400InTheDarkOne(): void
    {
        $css = file_get_contents(self::CSS);
        self::assertIsString($css);

        self::assertSame('400', self::weight($css, '.ui-name'));
        self::assertSame('500', self::weight($css, ':root[data-theme="light"] .ui-name'));
        self::assertNull(self::weight($css, ':root[data-theme="dark"] .ui-name'));
    }

    /** The font weight a rule whose whole selector is `$selector` declares, or null when none does. */
    private static function weight(string $css, string $selector): ?string
    {
        return preg_match('/^' . preg_quote($selector, '/') . ' \{[^}]*font-weight: (\d+);/m', $css, $match) === 1 ? $match[1] : null;
    }
}
