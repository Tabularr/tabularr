<?php

declare(strict_types=1);

use App\Core\Utils\Json;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\RenameInSonarrPreview;
use App\Web\Presenters\RenameInSonarrRow;
use App\Web\Presenters\SeriesRun;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;

/**
 * Rename in Sonarr, which the button beside an Episode Matching card's warning of the files named
 * for other episodes opens, above the card's table: each file of the series
 * named for another episode than the one Sonarr has it under, as a name change, its name now over
 * the one Sonarr would give it, from Sonarr's rename preview. A file whose name Sonarr keeps stays
 * in the list, and the Rename button names how many files Sonarr renames. The dialog is as wide as
 * the longest name, as Bulk Rename is, and only the list scrolls, filling the height the dialog has,
 * so the sentence under it and the buttons stay in view. Where the list is empty, a sentence says why in a compact
 * dialog and only Close is left. After Rename, the dialog says the task is queued in place of the
 * list, so the page under it stays as it was, and puts that line beside the warning's Rename in
 * Sonarr on the series' card too, marked as waiting, so the card is drawn again in its place with the new names when a
 * task ends, through the live update that a task ended.
 *
 * @var int $titleId
 * @var RenameInSonarrPreview $preview
 * @var string $queued The sentence that the task is queued, or '' before Rename.
 * @var string $error Why the task was not started, or ''.
 * @var SeriesRun|null $run The run that was queued, which the series' card then names, or null before Rename.
 * @var string $sonarrUrl The series in Sonarr, which Open in Sonarr beside the Rename button opens, or ''. When the files hold
 *                        the episodes their old names give, as after TVDB reordered a season, renaming gives
 *                        each a wrong title, and a person who knows Sonarr chooses the episodes there.
 */
$queued ??= '';
$run ??= null;
$seriesRuns = $run === null ? [] : [$run];
$sonarrUrl ??= '';
$error ??= '';
$button = $queued === '' ? $preview->buttonLabel() : '';
$listed = $queued === '' && $preview->emptyText() === '';
?>
<div class="modal-backdrop" id="rename-in-sonarr-modal" data-modal-dismiss="removeModal" data-on-mount="modal.escape">
    <div class="modal-content <?= $listed ? 'modal-size--elastic' : 'modal-size--md' ?>" role="dialog" aria-modal="true" aria-labelledby="rename-in-sonarr-title">
        <div class="modal-header">
            <?= ModalChrome::title(HelpDialog::RenameInSonarr->title(), Icon::EpisodeFilesOnDisk, 'rename-in-sonarr-title') ?>
            <div class="modal-header__actions">
                <?= ModalChrome::help(HelpDialog::RenameInSonarr, $helpTopics ?? null) ?>
                <?= ModalChrome::close('Close', ['data-action' => 'modal.remove']) ?>
            </div>
        </div>
        <?php // A list of files scrolls alone and fills the height the dialog has, so the sentence under it and the buttons stay in view with one scrollbar.?>
        <div class="modal-body <?= $listed ? 'eo-rename__body' : 'modal-body--scrollable' ?>">
            <?php if ($queued !== ''): ?>
                <?= InlineStatus::html($queued, StatusTone::Success, attributes: ['role' => 'status']) ?>
            <?php elseif ($preview->emptyText() !== ''): ?>
                <p class="eo-rename__empty"><?= ViewEscape::escape($preview->emptyText()) ?></p>
            <?php else: ?>
                <div class="card card--flush eo-rename__list" role="list" aria-label="Files">
                    <?php foreach ($preview->rows as $row): ?>
                        <?php /** @var RenameInSonarrRow $row */ ?>
                        <div class="eo-rename__file" role="listitem"><div class="name-change"><div><?= ViewEscape::name($row->nameNow) ?></div><?php if ($row->newName === ''): ?><div class="name-change__kept"><?= ViewEscape::escape($row->newNameText()) ?></div><?php else: ?><div><?= ViewEscape::name($row->newName) ?></div><?php endif; ?></div></div>
                    <?php endforeach; ?>
                </div>
                <p class="eo-rename__does"><?= ViewEscape::escape($preview->underList()) ?></p>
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
                <?php if ($sonarrUrl !== ''): ?>
                    <a class="btn btn--ghost" href="<?= ViewEscape::escape($sonarrUrl) ?>" target="_blank" rel="noreferrer noopener" data-tooltip="<?= ViewEscape::escape(RenameInSonarrPreview::OPEN_IN_SONARR) ?>"><?= Icon::OpenOnSite->html() ?> Open in Sonarr</a>
                <?php endif; ?>
                <button type="button" class="btn btn--primary btn--holds-press" data-row-action="rename-in-sonarr" hx-post="/ui/title/<?= (int) $titleId ?>/rename-in-sonarr"
                        hx-vals="<?= ViewEscape::escape(Json::encodeValue(['file_ids' => implode(',', $preview->renamedIds())]) ?? '{}') ?>" hx-target="#rename-in-sonarr-modal" hx-swap="outerHTML"><?= ViewEscape::escape($button) ?></button>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php if ($queued !== ''): ?>
<?php // The line of the run on the series' card, where the card draws its runs, so this page follows the run before a live update names it.?>
<div hx-swap-oob="innerHTML:#episode-card-<?= (int) $titleId ?> [data-card-runs]"><?php require __DIR__ . '/series-runs.php'; ?></div>
<?php endif; ?>
