<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Web\Config\Icon;
use App\Web\Presenters\MediaKindIcons;
use PHPUnit\Framework\TestCase;

final class MediaKindIconsTest extends TestCase
{
    /** A music library is a disc of the library family, and a path with no kind is of the Other type, which has shapes. */
    public function testALibraryOfEachKindHasItsGlyph(): void
    {
        self::assertSame(
            [Icon::MovieType, Icon::SeriesType, Icon::MusicLibraryType, Icon::OtherLibraryType],
            [
                MediaKindIcons::library(MediaKind::Movie),
                MediaKindIcons::library(MediaKind::Series),
                MediaKindIcons::library(MediaKind::Music),
                MediaKindIcons::library(null),
            ],
        );
    }

    /** A music title is an album, and an entry of a movie does not exist. */
    public function testATitleAndAnEntryOfEachKindHaveTheirGlyphs(): void
    {
        self::assertSame(
            [
                [Icon::MovieType, null],
                [Icon::SeriesType, Icon::EpisodeType],
                [Icon::AlbumType, Icon::TrackType],
            ],
            array_map(
                static fn(MediaKind $kind): array => [MediaKindIcons::title($kind), MediaKindIcons::entry($kind)],
                MediaKind::cases(),
            ),
        );
    }
}
