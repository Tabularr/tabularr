<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\ViewEscape;

/**
 * The style preset multi-select control for the Media Table header toolbar.
 *
 * Renders a combobox with multi-select checkmarks, because several style presets
 * can be active at once, where the filter and column combos are single-select. It
 * mirrors those combos visually.
 *
 * Variables expected from the including scope:
 * @param array $stylePresets List of saved style presets from the bootstrap payload.
 * @param string[] $activeStylePresetIds Currently active preset IDs.
 */
$stylePresets = $stylePresets ?? [];
/** @var list<array{id?: string, name?: string}> $stylePresets */
$activeStylePresetIds = $activeStylePresetIds ?? [];
/** @var string[] $activeStylePresetIds */

// The initial options: the All and None sentinels, then user presets sorted by name.
$options = [];
$options[] = [
        'value'    => '__all__',
        'label'    => 'All Styles',
        'optClass' => 'combobox-option--system',
];
$options[] = [
        'value' => '__none__',
        'label' => 'None',
];
/** @var array<int, array{id?: string, name?: string}|object> $typed */
$typed = $stylePresets;
usort($typed, function ($a, $b) {
    $aName = is_array($a) ? Cast::toString($a['name'] ?? '') : Cast::toString($a->name ?? '');
    $bName = is_array($b) ? Cast::toString($b['name'] ?? '') : Cast::toString($b->name ?? '');
    return strcasecmp($aName, $bName);
});
foreach ($typed as $preset) {
    $presetId = is_array($preset) ? Cast::toString($preset['id'] ?? '') : Cast::toString($preset->id ?? '');
    if ($presetId === '') {
        continue;
    }
    // A hidden preset is listed only while the table shows it, and All Styles leaves it out.
    $isHidden = (bool) (is_array($preset) ? ($preset['is_hidden'] ?? false) : ($preset->isHidden ?? false));
    if ($isHidden && !in_array($presetId, $activeStylePresetIds, true)) {
        continue;
    }
    $presetName = is_array($preset) ? Cast::toString($preset['name'] ?? '') : Cast::toString($preset->name ?? '');
    $presetDescription = is_array($preset) ? Cast::toString($preset['description'] ?? '') : Cast::toString($preset->description ?? '');
    $options[] = [
            'value' => $presetId,
            'label' => $presetName,
    ] + ($presetDescription === '' ? [] : ['description' => $presetDescription])
        + ($isHidden ? ['badge' => 'Hidden', 'outsideAll' => true] : []);
}
// Initial value: the __all__ sentinel, the active IDs, or an empty array, which shows None.
$selectedValue = !empty($activeStylePresetIds) ? array_values($activeStylePresetIds) : [];
// A lone __all__ stays the sentinel, and otherwise it is filtered out.
if ($selectedValue === ['__all__']) {
    // The sentinel stands alone.
} elseif (in_array('__all__', $selectedValue, true)) {
    $selectedValue = array_values(array_filter($selectedValue, static fn(string $id): bool => $id !== '__all__'));
}

$comboConfig = [
        'options'       => $options,
        'value'         => $selectedValue,
        'className'     => 'combobox--flat combobox--viewport-menu',
        'icon'          => Icon::BuilderStyle->classes(),
        'title'         => 'Styles',
        'ariaLabel'     => 'Styles',
        'multiSelect'   => true,
        'checkmark'     => true,
        'closeOnSelect' => false,
        'clearValue'    => '__none__',
        'separators'    => ['__all__', '__none__'],
        'searchable'    => true,
        'searchAbove'   => 10,
        'searchPlaceholder' => 'Search presets',
        'footerButton'  => [
                'label'   => 'Edit Style Presets…',
                'icon'    => Icon::Options->classes(),
                'action'  => 'builder.open-style-from-select',
        ],
];
?>
<div id="style-preset-combo"
     data-combo="<?= ViewEscape::jsonAttribute($comboConfig) ?>"></div>
<input type="hidden" id="style-preset-ids" name="style_preset_ids"
       value="<?= ViewEscape::escape(implode(',', $selectedValue)); ?>">
