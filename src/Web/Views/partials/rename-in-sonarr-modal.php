<?php

declare(strict_types=1);

use App\Core\Utils\Json;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\RenameInSonarrPreview;
use App\Web\Presenters\RenameInSonarrRow;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;

/**
 * Rename in Sonarr, which an Episode Matching card's Sonarr panel opens: each file of the series
 * named for another episode than the one Sonarr has it under, with its name now and the one Sonarr
 * would give it, from Sonarr's rename preview. A file whose name Sonarr keeps stays in the list,
 * and the Rename button names how many files Sonarr renames. Where the list is empty, a sentence
 * says why and only Close is left. After Rename, the dialog says the task is queued in place of the
 * list, so the page under it stays as it was, and puts that line in the Sonarr panel of the series'
 * card too, marked as waiting, so the card is drawn again in its place with the new names when a
 * task ends, through the live update that a task ended.
 *
 * @var int $titleId
 * @var RenameInSonarrPreview $preview
 * @var string $queued The sentence that the task is queued, or '' before Rename.
 * @var string $error Why the task was not started, or ''.
 */
$queued ??= '';
$error ??= '';
$button = $queued === '' ? $preview->buttonLabel() : '';
?>
<div class="modal-backdrop" id="rename-in-sonarr-modal" data-modal-dismiss="removeModal" data-on-mount="modal.escape">
    <div class="modal-content modal-size--wide" role="dialog" aria-modal="true" aria-labelledby="rename-in-sonarr-title">
        <div class="modal-header">
            <?= ModalChrome::title(HelpDialog::RenameInSonarr->title(), Icon::EpisodeFilesOnDisk, 'rename-in-sonarr-title') ?>
            <div class="modal-header__actions">
                <?= ModalChrome::help(HelpDialog::RenameInSonarr, $helpTopics ?? null) ?>
                <?= ModalChrome::close('Close', ['data-action' => 'modal.remove']) ?>
            </div>
        </div>
        <div class="modal-body modal-body--scrollable">
            <?php if ($queued !== ''): ?>
                <?= InlineStatus::html($queued, StatusTone::Success, attributes: ['role' => 'status']) ?>
            <?php elseif ($preview->emptyText() !== ''): ?>
                <p class="eo-rename__empty"><?= ViewEscape::escape($preview->emptyText()) ?></p>
            <?php else: ?>
                <div class="data-table-stack">
                    <table class="data-table data-table--sticky">
                        <thead><tr><th>Name Now</th><th>New Name</th></tr></thead>
                        <tbody>
                        <?php foreach ($preview->rows as $row): ?>
                            <?php /** @var RenameInSonarrRow $row */ ?>
                            <tr>
                                <td class="data-table__main eo-rename__name"><?= ViewEscape::name($row->nameNow) ?></td>
                                <td class="eo-rename__name<?= $row->newName === '' ? ' data-table__muted' : '' ?>"><?= $row->newName === '' ? ViewEscape::escape($row->newNameText()) : ViewEscape::name($row->newName) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="eo-rename__watch"><?= ViewEscape::escape(RenameInSonarrPreview::WATCH_FIRST) ?></p>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <?= InlineStatus::error($error) ?>
            <?php endif; ?>
        </div>
        <div class="modal-footer">
            <?php if ($button === ''): ?>
                <button type="button" class="btn btn--ghost" data-action="modal.remove">Close</button>
            <?php else: ?>
                <button type="button" class="btn btn--ghost" data-action="modal.remove">Cancel</button>
                <button type="button" class="btn btn--primary btn--holds-press" data-row-action="rename-in-sonarr" hx-post="/ui/title/<?= (int) $titleId ?>/rename-in-sonarr"
                        hx-vals="<?= ViewEscape::escape(Json::encodeValue(['file_ids' => implode(',', $preview->renamedIds())]) ?? '{}') ?>" hx-target="#rename-in-sonarr-modal" hx-swap="outerHTML"><?= ViewEscape::escape($button) ?></button>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php if ($queued !== ''): ?>
<div hx-swap-oob="innerHTML:#episode-card-<?= (int) $titleId ?> [data-reach=manager] [data-reach-status]"><?= InlineStatus::html('Rename Files in Media Manager is queued for the files named for other episodes.', StatusTone::Success, small: true, attributes: ['role' => 'status', 'data-order-waiting' => '']) ?></div>
<?php endif; ?>
