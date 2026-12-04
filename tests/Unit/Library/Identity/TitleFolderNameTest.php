<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Config\Model\LibraryPath;
use App\Config\Model\TitleFolderException;
use App\Library\Identity\TitleFolderName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;

/**
 * A moved title's folder name and levels follow its library's title depth, as
 * docs/MEDIA_IDENTITY.md "A title folder moved outside the app keeps its title" states.
 */
final class TitleFolderNameTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, int}> */
    public static function paths(): iterable
    {
        yield 'an album in a library one folder down' => ['/media/Music/Some Artist/Greatest Hits', 'album', 'Some Artist/Greatest Hits', 2];
        yield 'an album in a library directly under the path' => ['/media/Albums/Greatest Hits', 'album', 'Greatest Hits', 1];
        yield 'an album inside a title folder exception of that library' => ['/media/Albums/Various Artists/Now 48', 'album', 'Various Artists/Now 48', 2];
        yield 'a series in letter folders keeps its own name' => ['/media/Series/A/A Show (2020)', 'series', 'A Show (2020)', 2];
        yield 'a film no library holds' => ['/elsewhere/Heat (1995)', 'movie', 'Heat (1995)', 1];
        yield 'an album no library holds' => ['/elsewhere/Some Artist/Greatest Hits', 'album', 'Greatest Hits', 1];
    }

    #[DataProvider('paths')]
    public function testTheNameAndLevelsFollowTheLibrarysTitleDepth(string $path, string $kind, string $key, int $levels): void
    {
        $name = new TitleFolderName(FixedLibraryRegistry::withPaths([
            new LibraryPath('/media/Music', 'music', 2, null, false),
            new LibraryPath('/media/Albums', 'music', 1, null, false, titleFolderExceptions: [new TitleFolderException('Various Artists', 1)]),
            new LibraryPath('/media/Series', 'series', 2, null, false),
        ]));

        self::assertSame($key, $name->key($path, $kind));
        self::assertSame($levels, $name->levels($path));
    }
}
