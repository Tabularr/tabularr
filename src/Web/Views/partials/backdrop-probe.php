<?php

declare(strict_types=1);

use App\Web\Presenters\ViewEscape;

/**
 * The hidden picture that loads a backdrop which the page draws as a CSS background, because
 * only an `<img>` raises an `error` when its address does not load. Its parent element is the
 * backdrop. The `detail-panel.header-fallback` action asks again for a picture the server was too
 * busy to send, moves the backdrop to the try once it has loaded, and then hands the backdrop to
 * each image of `$probeNext` in turn, so a backdrop never stays empty while a try or another
 * image could fill it. A backdrop with only one image gets a probe as well, for the tries.
 *
 * @var string $probeUrl the image the backdrop shows first
 * @var list<array{url: string, look: string}> $probeNext the images tried after it, in order
 */
?>
<img src="<?= ViewEscape::escape($probeUrl); ?>" data-action-error="detail-panel.header-fallback" data-backdrop-next="<?= ViewEscape::jsonAttribute($probeNext); ?>" hidden alt="">
