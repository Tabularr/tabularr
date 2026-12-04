<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\TaskMessageText;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The task monitor's failures box: a run's failures grouped by cause, the most common first,
 * while the footer offers a retry.
 *
 * Five failures with two causes read as two problems, each with the folder its files share
 * when they share one, which is usually the fix. A cause is a button to the Failed tab.
 * A cause shows two lines and its full text on hover, and the causes scroll within a
 * fixed height, so a long message never takes the file list's room. A cause reads through
 * {@see TaskMessageText::forDisplay()}, as the Task Dashboard's rows do.
 * Every pull of `/files` sends the box again out of band, so its counts are the pull's, and
 * a run with no failures sends it empty and hidden. Hiding its causes is a class on the
 * modal, so a pull does not open it again.
 *
 * @param int $jobId
 * @param int $failedCount The run's failed files.
 * @param list<array{reason: string, count: int, folder: string}> $failureGroups
 * @param bool $oob Whether this renders as an out-of-band swap.
 */
$jobId = Cast::toInt($jobId ?? 0);
$failedCount = Cast::toInt($failedCount ?? 0);
/** @var list<array{reason: string, count: int, folder: string}> $failureGroups */
$failureGroups = is_array($failureGroups ?? null) ? $failureGroups : [];
$oob = (bool) ($oob ?? false);

$shownGroups = array_slice($failureGroups, 0, 5);
$moreCauses = max(0, count($failureGroups) - count($shownGroups));
?>
<div class="tm-failures" id="tm-failures"<?= $oob ? ' hx-swap-oob="true"' : '' ?><?= $failedCount > 0 ? '' : ' hidden' ?>>
    <?php if ($failedCount > 0): ?>
        <div class="tm-failures-head">
            <i class="<?= Icon::StatusFailed->classes() ?> tm-failures-icon" aria-hidden="true"></i>
            <button type="button" class="tm-failures-title" data-action="task-monitor.toggle-failures" aria-controls="tm-failures-causes">
                <?= ViewEscape::escape(CountFormatter::withNoun($failedCount, 'file', 'files')) ?> failed
                <i class="fa-solid fa-chevron-up tm-failures-chevron" aria-hidden="true"></i>
            </button>
            <span class="tm-failures-retried" data-retried></span>
        </div>
        <div class="tm-failures-causes" id="tm-failures-causes">
            <?php foreach ($shownGroups as $group): ?>
                <?php
                $reason = TaskMessageText::forDisplay($group['reason']);
                $reason = $reason !== '' ? $reason : 'Failed';
                ?>
                <button type="button" class="tm-failure-cause" data-action="task-monitor.set-tab" data-tab="failed">
                    <span class="tm-failure-reason"<?= ValueTitle::attribute($reason) ?>><?= ViewEscape::escape($reason) ?></span>
                    <span class="tm-failure-count" data-tooltip="Show the failed files"><?= ViewEscape::escape(CountFormatter::withNoun($group['count'], 'file', 'files')) ?></span>
                    <?php if ($group['folder'] !== ''): ?>
                        <span class="tm-failure-folder"<?= ValueTitle::attribute($group['folder']) ?>><?= ViewEscape::escape($group['folder']) ?></span>
                    <?php endif; ?>
                </button>
            <?php endforeach; ?>
            <?php if ($moreCauses > 0): ?>
                <span class="tm-failure-more"><?= ViewEscape::escape(CountFormatter::withNoun($moreCauses, 'more cause', 'more causes')) ?></span>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>
