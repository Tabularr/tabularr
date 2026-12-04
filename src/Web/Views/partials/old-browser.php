<?php
declare(strict_types=1);

use App\Core\AppVersion;
use App\Core\Utils\Cast;
use App\Web\Config\BrowserFloor;
use App\Web\Presenters\ViewEscape;

/**
 * The message a browser below the floor gets on every full page, first in the body.
 *
 * Such a browser may read no stylesheet and run no script, so it is a `<details>`, which closes
 * without either, and base.css draws it in the system's own colors.
 */
?>
<?php if (BrowserFloor::isBelow(Cast::toString($_SERVER['HTTP_USER_AGENT'] ?? ''))): ?>
    <details class="old-browser" open>
        <summary class="old-browser-title">This Browser Is Too Old</summary>
        <p class="old-browser-text"><?= ViewEscape::escape(AppVersion::NAME) ?> needs <?= ViewEscape::escape(BrowserFloor::names()) ?>. Parts of it may not work here. Update this browser, or open <?= ViewEscape::escape(AppVersion::NAME) ?> in another one.</p>
    </details>
<?php endif; ?>
