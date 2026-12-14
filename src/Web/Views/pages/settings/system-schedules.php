<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;

/**
 * The System Schedules settings page: the app's own schedules as a table. The limits and the
 * startup behavior every schedule follows are settings, so they are on the Tasks page, whose
 * Save stores them.
 *
 * It is on the settings shell as a wide page (docs/SETTINGS_UI.md). The first section is
 * `partials/settings/schedules/schedule-list.php`, which every mutation endpoint answers with
 * again into `#schedules-list`. The modal offers the cadence and the enabled state alone.
 *
 * Variables injected by ScheduleController:
 * @var string $listHtml pre-rendered list partial
 * @var int $minimumInterval current value of `schedules.minimum_interval_minutes`, which the
 *      schedule modal's interval field carries as its floor
 */

$listHtml = Cast::toString($listHtml ?? '');
$minimumInterval = Cast::toInt($minimumInterval ?? 15);
require __DIR__ . '/../../partials/settings/system-schedules/_sections.php';
/** @var callable(string, string=): string $sectionHead */
?>
<div class="settings-page settings-page--wide">
    <header class="settings-action-bar" data-page-head>
        <div class="settings-header-text">
            <h1 class="settings-action-bar-title">System Schedules</h1>
            <p class="settings-header-sub">Built-in tasks Tabularr runs on its own. Your own are on the <?= AppLink::html(SettingsDestination::Schedules) ?> page, and the limits every schedule follows are in the <?= AppLink::html(SettingsDestination::Tasks, section: 'scheduler', label: 'Scheduler') ?> section of the <?= AppLink::html(SettingsDestination::Tasks) ?> page.</p>
        </div>
        <div class="settings-action-bar-actions">
            <button type="button" class="btn btn--ghost" data-recheck="schedules-list"
                    hx-get="/settings/system-schedules/list" hx-target="#schedules-list" hx-swap="innerHTML"
                    hx-sync="#schedules-list:queue all">
                <i class="fa-solid fa-rotate" aria-hidden="true"></i> Refresh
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
             class="settings-schedules-list" data-schedule-list="system" data-live-morph
             hx-get="/settings/system-schedules/list"
             hx-target="this" hx-disinherit="hx-target" hx-trigger="schedule-list-refresh, connections-changed from:body, live-updates-opened from:body"
             hx-swap="innerHTML"
             hx-sync="this:queue all">
            <?= $listHtml ?>
        </div>
    </div>
</div>

<?php $scheduleList = 'system'; // The modal reads this and $minimumInterval from this page's own scope.?>
<?php include __DIR__ . '/../../partials/settings/schedules/schedule-modal.php'; ?>
