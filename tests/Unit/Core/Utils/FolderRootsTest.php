<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Platform\HostPlatform;
use App\Core\Utils\FolderRoots;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A set of folders holds a path that is one of the folders or lies under one, compared as the
 * host's filesystem compares names.
 */
final class FolderRootsTest extends TestCase
{
    /** @return iterable<string, array{list<string>, string, bool}> */
    public static function paths(): iterable
    {
        yield 'the folder itself' => [['/media/Series'], '/media/Series', true];
        yield 'a file under it' => [['/media/Series'], '/media/Series/Show/S01E01.mkv', true];
        yield 'a folder given with a trailing slash' => [['/media/Series/'], '/media/Series/Show', true];
        yield 'a sibling whose name starts the same' => [['/media/Series'], '/media/Series-LQ/Show', false];
        yield 'the folder above' => [['/media/Series'], '/media', false];
        yield 'another folder' => [['/media/Series', '/media/Movies'], '/media/Music/Album', false];
        yield 'the second of two folders' => [['/media/Series', '/media/Movies'], '/media/Movies/Film/Film.mkv', true];
        yield 'a backslashed Windows path' => [['D:/TV'], 'D:\\TV\\Show\\a.mkv', true];
        yield 'a network share' => [['//nas/media'], '//nas/media/Series/a.mkv', true];
        yield 'another share on the same host' => [['//nas/media'], '//nas/other/a.mkv', false];
        yield 'the filesystem root' => [['/'], '/anything/at/all.mkv', true];
        yield 'blank folders only' => [['', '  '], '/media/a.mkv', false];
        yield 'no folders' => [[], '/media/a.mkv', false];
    }

    /** @param list<string> $folders */
    #[DataProvider('paths')]
    public function testHoldsAPathUnderOneOfItsFolders(array $folders, string $path, bool $holds): void
    {
        self::assertSame($holds, FolderRoots::of($folders, HostPlatform::Linux)->holds($path));
    }

    /** Windows compares names without case, so `D:/TV` and `d:/tv` are one folder there and two on Linux. */
    public function testComparesNamesAsTheHostDoes(): void
    {
        self::assertTrue(FolderRoots::of(['D:/TV'], HostPlatform::Windows)->holds('d:/tv/Show/a.mkv'));
        self::assertFalse(FolderRoots::of(['/media/TV'], HostPlatform::Linux)->holds('/media/tv/Show/a.mkv'));
    }

    /** @return iterable<string, array{list<string>, string, bool}> */
    public static function overlaps(): iterable
    {
        yield 'the folder itself' => [['/media/Series'], '/media/Series', true];
        yield 'a folder under it' => [['/media/Series'], '/media/Series/Show', true];
        yield 'the folder above, which holds it' => [['/media/Series'], '/media', true];
        yield 'a folder two above' => [['/media/Series/Kids'], '/media', true];
        yield 'a sibling whose name starts the same' => [['/media/Series'], '/media/Series-LQ', false];
        yield 'a folder that holds only a sibling' => [['/media/Series'], '/media/Ser', false];
        yield 'another folder' => [['/media/Series'], '/elsewhere/Show', false];
        yield 'a Windows drive that holds it' => [['D:/TV/Kids'], 'D:\\TV', true];
        yield 'the host of a network share' => [['//nas/media/Series'], '//nas/media', true];
        yield 'the filesystem root as a folder' => [['/'], '/anything', true];
        yield 'no folders' => [[], '/media', false];
    }

    /**
     * A path overlaps the set when it is one of the folders, lies under one, or holds one, as a
     * scan's folder overlaps a media server library that holds it or that it holds.
     *
     * @param list<string> $folders
     */
    #[DataProvider('overlaps')]
    public function testOverlapsAPathThatIsUnderOrAboveOneOfItsFolders(array $folders, string $path, bool $overlaps): void
    {
        self::assertSame($overlaps, FolderRoots::of($folders, HostPlatform::Linux)->overlaps($path));
    }

    public function testComparesTheFoldersAboveAsTheHostDoes(): void
    {
        self::assertTrue(FolderRoots::of(['D:/TV/Kids'], HostPlatform::Windows)->overlaps('d:/tv'));
        self::assertFalse(FolderRoots::of(['/media/TV/Kids'], HostPlatform::Linux)->overlaps('/media/tv'));
    }

    public function testASetOfBlankFoldersIsEmpty(): void
    {
        self::assertTrue(FolderRoots::of(['', ' '])->isEmpty());
        self::assertFalse(FolderRoots::of(['/media'])->isEmpty());
        self::assertFalse(FolderRoots::of(['/'])->isEmpty());
    }
}
