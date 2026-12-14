<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\ChooseAndRenameDialog;
use App\Web\Presenters\ChooseAndRenameFile;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;

/**
 * Choose Episodes and Rename, which an Episode Matching card opens beside Rename in Sonarr, or beside
 * Compare Episodes for a series no media manager manages: each file of the series with a list in which
 * a person chooses the episode it holds, starting on the episode its name gives for a file Sonarr
 * manages. A choice draws the dialog again in place, so the button counts the files that move, and two
 * files chosen for one episode stand under the list as a question in place of the button: keep both as
 * parts, join them into one file, or choose again. The dialog changes no order. After the button, the
 * dialog says what is queued in place of the list, so the card under it stays as it was.
 *
 * @var int $titleId
 * @var ChooseAndRenameDialog $dialog
 * @var string $queued The sentence that says what is queued, or '' before the button.
 * @var string $error Why nothing was queued, or ''.
 */
$queued ??= '';
$error ??= '';
$listed = $queued === '' && $dialog->empty === '' && $dialog->files !== [];
$sharing = $listed ? $dialog->sharing() : [];
$button = $listed && $sharing === [] ? $dialog->buttonLabel() : '';
$redraw = 'hx-post="/partials/title/' . (int) $titleId . '/choose-and-rename" hx-include="#choose-and-rename-form" hx-target="#choose-and-rename-modal" hx-swap="outerHTML"';
$start = 'hx-post="/ui/title/' . (int) $titleId . '/choose-and-rename" hx-include="#choose-and-rename-form" hx-target="#choose-and-rename-modal" hx-swap="outerHTML"';
?>
<div class="modal-backdrop" id="choose-and-rename-modal" data-modal-dismiss="removeModal" data-on-mount="modal.escape">
    <div class="modal-content <?= $listed ? 'modal-size--elastic' : 'modal-size--md' ?>" role="dialog" aria-modal="true" aria-labelledby="choose-and-rename-title">
        <div class="modal-header">
            <?= ModalChrome::title(HelpDialog::ChooseAndRename->title(), Icon::EpisodeFilesOnDisk, 'choose-and-rename-title') ?>
            <div class="modal-header__actions">
                <?= ModalChrome::help(HelpDialog::ChooseAndRename, $helpTopics ?? null) ?>
                <?= ModalChrome::close('Close', ['data-action' => 'modal.remove']) ?>
            </div>
        </div>
        <?php // A list of files scrolls alone and fills the height the dialog has, so the question under it and the buttons stay in view with one scrollbar.?>
        <div id="choose-and-rename-form" class="modal-body <?= $listed ? 'eo-rename__body' : 'modal-body--scrollable' ?>">
            <?php // What Sonarr answered about renaming when the dialog opened, which each redraw keeps rather than asking again.?>
            <input type="hidden" name="renames" value="<?= $dialog->renames === null ? '' : ($dialog->renames ? 'yes' : 'no') ?>">
            <?php if ($queued !== ''): ?>
                <?= InlineStatus::html($queued, StatusTone::Success, attributes: ['role' => 'status']) ?>
            <?php elseif (!$listed): ?>
                <p class="eo-rename__empty"><?= ViewEscape::escape($dialog->empty !== '' ? $dialog->empty : 'This series has no file to choose an episode for.') ?></p>
            <?php else: ?>
                <p class="eo-rename__empty"><?= ViewEscape::escape($dialog->intro()) ?></p>
                <div class="card card--flush eo-rename__list" role="list" aria-label="Files">
                    <?php foreach ($dialog->files as $file): ?>
                        <?php /** @var ChooseAndRenameFile $file */ ?>
                        <div class="eo-rename__file" role="listitem">
                            <div><?= ViewEscape::name($file->fileName) ?></div>
                            <?php if ($file->fixed !== ''): ?>
                                <div class="name-change__kept"><?= ViewEscape::escape('It holds ' . $file->fixed . ', so it stays where it is.') ?></div>
                            <?php else: ?>
                                <?php $options = $dialog->episodes; ?>
                                <?php if ($file->chosen === ''): ?><?php array_unshift($options, ['key' => '', 'label' => 'Choose an Episode']); ?><?php endif; ?>
                                <div class="eo-choice" data-combo="<?= ViewEscape::jsonAttribute([
                                    'name' => 'choice[' . $file->id . ']',
                                    'value' => $file->chosen,
                                    'className' => 'combobox--sm',
                                    'ariaLabel' => 'The episode ' . $file->fileName . ' holds',
                                    'searchable' => true,
                                    'searchAbove' => 10,
                                    'options' => array_map(static fn(array $episode): array => ['value' => $episode['key'], 'label' => $episode['label']], $options),
                                ]) ?>" hx-trigger="change" <?= $redraw ?>></div>
                                <?php if ($file->moves()): ?>
                                    <div class="name-change__kept"><?= ViewEscape::escape($file->now === '' ? 'Tabularr is not sure of its episode now.' : 'It is on ' . $dialog->episodeLabel($file->now) . ' now.') ?></div>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php if ($sharing !== []): ?>
                    <?= Callout::open(CalloutTone::Warning, Icon::StatusWarning, small: true, attributes: ['data-two-on-one' => true]) ?>
                        <?php foreach ($sharing as $key => $files): ?>
                            <p><?= ViewEscape::escape($dialog->sharingSentence((string) $key, count($files))) ?><?php foreach ($files as $index => $file): ?><?= $index === 0 ? ' ' : ' and ' ?><?= ViewEscape::name($file->fileName) ?><?php endforeach; ?>.</p>
                        <?php endforeach; ?>
                        <p><?= ViewEscape::escape($dialog->mode === ChooseAndRenameDialog::SONARR ? 'Keep them as the parts of the episode, join them into one file, or choose again.' : 'Choose again, because Tabularr names only files Sonarr manages as the parts of one episode.') ?></p>
                        <?php foreach ($sharing as $files): ?>
                            <?php foreach ($files as $file): ?>
                                <input type="hidden" name="again[]" value="<?= (int) $file->id ?>">
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                    <?= Callout::close() ?>
                <?php elseif ($button === ''): ?>
                    <p class="eo-rename__does">Every file is on the episode chosen for it.</p>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <?= InlineStatus::error($error) ?>
            <?php endif; ?>
        </div>
        <?php
        // One row for every state: the dismiss first, Choose Again and Join into One File before the commit when two files share an episode, and the commit last.
        $commit = $sharing !== [] ? ($dialog->mode === ChooseAndRenameDialog::SONARR ? 'Keep as Parts' : '') : $button;
        // htmx reads hx-vals as an object, so the commit sends one only with the answer Keep as Parts.
        $commitVals = $sharing !== [] ? ' hx-vals="' . ViewEscape::jsonAttribute(['two' => ChooseAndRenameDialog::PARTS]) . '"' : '';
        ?>
        <div class="modal-footer">
            <button type="button" class="btn btn--ghost" data-action="modal.remove"><?= $commit === '' && $sharing === [] ? 'Close' : 'Cancel' ?></button>
            <?php if ($sharing !== []): ?>
                <button type="button" class="btn btn--ghost" <?= $redraw ?> hx-vals="<?= ViewEscape::jsonAttribute(['again_all' => '1']) ?>" data-tooltip="Puts these files back on the episodes they are on now">Choose Again</button>
                <?php if ($dialog->mode === ChooseAndRenameDialog::SONARR): ?>
                    <button type="button" class="btn btn--secondary btn--holds-press" <?= $start ?> hx-vals="<?= ViewEscape::jsonAttribute(['two' => ChooseAndRenameDialog::JOIN]) ?>" data-tooltip="Names them as parts, then joins them into one file">Join into One File</button>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($commit !== ''): ?>
                <button type="button" class="btn btn--primary btn--holds-press" data-row-action="choose-and-rename" <?= $start ?><?= $commitVals ?><?= $sharing !== [] ? ' data-tooltip="' . ViewEscape::escape($dialog->partsTip()) . '"' : '' ?>><?= ViewEscape::escape($commit) ?></button>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php if ($queued !== ''): ?>
<div hx-swap-oob="innerHTML:#episode-card-<?= (int) $titleId ?> [data-choose-and-rename-status]"><?= InlineStatus::html($queued, StatusTone::Success, small: true, attributes: ['role' => 'status', 'data-order-waiting' => '']) ?></div>
<?php endif; ?>
