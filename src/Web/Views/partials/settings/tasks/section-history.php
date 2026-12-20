<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsDropdown;
use App\Web\Presenters\SettingsUnitChip;
use App\Web\Presenters\ViewEscape;

/**
 * Task History section of the Tasks settings page: what the history stores and how
 * long task results, task records, and replaced files' MediaInfo are kept. All variables and closures below are
 * inherited from the page.
 *
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string): string $def Official default for a config key.
 * @var callable(string, string, string=): (int|string) $bound A registry min/max bound for a
 *      number field, as an int, or the given fallback when the key declares none.
 * @var callable(mixed): bool $isBool Truthy-string test.
 * @var callable(string, bool): string $toggle Renders a toggle control.
 * @var callable(string ...): string $adv Marks a row advanced (' data-advanced' or '').
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var list<array{value: string, label: string}> $logLevelOptions
 */
?>
<section class="settings-section" id="history">
    <?= $sectionHead('history') ?>
    <div class="card">

        <div class="settings-row"<?= $adv('task_log_level') ?>>
            <div class="settings-row-key">
                <strong>History Log Level</strong>
                <span class="settings-row-desc">The task history stores messages at this level and above. The log files follow a level of their own, <?= OptionName::html('Minimum Log Level') ?> on the <?= AppLink::html(SettingsDestination::Logs, setting: 'minimum_log_level', section: 'log-settings') ?> page.</span>
            </div>
            <div class="settings-row-value">
                <div data-combo="<?= SettingsDropdown::attribute([
                        "name" => "task_log_level",
                        "options" => $logLevelOptions,
                        "value" => Cast::toString($val('task_log_level') ?? $def('task_log_level')),
                ]) ?>"></div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-tasks-prune-enabled">Prune Old Task Results</strong>
                <span class="settings-row-desc">Old task results are cleared on a schedule. The files themselves are never touched.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('tasks.prune.enabled', $isBool($val('tasks.prune.enabled') ?? $def('tasks.prune.enabled'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Task Result Retention</strong>
                <span class="settings-row-desc">A finished task's results, logs, and file list are cleared after this many days, and <span class="option-name">Undo Rename</span> goes with them. The files themselves are never touched, and file history keeps every change.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="tasks.prune.age_days"
                           min="<?= $bound('tasks.prune.age_days', 'min') ?>"
                           max="<?= $bound('tasks.prune.age_days', 'max') ?>"
                           value="<?= ViewEscape::escape($val('tasks.prune.age_days') ?? $def('tasks.prune.age_days')) ?>">
                    <?= SettingsUnitChip::html('days') ?>
                </div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Skipped and Unchanged Task Results</strong>
                <span class="settings-row-desc">A finished task's list of files it skipped or left unchanged is cleared after this many days. The files themselves are never touched, and the task's counts stay.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="tasks.prune.noop_age_days"
                           min="<?= $bound('tasks.prune.noop_age_days', 'min') ?>"
                           max="<?= $bound('tasks.prune.noop_age_days', 'max') ?>"
                           value="<?= ViewEscape::escape($val('tasks.prune.noop_age_days') ?? $def('tasks.prune.noop_age_days')) ?>">
                    <?= SettingsUnitChip::html('days') ?>
                </div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-jobs-prune-enabled">Prune Old Task Records</strong>
                <span class="settings-row-desc">The record of a long-finished task is removed. A running task is never touched.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('jobs.prune.enabled', $isBool($val('jobs.prune.enabled') ?? $def('jobs.prune.enabled'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Task Record Retention</strong>
                <span class="settings-row-desc">A task record that finished more than this many days ago is removed, and one whose output waits in <?= OptionName::html('Staged Files') ?> or can return there is kept. It cannot be shorter than <span class="option-name">Task Result Retention</span>.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="jobs.prune.age_days"
                           min="<?= $bound('jobs.prune.age_days', 'min') ?>"
                           max="<?= $bound('jobs.prune.age_days', 'max') ?>"
                           value="<?= ViewEscape::escape($val('jobs.prune.age_days') ?? $def('jobs.prune.age_days')) ?>">
                    <?= SettingsUnitChip::html('days') ?>
                </div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>MediaInfo History</strong>
                <span class="settings-row-desc">Keeps the tracks and key fields of a replaced file for this many days, so its versions can be compared after the original leaves the trash. 0 keeps none.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="history.mediainfo_retention_days"
                           min="<?= $bound('history.mediainfo_retention_days', 'min') ?>"
                           max="<?= $bound('history.mediainfo_retention_days', 'max') ?>"
                           value="<?= ViewEscape::escape($val('history.mediainfo_retention_days') ?? $def('history.mediainfo_retention_days')) ?>">
                    <?= SettingsUnitChip::html('days') ?>
                </div>
            </div>
        </div>

    </div>
</section>
