<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\MediaTable\Fields\MediaTableMetadata;
use App\Web\Presenters\DefaultSortFields;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsDropdown;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;

/**
 * Defaults section of the Media Table settings page: what the page opens with.
 * All variables and closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val    Stored value for a config key (null when unset).
 * @var callable(string): string        $def    Official default for a config key.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var list<\App\MediaTable\Presets\UiPreset>  $columnPresets
 * @var list<\App\MediaTable\Presets\UiPreset>  $filterPresets
 * @var list<\App\MediaTable\Presets\UiPreset>  $stylePresets
 * @var list<array{id?: int|string, name?: string}> $libraries
 * @var array<string, bool>             $listsRead Whether each of those lists was read, by `column`,
 *      `filter`, `style`, and `library`. A list that was not read names nothing as gone, because a save
 *      sends every row and would write another default over the one it only failed to find.
 */
$listRead = static fn(string $list): bool => ($listsRead ?? [])[$list] ?? true;

// The line under a row whose list was not read, which says why the row names no preset or library.
$unreadNote = static fn(string $list, string $what): string => $listRead($list)
    ? ''
    : InlineStatus::html('The ' . $what . ' could not be read. Your default is kept. Reload the page to try again.', StatusTone::Warning, small: true);

/**
 * The options of a row with the stored default among them. While its list was not read, the default
 * is named as the person's own, because its ID means nothing to them.
 *
 * @param list<array<string, mixed>> $options
 * @return list<array<string, mixed>>
 */
$withStoredDefault = static function (string $list, string $stored, array $options) use ($listRead): array {
    if ($listRead($list)) {
        return $options;
    }
    $unnamed = array_values(array_diff(array_filter(array_map(trim(...), explode(',', $stored)), static fn(string $id): bool => $id !== ''), array_map(static fn(mixed $value): string => Cast::toString($value), array_column($options, 'value'))));
    foreach ($unnamed as $index => $id) {
        $options[] = ['value' => $id, 'label' => count($unnamed) === 1 ? 'Your Default' : 'Your Default ' . ($index + 1)];
    }

    return $options;
};
?>
<section class="settings-section" id="defaults">
    <?= $sectionHead('defaults') ?>
    <div class="card">

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Default Sort Field</strong>
                <span class="settings-row-desc">The media table sorts by this field when the column preset sets no sort of its own.</span>
            </div>
            <div class="settings-row-value">
                <?php $current = ViewEscape::escape($val('ui.default_sort_field') ?? $def('ui.default_sort_field')); ?>
                <div data-combo="<?= SettingsDropdown::attribute(["name" => "ui.default_sort_field", "options" => DefaultSortFields::options(), "value" => $current]) ?>"></div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Default Sort Direction</strong>
                <span class="settings-row-desc">The media table sorts by <?= OptionName::html('Default Sort Field') ?> in this direction. <?= OptionName::html('Ascending') ?> puts A before Z and the oldest date first, and <?= OptionName::html('Descending') ?> puts Z before A and the newest date first.</span>
            </div>
            <div class="settings-row-value">
                <?php $current = ViewEscape::escape($val('ui.default_sort_direction') ?? $def('ui.default_sort_direction')); ?>
                <div data-combo="<?= SettingsDropdown::attribute(["name" => "ui.default_sort_direction", "options" => [["value" => "asc", "label" => "Ascending"], ["value" => "desc", "label" => "Descending"]], "value" => $current]) ?>"></div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Default Panel Visibility</strong>
                <span class="settings-row-desc">The media panel is shown or hidden when the <?= OptionName::html('Media Table') ?> opens. <?= OptionName::html('Last Used') ?> remembers your last choice across sessions.</span>
            </div>
            <div class="settings-row-value">
                <?php $current = ViewEscape::escape($val('ui.default_header_visibility') ?? $def('ui.default_header_visibility')); ?>
                <div data-combo="<?= SettingsDropdown::attribute(["name" => "ui.default_header_visibility", "options" => [["value" => "last_used", "label" => "Last Used", "optClass" => "combobox-option--sentinel"], ["value" => "show", "label" => "Show"], ["value" => "hide", "label" => "Hide"]], "value" => $current]) ?>"></div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Default View Mode</strong>
                <span class="settings-row-desc">The <?= OptionName::html('Media Table') ?> opens in this view.</span>
            </div>
            <div class="settings-row-value">
                <?php $current = ViewEscape::escape($val('ui.default_view_mode') ?? $def('ui.default_view_mode')); ?>
                <div data-combo="<?= SettingsDropdown::attribute([
                    "name" => "ui.default_view_mode",
                    "options" => [
                        ["value" => "last_used", "label" => "Last Used", "description" => 'Remembers your last choice across sessions.', "optClass" => "combobox-option--sentinel"],
                        ["value" => "flat", "label" => "Flat View", "description" => 'Shows every file in one list.'],
                        ["value" => "folder", "label" => "Folder View", "description" => 'Groups the files under their folders.'],
                        ["value" => "tree", "label" => "Tree View", "description" => 'Shows the folder hierarchy.'],
                        ["value" => "posters", "label" => "Posters View", "description" => 'Shows each title as a poster.'],
                    ],
                    "value" => $current,
                ]) ?>"></div>
            </div>
        </div>

        <?php
        // Multi-select through the shared combobox, like the Media Table's own Styles and
        // Libraries pickers (partials/style-preset-select.php, partials/library-preset-select.php).
        //
        // The stored value is one string with three shapes: a sentinel ("last_used" or
        // "__all__"), "" for none, or a comma-joined id list. The component's own hidden input
        // reproduces all three, because a separator value commits exclusively, `clearValue`
        // commits empty, and ids join with commas.
        //
        // A hidden preset can be a default, so the three preset lists keep them, last.
        $byShownThenName = static fn(array $a, array $b): int => (isset($a['group']) <=> isset($b['group'])) ?: strcasecmp(Cast::toString($a['label'] ?? ''), Cast::toString($b['label'] ?? ''));
        $styleOptions = [
            ["value" => "last_used", "label" => "Last Used"],
            ["value" => "__all__", "label" => "All Styles"],
            ["value" => "__none__", "label" => "None"],
        ];
        $userStylePresets = [];
        foreach ($stylePresets as $preset) {
            $pid = Cast::toString($preset->id);
            $pname = Cast::toString($preset->name);
            if ($pid !== '') {
                $userStylePresets[] = ["value" => $pid, "label" => $pname] + ($preset->isHidden ? ["group" => "Hidden", "outsideAll" => true] : []);
            }
        }
        usort($userStylePresets, $byShownThenName);
        foreach ($userStylePresets as $p) {
            $styleOptions[] = $p;
        }
        $currentStyleVal = Cast::toString($val('ui.default_style_presets') ?? $def('ui.default_style_presets'));
        // The default can name a preset that is gone. It turns nothing on, so it is left out.
        if ($listRead('style') && !in_array($currentStyleVal, ['', 'last_used', '__all__', '__none__'], true)) {
            $known = array_intersect(array_map(trim(...), explode(',', $currentStyleVal)), array_column($userStylePresets, 'value'));
            $currentStyleVal = $known === [] ? '__none__' : implode(',', $known);
        }
        ?>
        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Default Style Presets</strong>
                <span class="settings-row-desc">These style presets are on when the <?= OptionName::html('Media Table') ?> opens. <?= OptionName::html('All Styles') ?> turns on every preset that is not hidden, and <?= OptionName::html('Last Used') ?> remembers your last selection.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <div data-combo="<?= SettingsDropdown::attribute([
                    "name" => "ui.default_style_presets",
                    "options" => $withStoredDefault('style', $currentStyleVal, $styleOptions),
                    "value" => $currentStyleVal,
                    "multiSelect" => true,
                    "checkmark" => true,
                    "closeOnSelect" => false,
                    "clearValue" => "__none__",
                    "allValue" => "__all__",
                    "separators" => ["__all__", "last_used", "__none__"],
                ]) ?>"></div>
                <?= $unreadNote('style', 'style presets') ?>
            </div>
        </div>

        <?php
        $colOptions = [["value" => "last_used", "label" => "Last Used", "optClass" => "combobox-option--sentinel"]];
        foreach (MediaTableMetadata::BUILT_IN_COLUMN_PRESETS as $builtInId => $builtInName) {
            $colOptions[] = ['value' => $builtInId, 'label' => $builtInName, 'optClass' => 'combobox-option--sentinel'];
        }
        $userColPresets = [];
        foreach ($columnPresets as $preset) {
            $pid = Cast::toString($preset->id);
            $pname = Cast::toString($preset->name);
            if ($pid !== '') {
                $userColPresets[] = ["value" => $pid, "label" => $pname] + ($preset->isHidden ? ["group" => "Hidden"] : []);
            }
        }
        usort($userColPresets, $byShownThenName);
        foreach ($userColPresets as $p) {
            $colOptions[] = $p;
        }
        ?>
        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Default Column Preset</strong>
                <span class="settings-row-desc">The <?= OptionName::html('Media Table') ?> opens with this column preset. <?= OptionName::html('Built-In Columns') ?> is the set of columns Tabularr comes with, and <?= OptionName::html('Last Used') ?> remembers your last choice across sessions.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <?php
                $current = Cast::toString($val('ui.default_column_preset') ?? $def('ui.default_column_preset'));
                // The default can name a preset that is gone, and the Media Table then opens with no preset.
                $current = !$listRead('column') || in_array($current, array_column($colOptions, 'value'), true) ? $current : '__none__';
                ?>
                <div data-combo="<?= SettingsDropdown::attribute(["name" => "ui.default_column_preset", "options" => $withStoredDefault('column', $current, $colOptions), "value" => $current]) ?>"></div>
                <?= $unreadNote('column', 'column presets') ?>
            </div>
        </div>

        <?php
        $filtOptions = [["value" => "last_used", "label" => "Last Used", "optClass" => "combobox-option--sentinel"], ["value" => "__none__", "label" => "No Preset", "optClass" => "combobox-option--sentinel"]];
        $userFiltPresets = [];
        foreach ($filterPresets as $preset) {
            $pid = Cast::toString($preset->id);
            $pname = Cast::toString($preset->name);
            if ($pid !== '') {
                $userFiltPresets[] = ["value" => $pid, "label" => $pname] + ($preset->isHidden ? ["group" => "Hidden"] : []);
            }
        }
        usort($userFiltPresets, $byShownThenName);
        foreach ($userFiltPresets as $p) {
            $filtOptions[] = $p;
        }
        ?>
        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Default Filter Preset</strong>
                <span class="settings-row-desc">The <?= OptionName::html('Media Table') ?> opens with this filter preset. <?= OptionName::html('Last Used') ?> remembers your last choice across sessions.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <?php
                $current = Cast::toString($val('ui.default_filter_preset') ?? $def('ui.default_filter_preset'));
                // The default can name a preset that is gone, and the Media Table then opens with no preset.
                $current = !$listRead('filter') || in_array($current, array_column($filtOptions, 'value'), true) ? $current : '__none__';
                ?>
                <div data-combo="<?= SettingsDropdown::attribute(["name" => "ui.default_filter_preset", "options" => $withStoredDefault('filter', $current, $filtOptions), "value" => $current]) ?>"></div>
                <?= $unreadNote('filter', 'filter presets') ?>
            </div>
        </div>

        <?php
        $libOptions = [["value" => "last_used", "label" => "Last Used"], ["value" => "__all__", "label" => "All Libraries"]];
        $userLibOptions = [];
        foreach ($libraries as $lib) {
            $lid = Cast::toString($lib['id'] ?? '');
            $lname = Cast::toString($lib['name'] ?? '');
            if ($lid !== '') {
                $userLibOptions[] = ["value" => $lid, "label" => $lname];
            }
        }
        usort($userLibOptions, static fn(array $a, array $b): int => strcasecmp($a['label'], $b['label']));
        foreach ($userLibOptions as $p) {
            $libOptions[] = $p;
        }
        $currentLibVal = Cast::toString($val('ui.default_library') ?? $def('ui.default_library'));
        // The default can name a library that is gone. The Media Table leaves it out, and shows every
        // library when none is left.
        $currentLibVal = $currentLibVal === '__none__' ? '__all__' : $currentLibVal;
        if ($listRead('library') && !in_array($currentLibVal, ['', 'last_used', '__all__'], true)) {
            $known = array_intersect(array_map(trim(...), explode(',', $currentLibVal)), array_column($userLibOptions, 'value'));
            $currentLibVal = $known === [] ? '__all__' : implode(',', $known);
        }
        ?>
        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Default Library</strong>
                <span class="settings-row-desc">The <?= OptionName::html('Media Table') ?> opens with these libraries selected. <?= OptionName::html('Last Used') ?> remembers your last selection across sessions.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <?php
                // "All Libraries" is both the clear sentinel and the "everything" sentinel: the
                // stored value for it is "", which is what `clearValue` commits, and it is what
                // a full manual selection consolidates back to. `allValue` has to say so,
                // because the fallback would otherwise pick "last_used", the first other
                // separator.
                ?>
                <div data-combo="<?= SettingsDropdown::attribute([
                    "name" => "ui.default_library",
                    "options" => $withStoredDefault('library', $currentLibVal, $libOptions),
                    "value" => $currentLibVal,
                    "multiSelect" => true,
                    "checkmark" => true,
                    "closeOnSelect" => false,
                    "clearValue" => "__all__",
                    "allValue" => "__all__",
                    "separators" => ["__all__", "last_used"],
                ]) ?>"></div>
                <?= $unreadNote('library', 'libraries') ?>
            </div>
        </div>

    </div>
</section>
