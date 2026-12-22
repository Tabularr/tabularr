<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Every list on a settings page has the row height of `data-table--lg`, and a list whose rows hold
 * one line the shorter height of `data-table--one-line`.
 *
 * docs/STYLE_GUIDELINES.md "Data table" states the rule. A table of a settings page is a
 * `data-table--lg` or stands in {@see EXEMPT} with its reason. A view of {@see LONG_LOGS} draws a
 * `data-table--log` instead, and no settings stylesheet sets
 * the height or the vertical padding of a row, a cell, or what a cell holds.
 */
final class SettingsListRowHeightTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    private const string VIEWS = self::ROOT . '/src/Web/Views/';

    private const string STYLES = self::ROOT . '/web/assets/css/app/';

    /**
     * The tables a settings page shows that keep another height, by view.
     *
     * @var array<string, string>
     */
    private const array EXEMPT = [
        'partials/events-table.php' => 'A long log.',
        'partials/import-report-modal.php' => 'A report in a dialog, which is read once.',
        'partials/logs-file-inventory.php' => 'A long log.',
        'partials/mediainfo-fast-differences.php' => 'A reference folded under a setting.',
        'partials/restore-report-modal.php' => 'A report in a dialog, which is read once.',
        'partials/settings/backups/watch-history-accounts.php' => 'A list in a dialog, which shows few rows at a time.',
        'partials/settings/backups/watch-history-lines.php' => 'A preview in a dialog, which shows few rows at a time.',
        'partials/settings/backups/watch-history-preview.php' => 'A list in a dialog, which shows few rows at a time.',
        'partials/settings/metadata/plex-provider-libraries.php' => 'A list in a dialog, which shows few rows at a time.',
        'partials/settings/general/section-appearance.php' => 'A reference folded under a setting.',
        'partials/settings/libraries/title-folder-exceptions-list.php' => 'A list in a dialog, which shows few rows at a time.',
        'partials/settings/notifications/deliveries.php' => 'A log in a dialog, which shows few rows at a time.',
        'partials/settings/tags/sync-preview.php' => 'A preview in a dialog, which shows few rows at a time.',
        'partials/settings/tags/tag-titles.php' => 'A list in a dialog, which shows few rows at a time.',
        'partials/settings/task-presets/import-preview.php' => 'The facts of one preset in a dialog, where a row is a fact.',
        'partials/settings/tasks/task-option-values.php' => 'A reference folded under a setting.',
        'partials/settings/triggers/activity.php' => 'A log in a dialog, which shows few rows at a time.',
    ];

    /**
     * The settings lists whose rows hold one line, which are `data-table--one-line` and shorter
     * than a list of two lines. No other settings view draws one.
     */
    private const array ONE_LINE = [
        'partials/backup-list-table.php',
        'partials/extension-groups-settings.php',
        'partials/settings-database-size.php',
        'partials/settings/libraries/master-detail.php',
        'partials/settings/libraries/work-folders.php',
        'partials/settings/schedules/schedule-list.php',
        'partials/settings/status/section-storage.php',
    ];

    /** The exempt views whose table is a `data-table--log`. No other view draws one. */
    private const array LONG_LOGS = ['partials/events-table.php', 'partials/logs-file-inventory.php'];

    /** The partials outside the settings folders that only a settings page shows. */
    private const array SHARED_PARTIALS = [
        'partials/backup-list-table.php',
        'partials/events-table.php',
        'partials/extension-groups-edit-row.php',
        'partials/extension-groups-settings.php',
        'partials/import-report-modal.php',
        'partials/logs-file-inventory.php',
        'partials/logs-file-table.php',
        'partials/mediainfo-fast-differences.php',
        'partials/restore-report-modal.php',
        'partials/settings-database-size.php',
        'partials/opening-rules-settings.php',
        'partials/trash-table.php',
    ];

    /** The views outside the settings pages that draw a data table. */
    private const array OTHER_VIEWS = [
        'pages/developer/matcher-calibration.php',
        'partials/_subtitle-step-files.php',
        'partials/_subtitle-step-name.php',
        'partials/_subtitle-step-speech.php',
        'partials/_subtitle-step-sync.php',
        'partials/_subtitle-step-upload.php',
        'partials/episode-compare-body.php',
        'partials/history-file-tasks.php',
        'partials/history-folder-chart.php',
        'partials/library-stats-breakdown-modal.php',
        'partials/media-detail/comparison.php',
        'partials/media-detail/folder-files.php',
        'partials/media-detail/sheet.php',
        'partials/media-detail/totals.php',
        'partials/media-table/style-builder-modal.php',
        'partials/mem-widget-panel.php',
        'partials/review-matches-area-head.php',
        'partials/review-matches-compare.php',
        'partials/review-matches-order-changes.php',
        'partials/review-matches-wrong.php',
        'partials/server-shows-wrong-modal.php',
        'partials/set-episode-order/episodes.php',
        'partials/set-episode-order/several.php',
        'partials/subtitle-preview.php',
        'partials/task-monitor-stages.php',
    ];

    /**
     * The rows of a settings list that is a grid rather than a table: Metadata Priority, the
     * Status page's health, and Settings, Desktop's Default Apps and Your Apps.
     */
    private const array GRID_ROWS = ['metadata-priority-row', 'metadata-priority-field-summary', 'status-health-row', 'default-apps-row', 'default-apps-app'];

    /**
     * The grid rows that take twice a list row's padding above and below, by selector, with the
     * reason. A row of these holds a sentence or two a person reads in full rather than a name over
     * a note, so it keeps the one height as its floor and gets room around its lines.
     *
     * @var array<string, string>
     */
    private const array ROOMY_ROWS = [
        '.status-health-row' => 'The Health list of the Status page, whose reminders and alerts are read in full.',
    ];

    /** The padding a row of {@see ROOMY_ROWS} takes, twice a list row's above and below. */
    private const string ROOMY_PADDING = 'calc(var(--list-row-padding) * 2) 0';

    /** The boxes that hold those rows, and what stands in a row. */
    private const array GRID_PARTS = [
        'metadata-priority-list', 'metadata-priority-fields', 'metadata-priority-text', 'metadata-priority-name',
        'metadata-priority-desc', 'metadata-priority-move', 'metadata-priority-field-text', 'metadata-priority-field-order',
        'status-health-list', 'status-health-text', 'status-health-title', 'status-health-message',
        'default-apps-rows', 'default-apps-files', 'default-apps-line', 'default-apps-nothing', 'default-apps-apps',
        'default-apps-app-text', 'default-apps-app-program', 'default-apps-app-actions',
    ];

    /** The stylesheets of a settings list outside the `settings*.css` ones, which this test reads too. */
    private const array LIST_STYLES = ['default-apps.css'];

    /** The scripts that draw a settings list's rows, whose markup counts as a view's. */
    private const array LIST_SCRIPTS = ['web/assets/js/app/your-apps.js'];

    private const string HEIGHT_PROPERTY = '/^(?:(?:min-|max-)?(?:height|block-size)|padding(?:-block(?:-start|-end)?|-top|-bottom)?)$/';

    private const string MARGIN_PROPERTY = '/^margin(?:-block(?:-start|-end)?|-top|-bottom)?$/';

    /** The most a mark in a cell measures, and the most space a line of a cell keeps from the next. */
    private const int LARGEST_MARK = 32;
    private const int LARGEST_GAP = 8;

    /** What each `--space-N` measures, from tokens.css. */
    private const array SPACES = [1 => 2, 4, 6, 8, 10, 12, 14, 16, 20, 24, 28, 32, 40, 48];

    /** A table with group rows is `data-table--grouped`, so its head and its group strips alternate. */
    #[Test]
    public function aTableWithGroupRowsAlternates(): void
    {
        // Each view that draws group rows, with the view that draws the table around them.
        $grouped = [
            'partials/logs-file-table.php' => 'partials/logs-file-inventory.php',
            'partials/media-detail/comparison.php' => 'partials/media-detail/comparison.php',
            'partials/settings/connections/table.php' => 'partials/settings/connections/table.php',
            'partials/settings/libraries/master-detail.php' => 'partials/settings/libraries/master-detail.php',
            'partials/settings/schedules/schedule-list.php' => 'partials/settings/schedules/schedule-list.php',
            'partials/settings/task-presets/preset-list.php' => 'partials/settings/task-presets/preset-list.php',
        ];
        $withGroups = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::VIEWS, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && str_contains((string) file_get_contents($file->getPathname()), 'class="data-table__group')) {
                $withGroups[] = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen(self::VIEWS))), '/');
            }
        }
        sort($withGroups);
        self::assertSame(array_keys($grouped), $withGroups);

        foreach ($grouped as $view) {
            self::assertStringContainsString('data-table--grouped', (string) file_get_contents(self::VIEWS . $view), $view);
        }
    }

    #[Test]
    public function everySettingsTableIsAListOfTheOneHeightOrExempt(): void
    {
        $wrong = [];
        $exempt = [];
        $lists = 0;
        $tables = [];
        foreach ($this->settingsViews() as $view => $source) {
            preg_match_all('/<table\b[^>]*?class="([^"]*)/', $source, $matches);
            foreach ($matches[1] as $class) {
                if (str_contains($class, 'data-table--lg')) {
                    $lists++;
                } elseif (isset(self::EXEMPT[$view])) {
                    $exempt[$view] = true;
                    $tables[$view] = ($tables[$view] ?? 0) + 1;
                } else {
                    $wrong[] = $view . ': ' . $class;
                }
            }
        }

        self::assertSame([], $wrong, 'A settings table without data-table--lg. Add the class, or the view with its reason to EXEMPT.');
        self::assertSame([], array_diff_key(self::EXEMPT, $exempt), 'An exempt view that draws no table of its own height.');
        self::assertSame([], array_filter($tables, static fn(int $count): bool => $count > 1), 'An exemption covers one table.');
        self::assertGreaterThan(20, $lists);
    }

    /**
     * A row that holds one line is shorter than a row that holds two. A one-line list stacks no
     * line over another in a cell, and the views that do are two-line lists.
     */
    #[Test]
    public function theOneLineListsAreTheShorterOnes(): void
    {
        $oneLine = [];
        foreach ($this->settingsViews() as $view => $source) {
            if (str_contains($source, 'data-table--one-line')) {
                $oneLine[] = $view;
                self::assertStringNotContainsString('data-table__line', $source, $view . ' stacks two lines in a cell, so its rows are two-line rows.');
                self::assertStringNotContainsString('data-table--one-line data-table--lg', $source, $view);
                self::assertSame(0, preg_match('/class="(?![^"]*data-table--lg)[^"]*data-table--one-line/', $source), $view . ' is a one-line settings list, which is a data-table--lg.');
            }
        }
        sort($oneLine);
        self::assertSame(self::ONE_LINE, $oneLine);

        $component = (string) file_get_contents(self::STYLES . 'data-table.css');
        self::assertMatchesRegularExpression('/\.data-table--lg\.data-table--one-line td \{\s+height: var\(--list-row-height-one-line\);\s+padding-block: var\(--list-row-padding-one-line\);/', $component);
        $tokens = (string) file_get_contents(self::STYLES . 'tokens.css');
        preg_match('/--list-row-height: (\d+)px;/', $tokens, $two);
        preg_match('/--list-row-height-one-line: (\d+)px;/', $tokens, $one);
        self::assertLessThan((int) ($two[1] ?? 0), (int) ($one[1] ?? PHP_INT_MAX));
        self::assertSame('60', $one[1] ?? null, 'A row of a one-line settings list is 60 pixels high.');
    }

    #[Test]
    public function theLongLogsAreTheOnlyTablesOfLogRows(): void
    {
        $logs = [];
        foreach ($this->views('') as $view => $source) {
            if (str_contains($source, 'data-table--log')) {
                $logs[] = $view;
            }
        }
        sort($logs);
        self::assertSame(self::LONG_LOGS, $logs);
        foreach (self::LONG_LOGS as $view) {
            self::assertSame('A long log.', self::EXEMPT[$view], $view);
        }
    }

    #[Test]
    public function noSettingsTableIsDrawnOutsideTheViewsThisTestReads(): void
    {
        $read = array_keys($this->settingsViews());
        $stray = [];
        foreach ($this->views('') as $view => $source) {
            if (!in_array($view, $read, true) && preg_match('/<table\b[^>]*?class="data-table/', $source) === 1) {
                $stray[] = $view;
            }
        }
        sort($stray);

        self::assertSame(self::OTHER_VIEWS, $stray, 'A data table in a view this test does not read. Add the view to SHARED_PARTIALS when a settings page shows it, else to OTHER_VIEWS.');
    }

    #[Test]
    public function noSettingsViewSetsARowHeightInline(): void
    {
        $wrong = [];
        foreach ($this->settingsViews() as $view => $source) {
            if (preg_match('/<(?:tr|td|th)\b[^>]*\bstyle="[^"]*(?:height|padding)/', $source) === 1) {
                $wrong[] = $view;
            }
        }

        self::assertSame([], $wrong);
    }

    #[Test]
    public function noSettingsStylesheetSetsTheHeightOrThePaddingOfARow(): void
    {
        [$cells, $inside] = $this->classesOfLists();
        self::assertContains('library-path-text', $inside);
        self::assertNotContains('library-path-text', $cells);
        self::assertContains('trash-file', $cells);
        $marks = [...$inside, ...self::GRID_PARTS];
        foreach ($this->gridPartsMissingFromTheViews() as $part) {
            self::fail($part . ' is in no settings view.');
        }

        $wrong = [];
        foreach ([...glob(self::STYLES . 'settings*.css') ?: [], ...array_map(static fn(string $sheet): string => self::STYLES . $sheet, self::LIST_STYLES)] as $file) {
            foreach (self::violations((string) file_get_contents($file), $cells, $marks) as $violation) {
                $wrong[] = basename($file) . ': ' . $violation;
            }
        }

        self::assertSame([], $wrong, 'A row of a settings list takes its height and padding from data-table--lg, or from --list-row-height and --list-row-padding.');
    }

    /** @return array<string, array{string, list<string>}> */
    public static function sheets(): array
    {
        return [
            'a cell\'s padding' => ['.settings-page .data-table .sample-cell { padding-block: 4px; }', ['.settings-page .data-table .sample-cell { padding-block: 4px }']],
            'a row by its element' => ['.sample-list tbody tr { height: 40px; }', ['.sample-list tbody tr { height: 40px }']],
            'the block in a cell' => ['.other > .sample-text { color: red; padding: var(--space-9) 0; }', ['.other > .sample-text { padding: var(--space-9) 0 }']],
            'inside a media query' => ['@media (width < 960px) { td.other { min-height: 90px; } }', ['td.other { min-height: 90px }']],
            'one selector of a list' => ['.free, .sample-cell:hover { padding: 10px; }', ['.sample-cell:hover { padding: 10px }']],
            'a grid row of its own height' => ['.status-health-row { min-height: 60px; padding: var(--space-6) var(--space-10); }', ['.status-health-row { min-height: 60px }', '.status-health-row { padding: var(--space-6) var(--space-10) }']],
            'a grid row of the one height' => ['.status-health-row { min-height: var(--list-row-height); padding: var(--list-row-padding) var(--space-10); }', []],
            'the health row with twice the padding' => ['.status-health-row { padding: calc(var(--list-row-padding) * 2) 0; }', []],
            'another grid row with twice the padding' => ['.metadata-priority-row { padding: calc(var(--list-row-padding) * 2) 0; }', ['.metadata-priority-row { padding: calc(var(--list-row-padding) * 2) 0 }']],
            'the health row with more than twice' => ['.status-health-row { padding: calc(var(--list-row-padding) * 3) 0; }', ['.status-health-row { padding: calc(var(--list-row-padding) * 3) 0 }']],
            'a cell with no padding' => ['.sample-cell { padding: 0; padding-block: 0; }', ['.sample-cell { padding: 0 }', '.sample-cell { padding-block: 0 }']],
            'an element under a cell' => ['.sample-list td > div { padding: 20px 0; }', ['.sample-list td > div { padding: 20px 0 }']],
            'anything under a cell\'s class' => ['.sample-cell > * { height: 120px; }', ['.sample-cell > * { height: 120px }']],
            'a tall block as wide as it is tall' => ['.sample-text { width: 120px; height: 120px; }', ['.sample-text { height: 120px }']],
            'a block held apart' => ['.sample-text { margin-block: 30px; margin: 0 4px var(--space-9); }', ['.sample-text { margin-block: 30px }', '.sample-text { margin: 0 4px var(--space-9) }']],
            'a tall line in a cell' => ['.sample-cell { line-height: 100px; } .sample-text { line-height: 3; }', ['.sample-cell { line-height: 100px }', '.sample-text { line-height: 3 }']],
            'anything under a grid row' => ['.status-health-row > * { padding: 30px; }', ['.status-health-row > * { padding: 30px }']],
            'a grid row by its element' => ['.metadata-priority-list > li { padding: 40px 0; }', ['.metadata-priority-list > li { padding: 40px 0 }']],
            'what a grid row holds' => ['.metadata-priority-text { padding: 40px 0; }', ['.metadata-priority-text { padding: 40px 0 }']],
            'a button reset' => ['.sample-text { padding: 0; }', []],
            'a square glyph' => ['.sample-text { width: 10px; height: 10px; }', []],
            'a gap between lines' => ['.sample-text { margin: 0; margin-top: var(--space-3); line-height: 1.45; margin-inline: auto; }', []],
            'side padding' => ['.sample-cell { padding-inline: 4px; padding-right: 0; }', []],
            'a class of no list' => ['.free { height: 40px; padding: 9px; } .sample-cell .free { height: 9px; }', []],
            'a comment' => ['/* .sample-cell { height: 4px; } */ .free { color: red; }', []],
        ];
    }

    /** @param list<string> $expected */
    #[Test]
    #[DataProvider('sheets')]
    public function theGuardReadsARuleOfARow(string $css, array $expected): void
    {
        self::assertSame($expected, self::violations($css, ['sample-cell'], ['sample-cell', 'sample-text', ...self::GRID_PARTS]));
    }

    #[Test]
    public function theComponentTakesTheHeightFromTheToken(): void
    {
        $component = (string) file_get_contents(self::STYLES . 'data-table.css');
        self::assertMatchesRegularExpression('/\.data-table--lg td \{\s+height: var\(--list-row-height\);\s+padding: var\(--list-row-padding\) /', $component);

        self::assertMatchesRegularExpression('/\.data-table--log td \{\s+height: 40px;\s+padding: 0 /', $component);
        // The open state of an Events row is as tall as its content, and it outranks the log's height.
        self::assertMatchesRegularExpression('/\.data-table \.data-table__detail > td \{\s+height: auto;/', $component);

        $tokens = (string) file_get_contents(self::STYLES . 'tokens.css');
        self::assertMatchesRegularExpression('/--list-row-height: \d+px;/', $tokens);
        self::assertMatchesRegularExpression('/--list-row-padding: var\(--space-\d+\);/', $tokens);

        foreach (['settings-connections.css', 'settings-status.css', ...self::LIST_STYLES] as $file) {
            self::assertStringContainsString('min-height: var(--list-row-height);', (string) file_get_contents(self::STYLES . $file));
        }
    }

    /**
     * Each declaration that sets a row's height or vertical padding, as `selector { property: value }`.
     *
     * @param list<string> $cells  The classes of rows and cells.
     * @param list<string> $inside The classes of rows, cells, and what they hold.
     * @return list<string>
     */
    private static function violations(string $css, array $cells, array $inside): array
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', $css);
        $found = [];
        // An at-rule's own braces match nothing here, because only a block of declarations has no brace in it.
        preg_match_all('/([^{};]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
        foreach ($rules as $rule) {
            $declarations = [];
            foreach (explode(';', $rule[2]) as $declaration) {
                [$property, $value] = array_map(trim(...), explode(':', $declaration, 2) + [1 => '']);
                $declarations[$property] = $value;
            }
            foreach (preg_split('/,(?![^(]*\))/', $rule[1]) ?: [] as $selector) {
                $selector = trim((string) preg_replace('/\s+/', ' ', $selector));
                $part = self::partOf($selector, $cells, $inside);
                if ($part === null) {
                    continue;
                }
                foreach ($declarations as $property => $value) {
                    if (isset(self::ROOMY_ROWS[$selector]) && $property === 'padding' && $value === self::ROOMY_PADDING) {
                        continue;
                    }
                    if (!self::isAllowed($part, $property, $value, $declarations)) {
                        $found[] = $selector . ' { ' . $property . ': ' . $value . ' }';
                    }
                }
            }
        }

        return $found;
    }

    /**
     * What part of a list a selector styles, or null for none. A subject with no class of its own
     * is what it stands in.
     *
     * @param list<string> $cells
     * @param list<string> $inside
     * @return 'grid'|'row'|'content'|null
     */
    private static function partOf(string $selector, array $cells, array $inside): ?string
    {
        $parts = preg_split('/\s*[\s>+~]\s*(?![^(]*\))/', $selector) ?: [];
        foreach (array_reverse($parts) as $depth => $compound) {
            preg_match_all('/\.(-?[A-Za-z_][\w-]*)/', $compound, $classes);
            $isRow = array_intersect($classes[1], $cells) !== [] || preg_match('/(?:^|[\s(,])(?:tr|td|th)(?![\w-])/', $compound) === 1;
            $part = match (true) {
                array_intersect($classes[1], self::GRID_ROWS) !== [] => 'grid',
                $isRow => 'row',
                array_intersect($classes[1], $inside) !== [] => 'content',
                default => null,
            };
            if ($part !== null) {
                return $depth === 0 ? $part : 'content';
            }
            if ($classes[1] !== []) {
                return null;
            }
        }

        return null;
    }

    /**
     * @param 'grid'|'row'|'content' $part
     * @param array<string, string>  $declarations
     */
    private static function isAllowed(string $part, string $property, string $value, array $declarations): bool
    {
        if ($property === 'line-height') {
            return is_numeric($value) && (float) $value <= 2;
        }
        if (preg_match(self::MARGIN_PROPERTY, $property) === 1) {
            $values = preg_split('/\s+(?![^(]*\))/', $value) ?: [];
            $vertical = $property === 'margin' ? array_intersect_key($values, [0 => true, 2 => true]) : $values;

            return array_filter($vertical, static fn(string $length): bool => self::pixels($length) > self::LARGEST_GAP) === [];
        }
        if (preg_match(self::HEIGHT_PROPERTY, $property) !== 1) {
            return true;
        }

        return match ($part) {
            'grid' => in_array($value, ['var(--list-row-height)', 'var(--list-row-height-one-line)', 'var(--list-row-padding-one-line)'], true)
                || str_starts_with($value, 'var(--list-row-padding) ') || str_starts_with($value, 'var(--list-row-padding-one-line) '),
            'row' => false,
            // A button's reset, and a dot or a mark, which is as wide as it is tall.
            'content' => $value === '0'
                || ($property === 'height' && $value === ($declarations['width'] ?? null) && self::pixels($value) <= self::LARGEST_MARK),
        };
    }

    /** A length in pixels, or 0 for one that is no plain length, such as auto. */
    private static function pixels(string $length): int
    {
        if (preg_match('/^var\(--space-(\d+)\)$/', $length, $match) === 1) {
            return self::SPACES[(int) $match[1]] ?? PHP_INT_MAX;
        }

        return preg_match('/^(\d+)px$/', $length, $match) === 1 ? (int) $match[1] : 0;
    }

    /** @return list<string> */
    private function gridPartsMissingFromTheViews(): array
    {
        $markup = implode("\n", $this->settingsViews());
        foreach (self::LIST_SCRIPTS as $script) {
            $markup .= "\n" . file_get_contents(self::ROOT . '/' . $script);
        }

        return array_values(array_filter([...self::GRID_ROWS, ...self::GRID_PARTS], static fn(string $part): bool => !str_contains($markup, $part)));
    }

    /**
     * The classes a list's rows and cells carry, and those with what they hold. A component's
     * class is among them, and no settings stylesheet owns its size.
     *
     * @return array{list<string>, list<string>}
     */
    private function classesOfLists(): array
    {
        $classes = [];
        $rows = [];
        foreach ($this->settingsViews() as $view => $source) {
            if (isset(self::EXEMPT[$view]) && !in_array($view, self::LONG_LOGS, true)) {
                continue;
            }
            $markup = $source;
            if (str_contains($source, '<table')) {
                preg_match_all('~<table\b.*?</table>~s', $source, $tables);
                $markup = implode("\n", $tables[0]);
            }
            // A row a view echoes from a helper, or returns on its own, is written with the same tags.
            preg_match_all('/<(?:tr|td|th)\b[^>]*?class="([^"]*)/', $source, $cells);
            $rows = [...$rows, ...self::names($cells[1])];
            if (str_contains($source, '<table') || preg_match('/<tr\b/', $source) === 1) {
                preg_match_all('/\bclass="([^"]*)/', $markup, $contents);
                $classes = [...$classes, ...self::names($contents[1])];
            }
        }

        return [array_values(array_unique($rows)), array_values(array_unique([...$rows, ...$classes]))];
    }

    /**
     * The class names of some class attributes, without the code in them.
     *
     * @param list<string> $attributes
     * @return list<string>
     */
    private static function names(array $attributes): array
    {
        $found = [];
        foreach ($attributes as $attribute) {
            preg_match_all('/(?<![\w$-])-?[a-z_][\w-]+(?![\w(])/', (string) preg_replace('/<\?.*?(?:\?>|$)/s', ' ', $attribute), $names);
            $found = [...$found, ...$names[0]];
        }

        return $found;
    }

    /** @return array<string, string> */
    private function settingsViews(): array
    {
        $views = [...$this->views('pages/settings/'), ...$this->views('partials/settings/')];
        foreach (self::SHARED_PARTIALS as $view) {
            $views[$view] = (string) file_get_contents(self::VIEWS . $view);
        }
        ksort($views);

        return $views;
    }

    /** @return array<string, string> */
    private function views(string $folder): array
    {
        $views = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::VIEWS . $folder, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $path = str_replace('\\', '/', $file->getPathname());
                $views[substr($path, strlen(self::VIEWS))] = (string) file_get_contents($path);
            }
        }

        return $views;
    }
}
