<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Web\Services\SelectionFileListing;
use PHPUnit\Framework\TestCase;

/** The fold that names the files a Delete, Move, or Copy button acts on, grouped by folder. */
final class SelectionFileListingTest extends TestCase
{
    public function testFilesAreGroupedByTheirFolderInPathOrderWithTheirHiddenMark(): void
    {
        $listing = SelectionFileListing::of([
            ['path' => '/media/Show/Season 02/E10.mkv', 'hidden' => false],
            ['path' => '/media/Show/Season 01/E2.mkv', 'hidden' => true],
            ['path' => '/media/Show/Season 01/E1.mkv', 'hidden' => false],
        ]);

        self::assertSame([
            ['folder' => '/media/Show/Season 01', 'files' => [['name' => 'E1.mkv', 'hidden' => false], ['name' => 'E2.mkv', 'hidden' => true]]],
            ['folder' => '/media/Show/Season 02', 'files' => [['name' => 'E10.mkv', 'hidden' => false]]],
        ], $listing['groups']);
        self::assertSame(0, $listing['more']);
    }

    public function testALongListShowsItsFirstEntriesAndCountsTheRest(): void
    {
        $entries = [];
        for ($index = 1; $index <= 60; $index++) {
            $entries[] = ['path' => sprintf('/media/Show/E%02d.mkv', $index), 'hidden' => false];
        }
        $listing = SelectionFileListing::of($entries, 50);

        self::assertCount(50, $listing['groups'][0]['files']);
        self::assertSame('E50.mkv', $listing['groups'][0]['files'][49]['name']);
        self::assertSame(10, $listing['more']);
    }

    public function testTheHiddenSentenceSaysHowManyFilesTheFiltersHideAndOfWhatKind(): void
    {
        $paths = [];
        for ($index = 1; $index <= 12; $index++) {
            $paths[] = "/media/Show/E{$index}.mkv";
        }
        for ($index = 1; $index <= 30; $index++) {
            $paths[] = "/media/Show/E{$index}.en.srt";
        }
        for ($index = 1; $index <= 9; $index++) {
            $paths[] = "/media/Show/E{$index}.nfo";
        }

        self::assertSame(
            'The 5 folders also hold 51 files the filters hide, 12 of them videos, 30 subtitles, and 9 other files.',
            SelectionFileListing::hiddenSentence(5, SelectionFileListing::kindCounts($paths)),
        );
        self::assertSame('The folder also holds 3 files the filters hide, all of them videos.', SelectionFileListing::hiddenSentence(1, SelectionFileListing::kindCounts(['/a/1.mkv', '/a/2.mp4', '/a/3.avi'])));
        self::assertSame('The folder also holds 1 file the filters hide, a subtitle.', SelectionFileListing::hiddenSentence(1, ['subtitle' => 1]));
        self::assertSame('The 2 folders also hold 2 files the filters hide, 1 of them a video and 1 an image.', SelectionFileListing::hiddenSentence(2, SelectionFileListing::kindCounts(['/a/1.mkv', '/b/poster.jpg'])));
        self::assertSame('', SelectionFileListing::hiddenSentence(2, []));
    }
}
