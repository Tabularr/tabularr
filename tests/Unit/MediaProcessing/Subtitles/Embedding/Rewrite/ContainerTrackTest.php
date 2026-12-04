<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Embedding\Rewrite;

use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerTrack;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackKind;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackProperties;
use PHPUnit\Framework\TestCase;

final class ContainerTrackTest extends TestCase
{
    public function testOnlyASubtitleTrackIsASubtitle(): void
    {
        $this->assertTrue(self::track(TrackKind::Subtitles)->isSubtitle());
        $this->assertFalse(self::track(TrackKind::Audio)->isSubtitle());
        $this->assertFalse(self::track(TrackKind::Chapters)->isSubtitle());
    }

    public function testTheLabelNamesKindIndexAndCodec(): void
    {
        $this->assertSame('subtitles track 3 (S_TEXT/UTF8)', self::track(TrackKind::Subtitles)->describe());
    }

    private static function track(TrackKind $kind): ContainerTrack
    {
        return new ContainerTrack(3, $kind, 'S_TEXT/UTF8', '1', 'eng', new TrackProperties());
    }
}
