<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\Diff\CueDiff;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * A staged row's Changes panel: only what differs from the original, in the task monitor's
 * Details vocabulary, drawn by the shared `_change-list.php`. `GET /partials/staged/{id}/changes`
 * renders it when the panel is first opened.
 *
 * An in-place subtitle shows what changed in it as the subtitle compare's diff,
 * `$subtitleDiff`, under the rows, scoped to the staged row `$stagedId`. `$subtitleError`
 * says why when the subtitle cannot be read. A video or audio output carries Compare in
 * Full in the head, which opens the MediaInfo compare from `$compareUrl`.
 *
 * @param array{
 *     rows: list<array{label: string, removed: list<string>, added: list<string>, plain: list<string>, from: string, to: string, note: string}>,
 *     footnote: string,
 *     subtitle: array{original: string, output: string}|null,
 * } $changes
 * @param CueDiff|null $subtitleDiff
 * @param array{item: string, items: list<array{id: string, label: string}>} $leftOut the items a task
 *        that offers Choose Items left out, each with Keep This and its item, such as Keep This Track
 */

/** @var array{rows: list<array{label: string, removed: list<string>, added: list<string>, plain: list<string>, from: string, to: string, note: string}>, footnote: string, subtitle: array{original: string, output: string}|null} $changes */
$subtitleDiff = ($subtitleDiff ?? null) instanceof CueDiff ? $subtitleDiff : null;
$subtitleError = Cast::toString($subtitleError ?? '');
$stagedId = Cast::toInt($stagedId ?? 0);
$compareUrl = Cast::toString($compareUrl ?? '');
/** @var array{item: string, items: list<array{id: string, label: string}>} $leftOut */
$leftOut = is_array($leftOut ?? null) ? $leftOut : ['item' => '', 'items' => []];
?>
<h4 class="sf-fold-head">
    <i class="<?= Icon::StagedChanges->classes() ?>" aria-hidden="true"></i> Changes
    <span class="sf-spacer"></span>
    <span class="sf-fold-hint">Only what differs from the original</span>
    <?php if ($compareUrl !== ''): ?>
        <button type="button" class="btn btn--sm" hx-get="<?= ViewEscape::escape($compareUrl) ?>" hx-target="#task-log-modal-anchor" hx-swap="innerHTML"><?= Icon::CompareVersions->html() ?> Compare in Full</button>
    <?php endif; ?>
</h4>
<?php $changeRows = $changes['rows']; ?>
<?php include __DIR__ . '/_change-list.php'; ?>
<?php if ($leftOut['items'] !== []): ?>
    <ul class="sf-left-out">
        <?php foreach ($leftOut['items'] as $item): ?>
            <li>
                <span class="sf-left-out-name"><?= ViewEscape::escape($item['label']) ?></span>
                <button type="button" class="btn btn--sm" data-action="staged.keep-item" data-id="<?= ViewEscape::escape($stagedId) ?>"
                        data-focus-item="<?= ViewEscape::escape($item['id']) ?>"
                        data-tooltip="Keep it in the output, and choose how the task runs again">
                    <?= Icon::StagedAdjust->html() ?> Keep This <?= ViewEscape::escape(ucfirst($leftOut['item'])) ?>
                </button>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
<?php if ($subtitleDiff !== null): ?>
    <div class="sf-subtitle-diff">
        <?php
        $diff = $subtitleDiff;
        $subtitleCompare = ['scope' => 'staged-subtitle-' . $stagedId, 'key' => 'staged-' . $stagedId, 'inline' => true];
        include __DIR__ . '/_subtitle-compare.php';
        ?>
    </div>
<?php elseif ($changes['subtitle'] !== null): ?>
    <?= EmptyState::line($subtitleError !== '' ? $subtitleError : 'The subtitle could not be compared.', error: true, extra: 'sf-subtitle-diff') ?>
<?php endif; ?>
<p class="sf-foot-note"><?= OptionName::marked($changes['footnote']) ?></p>
