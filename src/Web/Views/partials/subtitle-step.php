<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\FileIcon;
use App\Web\Presenters\HiddenLine;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\SubtitleManager\SubtitleAction;

/**
 * Step 2 of Edit Subtitles: the frame every action shares, and the action's panel.
 *
 * The answer holds three parts, each marked `data-step-part`, which `app/subtitle-manager`
 * places in the modal's header, body and footer. The left column lists the selected
 * subtitles by file with a checkbox each, and those no task processes under "Can't be
 * processed", and folds to a rail. The footer names the tasks the Apply launches. See
 * docs/SUBTITLE_MANAGER.md "Front end".
 *
 * @var array<string, mixed> $step From `SubtitleStepPresenter::present()`.
 * @var SubtitleAction $stepAction
 * @var string $actionIconHtml The action's icon, from `SubtitleAction::iconHtml()`.
 */

/** @var array{action: string, previewable?: bool, pickable?: bool, status: string, groups: list<array{videoName: string, title: string, rows: list<array{key: string, external: bool, name: string, number: string, included: bool, focused?: bool, chips: list<array{text: string, kind: string}>, changed?: bool|null, fingerprint?: string}>}>, refused: list<array{external: bool, label: string, reason: string}>, footerNote: string, footerWarnings?: list<string>, stagedNoun?: string, stagedReplaces?: bool, applyCount: int, applyLabel: string, panel: array<string, mixed>|null, actionPanel?: array<string, mixed>|null, uploadPlan?: array<string, mixed>} $step */
/** @var SubtitleAction|null $stepAction */
/** @var list<array{key: string, reason: string}> $lostEdits The edits that fit their file no longer, from `SubtitleEditFit`. */
$lostEdits ??= [];
/** @var array<string, string> $renamedKeys The key each subtitle of a replaced video has now, by the one the page sent. */
$renamedKeys ??= [];
// One result of a step on a subtitle. A note is a sentence and reads as text, and every
// other result is a small badge in its tone.
$resultChip = static fn(string $text, string $kind): string => $kind === 'note'
    ? '<span class="sm-si-note">' . ViewEscape::escape($text) . '</span>'
    : Badge::html($text, match ($kind) {
        'warn' => BadgeTone::Warning,
        'danger' => BadgeTone::Danger,
        'muted' => BadgeTone::Muted,
        default => BadgeTone::Neutral,
    }, small: true);
$panel = $step['panel'];
$actionIconHtml = $stepAction?->iconHtml() ?? Icon::SubtitleReceived->html();
$actionLabel = $stepAction?->label() ?? 'Upload Files';
$hasRefused = $step['refused'] !== [];
$leftHeading = $step['action'] === 'upload' ? 'Received files' : 'Selected subtitles';
$previewable = $step['previewable'] ?? false;
$pickable = $step['pickable'] ?? $previewable;
$uploadPlan = $step['action'] === 'upload' ? ViewEscape::jsonAttribute($step['uploadPlan'] ?? []) : '';
?>
<div data-step-part="header">
    <div class="sm-stepper">
        <button type="button" class="sm-stepper-past" data-action="subtitles.back">Edit Subtitles</button>
        <?= Icon::SubmenuArrow->html('sm-stepper-sep') ?>
        <span class="sm-stepper-now<?= $stepAction?->isDestructive() === true ? ' sm-stepper-now--danger' : '' ?>"><?= $actionIconHtml ?> <?= ViewEscape::escape($actionLabel) ?></span>
    </div>
    <div class="sm-status" aria-live="polite"><?= ViewEscape::escape($step['status']) ?></div>
</div>
<div data-step-part="body">
    <div class="sm-step" data-step-action="<?= ViewEscape::escape($step['action']) ?>"<?php if ($uploadPlan !== ''): ?> data-upload-plan="<?= $uploadPlan ?>"<?php endif; ?><?= $renamedKeys === [] ? '' : ' data-renamed-keys="' . ViewEscape::jsonAttribute($renamedKeys) . '"' ?>>
        <aside class="sm-step-left" aria-label="<?= ViewEscape::escape($leftHeading) ?>">
            <div class="sm-step-rail">
                <button type="button" class="btn btn--xs btn--icon btn--ghost" data-action="subtitles.step-list" data-fold="0" data-tooltip="Show the list" aria-label="Show the list"><?= Icon::ExpandLeftColumn->html() ?></button>
                <span class="sm-step-rail-label"><?= ViewEscape::escape($leftHeading) ?></span>
            </div>
            <div class="sm-step-left-head">
                <label class="sm-step-master"><input type="checkbox" data-step-master data-action-change="subtitles.step-master" aria-label="Include all subtitles"><span><?= ViewEscape::escape($leftHeading) ?></span></label>
                <?php if ($previewable): ?>
                    <?= ToggleSwitch::html(false, ['data-diff-view' => 'onlyChanged', 'data-action-change' => 'subtitles.diff-view'], 'Only with changes', small: true, label: ['data-tooltip' => 'Hides the subtitles a preview found nothing to change in']) ?>
                <?php endif; ?>
                <button type="button" class="btn btn--xs btn--icon btn--ghost sm-step-fold" data-action="subtitles.step-list" data-fold="1" data-tooltip="Hide the list" aria-label="Hide the list"><?= Icon::CollapseLeftColumn->html() ?></button>
            </div>
            <?php if ($previewable): ?>
                <?= HiddenLine::open(strip: true, attributes: ['data-step-hidden' => true]) ?>
                    <button type="button" class="btn btn--xs btn--ghost" data-tooltip="Turn Only with changes off" data-action="subtitles.step-show-all">Show All</button>
                <?= HiddenLine::close() ?>
            <?php endif; ?>
            <?php if (in_array($step['action'], ['clean', 'fix', 'cover'], true)): ?>
                <div class="sm-step-analysis-bar">
                    <span data-step-analysis-status aria-live="polite"></span>
                    <button type="button" class="btn btn--xs btn--ghost" data-action="subtitles.step-analyze-all">Reanalyze All</button>
                </div>
            <?php endif; ?>
            <div class="sm-step-list">
                <?php foreach ($step['groups'] as $group): ?>
                    <div class="sm-sg">
                        <div class="sm-sg-head">
                            <span class="sm-ep"><?= ViewEscape::name($group['videoName']) ?></span>
                            <span class="sm-ttl"><?= ViewEscape::name($group['title']) ?></span>
                        </div>
                        <?php foreach ($group['rows'] as $row): ?>
                            <?php if ($pickable): ?>
                                <?php // A click anywhere on the card but its checkbox opens the subtitle, as its name's button does for the keyboard.?>
                                <div class="sm-si is-pickable<?= $row['included'] ? '' : ' is-excluded' ?><?= ($row['focused'] ?? false) ? ' is-focused' : '' ?>"
                                     data-action="subtitles.step-pick-row" data-step-source="<?= ViewEscape::escape($row['key']) ?>"<?= ($row['changed'] ?? null) === null ? '' : ' data-step-changed="' . ($row['changed'] ? '1' : '0') . '"' ?><?= ($row['fingerprint'] ?? '') === '' ? '' : ' data-step-fingerprint="' . ViewEscape::escape($row['fingerprint'] ?? '') . '"' ?>>
                                    <label class="checkbox-hit-area"><input type="checkbox" data-step-include value="<?= ViewEscape::escape($row['key']) ?>"<?= $row['included'] ? ' checked' : '' ?>
                                           aria-label="Include <?= ViewEscape::escape($row['name']) ?>" data-action-change="subtitles.step-include"><span class="checkbox-hit-area__ring"></span></label>
                                    <button type="button" class="sm-si-pick" data-action="subtitles.step-focus" data-key="<?= ViewEscape::escape($row['key']) ?>"<?= $row['included'] ? '' : ' disabled' ?>>
                                        <span class="sm-origin<?= $row['external'] ? '' : ' sm-origin--embedded' ?>"><?= $row['external'] ? FileIcon::forFile($row['name']) : Icon::SubtitleEmbedded->html() ?></span>
                                        <span class="sm-si-label"><?php if ($row['number'] !== ''): ?><span class="sm-tn" data-tooltip="Track number"><?= ViewEscape::escape($row['number']) ?></span><?php endif; ?><span class="sm-si-name<?= $row['external'] ? ' is-file' : '' ?>"><?= ViewEscape::name($row['name']) ?></span></span>
                                    </button>
                                    <span class="sm-si-result" data-step-result><?php foreach ($row['chips'] as $chip): ?><?= $resultChip($chip['text'], $chip['kind']) ?><?php endforeach; ?></span>
                                </div>
                                <?php continue; ?>
                            <?php endif; ?>
                            <label class="sm-si<?= $row['included'] ? '' : ' is-excluded' ?>">
                                <input type="checkbox" data-step-include value="<?= ViewEscape::escape($row['key']) ?>"<?= $row['included'] ? ' checked' : '' ?>
                                       data-action-change="subtitles.step-include">
                                <span class="sm-origin<?= $row['external'] ? '' : ' sm-origin--embedded' ?>"><?= $row['external'] ? FileIcon::forFile($row['name']) : Icon::SubtitleEmbedded->html() ?></span>
                                <span class="sm-si-label"><?php if ($row['number'] !== ''): ?><span class="sm-tn" data-tooltip="Track number"><?= ViewEscape::escape($row['number']) ?></span><?php endif; ?><span class="sm-si-name<?= $row['external'] ? ' is-file' : '' ?>"><?= ViewEscape::name($row['name']) ?></span></span>
                                <?php if ($row['chips'] !== []): ?>
                                    <span class="sm-si-result">
                                        <?php foreach ($row['chips'] as $chip): ?>
                                            <?= $resultChip($chip['text'], $chip['kind']) ?>
                                        <?php endforeach; ?>
                                    </span>
                                <?php endif; ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
                <?php if ($step['refused'] !== []): ?>
                    <div class="sm-cant-head"><?= Icon::StatusWarning->html() ?> Can't be processed</div>
                    <?php foreach ($step['refused'] as $refused): ?>
                        <div class="sm-si is-cant">
                            <span class="sm-origin"><?= $refused['external'] ? FileIcon::forFile($refused['label']) : Icon::SubtitleEmbedded->html() ?></span>
                            <span class="sm-si-name"><?= ViewEscape::escape($refused['label']) ?></span>
                            <span class="sm-si-result sm-muted"><?= OptionName::marked($refused['reason']) ?></span>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </aside>
        <section class="sm-act" aria-label="<?= ViewEscape::escape($actionLabel) ?>">
            <?php // The edits whose file changed under them, which `app/subtitle-step-lost` takes out of the step and shows here to copy.?>
            <div class="sm-lost-edits" data-step-lost hidden><?php if ($lostEdits !== []): ?><script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json" data-lost-edits><?= ViewEscape::jsonElement($lostEdits) ?></script><?php endif; ?></div>
            <?php if ($step['action'] === 'name') {
                include __DIR__ . '/_subtitle-step-name.php';
            } elseif ($step['action'] === 'clean' && ($step['actionPanel'] ?? null) !== null) {
                $panel = $step['actionPanel'];
                include __DIR__ . '/_subtitle-step-clean.php';
            } elseif ($step['action'] === 'fix' && ($step['actionPanel'] ?? null) !== null) {
                $panel = $step['actionPanel'];
                include __DIR__ . '/_subtitle-step-fix.php';
            } elseif ($step['action'] === 'edit' && ($step['actionPanel'] ?? null) !== null) {
                $panel = $step['actionPanel'];
                include __DIR__ . '/_subtitle-step-edit.php';
            } elseif ($step['action'] === 'spelling' && ($step['actionPanel'] ?? null) !== null) {
                $panel = $step['actionPanel'];
                include __DIR__ . '/_subtitle-step-spelling.php';
            } elseif ($step['action'] === 'sync' && ($step['actionPanel'] ?? null) !== null) {
                $panel = $step['actionPanel'];
                include __DIR__ . '/_subtitle-step-sync.php';
            } elseif ($step['action'] === 'speech' && ($step['actionPanel'] ?? null) !== null) {
                $panel = $step['actionPanel'];
                include __DIR__ . '/_subtitle-step-speech.php';
            } elseif ($step['action'] === 'convert' && ($step['actionPanel'] ?? null) !== null) {
                $panel = $step['actionPanel'];
                include __DIR__ . '/_subtitle-step-convert.php';
            } elseif ($step['action'] === 'cover' && ($step['actionPanel'] ?? null) !== null) {
                $panel = $step['actionPanel'];
                include __DIR__ . '/_subtitle-step-cover.php';
            } elseif ($step['action'] === 'upload') {
                include __DIR__ . '/_subtitle-step-upload.php';
            } elseif (in_array($step['action'], ['extract', 'embed', 'trash'], true) && ($step['actionPanel'] ?? null) !== null) {
                $panel = $step['actionPanel'];
                include __DIR__ . '/_subtitle-step-files.php';
            } ?>
        </section>
    </div>
</div>
<div data-step-part="footer">
    <button type="button" class="btn btn--ghost" data-action="subtitles.back"><?= Icon::Back->html() ?> Back</button>
    <span class="sm-foot-note"><?= Icon::StatusInfo->html() ?> <span data-step-note><?= OptionName::marked($step['footerNote']) ?></span></span>
    <?php // What a Label change sets that a subtitle cannot hold.
    if (($step['footerWarnings'] ?? []) !== []): ?>
        <span class="sm-foot-note is-warning" role="status"><?= Icon::StatusWarning->html() ?> <span><?= OptionName::marked(implode(' ', $step['footerWarnings'] ?? [])) ?></span></span>
    <?php endif; ?>
    <?php $stagedNoun = $step['stagedNoun'] ?? '';
    $stagedReplaces = $step['stagedReplaces'] ?? false;
    $stagedWaits = $step['stagedWaits'] ?? 0;
    $stagedAtOnce = $step['stagedAtOnce'] ?? 0;
    if ($stagedNoun !== '' || $stagedAtOnce > 0): ?>
        <span class="sm-foot-note<?= $stagedAtOnce > 0 ? ' is-long' : '' ?>"><?= Icon::StatusInfo->html() ?> <span><?php include __DIR__ . '/_staged-output-note.php'; ?></span></span>
    <?php endif; ?>
    <?php // The Edit step's Save is pressed by Ctrl+S, the key of a builder's Save, through app/builder-keys.
    $savesByKey = in_array($step['action'], ['edit', 'spelling'], true); ?>
    <div class="modal-footer__actions">
        <?php $afterOptionsFileUse = $step['action'] !== 'upload';
        // The panel's own options are the action's, and these are the run's.
        $afterOptionsLabel = 'Run Options';
        include __DIR__ . '/ctx-dialog-after-options.php';
        // Trash is red, because red marks every destructive action, though what it removes
        // stays in the trash. An external file moves there, and removing an embedded track
        // rewrites the video and moves the original there. Either run refuses when the trash
        // cannot take the file.
        ?>
        <button type="button" class="btn <?= $step['action'] === 'trash' ? 'btn--danger' : 'btn--primary' ?>" data-action="subtitles.apply" data-apply-count="<?= (int) $step['applyCount'] ?>"<?= $savesByKey ? ' data-builder-command="save" data-tooltip="Saves the edits of the cues."' : '' ?><?= $step['applyCount'] === 0 ? ' disabled' : '' ?>><?= $step['action'] === 'trash' ? Icon::DeleteItem->html() : Icon::ActionApply->html() ?> <?= ViewEscape::escape($step['applyLabel']) ?></button>
    </div>
</div>
