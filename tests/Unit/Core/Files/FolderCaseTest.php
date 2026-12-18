<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FolderCase;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Files/FolderCase.php
 *
 * A folder says itself whether it ignores letter case: a name in the other case opens the same
 * file there, or nothing or another file, whatever the host usually does.
 */
final class FolderCaseTest extends TestCase
{
    /** NTFS, a default APFS volume, and an ext4 folder with casefold open the same file in any case. */
    public function testAFolderThatOpensTheSameFileInAnotherCaseIgnoresCase(): void
    {
        $stat = self::disk(['/m/Movie.mkv' => 7, '/m/MOVIE.MKV' => 7]);

        self::assertTrue(FolderCase::ignoresCase('/m', ['Movie.mkv'], $stat, HostPlatform::Linux));
    }

    /** ext4 and a Windows folder set to tell case apart open nothing for the other case, whatever the host. */
    public function testAFolderThatOpensNothingInAnotherCaseTellsCaseApart(): void
    {
        $stat = self::disk(['/m/Movie.mkv' => 7]);

        self::assertFalse(FolderCase::ignoresCase('/m', ['Movie.mkv'], $stat, HostPlatform::Windows));
    }

    /** Two files whose names differ only in case are two files, so their folder tells case apart. */
    public function testTwoFilesThatDifferOnlyInCaseTellCaseApart(): void
    {
        $stat = self::disk(['/m/Movie.nfo' => 7, '/m/MOVIE.NFO' => 8]);

        self::assertFalse(FolderCase::ignoresCase('/m', ['Movie.nfo', 'MOVIE.NFO'], $stat, HostPlatform::Windows));
    }

    /** A disk that numbers no file, and a folder with no name that has letters, compare names as the host does. */
    public function testAFolderThatGivesNoAnswerComparesAsItsHostDoes(): void
    {
        $stat = self::disk(['/m/Movie.mkv' => 0, '/m/MOVIE.MKV' => 0, '/m/2001.mkv' => 3]);

        self::assertTrue(FolderCase::ignoresCase('/m', ['Movie.mkv'], $stat, HostPlatform::Windows));
        self::assertFalse(FolderCase::ignoresCase('/m', ['Movie.mkv'], $stat, HostPlatform::Linux));
        self::assertFalse(FolderCase::ignoresCase('/m', ['2001.mkv'], $stat, HostPlatform::Linux));
        self::assertTrue(FolderCase::ignoresCase('/m', [], $stat, HostPlatform::MacOs));
    }

    /** In a folder that ignores case two names in different cases have one key, on a host that does not too. */
    public function testTheKeyFoldsCaseOnlyInAFolderThatIgnoresIt(): void
    {
        self::assertSame(FolderCase::key('zodiac alone (2007).nfo', true, HostPlatform::Linux), FolderCase::key('ZODIAC ALONE (2007).NFO', true, HostPlatform::Linux));
        self::assertSame(FolderCase::key('Élite.nfo', true, HostPlatform::Linux), FolderCase::key('ÉLITE.NFO', true, HostPlatform::Linux));
        self::assertNotSame(FolderCase::key('zodiac.nfo', false, HostPlatform::Windows), FolderCase::key('ZODIAC.NFO', false, HostPlatform::Windows));
    }

    /**
     * @param array<string, int> $files the inode of each path that opens
     * @return \Closure(string): (array<string, int>|false)
     */
    private static function disk(array $files): \Closure
    {
        return static fn(string $path): array|false => array_key_exists($path, $files) ? ['ino' => $files[$path], 'dev' => 1] : false;
    }
}
