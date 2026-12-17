<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\Diff\CueDiff;
use App\Web\Presenters\Diff\DiffKind;
use App\Web\Presenters\HiddenLine;
use App\Web\Presenters\MediaInfoCompare\CompareMap;
use App\Web\Presenters\NfoCompare\NfoCompareDiff;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\ViewEscape;

/**
 * The kind chips of a diff, each with a status dot in its rows' tone and its count, and the chip
 * that shows the unchanged rows.
 *
 * Included with `$diff` and `$diffKinds`, where `$diff` is a cue diff, a MediaInfo track
 * map, or an NFO file's. A chip filters the diff `scope` names, through `app/diff-view`. `icons` draws each
 * kind's icon, `showEmpty` keeps a kind with no row as a disabled chip that is not pressed, `sameTooltip` says
 * what the unchanged chip shows, and `jumpAction` adds Jump to Cue at the end with
 * `jumpTooltip`. `noun` names a row, and `also` says what else is true of the hidden rows,
 * which the hidden line after the chips reads.
 *
 * @var CueDiff|CompareMap|NfoCompareDiff $diff
 * @var array{scope: string, icons?: bool, showEmpty?: bool, class?: string, sameTooltip?: string, jumpAction?: string, jumpTooltip?: string, noun?: string, also?: string} $diffKinds
 * @var DiffKind $kind
 * @var string $iconHtml A kind's icon, as `Icon` draws it.
 */

$showEmpty = $diffKinds['showEmpty'] ?? true;
$icons = $diffKinds['icons'] ?? true;
$scope = $diffKinds['scope'];
$bare = str_contains($diffKinds['class'] ?? '', 'diff-kinds--bare');
?>
<div class="diff-kinds<?= ($diffKinds['class'] ?? '') !== '' ? ' ' . ViewEscape::escape($diffKinds['class'] ?? '') : '' ?>" role="group" aria-label="Kinds">
    <?php foreach ($diff->kinds as $kind): ?>
        <?php $count = $diff->count($kind->key); ?>
        <?php if ($count === 0 && (!$showEmpty || $kind->onlyWhenFound)) {
            continue;
        } ?>
        <button type="button" class="chip chip--sm chip--wash diff-kind--<?= ViewEscape::escape($kind->tone->value) ?>" aria-pressed="<?= $count === 0 ? 'false' : 'true' ?>"<?= $kind->tooltip !== '' ? ' data-tooltip="' . ViewEscape::escape($kind->tooltip) . '"' : '' ?>
                data-action="diff-view.kind" data-diff-scope="<?= ViewEscape::escape($scope) ?>" data-kind="<?= ViewEscape::escape($kind->key) ?>" data-label="<?= ViewEscape::escape($kind->label) ?>"<?= $count === 0 ? ' disabled' : '' ?>><?= StateDot::html(StateDotTone::Data) ?><?php $iconHtml = $icons ? $kind->iconHtml : ''; ?><?php if ($iconHtml !== ''): ?><?= $iconHtml ?> <?php endif; ?><?= ViewEscape::escape($kind->label) ?> <b class="chip__count"><?= ViewEscape::escape(CountFormatter::format($count)) ?></b></button>
    <?php endforeach; ?>
    <button type="button" class="chip chip--sm chip--wash" aria-pressed="false" data-tooltip="<?= ViewEscape::escape($diffKinds['sameTooltip'] ?? 'Shows every cue, the unchanged ones too') ?>"
            data-action="diff-view.kind" data-diff-scope="<?= ViewEscape::escape($scope) ?>" data-kind="same"><?= ViewEscape::escape($diff->sameLabel) ?> <b class="chip__count"><?= ViewEscape::escape(CountFormatter::format($diff->sameCount)) ?></b></button>
    <?php if (($diffKinds['jumpAction'] ?? '') !== ''): ?>
        <span class="diff-kinds__spacer"></span>
        <button type="button" class="btn btn--xs btn--ghost" data-action="<?= ViewEscape::escape($diffKinds['jumpAction'] ?? '') ?>"<?= ($diffKinds['jumpTooltip'] ?? '') !== '' ? ' data-tooltip="' . ViewEscape::escape($diffKinds['jumpTooltip'] ?? '') . '"' : '' ?>><?= Icon::SubtitleJumpToCue->html() ?> Jump to Cue</button>
    <?php endif; ?>
</div>
<?= HiddenLine::open(strip: !$bare, row: $bare, attributes: ['data-diff-hidden' => $scope, 'data-hidden-noun' => $diffKinds['noun'] ?? 'cue|cues', 'data-hidden-also' => $diffKinds['also'] ?? '']) ?>
    <button type="button" class="btn btn--xs btn--ghost" data-tooltip="Turn every kind on" data-action="diff-view.show-all">Show All</button>
<?= HiddenLine::close() ?>
