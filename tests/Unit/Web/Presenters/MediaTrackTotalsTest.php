<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\LanguageUtils;
use App\Web\Presenters\MediaTrackTotals;
use App\Web\Repositories\MediaComparisonFile;
use App\Web\Repositories\MediaComparisonTrack;
use PHPUnit\Framework\TestCase;

/**
 * A folder's totals count the files that carry each track, once per file, put the tracks most
 * files share first, and mark a track fewer files carry than the folder holds.
 */
final class MediaTrackTotalsTest extends TestCase
{
    public function testTracksAreCountedOncePerFileAndTheRareOnesMarked(): void
    {
        $hevc = new MediaComparisonTrack(MediaComparisonTrack::VIDEO, '', 'HEVC 1080p', '', true, false);
        $avc = new MediaComparisonTrack(MediaComparisonTrack::VIDEO, '', 'AVC 1080p', '', true, false);
        $english = new MediaComparisonTrack(MediaComparisonTrack::AUDIO, 'EN', 'EAC3 5.1', '', true, false);
        $japanese = new MediaComparisonTrack(MediaComparisonTrack::AUDIO, 'JA', 'AAC 2.0', '', false, false);
        $files = [
            self::file(1, [$hevc, $english, $english]),
            self::file(2, [$hevc, $english, $japanese]),
            self::file(3, [$avc, $english]),
        ];

        $totals = MediaTrackTotals::build($files, new LanguageUtils());

        self::assertSame(3, $totals->fileCount);
        self::assertSame(
            [
                ['audio', 'EN', 'EAC3 5.1', 3, 3, false],
                ['video', '', 'HEVC 1080p', 2, 2, true],
                ['video', '', 'AVC 1080p', 1, 1, true],
                ['audio', 'JA', 'AAC 2.0', 1, 0, true],
            ],
            array_map(static fn(array $row): array => [$row['kind'], $row['language'], $row['format'], $row['files'], $row['defaultIn'], $row['odd']], $totals->rows),
        );
        self::assertSame('Audio', $totals->rows[0]['kindLabel']);
        self::assertSame('English', $totals->rows[0]['languageName']);
        self::assertSame('', $totals->rows[1]['languageName']);
    }

    /** A selection's totals add a row per release group; a folder's leave them out. */
    public function testReleaseGroupsAreRowsWhenAsked(): void
    {
        $hevc = new MediaComparisonTrack(MediaComparisonTrack::VIDEO, '', 'HEVC 1080p', '', true, false);
        $files = [
            self::file(1, [$hevc], 'NTb'),
            self::file(2, [$hevc], 'NTb'),
            self::file(3, [$hevc], 'FLUX'),
            self::file(4, [$hevc]),
        ];

        $withGroups = MediaTrackTotals::build($files, new LanguageUtils(), withReleaseGroups: true);
        $withoutGroups = MediaTrackTotals::build($files, new LanguageUtils());

        self::assertSame(
            [
                ['video', 'HEVC 1080p', 4, false],
                [MediaTrackTotals::RELEASE_GROUP, 'NTb', 2, true],
                [MediaTrackTotals::RELEASE_GROUP, 'FLUX', 1, true],
            ],
            array_map(static fn(array $row): array => [$row['kind'], $row['format'], $row['files'], $row['odd']], $withGroups->rows),
        );
        self::assertSame('Release group', $withGroups->rows[1]['kindLabel']);
        self::assertSame(['video'], array_column($withoutGroups->rows, 'kind'));
    }

    public function testNoFilesHaveNoRows(): void
    {
        $totals = MediaTrackTotals::build([], new LanguageUtils());

        self::assertSame(0, $totals->fileCount);
        self::assertSame([], $totals->rows);
    }

    /** @param list<MediaComparisonTrack> $tracks */
    private static function file(int $id, array $tracks, string $releaseGroup = ''): MediaComparisonFile
    {
        return new MediaComparisonFile($id, '/f' . $id . '.mkv', 'f' . $id . '.mkv', 1, 0, 1, [], '', null, null, $releaseGroup, $tracks);
    }
}
