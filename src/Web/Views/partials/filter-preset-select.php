<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\MediaTable\Presets\AdditionalFiles;
use App\Web\Config\Icon;
use App\Web\Presenters\ViewEscape;

/**
 * The filter preset dropdown.
 *
 * Included inline in the Media Table header toolbar. Renders a combobox that
 * the JS media UI populates client-side from the
 * `window.mediaUiBootstrap.filterPresets` payload. The hidden `<input>` carries
 * the active preset ID so it is submitted with the media-filters form. It also
 * shows a library-scope warning when the selected library conflicts with a
 * library-scoped filter preset, and the Also Show mode menu attached to it.
 *
 * Variables expected from the including scope, the Media Table page:
 *
 * @param array{
 *     filter_preset_id?: string,
 *     q?: string,
 *     temp_filters?: string,
 *     task_result_job_id?: ?int,
 *     work_folder_id?: ?int,
 *     additional_files?: string
 * } $state
 *     Current page state. `filter_preset_id` is the active preset, `additional_files` the Filter
 *     context, and the other keys are the filters that narrow the table outside it.
 *
 * @param array<int, array<string, mixed>> $filterPresets
 *     Saved filter presets (bootstrapped into JS).
 */

$state = $state ?? [];
$filterPresets = $filterPresets ?? [];
$currentId = Cast::toString(is_array($state) ? ($state['filter_preset_id'] ?? '') : '');

// The button names active sources while the menu keeps its no-preset option.
$sourceLabels = [];
foreach (['q' => 'Search', 'temp_filters' => 'Temporary Filters', 'task_result_job_id' => 'Task Results', 'work_folder_id' => 'Work Folder'] as $key => $label) {
    $value = is_array($state) ? trim(Cast::toString($state[$key] ?? '')) : '';
    if ($value === '' || (in_array($key, ['task_result_job_id', 'work_folder_id'], true) && (int) $value <= 0)) {
        continue;
    }
    $sourceLabels[] = $label;
}
$options = [];
$options[] = [
        'value'    => '__none__',
        'label'    => 'No Preset',
        'optClass' => 'combobox-option--system',
];
/** @var array<int, array{id?: string, name?: string}|object> $typed */
$typed = $filterPresets;
usort($typed, function ($a, $b) {
    $aName = is_array($a) ? Cast::toString($a['name'] ?? '') : Cast::toString($a->name ?? '');
    $bName = is_array($b) ? Cast::toString($b['name'] ?? '') : Cast::toString($b->name ?? '');
    return strcasecmp($aName, $bName);
});
$filterPresets = $typed;
foreach ($filterPresets as $preset) {
    $presetId = is_array($preset) ? Cast::toString($preset['id'] ?? '') : Cast::toString($preset->id ?? '');
    if ($presetId === '') {
        continue;
    }
    // A hidden preset is listed only while the table shows it.
    if ($presetId !== $currentId && (is_array($preset) ? ($preset['is_hidden'] ?? false) : ($preset->isHidden ?? false))) {
        continue;
    }
    $presetName = is_array($preset) ? Cast::toString($preset['name'] ?? '') : Cast::toString($preset->name ?? '');
    $presetDescription = is_array($preset) ? Cast::toString($preset['description'] ?? '') : Cast::toString($preset->description ?? '');
    $options[] = [
            'value' => $presetId,
            'label' => $presetName,
    ] + ($presetDescription === '' ? [] : ['description' => $presetDescription]);
}
$knownIds = array_column($options, 'value');
$selectedValue = in_array($currentId, $knownIds, true) ? $currentId : '__none__';
$presetLabel = '';
foreach ($options as $option) {
    if ($option['value'] === $selectedValue && $selectedValue !== '__none__') {
        $presetLabel = $option['label'];
    }
}
$primaryLabel = $presetLabel !== '' ? $presetLabel : ($sourceLabels === [] ? 'Show All' : '');

$comboConfig = [
        'options'      => $options,
        'value'        => $selectedValue,
        'className'    => 'combobox--flat combobox--viewport-menu',
        'icon'         => Icon::BuilderFilter->classes(),
        'title'        => 'Filters',
        'checkmark'    => true,
        'neutralValue' => '__none__',
        'buttonLabel'  => ['primary' => $primaryLabel, 'secondary' => implode(' · ', $sourceLabels)],
        'separators'   => ['__none__'],
        'searchable'   => true,
        'searchAbove'  => 10,
        'searchPlaceholder' => 'Search presets',
        'footerButton' => [
                'label'   => 'Edit Filter Presets…',
                'icon'    => Icon::Options->classes(),
                'action'  => 'builder.open-filter-from-select',
        ],
];

// The Also Show mode menu, which app/filters shows while a filter narrows the table. Matching
// files is the `additional_files` control's empty value, and the menu names it by a value of its own,
// because a combobox reads an empty value as no selection.
$additionalFilesValue = Cast::toString((is_array($state) ? ($state['additional_files'] ?? '') : ''));
$additionalFilesComboConfig = [
        'options'   => AdditionalFiles::menuOptions(),
        'value'     => AdditionalFiles::fromRequestValue($additionalFilesValue)->menuValue(),
        'className' => 'combobox--icon-menu',
        'icon'      => Icon::AdditionalFiles->classes(),
        'ariaLabel' => 'Also Show',
        'checkmark' => true,
        'neutralValue' => AdditionalFiles::MatchingFiles->menuValue(),
];
?>
<?php // The Also Show mode menu is attached to the dropdown's right edge, as one control.?>
<div class="filter-preset-group">
    <div id="filter-preset-combo"
         data-combo="<?= ViewEscape::jsonAttribute($comboConfig) ?>"></div>
    <div id="additional-files-combo" class="filter-preset-additional-files" hidden
         data-combo="<?= ViewEscape::jsonAttribute($additionalFilesComboConfig) ?>"></div>
</div>
<input type="hidden" id="preset-id" name="filter_preset_id"
       value="<?= ViewEscape::escape($selectedValue); ?>">
<?php // Library-scope warning, hidden by default. The media UI reveals it when the selected
// library conflicts with a library-scoped filter preset. See dom.js#filterPresetLibraryWarning.?>
<div id="filter-preset-library-warning" class="filter-preset-library-warning" role="status" hidden
     <?php /* app/presets.js rewrites this on every library or path change, to say which
              scope the preset is pinned to. One spelling, or the two drift apart. */ ?>
     data-tooltip="This filter preset has a Library condition that names other libraries than the ones shown."
     aria-label="This filter preset has a Library condition that names other libraries than the ones shown.">
    <i class="<?= Icon::StatusWarning->classes(); ?>" aria-hidden="true"></i>
</div>
