<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\SettingsDefaultHint;
use App\Web\Presenters\SettingsUnitChip;
use App\Web\Presenters\ViewEscape;

/**
 * Backup Settings section of the Backups settings page: the directory, the retention
 * count, compression, the safety backup before a restore, and the library list that can
 * follow each backup. All variables and closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val    Stored value for a config key (null when unset).
 * @var callable(string): string        $def    Official default for a config key.
 * @var callable(string, string, string=): (int|string) $bound A registry min/max bound for a
 *      number field, as an int, or the given fallback when the key declares none.
 * @var callable(mixed): bool           $isBool Truthy-string test.
 * @var callable(string, bool): string  $toggle Renders a toggle control.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var string $backupDirDefault Where a blank backup directory resolves to on this install.
 */
$backupDirHint = SettingsDefaultHint::of(
    'db_backup_dir',
    $backupDirDefault,
    // Resolves against this install's data root, which differs between two checkouts.
    environmentDerived: true,
);
?>
<section class="settings-section" id="backup-settings">
    <?= $sectionHead('backup-settings') ?>
    <div class="card">

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Backup Folder</strong>
                <span class="settings-row-desc">Database backups are written here. Blank uses the backups folder under the data root.</span>
            </div>
            <div class="settings-row-value">
                <div class="dir-status-wrap">
                    <div class="control-join settings-directory-control" data-directory-control>
                        <div class="control-affix"<?= $backupDirHint->wrapperAttributesHtml ?>>
                            <input type="text" dir="auto" id="db-backup-dir" class="control control--mono settings-input-path" name="db_backup_dir"
                                   value="<?= ViewEscape::escape($val('db_backup_dir') ?? '') ?>"<?= $backupDirHint->inputAttributesHtml ?>
                                   hx-post="/settings/validate-directory" hx-trigger="input changed delay:500ms"
                                   hx-params="db_backup_dir" hx-target="#db-backup-dir-status">
                            <?= $backupDirHint->hintHtml ?>
                        </div>
                        <button type="button" class="btn btn--icon control-join__end settings-directory-picker"
                                data-directory-picker hidden
                                aria-label="Choose Backup Folder" data-tooltip="Choose a folder">
                            <i class="<?= Icon::BrowseFolder->classes() ?>" aria-hidden="true"></i>
                        </button>
                    </div>
                    <div id="db-backup-dir-status" class="dir-status"></div>
                </div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Retention Count</strong>
                <span class="settings-row-desc">Once there are more backups than this, each new backup deletes the oldest one. It never deletes a file that another program wrote. 0 keeps every backup. The newest backup made before an update is kept outside this count, marked Kept, until the next update makes another, because an older version of Tabularr offers to restore it when you go back.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="backups.retention_count"
                           min="<?= $bound('backups.retention_count', 'min') ?>"
                           max="<?= $bound('backups.retention_count', 'max') ?>"
                           value="<?= ViewEscape::escape($val('backups.retention_count') ?? $def('backups.retention_count')) ?>">
                    <?= SettingsUnitChip::html('backups') ?>
                </div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-backups-compress">Compress Backups</strong>
                <span class="settings-row-desc">Each backup is stored as .db.gz, about a quarter of the original size. A restore decompresses it.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('backups.compress', $isBool($val('backups.compress') ?? $def('backups.compress'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-backups-auto-backup-before-restore">Backup Before Restore</strong>
                <span class="settings-row-desc">A backup is created before a restore, so the restore can be undone. A restore stops when that backup fails.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('backups.auto_backup_before_restore', $isBool($val('backups.auto_backup_before_restore') ?? $def('backups.auto_backup_before_restore'))) ?>
            </div>
        </div>

    </div>
</section>
