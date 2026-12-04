<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\Brand;
use App\Web\Presenters\ViewEscape;

/**
 * The page a sign-in on another site, such as Plex's, sends the browser back to.
 *
 * Rendered inside layout-auth.php, with no app shell and no JS modules. It carries nothing
 * from the sign-in. Its script tells the connection dialog in the app's other window through
 * the `connection-sign-in` broadcast channel, which `app/connection-autofill` listens on, and
 * then closes the window when the browser lets it.
 */
?>

<div class="card card--lg card--raised auth-panel">
    <div class="auth-brand">
        <h1 class="auth-title"><?= Brand::logoHtml('auth-brand-logo'); ?></h1>
        <p class="auth-subtitle">Signed in. You can close this window and go back to the connection dialog.</p>
    </div>
</div>

<script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>">
    // Inline, because layout-auth.php loads no module graph for this page.
    (function () {
        if (typeof BroadcastChannel === "function") {
            var channel = new BroadcastChannel("connection-sign-in");
            channel.postMessage({returned: true});
            channel.close();
        }
        window.close();
    })();
</script>
