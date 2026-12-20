<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;

/**
 * A dialog of the Title Tags page that could not open, rendered into `#ctx-dialog-anchor`
 * with the reason.
 *
 * @param string $message why the dialog could not open
 */

/** @var string $message */
?>
<div class="modal-backdrop" data-modal-dismiss="dismissCtxDialog">
    <div class="modal-content modal-size--sm" role="alertdialog" aria-modal="true" aria-labelledby="ttag-dialog-error-title">
        <div class="modal-header">
            <?= ModalChrome::title('Title Tags', id: 'ttag-dialog-error-title') ?>
            <?= ModalChrome::help(HelpDialog::TitleTagsError, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']) ?>
        </div>
        <div class="modal-body">
            <?= Callout::html(OptionName::marked($message), CalloutTone::Danger, Icon::StatusError, attributes: ['role' => 'alert']) ?>
        </div>
    </div>
</div>
