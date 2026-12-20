<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\Web\Presenters\Diff\CueDiff;
use App\Web\Presenters\Diff\CueDiffBuilder;
use App\Web\Presenters\Diff\CueDiffChoice;
use App\Web\Presenters\Diff\CueDiffGroup;
use App\Web\Presenters\Diff\CueDiffNote;
use App\Web\Presenters\Diff\DiffKind;
use App\Web\Presenters\Diff\DiffTone;
use App\Web\Presenters\LongList;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The shared cue diff: a changed row's note line under both columns, its controls only where
 * the context turns them on, and the placeholders of a side with no cue.
 */
final class CueDiffViewTest extends TestCase
{
    public function testTheNoteLineCarriesTheIconLabelReasonAndTheControlsAtItsEnd(): void
    {
        $html = $this->render(['scope' => 'subtitle-step', 'key' => 'a', 'choiceAction' => 'subtitles.step-line', 'optionAction' => 'subtitles.fix-option']);

        self::assertMatchesRegularExpression(
            '#<div class="diff-view__note">\s*<i class="fa-solid fa-trash"[^>]*></i><span class="diff-view__note-text">Removed</span><span class="diff-view__note-reason">An ad.</span>\s*'
            . '<span class="diff-view__note-actions">\s*<button type="button" class="btn btn--link" data-action="subtitles.fix-option" data-option="purge">Purge Ads</button>\s*'
            . '<button type="button" class="btn btn--xs btn--ghost" data-action="subtitles.step-line" data-identity="id-0" data-choice="keep" data-choice-subject="[^"]*">Keep</button>#',
            $html,
        );
        self::assertStringContainsString('class="diff-view__row diff-view__row--danger has-gone-after"', $html);
        self::assertStringContainsString('data-diff-scope="subtitle-step" data-diff-key="a" data-fold-noun="unchanged cue|unchanged cues"', $html);
    }

    public function testWithNoActionsTheDiffIsReadOnly(): void
    {
        $html = $this->render(['scope' => 'compare', 'key' => '41:42']);

        self::assertStringNotContainsString('btn--link', $html, 'No reason links to an option.');
        self::assertStringNotContainsString('btn--ghost', $html, 'No row offers Keep, Remove or Undo.');
        self::assertStringContainsString('<span>Purge Ads</span>', $html, 'A reason without its option link is plain text.');
        self::assertStringNotContainsString('data-action="subtitles.', $html);
        self::assertStringNotContainsString('diff-view--pick', $html);
        self::assertStringContainsString('data-action="diff-view.reveal"', $html);
    }

    public function testAGoneSideSaysWhichAndAMarkupCueSetsItsTagsApart(): void
    {
        $html = $this->render(['scope' => 'compare', 'key' => 'k', 'pickAction' => 'compare.pick']);

        self::assertStringContainsString('<span class="diff-view__gone">Removed</span>', $html);
        self::assertStringContainsString('<span class="diff-view__gone diff-view__gone--added">Added</span>', $html);
        self::assertStringContainsString('<span class="cue-diff__tag" dir="ltr">&lt;b&gt;</span>Bold<span class="cue-diff__tag" dir="ltr">&lt;/b&gt;</span>', $html);
        self::assertStringContainsString('data-action="compare.pick"', $html);
        self::assertStringContainsString('Before (3 cues)', $html);
        self::assertStringContainsString('After (3 cues)', $html);
        self::assertSame(1, substr_count($html, 'class="diff-view__fold"'), 'One fold closes the one run of unchanged rows.');
    }

    /**
     * A Before cue that shows nothing writes Empty where its text would be, muted and italic as
     * the After side writes Removed, and keeps its number and time.
     */
    public function testABeforeCueThatShowsNothingWritesEmpty(): void
    {
        $before = new CueList([new Cue(8, 1000, 1900, '', '<i> </i>', false, false, false)]);
        $diff = CueDiffBuilder::build($before, new CueList([]), [new CueDiffGroup([0], [], ['removed'])], [new DiffKind('removed', 'Removed', DiffTone::Danger)], markEmpty: true);
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/_cue-diff.php', ['diff' => $diff, 'diffView' => ['scope' => 'subtitle-step', 'key' => 'e']]);

        self::assertMatchesRegularExpression('#<span class="cue-diff__n">8</span>.*<span class="cue-diff__x" dir="auto"><span class="cue-diff__empty">Empty</span></span>#s', $html);
        self::assertStringContainsString('<span class="diff-view__gone">Removed</span>', $html);
        self::assertStringNotContainsString('cue-diff__empty', $this->render(['scope' => 'compare', 'key' => 'k']), 'A diff that does not ask for it writes no Empty.');
    }

    /** An unchanged cue that shows nothing, such as a position tag alone, writes Empty on both sides. */
    public function testAnUnchangedCueThatShowsNothingWritesEmptyOnBothSides(): void
    {
        $cues = new CueList([new Cue(33, 1000, 1900, '', '{\\an8}', false, false, false)]);
        $diff = CueDiffBuilder::build($cues, $cues, [new CueDiffGroup([0], [0], [])], [], markEmpty: true);
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/_cue-diff.php', ['diff' => $diff, 'diffView' => ['scope' => 'subtitle-step', 'key' => 'e']]);

        self::assertSame(2, substr_count($html, '<span class="cue-diff__empty">Empty</span>'));
    }

    /** A row's change labels with a tooltip are a note a keyboard reaches and a screen reader reads with the tooltip. */
    public function testTheChangeLabelsCarryTheirTooltip(): void
    {
        $cue = new Cue(176, 1000, 1900, 'Yes?', '<i>Yes?', true, false, false);
        $closed = new Cue(176, 1000, 1900, 'Yes?', '<i>Yes?</i>', true, false, false);
        $sentence = 'Repair Text Errors closed an italic tag the cue opened and never closed.';
        $diff = CueDiffBuilder::build(new CueList([$cue]), new CueList([$closed]), [new CueDiffGroup([0], [0], ['rewritten'], labelTooltip: $sentence)], [new DiffKind('rewritten', 'Rewritten', DiffTone::Info)]);
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/_cue-diff.php', ['diff' => $diff, 'diffView' => ['scope' => 'subtitle-step', 'key' => 't']]);

        self::assertStringContainsString('<span class="diff-view__note-text" role="note" tabindex="0" data-tooltip="' . $sentence . '" aria-label="Rewritten. ' . $sentence . '">Rewritten</span>', $html);
        self::assertStringContainsString('<span class="diff-view__note-text">Removed</span>', $this->render(['scope' => 'compare', 'key' => 'k']), 'A row with no tooltip keeps its plain labels.');
    }

    /** A diff past the length the page draws whole is written as text, with the same rows and folds. */
    public function testALongDiffIsWrittenAsTextWithEveryRowAndFold(): void
    {
        $cues = $groups = [];
        for ($at = 0; $at <= LongList::DIFF_ROWS; $at++) {
            $cues[] = new Cue($at + 1, $at * 1000, $at * 1000 + 900, 'Cue ' . $at . "\nmore", 'Cue ' . $at . "\nmore", false, false, false);
            $groups[] = new CueDiffGroup([$at], [$at], $at % 5 === 0 ? ['rewritten'] : []);
        }
        $list = new CueList($cues);
        $diff = static fn(int $rows): CueDiff => CueDiffBuilder::build($list, $list, array_slice($groups, 0, $rows), [new DiffKind('rewritten', 'Rewritten', DiffTone::Info)]);
        $view = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $render = static fn(int $rows): string => $view->render('partials/_cue-diff.php', ['diff' => $diff($rows), 'diffView' => ['scope' => 'compare', 'key' => 'k']]);

        $short = $render(LongList::DIFF_ROWS);
        $long = $render(LongList::DIFF_ROWS + 1);

        self::assertStringNotContainsString('data-long-list', $short);
        self::assertSame(LongList::DIFF_ROWS, substr_count($short, 'data-pos="'));
        self::assertSame(intdiv(LongList::DIFF_ROWS, 5), substr_count($short, '<div class="diff-view__fold"'));
        self::assertStringContainsString('<div data-long-body></div><script nonce="" type="text/plain" data-long-list="' . LongList::DIFF_ROWS . '"', $long);
        self::assertSame(LongList::DIFF_ROWS + 1, substr_count($long, 'data-pos="'));
        self::assertSame(intdiv(LongList::DIFF_ROWS, 5), preg_match_all('#data-fold="\d+" hidden>#', $long));
        self::assertStringContainsString('data-size="5 4|5 4"', $long, 'The page works the height of a row it never drew out from its lines.');
    }

    /** @param array<string, string> $diffView */
    private function render(array $diffView): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/_cue-diff.php', ['diff' => self::diff(), 'diffView' => $diffView]);
    }

    /** A removed ad, an added cue, and an unchanged cue with markup. */
    private static function diff(): CueDiff
    {
        $cue = static fn(int $n, int $start, string $text): Cue => new Cue($n, $start, $start + 900, strip_tags($text), $text, false, false, false);
        $before = new CueList([$cue(1, 1000, 'Ad'), $cue(2, 5000, '<b>Bold</b>'), $cue(3, 7000, 'Last')]);
        $after = new CueList([$cue(1, 3000, 'New'), $cue(2, 5000, '<b>Bold</b>'), $cue(3, 7000, 'Last')]);

        return CueDiffBuilder::build($before, $after, [
            new CueDiffGroup([0], [], ['removed'], reason: 'An ad.', notes: [new CueDiffNote('Purge Ads', 'purge')], choice: new CueDiffChoice('id-0', CueDiffChoice::KEEP, false)),
            new CueDiffGroup([], [0], ['added']),
            new CueDiffGroup([1], [1]),
            new CueDiffGroup([2], [2]),
        ], [
            new DiffKind('removed', 'Removed', DiffTone::Danger, '<i class="fa-solid fa-trash" aria-hidden="true"></i>'),
            new DiffKind('added', 'Added', DiffTone::Success),
        ], markup: true);
    }
}
