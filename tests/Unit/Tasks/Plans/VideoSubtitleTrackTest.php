<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\Tasks\Plans\VideoSubtitleTrack;
use PHPUnit\Framework\TestCase;

final class VideoSubtitleTrackTest extends TestCase
{
    public function testATrackKeepsItsIdentityAndItsLineChoices(): void
    {
        $track = new VideoSubtitleTrack(4, '555', ['10000:abc' => 'keep']);

        self::assertSame(4, $track->streamOrder);
        self::assertSame('555', $track->uniqueId);
        self::assertSame(['10000:abc' => 'keep'], $track->lineOverrides);
    }
}
