<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use PHPUnit\Framework\TestCase;

final class VideoSubtitlesTest extends TestCase
{
    public function testTheEpisodeCodeKeepsTheSeason(): void
    {
        self::assertSame('S01E04', self::video(1, [4])->episodeCode());
        self::assertSame('S01E01-E02', self::video(1, [2, 1])->episodeCode());
        self::assertSame('S2009E01', self::video(2009, [1])->episodeCode());
        self::assertSame('E05', self::video(null, [5])->episodeCode());
        self::assertSame('', self::video(null, [])->episodeCode());
    }

    public function testTheFileNameComesFromThePath(): void
    {
        self::assertSame('Show - S01E04.mkv', self::video(1, [4])->fileName());
    }

    /** @param list<int> $episodes */
    private static function video(?int $season, array $episodes): VideoSubtitles
    {
        return new VideoSubtitles(4, '/tv/Show/Show - S01E04.mkv', 'Show', $season, $episodes, '', null, new SourceFingerprint(1, 2), []);
    }
}
