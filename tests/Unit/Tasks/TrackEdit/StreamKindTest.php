<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Tasks\TrackEdit\StreamKind;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see StreamKind::ordered}. The canonical video to audio to text ordering the track
 * editor lays streams out in. Both the membership and the order matter.
 */
final class StreamKindTest extends TestCase
{
    public function testOrderedIsVideoThenAudioThenText(): void
    {
        self::assertSame(
            [StreamKind::Video, StreamKind::Audio, StreamKind::Text],
            StreamKind::ordered(),
        );
    }

    public function testOrderedCoversEveryCaseExactlyOnce(): void
    {
        self::assertEqualsCanonicalizing(StreamKind::cases(), StreamKind::ordered());
    }
}
