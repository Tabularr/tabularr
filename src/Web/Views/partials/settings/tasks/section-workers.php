<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\SettingsUnitChip;
use App\Web\Presenters\ViewEscape;

/**
 * Workers section of the Tasks settings page: how much runs at once. Every row is
 * advanced, so the section goes with the Show Advanced switch. All variables and
 * closures below are inherited from the page.
 *
 * The parallel task count is the page's automatic field. Its `'name' => '...'` is spelled at
 * the call site because `SettingsPageTest` proves the
 * key is rendered by scanning this file for that spelling, and the partial it includes is
 * not scanned.
 *
 * @var callable(string): (string|null) $val    Stored value for a config key (null when unset).
 * @var callable(string): string        $def    Official default for a config key.
 * @var callable(string, string, string=): (int|string) $bound A registry min/max bound for a
 *      number field, as an int, or the given fallback when the key declares none.
 * @var callable(string ...): string    $adv    Marks a row advanced (' data-advanced' or '').
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var array<string, array{isAuto: bool, resolved: ?\App\Config\Automatic\AutomaticValue, manualValue: string}> $automatic
 */
$tasksState = $automatic['tasks.max_parallel_workers']
    ?? ['isAuto' => false, 'resolved' => null, 'manualValue' => Cast::toString($val('tasks.max_parallel_workers') ?? '')];
$autoField = [
    'name'     => 'tasks.max_parallel_workers',
    'value'    => $tasksState['manualValue'],
    'isAuto'   => $tasksState['isAuto'],
    'resolved' => $tasksState['resolved'],
    'min'      => $bound('tasks.max_parallel_workers', 'min'),
    'max'      => $bound('tasks.max_parallel_workers', 'max'),
    'unit'     => 'workers',
];
?>
<section class="settings-section" id="workers"<?= $adv('tasks.max_parallel_workers', 'tasks.file_lock_timeout_seconds') ?>>
    <?= $sectionHead('workers') ?>
    <div class="card">

        <div class="settings-row"<?= $adv('tasks.max_parallel_workers') ?>>
            <div class="settings-row-key">
                <strong>Max Parallel Workers</strong>
                <span class="settings-row-desc">This many task workers may run at once across every task type. A task that would exceed the cap waits in the queue. <span class="option-name">Automatic</span> runs one per CPU core, from two to four, and fewer when memory is short.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <?php include __DIR__ . '/../../_automatic-number-field.php'; ?>
            </div>
        </div>

        <div class="settings-row"<?= $adv('tasks.file_lock_timeout_seconds') ?>>
            <div class="settings-row-key">
                <strong>File Lock Wait</strong>
                <span class="settings-row-desc">A task that changes files waits this long for another task to finish with a file, then records the file as failed. The rename of a title folder then leaves the folder for a retry.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="tasks.file_lock_timeout_seconds"
                           min="<?= $bound('tasks.file_lock_timeout_seconds', 'min') ?>"
                           max="<?= $bound('tasks.file_lock_timeout_seconds', 'max') ?>"
                           value="<?= ViewEscape::escape($val('tasks.file_lock_timeout_seconds') ?? $def('tasks.file_lock_timeout_seconds')) ?>">
                    <?= SettingsUnitChip::html('seconds') ?>
                </div>
            </div>
        </div>

    </div>
</section>
