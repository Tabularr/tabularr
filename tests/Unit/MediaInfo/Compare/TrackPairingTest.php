<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Compare;

use App\MediaInfo\Compare\TrackIdentity;
use App\MediaInfo\Compare\TrackPair;
use App\MediaInfo\Compare\TrackPairing;
use PHPUnit\Framework\TestCase;

/**
 * Pairing pairs equal identities in order, reads a leftover of one language at one place as a
 * re-encode, and lists every other leftover as removed or added where it reads.
 */
final class TrackPairingTest extends TestCase
{
    public function testEqualTracksPairInOrderWhereverTheyMoved(): void
    {
        $pairs = TrackPairing::pair(
            [self::track('AAC', 'en', 0), self::track('AAC', 'en', 1), self::track('AC-3', 'ja', 2)],
            [self::track('AC-3', 'ja', 0), self::track('AAC', 'en', 1), self::track('AAC', 'en', 2)],
        );

        self::assertSame([[0, 1, true], [1, 2, true], [2, 0, true]], self::shape($pairs));
    }

    public function testALeftoverOfOneLanguageAtOnePlaceIsAReEncode(): void
    {
        $pairs = TrackPairing::pair(
            [self::track('DTS', 'en', 0), self::track('AC-3', 'en', 1)],
            [self::track('E-AC-3', 'en', 0), self::track('AC-3', 'en', 1)],
        );

        self::assertSame([[0, 0, false], [1, 1, true]], self::shape($pairs));
    }

    public function testALeftoverOfAnotherLanguageOrPlaceIsRemovedAndAdded(): void
    {
        $pairs = TrackPairing::pair(
            [self::track('AAC', 'en', 0), self::track('AAC', 'de', 1)],
            [self::track('AAC', 'en', 0), self::track('AAC', 'fr', 1), self::track('AAC', 'de', 2, 'Commentary')],
        );

        self::assertSame([[0, 0, true], [1, null, false], [null, 1, false], [null, 2, false]], self::shape($pairs));
    }

    public function testAnAddedTrackReadsBeforeThePairThatLandsAfterIt(): void
    {
        $pairs = TrackPairing::pair(
            [self::track('ASS', 'en', 0), self::track('PGS', 'en', 1)],
            [self::track('SRT', 'de', 0), self::track('ASS', 'en', 1), self::track('PGS', 'en', 2)],
        );

        self::assertSame([[null, 0, false], [0, 1, true], [1, 2, true]], self::shape($pairs));
    }

    public function testTheForcedFlagAndTheChannelsAreIdentity(): void
    {
        $forced = new TrackIdentity('PGS', 'en', '', null, true, 0);
        $full = new TrackIdentity('PGS', 'en', '', null, false, 0);
        $stereo = new TrackIdentity('AAC', 'en', '', 2, false, 0);
        $surround = new TrackIdentity('AAC', 'en', '', 6, false, 0);

        self::assertFalse($forced->matches($full));
        self::assertFalse($stereo->matches($surround));
        self::assertTrue($forced->matches(new TrackIdentity('PGS', 'en', '', null, true, 4)));
    }

    private static function track(string $format, string $language, int $position, string $title = ''): TrackIdentity
    {
        return new TrackIdentity($format, $language, $title, null, false, $position);
    }

    /**
     * @param list<TrackPair> $pairs
     * @return list<array{int|null, int|null, bool}>
     */
    private static function shape(array $pairs): array
    {
        return array_map(static fn(TrackPair $pair): array => [$pair->before, $pair->after, $pair->sameIdentity], $pairs);
    }
}
