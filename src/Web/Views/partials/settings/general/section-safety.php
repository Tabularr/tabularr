<?php
declare(strict_types=1);

use App\Web\Presenters\SafetyChoices;
use App\Web\Presenters\SettingsChoice;

/**
 * Safety section of the General settings page: whether the app may change the files in the
 * libraries at all, and whether a task may run on a folder outside them. It heads the page
 * and is drawn apart from every other section, because both choices decide what the app may
 * do to the user's files. All variables and closures below are inherited from the page.
 *
 * Each choice is a `SettingsChoice`, a large two-choice control with the sentence under it
 * that states the chosen effect, and `SafetyChoices` holds the names and effects the setup's
 * Safety step shows too. The section id is `LibraryAccessLink::SECTION`, the anchor
 * every Read Only refusal links to. Both keys are store=file. See docs/LIBRARY_ACCESS.md.
 *
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string): string $def Official default for a config key.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var callable(mixed): bool $isBool Reads a stored value as a boolean.
 */

$readOnlyChoice = $isBool($val('library_read_only') ?? $def('library_read_only')) ? '1' : '0';
$outsideChoice = $isBool($val('tasks_outside_libraries') ?? $def('tasks_outside_libraries')) ? '1' : '0';
?>
<section class="settings-section" id="safety">
    <?= $sectionHead('safety') ?>
    <div class="card card--accent">

        <div class="settings-row" data-setting-key="library_read_only" data-choice="<?= $readOnlyChoice ?>">
            <div class="settings-row-key">
                <strong>Library Access</strong>
                <span class="settings-row-desc"><span class="option-name">Read Only</span> stops every task and action that creates, changes, moves, or deletes a file. Scanning, metadata, playback, tags, and rescans in media managers and media servers keep working.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <?= SettingsChoice::html('library_read_only', 'Library Access', $readOnlyChoice, SafetyChoices::libraryAccess()) ?>
            </div>
        </div>

        <div class="settings-row" data-setting-key="tasks_outside_libraries" data-choice="<?= $outsideChoice ?>">
            <div class="settings-row-key">
                <strong>Tasks Outside Libraries</strong>
                <span class="settings-row-desc"><span class="option-name">Allowed</span> lets a task run on a folder outside every library, and that folder becomes a work folder. Drive roots, system folders, the trash, and Tabularr's own folders stay refused.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <?= SettingsChoice::html('tasks_outside_libraries', 'Tasks Outside Libraries', $outsideChoice, SafetyChoices::tasksOutsideLibraries()) ?>
            </div>
        </div>

    </div>
</section>
