<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\ViewEscape;

/**
 * The shortcuts dialog, which `?` opens on every page.
 *
 * The layout includes the empty frame. `app/shortcut-help` opens it and loads
 * `partials/shortcut-help.php` into its body, so the list shows the keys as they are saved
 * when it opens. No variables are injected.
 */
?>
<div id="shortcut-help-modal" class="modal-backdrop" hidden aria-hidden="true">
    <div class="modal-content modal-size--lg" role="dialog" aria-modal="true"
         aria-labelledby="shortcut-help-title" tabindex="-1">
        <div class="modal-header">
            <?= ModalChrome::title('Keyboard Shortcuts', Icon::KeyboardPage, 'shortcut-help-title') ?>
            <?= ModalChrome::help(HelpDialog::KeyboardShortcuts, $helpTopics ?? null) ?>
            <?= ModalChrome::close('Close', ['data-action' => 'shortcut-help.close']) ?>
        </div>
        <div id="shortcut-help-body" class="modal-body modal-body--scrollable"></div>
        <div class="modal-footer">
            <a class="btn btn--ghost" href="<?= ViewEscape::escape(AppLink::url(SettingsDestination::Keyboard)) ?>">
                <i class="<?= Icon::KeyboardPage->classes() ?>" aria-hidden="true"></i> Change Keys
            </a>
        </div>
    </div>
</div><?php // /#shortcut-help-modal
