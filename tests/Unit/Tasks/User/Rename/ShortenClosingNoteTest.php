<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Tasks\User\Rename\ShortenClosingNote;
use App\Tasks\User\Rename\TitleFolderPlan;
use PHPUnit\Framework\TestCase;

/**
 * The closing sentence of Shorten Long Paths for Windows names at most three folders in each of
 * its lists, the ones that need the most, and says how many there are in all, because the Task
 * Dashboard row, the toast, and a notification show it, and Run Info lists each folder with its
 * files.
 */
final class ShortenClosingNoteTest extends TestCase
{
    /** A run that fails on 212 folders names the three that need the most and counts the rest. */
    public function testManyFoldersToShortenAreNamedThreeAtATime(): void
    {
        $folders = [];
        foreach (range(1, 212) as $index) {
            $folders[sprintf('Show %03d', $index)] = ['loss' => $index % 50, 'enough' => true];
        }
        $folders['Show Needing the Most'] = ['loss' => 70, 'enough' => true];

        $note = ShortenClosingNote::of(false, 400, $folders, []);

        self::assertSame(
            '400 files failed, because their names could not be shortened enough. Shorten the names of 213 folders, such as "Show Needing the Most" by at least 70 characters, "Show 049" by at least 49 characters, and "Show 099" by at least 49 characters; Run Info lists each one.',
            $note,
        );
    }

    /** A few folders are each named, with how much each needs. */
    public function testAFewFoldersToShortenAreEachNamed(): void
    {
        $note = ShortenClosingNote::of(true, 3, ['Show A' => ['loss' => 5, 'enough' => true], 'Show B' => ['loss' => 9, 'enough' => true]], []);

        self::assertSame(
            '3 files would fail, because their names cannot be shortened enough. Shorten the names of the folders "Show B" by at least 9 characters and "Show A" by at least 5 characters.',
            $note,
        );
    }

    /** One folder keeps the sentence it always had. */
    public function testOneFolderToShortenIsNamedAlone(): void
    {
        self::assertSame(
            '1 file failed, because its name could not be shortened enough. Shorten the name of the folder "Show Name" by at least 5 characters.',
            ShortenClosingNote::of(false, 1, ['Show Name' => ['loss' => 5, 'enough' => true]], []),
        );
    }

    /** Folders a shorter name cannot help are named three at a time too. */
    public function testManyFoldersThatCannotMakeRoomAreNamedThreeAtATime(): void
    {
        $folders = [];
        foreach (range(1, 40) as $index) {
            $folders[sprintf('Show %02d', $index)] = ['loss' => $index, 'enough' => false];
        }

        self::assertSame(
            '40 files would fail, because their names cannot be shortened enough. A shorter name does not make enough room on its own for 40 folders, such as "Show 40", "Show 39", and "Show 38", because their file names are too long even with the fewest characters kept; Run Info lists each one.',
            ShortenClosingNote::of(true, 40, $folders, []),
        );
    }

    /** Many renamed title folders are counted, with the three that let the most files fit. */
    public function testManyRenamedTitleFoldersAreNamedThreeAtATime(): void
    {
        $plans = [];
        foreach (range(1, 200) as $index) {
            $plan = new TitleFolderPlan('/media/Series/Title ' . $index, TitleFolderPlan::MOVED, 'Short ' . $index, 'Sonarr');
            $plan->fitted = array_fill(0, $index === 7 ? 9 : 2, 'file.mkv');
            $plans[] = $plan;
        }

        self::assertSame(
            '200 title folders were renamed through Sonarr, such as "Title 7", "Title 1", and "Title 2", which let 407 files of this run fit; Run Info lists each one.',
            ShortenClosingNote::of(false, 0, [], $plans),
        );
    }

    /** Many kept title folders name the most common reason once, and count the others. */
    public function testManyKeptTitleFoldersNameTheirMostCommonReasonOnce(): void
    {
        $plans = [];
        foreach (range(1, 150) as $index) {
            $plans[] = TitleFolderPlan::kept('/media/Series/Title ' . $index, 'its folder name holds no ID that Den reads, so Den could match the shorter folder name to another work');
        }
        $plans[] = TitleFolderPlan::kept('/media/Series/Protected', 'a safety policy protects a file in it');

        self::assertSame(
            '150 title folders keep their names, such as "Title 1", "Title 2", and "Title 3", each because its folder name holds no ID that Den reads, so Den could match the shorter folder name to another work. 1 more title folder keeps its name for another reason. Run Info lists each one.',
            ShortenClosingNote::of(false, 0, [], $plans),
        );
    }

    /** A few title folders keep one sentence each. */
    public function testAFewTitleFoldersKeepOneSentenceEach(): void
    {
        $moved = new TitleFolderPlan('/media/Series/Long Title', TitleFolderPlan::PLANNED, 'Long', 'Sonarr');
        $moved->fitted = ['a.mkv'];

        self::assertSame(
            'The title folder "Long Title" would be renamed to "Long" through Sonarr, which would let 1 file of this run fit. The title folder "Kept" keeps its name, because no Sonarr or Radarr holds its title.',
            ShortenClosingNote::of(true, 0, [], [$moved, TitleFolderPlan::kept('/media/Series/Kept', 'no Sonarr or Radarr holds its title')]),
        );
    }
}
