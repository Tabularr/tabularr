<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Web\Config\DetailPanelLink;
use App\Web\Presenters\Logo;
use PHPUnit\Framework\TestCase;

/** Verifies each external link's URL for a series and a movie, and which sit in the Links chip. */
final class DetailPanelLinkTest extends TestCase
{
    private const array SERIES_IDS = [
        'tvdb_id' => '301824', 'tmdb_id' => '64464', 'imdb_id' => 'tt2879552', 'tvmaze_id' => '5529',
    ];

    private const array MOVIE_IDS = [
        'tvdb_id' => '151', 'tmdb_id' => '19913', 'imdb_id' => 'tt1022603', 'tvmaze_id' => '',
    ];

    public function testASeriesLinksToTheSeriesPagesInPanelOrder(): void
    {
        self::assertSame([
            'tvdb'    => 'https://thetvdb.com/dereferrer/series/301824',
            'tmdb'    => 'https://www.themoviedb.org/tv/64464',
            'imdb'    => 'https://www.imdb.com/title/tt2879552/',
            'tvmaze'  => 'https://www.tvmaze.com/shows/5529',
            'trakt'   => 'https://trakt.tv/search/tvdb/301824?id_type=show',
            'mdblist' => 'https://mdblist.com/show/tt2879552',
        ], self::column(DetailPanelLink::linksFor(self::SERIES_IDS, false), 'url'));
    }

    public function testAMovieLinksToTheMoviePagesInPanelOrder(): void
    {
        self::assertSame([
            'tvdb'       => 'https://thetvdb.com/dereferrer/movie/151',
            'tmdb'       => 'https://www.themoviedb.org/movie/19913',
            'imdb'       => 'https://www.imdb.com/title/tt1022603/',
            'trakt'      => 'https://trakt.tv/search/imdb/tt1022603?id_type=movie',
            'mdblist'    => 'https://mdblist.com/movie/tt1022603',
            'letterboxd' => 'https://letterboxd.com/tmdb/19913',
        ], self::column(DetailPanelLink::linksFor(self::MOVIE_IDS, true), 'url'));
    }

    public function testOnlyTheOriginalThreeHaveChipsOfTheirOwn(): void
    {
        self::assertSame(
            ['tvdb' => false, 'tmdb' => false, 'imdb' => false, 'tvmaze' => true, 'trakt' => true, 'mdblist' => true],
            self::column(DetailPanelLink::linksFor(self::SERIES_IDS, false), 'in_links_chip'),
        );
    }

    public function testOnlyASiteWithItsOwnIdShowsOne(): void
    {
        self::assertSame(
            ['tvdb' => '301824', 'tmdb' => '64464', 'imdb' => 'tt2879552', 'tvmaze' => '5529', 'trakt' => '', 'mdblist' => ''],
            self::column(DetailPanelLink::linksFor(self::SERIES_IDS, false), 'id'),
        );
    }

    public function testTraktFallsBackToTheImdbIdAndAZeroIdIsAbsent(): void
    {
        self::assertSame(
            ['imdb' => 'https://www.imdb.com/title/tt1/', 'trakt' => 'https://trakt.tv/search/imdb/tt1?id_type=show', 'mdblist' => 'https://mdblist.com/show/tt1'],
            self::column(DetailPanelLink::linksFor(['tvdb_id' => '0', 'imdb_id' => 'tt1'], false), 'url'),
        );
    }

    public function testATitleWithNoIdsHasNoLinks(): void
    {
        self::assertSame([], DetailPanelLink::linksFor([], false));
        self::assertSame([], DetailPanelLink::linksFor([], true));
    }

    public function testTraktUsesTmdbWhenOtherIdsAreAbsent(): void
    {
        self::assertSame('https://trakt.tv/search/tmdb/42?id_type=show', DetailPanelLink::Trakt->url(['tmdb_id' => '42'], false));
        self::assertSame('https://trakt.tv/search/tmdb/42?id_type=movie', DetailPanelLink::Trakt->url(['tvdb_id' => '17', 'tmdb_id' => '42'], true));
    }

    public function testLinkMetadataAndUrlsNormalizeAndEncodeIds(): void
    {
        self::assertSame('TVmaze', DetailPanelLink::TvMaze->label());
        self::assertTrue(DetailPanelLink::TvMaze->inLinksChip());
        self::assertFalse(DetailPanelLink::Imdb->inLinksChip());
        self::assertSame('a/b ?', DetailPanelLink::Tmdb->shownId(['tmdb_id' => ' a/b ? ']));
        self::assertSame('https://www.themoviedb.org/movie/a%2Fb%20%3F', DetailPanelLink::Tmdb->url(['tmdb_id' => ' a/b ? '], true));
        self::assertSame([], DetailPanelLink::linksFor(['tvdb_id' => ' 0 ', 'tmdb_id' => ' ', 'imdb_id' => ' 0 '], false));
        self::assertSame([
            'tvdb' => 'TVDB', 'tmdb' => 'TMDB', 'imdb' => 'IMDb', 'trakt' => 'Trakt',
            'mdblist' => 'MDBList', 'letterboxd' => 'Letterboxd',
        ], self::column(DetailPanelLink::linksFor(self::MOVIE_IDS, true), 'label'));
    }

    /** Every site's logo is a file the app serves, and so is the MusicBrainz one. */
    /** An entity's MusicBrainz page uses its path on the site, and an empty id or unknown entity has none. */
    public function testAMusicBrainzEntityLinksToItsPage(): void
    {
        self::assertSame('https://musicbrainz.org/release-group/group-id', DetailPanelLink::musicBrainzUrl('release_group', ' group-id '));
        self::assertSame('https://musicbrainz.org/track/a%2Fb', DetailPanelLink::musicBrainzUrl('track', 'a/b'));
        self::assertSame('', DetailPanelLink::musicBrainzUrl('release', ''));
        self::assertSame('', DetailPanelLink::musicBrainzUrl('label', 'label-id'));
    }

    public function testEverySiteHasALogoFile(): void
    {
        foreach (DetailPanelLink::cases() as $link) {
            self::assertTrue(Logo::exists($link->logo()), $link->label() . ' has no logo.');
        }
        self::assertTrue(Logo::exists(DetailPanelLink::MUSICBRAINZ_LOGO));
    }

    /** A site with no id of its own names the id it was found by, in the order its URL tries them. */
    public function testASiteWithoutItsOwnIdNamesTheIdItWasFoundBy(): void
    {
        self::assertSame(
            ['tvdb' => '', 'tmdb' => '', 'imdb' => '', 'tvmaze' => '', 'trakt' => 'TVDB', 'mdblist' => 'IMDb'],
            self::column(DetailPanelLink::linksFor(self::SERIES_IDS, false), 'found_by'),
        );
        self::assertSame(
            ['tvdb' => '', 'tmdb' => '', 'imdb' => '', 'trakt' => 'IMDb', 'mdblist' => 'IMDb', 'letterboxd' => 'TMDB'],
            self::column(DetailPanelLink::linksFor(self::MOVIE_IDS, true), 'found_by'),
        );
        self::assertSame('TMDB', DetailPanelLink::Trakt->foundBy(['tmdb_id' => '19913'], true));
    }

    /**
     * @param list<array{key: string, label: string, id: string, url: string, in_links_chip: bool, found_by: string}> $links
     * @return array<string, string|bool>
     */
    private static function column(array $links, string $field): array
    {
        $values = [];
        foreach ($links as $link) {
            $values[$link['key']] = $link[$field];
        }

        return $values;
    }
}
