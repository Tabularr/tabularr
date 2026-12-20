<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Web\Presenters\Diff\CueDiff;
use App\Web\Presenters\Diff\CueDiffCue;
use App\Web\Presenters\Diff\CueDiffRow;
use App\Web\Presenters\LongList;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * Every subtitle diff in the app: the Before and After head, one row per group of cues, the
 * note line under each changed row, and a fold over each run of unchanged rows.
 *
 * Included with `$diff` and `$diffView`. `app/diff-view` hides the unchanged runs, draws
 * each fold's reveal buttons and filters by kind, with the state `scope` names, and keeps a
 * fold's reveals under `key`. A context turns on what it allows by naming the action that
 * runs it: `choiceAction` draws Keep, Remove, Undo and Redo, `editAction` draws a pencil on the
 * After cue a person may edit by hand, `teachAction` draws Always Keep and Always Remove,
 * `optionAction` makes a reason a link to its option, and `pickAction` makes a row clickable.
 * Without them the diff is read only. A
 * view that draws a cue diff includes this partial, and `CueDiffMarkupOwnershipTest` holds
 * that. A cue whose row marks words draws the words only its side has as `del` in Before and
 * `ins` in After. A cue the diff marks empty, because it shows nothing, writes Empty in its place.
 * A row whose change labels carry a tooltip, as each rule of Fix says what it did, makes them a
 * note a keyboard reaches and a screen reader reads with the tooltip. A diff of more than
 * `LongList::DIFF_ROWS` rows is written as text, from which the page draws the rows near the screen.
 *
 * @var CueDiff $diff
 * @var array{scope: string, key: string, choiceAction?: string, editAction?: string, teachAction?: string, optionAction?: string, pickAction?: string, class?: string} $diffView
 * @var CueDiffRow $row
 * @var string $side Which side of a row.
 * @var list<CueDiffCue> $cues One side of a row.
 * @var CueDiffCue $cue
 * @var int $lineNumber
 * @var string $line One line of a cue's text.
 * @var string $iconHtml The icon of a row's kind, as `Icon` draws it.
 */

$choiceAction = $diffView['choiceAction'] ?? '';
$editAction = $diffView['editAction'] ?? '';
$teachAction = $diffView['teachAction'] ?? '';
/* The pencil on the After cue a person may edit, which shows on the row's hover and on its own focus. */
$pencilHtml = static fn(CueDiffRow $row): string => $editAction === '' || $row->edit === null ? '' : '<button type="button" class="btn btn--xs btn--icon btn--ghost cue-diff__edit" data-action="' . ViewEscape::escape($editAction)
    . '" data-identity="' . ViewEscape::escape($row->edit->identity) . '" data-edit-text="' . ViewEscape::escape($row->edit->text) . '" data-tooltip="Edit the cue" aria-label="Edit the cue"><i class="fa-solid fa-pencil" aria-hidden="true"></i></button>';
$optionAction = $diffView['optionAction'] ?? '';
$pickAction = $diffView['pickAction'] ?? '';
$markupHtml = static function (string $line): string {
    $parts = preg_split('/(\{[^}]*}|<[^>]+>)/', $line, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
    $html = '';
    foreach ($parts === false ? [$line] : $parts as $part) {
        $tag = str_starts_with($part, '{') || str_starts_with($part, '<');
        $html .= $tag ? '<span class="cue-diff__tag" dir="ltr">' . ViewEscape::escape($part) . '</span>' : ViewEscape::escape($part);
    }

    return $html;
};
$long = $diff->rowCount > LongList::DIFF_ROWS;
/* The lines of each cue of one side, from which the page works out how high a row it never drew is. */
$linesOf = static fn(array $cues): array => array_merge(...array_map(
    static fn(CueDiffCue $cue): array => $cue->words === [] ? $cue->lines : explode("\n", implode('', array_column($cue->words, 'text'))),
    $cues,
));
/* The fold over a run of unchanged rows, which stands after its last row. */
$foldHtml = static fn(int $run): string => '<div class="diff-view__fold" data-fold="' . $run . '" hidden>'
    . '<button type="button" class="btn btn--icon btn--xs btn--quiet diff-view__fold-btn" data-action="diff-view.reveal" data-fold="' . $run . '" data-edge="first"><i class="fa-solid fa-chevron-up" aria-hidden="true"></i></button>'
    . '<span class="diff-view__fold-mid" data-fold-count></span>'
    . '<button type="button" class="btn btn--icon btn--xs btn--quiet diff-view__fold-btn" data-action="diff-view.reveal" data-fold="' . $run . '" data-edge="last"><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></button>'
    . '</div>' . ($long ? LongList::END : '');
$openRun = 0;
?>
<div class="diff-view<?= ($diffView['class'] ?? '') !== '' ? ' ' . ViewEscape::escape($diffView['class'] ?? '') : '' ?><?= $pickAction !== '' ? ' diff-view--pick' : '' ?>" data-diff
     data-diff-scope="<?= ViewEscape::escape($diffView['scope']) ?>" data-diff-key="<?= ViewEscape::escape($diffView['key']) ?>" data-fold-noun="<?= ViewEscape::escape($diff->foldNoun) ?>">
    <div class="list-head list-head--sm diff-view__head" data-list-head>
        <span>Before (<?= ViewEscape::escape(CountFormatter::withNoun($diff->beforeCount, 'cue', 'cues')) ?>)</span>
        <span>After (<?= ViewEscape::escape(CountFormatter::withNoun($diff->afterCount, 'cue', 'cues')) ?>)</span>
    </div>
    <?php if ($long): ?><div data-long-body></div><?php LongList::begin(LongList::DIFF_ROWS, '.cue-diff__x'); ?><?php endif; ?>
    <?php foreach ($diff->each() as $row):
        $classes = 'diff-view__row diff-view__row--' . $row->tone->value
            . ($row->dashed ? ' diff-view__row--dashed' : '')
            . ($row->isChanged() ? '' : ' is-same')
            . ($row->timingOnly ? ' is-timing-only' : '')
            . ($row->choice?->chosen === true ? ' is-chosen' : '')
            . ($row->before === [] ? ' has-gone-before' : '')
            . ($row->after === [] ? ' has-gone-after' : '');
        $offer = $choiceAction !== '' ? ($row->choice?->label() ?? '') : '';
        $teach = $teachAction !== '' ? $row->teach : null;
        ?>
        <?= $openRun !== 0 && $row->run !== $openRun ? $foldHtml($openRun) : '' ?><?php $openRun = $row->run; ?>
        <div class="<?= ViewEscape::escape($classes) ?>" data-pos="<?= (int) $row->pos ?>" data-kind="<?= ViewEscape::escape($row->kind) ?>" data-kinds="<?= ViewEscape::escape(implode(' ', $row->kinds)) ?>"<?= $row->isChanged() ? '' : ' data-run="' . (int) $row->run . '"' ?> data-start="<?= (int) $row->startMs ?>"<?php if ($pickAction !== ''): ?> data-jump="<?= (int) $row->jumpMs ?>" data-top="<?= $row->top ? '1' : '0' ?>" data-action="<?= ViewEscape::escape($pickAction) ?>"<?php endif; ?><?= $long ? LongList::size($linesOf($row->before), $linesOf($row->after)) : '' ?>>
            <?php foreach (['before' => $row->before, 'after' => $row->after] as $side => $cues): ?>
                <?php if ($cues === []): ?>
                    <div class="diff-view__cell is-gone"<?= $side === 'after' ? ' data-edit-cell' : '' ?>><span class="diff-view__gone<?= $side === 'before' ? ' diff-view__gone--added' : '' ?>"><?= $side === 'before' ? 'Added' : 'Removed' ?></span><?= $side === 'after' ? $pencilHtml($row) : '' ?></div>
                    <?php continue; ?>
                <?php endif; ?>
                <div class="diff-view__cell"<?= $side === 'after' ? ' data-edit-cell' : '' ?>>
                    <?php foreach ($cues as $cue): ?>
                        <div class="cue-diff__cue<?= $side === 'after' && $pencilHtml($row) !== '' ? ' has-edit' : '' ?>">
                            <span class="cue-diff__n"><?= (int) $cue->n ?></span>
                            <span class="cue-diff__t"><?= ViewEscape::escape($cue->time) ?><?php if ($cue->hasTiming()): ?><span class="cue-diff__timing"><?php if ($cue->startDeltaMs !== 0): ?><span>Start <?= ViewEscape::escape(sprintf('%+d ms', $cue->startDeltaMs)) ?></span><?php endif; ?><?php if ($cue->endDeltaMs !== 0): ?><span>End <?= ViewEscape::escape(sprintf('%+d ms', $cue->endDeltaMs)) ?></span><?php endif; ?><?php if ($cue->mark !== ''): ?><span class="cue-diff__mark"><?= ViewEscape::escape($cue->mark) ?></span><?php endif; ?></span><?php endif; ?></span>
                            <span class="cue-diff__x<?= $cue->class !== '' ? ' ' . ViewEscape::escape($cue->class) : '' ?>" dir="auto"><?php if ($cue->top): ?><span class="cue-diff__top" role="img" aria-label="Top aligned" data-tooltip="Displayed at the top of the video"><i class="fa-solid fa-arrow-up" aria-hidden="true"></i></span> <?php endif; ?><?php if ($cue->empty): ?><span class="cue-diff__empty">Empty</span><?php elseif ($cue->words !== []): ?><?php foreach ($cue->words as $word): ?><?php foreach (explode("
", $word['text']) as $wordLine => $wordText): ?><?= $wordLine > 0 ? '<br>' : '' ?><?php if ($word['changed'] && trim($wordText) !== ''): ?><?= $side === 'before' ? '<del>' : '<ins>' ?><?= ViewEscape::escape($wordText) ?><?= $side === 'before' ? '</del>' : '</ins>' ?><?php else: ?><?= ViewEscape::escape($wordText) ?><?php endif; ?><?php endforeach; ?><?php endforeach; ?><?php else: ?><?php foreach ($cue->lines as $lineNumber => $line): ?><?= $lineNumber > 0 ? '<br>' : '' ?><?= $cue->markup ? $markupHtml($line) : ViewEscape::escape($line) ?><?php endforeach; ?><?php endif; ?></span><?= $side === 'after' ? $pencilHtml($row) : '' ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
            <?php if ($row->isChanged()): ?>
                <div class="diff-view__note">
                    <?php $iconHtml = $row->iconHtml; ?><?= $iconHtml ?><?php if ($row->labelTooltip !== ''): ?><span class="diff-view__note-text" role="note" tabindex="0" data-tooltip="<?= ViewEscape::escape($row->labelTooltip) ?>" aria-label="<?= ViewEscape::escape($row->label . '. ' . $row->labelTooltip) ?>"><?= ViewEscape::escape($row->label) ?></span><?php else: ?><span class="diff-view__note-text"><?= ViewEscape::escape($row->label) ?></span><?php endif; ?><?php if ($row->reason !== ''): ?><span class="diff-view__note-reason"><?= OptionName::marked($row->reason) ?></span><?php endif; ?>
                    <?php if ($offer !== '' || $teach !== null || $row->notes !== []): ?>
                        <span class="diff-view__note-actions">
                            <?php foreach ($row->notes as $note): ?><?php if ($optionAction !== '' && $note->option !== null): ?><button type="button" class="btn btn--link" data-action="<?= ViewEscape::escape($optionAction) ?>" data-option="<?= ViewEscape::escape($note->option) ?>"><?= ViewEscape::escape($note->label) ?></button><?php else: ?><span><?= ViewEscape::escape($note->label) ?></span><?php endif; ?><?php endforeach; ?>
                            <?php if ($teach !== null): ?><button type="button" class="btn btn--xs btn--ghost" data-action="<?= ViewEscape::escape($teachAction) ?>" data-list="<?= ViewEscape::escape($teach->list) ?>" data-text="<?= ViewEscape::escape($teach->text) ?>" data-tooltip="<?= ViewEscape::escape($teach->tooltip()) ?>"><?= ViewEscape::escape($teach->label()) ?></button><?php endif; ?>
                            <?php if ($offer !== '' && $row->choice !== null): ?><button type="button" class="btn btn--xs btn--ghost" data-action="<?= ViewEscape::escape($choiceAction) ?>" data-identity="<?= ViewEscape::escape($row->choice->identity) ?>" data-choice="<?= ViewEscape::escape($row->choice->sends()) ?>" data-choice-subject="<?= ViewEscape::escape($row->choice->subject) ?>"><?= ViewEscape::escape($offer) ?></button><?php endif; ?>
                        </span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div><?= $long ? LongList::END : '' ?>
    <?php endforeach; ?><?= $openRun !== 0 ? $foldHtml($openRun) : '' ?><?php if ($long): ?><?php LongList::end(); ?><?php endif; ?>
</div>
