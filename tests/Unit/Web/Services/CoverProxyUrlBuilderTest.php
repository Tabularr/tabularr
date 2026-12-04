<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Library\Models\ArtworkFlags;
use App\Library\Models\ArtworkKind;
use App\Web\Services\CoverProxyUrlBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see CoverProxyUrlBuilder::build}. The single authority for the local
 * `/MediaCover/{id}/{file}?connection_id=` URL shape.
 *
 * Pinned: both id guards (a missing/non-positive title id or connection id yields '' so no
 * cover is shown rather than one routed to the wrong instance), and the exact assembled shape.
 */
final class CoverProxyUrlBuilderTest extends TestCase
{
    /** The file segment is the kind's name, the MediaCover file name the app's links have always used. */
    public function testTheFileSegmentIsTheKindsName(): void
    {
        self::assertSame('/MediaCover/42/banner.jpg?connection_id=3', (new CoverProxyUrlBuilder())->build(42, 3, ArtworkKind::Banner, ArtworkFlags::BANNER));
        self::assertSame('/MediaCover/42/fanart.jpg?connection_id=3', (new CoverProxyUrlBuilder())->build(42, 3, ArtworkKind::Fanart, ArtworkFlags::FANART));
    }

    public function testBuildsTheProxyUrlWhenBothIdsAreValid(): void
    {
        $url = (new CoverProxyUrlBuilder())->build(42, 3, ArtworkKind::Poster);

        self::assertSame('/MediaCover/42/poster.jpg?connection_id=3', $url);
    }

    public function testKnownAbsentArtworkReturnsAnEmptyUrlWhileUnknownRemainsFetchable(): void
    {
        $builder = new CoverProxyUrlBuilder();

        self::assertSame('', $builder->build(42, 3, ArtworkKind::Banner, 0));
        self::assertSame(
            '/MediaCover/42/banner.jpg?connection_id=3',
            $builder->build(42, 3, ArtworkKind::Banner, null),
        );
        self::assertSame(
            '/MediaCover/42/banner.jpg?connection_id=3',
            $builder->build(42, 3, ArtworkKind::Banner, ArtworkFlags::BANNER),
        );
        self::assertSame('', $builder->build(42, 3, ArtworkKind::Fanart, ArtworkFlags::ARTIST_FANART));
    }

    /**
     * A Servarr instance keeps a poster on disk for its own UI even when its payload
     * itemises none. Audited live, every wrong claim of absence was a poster. So a
     * poster URL must survive any Servarr mask. See ArtworkFlags::SERVARR_UNPROVABLE_ABSENCE.
     */
    public function testAPosterUrlSurvivesEvenAServarrMaskThatOmitsThePosterBit(): void
    {
        $builder = new CoverProxyUrlBuilder();

        self::assertSame('/MediaCover/42/poster.jpg?connection_id=3', $builder->build(42, 3, ArtworkKind::Poster, 0));
        self::assertSame(
            '/MediaCover/42/poster.jpg?connection_id=3',
            $builder->build(42, 3, ArtworkKind::Poster, ArtworkFlags::BANNER | ArtworkFlags::FANART),
        );
    }

    /** @return array<string, array{0: ?int, 1: ?int}> */
    public static function invalidIdProvider(): array
    {
        return [
            'null title'        => [null, 3],
            'zero title'        => [0, 3],
            'negative title'    => [-1, 3],
            'null connection'   => [42, null],
            'zero connection'   => [42, 0],
            'negative conn'     => [42, -5],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidIdProvider')]
    public function testReturnsEmptyStringWhenEitherIdIsMissingOrNonPositive(?int $titleId, ?int $connId): void
    {
        self::assertSame('', (new CoverProxyUrlBuilder())->build($titleId, $connId, ArtworkKind::Poster));
    }
}
