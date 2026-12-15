<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * The tag chips in the lists of the Title Tags page sit on a fainter fill than a chip anywhere
 * else in the light theme, so a column of them reads as tags rather than as buttons, and the
 * dark theme keeps the fill every chip has.
 */
final class TitleTagsPageChipFillTest extends TestCase
{
    private const string CSS = __DIR__ . '/../../../../web/assets/css';

    /** The page's lists hand the chip its quiet fill through the chip's own input. */
    public function testTheListsOfThePageGiveTheChipTheQuietFill(): void
    {
        $page = (string) file_get_contents(self::CSS . '/app/settings-title-tags-page.css');
        $chip = (string) file_get_contents(self::CSS . '/app/tag-chip.css');

        self::assertMatchesRegularExpression('/\.ttag-list \{\s*--title-tag-chip-ground: var\(--title-tag-quiet-fill\);\s*\}/', $page);
        self::assertStringContainsString('background: var(--title-tag-chip-ground, var(--title-tag-neutral-fill));', $chip);
        self::assertStringContainsString('background: var(--title-tag-drawn-fill, var(--title-tag-chip-ground, var(--title-tag-neutral-fill)));', $chip);
    }

    /** The quiet fill is fainter than the neutral fill in light, and the same in both dark themes. */
    public function testTheQuietFillIsFainterOnlyInTheLightTheme(): void
    {
        $light = (string) file_get_contents(self::CSS . '/themes/light.css');
        self::assertLessThan($this->share($light, 'neutral'), $this->share($light, 'quiet'));
        self::assertGreaterThan(0, $this->share($light, 'quiet'), 'a chip with no fill at all no longer reads as a tag');

        foreach (['dark.css', 'auto.css'] as $theme) {
            self::assertStringContainsString('--title-tag-quiet-fill: var(--title-tag-neutral-fill);', (string) file_get_contents(self::CSS . '/themes/' . $theme), $theme);
        }
    }

    /** The share of the text color a theme mixes into the named chip fill, in percent. */
    private function share(string $css, string $fill): int
    {
        self::assertSame(1, preg_match('/--title-tag-' . $fill . '-fill: color-mix\(in oklch, var\(--text-emphasis\) (\d+)%, var\(--bg-elevated\)\);/', $css, $match), $fill);

        return (int) ($match[1] ?? 0);
    }
}
