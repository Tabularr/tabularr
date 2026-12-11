<?php

declare(strict_types=1);

use App\Library\TitleTags\Models\TitleTagRulePreview;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\ViewEscape;

/**
 * A saved Auto Tagging rule's dry run in a dialog titled with the rule's name, rendered into
 * `#ctx-dialog-anchor` by Preview in the rule's menu, and by a starter's Add for the rule it
 * added. The dry run is `rule-preview.php`, the one Preview Matches shows in the rule dialog.
 *
 * @param string $name the rule's name
 * @param TitleTagRulePreview $preview
 */

/** @var string $name */
/** @var TitleTagRulePreview $preview */
$ownDialog = true;
?>
<div class="modal-backdrop" data-modal-dismiss="dismissCtxDialog">
    <div class="modal-content modal-size--md ttag-rule-preview-dialog" role="dialog" aria-modal="true" aria-labelledby="ttag-rule-preview-title">
        <div class="modal-header">
            <?= ModalChrome::titleHtml(ViewEscape::name($name), Icon::Preview, 'ttag-rule-preview-title') ?>
            <?= ModalChrome::help(HelpDialog::TagRulePreview, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']) ?>
        </div>
        <div class="modal-body">
            <?php require __DIR__ . '/rule-preview.php'; ?>
        </div>
    </div>
</div>
