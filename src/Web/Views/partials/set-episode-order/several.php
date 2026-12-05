<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\MediaServer\EpisodeOrders\KeptOrderSummary;
use App\MediaServer\EpisodeOrders\OrderTarget;
use App\Web\Config\Icon;
use App\Web\Controllers\SetEpisodeOrderController;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The series of the dialog for several, each in a table part of its own that Plex's answer replaces,
 * shown a page at a time.
 *
 * A series whose read was kept from an earlier open carries what the dialog drew of it then, so the
 * filters count it and Set Order sends it while its page is not shown. `app/set-episode-order` draws
 * the shown page from the kept reads, checks them with Plex, and reads the others.
 *
 * @var string $mode One of the controller's dialogs.
 * @var list<OrderTarget> $targets
 * @var string $wish The order each series is asked to follow.
 * @var array<int, KeptOrderSummary> $kept What was kept of each series in that order, by title id.
 * @var list<int> $checked The series a person checked before the dialog was drawn again. Every other series starts unchecked.
 * @var int $pageSize Series on one page.
 */
$filters = [['', 'All'], ['not-right', 'Not Right'], ['mixes', 'Watch History Mixes'], ['blocked', 'Cannot Be Set'], ['unread', 'Not Read Yet']];
$page = 1;
$total = count($targets);
$unreadCount = count(array_filter($targets, static fn(OrderTarget $target): bool => !isset($kept[$target->titleId])));
$count = static fn(string $filter): int => match ($filter) {
    ''          => count($targets),
    'unread'    => $unreadCount,
    'not-right' => count(array_filter($kept, static fn(KeptOrderSummary $summary): bool => $summary->notRight > 0)),
    'mixes'     => count(array_filter($kept, static fn(KeptOrderSummary $summary): bool => $summary->mixes > 0)),
    default     => count(array_filter($kept, static fn(KeptOrderSummary $summary): bool => $summary->blocked)),
};
?>
<div class="list-toolbar">
    <?php if ($mode === SetEpisodeOrderController::SET): ?>
        <select class="control control--sm so-wish" aria-label="Order for every series" data-action-change="set-episode-order.wish" data-set-order-all>
            <?php foreach (SetEpisodeOrderController::wishes() as $choice): ?>
                <option value="<?= ViewEscape::escape($choice['value']) ?>"<?= $choice['value'] === $wish ? ' selected' : '' ?>><?= ViewEscape::escape($choice['label']) ?></option>
            <?php endforeach; ?>
        </select>
    <?php endif; ?>
    <div class="segmented-control segmented-control--sm so-filter" role="group" aria-label="Series">
        <?php foreach ($filters as [$value, $label]): ?>
            <button type="button" class="segmented-control__item" aria-pressed="<?= $value === '' ? 'true' : 'false' ?>" data-action="set-episode-order.filter" data-set-order-filter="<?= ViewEscape::escape($value) ?>"><?= ViewEscape::escape($label) ?> <span class="segmented-control__count"><?= ViewEscape::escape(CountFormatter::format($count($value))) ?></span></button>
        <?php endforeach; ?>
    </div>
    <?php // The progress stands on the line of the buttons it waits on, and gives way before they do.?>
    <div class="list-toolbar__end so-toolbar__end so-toolbar__end--line">
        <span class="data-table__muted so-progress" data-set-order-progress role="status"></span>
        <button type="button" class="btn btn--sm" data-action="set-episode-order.read-again" data-tooltip="Reads every series on this page from Plex again, whether or not it changed."><?= Icon::Rescan->html() ?> Read Again from Plex</button>
        <?php if ($mode === SetEpisodeOrderController::SET): ?>
            <button type="button" class="btn btn--sm" data-action="set-episode-order.new-orders" data-set-order-new-orders data-tooltip="Fetches the orders of the checked series on this page from TMDB again and asks Plex to refresh them."><?= Icon::EpisodeOrder->html() ?> Look for New Orders</button>
        <?php endif; ?>
    </div>
</div>
<div class="so-table" data-set-order-table>
<table class="data-table data-table--sm so-list so-series">
    <colgroup><col class="so-series__check"><col class="so-series__name"><col class="so-series__now"><col class="so-series__new"><col class="so-series__libraries"><col class="so-series__episodes"><col class="so-series__watch"></colgroup>
    <thead><tr><th class="data-table__fit so-check"><input type="checkbox" id="set-episode-order-select-all" aria-label="Check every series the filter shows" data-tooltip="Checks or unchecks every series the filter shows, on every page." data-set-order-check-all data-action-change="set-episode-order.check-all"></th><th>Series</th><th>Order Now</th><th><?= $mode === SetEpisodeOrderController::UNDO ? 'Order After' : 'New Order' ?></th><th>Libraries</th><th>Episodes</th><th>Watch History</th></tr></thead>
    <?php foreach ($targets as $index => $target): ?>
        <?php
        $summary = $kept[$target->titleId] ?? null;
        $isChecked = in_array($target->titleId, $checked, true);
        ?>
        <tbody data-set-order-series="<?= (int) $target->titleId ?>" data-set-order-wish="<?= ViewEscape::escape($wish) ?>"<?= $isChecked ? ' data-set-order-checked' : '' ?><?= $index >= $pageSize ? ' hidden' : '' ?>>
            <?php if ($summary !== null): ?>
                <tr<?= $summary->blocked ? ' class="is-disabled"' : '' ?> data-set-order-read data-set-order-summary data-set-order-order="<?= ViewEscape::escape($summary->order) ?>"
                    data-set-order-not-right="<?= (int) $summary->notRight ?>" data-set-order-mixes="<?= (int) $summary->mixes ?>"<?= $summary->preserve ? ' data-set-order-preserve' : '' ?><?= $summary->blocked ? ' data-set-order-blocked' : '' ?>>
                    <td class="data-table__fit so-check"><input type="checkbox"<?= $summary->blocked ? ' disabled' : ($isChecked ? ' checked' : '') ?> aria-label="<?= ViewEscape::escape($target->name) ?>" data-set-order-check data-action-change="set-episode-order.checked"></td>
                    <td class="so-name"><span class="so-name__text"<?= ValueTitle::attribute($target->name) ?>><?= ViewEscape::escape($target->name) ?></span></td>
                    <td colspan="5"><span class="data-table__muted" data-set-order-waiting="Reading…">Kept from an earlier read.</span></td>
                </tr>
            <?php else: ?>
                <tr>
                    <td class="data-table__fit so-check"><input type="checkbox"<?= $isChecked ? ' checked' : '' ?> aria-label="<?= ViewEscape::escape($target->name) ?>" data-set-order-check data-action-change="set-episode-order.checked"></td>
                    <td class="so-name"><span class="so-name__text"<?= ValueTitle::attribute($target->name) ?>><?= ViewEscape::escape($target->name) ?></span></td>
                    <td colspan="5"><span class="data-table__muted" data-set-order-waiting="Reading…">Not read from Plex yet.</span></td>
                </tr>
            <?php endif; ?>
        </tbody>
    <?php endforeach; ?>
</table>
</div>
<div data-set-order-pager><?php require __DIR__ . '/pager.php'; ?></div>
