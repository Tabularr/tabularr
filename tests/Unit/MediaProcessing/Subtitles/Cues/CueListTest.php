<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cues;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;
use PHPUnit\Framework\TestCase;

final class CueListTest extends TestCase
{
    public function testAnEmptyListHasNoSpan(): void
    {
        $list = new CueList([]);

        self::assertTrue($list->isEmpty());
        self::assertSame(0, $list->count());
        self::assertNull($list->firstStartMs());
        self::assertNull($list->lastEndMs());
    }

    public function testTheSpanIsReadFromEveryCueNotFromTheEnds(): void
    {
        // Source order is kept, so the earliest start and latest end sit in the middle.
        $list = new CueList([self::cue(1, 5000, 6000), self::cue(2, 1000, 9000), self::cue(3, 3000, 4000)]);

        self::assertFalse($list->isEmpty());
        self::assertSame(3, $list->count());
        self::assertSame(1000, $list->firstStartMs());
        self::assertSame(9000, $list->lastEndMs());
        self::assertSame([1, 2, 3], array_map(static fn(Cue $cue): int => $cue->index, $list->cues));
    }

    private static function cue(int $index, int $start, int $end): Cue
    {
        return new Cue($index, $start, $end, 'x', 'x', false, false, false);
    }
}
