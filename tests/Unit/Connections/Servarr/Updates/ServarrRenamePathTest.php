<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Updates;

use App\Connections\Servarr\Updates\ServarrRenamePath;
use PHPUnit\Framework\TestCase;

final class ServarrRenamePathTest extends TestCase
{
    // removeRepeatingYear()

    public function testRemoveRepeatingYearRemovesDuplicate(): void
    {
        self::assertSame(
            'Show Name (2024)',
            ServarrRenamePath::removeRepeatingYear('Show Name (2024) (2024)'),
        );
    }

    public function testRemoveRepeatingYearRemovesTripleDuplicate(): void
    {
        self::assertSame(
            'Show Name (2024)',
            ServarrRenamePath::removeRepeatingYear('Show Name (2024) (2024) (2024)'),
        );
    }

    public function testRemoveRepeatingYearLeavesSingleYearAlone(): void
    {
        self::assertSame('Show Name (2024)', ServarrRenamePath::removeRepeatingYear('Show Name (2024)'));
    }

    public function testRemoveRepeatingYearLeavesNoYearAlone(): void
    {
        self::assertSame('Show Name', ServarrRenamePath::removeRepeatingYear('Show Name'));
    }

    public function testRemoveRepeatingYearDoesNotRemoveDifferentYears(): void
    {
        self::assertSame(
            'Show Name (2024) (2025)',
            ServarrRenamePath::removeRepeatingYear('Show Name (2024) (2025)'),
        );
    }

    // pathMatchesFilter()

    public function testPathMatchesFilterWhenPathsAreEqual(): void
    {
        self::assertTrue(ServarrRenamePath::pathMatchesFilter('Season 01/ep01.mkv', 'Season 01/ep01.mkv'));
    }

    public function testPathMatchesFilterWhenBasenamesMatch(): void
    {
        self::assertTrue(ServarrRenamePath::pathMatchesFilter('Other/Season 01/ep01.mkv', 'Season 01/ep01.mkv'));
    }

    public function testPathMatchesFilterWhenTargetIsSubstring(): void
    {
        self::assertTrue(ServarrRenamePath::pathMatchesFilter('deep/path/Season 01/ep01.mkv', 'Season 01'));
    }

    public function testPathMatchesFilterReturnsFalseForNoMatch(): void
    {
        self::assertFalse(ServarrRenamePath::pathMatchesFilter('Season 01/ep01.mkv', 'Season 02/ep02.mkv'));
    }

    public function testPathMatchesFilterReturnsTrueWhenBasenamesMatchEvenInDifferentDirs(): void
    {
        // Both have basename 'ep01.mkv', so they match
        self::assertTrue(ServarrRenamePath::pathMatchesFilter('Season 01/ep01.mkv', 'Season 02/ep01.mkv'));
    }

    /** A media manager on Windows separates with a backslash, which a Linux basename() keeps. */
    public function testPathMatchesFilterReadsAPathInBackslashesOnEverySystem(): void
    {
        self::assertTrue(ServarrRenamePath::pathMatchesFilter('Season 01\\ep01.mkv', '/media/Show/Season 01/ep01.mkv'));
        self::assertTrue(ServarrRenamePath::pathMatchesFilter('Season 01\\Part 1\\ep01.mkv', '/media/Show/Season 01/Part 1/ep01.mkv'));
        self::assertFalse(ServarrRenamePath::pathMatchesFilter('Season 01\\ep01.mkv', '/media/Show/Season 01/ep02.mkv'));
        self::assertFalse(ServarrRenamePath::pathMatchesFilter('Season 01\\my ep01.mkv', '/media/Show/Season 01/ep01.mkv'));
    }

    /** With a forward slash in it, a path is this system's own, and a backslash on Linux is part of the name. */
    public function testPathMatchesFilterKeepsABackslashThatIsPartOfALinuxName(): void
    {
        self::assertTrue(ServarrRenamePath::pathMatchesFilter('Season 01/AC\\DC.mkv', '/media/Show/Season 01/AC\\DC.mkv'));
        self::assertSame(
            DIRECTORY_SEPARATOR === '\\',
            ServarrRenamePath::pathMatchesFilter('Season 01/AC\\DC.mkv', '/media/Show/Season 01/DC.mkv'),
        );
    }

    // insideTitleFolder()

    public function testAPathInsideTheTitleFolderIsJoinedWithForwardSlashes(): void
    {
        foreach ([true, false] as $windows) {
            self::assertSame('Season 01/E01.mkv', ServarrRenamePath::insideTitleFolder('Season 01/E01.mkv', $windows));
            self::assertSame('Movie (2020)...mkv', ServarrRenamePath::insideTitleFolder('Movie (2020)...mkv', $windows));
            self::assertSame('E01: Pilot.mkv', ServarrRenamePath::insideTitleFolder('E01: Pilot.mkv', $windows));
        }
        self::assertSame('Season 01/E01.mkv', ServarrRenamePath::insideTitleFolder('Season 01\\E01.mkv', true));
    }

    /**
     * SERVARR-RENAME-PATH-SPLITS-BACKSLASH: a backslash separates the parts of a path only on
     * Windows. On Linux it is a character a file or folder name may hold, so a suggestion from a
     * media manager on Linux keeps such a name whole rather than cut it in two.
     */
    public function testABackslashSeparatesPartsOnlyInAWindowsPath(): void
    {
        self::assertSame('AC\\DC (1975)/Season 01/E01.mkv', ServarrRenamePath::insideTitleFolder('AC\\DC (1975)/Season 01/E01.mkv', false));
        self::assertSame('AC/DC (1975)/Season 01/E01.mkv', ServarrRenamePath::insideTitleFolder('AC\\DC (1975)\\Season 01\\E01.mkv', true));
        self::assertTrue(ServarrRenamePath::isPlainFolderName('AC\\DC (1975)', false));
        self::assertFalse(ServarrRenamePath::isPlainFolderName('AC\\DC (1975)', true));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function pathsOutsideTheTitleFolder(): iterable
    {
        foreach ([true, false] as $windows) {
            $system = $windows ? ' on Windows' : ' on Linux';
            yield 'a climb' . $system => ['../../../outside/film.mkv', $windows];
            yield 'a climb in the middle' . $system => ['Season 01/../../film.mkv', $windows];
            yield 'an absolute path' . $system => ['/outside/film.mkv', $windows];
            yield 'a dot part' . $system => ['./film.mkv', $windows];
            yield 'an empty part' . $system => ['Season 01//film.mkv', $windows];
            yield 'a control character' . $system => ["film\nname.mkv", $windows];
            yield 'nothing' . $system => ['', $windows];
        }
        yield 'a climb in backslashes' => ['..\\..\\..\\outside\\film.mkv', true];
        yield 'a drive' => ['C:\\outside\\film.mkv', true];
        yield 'a drive-relative name' => ['C:film.mkv', true];
        yield 'a share' => ['\\\\host\\share\\film.mkv', true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pathsOutsideTheTitleFolder')]
    public function testAPathThatLeavesTheTitleFolderIsRefused(string $suggested, bool $windows): void
    {
        self::assertNull(ServarrRenamePath::insideTitleFolder($suggested, $windows));
    }

    public function testAPlainFolderNameIsOneNameWithNoSeparator(): void
    {
        foreach ([true, false] as $windows) {
            self::assertTrue(ServarrRenamePath::isPlainFolderName('Moone Boy (2012) {tvdb-473779}', $windows));
            self::assertFalse(ServarrRenamePath::isPlainFolderName('../Moone Boy (2012)', $windows));
            self::assertFalse(ServarrRenamePath::isPlainFolderName('Shows/Moone Boy (2012)', $windows));
            self::assertFalse(ServarrRenamePath::isPlainFolderName('..', $windows));
            self::assertFalse(ServarrRenamePath::isPlainFolderName('', $windows));
        }
        self::assertFalse(ServarrRenamePath::isPlainFolderName('Shows\\Moone Boy (2012)', true));
    }
}
