<?php

declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\ViewEscape;

/**
 * Renders the library menu with the configured selection mode.
 * @param array $libraries List of libraries from the bootstrap payload.
 * @param string[] $activeLibraryIds Currently active library IDs (as int strings).
 * @var bool $multipleLibrarySelection Allows selecting several libraries.
 */
$libraries = $libraries ?? [];
/** @var list<array{id?: int, name?: string}> $libraries */
$activeLibraryIds = $activeLibraryIds ?? [];
/** @var string[] $activeLibraryIds */
$multipleLibrarySelection = $multipleLibrarySelection ?? SettingsRegistry::defaultBool('ui.multiple_library_selection');

// The initial options: the All Libraries sentinel, then libraries sorted by name.
$options = [];
$options[] = [
        'value'    => '__all__',
        'label'    => 'All Libraries',
        'optClass' => 'combobox-option--system',
];
$filtered = $libraries;
usort($filtered, function ($a, $b) {
    $aName = is_array($a) ? ($a['name'] ?? '') : ($a->name ?? '');
    $bName = is_array($b) ? ($b['name'] ?? '') : ($b->name ?? '');
    return strcasecmp((string) $aName, (string) $bName);
});
foreach ($filtered as $library) {
    $libId = Cast::toInt($library['id'] ?? 0);
    if ($libId <= 0) {
        continue;
    }
    $libName = Cast::toString($library['name'] ?? '');
    $options[] = [
            'value' => (string) $libId,
            'label' => $libName,
    ];
}
// All Libraries is the neutral selection in both modes.
$selectedValue = $multipleLibrarySelection
    ? array_values($activeLibraryIds)
    : ($activeLibraryIds[0] ?? '__all__');

$comboConfig = [
        'options'       => $options,
        'value'         => $selectedValue,
        'className'     => 'combobox--flat combobox--viewport-menu',
        'icon'          => Icon::LibraryPreset->classes(),
        'title'         => 'Libraries',
        'ariaLabel'     => 'Libraries',
        'multiSelect'   => $multipleLibrarySelection,
        'checkmark'     => true,
        'closeOnSelect' => !$multipleLibrarySelection,
        'clearValue'    => '__all__',
        'neutralValue'  => '__all__',
        'separators'    => ['__all__'],
        'footerButton'  => [
                'label' => 'Edit Libraries…',
                'icon'  => Icon::Options->classes(),
                'href'  => AppLink::url(SettingsDestination::Libraries),
        ],
];
?>
<div id="library-preset-combo"
     data-combo="<?= ViewEscape::jsonAttribute($comboConfig) ?>"></div>
