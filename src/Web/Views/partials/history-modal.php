<?php
declare(strict_types=1);

use App\Web\Help\HelpDialog;
use App\Web\Presenters\ModalChrome;

/**
 * The history modal shell.
 *
 * Included inline in the Media Table page. Provides the empty dialog frame,
 * and HTMX requests populate `#history-modal-body` at runtime with the folder
 * chart or the file table. No variables are injected.
 */
?>
<div id="history-modal" class="modal-backdrop history-modal" data-modal-dismiss="closeHistoryModal" hidden
     aria-hidden="true">
    <div class="modal-content modal-size--lg history-modal-dialog" role="dialog"
         aria-modal="true" aria-labelledby="history-modal-title">
        <div class="modal-header history-modal-header">
            <div class="modal-header__main">
                <?= ModalChrome::title('History', id: 'history-modal-title') ?>
                <span class="history-modal-subtitle" id="history-modal-subtitle"></span>
            </div>
            <div class="modal-header__actions">
                <?= ModalChrome::help(HelpDialog::History, $helpTopics ?? null) ?>
                <?= ModalChrome::close('Close history', ['data-action' => 'history.close']) ?>
            </div>
        </div>
        <div id="history-modal-body" class="modal-body modal-body--scrollable history-modal-body">
            <?php /* HTMX content loads here */ ?>
        </div>
    </div>
</div>
