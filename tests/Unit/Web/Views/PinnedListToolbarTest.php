<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * A list toolbar stays pinned under the top bar while its page scrolls a long list, on Metadata
 * Matches, New Subtitles, and Staged Files, and under the bar that holds Save on the Events, Logs,
 * and Trash pages of Settings, where the list's column headings stay pinned under the toolbar too.
 * The Task Dashboard's history scrolls in a box of its own, so its page never moves, and a dialog
 * scrolls inside itself and pins nothing.
 */
final class PinnedListToolbarTest extends TestCase
{
    private const array PINNED = [
        'src/Web/Views/partials/new-subtitles-content.php',
        'src/Web/Views/partials/review-matches-compare.php',
        'src/Web/Views/partials/review-matches-content.php',
        'src/Web/Views/partials/settings/events/section-history.php',
        'src/Web/Views/partials/settings/logs/section-log-files.php',
        'src/Web/Views/partials/settings/trash/section-trashed-files.php',
        'src/Web/Views/partials/staged-files-content.php',
    ];

    /** The tables under the pinned toolbars of Settings, whose column headings stay pinned under them. */
    private const array PINNED_HEADINGS = [
        'src/Web/Views/partials/events-table.php',
        'src/Web/Views/partials/logs-file-inventory.php',
        'src/Web/Views/partials/trash-table.php',
    ];

    public function testOnlyThePagesThatScrollALongListPinTheirToolbar(): void
    {
        $root = dirname(__DIR__, 4);
        $pinned = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src/Web/Views', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), 'list-toolbar--pinned')) {
                $pinned[] = 'src/Web/Views/' . str_replace('\\', '/', substr($file->getPathname(), strlen($root . '/src/Web/Views/')));
            }
        }
        sort($pinned);

        self::assertSame(self::PINNED, $pinned);
    }

    public function testAPinnedToolbarSticksToTheTopOfTheScrollingPageOverWhatPassesUnderIt(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/list-toolbar.css');

        self::assertMatchesRegularExpression('/\.list-toolbar--pinned \{[^}]*position: sticky;[^}]*top: var\(--list-toolbar-pinned-top, 0\);[^}]*z-index: var\(--z-content-header\);[^}]*background: var\(--bg-main\);/s', $css);
    }

    public function testTheTablesUnderThePinnedToolbarsOfSettingsKeepTheirHeadingsPinned(): void
    {
        foreach (self::PINNED_HEADINGS as $view) {
            self::assertMatchesRegularExpression('/<table[^>]*class="[^"]*data-table--sticky/', (string) file_get_contents(dirname(__DIR__, 4) . '/' . $view), $view);
        }
    }

    /**
     * In Settings a pinned toolbar sticks under the bar that holds Save, and the headings of its
     * table under the toolbar, at the heights the rail script measures, and a flush card that holds
     * a pinned toolbar clips without becoming a box that scrolls, which would hold the toolbar still.
     */
    public function testInSettingsThePinnedRowsStackUnderTheBarThatHoldsSave(): void
    {
        $root = dirname(__DIR__, 4);
        $shell = (string) file_get_contents($root . '/web/assets/css/app/settings-shell.css');
        $card = (string) file_get_contents($root . '/web/assets/css/app/card.css');
        $rail = (string) file_get_contents($root . '/web/assets/js/app/settings-rail.js');

        self::assertStringContainsString('--list-toolbar-pinned-top: var(--settings-header-clearance);', $shell);
        self::assertStringContainsString('--sticky-top: calc(var(--settings-header-clearance) + var(--pinned-toolbar-height, 0px));', $shell);
        self::assertMatchesRegularExpression('/\.card--clip \{\s*overflow: clip;/', $card);
        self::assertStringContainsString('--pinned-toolbar-height', $rail);
        foreach (self::PINNED as $view) {
            $markup = (string) file_get_contents($root . '/' . $view);
            if (str_contains($view, '/settings/')) {
                self::assertStringContainsString('class="card card--flush card--clip"', $markup, $view . ' holds its pinned toolbar in a card that clips.');
            }
        }
    }

    /**
     * The bar that holds Save stands over the pinned rows of its page. A pinned row rides up with
     * the end of its card as the card leaves the screen, and the Logs page's toolbar, drawn after
     * the bar at the same rank, covered the page's title and Save while it passed under them.
     */
    public function testTheBarThatHoldsSaveStandsOverThePinnedRowsThatLeaveUnderIt(): void
    {
        $root = dirname(__DIR__, 4);
        $tokens = (string) file_get_contents($root . '/web/assets/css/app/tokens.css');
        $settings = (string) file_get_contents($root . '/web/assets/css/app/settings.css');

        self::assertSame(1, preg_match('/--z-content-header: (\d+);/', $tokens, $row));
        self::assertSame(1, preg_match('/--z-settings-action-bar: (\d+);/', $tokens, $bar), 'tokens.css ranks the bar that holds Save.');
        self::assertGreaterThan((int) $row[1], (int) $bar[1]);
        self::assertSame(1, preg_match('/--z-topbar: (\d+);/', $tokens, $topbar));
        self::assertLessThan((int) $topbar[1], (int) $bar[1], 'The top bar and its menus still stand over it.');
        self::assertMatchesRegularExpression('/\.settings-page \.settings-action-bar \{[^}]*position: sticky;[^}]*z-index: var\(--z-settings-action-bar\);/s', $settings);
    }

    /**
     * The selection bar of the Title Tags page sticks under the bar of Settings at the pinned
     * toolbars' top, so its actions stay in reach down a long list. It stands before the table's
     * wrapper, whose sideways scroll would hold a sticky row still, in a card that clips.
     */
    public function testTheTitleTagsSelectionBarSticksUnderTheBarOfSettings(): void
    {
        $root = dirname(__DIR__, 4);
        foreach (['pane-tags.php', 'pane-app.php'] as $pane) {
            $markup = (string) file_get_contents($root . '/src/Web/Views/partials/settings/tags/' . $pane);
            $bar = strpos($markup, "require __DIR__ . '/_selection-bar.php'");
            $wrap = strpos($markup, '<div class="ttag-table-wrap"');
            self::assertNotFalse($bar, $pane);
            self::assertNotFalse($wrap, $pane);
            self::assertLessThan($wrap, $bar, $pane . ' draws the selection bar before the table wrapper, outside its sideways scroll.');
        }
        $page = (string) file_get_contents($root . '/src/Web/Views/pages/settings/tags.php');
        self::assertStringContainsString('<div class="card card--flush card--clip ttag-browser">', $page);

        $css = (string) file_get_contents($root . '/web/assets/css/app/settings-title-tags-page.css');
        self::assertMatchesRegularExpression('/\n\.ttag-bulk \{[^}]*position: sticky;[^}]*top: var\(--list-toolbar-pinned-top, 0\);[^}]*z-index: var\(--z-content-header\);[^}]*background: var\(--bg-elevated\);/s', $css);
        // A narrow window places the bar over the search row by its bottom, which the pinned top would override.
        self::assertMatchesRegularExpression('/\.ttag-pane\.is-selecting \.ttag-bulk \{[^}]*position: absolute;[^}]*top: auto;[^}]*bottom: calc\(100% \+ var\(--space-5\)\);/s', $css);
    }
}
