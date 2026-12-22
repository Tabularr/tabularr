<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Help\HelpTip;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\Diff\CueDiff;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\FileIcon;
use App\Web\Presenters\HelpTipCallout;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\Spinner;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/** @var array{focus: string, external: bool, videoName: string, name: string, position: int, total: int, previous: string, next: string, state: string, reason: string, mercureUrl: string, options: array{fields: list<array<string, mixed>>, values: array<string, mixed>, presets: list<array{id: int, name: string, task: string, options: array<string, mixed>, menu: array<string, string>}>, preset: string, changed: bool}, videoId: int, diff: CueDiff|null, beforeText: string, afterText: string, warning: string, result: array<string, mixed>|null} $panel */
/** @var string|null $cspNonce */
$options = $panel['options'];
$diff = $panel['diff'];
$diffView = ['scope' => 'subtitle-step', 'key' => $panel['focus'], 'optionAction' => 'subtitles.fix-option', 'choiceAction' => 'subtitles.step-line', 'editAction' => 'subtitles.step-edit'];
$diffKinds = ['scope' => 'subtitle-step', 'eyes' => true, 'also' => 'with changes that still apply'];
?>
<div class="sm-act-head sm-act-head--video">
    <div class="sm-act-title">
        <h3><?= Icon::SubtitleFix->html() ?> Fix Subtitles</h3>
        <span class="sm-act-desc">Merges, splits, moves, and retimes cues so each can be read while it shows.</span>
        <span class="sm-spacer"></span>
        <?php include __DIR__ . '/_subtitle-step-preset.php'; ?>
        <button type="button" class="btn btn--xs btn--ghost" data-action="subtitles.diff-options" aria-expanded="false" aria-controls="sm-fix-options"><?= Icon::Options->html() ?> Fix Options<?php if ($options['changed']): ?> <?= StateDot::html(StateDotTone::Accent, 'Changed from the defaults') ?><?php endif; ?></button>
    </div>
    <?php include __DIR__ . '/_subtitle-step-video-size.php'; ?>
</div>
<div class="sm-vl-frame">
    <div class="sm-vl<?= $panel['focus'] === '' ? ' is-empty' : '' ?>" data-step-layout>
        <?php if ($panel['focus'] === ''): ?>
            <div class="sm-vl-cues"><?= EmptyState::open(small: true, tag: 'p') ?>No subtitle can be fixed. Check one on the left.<?= EmptyState::close('p') ?></div>
        <?php else: ?>
            <div class="sm-file-bar" data-step-focus="<?= ViewEscape::escape($panel['focus']) ?>" data-fix-refusal-key="<?= ViewEscape::escape($panel['focus']) ?>" data-fix-refusal="<?= ViewEscape::escape($panel['state'] === 'ready' ? $panel['reason'] : '') ?>">
                <span class="sm-origin<?= $panel['external'] ? '' : ' sm-origin--embedded' ?>"><?= $panel['external'] ? FileIcon::forFile($panel['name']) : Icon::SubtitleEmbedded->html() ?></span>
                <span class="sm-fname"<?= ValueTitle::attribute($panel['name']) ?>><b><?= ViewEscape::name($panel['videoName']) ?></b> <?= ViewEscape::name($panel['name']) ?></span>
                <?php if ($panel['total'] > 1): ?>
                    <span class="sm-muted sm-file-pos"><?= ViewEscape::escape(CountFormatter::format((int) $panel['position'])) ?> of <?= ViewEscape::escape(CountFormatter::format((int) $panel['total'])) ?></span>
                    <button type="button" class="btn btn--xs btn--icon btn--ghost" aria-label="Previous file" data-action="subtitles.step-focus" data-key="<?= ViewEscape::escape($panel['previous']) ?>"<?= $panel['previous'] === '' ? ' disabled' : '' ?>><i class="fa-solid fa-chevron-up" aria-hidden="true"></i></button>
                    <button type="button" class="btn btn--xs btn--icon btn--ghost" aria-label="Next file" data-action="subtitles.step-focus" data-key="<?= ViewEscape::escape($panel['next']) ?>"<?= $panel['next'] === '' ? ' disabled' : '' ?>><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></button>
                <?php endif; ?>
                <?= ToggleSwitch::html(true, ['data-diff-view' => 'changesOnly', 'data-diff-scope' => 'subtitle-step', 'data-action-change' => 'diff-view.view'], 'Changes only', small: true) ?>
            </div>
            <?php if ($panel['state'] === 'ready' && $panel['reason'] === ''): ?>
                <script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json" data-fix-text><?= ViewEscape::jsonElement(['before' => $panel['beforeText'], 'after' => $panel['afterText']]) ?></script>
            <?php endif; ?>
            <div class="sm-vl-notes">
                <?php if ($panel['warning'] !== ''): ?><?= Callout::open(CalloutTone::Warning, small: true, extra: 'sm-note', tag: 'p') ?><?= OptionName::marked($panel['warning']) ?><?= Callout::close('p') ?><?php endif; ?>
            </div>
            <?php if ($diff !== null && $panel['reason'] === ''): ?>
                <div class="sm-vl-kinds"><?php include __DIR__ . '/_diff-kinds.php'; ?></div>
            <?php endif; ?>
            <div class="sm-step-scroll sm-diff-scroll sm-vl-cues" data-list-scroll>
                <?php if ($panel['state'] === 'pending'): ?>
                    <?= EmptyState::open(small: true, attributes: ['role' => 'status', 'data-step-pending' => true, 'data-video-id' => (string) (int) $panel['videoId'], 'data-mercure-url' => $panel['mercureUrl']]) ?>
                        <?= Spinner::html() ?>
                        <span>The video's subtitles are being read. The preview appears when they are ready.</span>
                        <button type="button" class="btn btn--sm" data-recheck="subtitle-step" data-action="subtitles.step-refresh"><i class="fa-solid fa-rotate" aria-hidden="true"></i> Check Again</button>
                    <?= EmptyState::close() ?>
                <?php elseif ($panel['state'] !== 'ready' || $panel['reason'] !== ''): ?>
                    <?= EmptyState::open(small: true, error: $panel['reason'] !== '', tag: 'p') ?><?= OptionName::marked($panel['reason'] !== '' ? $panel['reason'] : 'The subtitle could not be read.') ?><?= EmptyState::close('p') ?>
                <?php elseif ($diff !== null): ?>
                    <?php include __DIR__ . '/_cue-diff.php'; ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <div class="sm-vl-side">
            <?php if ($panel['focus'] !== ''): ?>
                <div class="sm-vl-slot">
                    <?php if ($panel['state'] === 'ready' && $panel['reason'] === ''): ?>
                        <div class="sm-step-player" data-step-player data-video-id="<?= (int) $panel['videoId'] ?>" data-source="<?= ViewEscape::escape($panel['focus']) ?>" data-player-kind="text" data-step-keep="player:<?= (int) $panel['videoId'] ?>" data-step-keep-always></div>
                    <?php else: ?>
                        <div class="sm-step-screen"></div>
                    <?php endif; ?>
                </div>
                <?php if ($panel['state'] === 'ready' && $panel['reason'] === ''): ?>
                    <div class="sm-vl-controls sm-vl-controls--video">
                        <div class="segmented-control segmented-control--sm" role="group" aria-label="Video subtitles" data-tooltip="Double-click a cue to play it. Before shows the source, and After shows the fix.">
                            <button type="button" class="segmented-control__item" data-action="subtitles.fix-video-mode" data-mode="before" aria-pressed="false">Before</button>
                            <button type="button" class="segmented-control__item is-active" data-action="subtitles.fix-video-mode" data-mode="after" aria-pressed="true">After</button>
                        </div>
                        <?php if (HelpTipCallout::of($helpTipCallout ?? null)->shows(HelpTip::SubtitlesFixCues)): ?>
                            <?= Callout::open(CalloutTone::Guide, Icon::Guide, small: true, extra: 'sm-vl-guide', tip: HelpTip::SubtitlesFixCues) ?><span>Double-click a cue to play it. <span class="option-name">Before</span> shows the source; <span class="option-name">After</span> shows the fix.</span><?= Callout::close() ?>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
            <?php
            $optionsPanelId = 'sm-fix-options';
            $optionsPanelLabel = 'Fix Options';
            $optionsPanelNote = 'The preview reruns as these change.';
            include __DIR__ . '/_subtitle-step-options-panel.php';
            ?>
        </div>
    </div>
</div>
