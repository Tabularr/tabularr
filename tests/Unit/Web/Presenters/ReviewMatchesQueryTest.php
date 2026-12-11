<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Web\Http\Request;
use App\Web\Presenters\CompareSide;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\MatchesArea;
use App\Web\Presenters\ReviewMatchesQuery;
use PHPUnit\Framework\TestCase;

/** Metadata Matches' view, type and page, read from the address and written back to it. */
final class ReviewMatchesQueryTest extends TestCase
{
    private const array PROVIDERS = ['themoviedb', 'thetvdb'];

    public function testTheDefaultsLeaveTheAddressWithItsAreaAndView(): void
    {
        $query = new ReviewMatchesQuery(providers: self::PROVIDERS);

        self::assertSame(ReviewMatchesQuery::NOT_FOUND, $query->view);
        self::assertNull($query->missingProvider());
        self::assertSame([MediaKind::Movie, MediaKind::Series], $query->kinds());
        self::assertSame('/metadata-matches/titles?view=notfound', $query->url());
        self::assertSame('/partials/metadata-matches?view=notfound', $query->url(partial: true));
    }

    public function testItOpensAtTwentyFiveRowsAndKeepsASizeThePersonPicked(): void
    {
        self::assertSame(25, (new ReviewMatchesQuery(providers: self::PROVIDERS))->pageSize);
        self::assertSame(25, ReviewMatchesQuery::fromRequest(new Request('GET', '/metadata-matches/titles?view=notfound'), self::PROVIDERS)->pageSize);

        $picked = ReviewMatchesQuery::fromRequest(new Request('GET', '/metadata-matches/titles?view=notfound', ['page_size' => '50']), self::PROVIDERS);

        self::assertSame(50, $picked->pageSize);
        self::assertSame('/metadata-matches/titles?view=notfound&page_size=50', $picked->url());
        self::assertSame(25, (new ReviewMatchesQuery(pageSize: 7, providers: self::PROVIDERS))->pageSize, 'A size never offered opens at the default.');
    }

    public function testTheMenuOffersTheSizesTheOtherListsDoAndTwentyOpensAtTheDefault(): void
    {
        self::assertSame([10, 25, 50, 100], SettingsRegistry::METADATA_PROVIDER_REVIEW_PAGE_SIZES);

        $twenty = ReviewMatchesQuery::fromRequest(new Request('GET', '/metadata-matches/titles?view=notfound', ['page_size' => '20']), self::PROVIDERS);

        self::assertSame(25, $twenty->pageSize, 'An address saying 20 rows opens at 25.');
        self::assertSame('/metadata-matches/titles?view=notfound', $twenty->url());
    }

    public function testAMissingViewNamesItsProvider(): void
    {
        $query = new ReviewMatchesQuery('missing-thetvdb', 'series', 3, 50, self::PROVIDERS);

        self::assertSame('thetvdb', $query->missingProvider());
        self::assertSame([MediaKind::Series], $query->kinds());
        self::assertSame('/metadata-matches/titles?view=missing-thetvdb&type=series&page=3&page_size=50', $query->url());
    }

    /** A Matched view names its provider as a Missing view does, lives under Title Matching, and keeps its search and type. */
    public function testAMatchedViewNamesItsProvider(): void
    {
        $query = new ReviewMatchesQuery('matched-themoviedb', 'movie', 2, 25, self::PROVIDERS, search: 'heat');

        self::assertSame('themoviedb', $query->matchedProvider());
        self::assertNull($query->missingProvider());
        self::assertSame(MatchesArea::Titles, $query->area());
        self::assertSame('/metadata-matches/titles?view=matched-themoviedb&type=movie&q=heat&page=2', $query->url());
        self::assertSame('matched-themoviedb', $query->withPage(3)->view, 'Another page keeps the view.');
        self::assertSame('matched-themoviedb', $query->withType('series')->view, 'Another type keeps the view.');
        self::assertSame(ReviewMatchesQuery::NOT_FOUND, (new ReviewMatchesQuery('matched-plex', providers: self::PROVIDERS))->view, 'A provider with no Matched view reads as the default.');
        self::assertNull((new ReviewMatchesQuery('missing-thetvdb', providers: self::PROVIDERS))->matchedProvider());
    }

    public function testHiddenIsAViewOfItsOwnThatKeepsItsPage(): void
    {
        $query = new ReviewMatchesQuery('hidden', 'movie', 2, 25, self::PROVIDERS);

        self::assertTrue($query->isHidden());
        self::assertNull($query->missingProvider());
        self::assertSame('/metadata-matches/titles?view=hidden&type=movie&page=2', $query->url());
        self::assertSame('/metadata-matches/titles?view=hidden&type=movie&page=3', $query->withPage(3)->url(), 'Another page keeps Hidden.');
        self::assertFalse((new ReviewMatchesQuery(providers: self::PROVIDERS))->isHidden());
    }

    /** Hidden keeps its titles or its files in its group, and any other group reads as none, which the page fills in. */
    public function testHiddenKeepsItsTitlesOrItsFilesInItsGroup(): void
    {
        $files = new ReviewMatchesQuery('hidden', '', 1, 25, self::PROVIDERS, 'files');

        self::assertTrue($files->isHiddenFiles());
        self::assertSame('/metadata-matches/titles?view=hidden&group=files', $files->url());
        self::assertSame('/metadata-matches/titles?view=hidden&group=titles', $files->url(['group' => 'titles']));
        self::assertFalse((new ReviewMatchesQuery('hidden', '', 1, 25, self::PROVIDERS, 'titles'))->isHiddenFiles());
        self::assertSame('', (new ReviewMatchesQuery('hidden', '', 1, 25, self::PROVIDERS, 'another'))->group);
        self::assertSame('', (new ReviewMatchesQuery(ReviewMatchesQuery::NOT_FOUND, '', 1, 25, self::PROVIDERS, 'files'))->group, 'Only Hidden has files.');
        self::assertTrue((new ReviewMatchesQuery('hidden', '', 1, 25, self::PROVIDERS))->withGroup('files')->isHiddenFiles());
    }

    public function testWrongInMediaServerCanBeNarrowedToOneSeries(): void
    {
        $query = new ReviewMatchesQuery('wrong', 'all', 2, 25, self::PROVIDERS, 'needs', 7);

        self::assertSame('/metadata-matches/servers?view=wrong&group=needs&title=7&page=2', $query->url());
        self::assertSame('/metadata-matches/servers?view=wrong&group=switch&title=7', $query->url(['group' => 'switch']), 'The other half keeps the series.');
        self::assertSame('/metadata-matches/servers?view=wrong&group=needs', $query->url(['title' => 0]), 'The filter comes off.');
        self::assertSame('/metadata-matches/titles?view=moved', $query->url(['view' => 'moved']), 'Another view is of every title.');
        self::assertSame(7, $query->withPage(3)->titleId);
        self::assertStringContainsString('title=7', $query->refreshUrl());
        self::assertNull((new ReviewMatchesQuery('orders', titleId: 7))->titleId);
        self::assertNull((new ReviewMatchesQuery('wrong', titleId: 0))->titleId);
    }

    public function testEpisodeOrdersAndWrongInMediaServerKeepTheirGroup(): void
    {
        $orders = new ReviewMatchesQuery('orders', 'all', 2, 25, self::PROVIDERS, 'switch');
        self::assertTrue($orders->isOrders());
        self::assertSame(EpisodeOrderGroup::Switch, $orders->orderGroup());
        self::assertSame('/metadata-matches/episodes?view=orders&group=switch&page=2', $orders->url());

        $first = new ReviewMatchesQuery('orders', 'all', 1, 25, self::PROVIDERS, 'nonsense');
        self::assertSame(EpisodeOrderGroup::Needs, $first->orderGroup());

        $wrong = new ReviewMatchesQuery('wrong', 'all', 1, 25, self::PROVIDERS, 'needs');
        self::assertTrue($wrong->isWrong());
        self::assertSame(EpisodeOrderGroup::Needs, $wrong->serverHalf());
        self::assertSame('/metadata-matches/servers?view=wrong&group=needs', $wrong->url());
        self::assertSame('', (new ReviewMatchesQuery(ReviewMatchesQuery::NOT_FOUND, 'all', 1, 25, self::PROVIDERS, 'another'))->group);
    }

    public function testAValueThePageDoesNotOfferReadsAsTheDefault(): void
    {
        $query = new ReviewMatchesQuery('missing-plex', 'music', -4, 37, self::PROVIDERS);

        self::assertSame(ReviewMatchesQuery::NOT_FOUND, $query->view);
        self::assertNull($query->kind);
        self::assertSame(ReviewMatchesQuery::ALL, $query->type());
        self::assertSame(1, $query->page);
        self::assertSame('/metadata-matches/titles?view=notfound', $query->url());
    }

    /**
     * A view the address names that is not there, an unknown one or the Missing view of a
     * provider that is turned off, opens No Match and keeps the name the address asked for on
     * every page of No Match, so the page can say so, while every address the page writes names
     * No Match. A redirect keeps the name with askedUrl().
     */
    public function testAViewTheAddressNamesThatIsNotThereIsKeptForTheLineThatSaysSo(): void
    {
        $unknown = new ReviewMatchesQuery('nothing', providers: self::PROVIDERS, search: 'star');
        $off = new ReviewMatchesQuery('missing-thetvdb', providers: ['themoviedb']);

        self::assertSame([ReviewMatchesQuery::NOT_FOUND, 'nothing'], [$unknown->view, $unknown->asked]);
        self::assertSame([ReviewMatchesQuery::NOT_FOUND, 'missing-thetvdb'], [$off->view, $off->asked]);
        self::assertSame('nothing', $unknown->withPage(2)->asked, 'Another page of No Match still says so.');
        self::assertSame('missing-thetvdb', $off->withPage(2)->asked);
        self::assertSame('', $unknown->withType('movie')->asked, 'A kind chosen on the page is a choice of No Match.');
        self::assertSame('', (new ReviewMatchesQuery('missing-thetvdb', providers: self::PROVIDERS))->asked);
        self::assertSame('', (new ReviewMatchesQuery(providers: self::PROVIDERS))->asked);
        self::assertSame('', (new ReviewMatchesQuery('', providers: self::PROVIDERS))->asked, 'An empty view names nothing.');
        self::assertSame('/metadata-matches/titles?view=notfound&q=star', $unknown->url());
        self::assertSame('/metadata-matches/titles?view=nothing&q=star', $unknown->askedUrl());
        self::assertSame('/metadata-matches/titles?view=missing-thetvdb', $off->askedUrl());
    }

    public function testChangingTheViewOrTypeGoesBackToTheFirstPage(): void
    {
        $query = new ReviewMatchesQuery(ReviewMatchesQuery::NOT_FOUND, 'movie', 4, 25, self::PROVIDERS);

        self::assertSame('/partials/metadata-matches?view=missing-themoviedb', $query->url(['view' => 'missing-themoviedb'], partial: true), 'Another view opens on its own start type.');
        self::assertSame('/metadata-matches/titles?view=notfound&type=series', $query->url(['type' => 'series']));
        self::assertSame('/metadata-matches/titles?view=notfound&type=movie&page=2', $query->url(['page' => 2]));
    }

    public function testThePagerTemplatesKeepTheirPlaceholderAndLeaveTheSizeToTheControl(): void
    {
        $query = new ReviewMatchesQuery('missing-themoviedb', 'all', 2, 100, self::PROVIDERS);

        self::assertSame('/partials/metadata-matches?view=missing-themoviedb&page={page}&page_size=100', $query->url(['page' => '{page}'], partial: true));
        self::assertSame('/partials/metadata-matches?view=missing-themoviedb', $query->url(['page' => 1, 'page_size' => null], partial: true));
    }

    /**
     * The search lives in the address beside the view, so a reload, Back, and the pager keep it.
     * A change of view, type, or group keeps it and goes back to the first page, a blank search
     * is left out, and the search field that sends its own text leaves it out of its address.
     */
    public function testTheSearchStaysInTheAddressAndAChangeOfItGoesBackToTheFirstPage(): void
    {
        $query = new ReviewMatchesQuery('hidden', 'movie', 3, 25, self::PROVIDERS, search: '  100% Wolf  ');

        self::assertSame('100% Wolf', $query->search);
        self::assertSame('100% Wolf', $query->titleSearch()?->text);
        self::assertSame('/metadata-matches/titles?view=hidden&type=movie&q=100%25%20Wolf&page=3', $query->url());
        self::assertSame('/partials/metadata-matches?view=missing-themoviedb&q=100%25%20Wolf', $query->url(['view' => 'missing-themoviedb'], partial: true));
        self::assertSame('/metadata-matches/titles?view=hidden&type=movie', $query->url(['q' => null]));
        self::assertSame('/metadata-matches/titles?view=hidden&type=movie&q=100%25%20Wolf&page=4', $query->withPage(4)->url());
        self::assertNull((new ReviewMatchesQuery(search: "	 "))->titleSearch());
        self::assertSame('/metadata-matches/titles?view=notfound', (new ReviewMatchesQuery(search: '   '))->url());
    }

    /**
     * The CSV file of Episodes and of Media Server Matching holds the rows the page
     * shows, so its address carries the group, the one series, and the search the page shows.
     */
    public function testTheCsvFileKeepsTheGroupTheSeriesAndTheSearchOfThePage(): void
    {
        $orders = new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, providers: self::PROVIDERS, group: 'unmatched', search: 'Alien & "Co"');
        $wrong = new ReviewMatchesQuery(ReviewMatchesQuery::WRONG, providers: self::PROVIDERS, group: 'needs', titleId: 7, search: 'star');

        self::assertSame('/ui/metadata-matches/episode-orders.csv?group=unmatched&q=Alien%20%26%20%22Co%22', $orders->csvUrl());
        self::assertSame('/ui/metadata-matches/wrong-episodes.csv?group=needs&title=7&q=star', $wrong->csvUrl());
        self::assertSame('/ui/metadata-matches/episode-orders.csv?group=needs', (new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, providers: self::PROVIDERS))->csvUrl());
        self::assertSame('/ui/metadata-matches/wrong-episodes.csv?group=switch', (new ReviewMatchesQuery(ReviewMatchesQuery::WRONG, providers: self::PROVIDERS))->csvUrl());
        self::assertNull((new ReviewMatchesQuery(providers: self::PROVIDERS, search: 'star'))->csvUrl(), 'Needs Review has no CSV file.');
    }

    /**
     * Each view lives under the address of its area, and a view opens on the type it starts on,
     * which the address leaves out, so Missing TheTVDB opens on series when a movie does not need
     * TheTVDB, and a change to another view goes to that view's own start.
     */
    public function testEachViewLivesInItsAreaAndOpensOnItsStartType(): void
    {
        $starts = ['missing-thetvdb' => 'series', 'missing-themoviedb' => 'movie'];
        $tvdb = ReviewMatchesQuery::fromRequest(new Request('GET', '/metadata-matches/titles', ['view' => 'missing-thetvdb']), self::PROVIDERS, $starts);

        self::assertSame('series', $tvdb->type());
        self::assertSame([MediaKind::Series], $tvdb->kinds());
        self::assertSame('/metadata-matches/titles?view=missing-thetvdb', $tvdb->url());
        self::assertSame('/metadata-matches/titles?view=missing-thetvdb&type=all', $tvdb->url(['type' => 'all']), 'All is a choice away from the start, so the address says it.');
        self::assertSame('/metadata-matches/titles?view=missing-themoviedb', $tvdb->url(['view' => 'missing-themoviedb']), 'Missing TMDB opens on its own start, movies.');
        self::assertSame('/metadata-matches/titles?view=notfound', (new ReviewMatchesQuery(ReviewMatchesQuery::NOT_FOUND, providers: self::PROVIDERS))->url());
        self::assertSame('/metadata-matches/servers?view=wrong&group=needs', (new ReviewMatchesQuery(ReviewMatchesQuery::WRONG, providers: self::PROVIDERS, group: 'needs'))->url());
        self::assertTrue((new ReviewMatchesQuery(ReviewMatchesQuery::WRONG, providers: self::PROVIDERS, group: 'needs'))->isWrong());
        self::assertSame([EpisodeOrderGroup::Needs, EpisodeOrderGroup::Switch], [
            (new ReviewMatchesQuery(ReviewMatchesQuery::WRONG, providers: self::PROVIDERS, group: 'needs'))->serverHalf(),
            (new ReviewMatchesQuery(ReviewMatchesQuery::WRONG, providers: self::PROVIDERS, group: 'fits'))->serverHalf(),
        ], 'Media Server: No Match opens on Wrong Order when the address names no half of it.');
    }

    public function testAnotherPageKeepsTheView(): void
    {
        $query = (new ReviewMatchesQuery('missing-thetvdb', 'all', 1, 25, self::PROVIDERS))->withPage(5);

        self::assertSame('missing-thetvdb', $query->view);
        self::assertSame(5, $query->page);
    }

    /**
     * A view of Compare Providers has its area's address, keeps its side in the address only when
     * it is not the side Compare Providers opens on, and a change of side goes back to the first page.
     */
    public function testAViewOfCompareProvidersKeepsItsSideAndItsGroup(): void
    {
        $query = new ReviewMatchesQuery(ReviewMatchesQuery::COMPARE_RECORDS, '', 3, 25, self::PROVIDERS, 'none', side: CompareSide::Tmdb);

        self::assertTrue($query->isCompare());
        self::assertSame('/metadata-matches/compare?view=compare-records&group=none&has=tmdb&page=3', $query->url());
        self::assertSame('/metadata-matches/compare?view=compare-records&group=none', $query->url(['has' => CompareSide::Tvdb]));
        self::assertSame('/metadata-matches/compare?view=compare-titles&has=tmdb', $query->url(['view' => ReviewMatchesQuery::COMPARE_TITLES]));
        self::assertSame('/metadata-matches/titles?view=notfound', $query->url(['view' => ReviewMatchesQuery::NOT_FOUND]), 'No other view writes the side.');
        self::assertSame('', (new ReviewMatchesQuery(ReviewMatchesQuery::COMPARE_RECORDS, group: 'any', side: CompareSide::Tvdb))->group, 'A group Unlinked Records does not offer reads as every record.');
        self::assertSame(CompareSide::Tvdb, ReviewMatchesQuery::fromRequest(new Request('GET', '/metadata-matches/compare', ['view' => 'compare-seasons', 'has' => 'imdb']), self::PROVIDERS)->side);
        self::assertSame(CompareSide::Tmdb, ReviewMatchesQuery::fromRequest(new Request('GET', '/metadata-matches/compare', ['view' => 'compare-seasons', 'has' => 'tmdb']), self::PROVIDERS)->side);
    }
}
