<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\TaskLogLink;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * One page of a folder's events, newest first, under a heading per day.
 *
 * The first page is loaded into the Events tab. View More swaps its own foot for the next
 * page, so a heading already shown for a day is not repeated. A group of several files is a
 * disclosure that loads its files when it first opens.
 *
 * @param string $path Canonical folder path.
 *
 * @param list<array{
 *     key: string, status: string, tone: BadgeTone, label: string, icon: string, tags: list<string>,
 *     task: string, task_is_lead: bool, count: string, where: string,
 *     line: array{old: string, name: string, detail: string}|null,
 *     time: string, log_job_id: int, date: string
 * }> $rows
 *
 * @param string $shown_date The last day the page before this one shows.
 * @param int $next_before When the last group of this page ended.
 * @param string $next_key The last group of this page, or empty when nothing follows it.
 * @param bool $is_first Whether this is the first page.
 */

$path = Cast::toString($path ?? '');
$rows = $rows ?? [];
/** @var list<array{key: string, status: string, tone: BadgeTone, label: string, icon: string, tags: list<string>, task: string, task_is_lead: bool, count: string, where: string, line: array{old: string, name: string, detail: string}|null, time: string, log_job_id: int, date: string}> $rows */
$shownDate = Cast::toString($shown_date ?? '');
$nextBefore = Cast::toInt($next_before ?? 0);
$nextKey = Cast::toString($next_key ?? '');
$isFirst = (bool) ($is_first ?? true);
$eventsUrl = '/partials/history/folder/events?path=' . rawurlencode($path);
$filesUrl = '/partials/history/folder/events/files?path=' . rawurlencode($path);
?>
<?php if ($rows === [] && $isFirst): ?>
    <?= EmptyState::html('No events are recorded for this folder.', icon: Icon::TimeOutline) ?>
<?php endif; ?>
<?php foreach ($rows as $row): ?>
    <?php if ($row['date'] !== $shownDate): ?>
        <?php $shownDate = $row['date']; ?>
        <h4 class="history-events-day"><?= ViewEscape::escape($shownDate); ?></h4>
    <?php endif; ?>
    <?php $isGroup = $row['count'] !== ''; ?>
    <?php if ($isGroup): ?>
    <details class="history-event history-v--<?= ViewEscape::escape($row['status']); ?>">
        <summary class="history-event-head">
    <?php else: ?>
    <div class="history-event history-v--<?= ViewEscape::escape($row['status']); ?>">
        <div class="history-event-head">
    <?php endif; ?>
            <span class="history-v-node"><i class="<?= ViewEscape::escape($row['icon']); ?>" aria-hidden="true"></i></span>
            <span class="history-event-body">
                <span class="history-event-top">
                    <?= Badge::html($row['label'], $row['tone']); ?>
                    <?php foreach ($row['tags'] as $tag): ?>
                        <?= Badge::html($tag, BadgeTone::Neutral); ?>
                    <?php endforeach; ?>
                    <?php if ($row['task'] !== ''): ?>
                        <span<?= $row['task_is_lead'] ? ' class="history-event-task--lead"' : ''; ?>><?= ViewEscape::escape($row['task']); ?></span>
                    <?php endif; ?>
                    <?php if ($isGroup): ?>
                        <span><?= ViewEscape::escape($row['count']); ?></span>
                    <?php endif; ?>
                </span>
                <?php if ($row['line'] !== null): ?>
                    <?php $line = $row['line']; ?>
                    <span class="history-event-line">
                        <?php if ($line['old'] !== ''): ?>
                            <span class="history-event-name history-event-name--old"<?= ValueTitle::attribute($line['old']) ?>><?= ViewEscape::escape($line['old']); ?></span>
                        <?php endif; ?>
                        <span class="history-event-name"<?= ValueTitle::attribute($line['name']) ?>><?php if ($line['old'] !== ''): ?><i class="<?= Icon::ChangedTo->classes(); ?>" aria-label="became"></i><?php endif; ?><?= ViewEscape::name($line['name']); ?></span>
                        <?php if ($line['detail'] !== ''): ?>
                            <span class="history-event-name history-event-name--old"><?= OptionName::marked($line['detail']); ?></span>
                        <?php endif; ?>
                    </span>
                <?php else: ?>
                    <span class="history-event-line"><span class="history-event-name"><?= ViewEscape::escape($row['where']); ?></span></span>
                <?php endif; ?>
            </span>
            <span class="history-event-side">
                <?php if ($row['log_job_id'] > 0): ?>
                    <button type="button" class="btn btn--xs btn--quiet" <?= TaskLogLink::attributes($row['log_job_id'], stacked: true); ?>><?= Icon::ViewLog->html(); ?> View Log</button>
                <?php endif; ?>
                <span class="history-event-time"><?= ViewEscape::escape($row['time']); ?></span>
                <?php if ($isGroup): ?><i class="fa-solid fa-chevron-down history-event-chevron" aria-hidden="true"></i><?php endif; ?>
            </span>
    <?php if ($isGroup): ?>
        </summary>
        <ul class="history-event-files"
            hx-get="<?= ViewEscape::escape($filesUrl . '&key=' . rawurlencode($row['key'])); ?>"
            hx-trigger="toggle once from:closest details"
            hx-target="this"
            hx-swap="innerHTML">
            <li><?= EmptyState::loading('Loading files…'); ?></li>
        </ul>
    </details>
    <?php else: ?>
        </div>
    </div>
    <?php endif; ?>
<?php endforeach; ?>
<?php if ($nextKey !== ''): ?>
    <div class="history-events-foot">
        <button type="button" class="btn"
                hx-get="<?= ViewEscape::escape($eventsUrl . '&before=' . $nextBefore . '&key=' . rawurlencode($nextKey) . '&date=' . rawurlencode($shownDate)); ?>"
                hx-target="closest .history-events-foot"
                hx-swap="outerHTML">View More</button>
    </div>
<?php endif; ?>
