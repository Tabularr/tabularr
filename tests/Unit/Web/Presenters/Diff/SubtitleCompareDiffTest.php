<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters\Diff;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\Web\Presenters\Diff\CueDiffRow;
use App\Web\Presenters\Diff\DiffKind;
use App\Web\Presenters\Diff\DiffTone;
use App\Web\Presenters\Diff\SubtitleCompareDiff;
use PHPUnit\Framework\TestCase;

/** What the subtitle compare says about each pair of cues: its kinds, its marks and its note. */
final class SubtitleCompareDiffTest extends TestCase
{
    public function testTheKindsListInChipOrderWithTheirTones(): void
    {
        $kinds = SubtitleCompareDiff::kinds();

        self::assertSame(['removed', 'added', 'text', 'retimed', 'restyled', 'split', 'merged'], array_map(static fn(DiffKind $kind): string => $kind->key, $kinds));
        self::assertSame(['Removed', 'Added', 'Text changed', 'Retimed', 'Restyled', 'Split', 'Merged'], array_map(static fn(DiffKind $kind): string => $kind->label, $kinds));
        self::assertSame([DiffTone::Danger, DiffTone::Success], [$kinds[0]->tone, $kinds[1]->tone]);
        self::assertSame([DiffTone::Accent], array_values(array_unique(array_map(static fn(DiffKind $kind): DiffTone => $kind->tone, array_slice($kinds, 2)), SORT_REGULAR)));
    }

    public function testAChangedWordIsMarkedOnEachSide(): void
    {
        $diff = SubtitleCompareDiff::build(self::list([[1000, "l don't think so."]]), self::list([[1000, "I don't think so."]]));

        $row = $diff->rows[0];
        self::assertSame(['text'], $row->kinds);
        self::assertSame('Text changed', $row->label);
        self::assertSame([['text' => 'l', 'changed' => true], ['text' => " don't think so.", 'changed' => false]], $row->before[0]->words);
        self::assertSame([['text' => 'I', 'changed' => true], ['text' => " don't think so.", 'changed' => false]], $row->after[0]->words);
        self::assertSame('', $row->reason);
    }

    public function testARetimedCueSaysHowItMovedAndShowsTheShiftUnderItsTime(): void
    {
        $before = self::list([[1000, 'Hand me the map.', 2500]]);
        $after = self::list([[1000, 'Hand me the map.', 2920]]);

        $row = SubtitleCompareDiff::build($before, $after)->rows[0];

        self::assertSame(['retimed'], $row->kinds);
        self::assertSame('ends 420 ms later', $row->reason);
        self::assertSame([0, 420], [$row->after[0]->startDeltaMs, $row->after[0]->endDeltaMs]);
        self::assertSame([], $row->after[0]->words, 'Same words are not marked.');
    }

    public function testAShiftedCueReadsMovedInSeconds(): void
    {
        $row = SubtitleCompareDiff::build(self::list([[1000, 'Run.', 2000]]), self::list([[3500, 'Run.', 4500]]))->rows[0];

        self::assertSame('moved 2.5 s later', $row->reason);
        self::assertSame([2500, 2500], [$row->after[0]->startDeltaMs, $row->after[0]->endDeltaMs]);
    }

    public function testAChangedTextThatAlsoMovedNamesBothAndStillShowsTheShift(): void
    {
        $row = SubtitleCompareDiff::build(self::list([[1000, 'We have to leave now..', 2000]]), self::list([[1100, 'We have to leave now...', 2000]]))->rows[0];

        self::assertSame(['text', 'retimed'], $row->kinds);
        self::assertSame('Text changed, Retimed', $row->label);
        self::assertSame('starts 100 ms later', $row->reason);
        self::assertSame(100, $row->after[0]->startDeltaMs);
    }

    public function testRemovedItalicsAreRestyledAndDrawnWithTheirTags(): void
    {
        $before = new CueList([new Cue(1, 1000, 2000, 'The storm is coming.', '<i>The storm is coming.</i>', true, false, false)]);
        $after = new CueList([new Cue(1, 1000, 2000, 'The storm is coming.', 'The storm is coming.', false, false, false)]);

        $row = SubtitleCompareDiff::build($before, $after)->rows[0];

        self::assertSame(['restyled'], $row->kinds);
        self::assertSame('italics removed', $row->reason);
        self::assertTrue($row->before[0]->markup, 'The tags that changed are shown.');
        self::assertSame(['<i>The storm is coming.</i>'], $row->before[0]->lines);
    }

    public function testNewLineBreaksAloneAreRestyledWithoutTags(): void
    {
        $before = self::list([[1000, 'We should go before it gets dark.']]);
        $after = self::list([[1000, "We should go\nbefore it gets dark."]]);

        $row = SubtitleCompareDiff::build($before, $after)->rows[0];

        self::assertSame(['restyled'], $row->kinds);
        self::assertSame('line breaks changed', $row->reason);
        self::assertFalse($row->after[0]->markup);
        self::assertSame(['We should go', 'before it gets dark.'], $row->after[0]->lines);
    }

    public function testSplitMergedRemovedAndAddedRowsAndTheirCounts(): void
    {
        $before = self::list([[1000, 'Synced by Example'], [5000, 'Turn left after the farm, then right at the church.'], [9000, 'One,'], [9800, 'two.'], [12000, 'Same.']]);
        $after = self::list([[5000, 'Turn left after the farm,'], [6900, 'then right at the church.'], [9000, 'One, two.'], [12000, 'Same.'], [15000, 'New.']]);

        $diff = SubtitleCompareDiff::build($before, $after);

        self::assertSame(['removed', 'split', 'merged', CueDiffRow::SAME, 'added'], array_map(static fn(CueDiffRow $row): string => $row->kind, $diff->rows));
        self::assertSame('into 2 cues', $diff->rows[1]->reason);
        self::assertSame('2 cues into one', $diff->rows[2]->reason);
        self::assertSame(['removed' => 1, 'split' => 1, 'merged' => 1, 'added' => 1], $diff->counts);
        self::assertSame([5, 5, 1], [$diff->beforeCount, $diff->afterCount, $diff->sameCount]);
        self::assertSame([0, 0], [$diff->rows[1]->after[1]->startDeltaMs, $diff->rows[1]->after[1]->endDeltaMs], 'A split part is not measured against anything.');
    }

    /** @param list<array{0: int, 1: string, 2?: int}> $cues start, text and end */
    private static function list(array $cues): CueList
    {
        return new CueList(array_map(
            static fn(array $cue, int $offset): Cue => new Cue($offset + 1, $cue[0], $cue[2] ?? $cue[0] + 1500, $cue[1], $cue[1], false, false, false),
            $cues,
            array_keys($cues),
        ));
    }
}
