<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ReorderFilesDialog;
use App\Web\Presenters\ReorderFilesFile;
use App\Web\Presenters\ReorderFilesQueued;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;

/**
 * Reorder Files, which an Episode Matching card opens beside the warning or the notice of the files
 * named for other episodes: each file of the series is a tile of its own, with the episode it is on
 * now under Current, a list under Set To in which a person sets the episode it really is, and the
 * file name under both with the episode title it gives in bold. Every list opens on the episode the
 * file is on now, and the icon between the columns says what each file does: an arrow for a file set
 * to another episode, an equals sign for a file that stays, and a warning for a file that needs the
 * person, because its list is blank or its name gives another episode's title. Auto Match by Title
 * sets every list by the file names. A change draws the dialog again in place, so the button counts
 * the files that move, it stays off while a list is blank, and two files set to one episode stand
 * under the list as a question in place of the button: keep both as parts, join them into one file,
 * or choose again. The answer to a choice patches the dialog in place through `data-live-morph`, so the
 * list keeps its scroll, the tile the person used stays where it is on the screen, and its list keeps
 * the focus, as a list does that the person opened before the answer came. Each list names the value
 * the request sent for it, so a choice made meanwhile is kept, and the requests wait for each other in
 * one queue. The dialog changes no order. After the button, the dialog says what is queued in
 * place of the list, so the card under it stays as it was.
 *
 * @var int $titleId
 * @var ReorderFilesDialog $dialog
 * @var ReorderFilesQueued|null $queued What is queued, or null before the button.
 * @var string $error Why nothing was queued, or ''.
 * @var array<int, string> $sent The episode each list held when the request that draws this was sent, by file, empty for a dialog that opens.
 */
$queued ??= null;
$error ??= '';
$sent ??= [];
$seriesRuns = $queued?->run === null ? [] : [$queued->run];
$listed = $queued === null && $dialog->empty === '' && $dialog->files !== [];
// Files set to one episode are marked in their rows at once, and the question about them stands under the list once no list is blank.
$pairs = $listed ? $dialog->sharing() : [];
$sharing = $listed && $dialog->ready() ? $pairs : [];
// The button stands in every state with a list, turned off while a list is blank or no file moves, with the sentence under the list saying why.
$button = $listed && $sharing === [] ? $dialog->buttonLabel() : '';
$off = $listed && $sharing === [] && (!$dialog->ready() || $button === '');
if ($off) {
    $button = $button !== '' ? $button : 'Reorder Files';
}
$redraw = 'hx-post="/partials/title/' . (int) $titleId . '/reorder-files" hx-include="#reorder-files-form" hx-target="#reorder-files-form" hx-swap="outerHTML" hx-sync="#reorder-files-modal:queue all"';
$start = 'hx-post="/ui/title/' . (int) $titleId . '/reorder-files" hx-include="#reorder-files-form" hx-target="#reorder-files-form" hx-swap="outerHTML" hx-sync="#reorder-files-modal:queue all"';
?>
<?php // Each request sends two fields for every file of the series, past the 1,000 a form keeps for a long one, so it goes as a JSON body.?>
<div class="modal-backdrop" id="reorder-files-modal" hx-ext="json-body" data-modal-dismiss="removeModal" data-on-mount="modal.escape">
    <div class="modal-content <?= $listed ? 'modal-size--elastic' : 'modal-size--md' ?>" role="dialog" aria-modal="true" aria-labelledby="reorder-files-title">
        <div class="modal-header">
            <?= ModalChrome::title(HelpDialog::ReorderFiles->title(), Icon::EpisodeFilesOnDisk, 'reorder-files-title') ?>
            <div class="modal-header__actions">
                <?= ModalChrome::help(HelpDialog::ReorderFiles, $helpTopics ?? null) ?>
                <?= ModalChrome::close('Close', ['data-action' => 'modal.remove']) ?>
            </div>
        </div>
        <?php // A list of files scrolls alone and fills the height the dialog has, so the question under it and the buttons stay in view with one scrollbar.?>
        <?php // The body is the live region an answer patches, and the footer's buttons go along with it.?>
        <div id="reorder-files-form" class="modal-body <?= $listed ? 'eo-rename__body' : 'modal-body--scrollable' ?>" data-live-morph hx-select="#reorder-files-form" hx-select-oob="#reorder-files-footer">
            <?php // What Sonarr answered about renaming when the dialog opened, which each redraw keeps rather than asking again.?>
            <input type="hidden" name="renames" value="<?= $dialog->renames === null ? '' : ($dialog->renames ? 'yes' : 'no') ?>">
            <?php // What this dialog shows of each file, which each press sends back, so a change by a scan, Sonarr, or another tab since stops it.?>
            <?php foreach ($dialog->seen() as $seenId => $seenValue): ?>
                <input type="hidden" name="seen[<?= (int) $seenId ?>]" value="<?= ViewEscape::escape($seenValue) ?>">
            <?php endforeach; ?>
            <?php if ($queued !== null): ?>
                <?= InlineStatus::html($queued->sentence, $queued->tone(), attributes: ['role' => 'status']) ?>
            <?php elseif (!$listed): ?>
                <p class="eo-rename__empty"><?= ViewEscape::escape($dialog->empty !== '' ? $dialog->empty : 'This series has no file to choose an episode for.') ?></p>
            <?php else: ?>
                <div class="eo-reorder__intro">
                    <p class="eo-rename__empty"><?= ViewEscape::escape($dialog->intro()) ?></p>
                    <button type="button" class="btn btn--sm btn--holds-press" data-row-action="auto-match" <?= $redraw ?> hx-vals="<?= ViewEscape::jsonAttribute(['auto' => '1']) ?>"
                            data-tooltip="Sets each file to the episode whose title its file name gives, or leaves it blank"><?= Icon::ReorderAutoMatch->html() ?> Auto Match by Title</button>
                </div>
                <?php
                $sharedLine = [];
                foreach ($pairs as $key => $files) {
                    foreach ($files as $file) {
                        $sharedLine[$file->id] = $dialog->sharingLine((string) $key, count($files));
                    }
                }
                ?>
                <?php // Every file's list offers every episode of the series, so the episodes are drawn here once and each list reads them, which keeps the dialog growing with the files rather than with their square.?>
                <div id="reorder-files-episodes" hidden data-combo-options="<?= ViewEscape::jsonAttribute(array_map(static fn(array $episode): array => ['value' => $episode['key'], 'label' => $episode['label']], $dialog->episodes)) ?>"></div>
                <div class="eo-rename__list eo-reorder__list" role="list" aria-label="Files" data-holds-place>
                    <?php foreach ($dialog->files as $file): ?>
                        <?php /** @var ReorderFilesFile $file */ ?>
                        <?php
                        $needs = $dialog->needsPerson($file);
                        $tone = match (true) {
                            $needs || isset($sharedLine[$file->id]) => ' eo-reorder__file--needs',
                            $file->moves() => ' eo-reorder__file--moves',
                            default => '',
                        };
                        $now = $dialog->currentOf($file);
                        [$before, $named, $after] = ReorderFilesDialog::nameParts($file->fileName);
                        ?>
                        <div class="eo-reorder__file<?= $tone ?>" role="listitem" data-morph-key="file-<?= (int) $file->id ?>">
                            <div class="eo-reorder__now">
                                <p class="eo-reorder__head">Current</p>
                                <?php if ($now['code'] === '' && $now['title'] === ''): ?>
                                    <p class="eo-reorder__unsure">Tabularr is not sure of its episode.</p>
                                <?php else: ?>
                                    <p class="eo-reorder__episode"><?php if ($now['code'] !== ''): ?><span class="eo-reorder__code"><?= ViewEscape::escape($now['code']) ?></span> <?php endif; ?><?= ViewEscape::name($now['title']) ?></p>
                                <?php endif; ?>
                            </div>
                            <?php if ($needs): ?>
                                <span class="eo-reorder__mark eo-reorder__mark--needs" role="img" aria-label="<?= ViewEscape::escape($dialog->needsPersonWhy($file)) ?>" data-tooltip="<?= ViewEscape::escape($dialog->needsPersonWhy($file)) ?>"><?= Icon::StatusWarning->html() ?></span>
                            <?php elseif ($file->moves()): ?>
                                <span class="eo-reorder__mark eo-reorder__mark--moves" role="img" aria-label="Moves to"><?= Icon::ReorderMoves->html() ?></span>
                            <?php else: ?>
                                <span class="eo-reorder__mark" role="img" aria-label="Stays on"><?= Icon::ReorderStays->html() ?></span>
                            <?php endif; ?>
                            <div class="eo-reorder__to">
                                <p class="eo-reorder__head">Set To</p>
                                <?php if (!$file->hasList()): ?>
                                    <p class="eo-reorder__stays"><?= ViewEscape::escape(ReorderFilesDialog::staysLine($file)) ?></p>
                                <?php else: ?>
                                    <div class="eo-choice" data-combo="<?= ViewEscape::jsonAttribute([
                                        'name' => 'choice[' . $file->id . ']',
                                        'value' => $file->chosen,
                                        'className' => 'combobox--sm',
                                        'placeholder' => 'Choose an Episode',
                                        'ariaLabel' => 'The episode ' . $file->fileName . ' is set to',
                                        'searchable' => true,
                                        'searchAbove' => 10,
                                        'optionsFrom' => 'reorder-files-episodes',
                                        // A blank list opens at the episode the file is on now, which the person still has to choose.
                                        'openAt' => $file->now,
                                        // A series can have hundreds of files, so each list is built on its first use.
                                        'rests' => true,
                                    ]) ?>" data-combo-sent="<?= ViewEscape::escape($sent[$file->id] ?? $file->chosen) ?>" hx-trigger="change" <?= $redraw ?>></div>
                                <?php endif; ?>
                            </div>
                            <p class="eo-reorder__name"><bdi><?= ViewEscape::name($before) ?><?php if ($named !== ''): ?><strong class="eo-reorder__named"><?= ViewEscape::name($named) ?></strong><?= ViewEscape::name($after) ?><?php endif; ?></bdi></p>
                            <?php if (isset($sharedLine[$file->id])): ?>
                                <?= InlineStatus::html($sharedLine[$file->id], StatusTone::Warning, small: true) ?>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php if ($sharing !== []): ?>
                    <?= Callout::open(CalloutTone::Warning, Icon::StatusWarning, small: true, attributes: ['data-two-on-one' => true, 'data-morph-key' => 'two-on-one']) ?>
                        <?php foreach ($sharing as $key => $files): ?>
                            <p><?= OptionName::marked($dialog->sharingSentence((string) $key, count($files))) ?><?php foreach ($files as $index => $file): ?><?= $index === 0 ? ' ' : ' and ' ?><?= ViewEscape::name($file->fileName) ?><?php endforeach; ?>.</p>
                        <?php endforeach; ?>
                        <p>Keep them as the parts of the episode, join them into one file, or choose again.</p>
                        <?php foreach ($sharing as $files): ?>
                            <?php foreach ($files as $file): ?>
                                <input type="hidden" name="again[]" value="<?= (int) $file->id ?>">
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                    <?= Callout::close() ?>
                <?php elseif ($off): ?>
                    <p class="eo-rename__does" id="reorder-files-waits" data-reorder-waits><?php if (!$dialog->ready()): ?><?= ViewEscape::escape($dialog->waiting()) ?><?php else: ?><?= $dialog->nothingMovesHtml() ?><?php endif; ?></p>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <?= InlineStatus::html($error, StatusTone::Error, attributes: ['role' => 'alert', 'data-morph-key' => 'error']) ?>
            <?php endif; ?>
        </div>
        <?php
        // One row for every state: the dismiss first, Choose Again and Join into One File before the commit when two files share an episode, and the commit last.
        $commit = $sharing !== [] ? 'Keep as Parts' : $button;
        // htmx reads hx-vals as an object, so the commit sends one only with the answer Keep as Parts.
        $commitVals = $sharing !== [] ? ' hx-vals="' . ViewEscape::jsonAttribute(['two' => ReorderFilesDialog::PARTS]) . '"' : '';
        ?>
        <div class="modal-footer" id="reorder-files-footer">
            <button type="button" class="btn btn--ghost" data-action="modal.remove" data-morph-key="close"><?= $commit === '' ? 'Close' : 'Cancel' ?></button>
            <?php if ($sharing !== []): ?>
                <button type="button" class="btn btn--ghost" data-morph-key="choose-again" <?= $redraw ?> hx-vals="<?= ViewEscape::jsonAttribute(['again_all' => '1']) ?>" data-tooltip="Puts these files back on the episodes they are on now">Choose Again</button>
                <button type="button" class="btn btn--secondary btn--holds-press" data-morph-key="join" <?= $start ?> hx-vals="<?= ViewEscape::jsonAttribute(['two' => ReorderFilesDialog::JOIN]) ?>" data-tooltip="Names them as parts, then joins them into one file">Join into One File</button>
            <?php endif; ?>
            <?php if ($commit !== ''): ?>
                <button type="button" class="btn btn--primary btn--holds-press" data-morph-key="<?= $sharing !== [] ? 'keep-parts' : 'reorder' ?>" data-row-action="reorder-files"<?= $off ? ' disabled aria-describedby="reorder-files-waits"' : '' ?> <?= $start ?><?= $commitVals ?><?= $sharing !== [] ? ' data-tooltip="' . ViewEscape::escape($dialog->partsTip()) . '"' : '' ?>><?= ViewEscape::escape($commit) ?></button>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php if ($queued !== null): ?>
<?php // The line of the run on the series' card, where the card draws its runs, so this page follows the run before a live update names it.?>
<div hx-swap-oob="innerHTML:#episode-card-<?= (int) $titleId ?> [data-card-runs]"><?php require __DIR__ . '/series-runs.php'; ?></div>
<?php endif; ?>
