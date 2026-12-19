<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * The rows on the Run Task dialog's Recently Used tray take the tray's own accent wash, so the tray
 * and its rows read as one panel in both themes.
 *
 * The tray is the accent at 5% over the dialog, and a row is an opaque card, so a row reads as part
 * of the tray only when its own ground carries the same 5% over the card. The pointer's --bg-hover,
 * the accent at 8%, still lays over that ground, so a hovered row stays a step stronger than the
 * others, and a disabled row keeps the wash and the tray's edge under the pointer, as it keeps
 * everything else, so only its fading says it is disabled.
 */
final class RecentlyUsedRowsTakeTheTrayWashTest extends TestCase
{
    private const string TOKENS = 'web/assets/css/app/tokens.css';
    private const string PICKER = 'web/assets/css/app/task-picker.css';
    private const array THEMES = ['web/assets/css/themes/light.css', 'web/assets/css/themes/dark.css', 'web/assets/css/themes/auto.css'];

    public function testTheRowsGroundIsTheTraysWashOverTheCardInEveryTheme(): void
    {
        $tokens = $this->read(self::TOKENS);
        self::assertStringContainsString('--task-picker-recent-bg: color-mix(in oklab, var(--accent) 5%, var(--bg-surface));', $tokens, 'A Recently Used row no longer takes the tray\'s 5% accent wash over its card.');
        self::assertStringContainsString('--task-picker-recent-border: var(--accent-border-muted);', $tokens, 'A Recently Used row no longer takes the tray\'s own accent edge.');
        self::assertStringContainsString('--accent-bg-muted: color-mix(in oklab, var(--accent) 5%, transparent);', $tokens, 'The tray\'s wash is no longer the 5% the rows match.');
        self::assertStringContainsString('--bg-hover: color-mix(in oklab, var(--accent) 8%, transparent);', $tokens, 'The hover wash a row lays over its ground is no longer the 8% that keeps it a step stronger.');

        foreach (self::THEMES as $theme) {
            self::assertStringNotContainsString('--task-picker-recent-', $this->read($theme), "{$theme} gives the Recently Used rows a ground of its own, so the two themes no longer match.");
        }
    }

    public function testAHoveredRowLaysTheHoverWashOverItsGround(): void
    {
        $picker = $this->read(self::PICKER);
        $recent = $this->rule($picker, '.task-picker-category--recent .task-picker-tile');
        self::assertStringContainsString('background-color: var(--task-picker-recent-bg);', $recent);
        self::assertStringContainsString('border-color: var(--task-picker-recent-border);', $recent);
        self::assertStringContainsString('background-image: linear-gradient(var(--bg-hover), var(--bg-hover));', $this->rule($picker, '.task-picker-tile:hover'), 'Hover no longer lays its wash over the row\'s own ground.');
    }

    public function testADisabledRowKeepsItsGroundAndEdgeUnderThePointer(): void
    {
        $picker = $this->read(self::PICKER);
        $disabled = $this->rule($picker, '.task-picker-tile.is-disabled:hover');
        self::assertStringNotContainsString('background:', $disabled, 'A disabled row under the pointer resets its ground, so a Recently Used row loses the tray\'s wash.');
        self::assertStringContainsString('background-image: none;', $disabled, 'A disabled row under the pointer takes the hover wash.');
        self::assertStringContainsString('border-color: var(--task-picker-recent-border);', $this->rule($picker, '.task-picker-category--recent .task-picker-tile.is-disabled:hover'), 'A disabled Recently Used row under the pointer loses the tray\'s edge.');
    }

    /** The declarations of the rule whose selector is exactly `$selector`. */
    private function rule(string $css, string $selector): string
    {
        $found = preg_match('/(?:^|\})\s*' . preg_quote($selector, '/') . '\s*\{([^}]*)\}/m', (string) preg_replace('#/\*.*?\*/#s', '', $css), $match);
        self::assertSame(1, $found, "No rule for {$selector}.");

        return $match[1];
    }

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 4) . '/' . $relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
