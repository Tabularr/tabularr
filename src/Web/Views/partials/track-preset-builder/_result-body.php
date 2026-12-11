<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\Callout;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\ViewEscape;

/**
 * The tracks of one file after the preset and before it, per type, with the notes.
 *
 * A changed track is tinted and a removed one struck through, and either names what changed
 * it in its tip. The Before and After switch in the panel's head shows one list.
 * `data-tpb-example` carries the token values the Track Names example renders with.
 *
 * The shape is TrackPresetResultPresenter's ResultView.
 *
 * @var array{blank: bool, handEdited: bool, skipped: bool, issues: list<array<string,mixed>>, groups: list<array{kind: string, label: string, summary: string, count: string, after: list<array{position: string, sourceOrder: int, sourceKind: string, language: string, name: string, titled: bool, badges: list<array{label: string, tone: \App\Web\Presenters\BadgeTone}>, changed: bool, removed: bool, tip: string}>, before: list<array{position: string, sourceOrder: int, sourceKind: string, language: string, name: string, titled: bool, badges: list<array{label: string, tone: \App\Web\Presenters\BadgeTone}>, changed: bool, removed: bool, tip: string}>}>, changed: int, total: int, foot: list<string>, example: array<string, array<string, string>>}|null $result
 * @var string $resultError
 * @var bool $resultOob
 * @var array<string, string> $kindIconHtml The icon of each track type, drawn by Icon::html().
 */

$result = $result ?? null;
$resultError = (string) ($resultError ?? '');
$kindIconHtml = [
    'video' => Icon::TrackVideo->html('tpb-result-kind'),
    'audio' => Icon::TrackAudio->html('tpb-result-kind'),
    'text' => Icon::TrackText->html('tpb-result-kind'),
];
?>
<div class="tpb-result-body" id="tpb-result-body"<?= ($resultOob ?? false) ? ' hx-swap-oob="true"' : '' ?><?= $result === null ? '' : ' data-tpb-example="' . ViewEscape::jsonAttribute($result['example']) . '"' ?>>
    <?php if ($resultError !== ''): ?>
        <?= EmptyState::line($resultError) ?>
    <?php elseif ($result === null): ?>
        <?= EmptyState::line('No file is chosen yet.') ?>
    <?php else: ?>
        <?php if ($result['blank']): ?>
            <?php // A blank preset changes nothing, but the tracks below still show the hand edits of Edit Tracks, which Apply writes.?>
            <?= Callout::open(small: true, attributes: ['role' => 'note']) ?><?= $result['handEdited'] ? 'This preset changes nothing yet. The tracks below show your edits in Edit Tracks.' : 'Nothing changes yet. The tracks below stay as they are.' ?><?= Callout::close() ?>
        <?php endif; ?>
        <?php $issues = $result['issues'] ?? []; require dirname(__DIR__) . '/track-issues.php'; ?>
        <?php foreach (['after', 'before'] as $view): ?>
            <div class="tpb-result-list" data-view="<?= ViewEscape::escape($view) ?>">
                <?php foreach ($result['groups'] as $group): ?>
                    <section class="tpb-result-group" aria-label="<?= ViewEscape::escape($group['label']) ?>">
                        <div class="tpb-result-group-head">
                            <?= $kindIconHtml[$group['kind']] ?? '' ?>
                            <span class="tpb-result-group-label"><?= ViewEscape::escape($group['label']) ?></span>
                            <span class="tpb-result-group-summary"><?= ViewEscape::escape($view === 'after' ? $group['summary'] : $group['count']) ?></span>
                        </div>
                        <ol class="tpb-result-tracks">
                            <?php foreach ($group[$view] as $track): ?>
                                <?php
                                $trackClasses = 'tpb-result-track'
                                    . ($track['removed'] ? ' tpb-result-track--removed' : ($track['changed'] ? ' tpb-result-track--changed' : ''));
                                $tipAttributes = $track['tip'] === '' ? ' tabindex="-1"' : ' tabindex="0" data-tooltip="' . ViewEscape::escape($track['tip']) . '"';
                                ?>
                                <li class="<?= $trackClasses ?>" data-issue-track-order="<?= (int) $track['sourceOrder'] ?>" data-issue-track-kind="<?= ViewEscape::escape($track['sourceKind']) ?>"<?= $tipAttributes ?>>
                                    <span class="tpb-result-position"><?= ViewEscape::escape($track['position']) ?></span>
                                    <span class="tpb-result-language"><?= ViewEscape::escape($track['language']) ?></span>
                                    <span class="tpb-result-name<?= $track['titled'] ? '' : ' tpb-result-name--untitled' ?>"><?= ViewEscape::name($track['name']) ?></span>
                                    <span class="tpb-result-badges">
                                        <?php foreach ($track['badges'] as $badge): ?>
                                            <?= Badge::html($badge['label'], $badge['tone'], small: true) ?>
                                        <?php endforeach; ?>
                                    </span>
                                </li>
                            <?php endforeach; ?>
                        </ol>
                    </section>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
        <?php if ($result['foot'] !== []): ?>
            <div class="tpb-result-foot">
                <?php foreach ($result['foot'] as $line): ?>
                    <p><?= ViewEscape::escape($line) ?></p>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>
