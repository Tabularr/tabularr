<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\Core\Utils\NameMark;
use App\MediaProcessing\Splitting\LostFramesSentence;
use PHPUnit\Framework\TestCase;

final class LostFramesSentenceTest extends TestCase
{
    public function testTheRowSaysHowManyFramesEachCutLeavesOutAndWhatKeepsThem(): void
    {
        $kept = ' ' . NameMark::of('Exact Cuts') . ' keeps such frames.';

        self::assertSame(
            'The parts leave out about 4 frames before the cut at 22:05.4 and about 1 frame before the cut at 44:10.1, because such a frame cannot be shown without the keyframe that starts the next part.' . $kept,
            LostFramesSentence::ofParts([[0, 0.0], [4, 1325.4], [1, 2650.1]], true),
        );
        self::assertSame(
            'The parts would leave out about 4 frames before the cut at 22:05.4, because such a frame cannot be shown without the keyframe that starts the next part.',
            LostFramesSentence::ofParts([[4, 1325.4]], false, isDryRun: true),
        );
        self::assertSame(
            'The trimmed file leaves out about 4 frames before the mark at 0:32.0, because such a frame cannot be shown without the keyframe after it, which was cut out.' . $kept,
            LostFramesSentence::ofStretches([[4, 32.0], [0, 60.0]], true),
        );
        self::assertNull(LostFramesSentence::ofParts([[0, 0.0], [0, 1325.4]], true));
    }
}
