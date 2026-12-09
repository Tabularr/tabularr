<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\MediaTable\Fields\MediaTableMetadata;
use App\Web\Config\Icon;
use App\Web\Presenters\ViewEscape;

/**
 * The column preset dropdown.
 *
 * Included inline in the Media Table header toolbar. Renders a combobox that
 * the JS media UI populates client-side from the
 * `window.mediaUiBootstrap.columnPresets` payload. The hidden `<input>` carries
 * the active preset ID so it is submitted with the media-filters form.
 *
 * Variables expected from the including scope, the Media Table page:
 *
 * @param array{
 *     column_preset_id?: string
 * } $state
 *     Current page state. `column_preset_id` is the active preset.
 *
 * @param array<int, array<string, mixed>> $columnPresets
 *     Saved column presets (bootstrapped into JS).
 */

$state = $state ?? [];
$columnPresets = $columnPresets ?? [];
$currentId = Cast::toString(is_array($state) ? ($state['column_preset_id'] ?? '') : '');

// The initial options: the built-in presets, then user presets sorted by name. No row of
// ui_presets stands for a built-in one.
$options = [];
foreach (MediaTableMetadata::BUILT_IN_COLUMN_PRESETS as $builtInId => $builtInName) {
    $options[] = [
            'value'    => $builtInId,
            'label'    => $builtInName,
            'optClass' => 'combobox-option--system',
    ];
}
/** @var array<int, array{id?: string, name?: string}|object> $typed */
$typed = $columnPresets;
usort($typed, function ($a, $b) {
    $aName = is_array($a) ? Cast::toString($a['name'] ?? '') : Cast::toString($a->name ?? '');
    $bName = is_array($b) ? Cast::toString($b['name'] ?? '') : Cast::toString($b->name ?? '');
    return strcasecmp($aName, $bName);
});
$columnPresets = $typed;
foreach ($columnPresets as $preset) {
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
$selectedValue = $currentId !== '' ? $currentId : '__none__';

$comboConfig = [
        'options'      => $options,
        'value'        => $selectedValue,
        'className'    => 'combobox--flat combobox--viewport-menu',
        'icon'         => Icon::BuilderColumns->classes(),
        'title'        => 'Columns',
        'ariaLabel'    => 'Columns',
        'checkmark'    => true,
        'separators'   => [MediaTableMetadata::SIMPLE_COLUMN_PRESET_ID],
        'searchable'   => true,
        'searchAbove'  => 10,
        'searchPlaceholder' => 'Search presets',
        'footerButton' => [
                'label'   => 'Edit Column Presets…',
                'icon'    => Icon::Options->classes(),
                'action'  => 'builder.open-column-from-select',
        ],
];
?>
<div id="column-preset-combo"
     data-combo="<?= ViewEscape::jsonAttribute($comboConfig) ?>"></div>
<input type="hidden" id="column-preset-id" name="column_preset_id"
       value="<?= ViewEscape::escape($selectedValue); ?>">
