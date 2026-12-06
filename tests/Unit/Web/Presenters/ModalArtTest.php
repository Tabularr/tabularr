<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\ModalArt;
use App\Web\Presenters\TitleBackdrop;
use PHPUnit\Framework\TestCase;

/** Pins which artwork a dialog's art header takes and its line of facts. */
final class ModalArtTest extends TestCase
{
    public function testTheBackdropIsTheFanartThenTheBannerThenThePoster(): void
    {
        self::assertSame('/f', ModalArt::fromArtwork(['fanart' => '/f', 'banner' => '/b', 'poster' => '/p'], 'Show', [])?->backdrop);
        self::assertSame('/b', ModalArt::fromArtwork(['fanart' => '', 'banner' => '/b', 'poster' => '/p'], 'Show', [])?->backdrop);
        self::assertSame('/p', ModalArt::fromArtwork(['fanart' => ' ', 'banner' => '', 'poster' => '/p'], 'Show', [])?->backdrop);
    }

    /**
     * A picture that fails to load hands the header to the title's next artwork, and the list
     * ends on the placeholder, so a header whose every picture fails shows the placeholder
     * rather than a plain color. Every artwork is drawn as it is, as the header drew it before.
     */
    public function testAFailedPictureHandsOverToTheOtherArtworkAndEndsOnThePlaceholder(): void
    {
        $art = ModalArt::fromArtwork(['fanart' => '/f', 'banner' => '/b', 'poster' => '/p'], 'Show', []);

        self::assertSame([
            ['url' => '/f', 'look' => TitleBackdrop::LOOK_ART],
            ['url' => '/b', 'look' => TitleBackdrop::LOOK_ART],
            ['url' => '/p', 'look' => TitleBackdrop::LOOK_ART],
            ['url' => TitleBackdrop::PLACEHOLDER, 'look' => TitleBackdrop::LOOK_PLACEHOLDER],
        ], $art?->backdrops->candidates);
        self::assertSame(
            [['url' => '/p', 'look' => TitleBackdrop::LOOK_ART], ['url' => TitleBackdrop::PLACEHOLDER, 'look' => TitleBackdrop::LOOK_PLACEHOLDER]],
            ModalArt::fromArtwork(['fanart' => '', 'poster' => '/p'], 'Show', [])?->backdrops->candidates,
        );
    }

    public function testATitleWithNoArtworkHasNoArt(): void
    {
        self::assertNull(ModalArt::fromArtwork(['fanart' => '', 'banner' => '', 'poster' => ''], 'Show', ['Sonarr Main']));
        self::assertNull(ModalArt::fromArtwork([], 'Show', []));
    }

    public function testTheFactsFollowTheYearAndSkipEmptyParts(): void
    {
        self::assertSame(['2007', 'Radarr Main'], ModalArt::fromArtwork(['fanart' => '/f', 'release_year' => 2007], 'Movie', ['Radarr Main', ''])?->meta);
        self::assertSame(['3 files'], ModalArt::fromArtwork(['fanart' => '/f', 'release_year' => 0], 'Movie', ['3 files'])?->meta);
    }
}
