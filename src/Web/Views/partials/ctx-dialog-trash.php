<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\ControlHelp;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\HelpIcon;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalArt;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\OptionReason;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\SelectionFileListing;
use App\Web\Services\SelectionTrashDialog;

/**
 * The Delete dialog, in Files, Folders or Titles mode, behind the shared mode switch.
 *
 * Each mode is a fieldset, and only the active one is enabled, so a post carries that mode's
 * options and hash alone. Files names the checked files the table shows, Folders every file of
 * its folders with the ones the filters hide marked, and each button says what it trashes. A mode that cannot run draws its reason in place of a question, and
 * the footer draws no button for it. app/trash-dialog switches modes and holds the removal behind
 * Confirm Removal. Posts to `/partials/ctx-dialog/trash` with the table's filters.
 *
 * Variables injected by {@see \App\Web\Controllers\SelectionTrashController}:
 * @param array{files: list<int>, folders: list<string>, titles: list<int>} $selection
 * @param array<string, mixed> $description From {@see SelectionTrashDialog::describe()}.
 * @param array<string, mixed> $operationModeData From {@see SelectionTrashDialog::modeSwitch()}.
 * @param string $filterQuery The table's filters, which the post carries back.
 * @param ModalArt|null $art The title's artwork when the dialog covers one title, else null.
 * @param array<string, bool> $choices What the user checked, empty on first render.
 * @param string $errorMessage
 * @param string $csrfToken
 */

/** @var array{files: list<int>, folders: list<string>, titles: list<int>} $selection */
$selection = (array) ($selection ?? []);
/** @var array<string, mixed> $description */
$description = (array) ($description ?? []);
/** @var array<string, bool> $choices */
$choices = (array) ($choices ?? []);
$errorMessage = Cast::toString($errorMessage ?? '');
$art = ($art ?? null) instanceof ModalArt ? $art : null;
$csrfToken = Cast::toString($csrfToken ?? '');
$filterQuery = Cast::toString($filterQuery ?? '');
$activeMode = Cast::toString($description['mode'] ?? 'files');
// A menu item that says Title opens the dialog locked to the title, under its own name.
$titleLocked = (bool) (((array) ($operationModeData ?? []))['locked'] ?? false);
$dialogTitle = $titleLocked ? 'Delete Title' : 'Delete';
$firstRender = $choices === [];
// Why each mode cannot run, or empty. A locked dialog runs Titles or nothing. With nothing to
// do, the dialog draws no footer and closes from its header.
$reasons = [];
foreach (['files', 'folders', 'titles'] as $mode) {
    $reasons[$mode] = Cast::toString(((array) ($description[$mode] ?? []))['reason'] ?? '');
}
$nothingToDo = $titleLocked ? $reasons['titles'] !== '' : !in_array('', $reasons, true);
$postUrl = '/partials/ctx-dialog/trash' . ($filterQuery !== '' ? '?' . $filterQuery : '');

require __DIR__ . '/_path-display.php';
/** @var callable(string): string $showPath */

/**
 * One checkbox row of a mode's options, as escaped markup: a live option has its help, and an
 * option that is off has its reason under it.
 *
 * @param string $note What the option does, in visible text under it, for an option that deletes.
 * @param string $extraAttributesHtml Further attributes for the checkbox, written by this view.
 */
$optionRowHtml = static function (array $answer, string $name, bool $checked, string $help, string $note = '', string $extraAttributesHtml = ''): string {
    $enabled = (bool) ($answer['enabled'] ?? false);
    $label = Cast::toString($answer['label'] ?? '');
    $offReason = OptionReason::of($enabled ? '' : Cast::toString($answer['reason'] ?? ''), !$enabled);
    $tip = ControlHelp::of($label, $enabled ? $help : '');
    $noteId = $enabled && $note !== '' ? 'trash-note-' . bin2hex(random_bytes(4)) : '';

    return '<div class="ctx-dialog-option"><div class="ctx-dialog-option-line">'
        . '<label class="ctx-dialog-option-toggle' . ($enabled ? '' : ' is-disabled') . '"' . $tip->hoverAttributeHtml() . '>'
        . '<input type="checkbox" name="' . ViewEscape::escape($name) . '" value="1"'
        . ($noteId !== '' ? ' aria-describedby="' . ViewEscape::escape($noteId) . '"' : '') . $offReason->controlAttributesHtml()
        . ($enabled && $checked ? ' checked' : '') . ($enabled ? '' : ' disabled') . $extraAttributesHtml . '>'
        . '<span>' . ViewEscape::escape($label) . '</span></label>' . $tip->helpIconHtml() . '</div>'
        . ($noteId !== '' ? '<small class="field-help" id="' . ViewEscape::escape($noteId) . '">' . OptionName::marked($note) . '</small>' : '')
        . $offReason->reasonHtml() . '</div>';
};

/** The opening state of a choice: what the user checked, else the default. */
$checkedFor = static fn(string $name, bool $default): bool => $firstRender ? $default : (bool) ($choices[$name] ?? false);
// With Dry Run on, every button starts a dry run and says so, as app/trash-dialog keeps it.
$dryRun = $checkedFor('dry_run', false);
?>
<div class="modal-backdrop"
     data-modal-dismiss="dismissCtxDialog">
    <div class="modal-content modal-size--lg" role="dialog" aria-modal="true" aria-label="<?= ViewEscape::escape($dialogTitle) ?>">
        <?php if ($art !== null): ?>
            <?php
            $artTitleHtml = ModalChrome::title($dialogTitle, Icon::DeleteItem);
            $artActionsHtml = ModalChrome::help(HelpDialog::Delete, $helpTopics ?? null) . ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']);
            // The files the mode covers, which the switch's own count says too.
            $artFactsHtml = '';
            foreach (SelectionTrashDialog::fileCounts($description) as $mode => $count) {
                $artFactsHtml .= '<span data-trash-mode-for="' . ViewEscape::escape($mode) . '"' . ($mode === $activeMode ? '' : ' hidden') . '>'
                    . ViewEscape::escape(CountFormatter::withNoun($count, 'file', 'files')) . '</span>';
            }
            require __DIR__ . '/modal-art-header.php';
            ?>
        <?php else: ?>
            <div class="modal-header">
                <?= ModalChrome::title($dialogTitle, Icon::DeleteItem) ?>
                <?= ModalChrome::help(HelpDialog::Delete, $helpTopics ?? null) ?>
                <?= ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']) ?>
            </div>
        <?php endif; ?>
        <form class="modal-form"
              data-trash-dialog
              hx-post="<?= ViewEscape::escape($postUrl) ?>"
              hx-ext="json-body"
              hx-target="#ctx-dialog-anchor"
              hx-swap="innerHTML" method="post">
            <div class="modal-body">
                <?= InlineStatus::html($errorMessage, StatusTone::Error, attributes: ['role' => 'alert']) ?>
                <?php foreach ($selection['files'] ?? [] as $id): ?>
                    <input type="hidden" name="files[]" value="<?= ViewEscape::escape((string) $id) ?>">
                <?php endforeach; ?>
                <?php foreach ($selection['folders'] ?? [] as $path): ?>
                    <input type="hidden" name="folders[]" value="<?= ViewEscape::path($path) ?>">
                <?php endforeach; ?>
                <?php foreach ($selection['titles'] ?? [] as $id): ?>
                    <input type="hidden" name="titles[]" value="<?= ViewEscape::escape((string) $id) ?>">
                <?php endforeach; ?>
                <input type="hidden" name="_csrf" value="<?= ViewEscape::escape($csrfToken) ?>">

                <?php if (!$nothingToDo): ?>
                    <?php include __DIR__ . '/ctx-dialog-move-scope.php'; ?>
                <?php endif; ?>

                <?php foreach (['files', 'folders'] as $mode): ?>
                    <?php
                    /** @var array<string, mixed> $modeData */
                    $modeData = (array) ($description[$mode] ?? []);
                    /** @var array<string, mixed>|null $resolution */
                    $resolution = $modeData['resolution'] ?? null;
                    $active = $mode === $activeMode;
                    ?>
                    <fieldset class="ctx-dialog-trash-mode" data-trash-mode="<?= ViewEscape::escape($mode) ?>"<?= $active ? '' : ' hidden disabled' ?>>
                        <?php if ($reasons[$mode] !== ''): ?>
                            <?= EmptyState::html('There is nothing to delete.', $reasons[$mode], Icon::DeleteItem) ?>
                        <?php elseif (is_array($resolution)): ?>
                            <?php
                            // Files acts on the files the table shows, and Folders on every file of its folders.
                            $part = (array) ($resolution[$mode === 'files' ? 'shown' : 'all'] ?? []);
                            $count = Cast::toInt($part['count'] ?? 0);
                            $folders = $mode === 'folders' ? Cast::toStringList($modeData['folders'] ?? []) : [];
                            $fileNoun = CountFormatter::withNoun($count, 'file', 'files');
                            $where = match (true) {
                                $mode === 'files' => '',
                                count($folders) === 1 => ' in ' . basename($folders[0]),
                                default => ' in these ' . CountFormatter::format(count($folders)) . ' folders',
                            };
                            $untracked = (array) ($resolution['untracked'] ?? []);
                            $untrackedCount = Cast::toInt($untracked['count'] ?? 0);
                            $hiddenNote = Cast::toString($modeData['hiddenNote'] ?? '');
                            ?>
                            <input type="hidden" name="<?= ViewEscape::escape($mode) ?>_hash" value="<?= ViewEscape::escape(Cast::toString($part['hash'] ?? '')) ?>">
                            <p class="ctx-dialog-question">Move <?= ViewEscape::escape($fileNoun . $where) ?> to the trash?</p>
                            <?php if (count($folders) === 1): ?>
                                <p class="ctx-dialog-note"<?= ValueTitle::attribute($showPath($folders[0])) ?>><?= ViewEscape::shownPath($showPath($folders[0])) ?></p>
                            <?php endif; ?>
                            <?php if ($hiddenNote !== ''): ?>
                                <p class="ctx-dialog-note"><?= OptionName::marked($hiddenNote) ?></p>
                            <?php endif; ?>
                            <?php
                            $listing = (array) ($modeData['listing'] ?? []);
                            $listingSummary = $mode === 'files'
                                ? CountFormatter::withNoun($count, 'File', 'Files')
                                : CountFormatter::withNoun(count($folders), 'Folder', 'Folders');
                            require __DIR__ . '/ctx-dialog-file-listing.php';
                            ?>

                            <?php if (($bazarrFiles ?? 0) > 0): ?>
                                <?php $fileCount = count($selection['files'] ?? []); require __DIR__ . '/new-subtitles-bazarr-note.php'; ?>
                            <?php endif; ?>
                            <div class="ctx-dialog-operation-options ctx-dialog-operation-options--standalone ctx-dialog-operation-options--stack">
                                <?php
                                /** @var array<string, mixed> $askConnectionsData */
                                $askConnectionsData = (array) ($modeData['ask'] ?? []);
                                $askConnectionsDefaultChecked = $checkedFor('ask_connections_to_rescan', true);
                                $askConnectionsContext = 'trash';
                                require __DIR__ . '/ctx-dialog-ask-connections-toggle.php';
                                ?>
                                <?= $optionRowHtml((array) ($modeData['unmonitor'] ?? []), 'unmonitor_in_media_manager', $checkedFor('unmonitor_in_media_manager', false), 'Unmonitors what the trash removes, so it is not downloaded again. The title and its history stay in the media manager.') ?>
                            </div>

                            <p class="ctx-dialog-note">
                                <?php if ($untrackedCount > 0): ?>
                                    <?= $mode === 'folders' && count($folders) > 1 ? 'The folders also hold' : 'The folder also holds' ?> <?= ViewEscape::escape(((bool) ($untracked['complete'] ?? false) ? '' : 'at least ') . CountFormatter::withNoun($untrackedCount, 'file', 'files')) ?> that <?= $untrackedCount === 1 ? 'is' : 'are' ?> not in the library. <?= $untrackedCount === 1 ? 'It stays' : 'They stay' ?> on disk.
                                <?php endif; ?>
                                The files can be restored from the trash until they are deleted from it.
                            </p>
                        <?php endif; ?>
                    </fieldset>
                <?php endforeach; ?>

                <?php
                /** @var array<string, mixed> $titlesData */
                $titlesData = (array) ($description['titles'] ?? []);
                /** @var list<array{id: int, name: string, path: string, fileCount: int, selectedCount: int, groups: list<array{folder: string, files: list<array{name: string, hidden: bool}>}>}> $titleRows */
                $titleRows = array_values((array) ($titlesData['titles'] ?? []));
                $titleCount = count($titleRows);
                $titleFileCount = count((array) ($titlesData['fileIds'] ?? []));
                $titleListingMore = Cast::toInt($titlesData['more'] ?? 0);
                $outside = Cast::toInt($titlesData['outside'] ?? 0);
                /** @var array<string, mixed> $removal */
                $removal = (array) ($titlesData['removal'] ?? []);
                $removalEnabled = (bool) ($removal['enabled'] ?? false);
                $removalLabel = Cast::toString($removal['label'] ?? 'Remove from Media Manager');
                $removalProduct = preg_replace('/^Remove from\s+/', '', $removalLabel) ?? '';
                $removalProduct = $removalProduct === '' || $removalProduct === 'Media Manager' ? 'The media manager' : $removalProduct;
                $removing = $removalEnabled && $checkedFor('remove_from_media_manager', false);
                $confirmed = $removing && $checkedFor('confirm_removal', false);
                $exclusionReason = $removalEnabled
                    ? 'Check "' . $removalLabel . '" first. An exclusion is added by the media manager this removes the titles from.'
                    : Cast::toString($removal['reason'] ?? '');
                $exclusionOff = OptionReason::of($exclusionReason, !$removing);
                $activeTitles = $activeMode === 'titles';
                ?>
                <fieldset class="ctx-dialog-trash-mode" data-trash-mode="titles"<?= $activeTitles ? '' : ' hidden disabled' ?>>
                    <?php if ($titleCount === 0): ?>
                        <?= EmptyState::html('There is nothing to delete.', $reasons['titles'], Icon::DeleteItem) ?>
                    <?php else: ?>
                        <input type="hidden" name="titles_hash" value="<?= ViewEscape::escape(Cast::toString($titlesData['hash'] ?? '')) ?>">
                        <p class="ctx-dialog-question">
                            Move <?= ViewEscape::escape(CountFormatter::withNoun($titleFileCount, 'file', 'files')) ?> of
                            <?= ViewEscape::escape($titleCount === 1 ? $titleRows[0]['name'] : CountFormatter::withNoun($titleCount, 'title', 'titles')) ?> to the trash?
                        </p>
                        <details class="ctx-dialog-affected" data-file-listing<?= $titleCount <= 5 ? ' open' : '' ?>>
                            <summary class="ctx-dialog-affected-summary"><?= ViewEscape::escape(CountFormatter::withNoun($titleCount, 'Title', 'Titles')) ?></summary>
                            <div class="ctx-dialog-affected-list">
                                <?php foreach ($titleRows as $row): ?>
                                    <?php
                                    // A title past the fold's limit has no file listed, and its files join the count below.
                                    $rowGroups = array_values((array) ($row['groups'] ?? []));
                                    if ($rowGroups === []) {
                                        continue;
                                    }
                                    $rowFiles = Cast::toInt($row['fileCount']);
                                    $rowSelected = Cast::toInt($row['selectedCount']);
                                    $reach = $rowFiles === 1 ? 'its file' : 'all ' . CountFormatter::withNoun($rowFiles, 'file', 'files');
                                    if ($rowSelected > 0 && $rowSelected < $rowFiles) {
                                        $reach .= ', ' . CountFormatter::format($rowSelected) . ' selected';
                                    }
                                    ?>
                                    <div class="ctx-dialog-affected-group ctx-dialog-affected-title"<?= ValueTitle::attribute($showPath(Cast::toString($row['path']))) ?>>
                                        <?= Icon::Title->html() ?>
                                        <span class="ctx-dialog-affected-group-name"><?= ViewEscape::escape(Cast::toString($row['name'])) ?></span>
                                        <span class="ctx-dialog-affected-group-count"><?= ViewEscape::escape($reach) ?></span>
                                    </div>
                                    <div class="ctx-dialog-affected-title-files">
                                        <?php
                                        $listingGroups = $rowGroups;
                                        require __DIR__ . '/_file-listing-groups.php';
                                        ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </details>
                        <?php if ($titleListingMore > 0): ?>
                            <?= InlineStatus::markupHtml('<strong>' . OptionName::marked(SelectionFileListing::moreSentence($titleListingMore, SelectionFileListing::MORE_TRASH)) . '</strong>', StatusTone::Warning, extra: 'ctx-dialog-affected-more') ?>
                        <?php endif; ?>
                        <?php if ($outside > 0): ?>
                            <p class="ctx-dialog-note"><?= ViewEscape::escape(CountFormatter::withNoun($outside, 'selected file belongs', 'selected files belong')) ?> to no title and <?= $outside === 1 ? 'stays' : 'stay' ?> where <?= $outside === 1 ? 'it is' : 'they are' ?>.</p>
                        <?php endif; ?>

                        <div class="ctx-dialog-operation-options ctx-dialog-operation-options--standalone ctx-dialog-operation-options--stack">
                            <div class="ctx-dialog-option-tree">
                                <?= $optionRowHtml($removal, 'remove_from_media_manager', $removing, '', 'Deletes each series, movie, or album from the media manager that owns it. Lidarr removal is album-only and never removes the artist.', ' data-action-change="trash.removal" data-trash-removal') ?>
                                <div class="ctx-dialog-option ctx-dialog-option--nested">
                                    <div class="ctx-dialog-option-line">
                                        <span class="ctx-dialog-option-branch" aria-hidden="true"></span>
                                        <label class="ctx-dialog-option-toggle<?= $removing ? '' : ' is-disabled' ?>">
                                            <input type="checkbox"
                                                   name="add_list_exclusion"
                                                   value="1"
                                                   data-trash-exclusion
                                                   <?= $exclusionOff->controlAttributesHtml() ?>
                                                   <?= $removing && $checkedFor('add_list_exclusion', false) ? 'checked' : '' ?>
                                                   <?= $removing ? '' : 'disabled' ?>>
                                            <span>Add Import List Exclusion</span>
                                        </label>
                                        <?= HelpIcon::popover('Add Import List Exclusion', 'Asks the media manager to add an import-list exclusion, so an auto-add list does not put the title back.') ?>
                                    </div>
                                    <?= $exclusionOff->reasonHtml() ?>
                                </div>
                            </div>
                            <?= Callout::open(CalloutTone::Danger, Icon::StatusWarning, small: true, attributes: ['data-trash-removal-callout' => true, 'hidden' => !$removing]) ?>
                                <div class="callout-body">
                                    <p><?= ViewEscape::escape($removalProduct) ?> deletes <?= $titleCount === 1 ? 'this title' : 'these titles' ?> with <?= $titleCount === 1 ? 'its' : 'their' ?> download history, blocklist entries, and settings. This cannot be undone.</p>
                                    <label class="ctx-dialog-option-toggle">
                                        <input type="checkbox"
                                               name="confirm_removal"
                                               value="1"
                                               data-action-change="trash.confirm-removal"
                                               data-trash-confirm
                                               <?= $confirmed ? 'checked' : '' ?>
                                               <?= $removing ? '' : 'disabled' ?>>
                                        <span>Confirm Removal</span>
                                    </label>
                                </div>
                            <?= Callout::close() ?>
                            <?php
                            /** @var array<string, mixed> $askConnectionsData */
                            $askConnectionsData = (array) ($titlesData['ask'] ?? []);
                            $askConnectionsDefaultChecked = $checkedFor('ask_connections_to_rescan', true);
                            $askConnectionsContext = 'title-removal';
                            require __DIR__ . '/ctx-dialog-ask-connections-toggle.php';
                            ?>
                        </div>

                        <p class="ctx-dialog-note">
                            The files can be restored from the trash until they are deleted from it. Each title
                            keeps its history and episode numbering in Tabularr until its scanned data is purged.
                        </p>
                    <?php endif; ?>
                </fieldset>
                <?php if (!$nothingToDo): ?>
                    <?php // Outside every mode's fieldset, so each mode posts it. Edit Options on a dry run opens the dialog with it on.?>
                    <div class="ctx-dialog-operation-options ctx-dialog-operation-options--standalone">
                        <div class="ctx-dialog-option"><div class="ctx-dialog-option-line">
                            <label class="ctx-dialog-option-toggle" data-tooltip="<?= ViewEscape::escape('Lists what would go to the trash, and moves, deletes, and removes nothing.') ?>"><input type="checkbox" name="dry_run" value="1"<?= $dryRun ? ' checked' : '' ?> data-action-change="trash.dry-run" data-trash-dry-run><span>Dry Run</span></label>
                        </div></div>
                    </div>
                <?php endif; ?>
            </div>
            <?php if (!$nothingToDo): ?>
            <div class="modal-footer">
                <button type="button" class="btn btn--ghost" data-action="ctx.dismiss">Cancel</button>
                <?php foreach (['files', 'folders'] as $mode): ?>
                    <?php
                    if ($reasons[$mode] !== '') {
                        continue;
                    }
                    $fileTotal = SelectionTrashDialog::fileCounts($description)[$mode];
                    $folderTotal = count(Cast::toStringList(((array) ($description['folders'] ?? []))['folders'] ?? []));
                    // The button names what it trashes: "Trash 15 Files", or "Trash 5 Folders (66 Files)".
                    $buttonLabel = $mode === 'files'
                        ? 'Trash ' . CountFormatter::withNoun($fileTotal, 'File', 'Files')
                        : 'Trash ' . CountFormatter::withNoun($folderTotal, 'Folder', 'Folders') . ' (' . CountFormatter::withNoun($fileTotal, 'File', 'Files') . ')';
                    $off = $mode === $activeMode ? '' : ' hidden disabled';
                    ?>
                    <button type="submit" class="btn <?= ViewEscape::escape($dryRun ? 'btn--primary' : 'btn--danger') ?>" data-trash-mode-for="<?= ViewEscape::escape($mode) ?>" data-label-plain="<?= ViewEscape::escape($buttonLabel) ?>"<?= $off ?>><?= ViewEscape::escape($dryRun ? 'Dry Run' : $buttonLabel) ?></button>
                <?php endforeach; ?>
                <?php if ($titleCount > 0): ?>
                <?php
                $plainLabel = 'Delete ' . CountFormatter::noun($titleCount, 'Title', 'Titles');
                $removalButtonLabel = 'Delete and ' . $removalLabel;
                ?>
                <button type="submit"
                        class="btn <?= ViewEscape::escape($dryRun ? 'btn--primary' : 'btn--danger') ?>"
                        data-trash-mode-for="titles"
                        data-trash-titles-submit
                        data-label-plain="<?= ViewEscape::escape($plainLabel) ?>"
                        data-label-removal="<?= ViewEscape::escape($removalButtonLabel) ?>"
                        <?= $activeTitles && (!$removing || $confirmed) ? '' : 'disabled' ?>
                        <?= $activeTitles ? '' : 'hidden' ?>><?= ViewEscape::escape(match (true) {
                            $dryRun => 'Dry Run',
                            $removing => $removalButtonLabel,
                            default => $plainLabel,
                        }) ?></button>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </form>
    </div>
</div>
