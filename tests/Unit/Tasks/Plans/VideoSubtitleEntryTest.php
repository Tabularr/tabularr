<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\Tasks\Plans\VideoSubtitleEntry;
use App\Tasks\Plans\VideoSubtitleTrack;
use PHPUnit\Framework\TestCase;

final class VideoSubtitleEntryTest extends TestCase
{
    public function testTheEntryTargetsItsVideoAndFindsItsTracksByStreamOrder(): void
    {
        $english = new VideoSubtitleTrack(2, '333', []);
        $spanish = new VideoSubtitleTrack(3, null, ['10000:abc' => 'remove']);
        $entry = new VideoSubtitleEntry(12, '/tv/Show/S01E04.mkv', 1000, 1_790_000_000, [$english, $spanish]);

        self::assertSame('/tv/Show/S01E04.mkv', $entry->targetPath());
        self::assertTrue($entry->fingerprint()->equals(new SourceFingerprint(1000, 1_790_000_000)));
        self::assertSame($english, $entry->tracks[0]);
        self::assertSame($spanish, $entry->tracks[1]);
        self::assertCount(2, $entry->tracks);
    }
}
