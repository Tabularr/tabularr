<?php

declare(strict_types=1);

use App\Web\Presenters\MediaInfoCompare\CompareMap;
use App\Web\Presenters\MediaInfoCompare\MediaInfoCompare;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;

/**
 * The MediaInfo compare's body: the summary strip, then per After file the kind chips,
 * Changes only and the track map as a bordered card. A split shows one part at a time, and
 * the part picker in each bar switches them.
 *
 * Included with `$mediaInfoCompare` and `$mediaInfoView`. `scope` names the state
 * `app/diff-view` keeps for the chips, the switch and the rows of every part, and `key` the
 * pair of files, under which each part's reveals are kept. `open` is the part shown first,
 * and `allFieldsOff` says why the stored fields beyond the curated ones cannot be shown.
 *
 * @var MediaInfoCompare $mediaInfoCompare
 * @var array{scope: string, key: string, open: int, allFieldsOff: string} $mediaInfoView
 * @var int $partIndex
 * @var CompareMap $map
 */

$scope = $mediaInfoView['scope'];
$isSplit = $mediaInfoCompare->isSplit();
$diffKinds = ['scope' => $scope, 'class' => 'diff-kinds--bare', 'sameTooltip' => 'Shows every track, the unchanged ones too', 'noun' => 'row|rows'];
?>
<?php if ($mediaInfoCompare->summary !== []): ?>
    <div class="compare-summary">
        <?php $changeRows = $mediaInfoCompare->summary;
        $changeListClass = 'change-list--strip'; ?>
        <?php include __DIR__ . '/_change-list.php'; ?>
    </div>
<?php endif; ?>
<div class="compare-parts" data-on-mount="diff-view.mount" data-diff-mount="<?= ViewEscape::escape($scope) ?>">
    <?php foreach ($mediaInfoCompare->parts as $partIndex => $map): ?>
        <div class="compare-diff" data-compare-part="<?= (int) $partIndex ?>"<?= $partIndex === $mediaInfoView['open'] ? '' : ' hidden' ?>>
            <div class="compare-bar">
                <?php if ($isSplit): ?>
                    <span class="segmented-control segmented-control--sm" role="group" aria-label="Part">
                        <?php foreach (array_keys($mediaInfoCompare->parts) as $pick): ?>
                            <button type="button" class="segmented-control__item<?= $pick === $mediaInfoView['open'] ? ' is-active' : '' ?>" aria-pressed="<?= $pick === $mediaInfoView['open'] ? 'true' : 'false' ?>"
                                    data-action="diff-view.part" data-part="<?= (int) $pick ?>">Part <?= (int) $pick + 1 ?></button>
                        <?php endforeach; ?>
                    </span>
                <?php endif; ?>
                <?php $diff = $map; ?>
                <?php include __DIR__ . '/_diff-kinds.php'; ?>
                <span class="compare-bar__spacer"></span>
                <?= ToggleSwitch::html(true, ['data-diff-view' => 'changesOnly', 'data-diff-scope' => $scope, 'data-action-change' => 'diff-view.view'], 'Changes only', small: true) ?>
            </div>
            <div class="compare-scroll">
                <?php $trackDiff = [
                    'scope' => $scope,
                    'key' => $mediaInfoView['key'] . '-' . $partIndex,
                    'allFields' => $mediaInfoCompare->hasAllFields(),
                    'allFieldsOff' => $mediaInfoView['allFieldsOff'],
                ]; ?>
                <?php include __DIR__ . '/_track-diff.php'; ?>
            </div>
        </div>
    <?php endforeach; ?>
</div>
