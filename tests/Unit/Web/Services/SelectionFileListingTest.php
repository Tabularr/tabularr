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

    /**
     * Each title's files group by folder on their own, and the limit counts across every title,
     * so the titles after the limit's first files draw nothing and their files join the count.
     */
    public function testSectionsGroupEachListOnItsOwnAndShareOneLimit(): void
    {
        $first = [];
        for ($index = 1; $index <= 30; $index++) {
            $first[] = ['path' => sprintf('/media/A/E%02d.mkv', $index), 'hidden' => $index === 30];
        }
        $second = [];
        for ($index = 1; $index <= 30; $index++) {
            $second[] = ['path' => sprintf('/media/B/Season 01/E%02d.mkv', $index), 'hidden' => false];
        }
        $third = [['path' => '/media/C/C.mkv', 'hidden' => false]];

        $listing = SelectionFileListing::ofSections([$first, $second, $third], 50);

        self::assertCount(3, $listing['sections']);
        self::assertCount(30, $listing['sections'][0][0]['files']);
        self::assertSame(['name' => 'E30.mkv', 'hidden' => true], $listing['sections'][0][0]['files'][29]);
        self::assertSame('/media/B/Season 01', $listing['sections'][1][0]['folder']);
        self::assertCount(20, $listing['sections'][1][0]['files']);
        self::assertSame([], $listing['sections'][2]);
        self::assertSame(11, $listing['more']);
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
