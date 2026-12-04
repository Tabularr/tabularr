<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Models;

use App\Library\Models\ArtworkFlags;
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

    public function testArtworkSuppressionRequiresEveryPresentSourceToConfirmAbsence(): void
    {
        self::assertTrue(ArtworkFlags::suppressArtworkUrl('banner', true, 0, [['present' => true, 'flags' => 0]]));
        self::assertFalse(ArtworkFlags::suppressArtworkUrl('banner', true, null, [['present' => true, 'flags' => 0]]));
        self::assertFalse(ArtworkFlags::suppressArtworkUrl('banner', true, ArtworkFlags::BANNER, [['present' => false, 'flags' => null]]));
        self::assertTrue(ArtworkFlags::suppressArtworkUrl('banner', false, null, [['present' => true, 'flags' => 0]]));
    }

    /**
     * A Servarr mask can never suppress a poster (it keeps one on disk for its own UI
     * regardless of what its payload itemises), but a Plex mask still can. So a
     * Plex-only title with no thumb is still suppressed.
     */
    public function testAServarrMaskNeverSuppressesAPosterWhilePlexStillCan(): void
    {
        self::assertFalse(ArtworkFlags::suppressArtworkUrl('poster', true, 0, [['present' => true, 'flags' => 0]]));
        self::assertFalse(ArtworkFlags::suppressArtworkUrl('poster', true, 0, [['present' => false, 'flags' => null]]));
        self::assertTrue(ArtworkFlags::suppressArtworkUrl('poster', false, null, [['present' => true, 'flags' => 0]]));
    }

    public function testFanartSuppressionAcceptsEitherTitleOrArtistFanartBit(): void
    {
        self::assertFalse(ArtworkFlags::suppressArtworkUrl(
            'fanart',
            true,
            ArtworkFlags::ARTIST_FANART,
            [['present' => false, 'flags' => null]],
        ));
        self::assertTrue(ArtworkFlags::suppressArtworkUrl('fanart', true, ArtworkFlags::POSTER, [['present' => false, 'flags' => null]]));
    }

    public function testJellyfinAndEmbyCanKeepAnArtworkUrlAvailable(): void
    {
        self::assertFalse(ArtworkFlags::suppressArtworkUrl(
            'poster',
            false,
            null,
            [['present' => false, 'flags' => null], ['present' => true, 'flags' => ArtworkFlags::POSTER]],
        ));
        self::assertFalse(ArtworkFlags::suppressArtworkUrl(
            'fanart',
            false,
            null,
            [['present' => false, 'flags' => null], ['present' => true, 'flags' => null]],
        ));
        self::assertTrue(ArtworkFlags::suppressArtworkUrl(
            'banner',
            false,
            null,
            [['present' => false, 'flags' => null], ['present' => true, 'flags' => 0]],
        ));
    }

    // suppressArtworkUrl's default arm

    /**
     * An artwork type the flag vocabulary does not know has no bit to test, so nothing
     * can prove it absent. And the historical fetch-on-demand behavior is what a caller
     * gets. Removing the default arm would make the match throw on a type that reaches
     * it, taking the whole row render with it.
     */
    #[DataProvider('unknownArtworkTypes')]
    public function testAnUnknownArtworkTypeIsNeverSuppressed(string $type): void
    {
        self::assertFalse(ArtworkFlags::suppressArtworkUrl($type, true, 0, [['present' => true, 'flags' => 0]]));
    }

    /** @return array<string, array{string}> */
    public static function unknownArtworkTypes(): array
    {
        return [
            'a type from a newer build' => ['clearlogo'],
            'the empty type'            => [''],
            'a case variant of a known type' => ['Poster'],
        ];
    }
}
