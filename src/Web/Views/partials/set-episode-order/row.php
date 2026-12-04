<?php

declare(strict_types=1);

use App\Core\Utils\DateFormatter;
use App\Web\Config\Icon;
use App\Web\Controllers\SetEpisodeOrderController;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\OrderPreview;
use App\Web\Presenters\ViewEscape;

/**
 * One series of the dialog for several, with its episodes in a row below that opens. Its box starts
 * unchecked, and `app/set-episode-order` checks it again when a person checked the series before.
 *
 * Each cell holds one line: Order Now gives the order's name first, so a cut keeps the part that
 * tells orders apart, and Episodes gives the preview's line, such as "12 not right of 89". A read more than a week old marks the name, and Read Again from Plex in the
 * toolbar reads the page again.
 *
 * @var OrderPreview $preview
 * @var string $mode One of the controller's dialogs.
 * @var string $connection
 * @var bool $allowed
 * @var DateFormatter|null $dateFormatter The request's, for when the series was read.
 * @var int $now
 */
$dateFormatter = $dateFormatter ?? null;
$now = $now ?? time();
$can = $preview->canBeSet();
$show = $preview->shows[0] ?? null;
$orderNow = $show === null ? '' : $show->orderNameFirst($show->orderId);
$plan = $preview->plan;
$summary = $preview->episodesLine();
$stale = $preview->isStale($now);
?>
<tr<?= $can ? '' : ' class="is-disabled"' ?> data-set-order-read data-set-order-order="<?= ViewEscape::escape($preview->wish()) ?>"
    data-set-order-not-right="<?= (int) ($preview->plan?->notRight() ?? 0) ?>" data-set-order-mixes="<?= (int) ($preview->mixes() + $preview->moves()) ?>"<?= $preview->preservesWatchHistory() ? ' data-set-order-preserve' : '' ?><?= $can ? '' : ' data-set-order-blocked' ?><?= $preview->kept ? ' data-set-order-kept' : '' ?>>
    <td class="data-table__fit so-check"><input type="checkbox"<?= $can ? '' : ' disabled' ?> aria-label="<?= ViewEscape::escape($preview->name) ?>" data-set-order-check data-action-change="set-episode-order.checked"></td>
    <td class="so-name"><div class="so-name__line">
        <?php if ($preview->plan !== null && !$preview->plan->isSame()): ?>
            <button type="button" class="btn btn--ghost btn--sm btn--icon so-expand" aria-expanded="false" aria-label="<?= ViewEscape::escape('Episodes of ' . $preview->name) ?>" data-action="set-episode-order.open"><?= Icon::ExpandRow->html() ?></button>
        <?php endif; ?>
        <span class="so-name__text" title="<?= ViewEscape::escape($preview->name) ?>"><?= ViewEscape::escape($preview->name) ?></span>
        <?php if ($stale): ?><?= Badge::html('Out of Date', BadgeTone::Warning, small: true, attributes: ['title' => 'Tabularr read this series from Plex more than a week ago, so Plex may show something else now. Read Again from Plex reads it again.']) ?><?php endif; ?>
    </div></td>
    <td class="so-now" title="<?= ViewEscape::escape($show === null ? '' : $show->orderText($show->orderId)) ?>" data-so-label="Order Now"><?= ViewEscape::escape($orderNow) ?></td>
    <td<?= $show === null || ($mode !== SetEpisodeOrderController::SET && $preview->orderId === null) ? '' : ' data-so-label="' . ($mode === SetEpisodeOrderController::UNDO ? 'Order After' : 'New Order') . '"' ?>>
        <?php if ($show !== null && $mode === SetEpisodeOrderController::SET): ?>
            <select class="control control--sm" aria-label="<?= ViewEscape::escape('New order of ' . $preview->name) ?>" data-action-change="set-episode-order.row-wish">
                <?php if ($preview->orderId === null): ?><option value="" selected>Choose…</option><?php endif; ?>
                <?php foreach ($preview->choices() as $choice): ?>
                    <option value="<?= ViewEscape::escape($choice['value']) ?>"<?= $choice['selected'] ? ' selected' : '' ?>><?= ViewEscape::escape($choice['label']) ?></option>
                <?php endforeach; ?>
            </select>
        <?php elseif ($show !== null && $preview->orderId !== null): ?>
            <?= ViewEscape::escape($show->orderText($preview->orderId)) ?>
        <?php endif; ?>
    </td>
    <td data-so-label="Libraries"><?php foreach ($preview->libraries() as $library): ?><span class="so-library" title="<?= ViewEscape::escape($library) ?>"><?= ViewEscape::escape($library) ?></span><?php endforeach; ?></td>
    <td class="so-episodes" data-so-label="Episodes">
        <?php if ($preview->problem !== ''): ?>
            <?= Badge::html(rtrim($preview->problem, '.'), BadgeTone::Warning, small: true, wrap: true) ?>
        <?php elseif ($summary !== null): ?>
            <?= Badge::html($summary['text'], $summary['tone'], small: true) ?><?php if ($summary['of'] !== ''): ?> <span class="data-table__muted"><?= ViewEscape::escape($summary['of']) ?></span><?php endif; ?>
        <?php endif; ?>
    </td>
    <td<?= $preview->problem === '' ? ' data-so-label="Watch History"' : '' ?>><?php foreach ($preview->problem === '' ? $preview->markBadges() : [] as $badge): ?><?= Badge::html($badge['text'], $badge['tone'], small: true) ?> <?php endforeach; ?></td>
</tr>
<?php if ($plan !== null && !$plan->isSame()): ?>
    <tr class="so-open" hidden>
        <td colspan="7"><div class="so-inner"><?php $changesOnly = true; require __DIR__ . '/episodes.php'; ?></div></td>
    </tr>
<?php endif; ?>
