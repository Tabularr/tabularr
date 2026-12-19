<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\AlbumEditions;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Files/AlbumEditions.php
 *
 * Two releases at one disc and number: the song of the release that holds most of the album stays
 * on the empty edition and the other goes to its release's edition; a tie goes to the release found
 * first; album tags tell songs apart where release IDs do not; songs nothing tells apart stay
 * together, and so do copies of one release.
 */
final class AlbumEditionsTest extends TestCase
{
    private const string STANDARD = 'f1b5c0a4-0000-4000-8000-000000000001';
    private const string DELUXE = 'f1b5c0a4-0000-4000-8000-000000000002';

    public function testTheSecondReleaseAtAPlaceGoesToItsEdition(): void
    {
        $songs = [
            10 => ['release' => self::STANDARD, 'album' => 'Album'],
            11 => ['release' => self::STANDARD, 'album' => 'Album'],
            12 => ['release' => self::STANDARD, 'album' => 'Album'],
            20 => ['release' => self::DELUXE, 'album' => 'Album (Deluxe)'],
            21 => ['release' => self::DELUXE, 'album' => 'Album (Deluxe)'],
        ];

        self::assertSame(
            [20 => self::DELUXE],
            AlbumEditions::decide($songs, [[10, 20], [11], [12], [21]]),
            'only the deluxe song that shares a place moves, and its sibling at a place of its own stays',
        );
    }

    public function testATieGoesToTheReleaseFoundFirst(): void
    {
        $songs = [
            30 => ['release' => self::DELUXE, 'album' => null],
            40 => ['release' => self::STANDARD, 'album' => null],
        ];

        self::assertSame([40 => self::STANDARD], AlbumEditions::decide($songs, [[40, 30]]));
    }

    public function testAlbumTagsTellSongsApartWhereARereleaseHasNoReleaseId(): void
    {
        $songs = [
            1 => ['release' => null, 'album' => 'Album'],
            2 => ['release' => null, 'album' => 'Album'],
            3 => ['release' => self::DELUXE, 'album' => 'Album (Remastered)'],
        ];

        self::assertSame([3 => self::DELUXE], AlbumEditions::decide($songs, [[1, 3], [2]]));
        self::assertSame([], AlbumEditions::decide([1 => $songs[1], 4 => ['release' => null, 'album' => ' album ']], [[1, 4]]), 'the same album tag in another case is one release');
    }

    public function testSongsNothingTellsApartAndCopiesOfOneReleaseStayTogether(): void
    {
        $songs = [
            1 => ['release' => self::STANDARD, 'album' => null],
            2 => ['release' => null, 'album' => 'Album'],
            3 => ['release' => self::STANDARD, 'album' => 'Album'],
        ];

        self::assertSame([], AlbumEditions::decide($songs, [[1, 2]]), 'one song with a release ID and one with only an album tag');
        self::assertSame([], AlbumEditions::decide($songs, [[1, 3]]), 'two copies of one release');
    }
}
