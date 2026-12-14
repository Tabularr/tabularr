<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Models;

use App\Library\Models\ArtworkFlags;
use App\Library\Models\ArtworkKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers the shared artwork-claim vocabulary and its unknown-aware lookup.
 */
final class ArtworkFlagsTest extends TestCase
{
    public function testMapsServarrCoverTypesAndIgnoresUnknownValues(): void
    {
        self::assertSame(
            ArtworkFlags::POSTER | ArtworkFlags::BANNER | ArtworkFlags::FANART,
            ArtworkFlags::fromServarrImages([
                ['coverType' => 'poster'],
                ['coverType' => 'BANNER'],
                ['coverType' => 'fanart'],
                ['coverType' => 'logo'],
                [],
            ]),
        );
    }

    public function testMapsLidarrAlbumCoverAndArtistFanartSeparately(): void
    {
        self::assertSame(
            ArtworkFlags::POSTER | ArtworkFlags::ARTIST_FANART,
            ArtworkFlags::fromLidarrImages(
                [['coverType' => 'cover'], ['coverType' => 'fanart']],
                [['coverType' => 'fanart'], ['coverType' => 'poster']],
            ),
        );
    }

    public function testMapsPlexAttributes(): void
    {
        self::assertSame(
            ArtworkFlags::POSTER | ArtworkFlags::BANNER,
            ArtworkFlags::fromPlexAttributes(true, false, true),
        );
    }

    /**
     * The live audit (2026-08-01) found Sonarr/Radarr titles whose payload itemised no
     * images at all yet whose MediaCover cache still served a poster, and one that
     * served a fanart too. An empty list is therefore "no metadata", not "no artwork".
     */
    public function testAnEmptyImageListIsUnknownRatherThanAClaimOfAbsence(): void
    {
        self::assertNull(ArtworkFlags::fromServarrImages([]));
        self::assertNull(ArtworkFlags::fromLidarrImages([], []));
        // A list that itemises only unknown cover types IS a claim: the source enumerated
        // its art and none of it was a type we serve.
        self::assertSame(0, ArtworkFlags::fromServarrImages([['coverType' => 'clearlogo']]));
        self::assertSame(0, ArtworkFlags::fromLidarrImages([['coverType' => 'disc']], []));
    }

    /**
     * Servarr keeps a poster on disk for its own UI whatever its payload itemises, so
     * a missing poster bit can never mean "absent". The audit found every wrong claim
     * of absence was exactly that. Banner and fanart held in all 144 checks.
     */
    public function testServarrHasNeverAnswersAbsentForAPoster(): void
    {
        self::assertNull(ArtworkFlags::servarrHas(0, ArtworkFlags::POSTER));
        self::assertNull(ArtworkFlags::servarrHas(ArtworkFlags::BANNER, ArtworkFlags::POSTER));
        self::assertNull(ArtworkFlags::servarrHas(ArtworkFlags::POSTER, ArtworkFlags::POSTER));

        self::assertFalse(ArtworkFlags::servarrHas(0, ArtworkFlags::BANNER));
        self::assertFalse(ArtworkFlags::servarrHas(ArtworkFlags::BANNER, ArtworkFlags::FANART));
        self::assertTrue(ArtworkFlags::servarrHas(ArtworkFlags::BANNER, ArtworkFlags::BANNER));
        self::assertNull(ArtworkFlags::servarrHas(null, ArtworkFlags::BANNER));
    }

    public function testHasPreservesUnknownAndChecksAnyRequestedBit(): void
    {
        self::assertNull(ArtworkFlags::has(null, ArtworkFlags::POSTER));
        self::assertFalse(ArtworkFlags::has(ArtworkFlags::POSTER, ArtworkFlags::FANART));
        self::assertTrue(ArtworkFlags::has(ArtworkFlags::POSTER, ArtworkFlags::POSTER));
        self::assertTrue(
            ArtworkFlags::has(
                ArtworkFlags::ARTIST_FANART,
                ArtworkFlags::FANART | ArtworkFlags::ARTIST_FANART,
            ),
        );
    }

    /**
     * A media manager's row may hold a kind unless its flags prove the kind absent, and it never
     * proves a poster absent, because Sonarr, Radarr and Lidarr keep one on disk for their own UI
     * whatever their payload itemizes.
     */
    public function testAMediaManagerMayHoldAKindItsFlagsDoNotProveAbsentAndAlwaysAPoster(): void
    {
        self::assertFalse(ArtworkFlags::mediaManagerMayHold(ArtworkKind::Banner, 0, false));
        self::assertTrue(ArtworkFlags::mediaManagerMayHold(ArtworkKind::Banner, null, false));
        self::assertTrue(ArtworkFlags::mediaManagerMayHold(ArtworkKind::Banner, ArtworkFlags::BANNER, false));
        self::assertTrue(ArtworkFlags::mediaManagerMayHold(ArtworkKind::Poster, 0, false));
        self::assertTrue(ArtworkFlags::mediaManagerMayHold(ArtworkKind::Poster, null, false));
    }

    /** An album's fanart is its artist's, so a media manager reads the artist's bit for it. */
    public function testAnAlbumsFanartReadsTheArtistsBit(): void
    {
        self::assertTrue(ArtworkFlags::mediaManagerMayHold(ArtworkKind::Fanart, ArtworkFlags::ARTIST_FANART, true));
        self::assertFalse(ArtworkFlags::mediaManagerMayHold(ArtworkKind::Fanart, ArtworkFlags::FANART, true));
        self::assertTrue(ArtworkFlags::mediaManagerMayHold(ArtworkKind::Fanart, ArtworkFlags::FANART, false));
        self::assertFalse(ArtworkFlags::mediaManagerMayHold(ArtworkKind::Fanart, ArtworkFlags::POSTER, false));
    }

    /** A media server's flags are its own inventory, so they prove a poster absent too. */
    public function testAMediaServersFlagsProveEveryKindAbsent(): void
    {
        self::assertFalse(ArtworkFlags::mediaServerMayHold(ArtworkKind::Poster, 0));
        self::assertTrue(ArtworkFlags::mediaServerMayHold(ArtworkKind::Poster, ArtworkFlags::POSTER));
        self::assertTrue(ArtworkFlags::mediaServerMayHold(ArtworkKind::Fanart, null));
        self::assertFalse(ArtworkFlags::mediaServerMayHold(ArtworkKind::Banner, ArtworkFlags::POSTER | ArtworkFlags::FANART));
    }

    /**
     * A kind the flag vocabulary does not describe has no bit to test, so nothing proves it
     * absent and the source is asked for it.
     */
    #[DataProvider('undescribedKinds')]
    public function testAKindNoFlagDescribesMayAlwaysBeHeld(ArtworkKind $kind): void
    {
        self::assertTrue(ArtworkFlags::mediaManagerMayHold($kind, 0, false));
        self::assertTrue(ArtworkFlags::mediaServerMayHold($kind, 0));
    }

    /** @return array<string, array{ArtworkKind}> */
    public static function undescribedKinds(): array
    {
        return [
            'a clear logo' => [ArtworkKind::ClearLogo],
            'square art'   => [ArtworkKind::SquareArt],
        ];
    }
}
