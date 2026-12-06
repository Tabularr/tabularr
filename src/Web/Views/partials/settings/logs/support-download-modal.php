<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;

/**
 * The Download Support Export dialog on Settings, Logs (#support-download-modal).
 *
 * A Download button of the Support section opens it, and `app/settings-database` fills in the
 * file's name. Its Download button asks the server for the file's address, which checks the
 * current password while sign-in is on, as a backup download does, and then the browser saves
 * the file from that address as any download. The dialog says what the file still holds before
 * it is saved, because the export removes the keys but keeps the library's paths and titles.
 *
 * @var array<string, string>|null $helpTopics The help topics the page passes to every dialog's help button.
 * @var bool $currentPasswordNeeded Whether a download asks for the current password, inherited
 *     from the including page.
 */
$currentPasswordNeeded = (bool) ($currentPasswordNeeded ?? false);
?>
<div id="support-download-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--md" role="dialog" aria-modal="true"
         aria-labelledby="support-download-title">
        <form id="support-download-form" method="post">
            <div class="modal-header">
                <div class="modal-header__main">
                    <?= ModalChrome::title('Download Support Export', Icon::Download, id: 'support-download-title') ?>
                </div>
                <?= ModalChrome::help(HelpDialog::DownloadSupportExport, $helpTopics ?? null) ?>
                <?= ModalChrome::close(attributes: ['data-support-download-close' => true]) ?>
            </div>
            <div class="modal-body">
                <p class="modal-description">Saves a copy of the file <code data-support-download-name></code> on this computer, ready to send with a support request.</p>
                <?php if ($currentPasswordNeeded): ?>
                    <div class="field">
                        <label for="support-download-current-password">Current Password</label>
                        <span class="field-help">The password you sign in with. A support export holds the paths and titles of your library, so downloading one needs this password.</span>
                        <input type="password" id="support-download-current-password" name="current_password"
                               class="control" autocomplete="current-password">
                    </div>
                <?php endif; ?>
                <?= Callout::html(
                    'Every key, token, and password is removed from the file, but the paths and titles of your library and the account name stay in it, so send it only to someone you trust with them.',
                    CalloutTone::Info,
                    Icon::StatusInfo,
                    small: true,
                ) ?>
            </div>
            <div class="modal-footer">
                <?= InlineStatus::html('', attributes: ['data-support-download-message' => true, 'role' => 'status', 'aria-live' => 'polite']) ?>
                <button class="btn btn--ghost" type="button" data-support-download-close>Cancel</button>
                <button class="btn btn--primary" type="submit" id="support-download-submit">
                    <?= Icon::Download->html() ?>
                    Download
                </button>
            </div>
        </form>
    </div>
</div>
