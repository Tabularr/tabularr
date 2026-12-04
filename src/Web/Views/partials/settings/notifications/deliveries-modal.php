<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\ModalChrome;

/**
 * The Deliveries dialog of the Notifications page (#notification-deliveries-modal).
 *
 * `app/settings-notifications` opens it from a row's Deliveries and loads
 * `partials/settings/notifications/deliveries.php` for that target into its body, and again
 * when the hub reports a delivery to it.
 */
?>
<div id="notification-deliveries-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--standard" role="dialog" aria-modal="true"
         aria-labelledby="notification-deliveries-title">
        <div class="modal-header">
            <?= ModalChrome::title('Deliveries', Icon::History, 'notification-deliveries-title') ?>
            <?= ModalChrome::help(HelpDialog::NotificationDeliveries, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-action' => 'notifications.close-deliveries']) ?>
        </div>
        <div class="modal-body modal-body--scrollable" id="notification-deliveries-body"></div>
    </div>
</div><?php // /#notification-deliveries-modal
