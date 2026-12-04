<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\Diff\CueDiff;
use App\Web\Presenters\EmptyState;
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
 */

/** @var array{rows: list<array{label: string, removed: list<string>, added: list<string>, plain: list<string>, from: string, to: string, note: string}>, footnote: string, subtitle: array{original: string, output: string}|null} $changes */
$subtitleDiff = ($subtitleDiff ?? null) instanceof CueDiff ? $subtitleDiff : null;
$subtitleError = Cast::toString($subtitleError ?? '');
$stagedId = Cast::toInt($stagedId ?? 0);
$compareUrl = Cast::toString($compareUrl ?? '');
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
<p class="sf-foot-note"><?= ViewEscape::escape($changes['footnote']) ?></p>
