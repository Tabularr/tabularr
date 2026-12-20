<?php

declare(strict_types=1);

use App\Core\Utils\DateFormatter;
use App\Web\Config\Icon;
use App\Web\Controllers\SetEpisodeOrderController;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\ComboField;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\OrderPreview;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * One series of the dialog for several in step one, where a person chooses its order. Its box
 * starts unchecked, and `app/set-episode-order` checks it again when a person checked the series
 * before. Review at the end of the row opens the series' page, its episodes in place of the list,
 * and is off with the reason in its tooltip when the series cannot be set to the order chosen, such
 * as when Plex shows the series in it already.
 *
 * Order Now gives the order's name first, on up to two lines, and Result gives the preview's line,
 * such as "12 not right of 89". A read more than a week old marks the name, and Read Again from
 * Plex in the toolbar reads the page again. The template holds what step two shows of the series:
 * its name, its new order as text, its libraries, and what happens to its watch history.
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
$summary = $preview->episodesLine();
$stale = $preview->isStale($now);
$newOrder = $show === null || $preview->orderId === null ? '' : $show->orderText($preview->orderId);
// An order's name breaks only before its parenthesis, so "The Movie Database" stands over "(Production Seasons)".
$cut = strrpos($newOrder, ' (');
$orderName = $cut === false ? $newOrder : substr($newOrder, 0, $cut);
$orderKind = $cut === false ? '' : substr($newOrder, $cut + 1);
$badges = $preview->problem === '' ? $preview->markBadges() : [];
$orderLabel = $mode === SetEpisodeOrderController::UNDO ? 'Order After' : 'New Order';
// Review opens the series' page only when the series can be set to the order chosen, and says why not otherwise.
$whyNot = match (true) {
    $can                               => '',
    $preview->problem !== ''           => $preview->problem,
    $preview->plan?->isSame() === true => $preview->server . ' shows this series in this order already.',
    default                            => 'Choose a new order for this series first.',
};
?>
<tr<?= $can ? '' : ' class="is-disabled"' ?> data-set-order-read data-set-order-order="<?= ViewEscape::escape($preview->wish()) ?>"
    data-set-order-not-right="<?= (int) ($preview->plan?->notRight() ?? 0) ?>" data-set-order-mixes="<?= (int) $preview->marksCanMove() ?>"<?= $preview->preservesWatchHistory() ? ' data-set-order-preserve' : '' ?><?= $can ? '' : ' data-set-order-blocked' ?><?= $preview->kept ? ' data-set-order-kept' : '' ?>>
    <td class="data-table__fit so-check"><input type="checkbox"<?= $can ? '' : ' disabled' ?> aria-label="<?= ViewEscape::escape($preview->name) ?>" data-set-order-check data-action-change="set-episode-order.checked"><template data-set-order-confirm>
        <td class="so-name"><span class="so-name__text"<?= ValueTitle::attribute($preview->name) ?>><?= ViewEscape::name($preview->name) ?></span></td>
        <td class="so-order" data-so-label="<?= $orderLabel ?>"><span class="so-order-name"><?= ViewEscape::name($orderName) ?></span><?php if ($orderKind !== ''): ?> <span class="so-order-kind"><?= ViewEscape::escape($orderKind) ?></span><?php endif; ?></td>
        <td data-so-label="Libraries"><?php foreach ($preview->libraries() as $library): ?><span class="so-library"<?= ValueTitle::attribute($library) ?>><?= ViewEscape::name($library) ?></span><?php endforeach; ?></td>
        <td<?= $badges === [] ? '' : ' data-so-label="Watch History"' ?>><?= Badge::parts($badges, small: true) ?></td>
    </template></td>
    <td class="so-name"><div class="so-name__line">
        <span class="so-name__text"<?= ValueTitle::attribute($preview->name) ?>><?= ViewEscape::name($preview->name) ?></span>
        <?php if ($stale): ?><?= Badge::html('Out of Date', BadgeTone::Warning, small: true, attributes: ['data-tooltip' => 'Tabularr read this series from ' . $preview->server . ' more than a week ago.']) ?><?php endif; ?>
    </div></td>
    <td class="so-now"<?= ValueTitle::attribute($orderNow) ?> data-so-label="Order Now"><span class="so-now__text"><?= ViewEscape::escape($orderNow) ?></span><?php if ($show?->noLongerUpdated() === true): ?> <span class="so-now__note"><?= OptionName::marked(OrderPreview::DEPRECATED_NOTE) ?></span><?php endif; ?></td>
    <td<?= $show === null || ($mode !== SetEpisodeOrderController::SET && $preview->orderId === null) ? '' : ' data-so-label="' . $orderLabel . '"' ?>>
        <?php if ($show !== null && $mode === SetEpisodeOrderController::SET): ?>
            <?= ComboField::html($preview->comboOptions(), $preview->comboValue(), ['ariaLabel' => 'New order of ' . $preview->name, 'className' => 'combobox--sm', 'changeEvent' => true], ['class' => 'so-row-wish', 'data-action-change' => 'set-episode-order.row-wish']) ?>
            <?php $deprecatedCost = $preview->deprecatedCost($dateFormatter ?? new DateFormatter()); ?>
            <?php if ($deprecatedCost !== ''): ?><span class="so-now__note" data-tooltip="<?= ViewEscape::escape($deprecatedCost) ?>"><?= OptionName::marked(OrderPreview::DEPRECATED_NOTE) ?></span><?php endif; ?>
        <?php elseif ($show !== null && $preview->orderId !== null): ?>
            <?= ViewEscape::escape($newOrder) ?>
        <?php endif; ?>
    </td>
    <td class="so-episodes" data-so-label="Result">
        <?php if ($preview->problem !== ''): ?>
            <?php // The reason is a sentence, so it is muted text and not a chip, cut to two lines so a long one never grows its row past the others, and the whole of it shows on hover.?>
            <span class="so-result__note"<?= ValueTitle::attribute($preview->problem) ?>><?= ViewEscape::escape($preview->problem) ?></span>
        <?php elseif ($summary !== null): ?>
            <?= Badge::html($summary['text'], $summary['tone'], small: true) ?>
        <?php endif; ?>
    </td>
    <td class="so-review">
        <?php // Review stays in its place when it is off, with the reason in its tooltip, so the column keeps one width.?>
        <button type="button" class="btn btn--sm so-review__btn" data-action="set-episode-order.open-series"<?= $can ? ' aria-label="' . ViewEscape::escape('Review ' . $preview->name) . '"' : ' disabled data-tooltip="' . ViewEscape::escape($whyNot) . '"' ?>>Review <?= Icon::Forward->html() ?></button>
    </td>
</tr>
