<?php

declare(strict_types=1);

use App\Core\Utils\DateFormatter;
use App\MediaServer\EpisodeOrders\OrderChange;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\OrderChangeResult;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The series whose order the app set, on Metadata Matches' Episode Orders view, each with the media
 * server it was set on. One whose order was changed on that server afterward has no undo, because the
 * old order would overwrite that choice.
 *
 * @var list<OrderChange> $changes
 * @var DateFormatter|null $dateFormatter
 */
$dateFormatter = $dateFormatter ?? null;
?>
<div class="so-box">
<table class="data-table data-table--sm so-list">
    <thead><tr><th>Series</th><th>Server</th><th>Order Before</th><th>Order Now</th><th>Changed</th><th>Result</th><th class="data-table__fit"></th></tr></thead>
    <tbody>
    <?php foreach ($changes as $change): ?>
        <tr<?= $change->changedSince() || $change->titleId === null ? ' class="is-disabled"' : '' ?>>
            <td class="so-name data-table__fill"<?= ValueTitle::attribute($change->title) ?>><?= ViewEscape::name($change->title) ?></td>
            <td class="data-table__fit" data-so-label="Server"<?= ValueTitle::attribute($change->serverName) ?>><?= ViewEscape::name($change->serverName) ?></td>
            <td class="data-table__fit data-table__muted" data-so-label="Order Before"><?= ViewEscape::name($change->orderBeforeName) ?></td>
            <td class="data-table__fit" data-so-label="Order Now"><?= ViewEscape::name($change->orderAfterName) ?></td>
            <td class="data-table__fit data-table__muted" data-so-label="Changed"><?= $dateFormatter !== null ? $dateFormatter->eventHtml($change->changedAt) : ViewEscape::escape($change->changedAt) ?></td>
            <?php $result = OrderChangeResult::of($change); ?>
            <td class="data-table__fit so-result"<?= $result === null ? '' : ' data-so-label="Result"' ?>><?php if ($result !== null): ?><?= Badge::html($result->word, $result->tone, small: true) ?><span class="so-result__text"><?= OptionName::marked($result->sentence) ?></span><?php endif; ?></td>
            <td class="data-table__actions">
                <?php if ($change->titleId === null): ?>
                    <?= Badge::html('No longer in the library', BadgeTone::Muted, small: true) ?>
                <?php elseif ($change->changedSince()): ?>
                    <?= Badge::html('Changed in ' . ($change->serverName !== '' ? $change->serverName : 'the media server') . ' since', BadgeTone::Muted, small: true) ?>
                <?php else: ?>
                    <button type="button" class="btn btn--sm" data-action="set-episode-order.open-dialog" data-set-order-mode="undo" data-set-order-titles="<?= (int) $change->titleId ?>">Undo…</button>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
