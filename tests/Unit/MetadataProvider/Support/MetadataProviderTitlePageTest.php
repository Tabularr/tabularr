<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Support;

use App\MetadataProvider\Support\MetadataProviderTitlePage;
use App\MetadataProvider\Support\ProviderEditPage;
use PHPUnit\Framework\TestCase;

/** A title's page, its edit page, and the pages for searching, adding, and its seasons on each metadata provider's site, by kind. */
final class MetadataProviderTitlePageTest extends TestCase
{
    public function testATitlePageNamesTheProvidersId(): void
    {
        self::assertSame('https://www.themoviedb.org/movie/949', MetadataProviderTitlePage::url('themoviedb', 'movie', '949'));
        self::assertSame('https://thetvdb.com/dereferrer/series/334824', MetadataProviderTitlePage::url('thetvdb', 'series', '334824'));
        self::assertSame('', MetadataProviderTitlePage::url('themoviedb', 'movie', ' '));
    }

    /**
     * The edit page of a title opens at the part of it that holds a kind of data: TMDB's by the
     * section its edit page names in its address, and TheTVDB's on its edit page or its page of
     * translations, the links its own title pages show. A kind of data a provider has no page
     * for opens the edit page itself.
     */
    public function testEachEditPageOpensWhereItsKindOfDataIs(): void
    {
        self::assertSame('https://www.themoviedb.org/tv/70523/edit', MetadataProviderTitlePage::editUrl('themoviedb', 'series', '70523', ''));
        self::assertSame('https://www.themoviedb.org/movie/949/edit', MetadataProviderTitlePage::editUrl('themoviedb', 'movie', '949', ''));
        self::assertSame('https://www.themoviedb.org/tv/70523/edit?active_nav_item=external_ids', MetadataProviderTitlePage::editUrl('themoviedb', 'series', '70523', '', ProviderEditPage::Ids));
        self::assertSame('https://www.themoviedb.org/tv/70523/edit?active_nav_item=alternative_titles', MetadataProviderTitlePage::editUrl('themoviedb', 'series', '70523', '', ProviderEditPage::Names));
        self::assertSame('https://www.themoviedb.org/tv/70523/edit?active_nav_item=primary_facts', MetadataProviderTitlePage::editUrl('themoviedb', 'series', '70523', '', ProviderEditPage::Facts));
        self::assertSame('https://www.themoviedb.org/tv/70523/edit?active_nav_item=episode_groups', MetadataProviderTitlePage::editUrl('themoviedb', 'series', '70523', '', ProviderEditPage::EpisodeGroups));
        self::assertSame('https://www.themoviedb.org/tv/70523/edit?active_nav_item=content_ratings', MetadataProviderTitlePage::editUrl('themoviedb', 'series', '70523', '', ProviderEditPage::Ratings));
        self::assertSame('https://www.themoviedb.org/tv/70523/edit?active_nav_item=seasons', MetadataProviderTitlePage::editUrl('themoviedb', 'series', '70523', '', ProviderEditPage::Seasons));
        self::assertSame('https://www.themoviedb.org/movie/949/edit?active_nav_item=external_ids', MetadataProviderTitlePage::editUrl('themoviedb', 'movie', '949', '', ProviderEditPage::Ids));
        self::assertSame('https://www.themoviedb.org/movie/949/edit', MetadataProviderTitlePage::editUrl('themoviedb', 'movie', '949', '', ProviderEditPage::Seasons), 'A movie has no seasons, so its edit page opens.');
        self::assertSame('https://thetvdb.com/series/334824/edit', MetadataProviderTitlePage::editUrl('thetvdb', 'series', '334824', ''));
        self::assertSame('https://thetvdb.com/series/334824/edit', MetadataProviderTitlePage::editUrl('thetvdb', 'series', '334824', '', ProviderEditPage::Ids));
        self::assertSame('https://thetvdb.com/series/334824/translate', MetadataProviderTitlePage::editUrl('thetvdb', 'series', '334824', '', ProviderEditPage::Names));
        self::assertSame('https://thetvdb.com/dereferrer/series/334824#seasons-official', MetadataProviderTitlePage::editUrl('thetvdb', 'series', '334824', '', ProviderEditPage::Seasons));
        self::assertSame('https://thetvdb.com/movies/heat/edit', MetadataProviderTitlePage::editUrl('thetvdb', 'movie', '2187', 'heat'));
        self::assertSame('https://thetvdb.com/movies/heat/translations', MetadataProviderTitlePage::editUrl('thetvdb', 'movie', '2187', 'heat', ProviderEditPage::Names));
    }

    public function testAnEditPageItsPatternCannotFillIsNone(): void
    {
        self::assertSame('', MetadataProviderTitlePage::editUrl('thetvdb', 'movie', '2187', ''), 'TheTVDB names the pages of a movie by its slug alone.');
        self::assertSame('', MetadataProviderTitlePage::editUrl('thetvdb', 'series', '', 'dark'));
        self::assertSame('', MetadataProviderTitlePage::editUrl('themoviedb', 'album', '949', ''));
        self::assertSame('', MetadataProviderTitlePage::editUrl('sonarr', 'series', '1', 'dark'));
    }

    public function testASearchPageNamesTheKindAndTheName(): void
    {
        self::assertSame('https://www.themoviedb.org/search/tv?query=Heart%20Medicine', MetadataProviderTitlePage::searchUrl('themoviedb', 'series', 'Heart Medicine'));
        self::assertSame('https://www.themoviedb.org/search/movie?query=Battle%20Angel', MetadataProviderTitlePage::searchUrl('themoviedb', 'movie', 'Battle Angel'));
        self::assertSame('https://thetvdb.com/search?query=Battle%20Angel&menu%5Btype%5D=movie', MetadataProviderTitlePage::searchUrl('thetvdb', 'movie', 'Battle Angel'));
        self::assertSame('https://thetvdb.com/search?query=Elena%20of%20Avalor&menu%5Btype%5D=series', MetadataProviderTitlePage::searchUrl('thetvdb', 'series', 'Elena of Avalor'));
        self::assertSame('https://www.themoviedb.org/search/tv?query=%26%3F%23%2F', MetadataProviderTitlePage::searchUrl('themoviedb', 'series', '&?#/'), 'Every character of a name stays in the query.');
        self::assertSame('', MetadataProviderTitlePage::searchUrl('themoviedb', 'series', ' '));
        self::assertSame('', MetadataProviderTitlePage::searchUrl('sonarr', 'series', 'Dark'));
    }

    public function testTmdbsAddPagesGoThroughItsSignInAndTheTvdbsDoNot(): void
    {
        self::assertSame('https://www.themoviedb.org/login?redirect=%2Ftv%2Fnew', MetadataProviderTitlePage::addUrl('themoviedb', 'series'));
        self::assertSame('https://www.themoviedb.org/login?redirect=%2Fmovie%2Fnew', MetadataProviderTitlePage::addUrl('themoviedb', 'movie'));
        self::assertSame('https://thetvdb.com/movies/create', MetadataProviderTitlePage::addUrl('thetvdb', 'movie'));
        self::assertSame('https://thetvdb.com/series/create', MetadataProviderTitlePage::addUrl('thetvdb', 'series'));
        self::assertSame('', MetadataProviderTitlePage::addUrl('themoviedb', 'album'));
    }

    public function testTheSeasonsPageIsTmdbsEpisodeGroupsAndTheTvdbsOfficialSeasons(): void
    {
        self::assertSame('https://www.themoviedb.org/tv/1396/edit?active_nav_item=episode_groups', MetadataProviderTitlePage::seasonsUrl('themoviedb', '1396'));
        self::assertSame('https://thetvdb.com/dereferrer/series/312964#seasons-official', MetadataProviderTitlePage::seasonsUrl('thetvdb', '312964'));
        self::assertSame('', MetadataProviderTitlePage::seasonsUrl('thetvdb', ''));
        self::assertSame('', MetadataProviderTitlePage::seasonsUrl('sonarr', '1'));
    }

    /**
     * TheTVDB's series page, which its slug names, opens on the series' seasons with `#seasons`
     * and loads at once, where the page of every season in one order loads slowly, so a series
     * whose slug is kept opens there. Its orders are tabs on that page, and a fragment that names
     * an order other than the aired order opens the aired order all the same. A series with no slug
     * yet opens the page by its ID.
     */
    public function testTheTvdbsSeasonsLinkOpensTheSeriesPageOnItsSeasons(): void
    {
        self::assertSame('https://thetvdb.com/series/detective-conan#seasons', MetadataProviderTitlePage::seasonsUrl('thetvdb', '72454', 'detective-conan'));
        self::assertSame('https://thetvdb.com/dereferrer/series/81189#seasons-official', MetadataProviderTitlePage::seasonsUrl('thetvdb', '81189', ''), 'With no slug the page by ID is the one that opens.');
        self::assertSame('https://thetvdb.com/series/a%2Fb#seasons', MetadataProviderTitlePage::seasonsUrl('thetvdb', '1', 'a/b'), 'A slug stays one part of the path.');
        self::assertSame('https://www.themoviedb.org/tv/1396/edit?active_nav_item=episode_groups', MetadataProviderTitlePage::seasonsUrl('themoviedb', '1396', 'breaking-bad'), 'TMDB keeps its one page.');
        self::assertSame('', MetadataProviderTitlePage::seasonsUrl('thetvdb', '', 'breaking-bad'), 'A series with no ID on the site gets no link.');
    }
}
