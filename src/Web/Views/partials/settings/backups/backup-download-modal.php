<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;

/**
 * The Download Backup dialog on Settings → Backups (#backup-download-modal).
 *
 * A row's Download button in Backup History opens it, and `app/settings-database` fills in the
 * backup's name. Its Download button asks the server for the file's address, which checks the
 * current password while sign-in is on, and then the browser saves the file from that address as
 * any download. The dialog says what the file holds before it is saved, because a backup carries
 * the account and the key of every connection, and how to restore it in another installation.
 *
 * @var array<string, string>|null $helpTopics The help topics the page passes to every dialog's help button.
 * @var bool $currentPasswordNeeded Whether a download asks for the current password, inherited
 *     from the including page.
 */
$currentPasswordNeeded = (bool) ($currentPasswordNeeded ?? false);
?>
<div id="backup-download-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--md" role="dialog" aria-modal="true"
         aria-labelledby="backup-download-title">
        <form id="backup-download-form" method="post">
            <div class="modal-header">
                <div class="modal-header__main">
                    <?= ModalChrome::title('Download Backup', Icon::Download, id: 'backup-download-title') ?>
                </div>
                <?= ModalChrome::help(HelpDialog::DownloadBackup, $helpTopics ?? null) ?>
                <?= ModalChrome::close(attributes: ['data-backup-download-close' => true]) ?>
            </div>
            <div class="modal-body">
                <p class="modal-description">Saves a copy of the backup <code data-backup-download-name></code> on this computer.</p>
                <p class="modal-description">To restore it in another Tabularr, copy it into the backup folder of that installation, where it appears in <?= OptionName::html('Backup History') ?> with a <?= OptionName::html('Restore') ?> button.</p>
                <?php if ($currentPasswordNeeded): ?>
                    <div class="field">
                        <label for="backup-download-current-password">Current Password</label>
                        <span class="field-help">The password you sign in with. A backup carries the sign-in account, so downloading one needs this password.</span>
                        <input type="password" id="backup-download-current-password" name="current_password"
                               class="control" autocomplete="current-password">
                    </div>
                <?php endif; ?>
                <?= Callout::html(
                    'The file is the whole database, with the sign-in account and the API key of every connection, so keep it where only you can open it.',
                    CalloutTone::Warning,
                    Icon::StatusWarning,
                    small: true,
                ) ?>
            </div>
            <div class="modal-footer">
                <?= InlineStatus::html('', attributes: ['data-backup-download-message' => true, 'role' => 'status', 'aria-live' => 'polite']) ?>
                <button class="btn btn--ghost" type="button" data-backup-download-close>Cancel</button>
                <button class="btn btn--primary" type="submit" id="backup-download-submit">
                    <?= Icon::Download->html() ?>
                    Download
                </button>
            </div>
        </form>
    </div>
</div>
