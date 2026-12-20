<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use PHPUnit\Framework\TestCase;

final class VideoSubtitlesTest extends TestCase
{
    /** Every episode is named, those of a gap and of two seasons included. */
    public function testTheEpisodeCodeNamesEveryEpisode(): void
    {
        self::assertSame('S01E04', self::video([[1, 4]])->episodeCode());
        self::assertSame('S01E01-E02', self::video([[1, 2], [1, 1]])->episodeCode());
        self::assertSame('S02E18, E20', self::video([[2, 18], [2, 20]])->episodeCode());
        self::assertSame('S01E04, E06', self::video([[1, 4], [1, 6]])->episodeCode());
        self::assertSame('S01E24, S02E01', self::video([[1, 24], [2, 1]])->episodeCode());
        self::assertSame('S2009E01', self::video([[2009, 1]])->episodeCode());
        self::assertSame('E05', self::video([[null, 5]])->episodeCode());
        self::assertSame('', self::video([])->episodeCode());
    }

    public function testTheFileNameComesFromThePath(): void
    {
        self::assertSame('Show - S01E04.mkv', self::video([[1, 4]])->fileName());
    }

    /** @param list<array{int|null, int}> $episodes */
    private static function video(array $episodes): VideoSubtitles
    {
        return new VideoSubtitles(4, '/tv/Show/Show - S01E04.mkv', 'Show', $episodes, '', null, new SourceFingerprint(1, 2), []);
    }
}
