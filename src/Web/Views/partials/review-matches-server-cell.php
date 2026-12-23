<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\EpisodeServerShows;
use App\Web\Presenters\ViewEscape;

/**
 * A media server's cell in a season table, on the row of the order the server shows the series
 * in: how many files it shows as the wrong episode, how many it has not matched, how many are
 * missing, and how many it shows as an episode Tabularr cannot tell, each value on a line of its own, whose non-breaking space the
 * presenter puts in so a number never wraps apart from its word, or All correct, or Not read yet. On a card a cell with wrong, not matched, missing, or not known files is a button
 * that opens the dialog of the files that server shows wrong over the page, which changes
 * nothing, because only a card's panels change an order. Elsewhere the count is orange text. A server that holds a read of the series Set Episode Order kept asks for
 * its cell from that read as the table is drawn, which asks the server nothing, and the answer
 * takes the place of the cell, which shows what a sync stored until then. Where the kept read is
 * older than the sync's last change or gives no count, the answer is empty and the cell stays.
 * While the server is still applying the order Set Episode Order set, the cell shows the app's busy
 * icon and Updating in place of any count, with a tooltip that says why and when Tabularr reads the
 * series again, and opens the same dialog, which says the same. It looks the same while renamed files
 * of the series are not found on the server yet, and `data-reads-waiting` then has the card drawn
 * again when Tabularr has read the server. Where the server gave no answer when Tabularr read it for
 * those files, the cell says Not read yet with no busy icon, and its tooltip says so and when Tabularr
 * tries again. When that dialog reads the server, it tells
 * the page, and the cell of that series and server asks for its count again, so the cell always
 * shows the read the dialog showed. The cell's button keeps one id however often it is drawn, so
 * closing the dialog gives the focus back to the cell that opened it, whatever count it shows now.
 *
 * @var array{values: list<string>, connection: string, type: string, wrong: bool, kept?: bool, applying?: bool, unread?: bool, renamed?: bool, tip?: string} $serverShows
 * @var bool $serverOpens Whether the cell may open the dialog of the files the server shows wrong, which only a card's may.
 * @var int $seasonTitleId The series the cell's dialog opens for.
 */
$kept = $serverShows['kept'] ?? false;
$keptUrl = '/partials/title/' . $seasonTitleId . '/set-episode-order/shows-now?' . http_build_query(['connection' => $serverShows['connection'], 'opens' => $serverOpens ? '1' : '0'], '', '&', PHP_QUERY_RFC3986);
$applying = $serverShows['applying'] ?? false;
$noCount = $applying || ($serverShows['unread'] ?? false);
$opens = ($serverShows['wrong'] || $noCount) && $serverOpens && $serverShows['connection'] !== '';
$server = $serverShows['type'] === '' ? 'the media server' : $serverShows['type'];
$tip = $noCount ? ($serverShows['tip'] ?? '') : 'Shows the files ' . $server . ' shows wrong, and what puts them right.';
// The dialog of this cell tells the page when it read the server, and the cell then asks for the count of that read.
$follows = $serverShows['connection'] !== '' && $serverOpens && $seasonTitleId > 0;
$trigger = ($kept ? 'load' : '') . ($follows ? ($kept ? ', ' : '') . EpisodeServerShows::readEvent($seasonTitleId, $serverShows['connection']) . ' from:body' : '');
$wrongUrl = '/partials/title/' . $seasonTitleId . '/server-shows-wrong?' . http_build_query(['connection' => $serverShows['connection']], '', '&', PHP_QUERY_RFC3986);
?>
<?php if ($trigger !== ''): ?><span hx-get="<?= ViewEscape::escape($keptUrl) ?>" hx-trigger="<?= ViewEscape::escape($trigger) ?>" hx-target="this" hx-swap="outerHTML" data-live-morph><?php endif; ?><?php if ($opens): ?><button type="button" id="<?= ViewEscape::escape(EpisodeServerShows::cellId($seasonTitleId, $serverShows['connection'])) ?>" class="btn btn--link btn--inline" hx-get="<?= ViewEscape::escape($wrongUrl) ?>" hx-target="#task-log-modal-anchor" hx-swap="innerHTML" data-tooltip="<?= ViewEscape::escape($tip) ?>" data-server-shows><?php endif; ?><?php if ($serverShows['renamed'] ?? false): ?><span data-reads-waiting hidden></span><?php endif; ?><?php if ($applying): ?><?= Icon::BusySpinner->html('fa-spin') ?> <?php endif; ?><?php if ($serverShows['wrong']): ?><span class="pm-reach__wrong"><?php endif; ?><?php foreach ($serverShows['values'] as $index => $value): ?><?php if ($index > 0): ?><br><?php endif; ?><?= ViewEscape::escape($value) ?><?php endforeach; ?><?php if ($serverShows['wrong']): ?></span><?php endif; ?><?php if ($opens): ?></button><?php endif; ?><?php if ($trigger !== ''): ?></span><?php endif; ?>
