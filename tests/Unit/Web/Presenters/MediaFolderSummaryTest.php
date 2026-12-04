<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\MediaFolderSummary;
use App\Web\Repositories\MediaComparisonFile;
use App\Web\Repositories\MediaComparisonTrack;
use PHPUnit\Framework\TestCase;

/**
 * A folder sums its files' size and runtime, spans their air dates, names the video and audio
 * most of them share, and carries a volume only when every file falls in the same one.
 */
final class MediaFolderSummaryTest extends TestCase
{
    public function testASeasonFolderSumsItsFilesAndCarriesItsVolume(): void
    {
        $files = [
            self::file(1, 1, '2022-03-04', 'HEVC 1080p', [self::audio('EN', 'EAC3 5.1', true), self::audio('JA', 'AAC 2.0')]),
            self::file(2, 1, '2022-02-18 21:00:00', 'HEVC 1080p', [self::audio('EN', 'EAC3 5.1', true)]),
            self::file(3, 1, '', 'AVC 1080p', [self::audio('EN', 'AAC 2.0', true)]),
        ];

        $summary = MediaFolderSummary::fromFiles('/tv/Example/Season 01', $files);

        self::assertSame(3, $summary->fileCount);
        self::assertSame(600, $summary->size);
        self::assertSame(3 * 1500.0, $summary->duration);
        self::assertSame(1, $summary->volume);
        self::assertSame('2022-02-18', $summary->airedFrom);
        self::assertSame('2022-03-04', $summary->airedTo);
        self::assertSame('HEVC 1080p', $summary->video);
        // `EN EAC3 5.1 +1` and the same track alone count as one value.
        self::assertSame('EN EAC3 5.1', $summary->audio);
    }

    /** The title folder spans its seasons, so it carries no volume. */
    public function testAFolderAcrossVolumesHasNone(): void
    {
        $summary = MediaFolderSummary::fromFiles('/tv/Example', [self::file(1, 1, '', '', []), self::file(2, 2, '', '', [])]);

        self::assertNull($summary->volume);
        self::assertSame('', $summary->airedFrom);
        self::assertSame('', $summary->video);
        self::assertSame('', $summary->audio);
    }

    public function testTheVolumesOwnTextIsAddedAfterward(): void
    {
        $summary = MediaFolderSummary::fromFiles('/tv/Example/Season 01', [self::file(1, 1, '', '', [])])
            ->withVolumeText('Season One', 'Where it begins.');

        self::assertSame('Season One', $summary->volumeName);
        self::assertSame('Where it begins.', $summary->volumeSummary);
        self::assertSame(1, $summary->volume);
        self::assertSame('/tv/Example/Season 01', $summary->path);
    }

    /** @param list<MediaComparisonTrack> $audio */
    private static function file(int $id, ?int $volume, string $aired, string $video, array $audio): MediaComparisonFile
    {
        $tracks = $video !== '' ? [new MediaComparisonTrack(MediaComparisonTrack::VIDEO, '', $video, '', true, false)] : [];

        return new MediaComparisonFile($id, '/f' . $id . '.mkv', 'f' . $id . '.mkv', 200, 0, $volume, [], $aired, 1500.0, null, '', [...$tracks, ...$audio]);
    }

    private static function audio(string $language, string $format, bool $default = false): MediaComparisonTrack
    {
        return new MediaComparisonTrack(MediaComparisonTrack::AUDIO, $language, $format, '', $default, false);
    }
}
