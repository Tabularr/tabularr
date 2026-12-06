<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalArt;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;

/**
 * The universal Rename context dialog.
 *
 * Renames one item, a file (`kind=file`) or a folder (`kind=folder`), through
 * `/partials/ctx-dialog/rename`, which builds a plan and launches the
 * {@see \App\Tasks\User\Manage\RenameFiles} task.
 *
 * Variables injected by the controller:
 * @param string $kind 'file' or 'folder'.
 * @param int $fileId Media file ID, kind=file only, 0 otherwise.
 * @param string $folderPath Full Folder Path, kind=folder only, '' otherwise.
 * @param string $currentName Pre-filled current name, a filename or a folder name.
 * @param string $errorMessage Inline error message, empty on first render.
 * @param string $csrfToken CSRF protection token.
 * @param array{enabled?: bool, label?: string, reason?: string, names?: list<string>} $askConnectionsData Resolved Ask Connections to Rescan answer.
 * @param ModalArt|null $art The title's artwork when the folder is a title's own, else null.
 * @param bool $askConnectionsDefaultChecked Whether the box starts checked.
 */

$kind = Cast::toString($kind ?? 'file') === 'folder' ? 'folder' : 'file';
$fileId = Cast::toInt($fileId ?? 0);
$folderPath = Cast::toString($folderPath ?? '');
$currentName = Cast::toString($currentName ?? '');
$errorMessage = Cast::toString($errorMessage ?? '');
$csrfToken = Cast::toString($csrfToken ?? '');
$art = ($art ?? null) instanceof ModalArt ? $art : null;

$icon = $kind === 'folder' ? 'fa-folder' : Icon::EditItem->glyph();
$label = $kind === 'folder' ? 'Rename Folder' : 'Rename';

?>
<div class="modal-backdrop"
     data-modal-dismiss="dismissCtxDialog">
    <div class="modal-content modal-size--lg" role="dialog" aria-modal="true" aria-label="<?= ViewEscape::escape($label) ?>">
        <?php if ($art !== null): ?>
            <?php
            $artTitleHtml = ModalChrome::title($label, 'fa-solid ' . $icon);
            $artActionsHtml = ModalChrome::help(HelpDialog::Rename, $helpTopics ?? null) . ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']);
            require __DIR__ . '/modal-art-header.php';
            ?>
        <?php else: ?>
            <div class="modal-header">
                <?= ModalChrome::title($label, 'fa-solid ' . $icon) ?>
                <?= ModalChrome::help(HelpDialog::Rename, $helpTopics ?? null) ?>
                <?= ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']) ?>
            </div>
        <?php endif; ?>
        <form class="modal-form"
              hx-post="/partials/ctx-dialog/rename"
              hx-target="#ctx-dialog-anchor"
              hx-swap="innerHTML" method="post">
            <div class="modal-body">
                <input type="hidden" name="kind" value="<?= ViewEscape::escape($kind) ?>">
                <?php if ($kind === 'folder'): ?>
                    <input type="hidden" name="folder_path" value="<?= ViewEscape::path($folderPath) ?>">
                <?php else: ?>
                    <input type="hidden" name="file_id" value="<?= ViewEscape::escape((string) $fileId) ?>">
                <?php endif; ?>
                <input type="hidden" name="_csrf" value="<?= ViewEscape::escape($csrfToken) ?>">
                <label class="ctx-dialog-label" for="ctx-path-rename-input">New Name</label>
                <input type="text" dir="auto"
                       id="ctx-path-rename-input"
                       name="new_name"
                       class="control ctx-dialog-input"
                       value="<?= ViewEscape::escape($currentName) ?>"
                       autocomplete="off"
                       spellcheck="false">
                <?= InlineStatus::html($errorMessage, StatusTone::Error, attributes: ['role' => 'alert']) ?>
            </div>
            <div class="modal-footer modal-footer--split">
                <?php $askConnectionsContext = $kind === 'folder' ? 'rename' : 'rename-file';
                $afterOptionsFileUse = true;
                include __DIR__ . '/ctx-dialog-after-options.php'; ?>
                <div class="modal-footer__actions">
                    <button type="button" class="btn btn--ghost" data-action="ctx.dismiss">Cancel</button>
                    <button type="submit" class="btn btn--primary">Rename</button>
                </div>
            </div>
        </form>
    </div>
</div>
