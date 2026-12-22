<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;
use App\Tasks\User\Subtitles\SubtitleSyncTaskOption;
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

/**
 * The Basic Sync panel of step 2: the preset menu, the file the preview shows with the way to
 * the others, the offset and speed, the optional video, and every cue before and after.
 *
 * Included by partials/subtitle-step.php. `app/subtitle-step-sync` retimes the New Start and
 * New End cells and the video in the browser while a value changes, from each row's source
 * times and the source text, and asks for the panel again once the change ends. The video is
 * `app/subtitle-step-player`'s. See docs/SUBTITLE_MANAGER.md "Front end".
 *
 * @var array<string, mixed> $panel From `SubtitleSyncStep::panel()`.
 * @var string|null $cspNonce
 * @var array{n: int, startMs: int, endMs: int, start: string, end: string, newStart: string, newEnd: string, removed: bool, lines: list<string>, class: string} $row
 * @var string $line One line of a cue's text.
 */

/** @var array{focus: string, external: bool, videoName: string, name: string, position: int, total: int, previous: string, next: string, state: string, reason: string, mercureUrl: string, playerKind: string, videoId: int, offset: int, speed: string, factor: float, speeds: list<array{value: string, label: string}>, hundredths: bool, invalid: string, noChange: bool, summary: string, refusal: string, staysAsItIs: bool, rows: list<array{n: int, startMs: int, endMs: int, start: string, end: string, newStart: string, newEnd: string, removed: bool, lines: list<string>, class: string}>, source: array{kind: string, text: string}|null, after: array{kind: string, text: string}|null, options: array{fields: list<array<string, mixed>>, values: array<string, mixed>, presets: list<array{id: int, name: string, task: string, options: array<string, mixed>, menu: array<string, string>}>, preset: string, changed: bool}, result: array<string, mixed>|null, comparison: array{note: string, waiting: bool, suggest: array{offset_ms: int, speed: string}|null}|null} $panel */
$options = $panel['options'];
$ready = $panel['state'] === 'ready';
$nonce = ViewEscape::escape(Cast::toString($cspNonce ?? ''));
$factorText = rtrim(rtrim(sprintf('%.6f', $panel['factor']), '0'), '.');
$speedCombo = ViewEscape::jsonAttribute([
    'name' => 'sync_speed',
    'options' => $panel['speeds'],
    'value' => $panel['speed'],
    'className' => 'sm-sync-speed-combo',
]);
$long = count($panel['rows']) > LongList::SYNC_ROWS;
$removed = count(array_filter($panel['rows'], static fn(array $row): bool => $row['removed']));
?>
<div class="sm-act-head sm-act-head--video">
    <div class="sm-act-title">
        <h3><i class="fa-solid fa-stopwatch" aria-hidden="true"></i> Basic Sync</h3>
        <span class="sm-act-desc">Moves every cue by an offset and changes the subtitle's speed. The text and styling stay as they are.</span>
        <span class="sm-spacer"></span>
        <?php include __DIR__ . '/_subtitle-step-preset.php'; ?>
    </div>
    <?php include __DIR__ . '/_subtitle-step-video-size.php'; ?>
</div>
<div class="sm-vl-frame" data-sync-panel data-hundredths="<?= $panel['hundredths'] ? '1' : '0' ?>"
     data-sync-rendered="<?= ViewEscape::jsonAttribute([SubtitleSyncTaskOption::OFFSET => $panel['offset'], SubtitleSyncTaskOption::SPEED => $panel['speed'], SubtitleSyncTaskOption::FACTOR => $panel['factor']]) ?>">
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
            <?php if ($ready): ?>
                <span class="sm-muted sm-file-pos" data-sync-count><?= ViewEscape::escape(CountFormatter::withNoun(count($panel['rows']), 'cue', 'cues')) ?><?= $removed > 0 ? ', ' . ViewEscape::escape(CountFormatter::format($removed)) . ' removed' : '' ?></span>
            <?php endif; ?>
            <?php if ($panel['total'] > 1): ?>
                <span class="sm-muted sm-file-pos"><?= ViewEscape::escape(CountFormatter::format($panel['position'])) ?> of <?= ViewEscape::escape(CountFormatter::format($panel['total'])) ?></span>
                <button type="button" class="btn btn--xs btn--icon btn--ghost" data-tooltip="Previous file" aria-label="Previous file" data-action="subtitles.step-focus" data-key="<?= ViewEscape::escape($panel['previous']) ?>"<?= $panel['previous'] === '' ? ' disabled' : '' ?>><i class="fa-solid fa-chevron-up" aria-hidden="true"></i></button>
                <button type="button" class="btn btn--xs btn--icon btn--ghost" data-tooltip="Next file" aria-label="Next file" data-action="subtitles.step-focus" data-key="<?= ViewEscape::escape($panel['next']) ?>"<?= $panel['next'] === '' ? ' disabled' : '' ?>><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></button>
            <?php endif; ?>
        </div>
        <?php if ($ready): ?>
            <?php if ($panel['source'] !== null): ?>
                <script nonce="<?= $nonce ?>" type="application/json" data-sync-source><?= ViewEscape::jsonElement($panel['source']) ?></script>
            <?php endif; ?>
            <?php if ($panel['after'] !== null): ?>
                <script nonce="<?= $nonce ?>" type="application/json" data-sync-after><?= ViewEscape::jsonElement($panel['after']) ?></script>
            <?php endif; ?>
        <?php endif; ?>
        <div class="sm-step-scroll sm-sync-scroll sm-vl-cues" data-list-scroll>
            <?php if ($panel['state'] === 'pending'): ?>
                <?= EmptyState::open(small: true, attributes: ['role' => 'status', 'data-step-pending' => true, 'data-video-id' => (string) $panel['videoId'], 'data-mercure-url' => $panel['mercureUrl']]) ?>
                    <?= Spinner::html() ?>
                    <span>The video's subtitles are being read. The preview appears when they are ready.</span>
                    <button type="button" class="btn btn--sm" data-recheck="subtitle-step" data-action="subtitles.step-refresh"><i class="fa-solid fa-rotate" aria-hidden="true"></i> Check Again</button>
                <?= EmptyState::close() ?>
            <?php elseif (!$ready): ?>
                <?= EmptyState::open(small: true, error: true, tag: 'p') ?><?= OptionName::marked($panel['reason'] !== '' ? $panel['reason'] : 'The subtitle could not be read.') ?><?= EmptyState::close('p') ?>
            <?php elseif ($panel['rows'] === []): ?>
                <?= EmptyState::open(small: true, tag: 'p') ?>The subtitle has no cues.<?= EmptyState::close('p') ?>
            <?php else: ?>
                <table class="data-table data-table--sm data-table--sticky data-table--top data-table--hover sm-sync-cues" data-sync-cues>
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
                        <?php if ($long): ?></tbody><script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="text/plain" data-long-list="<?= (int) LongList::SYNC_ROWS ?>" data-text="<?= ViewEscape::escape('.sm-sync-text') ?>" data-wide="<?= ViewEscape::escape(implode(' ', LongList::widest(array_map(static fn(array $row): array => [(string) $row['n'], $row['start'], $row['end'], $row['removed'] ? 'Removed' : $row['newStart'], $row['newEnd'], ...LongList::longestLine($row['lines'])], $panel['rows'])))) ?>"><?php LongList::begin(); ?><?php endif; ?>
                        <?php foreach ($panel['rows'] as $row): ?>
<tr class="sm-sync-row<?= $row['removed'] ? ' is-removed' : '' ?>" data-start="<?= (int) $row['startMs'] ?>" data-end="<?= (int) $row['endMs'] ?>" data-action="subtitles.sync-seek"<?= $long ? ' data-size="' . ViewEscape::escape(LongList::size($row['lines'])) . '"' : '' ?>><td class="data-table__num"><?= (int) $row['n'] ?></td><td class="data-table__num"><span class="sm-sync-was"><?= ViewEscape::escape($row['start']) ?></span></td><td class="data-table__num"><span class="sm-sync-was"><?= ViewEscape::escape($row['end']) ?></span></td><td class="data-table__num"><span class="sm-sync-new" data-sync-new="start"><?= ViewEscape::escape($row['removed'] ? 'Removed' : $row['newStart']) ?></span></td><td class="data-table__num"><span class="sm-sync-new" data-sync-new="end"><?= ViewEscape::escape($row['removed'] ? '' : $row['newEnd']) ?></span></td><td class="sm-sync-text <?= ViewEscape::escape($row['class']) ?>"><?php foreach ($row['lines'] as $line): ?><span class="sm-sync-line" dir="auto"><?= ViewEscape::escape($line) ?></span><?php endforeach; ?></td></tr><?= $long ? LongList::END : '' ?>
                        <?php endforeach; ?>
                    <?php if ($long): ?><?php LongList::end(); ?></script><?php else: ?></tbody><?php endif; ?>
                </table>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <div class="sm-vl-notes">
        <?php if ($panel['comparison'] !== null): ?>
            <?php $comparisonAttributes = ['role' => 'status', 'data-sync-comparison' => true];
            if ($panel['comparison']['suggest'] !== null) {
                // Callout escapes each attribute, so the JSON goes in as it is.
                $comparisonAttributes['data-sync-suggest'] = Json::encodeValue($panel['comparison']['suggest']) ?? '';
            }
            if ($panel['comparison']['waiting']) {
                $comparisonAttributes += ['data-step-pending' => true, 'data-video-id' => (string) $panel['videoId'], 'data-mercure-url' => $panel['mercureUrl']];
            } ?>
            <?= Callout::html(OptionName::marked($panel['comparison']['note']), CalloutTone::Info, small: true, attributes: $comparisonAttributes, extra: 'sm-note', tag: 'p', bodyTag: '') ?>
        <?php endif; ?>
        <?php if ($panel['invalid'] !== ''): ?>
            <?= Callout::html(ViewEscape::escape($panel['invalid']) . ' Nothing is synced until this is corrected.', CalloutTone::Warning, small: true, attributes: ['role' => 'status'], extra: 'sm-note', tag: 'p', bodyTag: '') ?>
        <?php elseif ($panel['refusal'] !== ''): ?>
            <?= Callout::html(ViewEscape::escape($panel['refusal']) . ($panel['staysAsItIs'] ? ' This track stays as it is.' : ' The task refuses this file.'), CalloutTone::Danger, small: true, attributes: ['role' => 'status'], extra: 'sm-note', tag: 'p', bodyTag: '') ?>
        <?php endif; ?>
    </div>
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
            <?php // The controls outlive a redraw that brings the values they hold, and a preset replaces them.?>
            <div class="sm-sync-controls" role="group" aria-label="Sync" data-sync-controls data-step-keep-always
                 data-step-keep="<?= ViewEscape::escape('sync-controls:' . $panel['offset'] . ':' . $panel['speed'] . ':' . $factorText) ?>">
                <div class="sm-sync-setting">
                    <span class="sm-sync-label" id="sm-sync-offset-label">Subtitle Time Offset</span>
                    <span class="sm-sync-offset">
                        <button type="button" class="btn btn--xs btn--icon btn--ghost" aria-label="Earlier by one step" data-tooltip="Earlier by one step" data-action="subtitles.sync-nudge" data-direction="-1"><i class="fa-solid fa-minus" aria-hidden="true"></i></button>
                        <input type="number" class="control control--sm sm-sync-number" step="1"
                               min="<?= -SubtitleSyncChange::MAX_OFFSET_MS ?>" max="<?= SubtitleSyncChange::MAX_OFFSET_MS ?>"
                               value="<?= (int) $panel['offset'] ?>" aria-labelledby="sm-sync-offset-label" data-sync-field="<?= ViewEscape::escape(SubtitleSyncTaskOption::OFFSET) ?>"
                               data-action-input="subtitles.sync-live" data-action-change="subtitles.sync-commit">
                        <span class="sm-muted">ms</span>
                        <button type="button" class="btn btn--xs btn--icon btn--ghost" aria-label="Later by one step" data-tooltip="Later by one step" data-action="subtitles.sync-nudge" data-direction="1"><?= Icon::SyncOffsetLater->html() ?></button>
                    </span>
                    <span class="segmented-control segmented-control--sm" role="group" aria-label="Step size">
                        <?php foreach (['10' => '10 ms', '100' => '100 ms', '1000' => '1 s'] as $stepMs => $stepLabel): ?>
                            <button type="button" class="segmented-control__item" aria-pressed="false" data-action="subtitles.sync-step" data-step="<?= ViewEscape::escape((string) $stepMs) ?>"><?= ViewEscape::escape($stepLabel) ?></button>
                        <?php endforeach; ?>
                    </span>
                    <span class="sm-sync-readout" aria-live="polite" data-sync-readout><?= OptionName::marked($panel['summary']) ?></span>
                </div>
                <div class="sm-sync-setting">
                    <span class="sm-sync-label">Subtitle Speed Change</span>
                    <div class="sm-sync-speed" aria-label="Subtitle Speed Change" data-combo="<?= $speedCombo ?>" data-action-change="subtitles.sync-speed"></div>
                    <label class="sm-sync-factor"<?= $panel['speed'] === SubtitleSpeed::Custom->value ? '' : ' hidden' ?> data-sync-factor>
                        <span>Custom Speed Factor</span>
                        <input type="number" class="control control--sm sm-sync-number" step="0.0001"
                               min="<?= ViewEscape::escape((string) SubtitleSyncChange::MIN_FACTOR) ?>" max="<?= ViewEscape::escape((string) SubtitleSyncChange::MAX_FACTOR) ?>"
                               value="<?= ViewEscape::escape($factorText) ?>" data-sync-field="<?= ViewEscape::escape(SubtitleSyncTaskOption::FACTOR) ?>"
                               data-action-input="subtitles.sync-live" data-action-change="subtitles.sync-commit">
                    </label>
                </div>
            </div>
        </div>
    </div>
    </div>
</div>
