<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\LibraryAccessLink;
use App\Web\Presenters\ViewEscape;

/**
 * The topbar's read-only indicator, shown while library access is read only.
 *
 * It is not a health row. A chosen state is not a fault, and a permanent warning on the
 * Status page teaches the reader to ignore the list. The indicator says the app is in a
 * mode and links to the setting that leaves it.
 *
 * A writable install still renders a hidden `#topbar-lock`, because HTMX cannot swap an id
 * that is not in the document, and the General page's save sends this partial back out of
 * band so the corner follows the setting without a reload.
 *
 * @var bool $libraryReadOnly Template global, set per request by WebRuntimeBootstrapper.
 *      The General save passes the value it just stored instead, because the Config this
 *      request booted with still holds the old one.
 * @var bool $oob When true, add hx-swap-oob so this fragment replaces the layout node.
 */

$readOnly = (bool) ($libraryReadOnly ?? false);
$oobAttr = !empty($oob) ? ' hx-swap-oob="true"' : '';
?>
<?php if (!$readOnly): ?>
    <span id="topbar-lock"<?= $oobAttr ?> hidden></span>
<?php else: ?>
    <a id="topbar-lock"<?= $oobAttr ?> href="<?= ViewEscape::escape(LibraryAccessLink::url()) ?>" class="topbar-lock"
       data-tooltip="Library Access is read only. Open general settings">
        <i class="<?= Icon::Locked->classes() ?> topbar-lock-icon" aria-hidden="true"></i>
        <span class="topbar-lock-text">Read only</span>
        <span class="sr-only">Library Access is read only. Open general settings</span>
    </a>
<?php endif; ?>
