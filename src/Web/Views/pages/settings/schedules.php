<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;

/**
 * The Schedules settings page: a person's own schedules as a table.
 *
 * It is on the settings shell as a wide page (docs/SETTINGS_UI.md): a header with Refresh and
 * Add Schedule, then the list across the whole width, with no rail and no page form. The list
 * is `partials/settings/schedules/schedule-list.php`, which every mutation endpoint answers
 * with again into `#schedules-list` together with the scheduler status. The modal is the
 * partial beside it. The list refreshes on task lifecycle changes through the shared
 * `task-progress-event`, and never polls. `data-live-morph` patches each refresh in place, so
 * a row nothing changed keeps its nodes and its built kebab. System Schedules is the same list
 * of the app's own.
 *
 * Variables injected by ScheduleController:
 * @var string $listHtml pre-rendered list partial
 * @var list<array<string, mixed>> $taskKinds the task types the modal's kind picker offers
 * @var list<array<string, string>> $presetOptions
 * @var int $minimumInterval current value of `schedules.minimum_interval_minutes`
 * @var string $csrfToken
 */

$listHtml = Cast::toString($listHtml ?? '');
/** @var list<array{key: string, name: string, singular: string, title: string, line: string, icon?: string, services: list<array{value: string, label: string, note: string, logo: string, icon?: string, description?: string}>}> $taskKinds */
$taskKinds = $taskKinds ?? [];
/** @var list<array<string, string>> $presetOptions */
$presetOptions = $presetOptions ?? [];
$csrfToken = Cast::toString($csrfToken ?? '');
$minimumInterval = Cast::toInt($minimumInterval ?? 15);

$presetComboData = [
    'name'        => 'preset_ids[]',
    'value'       => [],
    'multiSelect' => true,
    'clearValue'  => '0',
    'options'     => array_merge(
        [['value' => '0', 'label' => 'Task Defaults']],
        $presetOptions,
    ),
];
?>
<div class="settings-page settings-page--wide">
    <header class="settings-action-bar" data-page-head>
        <div class="settings-header-text">
            <h1 class="settings-action-bar-title">Schedules</h1>
            <p class="settings-header-sub">Your own tasks on a timer. Built-in tasks are on the <?= AppLink::html(SettingsDestination::SystemSchedules) ?> page.</p>
        </div>
        <div class="settings-action-bar-actions">
            <button type="button" class="btn btn--ghost" data-recheck="schedules-list"
                    hx-get="/settings/schedules/list" hx-target="#schedules-list" hx-swap="innerHTML"
                    hx-sync="#schedules-list:queue all">
                <i class="fa-solid fa-rotate" aria-hidden="true"></i> Refresh
            </button>
            <?php // Bound by delegation in app/settings-schedules, so it can live outside the list it adds to.?>
            <button data-setting-key="schedules.add" id="add-schedule-btn" type="button" class="btn btn--primary">
                <i class="<?= Icon::AddItem->classes() ?>" aria-hidden="true"></i> Add Schedule
            </button>
        </div>
    </header>

    <div class="settings-page-main">
        <?php include __DIR__ . '/../../partials/settings/schedules/desktop-note.php'; ?>

        <?php // settings-schedules.js fires schedule-list-refresh when a job starts or finishes, never on a percent tick,
        // and the list reads itself again when a connection is saved in any tab, because a row says what its task needs,
        // and each time live updates open, because a save made while they were down reached no tab.
        // The list sends its refresh and every row action, and hx-sync runs them one at a time
        // in order, so a refresh read before a change never lands after the change's answer.?>
        <div id="schedules-list"
             class="settings-schedules-list" data-schedule-list="user" data-live-morph
             hx-get="/settings/schedules/list"
             hx-target="this" hx-disinherit="hx-target" hx-trigger="schedule-list-refresh, connections-changed from:body, live-updates-opened from:body"
             hx-swap="innerHTML"
             hx-sync="this:queue all">
            <?= $listHtml ?>
        </div>

    </div>
</div>

<?php /* $minimumInterval reaches the modal from this page's own scope. */ ?>
<?php include __DIR__ . '/../../partials/settings/schedules/schedule-modal.php'; ?>
