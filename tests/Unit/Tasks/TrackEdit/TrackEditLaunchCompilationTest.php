<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Core\Utils\NameMark;
use App\Tasks\TrackEdit\TrackEditLaunchCompilation;
use PHPUnit\Framework\TestCase;

final class TrackEditLaunchCompilationTest extends TestCase
{
    public function testNoSkippedFileHasNoSummary(): void
    {
        self::assertSame('', (new TrackEditLaunchCompilation(['version' => 2, 'entries' => []]))->summary());
    }

    public function testTheSummaryLeadsWithTheRemovedTracks(): void
    {
        $skip = ['media_file_id' => 1, 'path' => 'D:/a.mkv', 'reason' => 'No audio track matches.'];

        self::assertSame('The presets remove 1 track of 1 file.', (new TrackEditLaunchCompilation(['version' => 2, 'entries' => []], [], [], 1, 1))->summary());
        self::assertSame('The presets remove 1,200 tracks of 300 files. 1 file is skipped by its presets.', (new TrackEditLaunchCompilation(['version' => 2, 'entries' => []], [$skip], [], 1200, 300))->summary());
    }

    public function testTheSummaryCountsTheSkippedFiles(): void
    {
        $skip = ['media_file_id' => 1, 'path' => 'D:/a.mkv', 'reason' => 'No audio track matches Tracks to Keep, so the file is skipped.'];

        self::assertSame('1 file is skipped by its presets.', (new TrackEditLaunchCompilation(['version' => 2, 'entries' => []], [$skip]))->summary());
        self::assertSame('2 files are skipped by their presets.', (new TrackEditLaunchCompilation(['version' => 2, 'entries' => []], [$skip, $skip]))->summary());
    }

    public function testTheSummaryCountsTheFilesTracksToKeepLeaves(): void
    {
        $left = static fn(int $id): array => ['media_file_id' => $id, 'path' => 'D:/a.mkv', 'reason' => 'The title has no original language on record.'];
        $plan = ['version' => 2, 'entries' => []];

        self::assertSame(
            NameMark::fromStars('*Tracks to Keep* leaves 1 file as it is, because its title has no original language on record.'),
            (new TrackEditLaunchCompilation($plan, [], [$left(1), $left(1)]))->summary(),
            'A file whose audio and subtitles are both left is one file.',
        );
        self::assertSame(
            NameMark::fromStars('1 file is skipped by its presets. *Tracks to Keep* leaves 2 files as they are, because their titles have no original language on record.'),
            (new TrackEditLaunchCompilation($plan, [$left(3)], [$left(1), $left(2)]))->summary(),
        );
    }
}
