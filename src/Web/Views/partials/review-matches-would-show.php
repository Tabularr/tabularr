<?php

declare(strict_types=1);

use App\Web\Presenters\ViewEscape;

/**
 * The sentence of the Set panel of an Episode Matching card, counted from the server's own list of
 * the order, which GET /partials/title/{id}/set-episode-order/would-show answers in place of the
 * sentence the card drew from TMDB's or TVDB's episodes.
 *
 * @var string $sentence What the server would show, with each file it would still show wrong.
 */
?>
<p class="pm-reach__why"><?= ViewEscape::escape($sentence) ?></p>
