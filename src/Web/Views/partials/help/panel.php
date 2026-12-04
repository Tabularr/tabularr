<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\ViewEscape;

/**
 * The help panel's contents: its header and its body, which `app/help-panel` swaps in whole.
 *
 * The header holds Back, which the script shows once there is a page to go back to, the page's
 * title, All Help Pages, Open Full Page, the pin that keeps the panel open on a click outside it,
 * and the close button, in the dialog header a popover that is a dialog takes. The body names the
 * heading the panel scrolls to. docs/HELP_PAGES.md.
 *
 * @var string $title The page's title, or Help for the index and a failure.
 * @var string $bodyHtml The body, a page from `panel-page.php`, the page list or a status callout.
 * @var string $pageUrl The page's own address, which Open Full Page goes to in the same tab, or empty.
 * @var bool $isList Whether the body is the list of every page, which All Help Pages opens.
 * @var string $anchor The heading id the panel opens at, or empty for the top.
 */
?>
<div class="modal-header modal-header--sm help-panel-header">
    <button type="button" class="btn btn--icon btn--sm btn--ghost" data-action="help.back" aria-label="Back" data-tooltip="Back" hidden>
        <?= Icon::Back->html() ?>
    </button>
    <?= ModalChrome::title($title, Icon::Help, 'help-panel-title', 'modal-title--sm') ?>
    <div class="modal-header__actions">
        <?php if (!$isList): ?>
            <button type="button" class="btn btn--sm btn--ghost" data-action="help.list" aria-label="All Help Pages">
                <?= Icon::AllHelpPages->html() ?> <span class="help-panel-label">All Help Pages</span>
            </button>
        <?php endif; ?>
        <?php if ($pageUrl !== ''): ?>
            <a class="btn btn--sm btn--ghost" href="<?= ViewEscape::escape($pageUrl) ?>" aria-label="Open Full Page" data-help-page-link>
                <i class="<?= Icon::OpenFullPage->classes() ?>" aria-hidden="true"></i> <span class="help-panel-label">Open Full Page</span>
            </a>
        <?php endif; ?>
        <button type="button" class="btn btn--icon btn--sm btn--ghost" data-action="help.pin" aria-pressed="false" aria-label="Pin Help">
            <?= Icon::Pin->html() ?>
        </button>
        <?= ModalChrome::close('Close help', ['data-action' => 'help.close']) ?>
    </div>
</div>
<div class="help-panel-body" data-help-anchor="<?= ViewEscape::escape($anchor) ?>">
    <?= $bodyHtml ?>
</div>
