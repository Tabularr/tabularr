<?php
declare(strict_types=1);

use App\Config\Automatic\AutomaticValue;
use App\Core\Process\ProcessLeaseStatus;
use App\Core\Utils\Cast;
use App\Scheduling\Models\Schedule;
use App\Scheduling\Models\SystemScheduleGroup;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Help\HelpSubject;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\LearnMore;
use App\Web\Presenters\LibraryAccessLink;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\RowMenu;
use App\Web\Presenters\ScheduleRunNotes;
use App\Web\Presenters\ViewEscape;

/**
 * The list section of the Schedules page, or of the System Schedules page. It is rendered
 * into `#schedules-list` and rendered again by every mutation endpoint, so the section and
 * the scheduler status never disagree with the rows.
 *
 * The section is a `.data-table` in a flush card. The system table groups its rows
 * by {@see SystemScheduleGroup}, which is presentation only, and a group with no rows is
 * not drawn. A row is `.sched-row` with `data-sched-*` attributes, which is what
 * `app/settings-schedules` reads to fill the add and edit modal, and its menu is the
 * `.sched-actions-combo` kebab holding Edit, Enable or Disable, Run Now and Delete. A
 * paused row is dimmed and its Next Run is a dash, because the stored due time is
 * whenever it was switched off, and a row that says it will not run shows a dash too. Next Run names the weekday and the date, and a row whose
 * next run is not simply the next of its own days says why, from {@see ScheduleRunNotes}.
 *
 * Variables injected by ScheduleController:
 * @var bool $system Whether the section lists the system schedules, rather than a person's own
 * @var list<Schedule> $schedules
 * @var ProcessLeaseStatus|null $lease
 * @var int $staleSeconds lease staleness threshold
 * @var bool $runMissedOnStartup `schedules.run_missed_on_startup`, which decides which
 *      sentence a missed row carries, see ScheduleRunNotes
 * @var array<string, bool> $writingTasks Task key to whether it writes the user's files
 * @var array<int, string> $skipNotes Schedule id to why the scheduler skips that row now
 * @var array<int, string> $offNotes Schedule id to why its task can no longer run on a schedule
 * @var array<string, string> $taskLabels Task key to its label, which the Edit Schedule dialog
 *      names a task by when its picker no longer offers that task
 * @var \DateTimeImmutable $scheduleNow Now, in the zone the schedules' times are read in
 * @var string $error
 */

$system = (bool) ($system ?? false);
/** @var list<Schedule> $schedules */
$schedules = $schedules ?? [];
/** @var array<int, AutomaticValue|null> $automaticIntervals */
$automaticIntervals = $automaticIntervals ?? [];
$lease = $lease instanceof ProcessLeaseStatus ? $lease : null;
$staleSeconds = Cast::toInt($staleSeconds ?? 90);
$error = Cast::toString($error ?? '');
$runMissedOnStartup = (bool) ($runMissedOnStartup ?? true);

// A schedule whose task writes files fires into a refusal while library access is read
// only. The row says so rather than being drawn as paused, because the schedule is still
// enabled and becomes live again the moment the setting changes. `$libraryReadOnly` is a
// ViewRenderer global, and an unknown task key is treated as writing, which matches the
// registry's own fail-closed default.
/** @var bool $libraryReadOnly */
$readOnlyNow = (bool) ($libraryReadOnly ?? false);
/** @var array<string, bool> $writingTasks */
$writingTasks = is_array($writingTasks ?? null) ? $writingTasks : [];

// A schedule whose task can no longer run on one is off for good, so its row says why whether
// or not the scheduler has turned it off yet, and its menu offers no Enable and no Run Now. The
// read-only note is left off that row, because changing Library Access cannot make it run.
/** @var array<int, string> $offNotes */
$offNotes = is_array($offNotes ?? null) ? $offNotes : [];
$offNote = static fn(Schedule $s): string => Cast::toString($offNotes[$s->id] ?? '');
/** @var array<string, string> $taskLabels */
$taskLabels = is_array($taskLabels ?? null) ? $taskLabels : [];

$accessNote = static fn(Schedule $s): string => $readOnlyNow && (bool) ($writingTasks[$s->taskKey] ?? true) && $offNote($s) === ''
    ? 'Will not run: Library Access is read only.'
    : '';

// A connection's own tag sync is skipped while its connection is disabled or deleted, and
// the row keeps its interval and pause, so it says why rather than looking like it runs.
/** @var array<int, string> $skipNotes */
$skipNotes = is_array($skipNotes ?? null) ? $skipNotes : [];
$skipNote = static fn(Schedule $s): string => $s->enabled ? Cast::toString($skipNotes[$s->id] ?? '') : '';

// A schedule whose task needs a connection that no usable one serves says what it needs, as
// ProviderAvailability::unmetSentence() words it, and waits like a skipped one. Its menu offers no
// Run Now, because a run would only fail with the same need, and it runs on its own once one is added.
/** @var array<int, string> $needNotes */
$needNotes = is_array($needNotes ?? null) ? $needNotes : [];
$needNote = static fn(Schedule $s): string => $s->enabled ? Cast::toString($needNotes[$s->id] ?? '') : '';

// The CSRF token is read client-side from <meta name="csrf-token"> by
// settings-schedules.js, whose kebab actions POST through htmx.ajax, so the injected
// $csrfToken is not rendered here.

$dateFormatter = $dateFormatter ?? null;
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */

require __DIR__ . ($system ? '/../system-schedules/_sections.php' : '/_sections.php');
/** @var callable(string, string=): string $sectionHead */

/**
 * The kebab options of a schedule. A system schedule can be retimed and toggled but not
 * deleted, so the destructive item is omitted.
 *
 * @return list<array{value: string, label: string, optClass?: string, icon?: string, separator?: bool}>
 */
$schedComboOptions = static function (Schedule $s, bool $isSystem, bool $cannotRun = false, bool $needsConnection = false): array {
    $toggleLabel = $s->enabled ? 'Disable' : 'Enable';
    $toggleIcon = $s->enabled ? Icon::TransportPause->glyph() : Icon::TransportPlay->glyph();
    $options = [['value' => 'edit', 'label' => 'Edit', 'icon' => Icon::EditItem->classes()]];
    if (!$cannotRun) {
        $options[] = ['value' => 'toggle', 'label' => $toggleLabel, 'icon' => 'fa-solid ' . $toggleIcon];
        if (!$needsConnection) {
            $options[] = ['value' => 'run', 'label' => 'Run Now', 'icon' => Icon::RunTask->classes()];
        }
    }
    if (!$isSystem) {
        $options[] = ['value' => 'delete', 'label' => 'Delete', 'optClass' => 'menu-item--danger', 'icon' => Icon::DeleteItem->classes()];
    }
    return $options;
};

// A run that is missed, was brought forward, or is skipped for a deep scan says so beside its
// name, because its Next Run alone would mislead.
$scheduleNow = ($scheduleNow ?? null) instanceof DateTimeImmutable ? $scheduleNow : new DateTimeImmutable('now', $dateFormatter?->timezone());
$runNotes = ScheduleRunNotes::of($schedules, $scheduleNow, $runMissedOnStartup, $dateFormatter);
$missedNote = static fn(Schedule $s): string => $runNotes[$s->id] ?? '';

/** One table row. The attribute order is pinned: id before name, and interval-value present. */
$scheduleRow = static function (Schedule $s, bool $isSystem) use ($schedComboOptions, $dateFormatter, $missedNote, $accessNote, $skipNote, $needNote, $offNote, $taskLabels, $automaticIntervals): void {
    $eligible = array_key_exists($s->id, $automaticIntervals);
    $automatic = $automaticIntervals[$s->id] ?? null;
    // An automatic row describes the interval the resolver derives now. The stored interval
    // is rewritten only when the schedule fires, so a disabled row would show a stale one.
    $cadenceText = $s->cadence()->describe();
    if ($s->isAutomatic()) {
        $shown = $automatic !== null ? $s->automaticCadence($automatic->asInt()) : $s->cadence();
        $cadenceText = 'Automatic, ' . lcfirst($shown->describe());
    }
    // A schedule whose task can no longer run on one shows as off, whatever its stored switch says.
    $off = $offNote($s);
    $enabled = $s->enabled && $off === '';
    $access = $accessNote($s);
    $skip = $skipNote($s);
    $need = $off === '' ? $needNote($s) : '';
    // A row that will not run shows a dash, as a paused row does, because the scheduler skips its
    // due time, and it keeps its On state, because it runs again once the reason goes.
    $nextRun = $enabled && $access === '' && $skip === '' && $need === ''
        ? ($dateFormatter !== null ? $dateFormatter->weekdayDateHtml($s->nextDueAt) : ViewEscape::escape($s->nextDueAt) . ' UTC')
        : '<span class="data-table__none">—</span>';
    $lastRun = $s->lastRunAt !== null
        ? ($dateFormatter !== null ? $dateFormatter->eventHtml($s->lastRunAt) : ViewEscape::escape($s->lastRunAt))
        : '<span class="data-table__none">never</span>';
    // A run missed while Tabularr was down does not run after it starts while the schedule waits
    // for a connection, so the row says only what it needs.
    $missed = $need === '' ? $missedNote($s) : '';
    // A schedule Tabularr turned off says why until a person turns it on, which clears the sentence.
    $stayedOff = !$s->enabled && $off === '' ? trim($s->offReason ?? '') : '';
    // The menu is an icon, so it is named after its schedule. The name is in the kebab's own
    // configuration, because a patch keeps a kebab whose configuration is unchanged.
    $scheduleName = trim($s->scheduleName);
    $comboConfig = [
        'ariaLabel'     => $scheduleName === '' ? 'Actions' : 'Actions for ' . $scheduleName,
        'icon'          => Icon::MoreActions->classes(),
        'placeholder'   => '',
        'closeOnSelect' => true,
        'checkmark'     => false,
        'options'       => $schedComboOptions($s, $isSystem, $off !== '', $need !== ''),
    ];
    $comboJson = ViewEscape::jsonAttribute($comboConfig);

    echo '<tr id="sched-row-' . ViewEscape::escape($s->id) . '" class="sched-row' . ($enabled ? '' : ' is-disabled') . '"'
        . ($s->systemKey === 'database-optimize' ? ' data-setting-key="schedules.database_optimize"' : '')
        . ($s->systemKey === 'database-backup' ? ' data-setting-key="schedules.database_backup"' : '')
        . ' data-sched-id="' . ViewEscape::escape($s->id) . '"'
        . ' data-sched-name="' . ViewEscape::escape($s->scheduleName) . '"'
        . ' data-sched-task-key="' . ViewEscape::escape($s->taskKey) . '"'
        . ' data-sched-task-label="' . ViewEscape::escape($taskLabels[$s->taskKey] ?? '') . '"'
        . ' data-sched-preset-ids="' . ViewEscape::escape(implode(',', $s->presetIds)) . '"'
        . ' data-sched-interval-value="' . ViewEscape::escape($s->intervalValue) . '"'
        . ' data-sched-interval-mode="' . ViewEscape::escape($s->intervalMode) . '"'
        . ' data-sched-automatic-eligible="' . ($eligible ? '1' : '0') . '"'
        . ' data-sched-automatic-value="' . ViewEscape::escape($automatic->value ?? $s->intervalValue) . '"'
        . ' data-sched-automatic-derivation="' . ViewEscape::escape($eligible ? ($automatic->derivation ?? 'The automatic interval could not be calculated.') : '') . '"'
        . ' data-sched-interval-unit="' . ViewEscape::escape($s->intervalUnit) . '"'
        . ' data-sched-anchor-time="' . ViewEscape::escape($s->anchorTime ?? '') . '"'
        . ' data-sched-run-days="' . ViewEscape::escape($s->runDays ?? '') . '"'
        . ' data-sched-start-date="' . ViewEscape::escape($s->startDate ?? '') . '"'
        . ' data-sched-next-date="' . ViewEscape::escape($dateFormatter?->localDate($s->nextDueAt) ?? '') . '"'
        . ' data-sched-target-paths="' . ViewEscape::escape(implode("\n", $s->targetPaths)) . '"'
        . ' data-sched-enabled="' . ($enabled ? '1' : '0') . '"'
        . ' data-sched-is-system="' . ($isSystem ? '1' : '0') . '"'
        . RowMenu::row('actions', $s->scheduleName) . '>';
    echo '<td class="data-table__fill sched-task"><span class="sched-name">' . ViewEscape::escape($s->scheduleName) . '</span>'
        . ($missed !== '' ? '<span class="sched-missed-note">' . ViewEscape::escape($missed) . '</span>' : '')
        . ($access !== '' ? '<span class="sched-missed-note">' . ViewEscape::escape($access) . '</span>' : '')
        . ($skip !== '' ? '<span class="sched-missed-note">' . ViewEscape::escape($skip) . '</span>' : '')
        . ($need !== '' ? '<span class="sched-missed-note">' . ViewEscape::escape($need) . '</span>' : '')
        . ($off !== '' ? '<span class="sched-missed-note">' . ViewEscape::escape($off) . '</span>' : '')
        . ($stayedOff !== '' ? '<span class="sched-missed-note">' . ViewEscape::escape($stayedOff) . '</span>' : '')
        . '</td>';
    echo '<td class="data-table__fit data-table__muted">' . ViewEscape::escape($cadenceText) . '</td>';
    echo '<td class="data-table__fit data-table__muted settings-col-standard">' . $nextRun . '</td>';
    echo '<td class="data-table__fit data-table__muted settings-col-wide">' . $lastRun . '</td>';
    echo '<td class="data-table__fit">' . match (true) {
        $enabled  => Badge::html('On', BadgeTone::Accent, dot: true),
        $off !== '' => Badge::html('Off', BadgeTone::Muted),
        default   => Badge::html('Paused', BadgeTone::Muted),
    } . '</td>';
    echo '<td class="data-table__actions"><div id="sched-dropdown-' . ViewEscape::escape($s->id) . '" class="sched-actions-combo"'
        . ' data-sched-combo=\'' . $comboJson . '\'></div></td>';
    echo '</tr>';
};

$listed = array_values(array_filter($schedules, static fn(Schedule $s): bool => $s->isSystem() === $system));

// A list with a schedule that will not run says why once, above its table, and links to the
// switch.
$accessCallout = static function (array $list) use ($accessNote): string {
    foreach ($list as $schedule) {
        if ($schedule instanceof Schedule && $accessNote($schedule) !== '') {
            return LibraryAccessLink::callout('schedules of tasks that change files will not run');
        }
    }

    return '';
};

/** @var array<string, list<Schedule>> $grouped */
$grouped = [];
foreach ($system ? $listed : [] as $schedule) {
    $grouped[SystemScheduleGroup::forSystemKey($schedule->systemKey)->value][] = $schedule;
}
?>
<?php if ($error !== ''): ?>
    <?= Callout::open(CalloutTone::Danger, Icon::StatusError, small: true, attributes: ['role' => 'alert']) ?>
        <span><?= OptionName::marked($error) ?></span>
    <?= Callout::close() ?>
<?php endif; ?>

<?php
ob_start();
include __DIR__ . '/scheduler-status.php';
$schedulerStatusHtml = (string) ob_get_clean();
?>
<?php if ($system): ?>
<section class="settings-section" id="system-schedules">
    <?= $sectionHead('system-schedules', $schedulerStatusHtml) ?>
    <?= $accessCallout($listed) ?>
    <div class="card card--flush">
        <?php if ($listed === []): ?>
            <p class="data-table-caption">No system schedules yet. They are seeded the first time the scheduler runs.</p>
        <?php else: ?>
            <table class="data-table data-table--share data-table--lg data-table--one-line data-table--inset data-table--grouped">
                <thead>
                <tr>
                    <th>Task</th>
                    <th class="data-table__fit">Cycle</th>
                    <th class="data-table__fit settings-col-standard">Next Run</th>
                    <th class="data-table__fit settings-col-wide">Last Run</th>
                    <th class="data-table__fit">State</th>
                    <th class="data-table__actions"></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach (SystemScheduleGroup::displayOrder() as $group): ?>
                    <?php $groupRows = $grouped[$group->value] ?? []; ?>
                    <?php if ($groupRows === []) { continue; } ?>
                    <?php // The Backups group keeps its anchor for direct navigation.?>
                    <tr class="data-table__group"<?= $group === SystemScheduleGroup::Backups ? ' id="system-backup"' : '' ?>>
                        <th scope="colgroup" colspan="6"><i class="<?= ViewEscape::escape($group->icon()) ?>" aria-hidden="true"></i> <?= ViewEscape::escape($group->label()) ?><?php if ($group === SystemScheduleGroup::Scans): ?> <?= LearnMore::html(HelpSubject::ScanKinds->topic(), $helpTopics ?? null) ?><?php endif; ?></th>
                    </tr>
                    <?php foreach ($groupRows as $s) { $scheduleRow($s, true); } ?>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</section>
<?php else: ?>
<section class="settings-section" id="user-schedules">
    <?= $sectionHead('user-schedules', '<span class="settings-row-desc">' . AppLink::html(SettingsDestination::Tasks, section: 'scheduler', label: 'Scheduler Settings') . '</span>' . $schedulerStatusHtml) ?>
    <?= $accessCallout($listed) ?>
    <div class="card card--flush">
        <?php if ($listed === []): ?>
            <p class="data-table-caption">No schedules yet. <?= OptionName::html('Add Schedule') ?> starts one.</p>
        <?php else: ?>
            <table class="data-table data-table--share data-table--lg data-table--one-line data-table--inset">
                <thead>
                <tr>
                    <th>Task</th>
                    <th class="data-table__fit">Cycle</th>
                    <th class="data-table__fit settings-col-standard">Next Run</th>
                    <th class="data-table__fit settings-col-wide">Last Run</th>
                    <th class="data-table__fit">State</th>
                    <th class="data-table__actions"></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($listed as $s) { $scheduleRow($s, false); } ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>
