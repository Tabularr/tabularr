<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\MediaProcessing\Subtitles\Cover\CoverBoxStyle;
use App\MediaProcessing\Subtitles\Cover\CoverFonts;
use App\MediaProcessing\Subtitles\Cover\CoverTaskOptions;
use App\Web\Config\Icon;
use App\Web\Help\HelpTip;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\Diff\CueDiff;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\FileIcon;
use App\Web\Presenters\HelpTipCallout;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The Cover panel of step 2: the preset menu, the file the preview shows, the video with the
 * cover script drawn over it, the Position strip, the kinds with Jump to Cue, and the diff,
 * with the options on the right.
 *
 * Included by partials/subtitle-step.php. The video, the strip, the drag on the box and Jump
 * to Cue are run by `app/subtitle-step-cover`, the diff by the shared `_cue-diff.php` and
 * `app/diff-view`, and the options by `app/subtitle-step-options`.
 *
 * @var array<string, mixed> $panel From `SubtitleCoverStep::panel()`.
 * @var string|null $cspNonce
 */

/** @var array{focus: string, external: bool, videoName: string, name: string, position: int, total: int, previous: string, next: string, state: string, reason: string, options: array{fields: list<array<string, mixed>>, values: array<string, mixed>, presets: list<array{id: int, name: string, task: string, options: array<string, mixed>, menu: array<string, string>}>, preset: string, changed: bool}, videoId: int, diff: CueDiff|null, script: string, cover: array{bottomMargin: int, fontSize: float, boxPadding: float, scriptHeight: int, font: string, previewFont: string}, warning: string, result: array<string, mixed>|null} $panel */
$options = $panel['options'];
$diff = $panel['diff'];
$cover = $panel['cover'];
$ready = $panel['state'] === 'ready' && $panel['reason'] === '';
$percent = static fn(float $value): string => number_format($value / CoverBoxStyle::SCRIPT_HEIGHT * 100, 1) . '%';
$number = static fn(float $value): string => rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
$diffView = ['scope' => 'subtitle-step', 'key' => $panel['focus'], 'optionAction' => 'subtitles.fix-option', 'pickAction' => 'subtitles.cover-pick', 'class' => 'diff-view--inline-timing'];
$jump = ['jumpAction' => 'subtitles.cover-jump', 'jumpTooltip' => 'Moves the video to the selected cue and pauses, so the burned-in text shows'];
$diffKinds = ['scope' => 'subtitle-step', 'icons' => false, 'showEmpty' => false, 'also' => 'with changes that still apply', ...($ready ? $jump : [])];
?>
<div class="sm-act-head sm-act-head--video">
    <div class="sm-act-title">
        <h3><i class="fa-solid fa-paint-roller" aria-hidden="true"></i> Cover Burned-in Subtitles</h3>
        <span class="sm-act-desc">Writes an ASS file of opaque boxes that hide a subtitle burned into the video.</span>
        <span class="sm-spacer"></span>
        <?php include __DIR__ . '/_subtitle-step-preset.php'; ?>
        <button type="button" class="btn btn--xs btn--ghost" data-action="subtitles.diff-options" aria-expanded="false" aria-controls="sm-cover-options"><?= Icon::Options->html() ?> Cover Options<?php if ($options['changed']): ?> <?= StateDot::html(StateDotTone::Accent, 'Changed from the defaults') ?><?php endif; ?></button>
    </div>
    <?php include __DIR__ . '/_subtitle-step-video-size.php'; ?>
</div>
<div class="sm-vl-frame" data-cover-panel>
    <div class="sm-vl<?= $panel['focus'] === '' ? ' is-empty' : '' ?>" data-step-layout>
        <?php if ($panel['focus'] === ''): ?>
            <div class="sm-vl-cues"><?= EmptyState::open(small: true, tag: 'p') ?>No subtitle can be covered. Check an SRT file on the left.<?= EmptyState::close('p') ?></div>
        <?php else: ?>
            <div class="sm-file-bar" data-step-focus="<?= ViewEscape::escape($panel['focus']) ?>">
                <span class="sm-origin"><?= FileIcon::forFile($panel['name']) ?></span>
                <span class="sm-fname"<?= ValueTitle::attribute($panel['name']) ?>><b><?= ViewEscape::name($panel['videoName']) ?></b> <?= ViewEscape::name($panel['name']) ?></span>
                <?php if ($panel['total'] > 1): ?>
                    <span class="sm-muted sm-file-pos"><?= ViewEscape::escape(CountFormatter::format((int) $panel['position'])) ?> of <?= ViewEscape::escape(CountFormatter::format((int) $panel['total'])) ?></span>
                    <button type="button" class="btn btn--xs btn--icon btn--ghost" aria-label="Previous file" data-action="subtitles.step-focus" data-key="<?= ViewEscape::escape($panel['previous']) ?>"<?= $panel['previous'] === '' ? ' disabled' : '' ?>><i class="fa-solid fa-chevron-up" aria-hidden="true"></i></button>
                    <button type="button" class="btn btn--xs btn--icon btn--ghost" aria-label="Next file" data-action="subtitles.step-focus" data-key="<?= ViewEscape::escape($panel['next']) ?>"<?= $panel['next'] === '' ? ' disabled' : '' ?>><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></button>
                <?php endif; ?>
                <?= ToggleSwitch::html(true, ['data-diff-view' => 'changesOnly', 'data-diff-scope' => 'subtitle-step', 'data-action-change' => 'diff-view.view'], 'Changes only', small: true) ?>
            </div>
            <?php if ($ready): ?>
                <script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json" data-cover-script><?= ViewEscape::jsonElement(['script' => $panel['script']]) ?></script>
            <?php endif; ?>
            <div class="sm-vl-notes">
                <?php if ($panel['warning'] !== ''): ?><?= Callout::open(CalloutTone::Warning, small: true, extra: 'sm-note', tag: 'p') ?><?= OptionName::marked($panel['warning']) ?><?= Callout::close('p') ?><?php endif; ?>
                <?php if ($ready && $cover['previewFont'] === ''): ?><?= Callout::open(small: true, attributes: ['data-cover-font-note' => true], extra: 'sm-note', tag: 'p') ?>The preview draws <?= ViewEscape::escape($cover['font']) ?> with <?= ViewEscape::escape(CoverFonts::FALLBACK) ?>, which Tabularr bundles. Each player draws the font it has, so its box can be wider or narrower.<?= Callout::close('p') ?><?php endif; ?>
            </div>
            <?php if ($diff !== null): ?>
                <div class="sm-vl-kinds"><?php include __DIR__ . '/_diff-kinds.php'; ?></div>
            <?php endif; ?>
            <div class="sm-step-scroll sm-diff-scroll sm-vl-cues" data-list-scroll>
                <?php if (!$ready): ?>
                    <?= EmptyState::open(small: true, error: $panel['reason'] !== '', tag: 'p') ?><?= OptionName::marked($panel['reason'] !== '' ? $panel['reason'] : 'The subtitle could not be read.') ?><?= EmptyState::close('p') ?>
                <?php elseif ($diff !== null): ?>
                    <?php include __DIR__ . '/_cue-diff.php'; ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <div class="sm-vl-side">
            <?php if ($panel['focus'] !== ''): ?>
                <div class="sm-vl-slot">
                    <?php if ($ready): ?>
                        <div class="sm-step-player sm-cover-player" data-step-player data-video-id="<?= (int) $panel['videoId'] ?>" data-source="<?= ViewEscape::escape($panel['focus']) ?>" data-player-kind="text" data-step-keep="player:<?= (int) $panel['videoId'] ?>" data-step-keep-always></div>
                    <?php else: ?>
                        <div class="sm-step-screen"></div>
                    <?php endif; ?>
                </div>
                <?php if ($ready): ?>
                    <div class="sm-vl-controls">
                        <div class="sm-cover-strip" role="group" aria-label="Position" data-cover-strip data-script-height="<?= (int) $cover['scriptHeight'] ?>">
                            <label class="sm-cover-field">
                                <span class="sm-cover-label">Bottom Margin</span>
                                <input type="range" class="sm-cover-range" min="0" max="<?= (int) $cover['scriptHeight'] ?>" step="1" value="<?= (int) $cover['bottomMargin'] ?>" aria-label="Bottom Margin" data-cover-field="<?= ViewEscape::escape(CoverTaskOptions::BOTTOM_MARGIN) ?>" data-action-input="subtitles.cover-live" data-action-change="subtitles.cover-commit" data-step-keep="cover-bottom_margin-range">
                            </label>
                            <span class="sm-cover-field">
                                <input type="number" class="control control--sm sm-cover-number" min="0" max="<?= (int) $cover['scriptHeight'] ?>" step="1" value="<?= (int) $cover['bottomMargin'] ?>" aria-label="Bottom Margin value" data-cover-field="<?= ViewEscape::escape(CoverTaskOptions::BOTTOM_MARGIN) ?>" data-action-input="subtitles.cover-live" data-action-change="subtitles.cover-commit" data-step-keep="cover-bottom_margin-number">
                                <span class="sm-cover-nudges">
                                    <button type="button" class="sm-cover-nudge" aria-label="Raise the box" data-tooltip="Raise the box by 1, or 10 with Shift" data-action="subtitles.cover-nudge" data-step="1"><i class="fa-solid fa-chevron-up" aria-hidden="true"></i></button>
                                    <button type="button" class="sm-cover-nudge" aria-label="Lower the box" data-tooltip="Lower the box by 1, or 10 with Shift" data-action="subtitles.cover-nudge" data-step="-1"><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></button>
                                </span>
                                <span class="sm-cover-percent" data-cover-percent="<?= ViewEscape::escape(CoverTaskOptions::BOTTOM_MARGIN) ?>"><?= ViewEscape::escape($percent((float) $cover['bottomMargin'])) ?></span>
                            </span>
                            <label class="sm-cover-field">
                                <span class="sm-cover-label">Font Size</span>
                                <input type="number" class="control control--sm sm-cover-number" min="1" max="<?= ViewEscape::escape($number(CoverBoxStyle::FONT_SIZE_MAX)) ?>" step="0.5" value="<?= ViewEscape::escape($number($cover['fontSize'])) ?>" data-cover-field="<?= ViewEscape::escape(CoverTaskOptions::FONT_SIZE) ?>" data-action-input="subtitles.cover-live" data-action-change="subtitles.cover-commit" data-step-keep="cover-font_size-number">
                                <span class="sm-cover-percent" data-cover-percent="<?= ViewEscape::escape(CoverTaskOptions::FONT_SIZE) ?>"><?= ViewEscape::escape($percent($cover['fontSize'])) ?></span>
                            </label>
                            <label class="sm-cover-field">
                                <span class="sm-cover-label">Box Padding</span>
                                <input type="number" class="control control--sm sm-cover-number" min="0" max="<?= ViewEscape::escape($number(CoverBoxStyle::BOX_PADDING_MAX)) ?>" step="0.5" value="<?= ViewEscape::escape($number($cover['boxPadding'])) ?>" data-cover-field="<?= ViewEscape::escape(CoverTaskOptions::BOX_PADDING) ?>" data-action-input="subtitles.cover-live" data-action-change="subtitles.cover-commit" data-step-keep="cover-box_padding-number">
                                <span class="sm-cover-percent" data-cover-percent="<?= ViewEscape::escape(CoverTaskOptions::BOX_PADDING) ?>"><?= ViewEscape::escape($percent($cover['boxPadding'])) ?></span>
                            </label>
                            <div class="segmented-control segmented-control--sm sm-vl-video-only" role="group" aria-label="Video subtitles" data-tooltip="Drag the box on the video to move it. Before hides it, and After shows it.">
                                <button type="button" class="segmented-control__item" data-action="subtitles.cover-side" data-side="before" aria-pressed="false">Before</button>
                                <button type="button" class="segmented-control__item is-active" data-action="subtitles.cover-side" data-side="after" aria-pressed="true">After</button>
                            </div>
                        </div>
                        <?php if (HelpTipCallout::of($helpTipCallout ?? null)->shows(HelpTip::SubtitlesCoverBox)): ?>
                            <?= Callout::open(CalloutTone::Guide, Icon::Guide, small: true, extra: 'sm-vl-video-only sm-vl-guide', tip: HelpTip::SubtitlesCoverBox) ?><span>Drag the box on the video to move it. <span class="option-name">Before</span> hides the box so the burned-in text shows. <span class="option-name">After</span> shows the box the <?= OptionName::html('Apply') ?> writes.</span><?= Callout::close() ?>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
            <?php
            $optionsPanelId = 'sm-cover-options';
            $optionsPanelLabel = 'Cover Options';
            $optionsPanelNote = 'The preview reruns as these change.';
            include __DIR__ . '/_subtitle-step-options-panel.php';
            ?>
        </div>
    </div>
</div>
