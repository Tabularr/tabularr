<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Paths;

use App\Library\Paths\TitleFolderPlace;
use App\Library\Paths\TitlePathResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A file's title path is the file itself when it sits in no title folder, so a task that renames
 * title folders asks where it sits before it treats that path as a folder.
 */
#[CoversClass(TitleFolderPlace::class)]
final class TitleFolderPlaceTest extends TestCase
{
    public function testEachPlaceOfAFileIsTold(): void
    {
        $paths = self::createStub(TitlePathResolver::class);
        $paths->method('getTitlePath')->willReturnMap([
            ['/media/TV/Show/Season 01/e1.mkv', '/media/TV/Show'],
            ['/media/TV/loose.mkv', '/media/TV/loose.mkv'],
            ['/media/Music/Artist/loose.flac', '/media/Music/Artist/loose.flac'],
            ['/elsewhere/x.mkv', ''],
        ]);
        $paths->method('getTitlePathBelowRoot')->willReturnMap([
            ['/media/TV/loose.mkv', 'loose.mkv'],
            ['/media/Music/Artist/loose.flac', 'Artist/loose.flac'],
        ]);

        self::assertSame(TitleFolderPlace::InTitleFolder, TitleFolderPlace::of($paths, '/media/TV/Show/Season 01/e1.mkv'));
        self::assertSame(TitleFolderPlace::InLibraryFolder, TitleFolderPlace::of($paths, '/media/TV/loose.mkv'));
        self::assertSame(TitleFolderPlace::AboveTitleFolders, TitleFolderPlace::of($paths, '/media/Music/Artist/loose.flac'));
        self::assertSame(TitleFolderPlace::OutsideLibraries, TitleFolderPlace::of($paths, '/elsewhere/x.mkv'));
        self::assertSame('/media/TV/Show', TitleFolderPlace::titleFolderOf($paths, '/media/TV/Show/Season 01/e1.mkv'));
        self::assertSame('', TitleFolderPlace::titleFolderOf($paths, '/media/TV/loose.mkv'));
    }
}
