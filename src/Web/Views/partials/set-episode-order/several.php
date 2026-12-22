<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\MediaServer\EpisodeOrders\KeptOrderSummary;
use App\MediaServer\EpisodeOrders\OrderTarget;
use App\Web\Config\Icon;
use App\Web\Controllers\SetEpisodeOrderController;
use App\Web\Presenters\ComboField;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The series of the dialog for several, in three panes of which one shows at a time. Step one lists
 * the series a page at a time, each in a table part of its own that the server's answer replaces, and a
 * person chooses each one's order there. Review at the end of a series' row opens its page, its
 * episodes in place of the list, and the page's Review moves to step two for that series. Choose
 * Several shows a box before each series, and the Review at the dialog's foot moves to step two for
 * the checked series. Step two lists the series sent, with their new order, their libraries, and
 * what happens to their watch history.
 *
 * `app/set-episode-order` shows the pane of the step the dialog is at, by `data-set-order-on`, as it
 * shows the buttons at the dialog's foot, and fills the pane of one series and the list of step two.
 *
 * A series whose read was kept from an earlier open carries what the dialog drew of it then, so the
 * filters count it and Set Order sends it while its page is not shown. `app/set-episode-order` draws
 * the shown page from the kept reads, checks them with the server, and reads the others.
 *
 * @var string $mode One of the controller's dialogs.
 * @var list<OrderTarget> $targets
 * @var string $wish The order each series is asked to follow.
 * @var array<int, string> $wishes The order a series is asked to follow where it is not `$wish`, by title id.
 * @var array<int, KeptOrderSummary> $kept What was kept of each series in that order, by title id.
 * @var list<int> $checked The series a person checked before the dialog was drawn again. Every other series starts unchecked.
 * @var int $pageSize Series on one page.
 * @var string $serverType The name of the server's type, such as Plex or Jellyfin, which the buttons and the waiting rows name.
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
$orderLabel = $mode === SetEpisodeOrderController::UNDO ? 'Order After' : 'New Order';
?>
<div class="so-step" data-set-order-on="choose">
<div class="list-toolbar">
    <?php if ($mode === SetEpisodeOrderController::SET): ?>
        <?= ComboField::html(SetEpisodeOrderController::wishes(), $wish, ['ariaLabel' => 'Order for every series', 'className' => 'combobox--sm combobox--fit', 'changeEvent' => true], ['class' => 'so-wish', 'data-action-change' => 'set-episode-order.wish', 'data-set-order-all' => true]) ?>
    <?php endif; ?>
    <?= ToggleSwitch::html(false, ['data-action-change' => 'set-episode-order.pick-several', 'data-set-order-pick-several' => true], 'Choose Several', small: true, extra: 'so-pick') ?>
    <div class="segmented-control segmented-control--sm so-filter" role="group" aria-label="Series">
        <?php foreach ($filters as [$value, $label]): ?>
            <button type="button" class="segmented-control__item" aria-pressed="<?= $value === '' ? 'true' : 'false' ?>" data-action="set-episode-order.filter" data-set-order-filter="<?= ViewEscape::escape($value) ?>"><?= ViewEscape::escape($label) ?> <span class="segmented-control__count"><?= ViewEscape::escape(CountFormatter::format($count($value))) ?></span></button>
        <?php endforeach; ?>
    </div>
    <?php // The progress stands on the line of the buttons it waits on, and gives way before they do.?>
    <div class="list-toolbar__end so-toolbar__end so-toolbar__end--line">
        <span class="data-table__muted so-progress" data-set-order-progress role="status"></span>
        <button type="button" class="btn btn--sm" data-action="set-episode-order.read-again" data-tooltip="<?= ViewEscape::escape('Reads every series on this page from ' . $serverType . ' again, whether or not it changed.') ?>"><?= Icon::Rescan->html() ?> Read Again from <?= ViewEscape::escape($serverType) ?></button>
        <?php if ($mode === SetEpisodeOrderController::SET): ?>
            <button type="button" class="btn btn--sm" data-action="set-episode-order.new-orders" data-set-order-new-orders data-set-order-on-pick="several" data-tooltip="<?= ViewEscape::escape('Fetches the checked series\' orders from TMDB and TVDB again and asks ' . $serverType . ' to refresh their metadata.') ?>"><?= Icon::EpisodeOrder->html() ?> Look for New Orders</button>
        <?php endif; ?>
    </div>
</div>
<div class="so-table" data-set-order-table>
<table class="data-table data-table--sm so-list so-series">
    <colgroup><col class="so-series__check"><col class="so-series__name"><col class="so-series__now"><col class="so-series__new"><col class="so-series__episodes"><col class="so-series__review"></colgroup>
    <thead><tr><th class="data-table__fit so-check"><input type="checkbox" id="set-episode-order-select-all" aria-label="Check every series the filter shows" data-tooltip="Checks or unchecks every series the filter shows, on every page." data-set-order-check-all data-action-change="set-episode-order.check-all"></th><th>Series</th><th>Order Now</th><th><?= $orderLabel ?></th><th>Result</th><th><span class="sr-only">Review</span></th></tr></thead>
    <?php foreach ($targets as $index => $target): ?>
        <?php
        $summary = $kept[$target->titleId] ?? null;
        $isChecked = in_array($target->titleId, $checked, true);
        ?>
        <tbody data-set-order-series="<?= (int) $target->titleId ?>" data-set-order-wish="<?= ViewEscape::escape($wishes[$target->titleId] ?? $wish) ?>"<?= $isChecked ? ' data-set-order-checked' : '' ?><?= $index >= $pageSize ? ' hidden' : '' ?>>
            <?php if ($summary !== null): ?>
                <tr<?= $summary->blocked ? ' class="is-disabled"' : '' ?> data-set-order-read data-set-order-summary data-set-order-order="<?= ViewEscape::escape($summary->order) ?>"
                    data-set-order-not-right="<?= (int) $summary->notRight ?>" data-set-order-mixes="<?= (int) $summary->mixes ?>"<?= $summary->preserve ? ' data-set-order-preserve' : '' ?><?= $summary->blocked ? ' data-set-order-blocked' : '' ?>>
                    <td class="data-table__fit so-check"><input type="checkbox"<?= $summary->blocked ? ' disabled' : ($isChecked ? ' checked' : '') ?> aria-label="<?= ViewEscape::escape($target->name) ?>" data-set-order-check data-action-change="set-episode-order.checked"></td>
                    <td class="so-name"><span class="so-name__text"<?= ValueTitle::attribute($target->name) ?>><?= ViewEscape::name($target->name) ?></span></td>
                    <td colspan="4"><span class="data-table__muted" data-set-order-waiting="Reading…">Kept from an earlier read.</span></td>
                </tr>
            <?php else: ?>
                <tr>
                    <td class="data-table__fit so-check"><input type="checkbox"<?= $isChecked ? ' checked' : '' ?> aria-label="<?= ViewEscape::escape($target->name) ?>" data-set-order-check data-action-change="set-episode-order.checked"></td>
                    <td class="so-name"><span class="so-name__text"<?= ValueTitle::attribute($target->name) ?>><?= ViewEscape::name($target->name) ?></span></td>
                    <td colspan="4"><span class="data-table__muted" data-set-order-waiting="Reading…">Not read from <?= ViewEscape::escape($serverType) ?> yet.</span></td>
                </tr>
            <?php endif; ?>
        </tbody>
    <?php endforeach; ?>
</table>
</div>
<div data-set-order-pager><?php require __DIR__ . '/pager.php'; ?></div>
</div>
<?php // The page of one series, which its Review opens in place of the list, under a crumb back to it.?>
<div class="so-step so-detail" data-set-order-on="detail" data-set-order-detail hidden>
    <nav class="so-crumb" aria-label="Where you are">
        <button type="button" class="btn btn--link" data-action="set-episode-order.back">All Series</button>
        <?= Icon::PathSeparator->html() ?>
        <span class="so-crumb__here" data-set-order-crumb></span>
    </nav>
    <div class="so-detail__body" data-set-order-detail-body></div>
</div>
<?php // Step two lists only the checked series, which app/set-episode-order fills from each row's template.?>
<div class="so-step" data-set-order-on="confirm" hidden>
    <p class="modal-description" data-set-order-confirm-text></p>
    <div class="so-table">
        <table class="data-table data-table--sm data-table--sticky so-list so-series so-confirm">
            <colgroup><col class="so-confirm__name"><col class="so-confirm__order"><col class="so-confirm__libraries"><col></colgroup>
            <thead><tr><th>Series</th><th><?= $orderLabel ?></th><th>Libraries</th><th>Watch History</th></tr></thead>
            <tbody data-set-order-confirm-rows></tbody>
        </table>
    </div>
</div>
