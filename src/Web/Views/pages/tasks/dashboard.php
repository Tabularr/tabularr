<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Tasks\Jobs\TaskDashboardKind;
use App\Web\Confirm\ConfirmLines;
use App\Web\Confirm\DeletedRun;
use App\Web\Models\TaskDashboardDateRange;
use App\Web\Presenters\ViewEscape;

/**
 * The Task Dashboard page.
 *
 * Activity view: Active Now cards, summary pills, a toolbar and a compact
 * history list. The content is lazy-loaded through HTMX from
 * `/partials/task-dashboard`. Mercure updates the matching active card and
 * history row in place, and the active-card region refreshes only when a card
 * is added or removed.
 *
 * Expected variables injected by the controller:
 * @param string $mercureUrl  Mercure subscribe URL for SSE live updates.
 * @param array<int, array<string, mixed>> $taskDefinitions  Task summaries for the Run Task controls.
 * @param array{order: string, task_keys: list<string>} $pinnedTasks  The pinned tasks in display order.
 * @param string $csrfToken   CSRF protection token.
 * @param string $dashboardStatus Optional initial status filter from the page URL.
 * @param int $dashboardJobId The run the page URL opens, or 0.
 * @param TaskDashboardDateRange|null $dashboardRange The history range the page URL names, or null.
 * @param TaskDashboardKind|null $dashboardKind The kind of task the page URL names, or null.
 */

$taskDefinitions = $taskDefinitions ?? [];
$taskList = is_array($taskDefinitions) ? $taskDefinitions : [];
$pinnedTasks = $pinnedTasks ?? ['order' => 'alphabetical', 'task_keys' => []];
?>
<?php include __DIR__ . '/../../partials/task-dashboard-panel.php'; ?>


<?php /* Task Picker modal. No file selection here yet, so launching is best-effort. */ ?>
<?php include __DIR__ . '/../../partials/task-picker-modal.php'; ?>

<script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>">
    window.mediaUiBootstrap = window.mediaUiBootstrap || {};
    window.mediaUiBootstrap.taskDefinitions = <?= ViewEscape::jsonScript(array_values($taskList)) ?>;
    window.mediaUiBootstrap.pinnedTasks = <?= ViewEscape::jsonScript($pinnedTasks) ?>;
</script>
<script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json" id="confirm-lines"><?= ViewEscape::jsonElement([
    'deleteRuns' => ConfirmLines::of(DeletedRun::cases()),
]) ?></script>
