<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueHolds;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Fixing\FixProvenance;
use App\MediaProcessing\Subtitles\Fixing\HeldCueSplice;
use App\MediaProcessing\Subtitles\Fixing\TracedCue;
use PHPUnit\Framework\TestCase;

/** The cues a person settled by hand, kept out of a Fix run and put back in its output. */
final class HeldCueSpliceTest extends TestCase
{
    public function testTheRunReadsEveryCueButTheHeldOnes(): void
    {
        $before = self::cues([1000, 2000, 'One.'], [3000, 4000, 'Two.'], [5000, 6000, 'Three.']);
        $held = HeldCueSplice::held($before, new CueHolds([CueHolds::identity($before->cues[1]) => 'Edited.']));

        self::assertSame([1 => 'Edited.'], $held);
        self::assertSame(
            "1\n00:00:01,000 --> 00:00:02,000\nOne.\n\n2\n00:00:05,000 --> 00:00:06,000\nThree.\n\n",
            HeldCueSplice::restText($before, $held),
        );
    }

    /** A hold that names a cue another cue shares names neither for sure, so neither is held. */
    public function testACueWhoseIdentityAnotherSharesIsNotHeld(): void
    {
        $before = self::cues([1000, 2000, 'Same.'], [1000, 2500, 'Same.']);

        self::assertSame([], HeldCueSplice::held($before, new CueHolds([CueHolds::identity($before->cues[0]) => 'Edited.'])));
    }

    /**
     * A fixed cue the run lengthened into a held cue ends where the held cue starts, and one the
     * run moved into it starts where the held cue ends.
     */
    public function testAFixedCueIsCutBackOutOfAHeldCue(): void
    {
        $before = self::cues([1000, 1300, 'Hi.'], [1500, 3000, 'Held.'], [3200, 4000, 'Bye.']);
        $rest = new FixProvenance(
            [new TracedCue(1, 1000, 1300, 'Hi.', [1], []), new TracedCue(2, 3200, 4000, 'Bye.', [2], [])],
            [new TracedCue(1, 1000, 2500, 'Hi.', [1], []), new TracedCue(2, 2800, 4000, 'Bye.', [2], [])],
        );

        $combined = HeldCueSplice::combine($rest, $before, [1 => null], new CueHolds([], [[CueHolds::identity($before->cues[1])]]));

        self::assertSame(
            [[1000, 1500, 'Hi.'], [1500, 3000, 'Held.'], [3000, 4000, 'Bye.']],
            array_map(static fn(TracedCue $cue): array => [$cue->startMs, $cue->endMs, $cue->text], $combined->outputCues),
        );
    }

    /** An overlap the source already had stays, because the cut never goes past the cue's own source. */
    public function testAnOverlapTheSourceHadStays(): void
    {
        $before = self::cues([1000, 2000, 'Talks over.'], [1500, 3000, 'Held.']);
        $rest = new FixProvenance(
            [new TracedCue(1, 1000, 2000, 'Talks over.', [1], [])],
            [new TracedCue(1, 1000, 2600, 'Talks over.', [1], [])],
        );

        $combined = HeldCueSplice::combine($rest, $before, [1 => 'Held.'], new CueHolds([CueHolds::identity($before->cues[1]) => 'Held.']));

        self::assertSame([1000, 2000], [$combined->outputCues[0]->startMs, $combined->outputCues[0]->endMs]);
    }

    /** The cues of one change left out trace to each other, so the preview shows them as one row. */
    public function testTheCuesOfOneChangeLeftOutTraceToEachOther(): void
    {
        $before = self::cues([1000, 1500, 'First.'], [1600, 2000, 'Second.'], [5000, 6000, 'Other.']);
        $change = [CueHolds::identity($before->cues[0]), CueHolds::identity($before->cues[1])];
        $rest = new FixProvenance([new TracedCue(1, 5000, 6000, 'Other.', [1], [])], [new TracedCue(1, 5000, 6000, 'Other.', [1], [])]);

        $combined = HeldCueSplice::combine($rest, $before, [0 => null, 1 => null], new CueHolds([], [$change]));

        self::assertSame([1, 2, 3], array_map(static fn(TracedCue $cue): int => $cue->index, $combined->sourceCues));
        self::assertSame([1, 2], $combined->outputCues[0]->sourceIndexes);
        self::assertSame([1, 2], $combined->outputCues[1]->sourceIndexes);
        self::assertSame([3], $combined->outputCues[2]->sourceIndexes, 'the run\'s own cue is numbered after the held ones');
        self::assertSame(
            "1\n00:00:01,000 --> 00:00:01,500\nFirst.\n\n2\n00:00:01,600 --> 00:00:02,000\nSecond.\n\n3\n00:00:05,000 --> 00:00:06,000\nOther.\n\n",
            HeldCueSplice::srtText($combined),
        );
    }

    /** @param array{int, int, string} ...$cues */
    private static function cues(array ...$cues): CueList
    {
        return new CueList(array_map(
            static fn(array $cue, int $offset): Cue => new Cue($offset + 1, $cue[0], $cue[1], $cue[2], $cue[2], false, false, false),
            $cues,
            array_keys($cues),
        ));
    }
}
