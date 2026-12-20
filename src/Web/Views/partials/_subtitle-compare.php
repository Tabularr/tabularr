<?php

declare(strict_types=1);

use App\Web\Presenters\Diff\CueDiff;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;

/**
 * The subtitle compare's diff: the kind chips, Changes only and Surrounding lines, and the
 * read-only cue diff as a bordered card.
 *
 * Included with `$diff` and `$subtitleCompare`. `scope` names the state `app/diff-view` keeps
 * for these chips, switches and rows, which mounting the block starts afresh, and `key` the
 * pair of files, under which a fold's reveals are kept. `inline` draws it inside a panel, as
 * /staged does, with the rows scrolling in a box of their own.
 *
 * @var CueDiff $diff
 * @var array{scope: string, key: string, inline?: bool} $subtitleCompare
 */

$scope = $subtitleCompare['scope'];
$diffKinds = ['scope' => $scope, 'class' => 'diff-kinds--bare'];
$diffView = ['scope' => $scope, 'key' => $subtitleCompare['key']];
$inline = $subtitleCompare['inline'] ?? false;
?>
<div class="compare-diff<?= $inline ? ' compare-diff--inline' : '' ?>" data-on-mount="diff-view.mount" data-diff-mount="<?= ViewEscape::escape($scope) ?>">
    <div class="compare-bar">
        <?php include __DIR__ . '/_diff-kinds.php'; ?>
        <span class="compare-bar__spacer"></span>
        <?= ToggleSwitch::html(true, ['data-diff-view' => 'changesOnly', 'data-diff-scope' => $scope, 'data-action-change' => 'diff-view.view'], 'Changes only', small: true) ?>
        <?= ToggleSwitch::html(false, ['data-diff-view' => 'surrounding', 'data-diff-scope' => $scope, 'data-action-change' => 'diff-view.view'], 'Surrounding cues', small: true) ?>
    </div>
    <div class="compare-scroll" data-list-scroll>
        <?php include __DIR__ . '/_cue-diff.php'; ?>
    </div>
</div>
