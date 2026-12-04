<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cues;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueAligner;
use App\MediaProcessing\Subtitles\Cues\CueAlignment;
use App\MediaProcessing\Subtitles\Cues\CueList;
use PHPUnit\Framework\TestCase;

/** Pairing the cues of two versions of one subtitle with no change list to go by. */
final class CueAlignerTest extends TestCase
{
    public function testUnchangedCuesPairOneToOneInTimeOrder(): void
    {
        $cues = [[1000, 'One'], [3000, 'Two'], [5000, 'Three']];

        self::assertSame([[[0], [0]], [[1], [1]], [[2], [2]]], self::shape(CueAligner::align(self::list($cues), self::list($cues))));
    }

    public function testAWholeFileShiftedFarPastTheTolerancePairsByText(): void
    {
        $before = self::list([[1000, 'Where are the keys?'], [3000, 'On the table.'], [5000, 'They are not there.']]);
        $after = self::list([[3000, 'Where are the keys?'], [5000, 'On the table.'], [7000, 'They are not there.']]);

        self::assertSame([[[0], [0]], [[1], [1]], [[2], [2]]], self::shape(CueAligner::align($before, $after)), 'A two second sync pairs each cue with its own text, not with the cue now at its time.');
    }

    public function testAChangedTextPairsByStartTimeWithinTheTolerance(): void
    {
        $before = self::list([[1000, "l don't think so."], [4000, 'Keep going.']]);
        $after = self::list([[1100, "I don't think so."], [4000, 'Keep going.']]);

        self::assertSame([[[0], [0]], [[1], [1]]], self::shape(CueAligner::align($before, $after)));
    }

    public function testAStartPastTheToleranceWithOtherTextIsARemovalAndAnAddition(): void
    {
        $before = self::list([[1000, 'Synced by Example'], [4000, 'Keep going.']]);
        $after = self::list([[1000 + CueAligner::TOLERANCE_MS + 1, 'A new line'], [4000, 'Keep going.']]);

        self::assertSame([[[0], []], [[], [0]], [[1], [1]]], self::shape(CueAligner::align($before, $after)), 'Removed sorts before added at the same time.');
    }

    public function testACueWhoseTextTheFollowingCuesJoinIntoWasSplit(): void
    {
        $before = self::list([[1000, 'Turn left after the farm, then right at the church.'], [6000, 'Okay.']]);
        $after = self::list([[1000, 'Turn left after the farm,'], [2900, 'then right at the church.'], [6000, 'Okay.']]);

        $alignment = CueAligner::align($before, $after);

        self::assertSame([[[0], [0, 1]], [[1], [2]]], self::shape($alignment));
        self::assertTrue($alignment[0]->isSplit());
    }

    public function testCuesWhoseJoinedTextIsOneCueWereMerged(): void
    {
        $before = self::list([[1000, 'Turn left after the farm,'], [2900, "then right\nat the church."], [6000, 'Okay.']]);
        $after = self::list([[1000, 'Turn left after the farm, then right at the church.'], [6000, 'Okay.']]);

        $alignment = CueAligner::align($before, $after);

        self::assertSame([[[0, 1], [0]], [[2], [1]]], self::shape($alignment), 'Line breaks and case do not stop the join.');
        self::assertTrue($alignment[0]->isMerged());
    }

    public function testAPartialJoinIsATextChangeAndAnAddedCue(): void
    {
        $before = self::list([[1000, 'Turn left after the farm, then right at the church.']]);
        $after = self::list([[1000, 'Turn left after the farm,'], [2900, 'then go straight.']]);

        self::assertSame([[[0], [0]], [[], [1]]], self::shape(CueAligner::align($before, $after)));
    }

    public function testRepeatedTextsPairInOrderAroundAnInsertion(): void
    {
        $before = self::list([[1000, 'Yeah.'], [9000, 'Yeah.'], [20000, 'No.']]);
        $after = self::list([[3000, 'Yeah.'], [6000, 'Hello.'], [11000, 'Yeah.'], [22000, 'No.']]);

        self::assertSame([[[0], [0]], [[], [1]], [[1], [2]], [[2], [3]]], self::shape(CueAligner::align($before, $after)));
    }

    public function testTheNearestStartWinsWhenTwoAreWithinTheTolerance(): void
    {
        $before = self::list([[1000, 'Old one'], [1200, 'Old two']]);
        $after = self::list([[1190, 'New two'], [1010, 'New one']]);

        self::assertSame([[[0], [1]], [[1], [0]]], self::shape(CueAligner::align($before, $after)));
    }

    public function testEmptyListsGiveOnlyRemovalsOrAdditions(): void
    {
        $cues = self::list([[1000, 'One'], [2000, 'Two']]);

        self::assertSame([], CueAligner::align(new CueList([]), new CueList([])));
        self::assertSame([[[0], []], [[1], []]], self::shape(CueAligner::align($cues, new CueList([]))));
        self::assertSame([[[], [0]], [[], [1]]], self::shape(CueAligner::align(new CueList([]), $cues)));
    }

    /**
     * @param list<CueAlignment> $alignment
     * @return list<array{list<int>, list<int>}>
     */
    private static function shape(array $alignment): array
    {
        return array_map(static fn(CueAlignment $group): array => [$group->before, $group->after], $alignment);
    }

    /** @param list<array{int, string}> $cues start and text */
    private static function list(array $cues): CueList
    {
        return new CueList(array_map(
            static fn(array $cue, int $offset): Cue => new Cue($offset + 1, $cue[0], $cue[0] + 1500, $cue[1], $cue[1], false, false, false),
            $cues,
            array_keys($cues),
        ));
    }
}
