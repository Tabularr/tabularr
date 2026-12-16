<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Speech;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Speech\SpeechKeptLines;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncPart;
use PHPUnit\Framework\TestCase;

final class SpeechKeptLinesTest extends TestCase
{
    /** A Keep choice of a line number is a kept line, a Remove choice a line taken out, and a choice of anything else none a sync applies. */
    public function testReadsTheKeepAndRemoveChoicesOfLines(): void
    {
        self::assertSame([4, 135], SpeechKeptLines::linesOf(['line:135' => 'keep', 'line:4' => 'keep']));
        self::assertSame([], SpeechKeptLines::linesOf([]));
        self::assertSame([], SpeechKeptLines::linesOf(['line:4' => 'remove']));
        self::assertSame([4], SpeechKeptLines::takenOutOf(['line:4' => 'remove', 'line:7' => 'keep']));
        self::assertNull(SpeechKeptLines::linesOf(['1000:abc' => 'keep']));
        self::assertNull(SpeechKeptLines::linesOf(['line:0' => 'keep']));
        self::assertSame('line:135', SpeechKeptLines::identity(135));
    }

    /** Keep Every Line keeps each line the change takes out, and a list keeps only its lines. */
    public function testKeepsEveryLineOrTheLinesListed(): void
    {
        $change = SubtitleSyncChange::inParts([SubtitleSyncPart::range(1, 2, 1.0, -500), SubtitleSyncPart::range(4, 4, 1.0, -500), SubtitleSyncPart::range(6, null, 1.0, -500)])->getValue();
        $cues = array_map(static fn(int $i): Cue => new Cue($i, $i * 4_000, $i * 4_000 + 2_000, 'Line', 'Line', false, false, false), range(0, 5));

        self::assertSame([], SpeechKeptLines::applied($change, $cues, true, [])->takenOut(6));
        self::assertSame([5], SpeechKeptLines::applied($change, $cues, true, [], [5])->takenOut(6), 'A line a person took out stays out while Keep Every Line is on.');
        self::assertSame([5], SpeechKeptLines::applied($change, $cues, false, [3])->takenOut(6));
        self::assertSame($change, SpeechKeptLines::applied($change, $cues, false, []));
    }

    /**
     * A line the sync would end at or before the start of the video is taken out by the change,
     * as Basic Sync takes it out, so Keep Every Line keeps it at the start for its own length,
     * after the line it holds there before it,
     * a person keeps it one by one with Keep Every Line off, and takes it out one by one with it on.
     */
    public function testKeepsALineTheSyncWouldEndBeforeTheStartAtTheStartForItsOwnLength(): void
    {
        $change = SubtitleSyncChange::inParts([SubtitleSyncPart::everyLine(1.0, -1_130)])->getValue();
        $cues = [
            new Cue(0, 1_000, 1_020, 'OP', 'OP', false, false, false),
            new Cue(1, 500, 1_100, 'Hey!', 'Hey!', false, false, false),
            new Cue(2, 5_000, 7_000, 'Line', 'Line', false, false, false),
        ];

        self::assertSame([1, 2], $change->takenOutOf(SpeechKeptLines::spans($cues)));
        self::assertNull($change->cueTimes(1_000, 1_020, 1), 'Basic Sync takes out a line that ends before the start.');

        $every = SpeechKeptLines::applied($change, $cues, true, []);
        self::assertSame([0, 20], $every->cueTimes(1_000, 1_020, 1));
        self::assertSame([0, 20], $every->cueTimes(1_000, 1_020, 1, hundredths: true));
        self::assertSame([20, 620], $every->cueTimes(500, 1_100, 2));
        self::assertSame([3_870, 5_870], $every->cueTimes(5_000, 7_000, 3));
        self::assertSame([], $every->takenOutOf(SpeechKeptLines::spans($cues)));

        $off = SpeechKeptLines::applied($change, $cues, false, []);
        self::assertNull($off->cueTimes(1_000, 1_020, 1));
        self::assertNull($off->cueTimes(500, 1_100, 2));

        $one = SpeechKeptLines::applied($change, $cues, false, [2]);
        self::assertNull($one->cueTimes(1_000, 1_020, 1));
        self::assertSame([0, 600], $one->cueTimes(500, 1_100, 2));

        $allButOne = SpeechKeptLines::applied($change, $cues, true, [], [1]);
        self::assertNull($allButOne->cueTimes(1_000, 1_020, 1));
        self::assertSame([0, 600], $allButOne->cueTimes(500, 1_100, 2));
        self::assertSame([1], $allButOne->takenOutOf(SpeechKeptLines::spans($cues)));
    }
}
