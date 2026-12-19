<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * A data table of four or more columns shares its spare width among them through
 * `data-table--share`, so no column takes every spare pixel while the others crowd at one end.
 *
 * docs/STYLE_GUIDELINES.md "Data table" states the rule. A fill column, `data-table__fill` or
 * `data-table__name`, takes all that the other columns leave unless its table shares, so every view
 * that draws one is a table of {@see SHARED} or stands in {@see KEEPS_ITS_FILL} with its reason,
 * such as a table of two or three columns, which stays at its columns' natural widths.
 */
final class TablesShareTheirSpareWidthTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    private const string VIEWS = self::ROOT . '/src/Web/Views/';

    /**
     * The views whose every data table shares its spare width.
     *
     * @var list<string>
     */
    private const array SHARED = [
        'partials/backup-list-table.php',
        'partials/events-table.php',
        'partials/logs-file-inventory.php',
        'partials/settings-database-size.php',
        'partials/settings/backups/library-list-table.php',
        'partials/settings/backups/set-aside-files.php',
        'partials/settings/backups/watch-history-table.php',
        'partials/settings/connections/table.php',
        'partials/settings/libraries/work-folders.php',
        'partials/settings/notifications/target-list.php',
        'partials/settings/schedules/schedule-list.php',
        'partials/settings/script-tasks/script-task-list.php',
        'partials/settings/status/section-storage.php',
        'partials/settings/tags/pane-app.php',
        'partials/settings/tags/pane-definitions.php',
        'partials/settings/tags/pane-review.php',
        'partials/settings/tags/pane-tags.php',
        'partials/settings/task-presets/preset-list.php',
        'partials/settings/triggers/trigger-list.php',
        'partials/trash-table.php',
    ];

    /**
     * The views that draw a table's rows but not the table, each with the view that draws the table.
     *
     * @var array<string, string>
     */
    private const array ROWS_OF = [
        'partials/logs-file-table.php' => 'partials/logs-file-inventory.php',
        'partials/settings/tags/definition-row.php' => 'partials/settings/tags/pane-definitions.php',
    ];

    /**
     * The views whose fill column still takes what the other columns leave, each with its reason.
     *
     * @var array<string, string>
     */
    private const array KEEPS_ITS_FILL = [
        'partials/library-stats-breakdown-modal.php' => 'Three columns, whose widths the head row sets.',
        'partials/settings/tags/tag-titles.php' => 'Three columns, a title and its two counts.',
        'partials/settings/backups/watch-history-accounts.php' => 'A list in a Watch History dialog, which is too narrow to have width to spare.',
        'partials/settings/backups/watch-history-preview.php' => 'A preview in a Watch History dialog, which is too narrow to have width to spare.',
        'partials/settings/libraries/master-detail.php' => 'The paths table, whose columns take set widths from the values of every library so that picking one moves no column, and which has no spare width beside its paths at any window width.',
        'partials/media-detail/folder-files.php' => 'A comparison that scrolls sideways under its name in a narrow panel, where the name takes what the figures leave.',
        'partials/set-episode-order/episodes.php' => 'The Set Episode Order in Plex dialog, whose tables follow its own review.',
        'partials/history-file-tasks.php' => 'The tasks in a History dialog, which is too narrow to have width to spare, where the task takes what its date and its status leave.',
        'partials/import-report-modal.php' => 'Two columns in a report dialog, a label and its value, where the value takes what the label leaves.',
        'partials/restore-report-modal.php' => 'Two columns in a report dialog, a label and its value, where the value takes what the label leaves.',
        'partials/mediainfo-fast-differences.php' => 'A list in a dialog, which is too narrow to have width to spare, where the field takes what its two values leave.',
        'partials/review-matches-order-changes.php' => 'The changes on an episode order card, which is too narrow to have width to spare, where the series takes what its numbers leave.',
        'partials/settings/metadata/plex-provider-libraries.php' => 'The libraries in a Plex provider dialog, which is too narrow to have width to spare, where the name takes what its counts leave.',
        'partials/settings/tasks/task-option-values.php' => 'A list in a dialog, which is too narrow to have width to spare, where the value takes what its name leaves.',
    ];

    /**
     * In a window of the Full tier the component gives each fit and number column a share of the
     * spare width and the fill column its part of the table, half for a name and 60% for a path.
     */
    #[Test]
    public function theComponentSharesTheSpareWidth(): void
    {
        $css = (string) file_get_contents(self::ROOT . '/web/assets/css/app/data-table.css');
        if (preg_match('/@media \(width >= 1200px\) \{\n(.*?)\n\}/s', $css, $fullTier) !== 1) {
            self::fail('The shared widths sit in one block of the Full tier.');
        }
        $block = $fullTier[1];

        self::assertMatchesRegularExpression(
            '/\.data-table--share :is\(\.data-table__fit, \.data-table__num\):not\(\.data-table__select, \.data-table__icon, \.data-table__actions\) \{\s+width: auto;\s+\}/',
            $block,
        );
        self::assertMatchesRegularExpression('/\.data-table--share td\.data-table__fill \{\s+width: var\(--data-table-fill-share, 50%\);\s+\}/', $block);
        self::assertMatchesRegularExpression('/\.data-table--share td\.data-table__fill\.data-table__mono \{\s+width: var\(--data-table-fill-share, 60%\);\s+\}/', $block);
        self::assertSame(3, substr_count($css, '.data-table--share'), 'No rule of the modifier stands outside the Full tier.');
    }

    /**
     * The Events table gives its event column 60%, the share of a path, so a long event shows
     * about 95 pixels more of its line at 1440 pixels while the time, the level, the area, and
     * the count keep their room at the right.
     */
    #[Test]
    public function theEventColumnTakesTheShareOfAPath(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/src/Web/Views/partials/events-table.php');
        $css = (string) file_get_contents(self::ROOT . '/web/assets/css/app/settings-events.css');

        self::assertStringContainsString('<td class="data-table__fill events-event">', $view);
        self::assertMatchesRegularExpression('/\.data-table \.events-event \{\s+--data-table-fill-share: 60%;\s+\}/', $css);
    }

    /** A view that draws a fill column draws it in a table that shares, or says why it does not. */
    #[Test]
    public function everyFillColumnSharesOrSaysWhy(): void
    {
        $unexplained = [];
        foreach ($this->views() as $view => $source) {
            if (preg_match('/class="[^"]*\bdata-table__(?:fill|name)\b/', $source) !== 1) {
                continue;
            }
            $table = self::ROWS_OF[$view] ?? $view;
            if (!in_array($table, self::SHARED, true) && !isset(self::KEEPS_ITS_FILL[$table])) {
                $unexplained[] = $view;
            }
        }

        self::assertSame([], $unexplained, 'A fill column in a table that neither shares nor says why. Add data-table--share and the view to SHARED, or the view to KEEPS_ITS_FILL with its reason.');
    }

    /** Each table of a shared view carries the modifier, and no other view does. */
    #[Test]
    public function theSharedViewsAreTheOnesThatCarryTheModifier(): void
    {
        $views = $this->views();
        $carrying = [];
        foreach ($views as $view => $source) {
            preg_match_all('/<table\b[^>]*?class="(data-table\b[^"]*)"/', $source, $matches);
            if ($matches[1] === []) {
                continue;
            }
            $sharing = array_filter($matches[1], static fn(string $class): bool => str_contains($class, 'data-table--share'));
            if ($sharing !== []) {
                $carrying[] = $view;
                self::assertCount(count($matches[1]), $sharing, $view . ' draws a table that does not share.');
            }
        }
        sort($carrying);

        self::assertSame(self::SHARED, $carrying);
        self::assertSame([], array_intersect(self::SHARED, array_keys(self::KEEPS_ITS_FILL)));
        foreach (array_merge(self::SHARED, array_keys(self::KEEPS_ITS_FILL), array_keys(self::ROWS_OF)) as $view) {
            self::assertArrayHasKey($view, $views, $view . ' is not a view.');
        }
    }

    /** @return array<string, string> Each view's source, by its path under the views folder. */
    private function views(): array
    {
        $views = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::VIEWS, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $views[ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen(self::VIEWS))), '/')] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($views);

        return $views;
    }
}
