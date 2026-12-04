<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\ModalChrome;

/**
 * The activity dialog of the Triggers page (#trigger-activity-modal).
 *
 * `app/settings-triggers` opens it from a row's Activity and loads
 * `partials/settings/triggers/activity.php` for that trigger into its body.
 */
?>
<div id="trigger-activity-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--lg" role="dialog" aria-modal="true"
         aria-labelledby="trigger-activity-title">
        <div class="modal-header">
            <?= ModalChrome::title('Activity', Icon::History, 'trigger-activity-title') ?>
            <?= ModalChrome::help(HelpDialog::TriggerActivity, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-action' => 'triggers.close-activity']) ?>
        </div>
        <div class="modal-body modal-body--scrollable" id="trigger-activity-body"></div>
    </div>
</div><?php // /#trigger-activity-modal
