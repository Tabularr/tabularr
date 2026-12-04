<?php
declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\SettingsUnitChip;
use App\Web\Presenters\ViewEscape;

/**
 * Safety section of the Scanning settings page: the guard that stops a scan marking too
 * much of the library deleted. Its one row is advanced, so the section goes with the
 * Show advanced switch. All variables and closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string): string $def Official default for a config key.
 * @var callable(string, string, string=): (int|string) $bound A registry min/max bound for a
 *      number field, as an int, or the given fallback when the key declares none.
 * @var callable(string ...): string $adv Marks a row advanced (' data-advanced' or '').
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
?>
<section class="settings-section" id="safety"<?= $adv('library.bulk_delete_guard_percent') ?>>
    <?= $sectionHead('safety') ?>
    <div class="card">

        <div class="settings-row"<?= $adv('library.bulk_delete_guard_percent') ?>>
            <div class="settings-row-key">
                <strong>Bulk Delete Guard</strong>
                <span class="settings-row-desc">A scan that would mark more than this percentage of your files as missing stops, and the <?= AppLink::html(SettingsDestination::Status, setting: 'status.health', section: 'health') ?> page shows the stopped scan until a later scan settles it. An automatic scan also counts the files that other automatic scans marked missing in the last 24 hours, when its own files and theirs come to more than <?= SettingsRegistry::BULK_DELETE_GUARD_SUM_MIN_FILES ?> files in all. A scan you start counts only the files it marks itself. A config.json that would remove more files at startup is not applied, and that page shows it too. 100 turns the guard off.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="library.bulk_delete_guard_percent"
                           min="<?= $bound('library.bulk_delete_guard_percent', 'min') ?>"
                           max="<?= $bound('library.bulk_delete_guard_percent', 'max') ?>"
                           value="<?= ViewEscape::escape($val('library.bulk_delete_guard_percent') ?? $def('library.bulk_delete_guard_percent')) ?>">
                    <?= SettingsUnitChip::html('percent') ?>
                </div>
            </div>
        </div>

    </div>
</section>
