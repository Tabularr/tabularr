<?php
declare(strict_types=1);

use App\Web\Presenters\SettingsUnitChip;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;

/**
 * File Checks section of the Media Table settings page: whether rows show missing or changed
 * files, and when a bulk rename asks first. All variables and closures below are inherited
 * from the page.
 *
 * The two file-checking switches imply each other, so they carry their own actions from
 * app/settings-form rather than the generic `settings.toggle`.
 *
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string): string $def Official default for a config key.
 * @var callable(string, string, string=): (int|string) $bound A registry min/max bound for
 *      a number field, as an int, or the given fallback when the key declares none.
 * @var callable(mixed): bool $isBool Truthy-string test.
 * @var callable(string, bool): string $toggle Renders a toggle control.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
$checkEnabled = $isBool($val('ui.check_file') ?? $def('ui.check_file'));
$autoScanEnabled = $isBool($val('ui.check_file_auto_scan') ?? $def('ui.check_file_auto_scan'));
?>
<section class="settings-section" id="file-checks">
    <?= $sectionHead('file-checks') ?>
    <div class="card">

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-check-file">Check Files on Disk</strong>
                <span class="settings-row-desc">Each row's status lane shows when its file is missing from disk or has changed since the last scan, and fills in a moment after scrolling stops. Each check asks the disk for the file's size and time, which takes longer on a network share.</span>
            </div>
            <div class="settings-row-value">
                <?= ToggleSwitch::setting('ui.check_file', $checkEnabled, ['data-action-change' => 'settings.check-file']) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-check-file-auto-scan">Auto-Scan Folders with Changed Files</strong>
                <span class="settings-row-desc">When the check above finds a missing or changed file, a scan of its folder is queued.</span>
            </div>
            <div class="settings-row-value">
                <?= ToggleSwitch::setting('ui.check_file_auto_scan', $autoScanEnabled, ['data-action-change' => 'settings.check-file-auto-scan']) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Bulk Rename Confirmation Threshold</strong>
                <span class="settings-row-desc">Bulk renaming a folder asks first when the folder and its subfolders hold more than this many files.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="ui.bulk_rename_confirm_threshold"
                           min="<?= $bound('ui.bulk_rename_confirm_threshold', 'min') ?>"
                           max="<?= $bound('ui.bulk_rename_confirm_threshold', 'max') ?>"
                           value="<?= ViewEscape::escape($val('ui.bulk_rename_confirm_threshold') ?? $def('ui.bulk_rename_confirm_threshold')) ?>">
                    <?= SettingsUnitChip::html('files') ?>
                </div>
            </div>
        </div>

    </div>
</section>
