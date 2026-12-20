<?php
declare(strict_types=1);

use App\Config\Cli\FinishedOutput;
use App\Core\Utils\Cast;
use App\Tasks\Execution\Models\MasterOptions;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsDropdown;
use App\Web\Presenters\SettingsUnitChip;
use App\Web\Presenters\TaskOptionValues;
use App\Web\Presenters\ViewEscape;

/**
 * Default Run Options section of the Tasks settings page: what a run does unless the
 * person starting it says otherwise. All variables and closures below are inherited
 * from the page.
 *
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string): string $def Official default for a config key.
 * @var callable(string, string, string=): (int|string) $bound A registry min/max bound for a
 *      number field, as an int, or the given fallback when the key declares none.
 * @var callable(mixed): bool $isBool Truthy-string test.
 * @var callable(string, bool): string $toggle Renders a toggle control.
 * @var callable(string ...): string $adv Marks a row advanced (' data-advanced' or '').
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var array<string, \App\Tasks\Execution\Models\TaskDefinition> $taskDefinitions Every task, for the lists of each task's value.
 */
?>
<section class="settings-section" id="run-options" data-setting-key="tasks.defaults">
    <?= $sectionHead('run-options') ?>
    <div class="card">

        <div class="settings-row settings-row--align-start">
            <div class="settings-row-key">
                <strong id="setting-title-tasks-default-check-file-use">Skip Files in Use</strong>
                <?php $taskDefaultKey = 'check_file_use'; ?>
                <?php $optionValues = TaskOptionValues::of($taskDefaultKey, $taskDefinitions, $isBool($val('tasks.default_check_file_use') ?? $def('tasks.default_check_file_use'))); ?>
                <span class="settings-row-desc">A file in use, such as one still being written or played, is skipped, using the checks in the <?= OptionName::html('File Use Checks') ?> section below. <?= $optionValues->countsHtml() ?></span>
                <?php include __DIR__ . '/task-option-values.php'; ?>
            </div>
            <div class="settings-row-value">
                <?= $toggle('tasks.default_check_file_use', $isBool($val('tasks.default_check_file_use') ?? $def('tasks.default_check_file_use'))) ?>
            </div>
        </div>

        <div class="settings-row settings-row--align-start">
            <div class="settings-row-key">
                <strong id="setting-title-tasks-default-skip-processed">Skip Processed Files</strong>
                <?php $taskDefaultKey = 'skip_processed'; ?>
                <?php $optionValues = TaskOptionValues::of($taskDefaultKey, $taskDefinitions, $isBool($val('tasks.default_skip_processed') ?? $def('tasks.default_skip_processed'))); ?>
                <span class="settings-row-desc">A file the task has already processed is skipped. <?= $optionValues->countsHtml() ?></span>
                <?php include __DIR__ . '/task-option-values.php'; ?>
            </div>
            <div class="settings-row-value">
                <?= $toggle('tasks.default_skip_processed', $isBool($val('tasks.default_skip_processed') ?? $def('tasks.default_skip_processed'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-tasks-default-rename-in-media-manager">Rename in Media Managers</strong>
                <span class="settings-row-desc">After Sonarr or Radarr rescans, the files a task changed are renamed to the names Sonarr or Radarr suggests. The renaming happens only when <span
                            class="option-name">Ask Connections to Rescan</span> is on.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('tasks.default_rename_in_media_manager', $isBool($val('tasks.default_rename_in_media_manager') ?? $def('tasks.default_rename_in_media_manager'))) ?>
            </div>
        </div>



        <div class="settings-row settings-row--align-start">
            <div class="settings-row-key">
                <strong id="setting-title-tasks-default-finished-output">Finished Output</strong>
                <?php $taskDefaultKey = FinishedOutput::OPTION; ?>
                <?php $finishedOutput = FinishedOutput::fromStored($val('tasks.default_finished_output') ?? $def('tasks.default_finished_output')) ?? FinishedOutput::registered(); ?>
                <?php $optionValues = TaskOptionValues::ofChoice($taskDefaultKey, $taskDefinitions, $finishedOutput->value, FinishedOutput::CHOICES, [FinishedOutput::AlwaysWait->value]); ?>
                <span class="settings-row-desc">Install puts a verified output in place of the original at once. Always Wait keeps it in <?= OptionName::html('Staged Files') ?> until you accept or reject it, and Wait When Unsure keeps only an output the task is unsure of. A staged video takes its disk space twice until it is accepted, and a scheduled run that waits installs nothing until you come back. <?= $optionValues->countsHtml() ?></span>
                <?php include __DIR__ . '/task-option-values.php'; ?>
            </div>
            <div class="settings-row-value">
                <div data-combo="<?= SettingsDropdown::attribute([
                        "name" => "tasks.default_finished_output",
                        "options" => FinishedOutput::CHOICES,
                        "value" => $finishedOutput->value,
                        "ariaLabel" => "Finished Output",
                ]) ?>"></div>
            </div>
        </div>

        <div class="settings-row"<?= $adv('tasks.default_delay_seconds') ?>>
            <div class="settings-row-key">
                <strong>Delay Between Files</strong>
                <span class="settings-row-desc">The run pauses this long between files to reduce system load.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="tasks.default_delay_seconds"
                           min="<?= $bound('tasks.default_delay_seconds', 'min') ?>"
                           max="<?= $bound('tasks.default_delay_seconds', 'max') ?>"
                           value="<?= ViewEscape::escape($val('tasks.default_delay_seconds') ?? $def('tasks.default_delay_seconds')) ?>">
                    <?= SettingsUnitChip::html('seconds') ?>
                </div>
            </div>
        </div>

        <div class="settings-row"<?= $adv('tasks.default_file_time_limit_seconds') ?>>
            <div class="settings-row-key">
                <strong>Time Limit Per File</strong>
                <span class="settings-row-desc">A file still being worked on after this long is stopped, and the run moves on. A task that sets its own limit keeps it, and 0 means no limit.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="tasks.default_file_time_limit_seconds"
                           min="<?= $bound('tasks.default_file_time_limit_seconds', 'min') ?>"
                           max="<?= $bound('tasks.default_file_time_limit_seconds', 'max') ?>"
                           value="<?= ViewEscape::escape($val('tasks.default_file_time_limit_seconds') ?? $def('tasks.default_file_time_limit_seconds')) ?>">
                    <?= SettingsUnitChip::withZeroLabel('seconds', MasterOptions::UNLIMITED_LABEL, $val('tasks.default_file_time_limit_seconds') ?? $def('tasks.default_file_time_limit_seconds')) ?>
                </div>
            </div>
        </div>

        <div class="settings-row"<?= $adv('tasks.default_run_time_limit_seconds') ?>>
            <div class="settings-row-key">
                <strong>Time Limit Per Run</strong>
                <span class="settings-row-desc">A run still going after this long stops, and the files it did not reach wait for the next run. A task that sets its own limit keeps it, and 0 means no limit.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="tasks.default_run_time_limit_seconds"
                           min="<?= $bound('tasks.default_run_time_limit_seconds', 'min') ?>"
                           max="<?= $bound('tasks.default_run_time_limit_seconds', 'max') ?>"
                           value="<?= ViewEscape::escape($val('tasks.default_run_time_limit_seconds') ?? $def('tasks.default_run_time_limit_seconds')) ?>">
                    <?= SettingsUnitChip::withZeroLabel('seconds', MasterOptions::UNLIMITED_LABEL, $val('tasks.default_run_time_limit_seconds') ?? $def('tasks.default_run_time_limit_seconds')) ?>
                </div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Hard-Linked Files</strong>
                <span class="settings-row-desc">A hard-linked file has more than one name, such as the copy a download client seeds, and an edit made in place changes the file under every name. Edit a Copy gives the file its own copy first, so the other names keep the original. A Windows host reading a Samba share cannot see hard links, so those files are edited in place.</span>
            </div>
            <div class="settings-row-value">
                <div data-combo="<?= SettingsDropdown::attribute([
                        "name" => "tasks.hard_link_policy",
                        "options" => [
                                ["value" => "copy", "label" => "Edit a Copy"],
                                ["value" => "skip", "label" => "Skip"],
                                ["value" => "in_place", "label" => "Edit in Place"],
                        ],
                        "value" => Cast::toString($val('tasks.hard_link_policy') ?? $def('tasks.hard_link_policy')),
                ]) ?>"></div>
            </div>
        </div>

    </div>
</section>
