<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\Diff\CueDiff;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\FileIcon;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\Spinner;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The Clean panel of step 2: the preset menu and the run options, the file the preview
 * shows with the way to the others, the kinds the cleaner found, the optional video and the
 * diff with Keep and Remove, the pencil that edits a cue, and Always Keep and Always Remove.
 *
 * Included by partials/subtitle-step.php. The options are drawn by `app/subtitle-step-options`
 * from the schema block, the diff by the shared `_cue-diff.php` and `app/diff-view`, the
 * choices by `app/subtitle-diff`, and the video by `app/subtitle-step-player`. See
 * docs/SUBTITLE_MANAGER.md "Front end".
 *
 * @var array<string, mixed> $panel From `SubtitleCleanPanelPresenter::present()`.
 * @var string|null $cspNonce
 */

/** @var array{focus: string, external: bool, videoName: string, name: string, position: int, total: int, previous: string, next: string, state: string, reason: string, resetChoices: bool, mercureUrl: string, skipped: string, playerKind: string, diff: CueDiff|null, options: array{fields: list<array<string, mixed>>, values: array<string, mixed>, presets: list<array{id: int, name: string, task: string, options: array<string, mixed>, menu: array<string, string>}>, preset: string, changed: bool}, videoId: int, result: array<string, mixed>|null} $panel */
$options = $panel['options'];
$diff = $panel['diff'];
$diffView = ['scope' => 'subtitle-step', 'key' => $panel['focus'], 'choiceAction' => 'subtitles.step-line', 'editAction' => 'subtitles.step-edit', 'teachAction' => 'subtitles.step-teach'];
$diffKinds = ['scope' => 'subtitle-step', 'eyes' => true, 'also' => 'with changes that still apply'];
?>
<div class="sm-act-head sm-act-head--video">
    <div class="sm-act-title">
        <h3><i class="fa-solid fa-broom" aria-hidden="true"></i> Clean Subtitles</h3>
        <span class="sm-act-desc">Removes ads and credits. Cues that only look like an ad are flagged and kept.</span>
        <span class="sm-spacer"></span>
        <?php include __DIR__ . '/_subtitle-step-preset.php'; ?>
        <button type="button" class="btn btn--xs btn--ghost" data-action="subtitles.diff-options" aria-expanded="false" aria-controls="sm-clean-options"><?= Icon::Options->html() ?> Clean Options<?php if ($options['changed']): ?> <?= StateDot::html(StateDotTone::Accent, 'Changed from the defaults') ?><?php endif; ?></button>
    </div>
    <?php include __DIR__ . '/_subtitle-step-video-size.php'; ?>
</div>
<div class="sm-vl-frame">
<div class="sm-vl<?= $panel['focus'] === '' ? ' is-empty' : '' ?>" data-step-layout>
<?php if ($panel['focus'] === ''): ?>
    <div class="sm-step-scroll sm-vl-cues">
        <?= EmptyState::open(small: true, tag: 'p') ?>No subtitle can be cleaned. Check one on the left, or change the options.<?= EmptyState::close('p') ?>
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
        <?= ToggleSwitch::html(false, ['data-diff-view' => 'surrounding', 'data-diff-scope' => 'subtitle-step', 'data-action-change' => 'diff-view.view'], 'Surrounding cues', small: true) ?>
    </div>
    <?php if ($diff !== null): ?>
        <div class="sm-vl-kinds"><?php include __DIR__ . '/_diff-kinds.php'; ?></div>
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
            <?php if ($panel['resetChoices']): ?>
                <?= EmptyState::open(small: true) ?><button type="button" class="btn btn--sm" data-action="subtitles.step-line-reset">Clear the Choices and Edits</button><?= EmptyState::close() ?>
            <?php endif; ?>
        <?php elseif ($panel['skipped'] !== ''): ?>
            <?= EmptyState::open(small: true, tag: 'p') ?><?= ViewEscape::escape($panel['skipped']) ?><?= EmptyState::close('p') ?>
        <?php elseif ($diff !== null && $diff->rowCount === 0): ?>
            <?= EmptyState::open(small: true, tag: 'p') ?>The subtitle has no cues.<?= EmptyState::close('p') ?>
        <?php elseif ($diff !== null): ?>
            <?php if ($diff->changedCount() === 0): ?>
                <?= InlineStatus::html('Nothing to clean. This subtitle is clean.', StatusTone::Success, extra: 'sm-clean-status') ?>
            <?php endif; ?>
            <?php include __DIR__ . '/_cue-diff.php'; ?>
        <?php endif; ?>
    </div>
<?php endif; ?>
    <div class="sm-vl-side">
        <?php if ($panel['focus'] !== ''): ?>
            <div class="sm-vl-slot">
                <div class="sm-step-player" data-step-player data-video-id="<?= (int) $panel['videoId'] ?>" data-source="<?= ViewEscape::escape($panel['focus']) ?>"
                     data-player-kind="<?= ViewEscape::escape($panel['playerKind']) ?>" data-step-keep="player:<?= (int) $panel['videoId'] ?>" data-step-keep-always hidden></div>
            </div>
        <?php endif; ?>
        <?php
        $optionsPanelId = 'sm-clean-options';
        $optionsPanelLabel = 'Clean Options';
        $optionsPanelNote = 'The preview reruns as these change.';
        include __DIR__ . '/_subtitle-step-options-panel.php';
        ?>
    </div>
</div>
</div>
