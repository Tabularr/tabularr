<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Execution\History\OutcomeTally;
use App\Tasks\Execution\History\TaskMonitorTab;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\FoundFilesChoice;
use App\Web\Presenters\TaskMonitorRowStatus;
use App\Web\Presenters\TaskMonitorUnitRow;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * One season's or title's row of a run that reports by one, and the files of it once the reader
 * opens it.
 *
 * The row is named by the unit, the series or movie folder or the show with its season, whose title
 * a narrow row shortens while it keeps where the unit is and its season whole, and its result line is the task's report for the unit, with a line under it that counts the mix of its
 * files, as "20 files: 19 renamed, 1 failed". A unit the task gave no report reads that count alone
 * as its result line. It opens to list
 * its files, each with its own report, and it is closed until the reader opens it. A failed unit
 * offers Retry, which runs the task again on every file of the unit.
 *
 * @param array<string, mixed> $unit A row of the unit page, with `open` and, when open, `files`.
 * @param int $jobId
 * @param array<string, mixed> $definition
 * @param bool $dryRun
 * @param FoundFilesChoice|null $foundChoice The check boxes of a finished dry run that has not run
 *     for real. A unit that holds a file the dry run would change draws its box in place of its
 *     status icon, and leaving it out leaves out every file of it.
 */
/** @var array<string, mixed> $unit */
$unit = is_array($unit ?? null) ? $unit : [];
if ($unit === []) {
    return;
}
$jobId = Cast::toInt($jobId ?? 0);
$definition = is_array($definition ?? null) ? $definition : [];
$profile = TaskResultProfile::tryFrom(strtolower(Cast::toString($definition['result_profile'] ?? 'mutation'))) ?? TaskResultProfile::Mutation;
$unitRow = TaskMonitorUnitRow::fromRow($unit, $profile, TaskResultWording::fromDefinitionArray($definition), Cast::toString($definition['category'] ?? ''), (bool) ($dryRun ?? false));
$unitFilesId = 'tmr-unit-files-' . $unitRow->id;
$firstFileId = Cast::toInt($unit['first_media_file_id'] ?? 0);
/** @var array<int, array<string, mixed>> $unitFiles */
$unitFiles = is_array($unit['files'] ?? null) ? $unit['files'] : [];
$fileTotal = Cast::toInt($unit['file_total'] ?? count($unitFiles));
$unitName = $unitRow->newName !== '' ? $unitRow->name . ' → ' . $unitRow->newName : $unitRow->name;
$unitFoundChoice = ($foundChoice ?? null) instanceof FoundFilesChoice && OutcomeTally::fromStored($unit['counts_json'] ?? null)->of(TaskMonitorTab::Changed) > 0 ? $foundChoice : null;
?>
<div class="tmr-unit<?= $unitRow->open ? ' is-open' : '' ?>" role="listitem" id="tmr-unit-<?= (int) $unitRow->id ?>">
    <div class="task-monitor-row tmr-row tmr-unit-row <?= ViewEscape::escape($unitRow->status->rowClass()) ?>">
        <span class="tmr-time"></span>
        <?php if ($unitFoundChoice !== null): ?>
            <span class="tmr-status-icon"><?= $unitFoundChoice->unitBoxHtml((int) $unitRow->id, $unitRow->name) ?></span>
        <?php else: ?>
            <span class="tmr-status-icon" aria-hidden="true"><i class="<?= ViewEscape::escape($unitRow->status->iconClasses()) ?>"></i></span>
        <?php endif; ?>
        <div class="tmr-main">
            <button type="button" class="tmr-unit-toggle"
                    aria-expanded="<?= $unitRow->open ? 'true' : 'false' ?>"
                    aria-controls="<?= ViewEscape::escape($unitFilesId) ?>"
                    data-action="task-monitor.toggle-unit"
                    data-unit-id="<?= (int) $unitRow->id ?>">
                <?= Icon::ExpandRow->html('tmr-unit-chevron') ?>
                <span class="tmr-name<?= $unitRow->nameTail !== '' ? ' tmr-name--unit' : '' ?>"<?= ValueTitle::attribute($unitName) ?>><span class="tmr-name-head"><?php if ($unitRow->newName !== ''): ?><del><?= ViewEscape::name($unitRow->name) ?></del> <ins><?= ViewEscape::name($unitRow->newName) ?></ins><?php else: ?><?= ViewEscape::name($unitRow->nameHead()) ?><?php endif; ?></span><?php if ($unitRow->nameTail !== ''): ?><span class="tmr-name-tail"><?= ViewEscape::name($unitRow->nameTail) ?></span><?php endif; ?></span>
            </button>
            <div class="tmr-result tmr-result--<?= ViewEscape::escape($unitRow->status->value) ?>"<?= $unitRow->checkTooltip !== '' ? ' data-tooltip="' . ViewEscape::escape($unitRow->checkTooltip) . '"' : '' ?>><?= ViewEscape::escape($unitRow->resultLine()) ?></div>
            <?php if ($unitRow->showsFilesLine()): ?>
                <div class="tmr-unit-mix"><?= ViewEscape::escape($unitRow->filesLine()) ?></div>
            <?php endif; ?>
            <?php if ($unitRow->details !== []): ?>
                <div class="tmr-details">
                    <?php foreach ($unitRow->details as $detail): ?>
                        <?php if ($detail->kind === FileReportDetail::TAGS): ?>
                            <div class="tmr-detail-tags">
                                <span class="tmr-detail-label"><?= ViewEscape::escape($detail->label) ?></span>
                                <span class="tmr-detail-items">
                                    <?php foreach ($detail->items as $item): ?>
                                        <?= Badge::html($item['text'], BadgeTone::forReportTag($detail->tone), wrap: true, attributes: $item['title'] !== '' ? ['data-tooltip' => $item['title']] : []) ?>
                                    <?php endforeach; ?>
                                </span>
                            </div>
                        <?php elseif ($detail->kind === FileReportDetail::OUTPUT): ?>
                            <pre class="tmr-detail-output"><?= ViewEscape::escape($detail->text) ?></pre>
                        <?php else: ?>
                            <p class="tmr-detail-text"><?= OptionName::marked($detail->text) ?></p>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
        <div class="tmr-actions">
            <?php if (in_array($unitRow->status, [TaskMonitorRowStatus::Failed, TaskMonitorRowStatus::Blocked], true) && $firstFileId > 0): ?>
                <button class="btn btn--sm btn--quiet tmr-retry-btn" type="button"
                        data-tooltip="Run the task again on every file of <?= ViewEscape::escape($unitRow->name) ?>"
                        hx-post="/ui/tasks/<?= $jobId ?>/retry"
                        hx-vals="<?= ViewEscape::jsonAttribute(($unitRow->status === TaskMonitorRowStatus::Blocked ? ['blocked' => '1'] : []) + ['media_file_ids' => (string) $firstFileId]) ?>"
                        hx-swap="none"
                        data-hx-after-request="task-monitor.retried">
                    <i class="fa-solid fa-rotate-right" aria-hidden="true"></i> Retry
                </button>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($unitRow->open): ?>
        <div class="tmr-unit-files" id="<?= ViewEscape::escape($unitFilesId) ?>" role="list" aria-label="Files of <?= ViewEscape::escape($unitRow->name) ?>">
            <?php foreach ($unitFiles as $row):
                $inUnit = true;
                include __DIR__ . '/task-monitor-row.php';
            endforeach; ?>
            <?php if ($fileTotal > count($unitFiles)): ?>
                <p class="tmr-unit-more">The first <?= ViewEscape::escape(CountFormatter::format(count($unitFiles))) ?> of <?= ViewEscape::escape(CountFormatter::format($fileTotal)) ?> files are listed.</p>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>
