<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Scheduling\Models\Schedule;
use App\Scheduling\Models\ScheduleCadence;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\DateField;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\TrackEditor\TrackPresetLabels;

/**
 * Shared schedule add/edit modal (#schedule-modal).
 *
 * One dialog, driven by more than one page. Schedules opens it for add and edit, and System
 * Schedules for an edit, each posting to the list and swapping #schedules-list. Backups opens
 * it locked to the seeded backup schedule and swaps the backup schedule card instead. Only the
 * cadence and enabled fields apply to a system schedule.
 *
 * The ids and field names are identical on every host page, and only the form's
 * hx-post target and URL differ, so settings-schedules.js and settings-database.js
 * both populate the same fields without a second modal.
 *
 * On the Schedules page a new schedule opens on the kind picker, which asks for the task
 * type and then the task, and the form posts the choice from a hidden `task_key`. An edit
 * opens on the form. The other pages pass no task types and draw no picker.
 *
 * Variables, all optional, so the Backups page includes it with no extra wiring:
 * @param list<array<string, mixed>> $taskKinds the task types as `TaskChoiceOptions::kinds()` builds them
 * @param array<string, mixed> $presetComboData  preset combobox config (data-combo)
 * @param string $csrfToken    Raw CSRF token; this file escapes it
 * @param string $formAction   hx-post URL (default /settings/schedules/upsert)
 * @param string $formTarget   hx-target selector (default #schedules-list)
 * @param string $scheduleList  which list answers, `user` (the default) or `system`
 * @param int $minimumInterval shortest cadence a schedule may be saved with, in minutes.
 *        settings-schedules.js turns it into the interval input's `min` for a minutes
 *        cadence. ScheduleController enforces the floor against a posted value.
 *
 * The Run Interval picks minutes, hours, days, Weekly, or Monthly. app/settings-schedules shows
 * the number beside the first three, the Weekdays row beside Weekly, the Day of the Month row
 * beside Monthly, and the Start Date row beside days, and fills each from the row it edits. A new
 * schedule's start date is today in the zone the schedules' times are read in, which the
 * `$dateFormatter` global carries.
 */

/** @var list<array{key: string, name: string, singular: string, title: string, line: string, icon?: string, services: list<array{value: string, label: string, note: string, logo: string, icon?: string, description?: string}>}> $taskKinds */
$taskKinds ??= [];
/** @var array<string, mixed> $presetComboData */
$presetComboData = $presetComboData ?? ['name' => 'preset_ids[]', 'value' => [], 'multiSelect' => true, 'clearValue' => '0', 'options' => []];
$csrfEsc = ViewEscape::escape(Cast::toString($csrfToken ?? ''));
$formAction = Cast::toString($formAction ?? '/settings/schedules/upsert');
$formTarget = Cast::toString($formTarget ?? '#schedules-list');

$minimumInterval = max(1, Cast::toInt($minimumInterval ?? 1));

/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */
$scheduleToday = (new DateTimeImmutable('now', ($dateFormatter ?? null)?->timezone()))->format('Y-m-d');
$monthDayOptions = [];
for ($day = 1; $day <= ScheduleCadence::LAST_NUMBERED_DAY; $day++) {
    $monthDayOptions[] = ['value' => (string) $day, 'label' => ScheduleCadence::monthDayLabel((string) $day)];
}
$monthDayOptions[] = ['value' => ScheduleCadence::LAST_DAY, 'label' => 'Last Day'];

$formActionEsc = ViewEscape::escape($formAction);
$formTargetEsc = ViewEscape::escape($formTarget);
?>
<div id="schedule-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--lg" role="dialog" aria-modal="true"
         aria-labelledby="schedule-modal-title">
        <div class="modal-header">
            <div class="modal-header__main modal-header__main--icon">
                <?php // The clock while a task is being chosen, and the chosen task's icon once
                // the form shows.?>
                <div id="schedule-modal-mark"><?= ModalChrome::titleIcon(Icon::SchedulesPage) ?></div>
                <?= ModalChrome::title('Add Schedule', id: 'schedule-modal-title') ?>
                <p class="modal-header__subtitle" id="schedule-modal-subtitle" hidden></p>
            </div>
            <?= ModalChrome::help(HelpDialog::Schedule, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['id' => 'close-schedule-modal']) ?>
        </div>
        <div class="modal-body">
            <?php if ($taskKinds !== []): ?>
                <?php
                $kindPickerId = 'schedule-kind-picker';
                $kindPickerLead = 'Choose the task the schedule runs.';
                $kindPickerKinds = $taskKinds;
                $kindPickerRows = true;
                $kindPickerNouns = ['task', 'tasks'];
                include __DIR__ . '/../../kind-picker.php';
                ?>
            <?php endif; ?>
            <form id="schedule-form" class="modal-form-grid modal-form-grid--described"
                  hx-post="<?= $formActionEsc ?>"
                  hx-target="<?= $formTargetEsc ?>"
                  hx-swap="innerHTML"
                  <?php // A save waits behind the list's refresh, which would otherwise land after it with the old rows.?>
                  <?php if ($formTarget === '#schedules-list'): ?>hx-sync="#schedules-list:queue all"<?php endif; ?>
                  data-hx-after-request="settings.settle-modal-form"
                  data-form-id="schedule-form"
                  data-modal-id="schedule-modal"
                  data-message-id="schedule-modal-message" method="post">
                <input type="hidden" id="schedule-edit-id" name="id" value="0">
                <input type="hidden" name="list" value="<?= ViewEscape::escape(Cast::toString($scheduleList ?? 'user')) ?>">
                <?php // The kind picker sets the task before the form shows, and Change Task sets it again.?>
                <input type="hidden" id="schedule-task-key" name="task_key" value="">
                <input type="hidden" name="_csrf" value="<?= $csrfEsc ?>">

                <div class="field modal-form-row">
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="schedule-name">Schedule Name</label>
                    </div>
                    <div class="modal-form-control">
                        <input type="text" id="schedule-name" name="schedule_name"
                               required>
                    </div>
                </div>

                <div class="field modal-form-row">
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="schedule-preset-combo-input">Task Preset</label>
                        <p class="modal-form-desc">A preset overrides the selected task's default options with its saved values.</p>
                    </div>
                    <div class="modal-form-control">
                        <div id="schedule-preset-combo"
                             data-combo="<?= ViewEscape::jsonAttribute($presetComboData) ?>"></div>
                        <ol id="schedule-preset-order" class="schedule-preset-order"
                            aria-label="Edit Tracks preset precedence"></ol>
                        <?php // app/settings-schedules enables New with a task and Edit with exactly one preset.?>
                        <div class="schedule-preset-actions">
                            <button type="button" class="btn btn--ghost btn--sm" id="schedule-preset-new" data-action="schedules.new-preset" disabled>
                                <i class="<?= Icon::AddItem->classes() ?>" aria-hidden="true"></i> New Preset
                            </button>
                            <button type="button" class="btn btn--ghost btn--sm" id="schedule-preset-edit" data-action="schedules.edit-preset" disabled>
                                <i class="<?= Icon::EditItem->classes() ?>" aria-hidden="true"></i> Edit Preset
                            </button>
                        </div>
                        <?= Callout::open(CalloutTone::Warning, Icon::StatusWarning, small: true, attributes: ['id' => 'schedule-removes-tracks', 'role' => 'note', 'hidden' => true]) ?><span><?= OptionName::marked(TrackPresetLabels::REMOVES_TRACKS_NOTE) ?></span><?= Callout::close() ?>
                    </div>
                </div>

                <div class="field modal-form-row">
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="schedule-target-paths">Target Paths</label>
                        <p class="modal-form-desc">Put each path on a line of its own, and the task runs on each of them. A scan with no path covers every library. A task that works on files needs at least one path, or its run fails.</p>
                    </div>
                    <div class="modal-form-control">
                        <textarea id="schedule-target-paths" name="target_paths" rows="2"></textarea>
                    </div>
                </div>

                <div id="schedule-interval-mode-field" class="field modal-form-row" hidden>
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="schedule-interval-mode-combo-input">Interval Mode</label>
                        <p class="modal-form-desc"><span class="option-name">Automatic</span> sets the interval from recent run times and the library's size. The reference time stays the same.</p>
                    </div>
                    <div class="modal-form-control">
                        <div id="schedule-interval-mode-combo"
                             data-combo="<?= ViewEscape::jsonAttribute(['name' => 'interval_mode', 'value' => Schedule::MODE_FIXED, 'options' => [['value' => Schedule::MODE_FIXED, 'label' => 'Fixed'], ['value' => Schedule::MODE_AUTOMATIC, 'label' => 'Automatic']]]) ?>"></div>
                        <p id="schedule-automatic-derivation" class="field-help" hidden></p>
                    </div>
                </div>

                <div class="field modal-form-row">
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="schedule-interval-value">Run Interval</label>
                    </div>
                    <div class="modal-form-control schedule-interval-control">
                        <input type="number" id="schedule-interval-value" name="interval_value"
                               min="1" value="1"
                               data-minimum-interval-minutes="<?= $minimumInterval ?>">
                        <div id="schedule-unit-combo" class="schedule-unit-combo"
                             data-combo="<?= ViewEscape::jsonAttribute(['name'    => 'interval_unit',
                                                          'value'   => ScheduleCadence::UNIT_DAYS,
                                                          'options' => [
                                                              ['value' => ScheduleCadence::UNIT_MINUTES, 'label' => 'Minutes'],
                                                              ['value' => ScheduleCadence::UNIT_HOURS, 'label' => 'Hours'],
                                                              ['value' => ScheduleCadence::UNIT_DAYS, 'label' => 'Days'],
                                                              ['value' => ScheduleCadence::UNIT_WEEKS, 'label' => 'Weekly'],
                                                              ['value' => ScheduleCadence::UNIT_MONTHS, 'label' => 'Monthly'],
                                                          ]]) ?>"></div>
                    </div>
                </div>

                <div id="schedule-weekdays-field" class="field modal-form-row modal-form-row--check" hidden>
                    <div class="modal-form-key">
                        <span class="modal-form-label" id="schedule-weekdays-label">Weekdays</span>
                        <p class="modal-form-desc">The schedule runs on each weekday that is checked.</p>
                    </div>
                    <div class="modal-form-control field--inline-checks schedule-weekdays" role="group" aria-labelledby="schedule-weekdays-label">
                        <?php foreach (ScheduleCadence::WEEKDAYS as $number => $weekday): ?>
                            <label><input type="checkbox" name="run_weekdays[]" value="<?= (int) $number ?>"> <?= ViewEscape::escape($weekday) ?></label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div id="schedule-month-day-field" class="field modal-form-row" hidden>
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="schedule-month-day-combo-input">Day of the Month</label>
                        <p class="modal-form-desc">Every month has the days up to the 28th. <span class="option-name">Last Day</span> follows the length of each month.</p>
                    </div>
                    <div class="modal-form-control">
                        <div id="schedule-month-day-combo" class="schedule-unit-combo"
                             data-combo="<?= ViewEscape::jsonAttribute(['name' => 'run_month_day', 'value' => '1', 'options' => $monthDayOptions]) ?>"></div>
                    </div>
                </div>

                <div id="schedule-start-date-field" class="field modal-form-row">
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="schedule-start-date">Start Date</label>
                        <p class="modal-form-desc">The schedule runs on this date and then each time the interval of days has passed, so the days it runs on never move.</p>
                    </div>
                    <div class="modal-form-control schedule-time-control">
                        <?= DateField::html(DateField::DATE, $scheduleToday, ['id' => 'schedule-start-date', 'name' => 'start_date', 'data-today' => $scheduleToday]) ?>
                    </div>
                </div>

                <div class="field modal-form-row">
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="schedule-anchor-time">Reference Time</label>
                        <p class="modal-form-desc">Daily, weekly, and monthly schedules run at this time of day. A schedule that repeats every few hours or minutes uses only its minute.</p>
                    </div>
                    <div class="modal-form-control schedule-time-control">
                        <?= DateField::html(DateField::TIME, '03:00', ['id' => 'schedule-anchor-time', 'name' => 'anchor_time']) ?>
                    </div>
                </div>

                <div class="field modal-form-row modal-form-row--check modal-form-row--switch">
                    <div class="modal-form-key"><span class="modal-form-label" id="schedule-enabled-label">Schedule Enabled</span></div>
                    <div class="modal-form-control field--inline-checks">
                        <?= ToggleSwitch::html(
                            true,
                            ['id' => 'schedule-enabled', 'aria-labelledby' => 'schedule-enabled-label', 'data-action-change' => 'settings.toggle'],
                            hidden: ['id' => 'schedule-enabled-hidden', 'name' => 'enabled', 'value' => '1'],
                        ) ?>
                    </div>
                </div>
            </form>
        </div>
        <div class="modal-footer modal-footer--split">
            <?php // Back undoes the last choice while a schedule is being added, and Change Task
            // reopens the task types on a user schedule's edit.?>
            <button class="btn btn--ghost" id="schedule-back" type="button" hidden>
                <i class="<?= Icon::Back->classes() ?>" aria-hidden="true"></i> Back
            </button>
            <button class="btn btn--ghost" id="schedule-change-task" type="button" hidden>Change Task</button>
            <div class="modal-footer__actions">
                <?= InlineStatus::html('', attributes: ['id' => 'schedule-modal-message', 'role' => 'status', 'aria-live' => 'polite'], tag: 'span') ?>
                <button class="btn btn--ghost" id="cancel-schedule-modal" type="button">Cancel</button>
                <button class="btn btn--primary" id="save-schedule-btn" type="submit" form="schedule-form">
                    <i class="<?= Icon::Save->classes() ?>"></i>
                    Save
                </button>
            </div>
        </div>
    </div>
</div><?php // /#schedule-modal
