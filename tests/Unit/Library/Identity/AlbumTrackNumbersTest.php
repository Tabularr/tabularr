<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Library\Identity\AlbumTrackFile;
use App\Library\Identity\AlbumTrackNumbers;
use App\Library\Identity\TrackFileNameNumber;
use PHPUnit\Framework\TestCase;

/**
 * The rule for an album's track numbers: colliding tags yield to the file names, and
 * otherwise a name wins only when it starts with a number and every media server agrees.
 */
final class AlbumTrackNumbersTest extends TestCase
{
    public function testCollidingTagsTakeTheFileNamesNumbers(): void
    {
        $positions = AlbumTrackNumbers::decide([
            self::song(1, 1, 1, '01 - ED01.mp3'),
            self::song(2, 1, 1, '02 - OP EP04.mp3'),
            self::song(3, 1, 1, '03 - OP01.mp3'),
        ]);

        self::assertSame([1 => self::at(1, 1), 2 => self::at(1, 2), 3 => self::at(1, 3)], $positions);
    }

    public function testCollidingTagsMoveEverySongOfTheAlbumIncludingOnesThatDidNotCollide(): void
    {
        $positions = AlbumTrackNumbers::decide([
            self::song(1, 1, 2, '02 - A.mp3'),
            self::song(2, 1, 2, '03 - B.mp3'),
            self::song(3, 1, 3, '04 - C.mp3'),
            self::song(4, 1, 5, 'D.mp3'),
        ]);

        self::assertSame([1 => self::at(1, 2), 2 => self::at(1, 3), 3 => self::at(1, 4), 4 => self::at(1, 5)], $positions, 'a song whose name states no number keeps its tag');
    }

    public function testADifferingNameWinsWhenEveryServerAgreesWithIt(): void
    {
        $agreed = AlbumTrackNumbers::decide([self::song(1, 1, 1, '02 - Instrumental.flac', [self::at(1, 2), self::at(1, 2), self::at(1, 2)])]);
        $oneDisagrees = AlbumTrackNumbers::decide([self::song(1, 1, 1, '02 - Instrumental.flac', [self::at(1, 2), self::at(1, 1)])]);
        $oneHasNoNumber = AlbumTrackNumbers::decide([self::song(1, 1, 1, '02 - Instrumental.flac', [self::at(1, 2), null])]);
        $noServer = AlbumTrackNumbers::decide([self::song(1, 1, 1, '02 - Instrumental.flac')]);
        $noNumberInName = AlbumTrackNumbers::decide([self::song(1, 1, 1, 'Instrumental.flac', [self::at(1, 2)])]);

        self::assertSame([1 => self::at(1, 2)], $agreed);
        self::assertSame([1 => self::at(1, 1)], $oneDisagrees);
        self::assertSame([1 => self::at(1, 1)], $oneHasNoNumber);
        self::assertSame([1 => self::at(1, 1)], $noServer);
        self::assertSame([1 => self::at(1, 1)], $noNumberInName);
    }

    public function testANameStatingADiscMovesTheSongToThatDisc(): void
    {
        $positions = AlbumTrackNumbers::decide([self::song(1, 1, 27, "207 - Kara's Coordinates.mp3", [self::at(2, 7)])]);

        self::assertSame([1 => self::at(2, 7)], $positions);
    }

    public function testANameThatWouldLandOnAnotherSongKeepsItsTag(): void
    {
        $positions = AlbumTrackNumbers::decide([
            self::song(1, 1, 1, '02 - A.mp3', [self::at(1, 2)]),
            self::song(2, 1, 2, '05 - B.mp3'),
        ]);

        self::assertSame([1 => self::at(1, 1), 2 => self::at(1, 2)], $positions);
    }

    public function testTwoSongsWhoseNamesSwapTheirTagsBothMove(): void
    {
        $positions = AlbumTrackNumbers::decide([
            self::song(1, 1, 1, '02 - A.mp3', [self::at(1, 2)]),
            self::song(2, 1, 2, '01 - B.mp3', [self::at(1, 1)]),
        ]);

        self::assertSame([1 => self::at(1, 2), 2 => self::at(1, 1)], $positions);
    }

    public function testASongWithNoNumberFromEitherSourceIsLeftOut(): void
    {
        self::assertSame([], AlbumTrackNumbers::decide([self::song(1, 1, null, 'Intro.mp3')]));
    }

    /** @param list<array{disc: int, track: int}|null> $servers */
    private static function song(int $fileId, int $tagDisc, ?int $tagTrack, string $fileName, array $servers = []): AlbumTrackFile
    {
        return new AlbumTrackFile($fileId, $tagDisc, $tagTrack, TrackFileNameNumber::parse($fileName), $servers);
    }

    /** @return array{disc: int, track: int} */
    private static function at(int $disc, int $track): array
    {
        return ['disc' => $disc, 'track' => $track];
    }
}
