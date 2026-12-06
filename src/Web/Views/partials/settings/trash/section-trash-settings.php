<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Help\HelpTip;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\HelpTipCallout;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsDefaultHint;
use App\Web\Presenters\SettingsUnitChip;
use App\Web\Presenters\ViewEscape;

/**
 * Trash Settings section of the Trash settings page: the directory with the same-drive
 * advice under it, the retention, the size warning, and the Measure Now
 * row that refreshes the sizes the warning reads. `#trash-measure` is the anchor Settings → Status
 * links to. All variables and closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string): string $def Official default for a config key.
 * @var callable(string, string, string=): (int|string) $bound A registry min/max bound for a
 *      number field, as an int, or the given fallback when the key declares none.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
$trashDirHint = SettingsDefaultHint::of('trash_dir', '', 'Inside each library');
?>
<section class="settings-section" id="trash-settings">
    <?= $sectionHead('trash-settings') ?>
    <div class="card">

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Trash Folder</strong>
                <span class="settings-row-desc">Files moved to the trash go here. Blank keeps them in a hidden .trash folder at the top of each library folder, or beside a file outside every library.</span>
                <div class="settings-row-extra">
                    <?php // Always shown, and static. The trash hop is a whole-file copy whenever
                    // the directory and the file's library are on different drives, and
                    // a stat on an offline share hangs the page, so this says what is
                    // always true rather than guessing at this install's case, which makes it
                    // a tip the person can hide.?>
                    <?php if (HelpTipCallout::of($helpTipCallout ?? null)->shows(HelpTip::TrashFolderDrive)): ?>
                    <?= Callout::open(CalloutTone::Info, Icon::StatusInfo, small: true, tip: HelpTip::TrashFolderDrive) ?>
                        <span>With the trash inside each library, moving a file to the trash is usually instant, because the file stays on its drive. A trash folder on a different drive from your media makes every move to the trash a full copy, which is verified and then removed.</span>
                    <?= Callout::close() ?>
                    <?php endif; ?>
                </div>
            </div>
            <div class="settings-row-value">
                <div class="dir-status-wrap">
                    <div class="control-join settings-directory-control" data-directory-control>
                        <div class="control-affix"<?= $trashDirHint->wrapperAttributesHtml ?>>
                            <input type="text" dir="auto" id="trash-dir" class="control control--mono settings-input-path" name="trash_dir"
                                   value="<?= ViewEscape::escape($val('trash_dir') ?? '') ?>"<?= $trashDirHint->inputAttributesHtml ?>
                                   hx-post="/settings/validate-directory" hx-trigger="input changed delay:500ms"
                                   hx-params="trash_dir" hx-target="#trash-dir-status">
                            <?= $trashDirHint->hintHtml ?>
                        </div>
                        <button type="button" class="btn btn--icon control-join__end settings-directory-picker"
                                data-directory-picker hidden
                                aria-label="Choose Trash Folder" data-tooltip="Choose a folder">
                            <i class="<?= Icon::BrowseFolder->classes() ?>" aria-hidden="true"></i>
                        </button>
                    </div>
                    <div id="trash-dir-status" class="dir-status"></div>
                </div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Trash Retention</strong>
                <span class="settings-row-desc">The <?= AppLink::html(SettingsDestination::SystemSchedules, section: 'system-schedules', label: 'Clean Up Tabularr Data') ?> schedule permanently deletes trashed files older than this. 0 keeps them until you delete them.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="tasks.trash.retention_days"
                           min="<?= $bound('tasks.trash.retention_days', 'min') ?>"
                           max="<?= $bound('tasks.trash.retention_days', 'max') ?>"
                           value="<?= ViewEscape::escape($val('tasks.trash.retention_days') ?? $def('tasks.trash.retention_days')) ?>">
                    <?= SettingsUnitChip::html('days') ?>
                </div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Warn Above Size</strong>
                <span class="settings-row-desc">A warning appears on the <?= AppLink::html(SettingsDestination::Status, setting: 'status.health', section: 'health') ?> page and in the top bar once the trash folder passes this size. 0 turns the warning off.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="tasks.trash.size_warning_gb"
                           min="<?= $bound('tasks.trash.size_warning_gb', 'min') ?>"
                           max="<?= $bound('tasks.trash.size_warning_gb', 'max') ?>"
                           value="<?= ViewEscape::escape($val('tasks.trash.size_warning_gb') ?? $def('tasks.trash.size_warning_gb')) ?>">
                    <?= SettingsUnitChip::html('GB') ?>
                </div>
            </div>
        </div>

        <div class="settings-row" id="trash-measure" data-setting-key="trash.measure">
            <div class="settings-row-key">
                <strong>Folder Sizes</strong>
                <span class="settings-row-desc">The size warning and the <?= AppLink::html(SettingsDestination::Status, setting: 'status.health', section: 'health') ?> page read the last measurement. <?= OptionName::html('Measure Now') ?> refreshes it without deleting anything.</span>
                <div id="trash-measure-status" class="dir-status" aria-live="polite"></div>
            </div>
            <div class="settings-row-value">
                <button type="button" class="btn" hx-post="/settings/task-config/measure-folder-sizes"
                        hx-target="#trash-measure-status" hx-swap="innerHTML" hx-disabled-elt="this">
                    <i class="fa-solid fa-ruler" aria-hidden="true"></i> Measure Now
                </button>
            </div>
        </div>

    </div>
</section>
