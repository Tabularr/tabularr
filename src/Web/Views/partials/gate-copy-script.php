<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\ViewEscape;

/**
 * The copy buttons of the commands on a gate page, which loads none of the app's scripts. The
 * clipboard API exists only in a secure context, so a page over plain HTTP on the network copies
 * through a selected text area instead.
 *
 * @var string|null $cspNonce
 */
?>
<script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>">
    document.querySelectorAll('.gate-copy').forEach(function (button) {
        button.addEventListener('click', function () {
            var text = button.getAttribute('data-copy-text') || '';
            var label = button.textContent;
            var done = function (ok) {
                button.textContent = ok ? 'Copied' : 'Select and copy it';
                window.setTimeout(function () { button.textContent = label; }, 1500);
            };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(function () { done(true); }, function () { done(false); });
                return;
            }
            var area = document.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', '');
            area.style.position = 'fixed';
            area.style.opacity = '0';
            document.body.appendChild(area);
            area.select();
            var copied = false;
            try { copied = document.execCommand('copy'); } catch (e) { copied = false; }
            document.body.removeChild(area);
            done(copied);
        });
    });
</script>
