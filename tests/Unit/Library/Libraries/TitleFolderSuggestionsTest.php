<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Libraries;

use App\Library\Extensions\FileTypeService;
use App\Library\Libraries\TitleFolderSuggestions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnmanicuredFamily;
use UnmanicuredFixtures;

require_once __DIR__ . '/../../../Support/Unmanicured/unmanicured-fixtures.php';

/**
 * The suggestion rules of docs/LIBRARY_SCAN_CONTRACT.md "Title folder exceptions": a folder's
 * layout of media folders names the depth its titles sit at, and a folder that reads as the
 * path's setting suggests nothing.
 */
final class TitleFolderSuggestionsTest extends TestCase
{
    /**
     * The two common layouts: shows directly under Kids and films two folders under Collections.
     */
    public function testThePlanExamplesAreSuggested(): void
    {
        $directories = [
            'Show A/Season 1',
            'Show B/Season 01',
            'Show B/Specials',
            'Kids/Kid One/Season 1',
            'Kids/Kid Two/Season 2',
            'Kids/Kid Two/Extras',
            'Collections/Star Wars/A New Hope (1977)',
            'Collections/Star Wars/Empire (1980)/Featurettes',
            'Collections/Star Wars/Empire (1980)',
            'Collections/Alien/Alien (1979)',
            'Collections/Alien/Aliens (1986)',
        ];

        self::assertSame(['Kids' => 1, 'Collections' => 2], TitleFolderSuggestions::suggest($directories, 1));
    }

    /** A show or a film whose media sits in it or its companion folders is one title. */
    public function testAFolderOfOneTitleSuggestsThisFolderOnADeeperPath(): void
    {
        $directories = [
            'Film (2000)',
            'Film (2000)/Featurettes',
            'Show/Season 1',
            'Show/Specials',
            'Album/CD1',
            'Album/Disc 2',
            'Movies/Film A (2001)',
            'Movies/Film B (2002)',
        ];

        self::assertSame(['Film (2000)' => 0, 'Show' => 0, 'Album' => 0], TitleFolderSuggestions::suggest($directories, 2));
    }

    /**
     * A layout that names no one depth suggests nothing: one plain folder, which is a season
     * pack inside a show folder, media beside plain folders, and plain folders read at
     * different depths.
     *
     * @param list<string> $directories
     */
    #[DataProvider('ambiguousLayouts')]
    public function testAnAmbiguousLayoutSuggestsNothing(array $directories): void
    {
        self::assertSame([], TitleFolderSuggestions::suggest($directories, 1));
    }

    /** @return array<string, array{list<string>}> */
    public static function ambiguousLayouts(): array
    {
        return [
            'one plain folder' => [['Show/Show.S01.1080p-GROUP']],
            'media beside plain folders' => [['Show', 'Show/Bonus', 'Show/Other Disc Set']],
            'a companion beside plain folders' => [['Kids/Extras', 'Kids/Kid One', 'Kids/Kid Two']],
            'plain folders at two depths' => [['Mixed/Film A', 'Mixed/Saga/Part One Film', 'Mixed/Saga/Part Two Film']],
        ];
    }

    /** A folder read at the path's own setting suggests nothing, so a tidy library has no suggestions. */
    public function testAFolderAtThePathSettingIsNoSuggestion(): void
    {
        $directories = ['Artist/Album One', 'Artist/Album Two/CD1', 'Artist/Album Two/CD2', 'Other Artist/Album'];

        self::assertSame([], TitleFolderSuggestions::suggest($directories, 2));
    }

    /** The depth stops at Two Folders Down, the deepest option, and media in the path itself is skipped. */
    public function testTheDepthStopsAtTheDeepestOption(): void
    {
        $three = ['Deep/A/A1/x', 'Deep/A/A1/y', 'Deep/A/A2/x', 'Deep/A/A2/y', 'Deep/B/B1/x', 'Deep/B/B1/y', 'Deep/B/B2/x', 'Deep/B/B2/y'];
        $four = array_map(static fn(string $directory): string => str_replace('Deep/', 'Deeper/', $directory) . '/1', $three);
        $four = [...$four, ...array_map(static fn(string $directory): string => str_replace('/1', '/2', $directory), $four)];

        self::assertSame(['Deep' => 3], TitleFolderSuggestions::suggest(['', ...$three, ...$four], 1));
    }

    /** Two folders whose names differ only in letter case are two folders. */
    public function testFoldersKeepTheirOwnSpelling(): void
    {
        self::assertSame(
            ['Kids' => 1, 'kids' => 1],
            TitleFolderSuggestions::suggest(['Kids/A', 'Kids/B', 'kids/C', 'kids/D'], 1),
        );
    }

    /**
     * Every unmanicured family at its own setting. Only the discography folder, which holds
     * album folders, reads differently.
     */
    public function testTheUnmanicuredFamiliesSuggestOnlyTheDiscography(): void
    {
        $suggested = [];
        foreach (UnmanicuredFixtures::families() as $family) {
            foreach (TitleFolderSuggestions::suggest(self::mediaDirectories($family), $family->titleDepth) as $folder => $depth) {
                $suggested[] = $family->key . ' ' . $folder . ' ' . $depth;
            }
        }

        self::assertSame([
            'F8b Artist.Discography.320kbps-GROUP 1',
            'F11 Artist.Discography.320kbps-GROUP 1',
        ], $suggested);
    }

    /**
     * Every unmanicured family set one folder too deep, the inverse case. Each title folder
     * suggests This Folder, and the discography reads as the path's setting.
     */
    public function testTheUnmanicuredFamiliesReadTooDeepSuggestThisFolder(): void
    {
        foreach (UnmanicuredFixtures::families() as $family) {
            if ($family->titleDepth !== 1) {
                continue;
            }
            $directories = self::mediaDirectories($family);
            $folders = [];
            foreach ($directories as $directory) {
                if ($directory !== '') {
                    $folders[explode('/', $directory)[0]] = 0;
                }
            }
            unset($folders['Artist.Discography.320kbps-GROUP']);

            self::assertSame($folders, TitleFolderSuggestions::suggest($directories, 2), $family->key);
        }
    }

    /**
     * The folders of a family that hold primary media, as the index reads them.
     *
     * @return list<string>
     */
    private static function mediaDirectories(UnmanicuredFamily $family): array
    {
        $directories = [];
        foreach ($family->files as $file) {
            if (FileTypeService::isPrimaryMediaExtension(pathinfo($file->path, PATHINFO_EXTENSION))) {
                $directory = dirname($file->path);
                $directories[$directory === '.' ? '' : $directory] = true;
            }
        }

        return array_map('strval', array_keys($directories));
    }
}
