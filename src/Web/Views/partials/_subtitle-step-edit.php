<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Config\CommandKey;
use App\Web\Config\Icon;
use App\Web\Help\HelpTip;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\FileIcon;
use App\Web\Presenters\HelpTipCallout;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\Spinner;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/** @var array{focus: string, videoName: string, name: string, position: int, total: int, previous: string, next: string, state: string, reason: string, videoId: int, format?: string, oneCueAtATime?: bool, language?: string, mercureUrl?: string, cuesHeld?: bool, spellingRefusal?: string, cues: list<array{key: string, start: int, end: int, text: string}>} $panel */
/** @var string|null $cspNonce */
/** @var HelpTipCallout|null $helpTipCallout Template global. */
// The editor in app/subtitle-step-edit draws the cue table from the cues below, and draws the
// person's own list over them when the page holds one. A page that holds the file's cues already is
// told so and gets none.
$ready = $panel['state'] === 'ready';
?>
<div class="sm-act-head sm-act-head--video">
    <div class="sm-act-title">
        <h3><?= Icon::EditItem->html() ?> Edit Cues</h3>
        <span class="sm-act-desc">Changes the text and times of cues, and splits, merges, inserts, and deletes them.</span>
        <?php if ($ready): ?>
            <?php // Spelling shows the same cues with the changes made here, so a person goes there and back without a save.?>
            <button type="button" class="btn btn--sm" data-action="subtitles.switch-step" data-step="spelling"<?= ($panel['spellingRefusal'] ?? '') === '' ? '' : ' disabled' ?> data-tooltip="<?= ViewEscape::escape(($panel['spellingRefusal'] ?? '') === '' ? 'Shows the image each cue was read from over its text' : $panel['spellingRefusal']) ?>"><?= Icon::SubtitleSpelling->html() ?> Check Spelling</button>
        <?php endif; ?>
    </div>
    <?php include __DIR__ . '/_subtitle-step-video-size.php'; ?>
</div>
<div class="sm-vl-frame">
    <div class="sm-vl sm-vl--edit<?= $panel['focus'] === '' ? ' is-empty' : '' ?>" data-step-layout>
        <?php if ($panel['focus'] === ''): ?>
            <div class="sm-vl-cues"><?= EmptyState::open(small: true, tag: 'p') ?>No subtitle can be edited. Check one on the left.<?= EmptyState::close('p') ?></div>
        <?php else: ?>
            <div class="sm-file-bar" data-step-focus="<?= ViewEscape::escape($panel['focus']) ?>">
                <span class="sm-origin"><?= FileIcon::forFile($panel['name']) ?></span>
                <span class="sm-fname"<?= ValueTitle::attribute($panel['name']) ?>><b><?= ViewEscape::name($panel['videoName']) ?></b> <?= ViewEscape::name($panel['name']) ?></span>
                <?php if ($panel['total'] > 1): ?>
                    <span class="sm-muted sm-file-pos"><?= ViewEscape::escape(CountFormatter::format((int) $panel['position'])) ?> of <?= ViewEscape::escape(CountFormatter::format((int) $panel['total'])) ?></span>
                    <button type="button" class="btn btn--xs btn--icon btn--ghost" aria-label="Previous file" data-action="subtitles.step-focus" data-key="<?= ViewEscape::escape($panel['previous']) ?>"<?= $panel['previous'] === '' ? ' disabled' : '' ?>><i class="fa-solid fa-chevron-up" aria-hidden="true"></i></button>
                    <button type="button" class="btn btn--xs btn--icon btn--ghost" aria-label="Next file" data-action="subtitles.step-focus" data-key="<?= ViewEscape::escape($panel['next']) ?>"<?= $panel['next'] === '' ? ' disabled' : '' ?>><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></button>
                <?php endif; ?>
            </div>
            <?php if ($ready): ?>
                <script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json" data-edit-cues<?= ($panel['oneCueAtATime'] ?? false) ? ' data-one-cue-at-a-time' : '' ?><?= ($panel['cuesHeld'] ?? false) ? ' data-edit-held' : '' ?> data-format="<?= ViewEscape::escape($panel['format'] ?? '') ?>" data-key="<?= ViewEscape::escape($panel['focus']) ?>"><?= ViewEscape::jsonElement($panel['cues']) ?></script>
                <div class="sm-vl-notes" data-edit-warnings aria-live="polite"></div>
                <?php
                // The buttons act on the cues, so they are the step's controls, as those of Basic Sync
                // and Cover are: under a Small video, beside a Large one, and above the cues with no
                // video. What filters a list, such as the kinds of Fix and Clean, stays above it. They
                // come before the cues here, so the Tab key reaches them without passing every row. Each
                // group is as wide as the 320 px column of a Small video, and its heading names it for a
                // screen reader also with the video Hidden, where the heading is not drawn.
                ?>
                <div class="sm-vl-side">
                    <div class="sm-vl-slot">
                        <div class="sm-step-player" data-step-player data-video-id="<?= (int) $panel['videoId'] ?>" data-source="<?= ViewEscape::escape($panel['focus']) ?>" data-player-kind="<?= in_array($panel['format'] ?? '', ['ass', 'ssa'], true) ? 'ass' : 'text' ?>" data-step-keep="player:<?= (int) $panel['videoId'] ?>" data-step-keep-always></div>
                    </div>
                    <div class="sm-vl-controls">
                        <div class="sm-edit-tools" role="toolbar" aria-label="Edit the cues" data-step-keep="tools:<?= ViewEscape::escape($panel['focus']) ?>" data-step-keep-always>
                            <?php
                            // A Mac redoes with Cmd+Shift+Z, as its own apps do, and every other computer with Ctrl+Y. The step
                            // takes both on each computer.
                            $commandKey = CommandKey::current();
                            $redoChord = $commandKey === CommandKey::Cmd ? '+Shift+Z' : '+Y';
                            $redoKey = [$commandKey->aria() . $redoChord, $commandKey->label() . $redoChord]; ?>
                            <div class="sm-edit-group sm-edit-group--file" role="group" aria-label="Undo and download">
                                <button type="button" class="btn btn--xs btn--icon btn--ghost" data-action="subtitles.edit-undo" aria-label="Undo" aria-keyshortcuts="<?= ViewEscape::escape($commandKey->aria()) ?>+Z" data-tooltip="Undo (<?= ViewEscape::escape($commandKey->label()) ?>+Z)" disabled><?= Icon::Undo->html() ?></button>
                                <button type="button" class="btn btn--xs btn--icon btn--ghost" data-action="subtitles.edit-redo" aria-label="Redo" aria-keyshortcuts="<?= ViewEscape::escape($redoKey[0]) ?>" data-tooltip="Redo (<?= ViewEscape::escape($redoKey[1]) ?>)" disabled><i class="fa-solid fa-rotate-right" aria-hidden="true"></i></button>
                                <?php
                                // The file as it was last saved, a file that waits in Staged Files included, under
                                // the name the list shows. Edits that are not saved yet are not in it, which the
                                // editor's tooltip says while there are any.
                                ?>
                                <a class="btn btn--xs" href="/ui/subtitles/source-file?source=<?= ViewEscape::escape(rawurlencode($panel['focus'])) ?>&amp;download=1" download data-edit-download data-tooltip="Downloads <?= ViewEscape::escape($panel['name']) ?> as it was last saved"><?= Icon::Download->html() ?> Download</a>
                            </div>
                            <div class="sm-edit-group" role="group" aria-labelledby="sm-edit-cues-heading">
                                <div class="sm-edit-heading"><div class="modal-form-section modal-form-section--tight" id="sm-edit-cues-heading">Cues</div></div>
                                <button type="button" class="btn btn--xs" data-action="subtitles.edit-insert" data-tooltip="Adds a cue at the video's time, or after the cue you are in when the video is not shown">Insert Cue</button>
                                <button type="button" class="btn btn--xs" data-action="subtitles.edit-delete" data-tooltip="Deletes the checked cues, or the cue you are in when none is checked">Delete</button>
                                <button type="button" class="btn btn--xs" data-action="subtitles.edit-split" data-tooltip="Splits the cue you are in at the cursor in its text">Split at Cursor</button>
                                <button type="button" class="btn btn--xs" data-action="subtitles.edit-merge" data-tooltip="Joins the cue you are in with the cue after it">Merge with Next</button>
                            </div>
                            <div class="sm-edit-group" role="group" aria-labelledby="sm-edit-times-heading">
                                <div class="sm-edit-heading"><div class="modal-form-section modal-form-section--tight" id="sm-edit-times-heading">Times</div></div>
                                <button type="button" class="btn btn--xs" data-action="subtitles.edit-set-in" aria-keyshortcuts="Alt+I" data-tooltip="Select one cue to set its start to the video's time." disabled>Set In</button>
                                <button type="button" class="btn btn--xs" data-action="subtitles.edit-set-out" aria-keyshortcuts="Alt+O" data-tooltip="Select one cue to set its end to the video's time." disabled>Set Out</button>
                                <label class="sm-edit-field">Seconds to Shift <input type="text" class="control control--sm sm-edit-shift" data-edit-shift inputmode="decimal" placeholder="+1.5" aria-label="Seconds to shift the checked cues by"></label>
                                <button type="button" class="btn btn--xs" data-action="subtitles.edit-shift" data-tooltip="Moves the checked cues later, or earlier with a minus sign">Shift Checked Cues</button>
                            </div>
                            <div class="sm-edit-group" role="group" aria-labelledby="sm-edit-find-heading">
                                <div class="sm-edit-heading"><div class="modal-form-section modal-form-section--tight" id="sm-edit-find-heading">Find and Replace</div></div>
                                <input type="search" class="control control--sm sm-edit-find" dir="auto" data-edit-find placeholder="Find" aria-label="Text to find">
                                <input type="text" class="control control--sm sm-edit-find" dir="auto" data-edit-replace placeholder="Replace with" aria-label="Text to put in its place">
                                <button type="button" class="btn btn--xs" data-action="subtitles.edit-find">Find Next</button>
                                <button type="button" class="btn btn--xs" data-action="subtitles.edit-replace">Replace All</button>
                                <label class="sm-edit-check" data-tooltip="Leaves the text alone where it is part of a longer word"><input type="checkbox" data-edit-whole> Whole Words</label>
                            </div>
                            <div class="sm-edit-group" role="group" aria-labelledby="sm-edit-view-heading">
                                <div class="sm-edit-heading"><div class="modal-form-section modal-form-section--tight" id="sm-edit-view-heading">View</div></div>
                                <?php
                                // Hidden until a person shows it, because the first time Tabularr reads the
                                // whole video for it, which the tooltip says.
                                ?>
                                <button type="button" class="btn btn--xs" data-action="subtitles.edit-wave" aria-pressed="false" data-edit-wave-toggle
                                        data-tooltip="Draws the video's sound above the cues, with a box to drag for each cue"><?= Icon::SubtitleWaveform->html() ?> <span data-edit-wave-label>Show Waveform</span></button>
                                <?= ToggleSwitch::html(true, ['data-auto-scroll-toggle' => true, 'data-action-change' => 'subtitles.auto-scroll'], 'Auto Scroll', small: true, label: ['data-tooltip' => 'Scrolls the waveform and the cues to the cue you click, and along with the video while it plays']) ?>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="sm-vl-kinds">
                    <div class="sm-wave" data-edit-wave data-video-id="<?= (int) $panel['videoId'] ?>" data-language="<?= ViewEscape::escape($panel['language'] ?? '') ?>" data-mercure-url="<?= ViewEscape::escape($panel['mercureUrl'] ?? '') ?>" data-step-keep="wave:<?= ViewEscape::escape($panel['focus']) ?>" data-step-keep-always hidden></div>
                    <?php if (HelpTipCallout::of($helpTipCallout ?? null)->shows(HelpTip::SubtitlesEditTimes)): ?>
                        <?= Callout::open(CalloutTone::Guide, Icon::Guide, small: true, extra: 'sm-edit-guide', tip: HelpTip::SubtitlesEditTimes) ?><span>In a cue's start or end, the up and down arrow keys change the part of the time the cursor is on by 1, or by 10 while you hold Shift.</span><?= Callout::close() ?>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="sm-vl-side"></div>
            <?php endif; ?>
            <?php
            // The table and the buttons stay in the page when step 2 is drawn again, as the video does, so
            // what a person types while the server draws it, in a cue or in Find, stays with its cursor.
            ?>
            <div class="sm-step-scroll sm-vl-cues sm-edit-cues" data-edit-table<?= $ready ? ' data-step-keep="cues:' . ViewEscape::escape($panel['focus']) . '" data-step-keep-always' : '' ?>>
                <?php if ($panel['state'] === 'pending'): ?>
                    <?= EmptyState::open(small: true, attributes: ['role' => 'status', 'data-step-pending' => true, 'data-video-id' => (string) (int) $panel['videoId'], 'data-mercure-url' => $panel['mercureUrl'] ?? '']) ?>
                        <?= Spinner::html() ?>
                        <span>The video's subtitles are being read. The cues appear when they are ready.</span>
                        <button type="button" class="btn btn--sm" data-recheck="subtitle-step" data-action="subtitles.step-refresh"><i class="fa-solid fa-rotate" aria-hidden="true"></i> Check Again</button>
                    <?= EmptyState::close() ?>
                <?php elseif (!$ready): ?>
                    <?= EmptyState::open(small: true, error: $panel['reason'] !== '', tag: 'p') ?><?= OptionName::marked($panel['reason'] !== '' ? $panel['reason'] : 'The subtitle could not be read.') ?><?= EmptyState::close('p') ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</div>
