<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cues;

use App\MediaProcessing\Subtitles\Cues\Cue;
use PHPUnit\Framework\TestCase;

final class CueTest extends TestCase
{
    public function testDurationIsEndMinusStart(): void
    {
        self::assertSame(1500, self::cue(1000, 2500)->durationMs());
    }

    public function testDurationOfAnInvertedCueIsZero(): void
    {
        self::assertSame(0, self::cue(3000, 2000)->durationMs());
    }

    private static function cue(int $start, int $end): Cue
    {
        return new Cue(1, $start, $end, 'Hi', 'Hi', false, false, false);
    }
}
