<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Support;

use App\MediaServer\Support\MediaServerWalkProgress;
use PHPUnit\Framework\TestCase;

/**
 * The line a user watches for ~35 minutes while a music library is walked.
 *
 * Its whole job is to be trustworthy at a glance, so the cases worth pinning are the ones
 * that would make it look broken: a count past the total, a missing total, and a noun that
 * silently disagrees between two servers walking the same tracks.
 */
final class MediaServerWalkProgressTest extends TestCase
{
    public function testAPageLineNamesTheLibraryAndBothCounts(): void
    {
        self::assertSame(
            'Music: 149,000 of 296,260 tracks',
            MediaServerWalkProgress::page('Music', 'tracks', 149000, 296260),
        );
    }

    /**
     * The caller counts by whole pages, so the last one overshoots. 593 × 500 = 296,500
     * against a real 296,260. Printing the overshoot would discredit the one line the user
     * turned to in order to believe the walk.
     */
    public function testTheFinalPageIsClampedToTheTotal(): void
    {
        self::assertSame(
            'Music: 296,260 of 296,260 tracks',
            MediaServerWalkProgress::page('Music', 'tracks', 296500, 296260),
        );
    }

    /** No total is a reason to say less, not to divide by zero or invent a denominator. */
    public function testAnUnknownTotalDropsTheDenominatorRatherThanGuessing(): void
    {
        self::assertSame('Music: 500 tracks', MediaServerWalkProgress::page('Music', 'tracks', 500, 0));
    }

    public function testAnUnnamedLibraryStillProducesAUsableLine(): void
    {
        self::assertSame('500 of 1,000 movies', MediaServerWalkProgress::page('', 'movies', 500, 1000));
        self::assertSame('500 of 1,000 movies', MediaServerWalkProgress::page('   ', 'movies', 500, 1000));
    }

    public function testANegativeCountCannotEscapeAsANegativeNumber(): void
    {
        self::assertSame('Music: 0 of 10 tracks', MediaServerWalkProgress::page('Music', 'tracks', -5, 10));
    }

    public function testStageLinesShareThePageLinesSubject(): void
    {
        self::assertSame('Music: forgetting the items the server no longer lists', MediaServerWalkProgress::stage('Music', 'forgetting the items the server no longer lists'));
        self::assertSame('forgetting the items the server no longer lists', MediaServerWalkProgress::stage('', 'forgetting the items the server no longer lists'));
    }

    // The vocabulary, which is the reason both services share this class

    /**
     * The drift this class exists to prevent: Plex `type=10` and Jellyfin `'Audio'` are
     * the SAME work, and a dashboard that calls one "tracks" and the other "songs" implies
     * a difference that does not exist. Checked as a pairing, not as two separate maps,
     * because two independently-correct maps is exactly the state that drifts.
     *
     * @return list<array{int, list<string>, string}>
     */
    public static function equivalentGrains(): array
    {
        return [
            [1, ['Movie'], 'movies'],
            [2, ['Series'], 'series'],
            [3, ['Season'], 'seasons'],
            [4, ['Episode'], 'episodes'],
            [9, ['MusicAlbum'], 'albums'],
            [10, ['Audio'], 'tracks'],
        ];
    }

    /**
     * @param list<string> $jellyfinTypes
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('equivalentGrains')]
    public function testTheTwoServicesNameTheSameGrainIdentically(int $plexType, array $jellyfinTypes, string $expected): void
    {
        self::assertSame($expected, MediaServerWalkProgress::plexUnit($plexType));
        self::assertSame($expected, MediaServerWalkProgress::jellyfinUnit($jellyfinTypes));
    }

    /**
     * An unlisted grain must degrade to the generic rather than to a wrong noun or a
     * concatenation with null. The walk still reports, it just stops claiming to know
     * what it is counting.
     */
    public function testAnUnknownGrainFallsBackInsteadOfGuessing(): void
    {
        self::assertSame(MediaServerWalkProgress::FALLBACK_UNIT, MediaServerWalkProgress::plexUnit(42));
        self::assertSame(MediaServerWalkProgress::FALLBACK_UNIT, MediaServerWalkProgress::jellyfinUnit(['BoxSet']));
    }

    /** A multi-grain walk has no single noun, and saying "tracks" for a mixed page would lie. */
    public function testAMultiGrainWalkHasNoSingleNoun(): void
    {
        self::assertSame(MediaServerWalkProgress::FALLBACK_UNIT, MediaServerWalkProgress::jellyfinUnit(['Audio', 'MusicAlbum']));
        self::assertSame(MediaServerWalkProgress::FALLBACK_UNIT, MediaServerWalkProgress::jellyfinUnit([]));
    }

    /**
     * Guards the assumption the whole class rests on: there are exactly the three services
     * whose vocabularies are mapped here. A fourth would need its own map, and the failure
     * mode without this test is a silent {@see MediaServerWalkProgress::FALLBACK_UNIT} on
     * every line that server produces.
     */
    /**
     * The half of a walk line that moves the BAR rather than the text. A phase counts
     * libraries, so without this a 296,000-track library is one motionless unit. Measured
     * at 31 minutes (Jellyfin) and 56 (Emby) of a frozen percent.
     */
    public function testTheUnitFractionReportsHowFarThroughOneLibraryTheWalkIs(): void
    {
        self::assertSame(0.0, MediaServerWalkProgress::unitFraction(0, 296260));
        self::assertSame(0.5, MediaServerWalkProgress::unitFraction(148130, 296260));
        self::assertSame(1.0, MediaServerWalkProgress::unitFraction(296260, 296260));
    }

    /**
     * The caller counts by whole pages, so the last one overshoots. The same reason
     * {@see MediaServerWalkProgress::page()} clamps. An estimate above 1.0 would spend more
     * of the bar than the unit is worth and overrun the phase boundary.
     */
    public function testTheUnitFractionIsClampedForThePageThatOvershoots(): void
    {
        self::assertSame(1.0, MediaServerWalkProgress::unitFraction(296500, 296260));
        self::assertSame(0.0, MediaServerWalkProgress::unitFraction(-5, 296260));
    }

    /** An unknown denominator is "no idea", never "finished". */
    public function testAnUnknownTotalYieldsNoEstimateRatherThanACompleteOne(): void
    {
        self::assertSame(0.0, MediaServerWalkProgress::unitFraction(500, 0));
    }

    /**
     * Emby took 31 s per album page for 23 minutes, and the line could not say whether the
     * server or the app was slow. A page past the threshold names the server and its time.
     */
    public function testASlowPageNamesTheServerAndItsTime(): void
    {
        self::assertSame(', Emby answers slowly, 31 s per page', MediaServerWalkProgress::slowServer('Emby', 31.2));
        self::assertSame(', Plex answers slowly, 10 s per page', MediaServerWalkProgress::slowServer('Plex', 10.0));
        self::assertSame('', MediaServerWalkProgress::slowServer('Jellyfin', 9.9));
    }

    /** The count of a page names the library and the slow server as the message, and its count apart. */
    public function testAPageCountKeepsTheLibraryAsItsLabel(): void
    {
        $count = MediaServerWalkProgress::count('Music', 'tracks', 149000, 296000, MediaServerWalkProgress::slowServer('Emby', 31.0));

        self::assertSame(['Music, Emby answers slowly, 31 s per page', '149,000 of 296,000 tracks'], [$count->label, $count->figure()]);
        self::assertSame('Emby answers slowly, 31 s per page', MediaServerWalkProgress::count('', 'tracks', 1, 2, ', Emby answers slowly, 31 s per page')->label);
    }

    /** The nouns of a walk tell an advance that counts them from one that counts libraries. */
    public function testOnlyTheNounsOfAWalkAreUnits(): void
    {
        foreach (['titles', 'tracks', 'albums', 'episodes', 'movies', 'series', 'items'] as $unit) {
            self::assertTrue(MediaServerWalkProgress::isUnit($unit), $unit);
        }
        foreach (['Music on Plex', 'finishing up', '', 'Titles'] as $detail) {
            self::assertFalse(MediaServerWalkProgress::isUnit($detail), $detail);
        }
    }
}
