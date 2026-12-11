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
    /** A Keep choice of a line number is a kept line, and any other choice is none a sync applies. */
    public function testReadsTheKeepChoicesOfLines(): void
    {
        self::assertSame([4, 135], SpeechKeptLines::linesOf(['line:135' => 'keep', 'line:4' => 'keep']));
        self::assertSame([], SpeechKeptLines::linesOf([]));
        self::assertNull(SpeechKeptLines::linesOf(['line:4' => 'remove']));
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
        self::assertSame([5], SpeechKeptLines::applied($change, $cues, false, [3])->takenOut(6));
        self::assertSame($change, SpeechKeptLines::applied($change, $cues, false, []));
    }
}
