<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\ByteFormatter;
use App\Core\Utils\DateFormatter;
use App\Web\Presenters\LibraryPeekCard;
use App\Web\Presenters\TitleBackdrop;
use App\Web\Repositories\TitleDetailsSummary;
use PHPUnit\Framework\TestCase;

/** Verifies the card a shelf poster opens, per kind, and the partial that draws it. */
final class LibraryPeekCardTest extends TestCase
{
    public function testASeriesCardReadsItsSourcesAndItsFiles(): void
    {
        $card = LibraryPeekCard::build(self::detail('series'), self::summary('series'), self::textLists(), new ByteFormatter());

        self::assertSame(['Series', '2023', 'Continuing', 'Nippon TV'], $card->meta);
        self::assertSame([['label' => 'IMDb', 'value' => '9', 'logo' => 'imdb'], ['label' => 'RT Critics', 'value' => '100%', 'logo' => 'rottentomatoes']], $card->ratings);
        self::assertSame('An elf mage outlives her party.', $card->overview);
        self::assertSame(['2 seasons', '38 files', '41.60 GB'], $card->inLibrary);
        self::assertSame(['HEVC 1080p', 'FLAC 2.0', '2 subtitle languages'], $card->tracks);
        self::assertSame(['Animation', 'Adventure', 'Fantasy', 'Drama'], $card->genres);
        self::assertSame(['sonarr', 'plex'], array_column($card->sources, 'key'));
        self::assertSame(['IMDb'], array_column($card->sites, 'label'));
        self::assertSame('/media/fanart.jpg', $card->backdrop->first()['url']);
        self::assertSame(1_700_000_000, $card->addedAt);
        self::assertSame('/media/Series/Frieren', $card->titlePath);
        self::assertFalse($card->isAlbum);
    }

    /** The overview the merge picked is the card's, whichever source gave it. */
    public function testTheCardShowsTheMergedOverview(): void
    {
        $detail = ['summary' => 'The Plex summary.'] + self::detail('series');

        self::assertSame('The Plex summary.', LibraryPeekCard::build($detail, null, [], new ByteFormatter())->overview);
    }

    public function testAMovieCardAddsItsRuntimeAndNamesNoGroups(): void
    {
        $card = LibraryPeekCard::build(self::detail('movie'), self::summary('movie'), [], new ByteFormatter());

        self::assertSame(['38 files', '41.60 GB', '2h 46m'], $card->inLibrary);
    }

    /** An album's status is its artist's, so the card leaves it out and names the label. */
    public function testAnAlbumCardDropsTheArtistsStatusAndLinksMusicBrainz(): void
    {
        $detail = self::detail('album');
        $detail['musicbrainz_links'] = [
            ['entity' => 'release', 'label' => 'Release', 'id' => 'r1', 'url' => 'https://musicbrainz.org/release/r1'],
            ['entity' => 'release_group', 'label' => 'Release Group', 'id' => 'g1', 'url' => 'https://musicbrainz.org/release-group/g1'],
        ];
        $card = LibraryPeekCard::build($detail, self::summary('album'), [], new ByteFormatter());

        self::assertTrue($card->isAlbum);
        self::assertSame(['Album', '2023', 'Sub Pop'], $card->meta);
        self::assertSame(['IMDb', 'MusicBrainz Release'], array_column($card->sites, 'label'));
    }

    /** A title with no artwork of its own past the poster still has a backdrop. */
    public function testTheBackdropFallsBackToTheBannerThenThePoster(): void
    {
        $detail = self::detail('series');
        $detail['fanart'] = '';
        self::assertSame('/media/banner.jpg', LibraryPeekCard::build($detail, null, [], new ByteFormatter())->backdrop->first()['url']);
        $detail['banner'] = '';
        self::assertSame('/media/poster.jpg', LibraryPeekCard::build($detail, null, [], new ByteFormatter())->backdrop->first()['url']);
    }

    /** The card's header ends on the placeholder, so a title with no artwork, or whose artwork fails, still draws a picture. */
    public function testTheBackdropEndsOnThePlaceholder(): void
    {
        $detail = self::detail('series');
        self::assertSame(
            ['/media/fanart.jpg', '/media/banner.jpg', '/media/poster.jpg', TitleBackdrop::PLACEHOLDER],
            array_column(LibraryPeekCard::build($detail, null, [], new ByteFormatter())->backdrop->candidates, 'url'),
        );
        $detail['fanart'] = $detail['banner'] = $detail['poster'] = '';
        self::assertSame(
            ['url' => TitleBackdrop::PLACEHOLDER, 'look' => TitleBackdrop::LOOK_PLACEHOLDER],
            LibraryPeekCard::build($detail, null, [], new ByteFormatter())->backdrop->first(),
        );
    }

    public function testACardWithoutItsFileSummaryStillReads(): void
    {
        $card = LibraryPeekCard::build(self::detail('series'), null, [], new ByteFormatter());

        self::assertSame(['Series', '2023'], $card->meta);
        self::assertSame([], $card->inLibrary);
        self::assertNull($card->addedAt);
    }

    public function testThePartialDrawsTheCardAndItsOpenAction(): void
    {
        $card = LibraryPeekCard::build(self::detail('series'), self::summary('series'), self::textLists(), new ByteFormatter());
        $dateFormatter = new DateFormatter();

        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/library-peek-card.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        self::assertStringContainsString('<h3 class="library-stats-peek__title"><bdi>Frieren &amp; Co</bdi></h3>', $html);
        self::assertStringContainsString('background-image:url(/media/fanart.jpg)', $html);
        $probeNext = preg_match('~<img src="/media/fanart\.jpg" data-action-error="detail-panel\.header-fallback" data-backdrop-next="([^"]*)" hidden alt="">~', $html, $probe) === 1 ? $probe[1] : '';
        $nextImages = json_decode(html_entity_decode($probeNext, ENT_QUOTES, 'UTF-8'), true);
        self::assertIsArray($nextImages);
        $nextUrls = array_map(static fn(mixed $image): string => is_array($image) && is_string($image['url'] ?? null) ? $image['url'] : '', $nextImages);
        self::assertMatchesRegularExpression(
            '~^/media/banner\.jpg /media/poster\.jpg ' . preg_quote(TitleBackdrop::PLACEHOLDER, '~') . '\?v=[0-9a-f]{16}$~',
            implode(' ', $nextUrls),
        );
        self::assertStringContainsString('<dt>Added</dt>', $html);
        self::assertStringContainsString('<dd class="parts parts--cut" title="2 seasons, 38 files, 41.60 GB" data-title-value><span>2 seasons</span> <span>38 files</span> <span>41.60 GB</span></dd>', $html);
        self::assertStringContainsString('data-action="library-band.open-title"', $html);
        self::assertStringContainsString('data-title-id="12"', $html);
        self::assertStringContainsString('data-title-path="/media/Series/Frieren"', $html);
        self::assertStringContainsString('href="https://sonarr.local/series/frieren"', $html);
        self::assertStringContainsString('Open in the Table', $html);
    }

    /** @return array<string, mixed> */
    private static function detail(string $kind): array
    {
        return [
            'id' => 12,
            'title' => 'Frieren & Co',
            'kind' => $kind,
            'release_year' => 2023,
            'poster' => '/media/poster.jpg',
            'banner' => '/media/banner.jpg',
            'fanart' => '/media/fanart.jpg',
            'title_path' => '/media/Series/Frieren',
            'media_manager_link' => ['available' => true, 'url' => 'https://sonarr.local/series/frieren', 'label' => 'Sonarr', 'type' => 'sonarr'],
            'media_manager_details' => ['summary' => 'An elf mage outlives her party.', 'rating_imdb' => 9.0, 'rating_rt_critic' => 100],
            'plex_link' => ['available' => true, 'url' => 'https://plex.local/title/12'],
            'plex_details' => ['summary' => 'The Plex summary.'],
            'external_links' => [
                ['label' => 'IMDb', 'url' => 'https://www.imdb.com/title/tt1', 'id' => 'tt1'],
                ['label' => 'Trakt', 'url' => 'https://trakt.tv/shows/1', 'in_links_chip' => true],
            ],
        ];
    }

    private static function summary(string $kind): TitleDetailsSummary
    {
        return new TitleDetailsSummary(
            id: 12,
            kind: $kind,
            releaseYear: '2023',
            createdAt: '2026-08-13',
            status: 'continuing',
            releaseDate: '',
            originalLanguage: 'ja',
            certification: '',
            runtime: 9960.0,
            studio: 'Nippon TV',
            musicLabel: 'Sub Pop',
            fileCount: 38,
            totalSize: 44_667_659_879,
            totalDuration: 0.0,
            groupCount: 2,
            memberCount: 28,
            videoFormats: ['HEVC 1080p' => 38],
            audioFormats: ['FLAC 2.0' => 38],
            subtitleFormats: [],
            audioLanguages: ['ja' => 38],
            subtitleLanguages: ['en' => 38, 'de' => 12],
            addedAt: 1_700_000_000,
        );
    }

    /** @return array<string, array<string, list<string>>> */
    private static function textLists(): array
    {
        return ['media_manager' => ['genres' => ['Animation', 'Adventure', 'Fantasy', 'Drama', 'Comedy']]];
    }
}
