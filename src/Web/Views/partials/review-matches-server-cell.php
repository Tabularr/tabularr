<?php

declare(strict_types=1);

use App\Web\Presenters\ViewEscape;

/**
 * A media server's cell in a season table, on the row of the order the server shows the series
 * in: how many files it shows as the wrong episode, how many are missing, and how many it shows as
 * an episode Tabularr cannot tell, each value on a line of its own, whose non-breaking space the
 * presenter puts in so a number never wraps apart from its word, or All correct, or Not read yet. On a card a cell with wrong files is a button that opens that server's Set
 * Episode Order over the page, on the order it shows now, with those files marked. Elsewhere the
 * count is orange text. A server that holds a read of the series Set Episode Order kept asks for
 * its cell from that read as the table is drawn, which asks the server nothing, and the answer
 * takes the place of the cell, which shows what a sync stored until then. Where the kept read is
 * older than the sync's last change or gives no count, the answer is empty and the cell stays.
 *
 * @var array{values: list<string>, connection: string, type: string, wrong: bool, kept?: bool} $serverShows
 * @var bool $serverOpens Whether the cell may open Set Episode Order, which only a card's may.
 * @var int $seasonTitleId The series the cell's Set Episode Order opens for.
 */
$kept = $serverShows['kept'] ?? false;
$keptUrl = '/partials/title/' . $seasonTitleId . '/set-episode-order/shows-now?' . http_build_query(['connection' => $serverShows['connection'], 'opens' => $serverOpens ? '1' : '0'], '', '&', PHP_QUERY_RFC3986);
$opens = $serverShows['wrong'] && $serverOpens && $serverShows['connection'] !== '';
$tip = 'Shows these files in Set Episode Order in ' . ($serverShows['type'] === '' ? 'Media Servers' : $serverShows['type']) . ', and what fixes them.';
?>
<?php if ($kept): ?><span hx-get="<?= ViewEscape::escape($keptUrl) ?>" hx-trigger="load" hx-swap="outerHTML"><?php endif; ?><?php if ($opens): ?><button type="button" class="btn btn--link btn--inline" data-action="set-episode-order.open-dialog" data-set-order-mode="set" data-set-order-titles="<?= (int) $seasonTitleId ?>" data-set-order-wish="now" data-set-order-connection="<?= ViewEscape::escape($serverShows['connection']) ?>" data-tooltip="<?= ViewEscape::escape($tip) ?>" data-server-shows><?php endif; ?><?php if ($serverShows['wrong']): ?><span class="pm-reach__wrong"><?php endif; ?><?php foreach ($serverShows['values'] as $index => $value): ?><?php if ($index > 0): ?><br><?php endif; ?><?= ViewEscape::escape($value) ?><?php endforeach; ?><?php if ($serverShows['wrong']): ?></span><?php endif; ?><?php if ($opens): ?></button><?php endif; ?><?php if ($kept): ?></span><?php endif; ?>
