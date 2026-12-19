<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Brand;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The sign-in form.
 *
 * Rendered inside layout-auth.php, with no app shell and no JS modules. The form
 * posts normally rather than through fetch or HTMX so it still works with
 * scripting disabled, which matters here because a broken login is unrecoverable
 * from the browser.
 *
 * @var string $returnUrl   Already sanitized by ReturnUrlSanitizer, so it is safe to echo.
 * @var string $username    Echoed back so a wrong password does not clear the field.
 * @var string $error       One of AuthController's fixed strings, or ''.
 * @var string $notice      What happened to an earlier form, such as AuthController::SIGN_IN_AGAIN_NOTICE, or ''.
 * @var string $csrfToken
 * @var bool   $basicMethod True when the configured method is Basic, not Forms.
 * @var int    $rememberDays How long "Remember me" keeps the session, in days.
 * @var bool   $servedInClear True when this page reached a visitor from outside the local network over plain HTTP.
 */

$returnUrl = Cast::toString($returnUrl ?? '/');
$username = Cast::toString($username ?? '');
$error = Cast::toString($error ?? '');
$notice = Cast::toString($notice ?? '');
$csrfToken = Cast::toString($csrfToken ?? '');
$basicMethod = (bool) ($basicMethod ?? false);
$rememberDays = Cast::toInt($rememberDays ?? 0);
$servedInClear = (bool) ($servedInClear ?? false);
?>

<div class="card card--lg card--raised auth-panel">
    <div class="auth-brand">
        <h1 class="auth-title"><?= Brand::logoHtml('auth-brand-logo'); ?></h1>
        <p class="auth-subtitle">Sign in to continue</p>
    </div>

    <?php if ($error !== ''): ?>
        <?= Callout::html(OptionName::marked($error), CalloutTone::Danger, attributes: ['role' => 'alert'], extra: 'auth-error') ?>
    <?php endif; ?>

    <?php if ($notice !== ''): ?>
        <?= Callout::html(OptionName::marked($notice), CalloutTone::Info, attributes: ['role' => 'status'], extra: 'auth-note') ?>
    <?php endif; ?>

    <?php if ($servedInClear): ?>
        <?= Callout::open(CalloutTone::Warning, attributes: ['id' => 'auth-plain-http'], extra: 'auth-note', tag: 'p') ?>
            This connection is not encrypted, so anyone on a network between you and this server can read your password and use your session.
            Open Tabularr over HTTPS or through a VPN instead.
        <?= Callout::close('p') ?>
    <?php endif; ?>

    <?php if ($basicMethod): ?>
        <?= Callout::open(extra: 'auth-note', tag: 'p') ?>
            Your browser may ask for the username and password in a box of its own. Signing in with the form below works too.
        <?= Callout::close('p') ?>
    <?php endif; ?>

    <form class="auth-form" method="post" action="/login" autocomplete="on">
        <input type="hidden" name="_csrf" value="<?= ViewEscape::escape($csrfToken) ?>">
        <input type="hidden" name="returnUrl" value="<?= ViewEscape::escape($returnUrl) ?>">

        <label class="auth-field">
            <span class="auth-label">Username</span>
            <input
                    class="control auth-input"
                    type="text"
                    name="username"
                    value="<?= ViewEscape::escape($username) ?>"
                    autocomplete="username"
                    autocapitalize="none"
                    autocorrect="off"
                    spellcheck="false"
                    required
                    autofocus>
        </label>

        <label class="auth-field">
            <span class="auth-label">Password</span>
            <input
                    class="control auth-input"
                    id="auth-password"
                    type="password"
                    name="password"
                    autocomplete="current-password"
                    required>
            <?= Badge::html('Caps Lock is on', BadgeTone::Warning, attributes: ['id' => 'auth-capslock', 'hidden' => true], extra: 'auth-capslock') ?>
        </label>

        <?php if ($rememberDays > 0): // 0 disables the feature, and a checkbox that does nothing would be a lie.?>
            <label class="auth-remember">
                <input type="checkbox" name="remember" value="1">
                <span>Remember Me for <?= ViewEscape::escape(CountFormatter::withNoun($rememberDays, 'Day', 'Days')) ?></span>
            </label>
        <?php endif; ?>

        <button class="btn btn--primary auth-submit" type="submit">Sign In</button>
    </form>
</div>

<script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>">
    // Shows the caps-lock hint, and disables the submit button after the first submit.
    // The code is inline because layout-auth.php loads no module graph for this page.
    (function () {
        var password = document.getElementById("auth-password");
        var hint = document.getElementById("auth-capslock");
        if (password && hint) {
            var toggle = function (event) {
                if (typeof event.getModifierState !== "function") {
                    return;
                }
                hint.hidden = !event.getModifierState("CapsLock");
            };
            password.addEventListener("keydown", toggle);
            password.addEventListener("keyup", toggle);
            password.addEventListener("blur", function () {
                hint.hidden = true;
            });
        }

        // A second submit would send another login attempt to the rate limiter.
        var form = document.querySelector(".auth-form");
        if (form) {
            form.addEventListener("submit", function () {
                var button = form.querySelector("button[type=submit]");
                if (button) {
                    button.disabled = true;
                    button.textContent = "Signing in…";
                }
            });
        }
    })();
</script>
