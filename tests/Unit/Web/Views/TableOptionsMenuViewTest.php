<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\SettingsRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** The table options partial emits each setting's key, default, wrapper flag and state. */
final class TableOptionsMenuViewTest extends TestCase
{
    public function testSettingRowsCarryTheirKeysAndWrapperAttributes(): void
    {
        $html = $this->render();

        foreach ([
            'ui.table_auto_expand_columns' => 'data-auto-expand-columns',
            'ui.table_pinned_columns' => 'data-pinned-columns',
            'ui.table_thin_scrollbars' => 'data-table-thin-scrollbars',
            'ui.table_grid_lines' => 'data-grid-lines',
            'ui.table_row_checkboxes' => 'data-row-checkboxes',
            'ui.table_natural_sort' => 'data-natural-sort',
            'ui.tree_double_click_navigate' => 'data-tree-double-click-navigate',
            'ui.check_file' => 'data-check-file',
            'ui.tree_guide_lines' => 'data-tree-guide-lines',
        ] as $key => $attribute) {
            self::assertMatchesRegularExpression(
                '/data-setting-key="' . preg_quote($key, '/') . '"\s+data-default="' . (SettingsRegistry::defaultBool($key) ? '1' : '0')
                    . '"\s+data-wrapper-attribute="' . $attribute . '"/',
                $html,
            );
        }
    }

    public function testCheckedStatesFollowPageVariables(): void
    {
        $html = $this->render([
            'autoExpandColumns'       => false,
            'tableThinScrollbars'     => false,
            'tableGridLines'          => false,
            'tableRowCheckboxes'      => false,
            'naturalSort'             => false,
            'treeDoubleClickNavigate' => false,
            'checkFilesOnDisk'        => false,
            'tablePinnedColumns'      => false,
            'treeGuideLines'          => false,
        ]);

        foreach (['ui.table_auto_expand_columns', 'ui.table_pinned_columns', 'ui.table_thin_scrollbars', 'ui.table_grid_lines', 'ui.table_row_checkboxes', 'ui.table_natural_sort', 'ui.tree_double_click_navigate', 'ui.check_file', 'ui.tree_guide_lines'] as $key) {
            self::assertMatchesRegularExpression('/data-setting-key="' . preg_quote($key, '/') . '"[^>]*data-refresh-table="[01]">/', $html);
        }
        // The column width changes with this flag, so the table is measured again.
        self::assertMatchesRegularExpression('/data-setting-key="ui\.table_row_checkboxes"[^>]*data-refresh-table="1">/', $html);
        // The rows come back in another order, so the table is fetched again.
        self::assertMatchesRegularExpression('/data-setting-key="ui\.table_natural_sort"[^>]*data-refresh-table="1">/', $html);
        self::assertDoesNotMatchRegularExpression('/data-setting-key="ui\.table_natural_sort"[^>]*checked>/', $html);
        // The rows render their missing and changed marks again from the server.
        self::assertMatchesRegularExpression('/data-setting-key="ui\.check_file"[^>]*data-refresh-table="1">/', $html);
        // The grid reads its row edge again when the wrapper flag changes, so nothing is fetched.
        self::assertMatchesRegularExpression('/data-setting-key="ui\.table_grid_lines"[^>]*data-refresh-table="0">/', $html);
        self::assertDoesNotMatchRegularExpression('/data-setting-key="ui\.table_grid_lines"[^>]*checked>/', $html);

        $enabled = $this->render();
        foreach (['ui.table_auto_expand_columns', 'ui.table_pinned_columns', 'ui.table_thin_scrollbars', 'ui.table_grid_lines', 'ui.table_row_checkboxes', 'ui.table_natural_sort', 'ui.tree_double_click_navigate', 'ui.check_file', 'ui.tree_guide_lines'] as $key) {
            self::assertMatchesRegularExpression('/data-setting-key="' . preg_quote($key, '/') . '"[^>]*checked>/', $enabled);
        }
    }

    /**
     * Show Folder Values sits in the Folder View group, which shows in Folder view alone, saves
     * its setting, and fetches the table again, because the grid binds the values as it is built.
     * OWNER-FOLDER-VALUES-OFF-BY-DEFAULT: it is off by default, because the table looks neater
     * without the values, so its Reset in the menu turns it off.
     */
    public function testShowFolderValuesIsAFolderViewSwitchThatRefreshesTheTable(): void
    {
        $on = $this->render();
        $off = $this->render(['folderValues' => false]);
        $pattern = '/<div class="menu-group" data-table-options-group="folder" hidden>.*?<input type="checkbox"[^>]*data-setting-key="ui\.folder_values"'
            . '\s+data-default="0"\s+data-wrapper-attribute="data-folder-values"\s+data-refresh-table="1"(?<checked> checked)?>\s*<span>Show Folder Values<\/span>.*?<\/div>/s';

        self::assertFalse(SettingsRegistry::defaultBool('ui.folder_values'), 'off by default, and a person who wants the values turns it on');
        self::assertMatchesRegularExpression($pattern, $on);
        preg_match($pattern, $on, $onMatch);
        preg_match($pattern, $off, $offMatch);
        self::assertSame(' checked', $onMatch['checked'] ?? '');
        self::assertSame('', $offMatch['checked'] ?? '');
    }

    public function testNaturalSortingWarnsThatItLoadsSlower(): void
    {
        self::assertMatchesRegularExpression(
            '/<label[^>]*data-tooltip="[^"]*This makes large libraries load more slowly\."[^>]*>\s*<input[^>]*data-setting-key="ui\.table_natural_sort"[^>]*>'
            . '\s*<span>Natural Sorting<\/span>\s*<i class="[^"]*fa-triangle-exclamation[^"]*table-options-warning"/',
            $this->render(),
        );
    }

    /**
     * A row's hover says what the same setting's description on Settings → Media Table says,
     * in no more than the 100 characters a hover holds, so the two places never tell a
     * reader different things about one setting.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function tooltipsThatFollowTheSettingsPage(): iterable
    {
        yield 'Grid Lines' => ['ui.table_grid_lines', 'Draws a line between the rows of the media table. Off draws the rows with no line between them.'];
        yield 'Natural Sorting' => ['ui.table_natural_sort', 'Numbers in names sort by value, so 9 comes before 10. This makes large libraries load more slowly.'];
    }

    #[DataProvider('tooltipsThatFollowTheSettingsPage')]
    public function testTheRowsHoverSaysWhatTheSettingsPageSays(string $key, string $tooltip): void
    {
        self::assertLessThanOrEqual(100, mb_strlen($tooltip));
        self::assertMatchesRegularExpression(
            '/<label[^>]*data-tooltip="' . preg_quote($tooltip, '/') . '"[^>]*>\s*<input[^>]*data-setting-key="' . preg_quote($key, '/') . '"/',
            $this->render(),
        );
        $settingsPage = (string) file_get_contents(__DIR__ . '/../../../../src/Web/Views/partials/settings/media-table/section-appearance.php');
        $firstSentence = substr($tooltip, 0, (int) strpos($tooltip, '.') + 1);
        self::assertStringContainsString($firstSentence, $settingsPage, 'the hover starts as the settings page describes the setting');
    }

    public function testTheSettingsThatChangeTheLookMoveIntoDisplayAndTheActionsStay(): void
    {
        $html = $this->render();
        $display = $this->displayMenu($html);
        $firstLevel = str_replace($display, '', $html);

        foreach ([
            'name="folder-row-style"', 'ui.tree_guide_lines', 'ui.table_grid_lines', 'ui.table_auto_expand_columns',
            'ui.table_pinned_columns', 'ui.table_thin_scrollbars', 'ui.table_natural_sort', 'ui.check_file',
            'ui.tree_double_click_navigate',
        ] as $setting) {
            self::assertStringContainsString($setting, $display, $setting);
            self::assertStringNotContainsString($setting, $firstLevel, $setting);
        }
        foreach ([
            'table-options-select-mode', 'ui.table_row_checkboxes', 'table-options-select-all', 'table-options-clear-selection',
            'table-options-expand-all', 'table-options-collapse-all', 'table-options-depth-value', 'table-options-fit-all', 'table-options-reset',
        ] as $action) {
            self::assertStringContainsString($action, $firstLevel, $action);
            self::assertStringNotContainsString($action, $display, $action);
        }
        self::assertMatchesRegularExpression(
            '/<span>Grid Lines<\/span>.*?<span>Auto-Expand Columns<\/span>.*?<span>Slim Table Scrollbars<\/span>.*?<span>Check Files on Disk<\/span>/s',
            $display,
        );
    }

    public function testTheDisplayRowOpensItsListAsASubmenu(): void
    {
        self::assertMatchesRegularExpression(
            '/<div class="menu-row ctx-submenu-parent" id="table-options-display-row">\s*<button type="button" class="menu-item table-options-row" id="table-options-display"'
            . '\s+aria-haspopup="true" aria-expanded="false" aria-controls="table-options-display-menu"[^>]*>.*?<span>Display<\/span>.*?<\/button>'
            . '\s*<div id="table-options-display-menu" class="menu menu--fixed ctx-submenu table-options-menu"[^>]*hidden>/s',
            $this->render(),
        );
    }

    public function testRowsForTreeViewAloneSayItAndStartHidden(): void
    {
        $html = $this->render();

        foreach (['ui.tree_guide_lines', 'ui.tree_double_click_navigate'] as $key) {
            self::assertMatchesRegularExpression('/<label[^>]*data-table-options-tree hidden[^>]*>\s*<input[^>]*data-setting-key="' . preg_quote($key, '/') . '"/', $html, $key);
        }
        self::assertMatchesRegularExpression('/data-table-options-group="tree" hidden>/', $html);
    }

    public function testFolderRowStyleChecksTheStoredStyleAndMarksTheDefault(): void
    {
        foreach (['accent' => 'accent', 'normal' => 'normal', 'Shaded ' => 'shaded', 'not a style' => 'dim', '' => 'dim'] as $stored => $checked) {
            $html = $this->render(['folderRowStyle' => (string) $stored]);
            preg_match_all('/<input type="radio" name="folder-row-style" value="([a-z]+)"[^>]*?data-default="([01])"( checked)?>/', $html, $choices, PREG_SET_ORDER);

            self::assertSame(SettingsRegistry::FOLDER_ROW_STYLES, array_column($choices, 1), (string) $stored);
            $checkedValues = array_values(array_map(static fn(array $choice): string => $choice[1], array_filter($choices, static fn(array $choice): bool => ($choice[3] ?? '') !== '')));
            self::assertSame([$checked], $checkedValues, (string) $stored);
            $defaults = array_values(array_map(static fn(array $choice): string => $choice[1], array_filter($choices, static fn(array $choice): bool => $choice[2] === '1')));
            self::assertSame([SettingsRegistry::defaultFor('ui.folder_row_style')], $defaults);
        }
    }

    public function testSelectionGroupOffersSelectAllBesideClearSelection(): void
    {
        $html = $this->render();

        self::assertMatchesRegularExpression(
            '/id="table-options-select-all" data-action="table-options\.select-all".*?id="table-options-clear-selection"/s',
            $html,
        );
    }

    public function testDepthBoundsComeFromTheRegistry(): void
    {
        $bounds = SettingsRegistry::intBounds('ui.tree_title_pre_expand_depth');
        $html = $this->render(['treeTitlePreExpandDepth' => 99]);

        self::assertStringContainsString('data-min="' . $bounds['min'] . '"', $html);
        self::assertStringContainsString('data-max="' . $bounds['max'] . '"', $html);
        self::assertStringContainsString('>' . $bounds['max'] . '</output>', $html);
        self::assertStringContainsString('data-default="' . SettingsRegistry::defaultInt('ui.tree_title_pre_expand_depth') . '">', $html);
    }

    public function testTheRowLimitSteppedChoiceSitsBeforeTheDepthInTheTreeViewGroup(): void
    {
        $html = $this->render(['treeExpandAllRows' => 30000]);

        self::assertMatchesRegularExpression(
            '/data-table-options-group="tree" hidden>.*?<span id="table-options-rows-label" class="table-options-label">Expand All Row Limit<\/span>'
            . '.*?<output id="table-options-rows-value"[^>]*data-steps="5000,10000,25000,50000"\s+data-value="25000" data-default="5000">25,000<\/output>'
            . '.*?id="table-options-depth-label"/s',
            $html,
        );
        self::assertStringContainsString('A higher limit opens more folders and takes longer', $html);
        self::assertStringContainsString('data-value="5000" data-default="5000">5,000</output>', $this->render(['treeExpandAllRows' => 0]));
    }

    public function testFolderViewHasItsOwnExpandAllAndCollapseAllGroupThatStartsHidden(): void
    {
        self::assertMatchesRegularExpression(
            '/<div class="menu-group" data-table-options-group="folder" hidden>\s*<div class="menu-heading">Folder View<\/div>'
            . '.*?id="table-options-expand-folders" data-action="table-options\.expand-folders".*?<span>Expand All<\/span>'
            . '.*?id="table-options-collapse-folders" data-action="table-options\.collapse-folders".*?<span>Collapse All<\/span>/s',
            $this->render(),
        );
    }

    public function testTheFooterLinksToTheSettingsBesideReset(): void
    {
        self::assertMatchesRegularExpression(
            '/<div class="menu-row">\s*<a class="menu-item table-options-row" href="\/settings\/media-table#appearance">\s*<i[^>]*><\/i>\s*<span>Table Settings<\/span>\s*<\/a>'
            . '\s*<button type="button" class="btn btn--link" id="table-options-reset" data-action="table-options.reset"[^>]*>Reset<\/button>/',
            $this->render(),
        );
    }

    /** The Display submenu's list, from its opening tag to the group after the row that holds it. */
    private function displayMenu(string $html): string
    {
        $start = strpos($html, '<div id="table-options-display-menu"');
        self::assertNotFalse($start);
        $end = strpos($html, '<div class="menu-row">', $start);
        self::assertNotFalse($end);

        return substr($html, $start, $end - $start);
    }

    /** @param array<string, mixed> $overrides */
    private function render(array $overrides = []): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))
            ->render('partials/media-table/table-options-menu.php', array_replace([
                'autoExpandColumns'       => true,
                'tableThinScrollbars'     => true,
                'tableGridLines'          => true,
                'tableRowCheckboxes'      => true,
                'naturalSort'             => true,
                'treeDoubleClickNavigate' => true,
                'checkFilesOnDisk'        => true,
                'treeTitlePreExpandDepth' => 1,
                'treeExpandAllRows'       => 5000,
                'tablePinnedColumns'      => true,
                'folderRowStyle'          => 'dim',
                'treeGuideLines'          => true,
                'folderValues'            => true,
                'state'                   => [],
            ], $overrides));
    }
}
