<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\ViewEscape;

/** A result run remains a native link for modified clicks and middle clicks. */
/** @var array<string, mixed> $job */
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */
$jobId = Cast::toInt($job['job_id'] ?? 0);
$label = Cast::toString($job['label'] ?? 'Task');
$icon = Cast::toString($job['icon'] ?? Icon::Tasks->glyph());
if (!preg_match('/^[\w-]+$/', $icon)) {
    $icon = Icon::Tasks->glyph();
}
$found = Cast::toInt($job['found'] ?? 0);
$foundWord = Cast::toString($job['found_word'] ?? '');
$noneWord = Cast::toString($job['none_word'] ?? '');
$scope = Cast::toString($job['scope'] ?? '');
$scopeLabels = Cast::toStringList($job['scope_labels'] ?? []);
$finishedAt = Cast::toString($job['finished_at'] ?? '');
$when = $dateFormatter?->dateAndTime($finishedAt);
$finding = $found > 0 && $foundWord !== '' ? CountFormatter::format($found) . ' ' . $foundWord : '';
if ($found === 0 && ($job['is_finder'] ?? false)) {
    $finding = match (true) {
        $foundWord === 'found' => 'Nothing found',
        $noneWord !== '' => ucfirst($noneWord),
        default => 'None ' . $foundWord,
    };
}
?>
<a class="menu-item task-results-item"
   href="/media?task_result_job_id=<?= $jobId ?>"
   data-action="task-results-open"
   data-job-id="<?= $jobId ?>"
   data-label="<?= ViewEscape::escape($label) ?>"
   data-tooltip="View results of <?= ViewEscape::escape($label) ?>, run #<?= $jobId ?>">
    <i class="fa-solid <?= ViewEscape::escape($icon) ?> jump-list-icon" aria-hidden="true"></i>
    <span class="task-results-item-body">
        <span class="task-results-item-title"><?= ViewEscape::escape($label) ?></span>
        <span class="task-results-item-detail">
            <span class="task-results-item-scope" data-tooltip="<?= ViewEscape::escape($scopeLabels !== [] ? implode("\n", $scopeLabels) : $scope) ?>"><?= ViewEscape::escape($scope) ?></span>
            <?php if ($finding !== ''): ?><span class="task-results-item-finding">· <?= ViewEscape::escape($finding) ?></span><?php endif; ?>
        </span>
    </span>
    <?php if ($when !== null): ?>
        <span class="task-results-item-when"><span class="task-results-item-date"><?= ViewEscape::escape($when['date']) ?></span><?= ViewEscape::escape($when['time']) ?></span>
    <?php endif; ?>
</a>
