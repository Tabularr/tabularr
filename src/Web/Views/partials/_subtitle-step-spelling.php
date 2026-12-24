<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Config\CommandKey;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\FileIcon;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\Spinner;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The Spelling panel of step 2, a page to read: every cue in the subtitle's own order, each line of its image
 * over the same line of its text.
 *
 * `app/subtitle-step-spelling` draws the cues from the two lists below and asks for the images near the
 * screen. The cues are the Edit panel's, with the changes a person made in either step.
 *
 * @var array{focus: string, videoName: string, name: string, position: int, total: int, previous: string, next: string, state: string, reason: string, videoId: int, format?: string, oneCueAtATime?: bool, mercureUrl?: string, imagesUrl?: string, cuesHeld?: bool, cues: list<array{key: string, start: int, end: int, text: string}>, images: array{state: string, reason: string, track: int, letter: int, cues: list<array<int, mixed>>}} $panel
 * @var string|null $cspNonce
 */
$ready = $panel['state'] === 'ready';
$images = $panel['images'];
$commandKey = CommandKey::current();
$redoChord = $commandKey === CommandKey::Cmd ? '+Shift+Z' : '+Y';
$nonce = ViewEscape::escape(Cast::toString($cspNonce ?? ''));
?>
<div class="sm-act-head sm-act-head--video">
    <div class="sm-act-title">
        <h3><?= Icon::SubtitleSpelling->html() ?> Check Spelling</h3>
        <span class="sm-act-desc">Read each line of text under its image. Click the text to correct it.</span>
        <?php if ($ready): ?>
            <button type="button" class="btn btn--sm" data-action="subtitles.switch-step" data-step="edit" data-tooltip="Changes the times of the same cues, and splits, merges, inserts, and deletes them"><?= Icon::EditItem->html() ?> Edit Cues</button>
        <?php endif; ?>
    </div>
</div>
<?php if ($panel['focus'] === ''): ?>
    <?= EmptyState::open(small: true, tag: 'p') ?>No subtitle can be checked. Check one on the left.<?= EmptyState::close('p') ?>
<?php else: ?>
    <div class="sm-file-bar" data-step-focus="<?= ViewEscape::escape($panel['focus']) ?>">
        <span class="sm-origin"><?= FileIcon::forFile($panel['name']) ?></span>
        <span class="sm-fname"<?= ValueTitle::attribute($panel['name']) ?>><b><?= ViewEscape::name($panel['videoName']) ?></b> <?= ViewEscape::name($panel['name']) ?></span>
        <?php if ($panel['total'] > 1): ?>
            <span class="sm-muted sm-file-pos"><?= ViewEscape::escape(CountFormatter::format((int) $panel['position'])) ?> of <?= ViewEscape::escape(CountFormatter::format((int) $panel['total'])) ?></span>
            <button type="button" class="btn btn--xs btn--icon btn--ghost" aria-label="Previous file" data-action="subtitles.step-focus" data-key="<?= ViewEscape::escape($panel['previous']) ?>"<?= $panel['previous'] === '' ? ' disabled' : '' ?>><i class="fa-solid fa-chevron-up" aria-hidden="true"></i></button>
            <button type="button" class="btn btn--xs btn--icon btn--ghost" aria-label="Next file" data-action="subtitles.step-focus" data-key="<?= ViewEscape::escape($panel['next']) ?>"<?= $panel['next'] === '' ? ' disabled' : '' ?>><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></button>
        <?php endif; ?>
        <?php if ($ready): ?>
            <span class="sm-pair-history" role="group" aria-label="Undo and redo" data-step-keep="history:<?= ViewEscape::escape($panel['focus']) ?>" data-step-keep-always>
                <button type="button" class="btn btn--xs btn--icon btn--ghost" data-action="subtitles.spelling-undo" aria-label="Undo" aria-keyshortcuts="<?= ViewEscape::escape($commandKey->aria()) ?>+Z" data-tooltip="Undo (<?= ViewEscape::escape($commandKey->label()) ?>+Z)" disabled><?= Icon::Undo->html() ?></button>
                <button type="button" class="btn btn--xs btn--icon btn--ghost" data-action="subtitles.spelling-redo" aria-label="Redo" aria-keyshortcuts="<?= ViewEscape::escape($commandKey->aria() . $redoChord) ?>" data-tooltip="Redo (<?= ViewEscape::escape($commandKey->label() . $redoChord) ?>)" disabled><i class="fa-solid fa-rotate-right" aria-hidden="true"></i></button>
            </span>
        <?php endif; ?>
    </div>
    <?php if ($ready): ?>
        <script nonce="<?= $nonce ?>" type="application/json" data-edit-cues<?= ($panel['oneCueAtATime'] ?? false) ? ' data-one-cue-at-a-time' : '' ?><?= ($panel['cuesHeld'] ?? false) ? ' data-edit-held' : '' ?> data-format="<?= ViewEscape::escape($panel['format'] ?? '') ?>" data-key="<?= ViewEscape::escape($panel['focus']) ?>"><?= ViewEscape::jsonElement($panel['cues']) ?></script>
        <script nonce="<?= $nonce ?>" type="application/json" data-spelling-images data-video-id="<?= (int) $panel['videoId'] ?>" data-track="<?= (int) $images['track'] ?>" data-letter="<?= (int) $images['letter'] ?>"><?= ViewEscape::jsonElement($images['cues']) ?></script>
        <?php // Why no image shows, or that they come, in one line. The text is there to read and correct meanwhile.?>
        <?php if ($images['state'] === 'pending'): ?>
            <?= Callout::open(CalloutTone::Info, small: true, attributes: ['role' => 'status', 'data-step-pending' => true, 'data-video-id' => (string) (int) $panel['videoId'], 'data-mercure-url' => $panel['imagesUrl'] ?? ''], extra: 'sm-note') ?>
                <?= Spinner::html() ?> <span>The images are being read out of the video, which can take a few minutes for a large file. They appear here when they are ready.</span>
                <button type="button" class="btn btn--sm" data-recheck="subtitle-step" data-action="subtitles.step-refresh"><i class="fa-solid fa-rotate" aria-hidden="true"></i> Check Again</button>
            <?= Callout::close() ?>
        <?php elseif ($images['state'] === 'none' && $images['reason'] !== ''): ?>
            <?= Callout::html(OptionName::marked($images['reason']), CalloutTone::Info, small: true, attributes: ['data-spelling-no-images' => true], extra: 'sm-note', tag: 'p') ?>
        <?php endif; ?>
        <div class="sm-vl-notes" data-spelling-note aria-live="polite"></div>
    <?php endif; ?>
    <div class="sm-step-scroll sm-pairs" data-spelling-list<?= $ready ? ' data-step-keep="pairs:' . ViewEscape::escape($panel['focus']) . '" data-step-keep-always' : '' ?>>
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
