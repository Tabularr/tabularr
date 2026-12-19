<?php

declare(strict_types=1);

use App\Web\Presenters\OptionName;
use App\Web\Presenters\OrderPrediction;
use App\Web\Presenters\ViewEscape;

/**
 * The sentence of the Set panel of an Episode Matching card, counted from the server's own list of
 * the order, which GET /partials/title/{id}/set-episode-order/would-show answers in place of the
 * sentence the card drew from TMDB's or TVDB's episodes. It asks again each time the Set dialog
 * reads the series from the server, so it counts from the newest read.
 *
 * @var string $sentence What the server would show, with each file it would still show wrong.
 * @var int $titleId The series of the card.
 * @var string $connection The key of the server's connection.
 * @var string $wish The order of the panel, as the Set dialog's wish names it.
 * @var string $server The name of the server, such as Plex or Living Room.
 */
?>
<p class="pm-reach__why" hx-get="<?= ViewEscape::escape(OrderPrediction::url($titleId, $connection, $wish, $server)) ?>" hx-trigger="<?= ViewEscape::escape(OrderPrediction::readEvent($titleId, $connection) . ' from:body') ?>" hx-target="this" hx-swap="outerHTML" data-live-morph><?= OptionName::marked($sentence) ?></p>
