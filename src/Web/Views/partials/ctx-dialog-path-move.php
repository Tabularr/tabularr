<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\ModalArt;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\SelectionFileListing;

/**
 * The universal Move context dialog.
 *
 * Handles a selection of files, a single folder, or a mix of both. The form
 * posts whichever `file_ids[]` / `folder_paths[]` hidden inputs are present, as a JSON
 * body because PHP keeps only the first 1,000 fields of a form (see app/htmx-json-body), to
 * `/partials/ctx-dialog/move`, which builds a plan and launches the
 * {@see \App\Tasks\User\Manage\MoveFiles} task.
 *
 * Variables injected by the controller:
 * @param int[] $fileIds Selected media file IDs.
 * @param string[] $folderPaths Selected folder paths.
 * @param string $prefillPath Pre-filled destination path string.
 * @param string $noteText Summary note (e.g. "3 files selected, 2 directories").
 * @param string $errorMessage Inline error message, empty on first render.
 * @param array<string, mixed> $operationModeData Server-resolved Files/Folders/Titles modes.
 * @param string $csrfToken CSRF protection token.
 * @param array<string, array<string, mixed>> $affectedByMode
 * @param list<string> $favoritePaths Seeds the Favorites trigger.
 * @param array{enabled?: bool, label?: string, reason?: string, names?: list<string>} $askConnectionsData Resolved Ask Connections to Rescan answer.
 * @param ModalArt|null $art The title's artwork when the dialog covers one title, else null.
 * @param bool $askConnectionsDefaultChecked Whether the box starts checked.
 * @param string $filterQuery The table's filters, which the post carries back.
 */

$fileIds = array_map(static fn(mixed $id): int => Cast::toInt($id), (array) ($fileIds ?? []));
$folderPaths = array_map(static fn(mixed $p): string => Cast::toString($p), (array) ($folderPaths ?? []));
$prefillPath = Cast::toString($prefillPath ?? '');
$noteText = Cast::toString($noteText ?? '');
$errorMessage = Cast::toString($errorMessage ?? '');
$csrfToken = Cast::toString($csrfToken ?? '');
$filterQuery = Cast::toString($filterQuery ?? '');
$art = ($art ?? null) instanceof ModalArt ? $art : null;
$operationModeData = (array) ($operationModeData ?? []);
// A menu item that says Title opens the dialog locked to the title, under its own name.
$dialogTitle = (bool) ($operationModeData['locked'] ?? false) ? 'Move Title…' : 'Move to Folder…';
$currentOperationMode = Cast::toString($operationModeData['mode'] ?? 'files');
/** @var list<array<string, mixed>> $operationModeOptions */
$operationModeOptions = array_values((array) ($operationModeData['options'] ?? []));
$currentOperationOption = [];
foreach ($operationModeOptions as $option) {
    if (Cast::toString($option['value'] ?? '') === $currentOperationMode) {
        $currentOperationOption = $option;
        break;
    }
}
// A mode that covers no file of the library is off, and the button stays off while it is chosen.
// With every mode off, the dialog says there is nothing to move, draws no footer, and closes
// from its header, as a dialog that only shows something does.
$currentOperationOff = !(bool) ($currentOperationOption['enabled'] ?? false);
$nothingToDo = !in_array(true, array_map(static fn(mixed $option): bool => (bool) (((array) $option)['enabled'] ?? false), $operationModeOptions), true);
// The destination field's ids, which the error line under the body names too.
$destInputId = 'ctx-path-move-dest';
$destStatusId = 'ctx-path-move-status';
$operationSourceDisplay = Cast::toString($currentOperationOption['sourceDisplay'] ?? '');
$operationResultSuffix = Cast::toString($currentOperationOption['resultSuffix'] ?? '');
$operationResultCount = Cast::toInt($currentOperationOption['resultCount'] ?? 0);
$operationResultPath = $prefillPath;
// How many items land in the destination, when several do, which the To line shows beside the path.
$operationResultCountLabel = '';
if ($prefillPath !== '' && $operationResultSuffix !== '') {
    $operationResultPath = PathNormalizer::normalize($prefillPath) . '/' . $operationResultSuffix;
} elseif ($prefillPath !== '' && $currentOperationMode !== 'files' && $operationResultCount > 1) {
    $operationResultCountLabel = Cast::toString($currentOperationOption['sourceLabel'] ?? '');
}
/** @var array<string, array<string, mixed>> $affectedByMode */
$affectedByMode = (array) ($affectedByMode ?? []);

// Defines $showPath(), the user's chosen path form, for visible text and tooltips
// only. Every data-* path attribute below stays in server form.
require __DIR__ . '/_path-display.php';
/** @var callable(string): string $showPath */
?>
<div class="modal-backdrop"
     data-modal-dismiss="dismissCtxDialog">
    <div class="modal-content modal-size--lg" role="dialog" aria-modal="true" aria-label="<?= ViewEscape::escape($dialogTitle) ?>">
        <?php if ($art !== null): ?>
            <?php
            $artTitleHtml = ModalChrome::title($dialogTitle, Icon::MoveTo);
            $artActionsHtml = ModalChrome::help(HelpDialog::MoveToFolder, $helpTopics ?? null) . ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']);
            require __DIR__ . '/modal-art-header.php';
            ?>
        <?php else: ?>
            <div class="modal-header">
                <?= ModalChrome::title($dialogTitle, Icon::MoveTo) ?>
                <?= ModalChrome::help(HelpDialog::MoveToFolder, $helpTopics ?? null) ?>
                <?= ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']) ?>
            </div>
        <?php endif; ?>
        <form class="modal-form"
              data-path-operation-dialog
              data-path-operation="move"
              hx-post="<?= ViewEscape::escape('/partials/ctx-dialog/move' . ($filterQuery !== '' ? '?' . $filterQuery : '')) ?>"
              hx-ext="json-body"
              hx-target="#ctx-dialog-anchor"
              hx-swap="innerHTML" method="post">
            <div class="modal-body">
                <?php foreach ($fileIds as $id): ?>
                    <input type="hidden" name="file_ids[]" value="<?= ViewEscape::escape((string) $id) ?>">
                <?php endforeach; ?>
                <?php foreach ($folderPaths as $path): ?>
                    <input type="hidden" name="folder_paths[]" value="<?= ViewEscape::path($path) ?>">
                <?php endforeach; ?>
                <input type="hidden" name="note_text" value="<?= ViewEscape::escape($noteText) ?>">
                <input type="hidden" name="_csrf" value="<?= ViewEscape::escape($csrfToken) ?>">

                <?php if ($nothingToDo): ?>
                    <?= EmptyState::html('There is nothing to move.', Cast::toString($currentOperationOption['reason'] ?? ''), Icon::MoveTo) ?>
                <?php else: ?>
                <?php include __DIR__ . '/ctx-dialog-move-scope.php'; ?>

                <?php include __DIR__ . '/ctx-dialog-dest-field.php'; ?>

                <?php if ($operationSourceDisplay !== ''): ?>
                    <dl class="ctx-dialog-move-paths">
                        <div>
                            <dt>From</dt>
                            <dd><code data-path-operation-source><?= ViewEscape::shownPath($showPath($operationSourceDisplay)) ?></code></dd>
                        </div>
                        <div>
                            <dt>To</dt>
                            <dd><code class="parts parts--inline" data-path-operation-result><?php if ($operationResultCountLabel === ''): ?><?= ViewEscape::shownPath($showPath($operationResultPath)) ?><?php else: ?><span><?= ViewEscape::shownPath($showPath($operationResultPath)) ?></span> <?= LineParts::html([$operationResultCountLabel]) ?><?php endif; ?></code></dd>
                        </div>
                    </dl>
                    <?= InlineStatus::html('', small: true, attributes: ['data-path-operation-fit-note' => true, 'role' => 'status']) ?>
                <?php endif; ?>

                <div class="ctx-dialog-operation-status">
                    <?php foreach ($affectedByMode as $affectedMode => $affectedData): ?>
                        <?php
                        $affectedFiles = array_values((array) ($affectedData['affectedFiles'] ?? []));
                        $affectedFolders = array_values((array) ($affectedData['affectedFolders'] ?? []));
                        // Exact total behind the capped flat list. Reset every
                        // iteration, because an include shares this scope.
                        $affectedFileTotal = Cast::toInt($affectedData['affectedFileTotal'] ?? count($affectedFiles));
                        $affectedOption = [];
                        foreach ($operationModeOptions as $option) {
                            if (Cast::toString($option['value'] ?? '') === $affectedMode) {
                                $affectedOption = $option;
                            }
                        }
                        // The fold names what the mode's button acts on.
                        $affectedSummary = match ($affectedMode) {
                            'folders' => CountFormatter::withNoun(Cast::toInt($affectedOption['resultCount'] ?? 0), 'Folder', 'Folders'),
                            'titles' => CountFormatter::withNoun(Cast::toInt($affectedOption['resultCount'] ?? 0), 'Title', 'Titles'),
                            default => CountFormatter::withNoun(Cast::toInt($affectedOption['fileCount'] ?? $affectedFileTotal), 'File', 'Files'),
                        };
                        $affectedNote = Cast::toString($affectedOption['note'] ?? '');
                        ?>
                        <div class="ctx-dialog-operation-affected"
                             data-path-operation-affected="<?= ViewEscape::escape(Cast::toString($affectedMode)) ?>"<?= $currentOperationMode === $affectedMode ? '' : ' hidden' ?>>
                            <?php if ($affectedNote !== ''): ?>
                                <p class="ctx-dialog-note"><?= OptionName::marked($affectedNote) ?></p>
                            <?php endif; ?>
                            <?php $listingFate = SelectionFileListing::MORE_MOVE; ?>
                            <?php if (isset($affectedData['listing'])): ?>
                                <?php
                                $listing = (array) $affectedData['listing'];
                                $listingSummary = $affectedSummary;
                                require __DIR__ . '/ctx-dialog-file-listing.php';
                                ?>
                            <?php else: ?>
                                <?php include __DIR__ . '/ctx-dialog-affected.php'; ?>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>

                </div>
                <?php endif; ?>

                <?= InlineStatus::html($errorMessage, StatusTone::Error, attributes: ['id' => $destStatusId, 'role' => 'alert']) ?>
            </div>
            <?php if (!$nothingToDo): ?>
            <div class="modal-footer modal-footer--split">
                <?php $askConnectionsContext = 'move';
                $afterOptionsFileUse = true;
                include __DIR__ . '/ctx-dialog-after-options.php'; ?>
                <div class="modal-footer__actions">
                    <button type="button" class="btn btn--ghost" data-action="ctx.dismiss">Cancel</button>
                    <?php
                    // The button names what it acts on, and Folders, which takes the files the filters hide too, is red.
                    // context-menus.js swaps the label and the class as the mode changes.
                    $submitLabel = Cast::toString($currentOperationOption['submitLabel'] ?? 'Move');
                    $submitOff = $currentOperationOff || str_starts_with($errorMessage, 'Cannot continue:') ? 'disabled' : '';
                    ?>
                    <?php if (Cast::toString($currentOperationOption['submitTone'] ?? 'primary') === 'danger'): ?>
                        <button type="submit" class="btn btn--danger" data-path-operation-submit <?= $submitOff ?>><?= ViewEscape::escape($submitLabel) ?></button>
                    <?php else: ?>
                        <button type="submit" class="btn btn--primary" data-path-operation-submit <?= $submitOff ?>><?= ViewEscape::escape($submitLabel) ?></button>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </form>
    </div>
</div>
