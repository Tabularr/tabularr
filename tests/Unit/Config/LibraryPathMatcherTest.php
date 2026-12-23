<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\LibraryPathMatcher;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use PHPUnit\Framework\TestCase;

final class LibraryPathMatcherTest extends TestCase
{
    /** @return list<Library> */
    private function libraries(): array
    {
        return [
            new Library('tv', 'TV', '', [
                new LibraryPath('/media/tv', 'series', 2, 'sonarr', false),
            ]),
            new Library('movies', 'Movies', '', [
                new LibraryPath('/media/movies', 'movie', 1, 'radarr', false),
            ]),
        ];
    }

    public function testReturnsNullWhenPathIsOutsideEveryLibrary(): void
    {
        $this->assertNull(LibraryPathMatcher::match($this->libraries(), '/media/music/Artist'));
    }

    public function testReturnsNullForEmptyPath(): void
    {
        $this->assertNull(LibraryPathMatcher::match($this->libraries(), ''));
    }

    public function testMatchesFileUnderLibrary(): void
    {
        $match = LibraryPathMatcher::match($this->libraries(), '/media/tv/Show/Season 01/ep.mkv');

        $this->assertNotNull($match);
        $this->assertSame('/media/tv', $match->path);
        $this->assertSame('series', $match->mediaType);
        $this->assertSame(2, $match->titleDepth);
    }

    public function testMatchesLibraryRootItself(): void
    {
        $match = LibraryPathMatcher::match($this->libraries(), '/media/movies');
        $this->assertNotNull($match);
        $this->assertSame('/media/movies', $match->path);
    }

    public function testPrefersLongestPrefixWhenNestedPathsConfigured(): void
    {
        $libraries = [
            new Library('parent', 'Parent', '', [
                new LibraryPath('/media', 'unknown', 1, null, false),
                new LibraryPath('/media/tv/anime', 'series', 2, null, false),
            ]),
        ];

        $match = LibraryPathMatcher::match($libraries, '/media/tv/anime/Show/ep.mkv');
        $this->assertNotNull($match);
        $this->assertSame('/media/tv/anime', $match->path);
    }

    public function testMatchesRegardlessOfSlashDirectionAndTrailingSlash(): void
    {
        $match = LibraryPathMatcher::match($this->libraries(), str_replace('/', DIRECTORY_SEPARATOR, '/media/tv/Show/'));
        $this->assertNotNull($match);
        $this->assertSame('/media/tv', $match->path);
    }

    public function testDoesNotMatchSiblingWithSharedPrefix(): void
    {
        // "/media/tvshows" must not match the "/media/tv" library.
        $this->assertNull(LibraryPathMatcher::match($this->libraries(), '/media/tvshows/Show/ep.mkv'));
    }

    /**
 * Ownership is a filesystem-identity question. On Windows a query path that has
 * been through `realpath()` comes back in the filesystem's casing rather than the
 * configured one. '\\VBOXSVR\Z_DRIVE\…' for a library configured as
 * '//Vboxsvr/z_drive/…'. And a byte-wise prefix test answered "no library owns
 * this" for every file in the library. On Linux the two spellings really are two
 * directories, so the answer there is still null.
 */
    public function testCaseDifferingQueryMatchesOnlyOnACaseInsensitiveFilesystem(): void
    {
        $match = LibraryPathMatcher::match($this->libraries(), '/MEDIA/TV/Show/Season 01/ep.mkv');

        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->assertNull($match);
            return;
        }

        $this->assertNotNull($match);
        $this->assertSame(2, $match->titleDepth);
        // The answer carries the CONFIGURED spelling, never the query's. This is what
        // lets a caller rebuild a title path on top of it and land on config's form.
        $this->assertSame('/media/tv', $match->path);
    }

    /**
 * The whole VM repro in one assertion: a UNC library, and a query path spelled the
 * way realpath() hands it back.
 */
    public function testUncLibraryStillOwnsItsFilesWhenRealpathUppercasesTheShare(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('Case-folding ownership only applies on a case-insensitive filesystem.');
        }

        $libraries = [
            new Library('anime', 'Anime Movies', '', [
                new LibraryPath('//Vboxsvr/z_drive/Videos/Anime', 'movie', 1, null, false),
            ]),
        ];

        $match = LibraryPathMatcher::match($libraries, '//VBOXSVR/Z_DRIVE/Videos/Anime/Your Name. (2016)/Your Name. (2016).mkv');

        $this->assertNotNull($match);
        $this->assertSame('//Vboxsvr/z_drive/Videos/Anime', $match->path);
    }
}
