<?php
declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsDefaultHint;
use App\Web\Presenters\SettingsDropdown;
use App\Web\Presenters\SettingsUnitChip;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\SettingsValueLabels;

/**
 * Navigation section of the Media Table settings page: moving between folders, libraries
 * and paths. All variables and closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val    Stored value for a config key (null when unset).
 * @var callable(string): string        $def    Official default for a config key.
 * @var callable(string, string, string=): (int|string) $bound A registry min/max bound for
 *      a number field, as an int, or the given fallback when the key declares none.
 * @var callable(mixed): bool           $isBool Truthy-string test.
 * @var callable(string, bool): string  $toggle Renders a toggle control.
 * @var callable(string ...): string    $adv    Marks a row advanced (' data-advanced' or '').
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
?>
<section class="settings-section" id="folder-navigation">
    <?= $sectionHead('folder-navigation') ?>
    <div class="card">

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-multiple-library-selection">Multiple Library Selection</strong>
                <span class="settings-row-desc">The library menu lets you select more than one library at a time. When this is off, selecting a library switches to it and closes the menu.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.multiple_library_selection', $isBool($val('ui.multiple_library_selection') ?? $def('ui.multiple_library_selection'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-tree-double-click-navigate">Double Click Navigates into Folder</strong>
                <span class="settings-row-desc">Double-clicking a folder row in <?= OptionName::html('Tree View') ?> opens that folder as the top of the tree. When this is off, a double-click expands or collapses the folder instead.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.tree_double_click_navigate', $isBool($val('ui.tree_double_click_navigate') ?? $def('ui.tree_double_click_navigate'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Title Folder Auto-Expand Depth</strong>
                <span class="settings-row-desc">Going to a title folder in <?= OptionName::html('Tree View') ?> also opens this many levels of its subfolders. 1 opens its immediate subfolders with their files, and 0 opens none.</span>
            </div>
            <div class="settings-row-value">
                <?php $depthHint = SettingsDefaultHint::of(
                    'ui.tree_title_pre_expand_depth',
                    $def('ui.tree_title_pre_expand_depth'),
                ); ?>
                <div class="control-affix control-affix--with-unit"<?= $depthHint->wrapperAttributesHtml ?>>
                    <input type="number" class="control" name="ui.tree_title_pre_expand_depth"
                           min="<?= $bound('ui.tree_title_pre_expand_depth', 'min', '0') ?>"
                           max="<?= $bound('ui.tree_title_pre_expand_depth', 'max', '5') ?>"
                           value="<?= ViewEscape::escape($val('ui.tree_title_pre_expand_depth')) ?>"<?= $depthHint->inputAttributesHtml ?>>
                    <?= $depthHint->hintHtml ?>
                    <?= SettingsUnitChip::html('levels') ?>
                </div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Expand All Row Limit</strong>
                <span class="settings-row-desc"><?= OptionName::html('Expand All') ?> in <?= OptionName::html('Tree View') ?> opens folders until this many rows show. A higher limit opens more folders and takes longer, because the rows arrive in parts of 5,000, one after another.</span>
            </div>
            <div class="settings-row-value">
                <?php $rowLimit = SettingsRegistry::treeExpandAllRows((int) ($val('ui.tree_expand_all_rows') ?? $def('ui.tree_expand_all_rows'))); ?>
                <div data-combo="<?= SettingsDropdown::attribute([
                    'name'    => 'ui.tree_expand_all_rows',
                    'options' => array_map(static fn(int $limit, string $label): array => ['value' => (string) $limit, 'label' => $label], array_keys(SettingsValueLabels::treeExpandAllRows()), SettingsValueLabels::treeExpandAllRows()),
                    'value'   => (string) $rowLimit,
                ]) ?>"></div>
            </div>
        </div>

        <div class="settings-row"<?= $adv('path_nav.recent_paths_max') ?>>
            <div class="settings-row-key">
                <strong>Recent Paths Limit</strong>
                <span class="settings-row-desc">The path bar remembers this many of the folders you visited last, and a new folder pushes out the oldest one.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="path_nav.recent_paths_max"
                           min="<?= $bound('path_nav.recent_paths_max', 'min') ?>"
                           max="<?= $bound('path_nav.recent_paths_max', 'max') ?>"
                           value="<?= ViewEscape::escape($val('path_nav.recent_paths_max')) ?>">
                    <?= SettingsUnitChip::html('paths') ?>
                </div>
            </div>
        </div>

        <div class="settings-row"<?= $adv('path_nav.favorites_max') ?>>
            <div class="settings-row-key">
                <strong>Favorite Paths Limit</strong>
                <span class="settings-row-desc">The path bar holds at most this many favorite folders, and it refuses a new favorite once that many are pinned.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="path_nav.favorites_max"
                           min="<?= $bound('path_nav.favorites_max', 'min') ?>"
                           max="<?= $bound('path_nav.favorites_max', 'max') ?>"
                           value="<?= ViewEscape::escape($val('path_nav.favorites_max')) ?>">
                    <?= SettingsUnitChip::html('paths') ?>
                </div>
            </div>
        </div>

    </div>
</section>
