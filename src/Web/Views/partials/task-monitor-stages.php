<?php
declare(strict_types=1);

use App\Core\Progress\Stage;
use App\Core\Progress\StageSnapshot;
use App\Core\Progress\StageState;
use App\Core\Utils\CountFormatter;
use App\Tasks\Jobs\TaskJob;
use App\Web\Config\Icon;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\Spinner;
use App\Web\Presenters\TaskMessageText;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The task monitor's stage checklist: where the run is up to, as a list the run declared
 * before it started.
 *
 * A stage-mode run shows it full width in the main column, and a file-mode run with a
 * checklist shows it in the side panel. Both carry the `data-stage-*` hooks
 * app/task-stage-monitor.js updates in place.
 *
 * The rows are fixed. Every stage in the plan is rendered from the first paint, including
 * the ones that have not started, and the counters then update in place, so the list never
 * reflows under a reader's eyes.
 *
 * @param StageSnapshot $snapshot The stored checklist, so the first paint is already right.
 * @param bool $runOver Whether the run has ended, which is the tense every row is read in.
 * @param bool $isActive Whether the run is still going, which decides the empty wording.
 */
$snapshot = ($snapshot ?? null) instanceof StageSnapshot ? $snapshot : StageSnapshot::empty();
$runOver = (bool) ($runOver ?? false);
$isActive = (bool) ($isActive ?? !$runOver);
$stageJobStatus = ($job ?? null) instanceof TaskJob ? $job->status : ($runOver ? 'completed' : 'running');
$stageEmptyMessages = [
    'queued' => 'Queued.',
    'starting' => 'Starting. The worker is preparing this task.',
    'running' => 'The task has not reported any stages yet.',
    'cancel_requested' => 'Cancel requested. Waiting for the current operation to stop.',
    'failed' => 'The task failed before reporting any stages.',
    'canceled' => 'The task was canceled before reporting any stages.',
    'completed' => 'No detail available for this run.',
    'completed_with_errors' => 'No detail available for this run.',
];
// A run with no checklist shows what it said last, which is its closing sentence once it is over,
// and for a canceled run how far it got, such as the files a purge removed. A queued or failed run
// says it above. The live updates carry the sentence too.
$stageEmptyLine = in_array($stageJobStatus, ['running', 'completed', 'completed_with_errors', 'canceled'], true) && ($job ?? null) instanceof TaskJob
    ? TaskMessageText::forDisplay($job->latestLogLine)
    : '';
$stageEmptyAttributes = ['id' => 'tms-loading'];
foreach ($stageEmptyMessages as $stageEmptyStatus => $stageEmptyMessage) {
    $stageEmptyAttributes['data-empty-' . $stageEmptyStatus] = $stageEmptyMessage;
}


/**
 * Icon per state. The shapes differ, not only the colors, so the difference survives a
 * monochrome glance and a color-blind reader. A stored Active row on a run that is over
 * shows where the run stopped rather than a spinner. Mirrored in task-stage-monitor.js.
 */
$stateIcon = static function (StageState $state) use ($runOver): string {
    if ($runOver && $state === StageState::Active) {
        return 'fa-solid fa-circle-stop';
    }

    return match ($state) {
        StageState::Pending => 'fa-regular fa-circle',
        StageState::Active  => Icon::BusySpinner->classes() . ' fa-spin',
        StageState::Done    => Icon::StatusSuccess->classes(),
        StageState::Skipped => 'fa-solid fa-circle-minus',
        StageState::Failed  => Icon::StatusFailed->classes(),
        StageState::Partial => Icon::StatusWarning->classes(),
    };
};

/**
 * The row's state in a word or two, which its own column holds on one line. A run that is
 * over promises no future, and a row still active on a run that failed is where it failed.
 * Mirrored in task-stage-monitor.js.
 */
$runFailed = $stageJobStatus === 'failed';
$stateWord = static function (StageState $state) use ($runOver, $runFailed): string {
    if ($runOver) {
        return match ($state) {
            StageState::Pending => 'not reached',
            StageState::Active  => $runFailed ? 'failed' : 'stopped',
            StageState::Done    => 'done',
            StageState::Skipped => 'nothing to do',
            StageState::Failed  => 'failed',
            StageState::Partial => 'done with errors',
        };
    }

    return match ($state) {
        StageState::Pending => 'waiting',
        StageState::Active  => 'running',
        StageState::Done    => 'done',
        StageState::Skipped => 'nothing to do',
        StageState::Failed  => 'failed',
        StageState::Partial => 'done with errors',
    };
};
?>
<ul class="tms-stage-list" id="tms-stage-list" data-stage-list>
    <?php foreach ($snapshot->stages as $stage): ?>
        <?php /** @var Stage $stage */ ?>
        <?php
        // The state, the counter, and the duration are cells of their own, so a note that
        // changes length never moves them. The note says in whole sentences what the counter
        // cannot, such as what a waiting step waits for, on a muted line under the step's name.
        // A step that has not started counts nothing yet. Mirrored in task-stage-monitor.js.
        $count = $stage->state === StageState::Pending ? '' : $stage->countLabel();
        ?>
        <li class="tms-stage is-<?= ViewEscape::escape($stage->state->value) ?>" data-stage-key="<?= ViewEscape::escape($stage->key) ?>">
            <i class="tms-stage-icon <?= ViewEscape::escape($stateIcon($stage->state)) ?>" data-stage-icon></i>
            <span class="tms-stage-name">
                <span class="tms-stage-label"<?= ValueTitle::attribute($stage->label) ?>><?= ViewEscape::escape($stage->label) ?></span>
                <span class="tms-stage-note" data-stage-note<?= $stage->note === '' ? ' hidden' : '' ?>><?= OptionName::marked($stage->note) ?></span>
            </span>
            <span class="tms-stage-state" data-stage-state><?= ViewEscape::escape($stateWord($stage->state)) ?></span>
            <span class="tms-stage-count" data-stage-count><?= ViewEscape::escape($count) ?></span>
            <span class="tms-stage-elapsed" data-stage-elapsed><?= ViewEscape::escape($stage->elapsedLabel()) ?></span>
        </li>
    <?php endforeach; ?>
</ul>
<dl class="tms-metrics" data-stage-metrics<?= $snapshot->metrics === [] ? ' hidden' : '' ?>>
    <?php foreach ($snapshot->metrics as $metric): ?>
        <div class="stat-tile">
            <dt class="stat-tile__label"><?= ViewEscape::escape($metric['label']) ?></dt>
            <dd class="stat-tile__value"><?= ViewEscape::escape(CountFormatter::format($metric['value'])) ?></dd>
        </div>
    <?php endforeach; ?>
</dl>
<?php
/**
 * What the run could not do, a row each, such as each watch mark a server did not keep, so a person
 * sees which ones to look at. A long list holds its first rows and says how many more there were.
 * Mirrored in task-stage-monitor.js.
 */
$failedList = $snapshot->failed;
?>
<section class="tms-failed" data-stage-failed<?= $failedList === [] ? ' hidden' : '' ?>>
    <h3 class="tms-failed-title" data-stage-failed-title><?= ViewEscape::escape($failedList['title'] ?? '') ?></h3>
    <div class="data-table-stack">
        <table class="data-table data-table--stack">
            <thead>
            <tr data-stage-failed-head>
                <?php foreach ($failedList['columns'] ?? [] as $column): ?>
                    <th><?= ViewEscape::escape($column) ?></th>
                <?php endforeach; ?>
            </tr>
            </thead>
            <tbody data-stage-failed-rows>
            <?php foreach ($failedList['rows'] ?? [] as $row): ?>
                <tr>
                    <?php foreach ($row as $index => $cell): ?>
                        <td data-label="<?= ViewEscape::escape($failedList['columns'][$index] ?? '') ?>"><?= ViewEscape::escape($cell) ?></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="tms-failed-more" data-stage-failed-more<?= ($failedList['more'] ?? 0) > 0 ? '' : ' hidden' ?>><?= ViewEscape::escape(($failedList['more'] ?? 0) > 0 ? CountFormatter::withNoun($failedList['more'], 'more is', 'more are') . ' not listed.' : '') ?></p>
</section>
<?php
/**
 * Work that belongs to no stage, such as the scan's final merge. Hidden until there
 * is something to say, and hidden on a run that is over, because the last thing a killed
 * merge said is not something that is still happening.
 */
?>
<div class="tms-tail" data-stage-tail<?= ($snapshot->tail === '' || $runOver) ? ' hidden' : '' ?>>
    <?= Spinner::html() ?>
    <span data-stage-tail-text><?= ViewEscape::escape($snapshot->tail) ?></span>
</div>
<?php if ($snapshot->isEmpty()): ?>
    <?= $isActive
        ? EmptyState::loading($stageEmptyLine !== '' ? $stageEmptyLine : $stageEmptyMessages[$stageJobStatus] ?? $stageEmptyMessages['running'], attributes: $stageEmptyAttributes)
        : EmptyState::line($stageEmptyLine !== '' ? $stageEmptyLine : $stageEmptyMessages[$stageJobStatus] ?? $stageEmptyMessages['completed'], attributes: $stageEmptyAttributes) ?>
<?php endif; ?>
