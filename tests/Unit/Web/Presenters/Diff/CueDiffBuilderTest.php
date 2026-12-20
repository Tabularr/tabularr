<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters\Diff;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\Web\Presenters\Diff\CueDiffBuilder;
use App\Web\Presenters\Diff\CueDiffGroup;
use App\Web\Presenters\Diff\CueDiffRow;
use App\Web\Presenters\Diff\DiffKind;
use App\Web\Presenters\Diff\DiffTone;
use PHPUnit\Framework\TestCase;

/** One row shape from two cue lists and a feature's groups. */
final class CueDiffBuilderTest extends TestCase
{
    public function testUnchangedRowsFoldIntoRunsAndEachChangedRowCountsEachKindOnce(): void
    {
        $before = self::list([[1, 1000, 'A'], [2, 2000, 'B'], [3, 3000, 'C'], [4, 4000, 'D'], [5, 5000, 'E']]);
        $after = self::list([[1, 1000, 'A'], [2, 2000, 'B C'], [3, 4000, 'D'], [4, 5000, 'E']]);

        $diff = CueDiffBuilder::build($before, $after, [
            new CueDiffGroup([0], [0]),
            new CueDiffGroup([1, 2], [1], ['merged', 'rewritten', 'merged']),
            new CueDiffGroup([3], [2]),
            new CueDiffGroup([4], [3]),
        ], self::kinds());

        self::assertSame(['same', 'merged', 'same', 'same'], array_map(static fn(CueDiffRow $row): string => $row->kind, $diff->rows));
        self::assertSame([1, 0, 2, 2], array_map(static fn(CueDiffRow $row): int => $row->run, $diff->rows));
        self::assertSame(['merged', 'rewritten'], $diff->rows[1]->kinds);
        self::assertSame(['merged' => 1, 'rewritten' => 1], $diff->counts);
        self::assertSame([3, 1], [$diff->sameCount, $diff->changedCount()]);
        self::assertSame([5, 4], [$diff->beforeCount, $diff->afterCount]);
        self::assertSame(DiffTone::Accent, $diff->rows[1]->tone);
        self::assertSame('Merged, Rewritten', $diff->rows[1]->label, 'The kinds name the row when the feature gives no label.');
        self::assertSame([2, 3], array_map(static fn($cue): int => $cue->n, $diff->rows[1]->before));
    }

    public function testACueIsFormattedOnceWithItsTimeLinesClassesAndRaisedPosition(): void
    {
        $cue = new Cue(7, 3_723_045, 3_724_000, "Two\nlines", '{\an8}<i>Two</i>\Nlines', true, true, false);

        $plain = CueDiffBuilder::build(new CueList([$cue]), new CueList([]), [new CueDiffGroup([0], [], ['removed'])], self::kinds());
        $markup = CueDiffBuilder::build(new CueList([$cue]), new CueList([]), [new CueDiffGroup([0], [], ['removed'])], self::kinds(), markup: true);

        $shown = $plain->rows[0]->before[0];
        self::assertSame(['01:02:03,045', ['Two', 'lines'], 'is-italic is-sound', true, false], [$shown->time, $shown->lines, $shown->class, $shown->top, $shown->markup]);
        $raw = $markup->rows[0]->before[0];
        self::assertSame([['{\an8}<i>Two</i>', 'lines'], '', false, true], [$raw->lines, $raw->class, $raw->top, $raw->markup], 'A markup cue shows its tags, not a marker.');
        self::assertSame(DiffTone::Danger, $plain->rows[0]->tone);
        self::assertSame([], $plain->rows[0]->after);
    }

    public function testTimingIsMeasuredOnlyWhenAskedAndOnlyForTheSameText(): void
    {
        $before = self::list([[1, 1000, 'Same'], [2, 5000, 'Old']]);
        $after = self::list([[1, 1250, 'Same'], [2, 5100, 'New']]);
        $groups = [new CueDiffGroup([0], [0], ['retimed']), new CueDiffGroup([1], [1], ['rewritten'])];

        $untimed = CueDiffBuilder::build($before, $after, $groups, self::kinds());
        $timed = CueDiffBuilder::build($before, $after, $groups, self::kinds(), timing: true);

        self::assertFalse($untimed->rows[0]->after[0]->hasTiming(), 'A Clean or Convert row never shows a millisecond shift.');
        self::assertSame([250, 250], [$timed->rows[0]->after[0]->startDeltaMs, $timed->rows[0]->after[0]->endDeltaMs]);
        self::assertTrue($timed->rows[0]->timingOnly);
        self::assertFalse($timed->rows[1]->after[0]->hasTiming(), 'Rewritten text is not measured against its source.');
        self::assertFalse($timed->rows[1]->timingOnly);
    }

    public function testAReferenceMeasuresEveryAfterCueAndOnlyAnUnchangedRowIsTimingOnly(): void
    {
        $fixed = self::list([[1, 1000, 'One'], [2, 5000, 'Two']]);
        $boxes = self::list([[1, 800, 'One'], [2, 4800, 'Two']]);

        $diff = CueDiffBuilder::build($fixed, $boxes, [
            new CueDiffGroup([0], [0], ['bridged'], afterMarks: [0 => 'Bridged']),
            new CueDiffGroup([1], [1]),
        ], self::kinds(), timing: true, reference: $fixed);

        self::assertSame([-200, 'Bridged'], [$diff->rows[0]->after[0]->startDeltaMs, $diff->rows[0]->after[0]->mark]);
        self::assertFalse($diff->rows[0]->timingOnly, 'A changed row is never timing only.');
        self::assertTrue($diff->rows[1]->timingOnly);
        self::assertSame(1, $diff->timingOnly);
        $named = $diff->withSame('Timing only', 'cue with cover timing only|cues with cover timing only');
        self::assertSame(['Timing only', 'cue with cover timing only|cues with cover timing only'], [$named->sameLabel, $named->foldNoun]);
        self::assertEquals($diff->rows, $named->rows);
    }

    public function testARowSeeksToItsFirstSourceCueAndJumpsToItsMiddle(): void
    {
        $diff = CueDiffBuilder::build(
            self::list([[1, 2000, 'Source']]),
            self::list([[1, 1800, 'Source'], [2, 9000, 'Added']]),
            [new CueDiffGroup([0], [0]), new CueDiffGroup([], [1], ['added'])],
            self::kinds(),
        );

        self::assertSame([2000, 2450], [$diff->rows[0]->startMs, $diff->rows[0]->jumpMs]);
        self::assertSame([9000, 9450], [$diff->rows[1]->startMs, $diff->rows[1]->jumpMs], 'An added row has only its After cue.');
        self::assertSame(DiffTone::Success, $diff->rows[1]->tone);
    }

    /** @param list<array{int, int, string}> $rows index, start and text */
    private static function list(array $rows): CueList
    {
        return new CueList(array_map(static fn(array $row): Cue => new Cue($row[0], $row[1], $row[1] + 900, $row[2], $row[2], false, false, false), $rows));
    }

    /** @return list<DiffKind> */
    private static function kinds(): array
    {
        return [
            new DiffKind('merged', 'Merged', DiffTone::Accent),
            new DiffKind('rewritten', 'Rewritten', DiffTone::Accent),
            new DiffKind('retimed', 'Retimed', DiffTone::Accent),
            new DiffKind('removed', 'Removed', DiffTone::Danger),
            new DiffKind('added', 'Added', DiffTone::Success),
            new DiffKind('bridged', 'Bridged', DiffTone::Info),
        ];
    }
}
