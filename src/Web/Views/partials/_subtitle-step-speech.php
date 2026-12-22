<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\FileIcon;
use App\Web\Presenters\LongList;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\Spinner;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\SubtitleManager\SubtitleAction;

/**
 * The Sync to Audio panel of step 2: what the check of the subtitle against the audio of its
 * video found, the speech strip, the parts, every cue with the times Sync writes, the video with
 * a switch between the subtitle before and after the sync, and the audio track the check listens to.
 *
 * Included by partials/subtitle-step.php. While the check waits, the panel subscribes to the
 * video's speech topic and draws itself again when Read Audio for Subtitle Checks publishes the
 * check's end. It says that the check waits for its turn, because the read may wait for other
 * videos or a library scan, and carries the sentence the page shows in its place once the read's
 * first progress arrives. A check that found no change says why in one sentence, lists the figures behind
 * it, and offers Basic Sync and another audio track of the video. `app/subtitle-step-speech`
 * switches the video between the two texts and plays a part from its Check button. See
 * docs/SUBTITLE_MANAGER.md.
 *
 * @var array<string, mixed> $panel From `SubtitleSpeechSyncStep::panel()`.
 * @var string|null $cspNonce
 */

/** @var array{focus: string, external: bool, videoName: string, name: string, position: int, total: int, previous: string, next: string, state: string, reason: string, mercureUrl: string, playerKind: string, videoId: int, kind: string, found: string, refusal: string, facts: list<array{label: string, value: string, tooltip?: string}>, coversOnlyPart: string, takenOut: string, strip: array{lengthMs: int, speech: list<array{int, int}>|null, now: list<array{int, int}>, after: list<array{int, int}>, joins: list<int>}|null, parts: list<array{number: int, lines: string, at: string, moves: string, speed: string, sure: string, sureReason: string, seekMs: int}>, keepEvery?: bool, rows: list<array{keep?: string, n: int, startMs: int, endMs: int, start: string, end: string, newStartMs: int|null, newEndMs: int|null, newStart: string, newEnd: string, removed: bool, join: bool, lines: list<string>, class: string}>, source: array{kind: string, text: string}|null, after: array{kind: string, text: string}|null, audioTracks: list<array{value: string, label: string}>, audioTrack: string, otherTrack: array{value: string, label: string}|null, speeds: string, speedOptions: list<array{value: string, label: string}>, speedChoice: string, options: array<string, mixed>, result: array<string, mixed>|null, audioStream?: int|null} $panel */
$ready = $panel['state'] === 'ready';
$nonce = ViewEscape::escape(Cast::toString($cspNonce ?? ''));
$removed = count(array_filter($panel['rows'], static fn(array $row): bool => $row['removed']));
$trackCombo = ViewEscape::jsonAttribute([
    'name' => 'speech_audio_track',
    'options' => $panel['audioTracks'],
    'value' => $panel['audioTrack'],
    'className' => 'sm-speech-track-combo',
]);
$speedCombo = ViewEscape::jsonAttribute([
    'name' => 'speech_speeds',
    'options' => $panel['speedOptions'],
    'value' => $panel['speedChoice'],
    'className' => 'sm-speech-track-combo',
]);
$strip = $panel['strip'];
?>
<div class="sm-act-head sm-act-head--video">
    <div class="sm-act-title">
        <h3><?= Icon::SubtitleSpeech->html() ?> Sync to Audio</h3>
        <span class="sm-act-desc">Lines the cues up with the audio of the video. The text and styling stay as they are.</span>
        <span class="sm-spacer"></span>
    </div>
    <?php include __DIR__ . '/_subtitle-step-video-size.php'; ?>
</div>
<div class="sm-vl-frame" data-speech-panel data-has-after="<?= $panel['after'] === null ? '0' : '1' ?>"<?= ($panel['audioStream'] ?? null) === null ? '' : ' data-audio-index="' . (int) $panel['audioStream'] . '"' ?>>
    <div class="sm-vl<?= $panel['focus'] === '' ? ' is-empty' : '' ?>" data-step-layout>
    <?php if ($panel['focus'] === ''): ?>
        <div class="sm-step-scroll sm-vl-cues">
            <?= EmptyState::open(small: true, tag: 'p') ?>No subtitle can be synced. Check one on the left.<?= EmptyState::close('p') ?>
        </div>
    <?php else: ?>
        <div class="sm-file-bar" data-step-focus="<?= ViewEscape::escape($panel['focus']) ?>">
            <span class="sm-origin<?= $panel['external'] ? '' : ' sm-origin--embedded' ?>"><?= $panel['external'] ? FileIcon::forFile($panel['name']) : Icon::SubtitleEmbedded->html() ?></span>
            <span class="sm-fname"<?= ValueTitle::attribute($panel['name']) ?>><b><?= ViewEscape::name($panel['videoName']) ?></b> <?= ViewEscape::name($panel['name']) ?></span>
            <span class="sm-spacer"></span>
            <?php if ($ready && $panel['rows'] !== []): ?>
                <span class="sm-muted sm-file-pos"><?= ViewEscape::escape(CountFormatter::withNoun(count($panel['rows']), 'cue', 'cues')) ?><?= $removed > 0 ? ', ' . ViewEscape::escape(CountFormatter::format($removed)) . ' taken out' : '' ?></span>
            <?php endif; ?>
            <?php if ($panel['total'] > 1): ?>
                <span class="sm-muted sm-file-pos"><?= ViewEscape::escape(CountFormatter::format($panel['position'])) ?> of <?= ViewEscape::escape(CountFormatter::format($panel['total'])) ?></span>
                <button type="button" class="btn btn--xs btn--icon btn--ghost" data-tooltip="Previous file" aria-label="Previous file" data-action="subtitles.step-focus" data-key="<?= ViewEscape::escape($panel['previous']) ?>"<?= $panel['previous'] === '' ? ' disabled' : '' ?>><i class="fa-solid fa-chevron-up" aria-hidden="true"></i></button>
                <button type="button" class="btn btn--xs btn--icon btn--ghost" data-tooltip="Next file" aria-label="Next file" data-action="subtitles.step-focus" data-key="<?= ViewEscape::escape($panel['next']) ?>"<?= $panel['next'] === '' ? ' disabled' : '' ?>><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></button>
            <?php endif; ?>
        </div>
        <?php if ($ready && $panel['source'] !== null): ?>
            <script nonce="<?= $nonce ?>" type="application/json" data-speech-source><?= ViewEscape::jsonElement($panel['source']) ?></script>
        <?php endif; ?>
        <?php if ($ready && $panel['after'] !== null): ?>
            <script nonce="<?= $nonce ?>" type="application/json" data-speech-after><?= ViewEscape::jsonElement($panel['after']) ?></script>
        <?php endif; ?>
        <div class="sm-step-scroll sm-sync-scroll sm-vl-cues" data-list-scroll>
            <?php if ($panel['state'] === 'waiting'): ?>
                <?= EmptyState::open(small: true, attributes: ['role' => 'status', 'data-step-pending' => true, 'data-pending-event' => 'SPEECH_CHECKED', 'data-video-id' => (string) $panel['videoId'], 'data-mercure-url' => $panel['mercureUrl']]) ?>
                    <?= Spinner::html() ?>
                    <span><span data-speech-wait-text data-speech-reading-text="Tabularr is reading the audio of the video, which can take a few minutes for a long video.">The check waits for its turn, because Tabularr reads the audio of one video at a time, never during a library scan, and only while there is enough memory for it.</span> <span class="sm-speech-read-progress" data-speech-read-progress></span></span>
                    <button type="button" class="btn btn--sm" data-recheck="subtitle-step" data-action="subtitles.step-refresh"><i class="fa-solid fa-rotate" aria-hidden="true"></i> Check Again</button>
                <?= EmptyState::close() ?>
            <?php elseif ($panel['state'] === 'pending'): ?>
                <?= EmptyState::open(small: true, attributes: ['role' => 'status', 'data-step-pending' => true, 'data-video-id' => (string) $panel['videoId'], 'data-mercure-url' => $panel['mercureUrl']]) ?>
                    <?= Spinner::html() ?>
                    <span>The video's subtitles are being read. The preview appears when they are ready.</span>
                    <button type="button" class="btn btn--sm" data-recheck="subtitle-step" data-action="subtitles.step-refresh"><i class="fa-solid fa-rotate" aria-hidden="true"></i> Check Again</button>
                <?= EmptyState::close() ?>
            <?php elseif (!$ready): ?>
                <?= EmptyState::open(small: true, error: true, tag: 'p') ?><?= OptionName::marked($panel['reason'] !== '' ? $panel['reason'] : 'The subtitle could not be read.') ?><?= EmptyState::close('p') ?>
            <?php else: ?>
                <div class="sm-speech-summary">
                <?php if ($panel['refusal'] !== ''): ?>
                    <div class="sm-speech-refusal" role="status">
                        <?= Callout::html(ViewEscape::escape('Not synced, because ' . lcfirst(rtrim($panel['refusal'], '.')) . '.'), CalloutTone::Danger, small: true, extra: 'sm-speech-callout', tag: 'p', bodyTag: '') ?>
                        <div class="sm-speech-actions">
                            <button type="button" class="btn btn--sm" data-action="subtitles.open-step" data-step="<?= ViewEscape::escape(SubtitleAction::Sync->value) ?>" data-tooltip="Move the cues by hand"><?= Icon::SubtitleBasicSync->html() ?> Basic Sync</button>
                            <button type="button" class="btn btn--sm" data-action="subtitles.speech-ask-bazarr" hidden data-tooltip="Ask Bazarr to sync this subtitle with the sound of its video"><?= Icon::SubtitleAskSync->html() ?> Ask Bazarr to Sync</button>
                            <?php if ($panel['otherTrack'] !== null): ?>
                                <button type="button" class="btn btn--sm" data-action="subtitles.speech-track" data-track="<?= ViewEscape::escape($panel['otherTrack']['value']) ?>"><?= Icon::SubtitleSpeech->html() ?> <?= ViewEscape::escape($panel['otherTrack']['label']) ?></button>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php elseif ($panel['found'] !== ''): ?>
                    <?= Callout::html(ViewEscape::escape($panel['found']), $panel['kind'] === 'in_sync' ? CalloutTone::Success : CalloutTone::Info, small: true, attributes: ['role' => 'status'], extra: 'sm-speech-callout sm-speech-found', tag: 'p', bodyTag: '') ?>
                <?php endif; ?>
                <?php if ($panel['coversOnlyPart'] !== ''): ?>
                    <?= Callout::html(ViewEscape::escape($panel['coversOnlyPart']), CalloutTone::Warning, small: true, extra: 'sm-speech-callout', tag: 'p', bodyTag: '') ?>
                <?php endif; ?>
                <?php if ($panel['takenOut'] !== ''): ?>
                    <p class="sm-speech-taken-out" data-tooltip="The video lacks the scene of these lines, so they have no speech to line up with"><?= Icon::SubtitleCueDropped->html() ?> <span><?= ViewEscape::escape($panel['takenOut']) ?></span></p>
                <?php endif; ?>
                <?php if ($panel['facts'] !== []): ?>
                    <dl class="sm-speech-facts">
                        <?php foreach ($panel['facts'] as $fact): ?>
                            <div><dt><?= ViewEscape::escape($fact['label']) ?></dt><dd<?= isset($fact['tooltip']) ? ' data-tooltip="' . ViewEscape::escape($fact['tooltip']) . '" tabindex="0"' : '' ?>><?= ViewEscape::escape($fact['value']) ?></dd></div>
                        <?php endforeach; ?>
                    </dl>
                <?php endif; ?>
                </div>
                <?php if ($strip !== null): ?>
                    <figure class="sm-speech-strip" data-speech-strip data-list-head data-length-ms="<?= (int) $strip['lengthMs'] ?>" aria-label="Where people speak, where the lines are before the sync, and where they are after the sync. Click a point to play the video there and show its line.">
                        <?php foreach (['speech' => ['Speech', 'sm-speech-span sm-speech-span--speech'], 'now' => ['Before the Sync', 'sm-speech-span sm-speech-span--now'], 'after' => ['After the Sync', 'sm-speech-span sm-speech-span--after']] as $key => [$label, $spanClass]): ?>
                            <?php if ($key === 'after' && $panel['after'] === null || $strip[$key] === null) {
                                continue;
                            } ?>
                            <div class="sm-speech-lane">
                                <span class="sm-speech-lane-name" id="sm-speech-lane-<?= ViewEscape::escape($key) ?>"><?= ViewEscape::escape($label) ?></span>
                                <svg class="sm-speech-lane-svg" viewBox="0 0 1000 10" preserveAspectRatio="none" role="slider" tabindex="0" data-lane="<?= ViewEscape::escape($key) ?>"
                                     aria-labelledby="sm-speech-lane-<?= ViewEscape::escape($key) ?>" aria-valuemin="0" aria-valuemax="<?= intdiv($strip['lengthMs'], 1000) ?>" aria-valuenow="0" aria-valuetext="00:00:00">
                                    <?php foreach ($strip[$key] as [$spanStart, $spanEnd]): ?>
                                        <rect class="<?= ViewEscape::escape($spanClass) ?>" x="<?= round($spanStart / $strip['lengthMs'] * 1000, 2) ?>" width="<?= max(0.8, round(($spanEnd - $spanStart) / $strip['lengthMs'] * 1000, 2)) ?>" height="10"></rect>
                                    <?php endforeach; ?>
                                    <?php if ($key === 'after'): ?>
                                        <?php foreach ($strip['joins'] as $join): ?>
                                            <rect class="sm-speech-join" x="<?= round($join / $strip['lengthMs'] * 1000, 2) ?>" width="2" height="10"></rect>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </svg>
                            </div>
                        <?php endforeach; ?>
                        <span class="sm-speech-cursor" data-speech-cursor hidden><span class="sm-speech-cursor-time"></span></span>
                    </figure>
                <?php endif; ?>
                <?php if ($panel['parts'] !== []): ?>
                <div class="sm-speech-summary sm-speech-summary--parts">
                    <table class="data-table data-table--sm sm-speech-parts">
                        <thead>
                            <tr>
                                <th scope="col" class="data-table__num">Part</th>
                                <th scope="col">Lines</th>
                                <th scope="col">In the Video</th>
                                <th scope="col">Moves</th>
                                <th scope="col">Speed</th>
                                <th scope="col"><span data-tooltip="How sure the check is that each part's lines belong where the sync puts them">How Sure</span></th>
                                <th scope="col"><span class="sr-only">Check</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($panel['parts'] as $part): ?>
                                <tr>
                                    <td class="data-table__num"><?= (int) $part['number'] ?></td>
                                    <td><?= ViewEscape::escape($part['lines']) ?></td>
                                    <td><?= ViewEscape::escape($part['at']) ?></td>
                                    <td><?= ViewEscape::escape($part['moves']) ?></td>
                                    <td><?= ViewEscape::escape($part['speed']) ?></td>
                                    <td><span data-tooltip="<?= ViewEscape::escape($part['sureReason']) ?>" tabindex="0"><?= ViewEscape::escape($part['sure']) ?></span></td>
                                    <td><button type="button" class="btn btn--xs" data-action="subtitles.speech-seek" data-seek-ms="<?= (int) $part['seekMs'] ?>" data-view="after"
                                                data-tooltip="Play the video after the sync from 5 seconds before this part's first line"><?= Icon::SubtitleReview->html() ?> Check</button></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
                <?php if ($panel['rows'] === []): ?>
                    <?= EmptyState::open(small: true, tag: 'p') ?>The subtitle has no cues.<?= EmptyState::close('p') ?>
                <?php else: ?>
                    <?php
                    // An answer that moves no line, as a refused one, writes its new times as unchanged.
                    $long = count($panel['rows']) > LongList::SYNC_ROWS;
                    $movesNothing = array_filter($panel['rows'], static fn(array $row): bool => $row['removed'] || $row['newStartMs'] !== $row['startMs'] || $row['newEndMs'] !== $row['endMs']) === [];
                    ?>
                    <table class="data-table data-table--sm data-table--sticky data-table--top data-table--hover sm-sync-cues sm-speech-cues<?= $movesNothing ? ' is-unchanged' : '' ?>" data-speech-cues>
                        <thead data-list-head>
                            <tr>
                                <th scope="col" class="data-table__num">#</th>
                                <th scope="col" class="data-table__num">Start</th>
                                <th scope="col" class="data-table__num">End</th>
                                <th scope="col" class="data-table__num">New Start</th>
                                <th scope="col" class="data-table__num">New End</th>
                                <th scope="col">Text</th>
                            </tr>
                        </thead>
                        <tbody<?= $long ? ' data-long-body' : '' ?>>
                            <?php if ($long): ?></tbody><script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="text/plain" data-long-list="<?= (int) LongList::SYNC_ROWS ?>" data-text="<?= ViewEscape::escape('.sm-sync-text') ?>" data-wide="<?= ViewEscape::escape(implode(' ', LongList::widest(array_map(static fn(array $row): array => [(string) $row['n'], $row['start'], $row['end'], $row['removed'] ? 'Taken out' : $row['newStart'], in_array($row['keep'] ?? '', ['can_keep', 'can_place', 'can_hold'], true) ? 'Keep, a button' : $row['newEnd'], ...LongList::longestLine($row['lines'])], $panel['rows'])))) ?>"><?php LongList::begin(); ?><?php endif; ?>
                            <?php foreach ($panel['rows'] as $row): ?>
<?php
// A kept line is marked at its number. A line of a scene the video lacks is marked as placed, and
// its Take Out sends Remove while Keep Every Line keeps it, or clears the Keep a person chose.
$keep = $row['keep'] ?? '';
$keptLine = $keep === 'kept' || $keep === 'every';
$placedLine = $keep === 'placed';
$noPlace = 'The video lacks the scene of this line, so it has no place between the lines around it.';
$keepChoice = !empty($panel['keepEvery']) ? '' : 'keep';
$takeOutChoice = !empty($panel['keepEvery']) ? 'remove' : '';
$takeOutTooltip = $placedLine ? 'Takes this line out, because the video lacks its scene.' : 'Takes this line out again, as the check would.';
$keepTooltip = match ($keep) {
    'can_place' => 'Keeps this line after the line before it, though the video lacks its scene.',
    'can_hold' => 'Keeps this line at the start of the video, before the first line the sync keeps in place, because the sync would move it before the video starts.',
    default => 'Keeps this line and moves it with the lines around it.',
};
$rowTooltip = match (true) {
    $placedLine => $noPlace . ' It is kept after the line before it, where it shows over the lines around it.',
    $keep === 'every' => 'Keep Every Line keeps this line, which the check would take out.',
    $row['join'] && !$keptLine => 'This cue sits at a join between two parts.',
    default => '',
};
?>
<tr class="sm-sync-row<?= $row['removed'] ? ' is-removed' : '' ?><?= $row['join'] ? ' is-join' : '' ?><?= $keptLine ? ' is-kept' : '' ?><?= $placedLine ? ' is-placed' : '' ?>" data-action="subtitles.speech-seek" data-now-ms="<?= (int) $row['startMs'] ?>" data-after-ms="<?= (int) ($row['newStartMs'] ?? $row['startMs']) ?>"<?= $rowTooltip !== '' ? ' data-tooltip="' . ViewEscape::escape($rowTooltip) . '"' : '' ?><?= $long ? ' data-size="' . ViewEscape::escape(LongList::size($row['lines'])) . '"' : '' ?>><td class="data-table__num"><?= (int) $row['n'] ?></td><td class="data-table__num"><span class="sm-sync-was"><?= ViewEscape::escape($row['start']) ?></span></td><td class="data-table__num"><span class="sm-sync-was"><?= ViewEscape::escape($row['end']) ?></span></td><td class="data-table__num"><span class="sm-sync-new"<?= $keep === 'can_place' ? ' data-tooltip="' . ViewEscape::escape($noPlace) . '"' : '' ?>><?= ViewEscape::escape($row['removed'] ? 'Taken out' : $row['newStart']) ?></span></td><td class="data-table__num"><?php if ($keep === 'can_keep' || $keep === 'can_place' || $keep === 'can_hold'): ?><button type="button" class="btn btn--xs sm-speech-keep" data-action="subtitles.speech-keep" data-line="<?= (int) $row['n'] ?>" data-choice="<?= $keepChoice ?>" data-tooltip="<?= ViewEscape::escape($keepTooltip) ?>">Keep</button><?php else: ?><span class="sm-sync-new"><?= ViewEscape::escape($row['removed'] ? '' : $row['newEnd']) ?></span><?php endif; ?></td><td class="sm-sync-text <?= ViewEscape::escape($row['class']) ?>"><?php if ($keep === 'kept' || $placedLine): ?><span class="sm-sync-take-out"><button type="button" class="btn btn--xs sm-speech-keep" data-action="subtitles.speech-keep" data-line="<?= (int) $row['n'] ?>" data-choice="<?= $placedLine ? $takeOutChoice : '' ?>" data-tooltip="<?= ViewEscape::escape($takeOutTooltip) ?>">Take Out</button></span><?php endif; ?><?php foreach ($row['lines'] as $line): ?><span class="sm-sync-line" dir="auto"><?= ViewEscape::escape($line) ?></span><?php endforeach; ?></td></tr><?= $long ? LongList::END : '' ?>
                            <?php endforeach; ?>
                        <?php if ($long): ?><?php LongList::end(); ?></script><?php else: ?></tbody><?php endif; ?>
                    </table>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <div class="sm-vl-notes"></div>
    <div class="sm-vl-side">
        <?php if ($panel['focus'] !== ''): ?>
            <div class="sm-vl-slot">
                <?php if ($ready): ?>
                    <div class="sm-step-player" data-step-player data-video-id="<?= (int) $panel['videoId'] ?>" data-source="<?= ViewEscape::escape($panel['focus']) ?>"
                         data-player-kind="<?= ViewEscape::escape($panel['playerKind']) ?>" data-step-keep="player:<?= (int) $panel['videoId'] ?>" data-step-keep-always hidden></div>
                <?php else: ?>
                    <div class="sm-step-screen"></div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <div class="sm-vl-controls">
            <div class="sm-sync-controls" role="group" aria-label="Sync to Audio">
                <?php if ($ready && $panel['after'] !== null): ?>
                    <div class="sm-sync-setting sm-vl-video-only">
                        <span class="sm-sync-label" id="sm-speech-view-label">The Video Shows</span>
                        <span class="segmented-control segmented-control--sm" role="group" aria-labelledby="sm-speech-view-label">
                            <button type="button" class="segmented-control__item" aria-pressed="false" data-action="subtitles.speech-view" data-view="now">Before the Sync</button>
                            <button type="button" class="segmented-control__item is-active" aria-pressed="true" data-action="subtitles.speech-view" data-view="after">After the Sync</button>
                        </span>
                    </div>
                <?php endif; ?>
                <div class="sm-sync-setting">
                    <span class="sm-sync-label">Audio Track</span>
                    <div class="sm-speech-track" aria-label="Audio Track" data-combo="<?= $trackCombo ?>" data-action-change="subtitles.speech-track"></div>
                </div>
                <div class="sm-sync-setting">
                    <span class="sm-sync-label">Speeds to Try</span>
                    <div class="sm-speech-track" aria-label="Speeds to Try" data-combo="<?= $speedCombo ?>" data-action-change="subtitles.speech-speeds"></div>
                </div>
                <?php if ($ready && $panel['after'] !== null): ?>
                    <label class="sm-sync-setting sm-speech-keep-every" data-tooltip="Keeps every line the check would take out. A line whose scene the video lacks is marked.">
                        <span class="sm-sync-label">Keep Every Line</span>
                        <input type="checkbox" data-action-change="subtitles.speech-keep-every"<?= !empty($panel['keepEvery']) ? ' checked' : '' ?>>
                    </label>
                <?php endif; ?>
                <?php if ($panel['speeds'] !== ''): ?>
                    <div class="sm-sync-setting">
                        <span class="sm-sync-label">Speeds Tried</span>
                        <span class="sm-muted"><?= ViewEscape::escape($panel['speeds']) ?></span>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    </div>
</div>
