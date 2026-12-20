<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The per-version task sub-row of the file history table.
 *
 * Loaded through HTMX when the user expands a version row. Renders a nested
 * `<tr>` holding a table of every task that touched that file version.
 *
 * Variables injected by the controller (snake_case aliases also accepted):
 *
 * @param int $mediaFileId The media file ID for the parent row.
 *
 * @param array<int, array{
 *     status_class?:     string,  // CSS class for the row
 *     task_label?:       string,
 *     result_status?:    string,  // raw storage value; shown only as a tooltip
 *     result_label?:     string,  // reader-facing word; the one rendered
 *     task_job_id?:      int|string,
 *     created_at_label?: string
 * }> $tasks
 *     Tasks associated with this file version. An empty list renders
 *     "No tasks recorded".
 *
 * @param bool $isOpen Whether the sub-row starts expanded.
 * @param string $errorMessage Non-empty error to display, empty on success.
 */

$mediaFileId = Cast::toInt($mediaFileId ?? $media_file_id ?? 0);
$tasks = $tasks ?? [];
/** @var array<int, array<string, mixed>> $tasks */
$isOpen = (bool) ($isOpen ?? false);
$errorMessage = trim(Cast::toString($errorMessage ?? ''));
?>
<tr class="history-tasks-body<?= $isOpen ? ' history-tasks-body--open' : ''; ?>"
    data-media-file-id="<?= $mediaFileId; ?>">
    <td colspan="8" class="history-tasks-cell">
        <?php if ($errorMessage !== ''): ?>
            <?= EmptyState::line($errorMessage, Icon::ErrorAlert, error: true) ?>
        <?php elseif ($tasks === []): ?>
            <?= EmptyState::open(small: true) ?>
                <i class="fa-regular fa-circle-dot empty-state__icon" aria-hidden="true"></i>
                <span>No tasks recorded for this version.</span>
            <?= EmptyState::close() ?>
        <?php else: ?>
            <div class="card card--flush history-tasks">
            <table class="data-table">
                <thead>
                <tr>
                    <th>Task</th>
                    <th class="data-table__fit">Status</th>
                    <th class="data-table__fit">Job</th>
                    <th class="data-table__fit">Created</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($tasks as $task):
                    /** @var array{status_class?: string, task_label?: string, result_status?: string, result_label?: string, result_summary?: string, task_job_id?: int, created_at_label?: string} $task */ ?>
                    <tr class="history-task-row <?= ViewEscape::escape(Cast::toString($task['status_class'] ?? 'history-task-row--neutral')); ?>">
                        <?php $label = Cast::toString($task['task_label'] ?? 'Unknown task'); ?>
                        <?php $summary = Cast::toString($task['result_summary'] ?? ''); ?>
                        <?php // The task and what it did each keep one line, cut where the column ends, so
                              // every row is two lines high at most.?>
                        <td class="history-task-cell data-table__fill">
                            <span class="data-table__line"<?= ValueTitle::attribute($label) ?>><span class="history-task-name"><?= ViewEscape::escape($label); ?></span></span>
                            <?php if ($summary !== ''): ?>
                                <span class="data-table__line"<?= ValueTitle::attribute($summary) ?>><span class="history-v-summary"><?= OptionName::marked($summary); ?></span></span>
                            <?php endif; ?>
                        </td>
                        <?php // Reader-facing word, matching the timeline and the task monitor
                              // badge, and the raw storage status is the tooltip.?>
                        <td class="data-table__fit data-table__muted" data-tooltip="<?= ViewEscape::escape(Cast::toString($task['result_status'] ?? 'unknown')) ?>"><?= ViewEscape::escape(ucfirst(Cast::toString($task['result_label'] ?? $task['result_status'] ?? 'unknown'))); ?></td>
                        <td class="data-table__num data-table__muted"><?= ViewEscape::escape(isset($task['task_job_id']) ? '#' . Cast::toString($task['task_job_id']) : '—'); ?></td>
                        <td class="data-table__fit data-table__muted history-task-created"><?= ViewEscape::escape(Cast::toString($task['created_at_label'] ?? '—')); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        <?php endif; ?>
    </td>
</tr>

