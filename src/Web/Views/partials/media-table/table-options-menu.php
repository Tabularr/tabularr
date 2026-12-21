<?php
declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Web\Config\CommandKey;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\TitleCards;

/**
 * Renders the media table options from the page's settings and table state.
 *
 * The first level holds the actions, and the Display submenu the settings that change how the
 * table looks. Every row leads with a 14 px slot, a checkbox, a radio, or an icon, so the labels
 * form one column. Each saved option carries its registry default in `data-default`, which
 * Reset restores. A row marked `data-table-options-rows` hides in Posters view, and one marked
 * `data-table-options-tree` shows in Tree view alone. The Tree View group shows in Tree view
 * alone, and the Folder View group in Folder view alone.
 *
 * @var bool $autoExpandColumns
 * @var bool $tableThinScrollbars
 * @var bool $tableGridLines
 * @var bool $tableRowCheckboxes
 * @var bool $naturalSort
 * @var bool $checkFilesOnDisk
 * @var bool $treeDoubleClickNavigate
 * @var int $treeTitlePreExpandDepth
 * @var int $treeExpandAllRows
 * @var string $postersCardSize
 * @var bool $tablePinnedColumns
 * @var string $folderRowStyle
 * @var bool $treeGuideLines
 * @var bool $folderValues
 * @var array{show_comparison_columns?: string, task_result_job_id?: int|null, hide_task_context?: string} $state
 */
$depthBounds = SettingsRegistry::intBounds('ui.tree_title_pre_expand_depth');
$depthMin = (int) $depthBounds['min'];
$depthMax = (int) $depthBounds['max'];
$depthValue = max($depthMin, min($depthMax, $treeTitlePreExpandDepth));
$rowLimit = SettingsRegistry::treeExpandAllRows((int) ($treeExpandAllRows ?? 0));
$rowLimitDefault = SettingsRegistry::treeExpandAllRows(SettingsRegistry::defaultInt('ui.tree_expand_all_rows'));
$default = static fn(string $key): string => SettingsRegistry::defaultBool($key) ? '1' : '0';
$cardSize = TitleCards::cardSize((string) ($postersCardSize ?? ''));
$rowStyle = SettingsRegistry::folderRowStyle(is_string($folderRowStyle ?? null) ? $folderRowStyle : '');
$guideLines = (bool) ($treeGuideLines ?? false);
$showFolderValues = (bool) ($folderValues ?? true);
$rowStyleTips = [
    'normal' => 'Draws a folder row as a file row.',
    'dim'    => 'Draws a folder\'s name and values in a quieter color that still reads.',
    'shaded' => 'Gives folder rows a slightly different background.',
    'accent' => 'Draws a folder\'s name and values in the accent color.',
];
?>
<div id="table-options-menu" class="menu menu--fixed table-options-menu" role="dialog" aria-label="Table Options"
     data-posters-card-size="<?= ViewEscape::escape($cardSize) ?>" data-posters-card-size-default="<?= ViewEscape::escape(SettingsRegistry::defaultFor('ui.posters_card_size')) ?>" hidden>
    <div class="menu-group" data-table-options-group="selection">
        <div class="menu-heading">Selection</div>
        <label class="menu-item table-options-row" data-tooltip="A click on a row checks it instead of opening its details.">
            <input type="checkbox" id="table-options-select-mode"
                   data-action-change="table-options.toggle-select-mode">
            <span>Quick Select Mode</span>
        </label>
        <label class="menu-item table-options-row" data-tooltip="Each row shows a checkbox. When this is off, <?= ViewEscape::escape(CommandKey::current()->label()) ?>+click and Shift+click select rows.">
            <input type="checkbox" data-action-change="table-options.save-flag"
                   data-setting-key="ui.table_row_checkboxes"
                   data-default="<?= $default('ui.table_row_checkboxes') ?>"
                   data-wrapper-attribute="data-row-checkboxes"
                   data-refresh-table="1"<?= $tableRowCheckboxes ? ' checked' : '' ?>>
            <span>Row Checkboxes</span>
        </label>
        <button type="button" class="menu-item table-options-row"
                id="table-options-select-all" data-action="table-options.select-all">
            <i class="<?= Icon::SelectAll->classes() ?> menu-item-slot" aria-hidden="true"></i>
            <span>Select All</span>
        </button>
        <?php // app/table-options shows it while an Also Show mode shows files around the matches.?>
        <button type="button" class="menu-item table-options-row" hidden
                id="table-options-select-matching" data-action="table-options.select-matching"
                data-tooltip="Selects the files the filter matches. The files that Also Show adds around them stay unselected.">
            <i class="<?= Icon::SelectMatching->classes() ?> menu-item-slot" aria-hidden="true"></i>
            <span>Select Matching Files</span>
        </button>
        <button type="button" class="menu-item table-options-row"
                id="table-options-clear-selection" data-action="table-options.clear-selection">
            <i class="<?= Icon::RemoveItem->classes() ?> menu-item-slot" aria-hidden="true"></i>
            <span>Clear Selection</span>
        </button>
    </div>

    <div class="menu-group" data-table-options-group="posters" role="radiogroup" aria-labelledby="table-options-card-size" hidden>
        <div class="menu-heading" id="table-options-card-size">Poster Size</div>
        <?php foreach (SettingsRegistry::POSTERS_CARD_SIZES as $size): ?>
            <label class="menu-item table-options-row">
                <input type="radio" name="posters-card-size" value="<?= ViewEscape::escape($size) ?>"
                       data-action-change="posters-view.card-size"<?= $size === $cardSize ? ' checked' : '' ?>>
                <span><?= ViewEscape::escape(ucfirst($size)) ?></span>
            </label>
        <?php endforeach; ?>
    </div>

    <div class="menu-group" data-table-options-group="tree" hidden>
        <div class="menu-heading">Tree View</div>
        <button type="button" class="menu-item table-options-row"
                id="table-options-expand-all" data-action="table-options.expand-all"
                data-tooltip="Opens every folder of the tree, as far as the Expand All Row Limit.">
            <i class="<?= Icon::ExpandAll->classes() ?> menu-item-slot" aria-hidden="true"></i>
            <span>Expand All</span>
        </button>
        <button type="button" class="menu-item table-options-row"
                id="table-options-collapse-all" data-action="table-options.collapse-all"
                data-tooltip="Closes every open folder of the tree.">
            <i class="<?= Icon::CollapseAll->classes() ?> menu-item-slot" aria-hidden="true"></i>
            <span>Collapse All</span>
        </button>
        <div class="menu-item table-options-row table-options-row--stepper"
             data-tooltip="The most rows Expand All opens. A higher limit opens more folders and takes longer.">
            <span class="menu-item-slot" aria-hidden="true"></span>
            <span id="table-options-rows-label" class="table-options-label">Expand All Row Limit</span>
            <span class="table-options-stepper table-options-stepper--wide">
                <button type="button" class="table-options-step" data-action="table-options.step-rows"
                        data-step="-1" aria-label="Lower the row limit">−</button>
                <output id="table-options-rows-value" aria-labelledby="table-options-rows-label"
                        data-steps="<?= ViewEscape::escape(implode(',', SettingsRegistry::TREE_EXPAND_ALL_ROW_LIMITS)) ?>"
                        data-value="<?= (int) $rowLimit ?>" data-default="<?= (int) $rowLimitDefault ?>"><?= number_format($rowLimit) ?></output>
                <button type="button" class="table-options-step" data-action="table-options.step-rows"
                        data-step="1" aria-label="Raise the row limit">+</button>
            </span>
        </div>
        <div class="menu-item table-options-row table-options-row--stepper" data-tooltip="Applies the next time a title folder opens.">
            <span class="menu-item-slot" aria-hidden="true"></span>
            <span id="table-options-depth-label" class="table-options-label">Title Folder Auto-Expand Depth</span>
            <span class="table-options-stepper">
                <button type="button" class="table-options-step" data-action="table-options.step-depth"
                        data-step="-1" aria-label="Decrease depth">−</button>
                <output id="table-options-depth-value" aria-labelledby="table-options-depth-label"
                        data-min="<?= $depthMin ?>" data-max="<?= $depthMax ?>"
                        data-default="<?= (int) SettingsRegistry::defaultInt('ui.tree_title_pre_expand_depth') ?>"><?= $depthValue ?></output>
                <button type="button" class="table-options-step" data-action="table-options.step-depth"
                        data-step="1" aria-label="Increase depth">+</button>
            </span>
        </div>
    </div>

    <div class="menu-group" data-table-options-group="folder" hidden>
        <div class="menu-heading">Folder View</div>
        <button type="button" class="menu-item table-options-row"
                id="table-options-expand-folders" data-action="table-options.expand-folders"
                data-tooltip="Shows the files of every folder.">
            <i class="<?= Icon::ExpandAll->classes() ?> menu-item-slot" aria-hidden="true"></i>
            <span>Expand All</span>
        </button>
        <button type="button" class="menu-item table-options-row"
                id="table-options-collapse-folders" data-action="table-options.collapse-folders"
                data-tooltip="Hides the files of every folder, so each folder shows as one row with its figures.">
            <i class="<?= Icon::CollapseAll->classes() ?> menu-item-slot" aria-hidden="true"></i>
            <span>Collapse All</span>
        </button>
        <label class="menu-item table-options-row" data-tooltip="Folder rows show what their files share, such as their total size. Off shows their names alone.">
            <input type="checkbox" data-action-change="table-options.save-flag"
                   data-setting-key="ui.folder_values"
                   data-default="<?= $default('ui.folder_values') ?>"
                   data-wrapper-attribute="data-folder-values"
                   data-refresh-table="1"<?= $showFolderValues ? ' checked' : '' ?>>
            <span>Show Folder Values</span>
        </label>
    </div>

    <div class="menu-group" data-table-options-group="widths" data-table-options-rows>
        <div class="menu-heading">Column Widths</div>
        <button type="button" class="menu-item table-options-row"
                id="table-options-fit-all" data-action="table-options.fit-all"
                data-tooltip="Sets every column's width to show its header and loaded rows whole.">
            <i class="<?= Icon::FitAllColumns->classes() ?> menu-item-slot" aria-hidden="true"></i>
            <span>Fit All Columns to Content</span>
        </button>
    </div>

    <?php // The group shows while one of its rows applies, which app/filters keeps.?>
    <div class="menu-group" data-table-options-group="columns"<?= (int) ($state['task_result_job_id'] ?? 0) > 0 ? '' : ' hidden'; ?>>
        <div class="menu-heading">Columns</div>
        <label id="comparison-columns-control" class="menu-item table-options-row" hidden>
            <input type="checkbox" id="comparison-columns-toggle"
                    <?= ($state['show_comparison_columns'] ?? '') === '1' ? 'checked' : ''; ?>>
            <span>Show Comparison Columns</span>
        </label>
        <label id="task-context-columns-control" class="menu-item table-options-row"
                <?= (int) ($state['task_result_job_id'] ?? 0) > 0 ? '' : 'hidden'; ?>>
            <input type="checkbox" id="task-context-columns-toggle"
                    <?= ($state['hide_task_context'] ?? '') === '1' ? '' : 'checked'; ?>>
            <span>Show Current Values</span>
        </label>
    </div>

    <div class="menu-group" data-table-options-group="display">
        <?php // The list sits inside its row, which app/submenus opens beside the row.?>
        <div class="menu-row ctx-submenu-parent" id="table-options-display-row">
            <button type="button" class="menu-item table-options-row" id="table-options-display"
                    aria-haspopup="true" aria-expanded="false" aria-controls="table-options-display-menu"
                    data-action="table-options.open-display">
                <i class="<?= Icon::TableDisplay->classes() ?> menu-item-slot" aria-hidden="true"></i>
                <span>Display</span>
                <i class="<?= Icon::SubmenuArrow->classes() ?> menu-item-arrow" aria-hidden="true"></i>
            </button>
            <div id="table-options-display-menu" class="menu menu--fixed ctx-submenu table-options-menu"
                 role="group" aria-labelledby="table-options-display" hidden>
                <div class="menu-group" data-table-options-group="rows" data-table-options-rows
                     role="radiogroup" aria-labelledby="table-options-row-style">
                    <div class="menu-heading" id="table-options-row-style">Folder Row Style</div>
                    <?php foreach (SettingsRegistry::FOLDER_ROW_STYLES as $style): ?>
                        <label class="menu-item table-options-row" data-tooltip="<?= ViewEscape::escape($rowStyleTips[$style]) ?>">
                            <input type="radio" name="folder-row-style" value="<?= ViewEscape::escape($style) ?>"
                                   data-action-change="table-options.row-style"
                                   data-default="<?= $style === SettingsRegistry::defaultFor('ui.folder_row_style') ? '1' : '0' ?>"<?= $style === $rowStyle ? ' checked' : '' ?>>
                            <span><?= ViewEscape::escape(ucfirst($style)) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>

                <div class="menu-group" data-table-options-group="lines" data-table-options-rows>
                    <div class="menu-heading">Rows</div>
                    <label class="menu-item table-options-row" data-table-options-tree hidden data-tooltip="Draws a thin line from each open folder down past its last row.">
                        <input type="checkbox" data-action-change="table-options.save-flag"
                               data-setting-key="ui.tree_guide_lines"
                               data-default="<?= $default('ui.tree_guide_lines') ?>"
                               data-wrapper-attribute="data-tree-guide-lines"
                               data-refresh-table="0"<?= $guideLines ? ' checked' : '' ?>>
                        <span>Tree Guide Lines</span>
                    </label>
                    <label class="menu-item table-options-row" data-tooltip="Draws a line between the rows of the media table. Off draws the rows with no line between them.">
                        <input type="checkbox" data-action-change="table-options.save-flag"
                               data-setting-key="ui.table_grid_lines"
                               data-default="<?= $default('ui.table_grid_lines') ?>"
                               data-wrapper-attribute="data-grid-lines"
                               data-refresh-table="0"<?= $tableGridLines ? ' checked' : '' ?>>
                        <span>Grid Lines</span>
                    </label>
                </div>

                <div class="menu-group" data-table-options-group="column-display" data-table-options-rows>
                    <div class="menu-heading">Columns</div>
                    <label class="menu-item table-options-row" data-tooltip="Fits columns to the rows as the table loads them, which makes opening slower.">
                        <input type="checkbox" data-action-change="table-options.save-flag"
                               data-setting-key="ui.table_auto_expand_columns"
                               data-default="<?= $default('ui.table_auto_expand_columns') ?>"
                               data-wrapper-attribute="data-auto-expand-columns"
                               data-refresh-table="1"<?= $autoExpandColumns ? ' checked' : '' ?>>
                        <span>Auto-Expand Columns</span>
                    </label>
                    <label class="menu-item table-options-row" data-tooltip="Pinned columns stay in place while the table scrolls sideways.">
                        <input type="checkbox" data-action-change="table-options.save-flag"
                               data-setting-key="ui.table_pinned_columns"
                               data-default="<?= $default('ui.table_pinned_columns') ?>"
                               data-wrapper-attribute="data-pinned-columns"
                               data-refresh-table="1"<?= $tablePinnedColumns ? ' checked' : '' ?>>
                        <span>Pinned Columns</span>
                    </label>
                </div>

                <div class="menu-group" data-table-options-group="table">
                    <div class="menu-heading">Table</div>
                    <label class="menu-item table-options-row" data-tooltip="The table's scrollbars are drawn slim instead of the full-width bar the operating system provides.">
                        <input type="checkbox" data-action-change="table-options.save-flag"
                               data-setting-key="ui.table_thin_scrollbars"
                               data-default="<?= $default('ui.table_thin_scrollbars') ?>"
                               data-wrapper-attribute="data-table-thin-scrollbars"
                               data-refresh-table="0"<?= $tableThinScrollbars ? ' checked' : '' ?>>
                        <span>Slim Table Scrollbars</span>
                    </label>
                    <label class="menu-item table-options-row" data-tooltip="Numbers in names sort by value, so 9 comes before 10. This makes large libraries load more slowly.">
                        <input type="checkbox" data-action-change="table-options.save-flag"
                               data-setting-key="ui.table_natural_sort"
                               data-default="<?= $default('ui.table_natural_sort') ?>"
                               data-wrapper-attribute="data-natural-sort"
                               data-refresh-table="1"<?= $naturalSort ? ' checked' : '' ?>>
                        <span>Natural Sorting</span>
                        <i class="<?= Icon::StatusWarning->classes() ?> table-options-warning" aria-hidden="true"></i>
                    </label>
                    <label class="menu-item table-options-row" data-tooltip="Each row shows when its file is missing from disk or has changed since the last scan.">
                        <input type="checkbox" data-action-change="table-options.save-flag"
                               data-setting-key="ui.check_file"
                               data-default="<?= $default('ui.check_file') ?>"
                               data-wrapper-attribute="data-check-file"
                               data-refresh-table="1"<?= $checkFilesOnDisk ? ' checked' : '' ?>>
                        <span>Check Files on Disk</span>
                    </label>
                    <label class="menu-item table-options-row" data-table-options-tree hidden>
                        <input type="checkbox" data-action-change="table-options.save-flag"
                               data-setting-key="ui.tree_double_click_navigate"
                               data-default="<?= $default('ui.tree_double_click_navigate') ?>"
                               data-wrapper-attribute="data-tree-double-click-navigate"
                               data-refresh-table="0"<?= $treeDoubleClickNavigate ? ' checked' : '' ?>>
                        <span>Double Click Navigates into Folder</span>
                    </label>
                </div>
            </div>
        </div>
    </div>

    <div class="menu-group">
        <div class="menu-row">
            <a class="menu-item table-options-row" href="<?= ViewEscape::escape(AppLink::url(SettingsDestination::MediaTable, section: 'appearance')) ?>">
                <i class="<?= Icon::Settings->classes() ?> menu-item-slot" aria-hidden="true"></i>
                <span>Table Settings</span>
            </a>
            <button type="button" class="btn btn--link" id="table-options-reset" data-action="table-options.reset"
                    data-tooltip="Sets every option in this menu back to its default, on the settings page too.">Reset</button>
        </div>
    </div>
</div>
