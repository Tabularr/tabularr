<?php
declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Web\Config\CommandKey;
use App\Web\Config\Icon;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsDropdown;
use App\Web\Presenters\ViewEscape;

/**
 * Appearance section of the Media Table settings page: how the table and its scrollbars
 * are drawn.
 * All variables and closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string): string $def Official default for a config key.
 * @var callable(mixed): bool $isBool Truthy-string test.
 * @var callable(string, bool): string $toggle Renders a toggle control.
 * @var callable(string ...): string $adv Marks a row advanced (' data-advanced' or '').
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
?>
<section class="settings-section" id="appearance">
    <?= $sectionHead('appearance') ?>
    <div class="card">

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-table-grid-lines">Grid Lines</strong>
                <span class="settings-row-desc">Draws a line between the rows of the media table. Off draws the rows with no line between them, and the row under the pointer and the selected rows are still highlighted.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.table_grid_lines', $isBool($val('ui.table_grid_lines') ?? $def('ui.table_grid_lines'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Folder Row Style</strong>
                <span class="settings-row-desc">Folder rows stand apart from file rows in this style in every view.</span>
            </div>
            <div class="settings-row-value">
                <?php $current = ViewEscape::escape(SettingsRegistry::folderRowStyle($val('ui.folder_row_style') ?? $def('ui.folder_row_style'))); ?>
                <div data-combo="<?= SettingsDropdown::attribute([
                    'name'    => 'ui.folder_row_style',
                    'options' => [
                        ['value' => 'normal', 'label' => 'Normal', 'description' => 'Draws a folder row as a file row.'],
                        ['value' => 'dim', 'label' => 'Dim', 'description' => 'Draws the folder name and values in a quieter color that still reads.'],
                        ['value' => 'shaded', 'label' => 'Shaded', 'description' => 'Gives folder rows a slightly different background.'],
                        ['value' => 'accent', 'label' => 'Accent', 'description' => 'Draws the folder name and values in the accent color.'],
                    ],
                    'value'   => $current,
                ]) ?>"></div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-folder-values">Show Folder Values</strong>
                <span class="settings-row-desc">Folder rows in Folder View show what the files inside them share in the table's columns, with their total size and duration and their newest dates. Off leaves each folder row with its name alone, so the folders stand apart from the files, and Tabularr does not ask for the values. The same switch is in the <?= OptionName::html('Table Options') ?> menu while Folder View shows.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.folder_values', $isBool($val('ui.folder_values') ?? $def('ui.folder_values'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-tree-guide-lines">Tree Guide Lines</strong>
                <span class="settings-row-desc"><?= OptionName::html('Tree View') ?> draws a thin line from each open folder down past its last row. Off draws the tree with indents alone.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.tree_guide_lines', $isBool($val('ui.tree_guide_lines') ?? $def('ui.tree_guide_lines'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-table-thin-scrollbars">Slim Table Scrollbars</strong>
                <span class="settings-row-desc">The media table's scrollbars are drawn slim and in the theme's color. Off gives the table the full-width bar the operating system provides.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.table_thin_scrollbars', $isBool($val('ui.table_thin_scrollbars') ?? $def('ui.table_thin_scrollbars'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-table-row-checkboxes">Row Checkboxes</strong>
                <span class="settings-row-desc">Each row of the media table shows a checkbox, and the header shows a select-all box. When this is off, you select rows by clicking with <?= ViewEscape::escape(CommandKey::current()->label()) ?> or Shift held, and <?= OptionName::html('Quick Select Mode') ?> in the <?= OptionName::html('Table Options') ?> menu of the media table shows the checkboxes until you turn it off.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.table_row_checkboxes', $isBool($val('ui.table_row_checkboxes') ?? $def('ui.table_row_checkboxes'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-table-styled-dividers">Styled Track Dividers</strong>
                <span class="settings-row-desc">A styled divider separates the values of several tracks in one cell, such as AAC | AC3. Turn this off if the table feels slow with a column preset that shows many columns.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.table_styled_dividers', $isBool($val('ui.table_styled_dividers') ?? $def('ui.table_styled_dividers'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-table-auto-expand-columns">Auto-Expand Columns</strong>
                <span class="settings-row-desc">When the table opens, the columns set to Auto or Fit Content fit the first rows, an Auto column up to its maximum width, and they widen to fit the rows that load as you scroll and the files of a folder you open in Tree View. This makes the table open a little more slowly. When this is off, each column opens at the width its column preset sets, and a column you resized by hand keeps that width until the page reloads, you choose another column preset, or the column preset's own width for that column changes.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.table_auto_expand_columns', $isBool($val('ui.table_auto_expand_columns') ?? $def('ui.table_auto_expand_columns'))) ?>
            </div>
        </div>

        <div class="settings-row"<?= $adv('ui.table_pinned_columns') ?>>
            <div class="settings-row-key">
                <strong id="setting-title-ui-table-pinned-columns">Pinned Columns</strong>
                <span class="settings-row-desc">Pinned columns stay in place while the table scrolls sideways. Off lets every column scroll with the rest.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.table_pinned_columns', $isBool($val('ui.table_pinned_columns') ?? $def('ui.table_pinned_columns'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-table-natural-sort">Natural Sorting</strong>
                <span class="settings-row-desc">Numbers in names sort by value, so 9 comes before 10. <i class="<?= Icon::StatusWarning->classes() ?> caveat-icon" aria-hidden="true"></i>Sorting this way makes large libraries load more slowly.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.table_natural_sort', $isBool($val('ui.table_natural_sort') ?? $def('ui.table_natural_sort'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Poster Size</strong>
                <span class="settings-row-desc"><?= OptionName::html('Posters View') ?> of the <?= OptionName::html('Media Table') ?> page draws each title's poster at this size.</span>
            </div>
            <div class="settings-row-value">
                <?php $current = ViewEscape::escape($val('ui.posters_card_size') ?? $def('ui.posters_card_size')); ?>
                <div data-combo="<?= SettingsDropdown::attribute([
                    'name'    => 'ui.posters_card_size',
                    'options' => array_map(static fn(string $size): array => ['value' => $size, 'label' => ucfirst($size)], SettingsRegistry::POSTERS_CARD_SIZES),
                    'value'   => $current,
                ]) ?>"></div>
            </div>
        </div>

    </div>
</section>
