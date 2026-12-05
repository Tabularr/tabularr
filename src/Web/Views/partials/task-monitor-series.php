<?php
declare(strict_types=1);

use App\Tasks\User\Rename\SeriesRenameGroup;
use App\Web\Config\Icon;
use App\Web\Presenters\TaskMonitorRowStatus;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The line above a series' files in the monitor of a rename to an episode order: what the run does
 * with the series, or why it leaves it.
 *
 * @param SeriesRenameGroup $series
 */
$series = ($series ?? null) instanceof SeriesRenameGroup ? $series : null;
if ($series === null) {
    return;
}
// The series line takes its icon and colors from the same place as a file's row.
$seriesStatus = match ($series->result) {
    'changed' => TaskMonitorRowStatus::Changed,
    'skipped' => TaskMonitorRowStatus::Skipped,
    default   => TaskMonitorRowStatus::Unchanged,
};
$statusIcon = $seriesStatus->iconClasses();
$rowClass = $seriesStatus->rowClass();
?>
<div class="task-monitor-row tmr-row tmr-series <?= ViewEscape::escape($rowClass) ?>" role="listitem">
    <span class="tmr-time"></span>
    <span class="tmr-status-icon" aria-hidden="true"><i class="<?= ViewEscape::escape($statusIcon) ?>"></i></span>
    <div class="tmr-main">
        <div class="tmr-name"<?= ValueTitle::attribute($series->titlePath) ?>><span class="tmr-name-head"><?= ViewEscape::escape($series->title) ?></span></div>
        <div class="tmr-result tmr-result--<?= ViewEscape::escape($seriesStatus->value) ?>"><?= ViewEscape::escape($series->summary) ?></div>
        <?php if ($series->detail !== ''): ?>
            <p class="tmr-detail-text"><?= ViewEscape::escape($series->detail) ?></p>
        <?php endif; ?>
    </div>
    <div class="tmr-actions">
        <?php if ($series->compareTitleId > 0): ?>
            <button type="button" class="btn btn--sm btn--quiet" hx-get="/partials/title/<?= (int) $series->compareTitleId ?>/episode-compare?service=<?= ViewEscape::escape(rawurlencode($series->compareService)) ?>"
                    hx-target="#task-monitor-stack-anchor" hx-swap="innerHTML"><?= Icon::CompareVersions->html() ?> Compare Episodes</button>
        <?php endif; ?>
    </div>
</div>
