<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Support;

use App\Config\Model\MediaKind;
use App\Config\Model\PathMapper;
use App\MediaServer\Support\MediaServerArtistFolders;
use App\MediaServer\Sync\MediaServerLibrary;
use PHPUnit\Framework\TestCase;

final class MediaServerArtistFoldersTest extends TestCase
{
    /**
     * An album path resolves to the artist folder above it, with that folder's local path, and
     * a folder named only in digits comes back as a string.
     */
    public function testAnAlbumPathResolvesToItsArtistFolder(): void
    {
        $scoped = MediaServerArtistFolders::inScope(
            $this->library('/remote/Music'),
            new PathMapper([['remote' => '/remote', 'local' => '/srv/library/media']]),
            ['/srv/library/media/Music/311/311 (1995)', '/srv/library/media/Music/311/Evolver (2003)', '/srv/library/media/Music/M2M/Shades'],
        );

        self::assertSame(['311', 'M2M'], $scoped['folders']);
        self::assertSame(['/srv/library/media/Music/311', '/srv/library/media/Music/M2M'], $scoped['paths']);
        self::assertCount(3, $scoped['scope']);
    }

    /** A scope naming the library root is every artist, so nothing narrows it. */
    public function testTheLibraryRootResolvesToNoArtist(): void
    {
        $scoped = MediaServerArtistFolders::inScope($this->library('/media/Music'), new PathMapper([]), ['/media/Music/311/311 (1995)', '/media/Music']);

        self::assertSame(['folders' => [], 'paths' => [], 'scope' => []], $scoped);
    }

    /** A scope outside the library names no artist of it. */
    public function testAScopeOutsideTheLibraryNamesNoArtist(): void
    {
        $scoped = MediaServerArtistFolders::inScope($this->library('/media/Music'), new PathMapper([]), ['/media/Videos/Movies/One (2020)']);

        self::assertSame([], $scoped['folders']);
    }

    private function library(string $location): MediaServerLibrary
    {
        return new MediaServerLibrary(
            id: '3',
            name: 'Music',
            label: 'Plex/Music',
            kind: MediaKind::Music,
            type: 'artist',
            locations: [$location],
            raw: [],
            listingState: null,
        );
    }
}
