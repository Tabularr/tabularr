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
        self::assertSame('Season 01/E01.mkv', ServarrRenamePath::insideTitleFolder('Season 01/E01.mkv'));
        self::assertSame('Season 01/E01.mkv', ServarrRenamePath::insideTitleFolder('Season 01\\E01.mkv'));
        self::assertSame('Movie (2020)...mkv', ServarrRenamePath::insideTitleFolder('Movie (2020)...mkv'));
        self::assertSame('E01: Pilot.mkv', ServarrRenamePath::insideTitleFolder('E01: Pilot.mkv'));
    }

    /** @return iterable<string, array{string}> */
    public static function pathsOutsideTheTitleFolder(): iterable
    {
        yield 'a climb' => ['../../../outside/film.mkv'];
        yield 'a climb in backslashes' => ['..\\..\\..\\outside\\film.mkv'];
        yield 'a climb in the middle' => ['Season 01/../../film.mkv'];
        yield 'an absolute path' => ['/outside/film.mkv'];
        yield 'a drive' => ['C:\\outside\\film.mkv'];
        yield 'a drive-relative name' => ['C:film.mkv'];
        yield 'a share' => ['\\\\host\\share\\film.mkv'];
        yield 'a dot part' => ['./film.mkv'];
        yield 'an empty part' => ['Season 01//film.mkv'];
        yield 'a control character' => ["film\nname.mkv"];
        yield 'nothing' => [''];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pathsOutsideTheTitleFolder')]
    public function testAPathThatLeavesTheTitleFolderIsRefused(string $suggested): void
    {
        self::assertNull(ServarrRenamePath::insideTitleFolder($suggested));
    }

    public function testAPlainFolderNameIsOneNameWithNoSeparator(): void
    {
        self::assertTrue(ServarrRenamePath::isPlainFolderName('Moone Boy (2012) {tvdb-473779}'));
        self::assertFalse(ServarrRenamePath::isPlainFolderName('../Moone Boy (2012)'));
        self::assertFalse(ServarrRenamePath::isPlainFolderName('Shows/Moone Boy (2012)'));
        self::assertFalse(ServarrRenamePath::isPlainFolderName('Shows\\Moone Boy (2012)'));
        self::assertFalse(ServarrRenamePath::isPlainFolderName('..'));
        self::assertFalse(ServarrRenamePath::isPlainFolderName(''));
    }
}
