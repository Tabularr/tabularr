<?php

declare(strict_types=1);

use App\Web\Presenters\NfoCompare\NfoCompareDiff;
use App\Web\Presenters\NfoCompare\NfoCompareRow;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The tags of one NFO file, Now beside After, with where a value comes from under it.
 *
 * Included with `$nfoDiff`, `$scope`, and `$nfoKey`. It draws the shared diff's rows, cells, gone sides,
 * and folds, so `app/diff-view` folds and filters it as it does a cue diff.
 *
 * @var NfoCompareDiff $nfoDiff
 * @var string $scope
 * @var string $nfoKey
 * @var int $index
 * @var NfoCompareRow $row
 */

$runs = [];
$run = 0;
$rows = $nfoDiff->rows;
foreach ($rows as $index => $row) {
    if ($row->change->value !== 'same') {
        continue;
    }
    if ($index === 0 || $rows[$index - 1]->change->value !== 'same') {
        $run++;
    }
    $runs[$index] = $run;
}
?>
<div class="diff-view nfo-diff" data-diff data-diff-scope="<?= ViewEscape::escape($scope) ?>" data-diff-key="<?= ViewEscape::escape($nfoKey) ?>" data-fold-noun="unchanged tag|unchanged tags">
    <div class="list-head list-head--sm diff-view__head">
        <span><?= ViewEscape::escape($nfoDiff->head('Now', $nfoDiff->beforeTags)) ?></span>
        <span><?= ViewEscape::escape($nfoDiff->head('After', $nfoDiff->afterTags)) ?></span>
    </div>
    <?php foreach ($rows as $index => $row):
        $classes = 'diff-view__row diff-view__row--' . $row->tone()->value
            . ($row->change->value === 'same' ? ' is-same' : '')
            . ($row->before === null ? ' has-gone-before' : '')
            . ($row->after === null ? ' has-gone-after' : '');
        $lastOfRun = isset($runs[$index]) && ($runs[$index + 1] ?? null) !== $runs[$index];
        ?>
        <div class="<?= ViewEscape::escape($classes) ?>" data-pos="<?= (int) $index ?>" data-kind="<?= ViewEscape::escape($row->change->value) ?>" data-kinds="<?= ViewEscape::escape($row->change->value) ?>"<?= isset($runs[$index]) ? ' data-run="' . (int) $runs[$index] . '"' : '' ?> data-reveal-label="Show <?= ViewEscape::escape($row->label) ?>">
            <?php foreach ([[$row->before, $row->beforeNote, 'Added'], [$row->after, $row->afterNote, 'Removed']] as [$value, $note, $gone]): ?>
                <?php if ($value === null): ?>
                    <div class="diff-view__cell is-gone"><span class="diff-view__gone<?= $gone === 'Added' ? ' diff-view__gone--added' : '' ?>"><?= ViewEscape::escape($gone) ?></span></div>
                <?php else: ?>
                    <div class="diff-view__cell nfo-diff__tag">
                        <span class="nfo-diff__name"><?= ViewEscape::escape($row->label) ?></span>
                        <span class="nfo-diff__value"><?php foreach ($value as $part): ?><?= $part['changed'] ? '<' . ($gone === 'Added' ? 'del' : 'ins') . '>' . ViewEscape::escape($part['text']) . '</' . ($gone === 'Added' ? 'del' : 'ins') . '>' : ViewEscape::escape($part['text']) ?><?php endforeach; ?></span>
                        <?php if ($note !== ''): ?><span class="nfo-diff__note"><?= OptionName::marked($note) ?></span><?php endif; ?>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
        <?php if ($lastOfRun): ?>
            <div class="diff-view__fold" data-fold="<?= (int) $runs[$index] ?>" hidden>
                <button type="button" class="btn btn--icon btn--xs btn--quiet diff-view__fold-btn" data-action="diff-view.reveal" data-fold="<?= (int) $runs[$index] ?>" data-edge="first" aria-label="Show the first tag"><i class="fa-solid fa-chevron-up" aria-hidden="true"></i></button>
                <span class="diff-view__fold-mid" data-fold-count></span>
                <button type="button" class="btn btn--icon btn--xs btn--quiet diff-view__fold-btn" data-action="diff-view.reveal" data-fold="<?= (int) $runs[$index] ?>" data-edge="last" aria-label="Show the last tag"><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></button>
            </div>
        <?php endif; ?>
    <?php endforeach; ?>
</div>
