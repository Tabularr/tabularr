<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\FixReason;
use App\MediaProcessing\Subtitles\Fixing\FixStep;
use App\MediaProcessing\Subtitles\Fixing\TracedCue;
use PHPUnit\Framework\TestCase;

final class TracedCueTest extends TestCase
{
    public function testItHoldsWhatItWasGiven(): void
    {
        $step = new FixStep(FixReason::FastLinesMerged, FixStep::STRUCTURE);
        $cue = new TracedCue(3, 1000, 2500, "- Wait.\n- Who?", [4, 5], [$step]);

        self::assertSame(3, $cue->index);
        self::assertSame(1000, $cue->startMs);
        self::assertSame(2500, $cue->endMs);
        self::assertSame("- Wait.\n- Who?", $cue->text);
        self::assertSame([4, 5], $cue->sourceIndexes);
        self::assertSame([$step], $cue->steps);
    }
}
