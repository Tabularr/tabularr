<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Tasks\Jobs\TaskDashboardKind;
use App\Web\Config\AppDestination;
use App\Web\Config\Icon;
use App\Web\Models\TaskDashboardDateRange;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;

/**
 * The Task Dashboard panel shell.
 *
 * Included on the Task Dashboard. Provides the empty frame, and the content, the
 * active cards and the history list, is loaded once through HTMX from
 * `/partials/task-dashboard`. Mercure progress updates apply to stable per-job
 * elements, and only the Active Now region uses a `refresh` event, for lifecycle
 * additions and removals.
 *
 * A plain visit opens with the range and the kind this browser remembers, which
 * `app/task-dashboard-choices` adds to that request. A link that names runs, a
 * range or a kind shows what it names, with every range and kind where it names none, so
 * nothing remembered hides a run it points at.
 *
 * The Active Now switch shows or hides the cards of the runs in progress above the history, and
 * this browser remembers it, as Metadata Matches remembers its Details switch. Off, the history,
 * its Active filter, and the top bar's count still count every run.
 *
 * @var string $dashboardStatus Optional initial status filter from the page URL.
 * @var int $dashboardJobId The run the page URL opens, or 0.
 * @var TaskDashboardDateRange|null $dashboardRange The history range the page URL names, or null.
 * @var TaskDashboardKind|null $dashboardKind The kind of task the page URL names, or null.
 */
$dashboardStatus = trim(Cast::toString($dashboardStatus ?? ''));
$dashboardRange ??= null;
$dashboardKind ??= null;
$dashboardNamesRuns = $dashboardStatus !== '' || Cast::toInt($dashboardJobId ?? 0) > 0
    || $dashboardRange !== null || $dashboardKind !== null;
$dashboardUrl = '/partials/task-dashboard';
if ($dashboardNamesRuns) {
    $dashboardUrl .= '?' . http_build_query(array_filter(['status' => $dashboardStatus]) + [
        'date_range' => ($dashboardRange ?? TaskDashboardDateRange::All)->value,
        'kind' => ($dashboardKind ?? TaskDashboardKind::All)->value,
    ]);
}
$dashboardUrlEsc = ViewEscape::escape($dashboardUrl);
?>
<section id="task-dashboard-panel" class="task-dashboard">
    <div class="td-page-head" data-page-head>
        <div class="td-page-head-title">
            <h1><?= ViewEscape::escape(AppDestination::Tasks->label()) ?></h1>
            <span class="td-page-head-sub">Monitor running tasks and review history</span>
        </div>
        <div class="td-page-head-actions">
            <?= ToggleSwitch::html(
                true,
                ['id' => 'td-active-now-switch', 'data-action-change' => 'task-dashboard.active-now', 'data-on-mount' => 'task-dashboard.active-now-mount', 'aria-label' => 'Active Now'],
                'Active Now',
                small: true,
                label: ['data-tooltip' => 'Shows a card for each task that is running, above the history'],
            ) ?>
            <button class="btn btn--primary" type="button" data-action="task-picker.open"
                    data-tooltip="Run a task">
                <i class="<?= Icon::RunTask->classes() ?> button-icon" aria-hidden="true"></i>Run Task
            </button>
        </div>
    </div>
    <div id="task-activity-content" data-live-morph
         <?= $dashboardNamesRuns ? '' : 'data-task-dashboard-remembered' ?>
          hx-get="<?= $dashboardUrlEsc ?>"
          hx-target="this" hx-disinherit="hx-target" hx-trigger="load, refresh"
          hx-swap="outerHTML">
        <div class="td-loading">Loading tasks…</div>
    </div>
</section>
