<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Timing;

use App\MediaProcessing\Subtitles\Cues\CueFactory;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Fixing\CueAnalyzer;
use App\MediaProcessing\Subtitles\Timing\SpeechJoins;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncPart;
use PHPUnit\Framework\TestCase;

/**
 * A line the search placed in the part on the wrong side of a join moves to the part beside it
 * when that puts the parts in order, and other lines that cross stay where the search put them.
 */
final class SpeechJoinsTest extends TestCase
{
    /**
     * Four lines a part keeps in place, then a minute of the subtitle the video lacks: the join
     * put line 5, the last line before the gap, in the later part, which moved it 45 seconds back
     * before line 1, so the retimer could not write the lines in order. In the earlier part it
     * lands right, between line 4 and line 6.
     */
    public function testALineTheJoinPlacedOneLineTooEarlyMovesToThePartBeforeIt(): void
    {
        $cues = self::cues([10, 20, 30, 40, 50, 150, 160, 170]);

        $parts = SpeechJoins::inOrder([new SubtitleSyncPart([1, 2, 3, 4], 1.0, 0), new SubtitleSyncPart([5, 6, 7, 8], 1.0, -45_000)], $cues, []);

        self::assertSame([[1, 2, 3, 4, 5], [6, 7, 8]], array_map(static fn(SubtitleSyncPart $part): array => $part->lines, $parts));
    }

    /**
     * The first line of the earlier part's stretch landed after the later part's first line, and
     * moved to the later part it lands before every line of that part in order.
     */
    public function testALineTheJoinPlacedOneLineTooLateMovesToThePartAfterIt(): void
    {
        $cues = self::cues([10, 20, 30, 35, 140, 150, 160, 170]);

        $parts = SpeechJoins::inOrder([new SubtitleSyncPart([1, 2, 3, 4, 5], 1.0, 0), new SubtitleSyncPart([6, 7, 8], 1.0, -100_000)], $cues, []);

        self::assertSame([[1, 2, 3, 4], [5, 6, 7, 8]], array_map(static fn(SubtitleSyncPart $part): array => $part->lines, $parts));
    }

    /**
     * Lines of a scene the video lacks that the later part took in land before the earlier part's
     * last lines under either part, so no move puts the parts in order and they stay.
     */
    public function testLinesThatNoMovePutsInOrderStay(): void
    {
        $cues = self::cues([10, 20, 30, 40, 50, 60, 100, 110, 160, 170, 180, 190]);
        $given = [new SubtitleSyncPart([1, 2, 3, 4, 5, 6], 1.0, 0), new SubtitleSyncPart([7, 8, 9, 10, 11, 12], 1.0, -100_000)];

        $parts = SpeechJoins::inOrder($given, $cues, []);

        self::assertSame([[1, 2, 3, 4, 5, 6], [7, 8, 9, 10, 11, 12]], array_map(static fn(SubtitleSyncPart $part): array => $part->lines, $parts));
    }

    /** Two parts on either side of a disc break exchange no line, because each belongs to its own disc. */
    public function testNoLineMovesAcrossADiscBreak(): void
    {
        $cues = self::cues([10, 20, 30, 40, 50, 150, 160, 170]);

        $parts = SpeechJoins::inOrder([new SubtitleSyncPart([1, 2, 3, 4], 1.0, 0), new SubtitleSyncPart([5, 6, 7, 8], 1.0, -45_000)], $cues, [5]);

        self::assertSame([[1, 2, 3, 4], [5, 6, 7, 8]], array_map(static fn(SubtitleSyncPart $part): array => $part->lines, $parts));
    }

    /**
     * A line crosses when, under its part, it starts before a line of another part that the file
     * lists above it: line 6 lands at 25 s and line 7 at 35 s, both before line 4 at 40 s, while
     * line 8 lands at 45 s, after it. Line 5 is in no part and counts for nothing.
     */
    public function testCountsTheLinesThatStartBeforeALineOfAnotherPartListedAboveThem(): void
    {
        $change = SubtitleSyncChange::inParts([new SubtitleSyncPart([1, 2, 3, 4], 1.0, 0), new SubtitleSyncPart([6, 7, 8], 1.0, -35_000)])->getValue();

        self::assertSame(2, SpeechJoins::crossingLines($change, self::cues([10, 20, 30, 40, 50, 60, 70, 80])));
    }

    /**
     * With parts whose lines are scattered through the file, each line is held against the
     * latest line so far of every other part: line 2 starts before line 1, line 4 before line 3,
     * and line 6 before lines 3 and 5, while a line that starts before an earlier line of its own
     * part, as line 6 does before line 4, does not cross for that.
     */
    public function testHoldsEachLineAgainstTheLatestLineOfEveryOtherPart(): void
    {
        $change = SubtitleSyncChange::inParts([new SubtitleSyncPart([1, 4, 6], 1.0, 0), new SubtitleSyncPart([2, 5], 1.0, 0), new SubtitleSyncPart([3], 1.0, 0)])->getValue();

        self::assertSame(3, SpeechJoins::crossingLines($change, self::cues([100, 50, 120, 110, 130, 105])));
    }

    /** Lines in the order of the file under their parts cross nowhere. */
    public function testPartsInOrderCrossNowhere(): void
    {
        $change = SubtitleSyncChange::inParts([new SubtitleSyncPart([1, 2, 3], 1.0, 0), new SubtitleSyncPart([4, 5, 6], 1.0, -10_000)])->getValue();

        self::assertSame(0, SpeechJoins::crossingLines($change, self::cues([10, 20, 30, 50, 60, 70])));
    }

    /**
     * One cue of two seconds at each of the times.
     *
     * @param list<int> $seconds
     */
    private static function cues(array $seconds): CueList
    {
        $factory = new CueFactory(new CueAnalyzer());
        $cues = [];
        foreach ($seconds as $i => $second) {
            $cues[] = $factory->create($i, $second * 1000, $second * 1000 + 2000, 'Line ' . ($i + 1));
        }

        return new CueList($cues);
    }
}
