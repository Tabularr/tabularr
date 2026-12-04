<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Models;

use App\Library\Models\ArtworkFlags;
use App\Library\Models\ArtworkKind;
use PHPUnit\Framework\TestCase;

/** Covers {@see ArtworkKind}: the route names and the availability bit of each kind. */
final class ArtworkKindTest extends TestCase
{
    public function testEachKindHasItsRouteNameAndBit(): void
    {
        self::assertSame(['poster', 'fanart', 'banner', 'clearlogo', 'square'], array_map(static fn(ArtworkKind $kind): string => $kind->value, ArtworkKind::cases()));
        self::assertSame(ArtworkFlags::POSTER, ArtworkKind::Poster->bit());
        self::assertSame(ArtworkFlags::FANART, ArtworkKind::Fanart->bit());
        self::assertSame(ArtworkFlags::BANNER, ArtworkKind::Banner->bit());
        self::assertNull(ArtworkKind::ClearLogo->bit());
        self::assertNull(ArtworkKind::SquareArt->bit());
    }
}
