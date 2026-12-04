<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Library\Identity\TrackFileNameNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A song's file name states a track, a disc and a track, or nothing, as the media servers read it. */
final class TrackFileNameNumberTest extends TestCase
{
    /** @return iterable<string, array{string, ?int, ?int}> */
    public static function names(): iterable
    {
        yield 'two digits and a dash' => ['01 - ED01.mp3', null, 1];
        yield 'one digit and a dot' => ['7. Song.flac', null, 7];
        yield 'two digits and an underscore' => ['12_Song.flac', null, 12];
        yield 'three digits naming a disc' => ["207 - Kara's Coordinates.mp3", 2, 7];
        yield 'disc and track with a dash' => ['2-07 - Song.flac', 2, 7];
        yield 'four digits naming a disc' => ["0201 - Can't Fight This Feeling.wma", 2, 1];
        yield 'four digits naming disc 0' => ['0007 - Song.mp3', null, null];
        yield 'a hundredth track' => ['100 - Song.mp3', null, 100];
        yield 'leading zero is no disc' => ['007 - Song.mp3', null, 7];
        yield 'a bare number' => ['04.m4a', null, 4];
        yield 'a dash right after the number' => ['03-Song.mp3', null, 3];
        yield 'a year is no track' => ['1984 - Song.mp3', null, null];
        yield 'a number later in the name' => ['Song 07.mp3', null, null];
        yield 'digits glued to a word' => ['01Song.mp3', null, null];
        yield 'track zero' => ['00 - Hidden.mp3', null, null];
        yield 'no number' => ['Instrumental.flac', null, null];
    }

    #[DataProvider('names')]
    public function testReadsTheNumberTheNameStartsWith(string $fileName, ?int $disc, ?int $track): void
    {
        $number = TrackFileNameNumber::parse($fileName);

        if ($track === null) {
            self::assertNull($number);
            return;
        }
        self::assertNotNull($number);
        self::assertSame([$disc, $track], [$number->disc, $number->track]);
    }
}
