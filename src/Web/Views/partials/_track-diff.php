<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\Diff\DiffTone;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\MediaInfoCompare\CompareField;
use App\Web\Presenters\MediaInfoCompare\CompareLine;
use App\Web\Presenters\MediaInfoCompare\CompareMap;
use App\Web\Presenters\MediaInfoCompare\CompareRow;
use App\Web\Presenters\MediaInfoCompare\MediaInfoCompareKinds;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;

/**
 * The MediaInfo track map: General, Tags for an audio file and every track, Before beside
 * After, with a field view under each row.
 *
 * Included with `$map` and `$trackDiff`. It draws the shared diff's rows, cells, gone sides,
 * note lines and folds, so `app/diff-view` folds and filters it as it does a cue diff, under
 * `scope` and `key`. A changed row's note line holds a callout in the row's tone. A click on a row's cells, or its toggle, opens its field view. `allFields` offers the
 * stored fields beyond the curated ones, and `allFieldsOff` says why they cannot be read.
 *
 * @var CompareMap $map
 * @var array{scope: string, key: string, allFields: bool, allFieldsOff: string} $trackDiff
 * @var int $index
 * @var CompareRow $row
 * @var CompareField $field
 * @var CompareField $change
 */

/** At most this many changed fields are named on a row's note line. */
$noteChanges = 3;
$lineHtml = static function (?CompareLine $line, CompareRow $row, ?int $number, bool $button): string {
    if ($line === null) {
        return '';
    }
    $details = $line->details === [] ? '' : ' <span class="track-diff__sub parts parts--inline">' . LineParts::html($line->details) . '</span>';
    $flags = '';
    foreach ($line->flags as $flag) {
        $flags .= Badge::html($flag, small: true);
    }

    return '<div class="track-diff__track">'
        . '<span class="track-diff__n">' . ($number === null ? '' : (int) $number) . '</span>'
        . '<span class="track-diff__kind">' . ViewEscape::escape($row->section) . '</span>'
        . '<span class="track-diff__label">' . ViewEscape::escape($line->label !== '' ? $line->label : '—') . $details
        . ($button
            ? '<button type="button" class="btn btn--icon btn--xs btn--quiet track-diff__toggle" aria-expanded="false" aria-label="Fields of ' . ViewEscape::escape($row->section) . '" data-action="diff-view.track">' . Icon::ExpandRow->html() . '</button>'
            : Icon::ExpandRow->html('track-diff__toggle'))
        . '</span>'
        . '<span class="track-diff__flags">' . $flags . '</span>'
        . '</div>';
};
/** A row's note is a callout in the row's tone, and a row with no tone of its own takes the accent. */
$noteTone = static fn(DiffTone $tone): CalloutTone => match ($tone) {
    DiffTone::Danger => CalloutTone::Danger,
    DiffTone::Success => CalloutTone::Success,
    DiffTone::Warning => CalloutTone::Warning,
    DiffTone::Info => CalloutTone::Info,
    DiffTone::Accent, DiffTone::None => CalloutTone::Accent,
};
$changeHtml = static fn(CompareField $change): string => '<span class="track-diff__change"><b>' . ViewEscape::escape($change->label) . '</b> '
    . '<span class="track-diff__from">' . ViewEscape::escape($change->before !== '' ? $change->before : 'None') . '</span> '
    . Icon::ChangedTo->html() . ' '
    . '<span class="track-diff__to">' . ViewEscape::escape($change->after !== '' ? $change->after : 'None') . '</span></span>';

$rows = $map->rows;
$runs = [];
$run = 0;
foreach ($rows as $index => $row) {
    if ($row->isChanged()) {
        continue;
    }
    if ($index === 0 || $rows[$index - 1]->isChanged()) {
        $run++;
    }
    $runs[$index] = $run;
}
?>
<div class="diff-view track-diff" data-diff data-diff-scope="<?= ViewEscape::escape($trackDiff['scope']) ?>" data-diff-key="<?= ViewEscape::escape($trackDiff['key']) ?>" data-fold-noun="<?= ViewEscape::escape($map->foldNoun) ?>" data-fold-rest="<?= ViewEscape::escape($map->trackNoun) ?>">
    <div class="list-head list-head--sm diff-view__head">
        <span>Before (<?= ViewEscape::escape(CountFormatter::withNoun($map->beforeTracks, 'track', 'tracks')) ?>)</span>
        <span>After (<?= ViewEscape::escape(CountFormatter::withNoun($map->afterTracks, 'track', 'tracks')) ?>)</span>
    </div>
    <?php foreach ($rows as $index => $row):
        $number = $row->afterNumber ?? $row->beforeNumber;
        $classes = 'diff-view__row diff-view__row--' . $row->tone->value . ' track-diff__row'
            . ($row->isChanged() ? '' : ' is-same')
            . ($row->before === null ? ' has-gone-before' : '')
            . ($row->after === null ? ' has-gone-after' : '');
        $lastOfRun = isset($runs[$index]) && ($runs[$index + 1] ?? null) !== $runs[$index];
        $reveal = $row->isTrack() ? 'Show track ' . (int) $number : 'Show ' . $row->section;
        $changedFields = count(array_filter($row->fields, static fn(CompareField $field): bool => $field->changed()));
        $named = array_slice($row->changes, 0, $noteChanges);
        $more = count($row->changes) - count($named);
        ?>
        <div class="<?= ViewEscape::escape($classes) ?>" data-pos="<?= (int) $index ?>" data-kind="<?= ViewEscape::escape($row->kind) ?>" data-kinds="<?= ViewEscape::escape($row->kind) ?>"<?= isset($runs[$index]) ? ' data-run="' . (int) $runs[$index] . '"' : '' ?> data-reveal-label="<?= ViewEscape::escape($reveal) ?>"<?= $row->isTrack() ? '' : ' data-fold-name="' . ViewEscape::escape($row->section) . '"' ?>>
            <?php foreach (['before' => $row->before, 'after' => $row->after] as $side => $line): ?>
                <?php if ($line === null): ?>
                    <div class="diff-view__cell is-gone" data-action="diff-view.track"><span class="diff-view__gone<?= $side === 'before' ? ' diff-view__gone--added' : '' ?>"><?= $side === 'before' ? 'Added' : 'Removed' ?></span></div>
                <?php else: ?>
                    <div class="diff-view__cell" data-action="diff-view.track"><?= $lineHtml($line, $row, $side === 'before' ? $row->beforeNumber : $row->afterNumber, $side === 'before' || $row->before === null) ?></div>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php if ($row->changes !== [] && $row->before !== null && $row->after !== null): ?>
                <div class="diff-view__note diff-view__note--tracks">
                    <?= Callout::open($noteTone($row->tone), $row->kind === MediaInfoCompareKinds::MOVED ? Icon::SwapPlaces : Icon::EditItem, small: true, extra: 'diff-view__note-box') ?><span class="diff-view__note-text"><?= $row->kind === MediaInfoCompareKinds::MOVED ? 'Moved' : 'Changed' ?></span>
                    <?php foreach ($named as $change): ?><?= $changeHtml($change) ?><?php endforeach; ?>
                    <?php if ($more > 0): ?><span>and <?= (int) $more ?> more</span><?php endif; ?>
                    <?= Callout::close() ?>
                </div>
            <?php endif; ?>
            <div class="field-diff" hidden>
                <div class="field-diff__bar">
                    <span><?= ViewEscape::escape($changedFields . ' of ' . CountFormatter::withNoun(count($row->fields), 'key field', 'key fields') . ' changed') ?></span>
                    <span class="field-diff__all"<?= $trackDiff['allFieldsOff'] !== '' ? ' data-tooltip="' . ViewEscape::escape($trackDiff['allFieldsOff']) . '"' : '' ?>>
                        <?= ToggleSwitch::html(false, array_filter([
                            'data-action-change' => 'diff-view.fields',
                            'disabled' => $trackDiff['allFields'] && $row->extraFields !== [] ? false : true,
                        ]), 'All fields', small: true) ?>
                    </span>
                </div>
                <table>
                    <thead><tr><th scope="col">Field</th><th scope="col">Before</th><th scope="col">After</th></tr></thead>
                    <tbody>
                        <?php foreach ($row->fields as $field): ?>
                            <tr<?= $field->changed() ? ' class="field-diff__changed"' : '' ?>><th scope="row"><?= ViewEscape::escape($field->label) ?></th><td><?= ViewEscape::escape($field->before) ?></td><td><?= ViewEscape::escape($field->after) ?></td></tr>
                        <?php endforeach; ?>
                        <?php foreach ($row->extraFields as $field): ?>
                            <tr class="field-diff__extra<?= $field->changed() ? ' field-diff__changed' : '' ?>" hidden><th scope="row"><?= ViewEscape::escape($field->label) ?></th><td><?= ViewEscape::escape($field->before) ?></td><td><?= ViewEscape::escape($field->after) ?></td></tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php if ($lastOfRun): ?>
            <div class="diff-view__fold" data-fold="<?= (int) $runs[$index] ?>" hidden>
                <button type="button" class="btn btn--icon btn--xs btn--quiet diff-view__fold-btn" data-action="diff-view.reveal" data-fold="<?= (int) $runs[$index] ?>" data-edge="first"><i class="fa-solid fa-chevron-up" aria-hidden="true"></i></button>
                <span class="diff-view__fold-mid" data-fold-count></span>
                <button type="button" class="btn btn--icon btn--xs btn--quiet diff-view__fold-btn" data-action="diff-view.reveal" data-fold="<?= (int) $runs[$index] ?>" data-edge="last"><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></button>
            </div>
        <?php endif; ?>
    <?php endforeach; ?>
</div>
