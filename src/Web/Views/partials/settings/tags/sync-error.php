<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;

/**
 * The dialog shown in `#ctx-dialog-anchor` when a sync dialog cannot open, with the reason.
 *
 * @param string $message
 */

/** @var string $message */
?>
<div class="modal-backdrop" data-modal-dismiss="dismissCtxDialog">
    <div class="modal-content modal-size--sm" role="dialog" aria-modal="true" aria-labelledby="ttag-sync-error-title">
        <div class="modal-header">
            <?= ModalChrome::title('Tag Sync', id: 'ttag-sync-error-title') ?>
            <?= ModalChrome::help(HelpDialog::TagSyncError, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']) ?>
        </div>
        <div class="modal-body">
            <?= Callout::html(OptionName::marked($message), CalloutTone::Danger, Icon::StatusError, attributes: ['role' => 'alert']) ?>
        </div>
    </div>
</div>
