<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\OptionName;

/**
 * Performance section of the Database settings page: the library cache size. Its one
 * row is advanced, so the section goes with the Show Advanced switch. All variables and
 * closures below are inherited from the page.
 *
 * The cache size is the page's automatic field. `'name' => 'library_cache_size_mb'` is
 * spelled at the call site because `SettingsPageTest` proves the key is rendered by
 * scanning this file for that spelling, and the partial it includes is not scanned.
 *
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string, string, string=): (int|string) $bound A registry min/max bound for a
 *      number field, as an int, or the given fallback when the key declares none.
 * @var callable(string ...): string $adv Marks a row advanced (' data-advanced' or '').
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var array<string, array{isAuto: bool, resolved: ?\App\Config\Automatic\AutomaticValue, manualValue: string}> $automatic
 */
$cacheState = $automatic['library_cache_size_mb']
        ?? ['isAuto' => false, 'resolved' => null, 'manualValue' => Cast::toString($val('library_cache_size_mb') ?? '')];
$autoField = [
        'name' => 'library_cache_size_mb',
        'value' => $cacheState['manualValue'],
        'isAuto' => $cacheState['isAuto'],
        'resolved' => $cacheState['resolved'],
        'min' => $bound('library_cache_size_mb', 'min'),
        'max' => $bound('library_cache_size_mb', 'max'),
        'unit' => 'MB',
];
?>
<section class="settings-section" id="performance"<?= $adv('library_cache_size_mb') ?>>
    <?= $sectionHead('performance') ?>
    <div class="card">

        <div class="settings-row"<?= $adv('library_cache_size_mb') ?>>
            <div class="settings-row-key">
                <strong>Library Cache Size</strong>
                <span class="settings-row-desc">Each process may use this much memory to cache database pages. <span
                            class="option-name">Automatic</span> sizes it from this computer's memory, and with 4 GB of memory or more it holds every database page that <?= OptionName::html('Folder View') ?> was measured to read. A change takes effect after Tabularr restarts.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <?php include __DIR__ . '/../../_automatic-number-field.php'; ?>
            </div>
        </div>

    </div>
</section>
