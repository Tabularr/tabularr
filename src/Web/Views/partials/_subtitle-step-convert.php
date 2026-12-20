<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Tasks\User\Subtitles\ConvertSubtitles;
use App\Web\Config\Icon;
use App\Web\Presenters\Diff\CueDiff;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\FileIcon;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\Spinner;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The Convert panel of step 2: the preset menu, the file the preview shows with the way to
 * the others, a sample cue drawn as the Apply writes it, what the target format keeps and
 * drops, the kinds, the optional video and the diff, and the options on the right with the
 * target format first.
 *
 * Included by partials/subtitle-step.php. The options are drawn by `app/subtitle-step-options`
 * from the schema block, the target and the Before and After switch by
 * `app/subtitle-step-convert`, the diff by the shared `_cue-diff.php` and `app/diff-view`, and
 * the video by `app/subtitle-step-player`. See docs/SUBTITLE_MANAGER.md "Front end".
 *
 * @var array<string, mixed> $panel From `SubtitleConvertPanelPresenter::present()`.
 * @var string|null $cspNonce
 * @var array{lines: list<string>, italic: bool, top: bool} $cue One side of the sample.
 * @var string $side Which side of the sample.
 * @var int $lineNumber
 * @var string $line One line of a sample cue.
 */

/** @var array{focus: string, external: bool, videoName: string, name: string, position: int, total: int, previous: string, next: string, state: string, reason: string, mercureUrl: string, playerKind: string, target: string, targetLabel: string, summary: string, cleanNote: string, sample: array{before: array{lines: list<string>, italic: bool, top: bool}, after: array{lines: list<string>, italic: bool, top: bool}, style: array{font: string, size: int, color: string, outline: float, shadow: float, margin: int}|null}|null, after: array{kind: string, text: string}|null, diff: CueDiff|null, options: array{fields: list<array<string, mixed>>, values: array<string, mixed>, presets: list<array{id: int, name: string, task: string, options: array<string, mixed>, menu: array<string, string>}>, preset: string, changed: bool}, videoId: int, result: array<string, mixed>|null} $panel */
$options = $panel['options'];
$diff = $panel['diff'];
$diffView = ['scope' => 'subtitle-step', 'key' => $panel['focus']];
$diffKinds = ['scope' => 'subtitle-step', 'showEmpty' => false, 'also' => 'with changes that still apply'];
$defaultTarget = ConvertSubtitles::DEFAULT_TARGET_FORMAT;
$sample = $panel['sample'];
$style = $sample['style'] ?? null;
$styleAttr = $style === null ? '' : sprintf(
    '--cv-font: %s; --cv-size: %d; --cv-color: %s; --cv-outline: %s; --cv-shadow: %s; --cv-margin: %d;',
    '"' . $style['font'] . '"',
    $style['size'],
    $style['color'],
    (string) $style['outline'],
    (string) $style['shadow'],
    $style['margin'],
);
?>
<div class="sm-act-head sm-act-head--video">
    <div class="sm-act-title">
        <h3><?= Icon::SubtitleConvert->html() ?> Convert Subtitle Files</h3>
        <span class="sm-act-desc">Changes the format of each subtitle. Embedded tracks become SRT and keep their place in the video.</span>
        <span class="sm-spacer"></span>
        <?php include __DIR__ . '/_subtitle-step-preset.php'; ?>
        <button type="button" class="btn btn--xs btn--ghost" data-action="subtitles.diff-options" aria-expanded="false" aria-controls="sm-convert-options"><?= Icon::Options->html() ?> Convert Options<?php if ($options['changed']): ?> <?= StateDot::html(StateDotTone::Accent, 'Changed from the defaults') ?><?php endif; ?></button>
    </div>
    <?php include __DIR__ . '/_subtitle-step-video-size.php'; ?>
</div>
<div class="sm-vl-frame" data-convert-panel>
    <div class="sm-vl<?= $panel['focus'] === '' ? ' is-empty' : '' ?>" data-step-layout>
        <?php if ($panel['focus'] === ''): ?>
            <div class="sm-step-scroll sm-vl-cues">
                <?= EmptyState::open(small: true, tag: 'p') ?>No subtitle can be converted to <?= ViewEscape::escape($panel['targetLabel']) ?>. Check one on the left, or change the output subtitle format.<?= EmptyState::close('p') ?>
            </div>
        <?php else: ?>
            <div class="sm-file-bar" data-step-focus="<?= ViewEscape::escape($panel['focus']) ?>">
                <span class="sm-origin<?= $panel['external'] ? '' : ' sm-origin--embedded' ?>"><?= $panel['external'] ? FileIcon::forFile($panel['name']) : Icon::SubtitleEmbedded->html() ?></span>
                <span class="sm-fname"<?= ValueTitle::attribute($panel['name']) ?>><b><?= ViewEscape::name($panel['videoName']) ?></b> <?= ViewEscape::name($panel['name']) ?></span>
                <span class="sm-spacer"></span>
                <?php if ($panel['total'] > 1): ?>
                    <span class="sm-muted sm-file-pos"><?= ViewEscape::escape(CountFormatter::format((int) $panel['position'])) ?> of <?= ViewEscape::escape(CountFormatter::format((int) $panel['total'])) ?></span>
                    <button type="button" class="btn btn--xs btn--icon btn--ghost" data-tooltip="Previous file" aria-label="Previous file" data-action="subtitles.step-focus" data-key="<?= ViewEscape::escape($panel['previous']) ?>"<?= $panel['previous'] === '' ? ' disabled' : '' ?>><i class="fa-solid fa-chevron-up" aria-hidden="true"></i></button>
                    <button type="button" class="btn btn--xs btn--icon btn--ghost" data-tooltip="Next file" aria-label="Next file" data-action="subtitles.step-focus" data-key="<?= ViewEscape::escape($panel['next']) ?>"<?= $panel['next'] === '' ? ' disabled' : '' ?>><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></button>
                <?php endif; ?>
                <?= ToggleSwitch::html(true, ['data-diff-view' => 'changesOnly', 'data-diff-scope' => 'subtitle-step', 'data-action-change' => 'diff-view.view'], 'Changes only', small: true) ?>
            </div>
            <?php if ($diff !== null): ?>
                <div class="sm-vl-kinds"><?php include __DIR__ . '/_diff-kinds.php'; ?></div>
                <?php if ($panel['after'] !== null): ?>
                    <script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json" data-step-after-text><?= ViewEscape::jsonElement($panel['after']) ?></script>
                <?php endif; ?>
            <?php endif; ?>
            <div class="sm-step-scroll sm-diff-scroll sm-vl-cues" data-list-scroll>
                <?php if ($panel['state'] === 'pending'): ?>
                    <?= EmptyState::open(small: true, attributes: ['role' => 'status', 'data-step-pending' => true, 'data-video-id' => (string) (int) $panel['videoId'], 'data-mercure-url' => $panel['mercureUrl']]) ?>
                        <?= Spinner::html() ?>
                        <span>The video's subtitles are being read. The preview appears when they are ready.</span>
                        <button type="button" class="btn btn--sm" data-recheck="subtitle-step" data-action="subtitles.step-refresh"><i class="fa-solid fa-rotate" aria-hidden="true"></i> Check Again</button>
                    <?= EmptyState::close() ?>
                <?php elseif ($panel['state'] !== 'ready'): ?>
                    <?= EmptyState::open(small: true, error: true, tag: 'p') ?><?= OptionName::marked($panel['reason'] !== '' ? $panel['reason'] : 'The subtitle could not be read.') ?><?= EmptyState::close('p') ?>
                <?php elseif ($diff !== null && $diff->rowCount === 0): ?>
                    <?= EmptyState::open(small: true, tag: 'p') ?>The subtitle has no cues.<?= EmptyState::close('p') ?>
                <?php elseif ($diff !== null): ?>
                    <?php include __DIR__ . '/_cue-diff.php'; ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <div class="sm-vl-side">
            <?php if ($panel['focus'] !== '' && $diff !== null): ?>
                <div class="sm-vl-slot">
                    <?php // The player comes first, so a shown player hides the sample after it.?>
                    <div class="sm-step-player sm-cv-player" data-step-player data-step-poster data-video-id="<?= (int) $panel['videoId'] ?>" data-source="<?= ViewEscape::escape($panel['focus']) ?>"
                         data-player-kind="<?= ViewEscape::escape($panel['playerKind']) ?>" data-step-keep="player:<?= (int) $panel['videoId'] ?>" data-step-keep-always hidden></div>
                    <div class="sm-cv-frame" aria-label="A cue as the video shows it">
                        <?php if ($sample !== null): ?>
                            <?php foreach (['before' => $sample['before'], 'after' => $sample['after']] as $side => $cue): ?>
                                <div class="sm-cv-cue<?= $cue['top'] ? ' is-top' : '' ?><?= $cue['italic'] ? ' is-italic' : '' ?><?= $side === 'after' && $style !== null ? ' is-styled' : '' ?>"
                                     dir="auto" data-side-show="<?= ViewEscape::escape($side) ?>"<?= $side === 'after' && $styleAttr !== '' ? ' style="' . ViewEscape::escape($styleAttr) . '"' : '' ?>><?php foreach ($cue['lines'] as $lineNumber => $line): ?><?= $lineNumber > 0 ? '<br>' : '' ?><?= ViewEscape::escape($line) ?><?php endforeach; ?></div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        <button type="button" class="btn btn--xs btn--icon sm-cv-play" aria-label="Play the video" data-tooltip="Loads the video and plays it with this subtitle" data-action="subtitles.video-start"><?= Icon::TransportPlay->html() ?></button>
                    </div>
                </div>
                <div class="sm-vl-controls">
                    <div class="sm-cv-sides sm-vl-video-only">
                        <span class="segmented-control segmented-control--sm" role="group" aria-label="Shown on the video">
                            <button type="button" class="segmented-control__item" data-action="subtitles.convert-side" data-side="before">Before</button>
                            <button type="button" class="segmented-control__item" data-action="subtitles.convert-side" data-side="after">After</button>
                        </span>
                        <span class="sm-cv-tag">
                            <span data-side-show="before">Before, as the file holds it</span>
                            <span data-side-show="after">After, <?= $style === null ? 'as ' . ViewEscape::escape($panel['targetLabel']) : 'in the style the options set' ?></span>
                        </span>
                    </div>
                    <p class="sm-cv-summary"><?= OptionName::marked($panel['summary']) ?></p>
                    <?php if ($panel['cleanNote'] !== ''): ?><p class="sm-cv-summary sm-muted"><?= OptionName::marked($panel['cleanNote']) ?></p><?php endif; ?>
                </div>
            <?php elseif ($panel['focus'] !== ''): ?>
                <div class="sm-vl-slot"></div>
            <?php endif; ?>
            <aside class="sm-options-panel" id="sm-convert-options" aria-label="Convert Options" data-step-options hidden>
                <div class="sm-cv-og">Format</div>
                <div class="sm-cv-orow">
                    <span>Output Subtitle Format</span>
                    <span class="segmented-control segmented-control--sm" role="group" aria-label="Output Subtitle Format">
                        <?php foreach (['srt' => 'SRT', 'ass' => 'ASS'] as $format => $label): ?>
                            <button type="button" class="segmented-control__item<?= $panel['target'] === $format ? ' is-active' : '' ?>" aria-pressed="<?= $panel['target'] === $format ? 'true' : 'false' ?>"
                                    data-action="subtitles.convert-target" data-target="<?= ViewEscape::escape($format) ?>" data-default="<?= ViewEscape::escape($defaultTarget) ?>"><?= ViewEscape::escape($label) ?></button>
                        <?php endforeach; ?>
                    </span>
                </div>
                <div class="sm-step-options sm-cv-fields">
                    <script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json" data-step-options-schema><?= ViewEscape::jsonElement(['fields' => $options['fields'], 'values' => $options['values']]) ?></script>
                    <div class="sm-step-options-fields" data-step-options-fields data-step-keep="options-fields:<?= ViewEscape::escape($panel['target']) ?>"></div>
                </div>
                <p class="sm-step-options-note">The preview reruns as these change. An embedded track converts to SRT only and keeps its place in the video.</p>
            </aside>
        </div>
    </div>
</div>
