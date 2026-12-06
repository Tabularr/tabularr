<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\SettingsPath;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\LibraryAccessLink;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\OptionReason;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;

/**
 * The Upload Files dialog for one library folder.
 *
 * The browser chooses the files, so there is nothing to post from here. `app/file-upload`
 * reads the files chosen in the picker or dropped anywhere on the dialog, marks the names
 * already in the folder, asks `/ui/upload` to queue the task, and sends each file in
 * chunks. The two conflict boxes settle a taken name. The dialog closes once
 * the upload has started, and its progress shows in the upload panel and in the task
 * monitor.
 *
 * Variables injected by {@see \App\Web\Controllers\UploadController::dialogPartial()}:
 * @param string $folderPath The destination folder, in server form.
 * @param string $refusal Why nothing can be uploaded here, or '' when it can.
 * @param bool $refusedByLibraryAccess Whether the refusal is Library Access, which links to its switch.
 * @param int $maxFiles The most files one upload carries.
 * @param string $trashRefusal Why a replaced file here could not go to the trash, or ''.
 * @param array{enabled?: bool, label?: string, reason?: string, names?: list<string>} $askConnectionsData Resolved Ask Connections to Rescan answer.
 * @param bool $askConnectionsDefaultChecked Whether the box starts checked.
 */

$folderPath = Cast::toString($folderPath ?? '');
$refusal = Cast::toString($refusal ?? '');
$refusedByLibraryAccess = (bool) ($refusedByLibraryAccess ?? false);
$maxFiles = Cast::toInt($maxFiles ?? 0);
$trashRefusal = Cast::toString($trashRefusal ?? '');

$replaceNoteId = 'upload-replace-note-' . bin2hex(random_bytes(4));
// Off for good when the folder's trash is unavailable, and otherwise while Replace is unchecked.
// A refused upload turns every box off, and the dialog's status says why.
$trashOption = OptionReason::of(match (true) {
    $trashRefusal !== '' => $trashRefusal,
    $refusal !== '' => '',
    default => 'Check "Replace Existing Files" first.',
}, true);

// Defines $showPath(), the user's chosen path form, for visible text only. The data-*
// attribute below stays in server form.
require __DIR__ . '/_path-display.php';
/** @var callable(string): string $showPath */
?>
<div class="modal-backdrop"
     data-modal-dismiss="dismissCtxDialog">
    <div class="modal-content modal-size--lg" role="dialog" aria-modal="true" aria-label="Upload Files">
        <div class="modal-header">
            <?= ModalChrome::title('Upload Files', Icon::Upload) ?>
            <?= ModalChrome::help(HelpDialog::UploadFiles, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']) ?>
        </div>
        <div class="modal-form"
             data-upload-dialog
             data-folder-path="<?= ViewEscape::path($folderPath) ?>"
             data-max-files="<?= ViewEscape::escape((string) $maxFiles) ?>">
            <div class="modal-body">
                <dl class="ctx-dialog-move-paths">
                    <div>
                        <dt>To</dt>
                        <dd><code><?= ViewEscape::shownPath($showPath($folderPath)) ?></code></dd>
                    </div>
                </dl>

                <input type="file"
                       multiple
                       class="upload-picker-input"
                       id="upload-picker-input"
                       data-upload-input
                       data-action-change="upload.choose"
                       <?= $refusal !== '' ? 'disabled' : '' ?>>
                <label class="drop-zone upload-picker<?= $refusal !== '' ? ' is-disabled' : '' ?>" for="upload-picker-input">
                    <span class="upload-picker-label">
                        <i class="<?= Icon::Upload->classes() ?> upload-picker-icon"></i>
                        <span>Choose files or drop them here</span>
                    </span>
                </label>

                <ul class="upload-file-list" data-upload-list hidden></ul>

                <?php /* No box opens checked. Checking Replace or Keep Both clears the other,
                         and with both clear a name already in the folder stops the upload. The
                         trash box under Replace comes alive only while Replace is checked and
                         the trash can take files from this folder. */ ?>
                <div class="ctx-dialog-operation-options upload-conflict-options"
                     data-trash-refusal="<?= ViewEscape::escape($trashRefusal) ?>">
                    <div class="ctx-dialog-option-tree">
                        <div class="ctx-dialog-option">
                            <label class="ctx-dialog-option-toggle">
                                <input type="checkbox"
                                       name="on_conflict"
                                       value="replace"
                                       aria-describedby="<?= ViewEscape::escape($replaceNoteId) ?>"
                                       data-action-change="upload.policy"
                                       <?= $refusal !== '' ? 'disabled' : '' ?>>
                                <span>Replace Existing Files</span>
                            </label>
                            <small class="field-help" id="<?= ViewEscape::escape($replaceNoteId) ?>">Deletes a file of the same name in this folder, unless <?= OptionName::html('Move Replaced Files to Trash') ?> is checked. A deleted file cannot be restored.</small>
                        </div>
                        <div class="ctx-dialog-option ctx-dialog-option--nested">
                            <div class="ctx-dialog-option-line">
                                <span class="ctx-dialog-option-branch" aria-hidden="true"></span>
                                <label class="ctx-dialog-option-toggle is-disabled"<?= $trashRefusal === '' ? ' data-tooltip="Moves each replaced file to the trash first, where ' . ViewEscape::escape(SettingsPath::Trash->value) . ' can restore it."' : '' ?>>
                                    <input type="checkbox"
                                           name="trash_replaced"
                                           value="1"
                                           data-action-change="upload.policy"
                                           <?= $trashOption->controlAttributesHtml() ?>
                                           disabled>
                                    <span>Move Replaced Files to Trash</span>
                                </label>
                            </div>
                            <?= $trashOption->reasonHtml() ?>
                        </div>
                    </div>
                    <label class="ctx-dialog-option-toggle" data-tooltip="Uploads a file whose name is taken under the next free name, as in Name (1).mkv.">
                        <input type="checkbox"
                               name="on_conflict"
                               value="keep_both"
                               data-action-change="upload.policy"
                               <?= $refusal !== '' ? 'disabled' : '' ?>>
                        <span>Keep Both Files</span>
                    </label>
                </div>

                <?php if ($refusedByLibraryAccess): ?>
                    <?= LibraryAccessLink::callout('uploading files is off') ?>
                <?php endif; ?>
                <?= InlineStatus::html($refusedByLibraryAccess ? '' : $refusal, StatusTone::Error, attributes: ['data-upload-status' => true, 'role' => 'status']) ?>
            </div>
            <div class="modal-footer modal-footer--split">
                <?php $askConnectionsContext = 'upload';
                $afterOptionsFileUse = false;
                include __DIR__ . '/ctx-dialog-after-options.php'; ?>
                <div class="modal-footer__actions">
                    <button type="button" class="btn btn--ghost" data-action="ctx.dismiss">Cancel</button>
                    <button type="button"
                            class="btn btn--primary"
                            data-upload-submit
                            data-action="upload.start"
                            disabled>Upload</button>
                </div>
            </div>
        </div>
    </div>
</div>
