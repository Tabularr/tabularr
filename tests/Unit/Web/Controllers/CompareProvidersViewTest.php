<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Model\MediaKind;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\Matching\MatchEvidence;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureSettings;
use App\Web\Controllers\ProviderMatchController;
use App\Web\Http\Request;
use App\Web\Presenters\CompareFigures;
use App\Web\Presenters\CompareRecordRow;
use App\Web\Presenters\CompareSeasonsRow;
use App\Web\Presenters\CompareTitleRow;
use App\Web\Presenters\EpisodeMatchingPlace;
use App\Web\Presenters\MatchesFigures;
use App\Web\Presenters\MatchesMenu;
use App\Web\Presenters\MatchesOverviewModel;
use App\Web\Presenters\ReviewMatchesQuery;
use App\Web\Presenters\ReviewMatchRow;
use App\Web\Security\CsrfService;
use App\Web\Services\CompareProviders;
use App\Web\Services\MatchesOverview;
use App\Web\Services\ProviderMatchesNotifier;
use App\Web\Services\ProviderMatchReview;
use App\Web\Services\TitleModalArt;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Compare Providers over its real views: the side switch, each view's table or season table with
 * its ID cells and its buttons to TMDB and TheTVDB, what each view says it cannot tell, its card on
 * the overview, and what it says while TMDB or TheTVDB is off.
 */
final class CompareProvidersViewTest extends TestCase
{
    private const array COUNTS = [
        'tvdb' => [ReviewMatchesQuery::COMPARE_TITLES => 15, ReviewMatchesQuery::COMPARE_RECORDS => 240, ReviewMatchesQuery::COMPARE_SEASONS => 911],
        'tmdb' => [ReviewMatchesQuery::COMPARE_TITLES => 2714, ReviewMatchesQuery::COMPARE_RECORDS => 1405, ReviewMatchesQuery::COMPARE_SEASONS => 1034],
    ];

    /**
     * Only on TVDB and Only on TMDB draw each title as a card, as Title Matching draws its titles, with its ID on
     * the site that has it, what Tabularr knows, and the buttons to the other site.
     */
    public function testMissingTitlesDrawsEachTitleAsACardWithTheButtonsToTheOtherSite(): void
    {
        $row = new CompareTitleRow(
            31807,
            MediaKind::Series,
            'Famous Last Words',
            2025,
            '467036',
            'https://thetvdb.com/dereferrer/series/467036',
            CompareTitleRow::knows('TMDB', false, 'Sonarr', '314622'),
            'https://www.themoviedb.org/search/tv?query=Famous%20Last%20Words',
            'https://www.themoviedb.org/login?redirect=%2Ftv%2Fnew',
        );
        $body = $this->area(['titles' => [$row], 'total' => 15, 'undecided' => 11], ['view' => 'compare-titles']);

        self::assertStringContainsString('<h1 class="pm-title">Compare Providers</h1>', $body);
        self::assertStringNotContainsString('Start with the 15&nbsp;titles that TVDB has and TMDB lacks.', $body, 'The Suggested line names this view, so it is left out here.');
        self::assertStringContainsString('href="/metadata-matches/compare?view=compare-titles&amp;has=tmdb"', $body, 'The switch opens the same view on the other side.');
        self::assertStringContainsString('<article class="card card--sm pm-row" data-match-target>', $body);
        self::assertStringContainsString('<h2 class="pm-row-title"><bdi>Famous Last Words (2025)</bdi></h2>', $body);
        self::assertStringContainsString('<a class="pm-link" href="https://thetvdb.com/dereferrer/series/467036" target="_blank" rel="noreferrer noopener" aria-label="Open TVDB 467036" data-tooltip="Opens TVDB 467036 in a new tab">TVDB</a> 467036', $body);
        self::assertStringContainsString('<p class="pm-row-knows">Sonarr names TMDB 314622, so TMDB may list it under another name.</p>', $body);
        self::assertStringContainsString('href="https://www.themoviedb.org/search/tv?query=Famous%20Last%20Words"', $body);
        self::assertStringContainsString('href="https://www.themoviedb.org/login?redirect=%2Ftv%2Fnew"', $body);
        self::assertStringContainsString('aria-label="Add to TMDB"', $body);
        self::assertStringContainsString('11 more titles have candidates on TMDB, and they wait under', $body);
        self::assertStringContainsString('A search that found nothing is a strong hint, not proof', $body, 'The view says what it cannot tell.');
        self::assertMatchesRegularExpression('~<p class="pm-credit">\s*<span class="provider-credit">Metadata from <a class="provider-credit-link" href="https://(www\.)?thetvdb\.com~', $body, 'TVDB\'s data on the page carries the link its terms ask for.');
    }

    /**
     * When the site answered that it holds nothing under the ID a media manager names, the record
     * was deleted or merged into another title's, so the card says so and offers no Add, because
     * adding the title again would make a second record of it.
     */
    public function testATitleWhoseNamedIdIsGoneSaysItWasDeletedOrMergedAndOffersNoAdd(): void
    {
        $row = new CompareTitleRow(
            31807,
            MediaKind::Series,
            'Famous Last Words',
            2025,
            '467036',
            'https://thetvdb.com/dereferrer/series/467036',
            CompareTitleRow::knows('TMDB', false, 'Sonarr', '314622', namedGone: true),
            'https://www.themoviedb.org/search/tv?query=Famous%20Last%20Words',
            'https://www.themoviedb.org/login?redirect=%2Ftv%2Fnew',
            namedGone: true,
            managerUrl: 'http://sonarr.example:8989/series/famous-last-words',
            managerName: 'Sonarr',
            goneHtml: CompareTitleRow::goneHtml('TMDB', false, 'Sonarr', '314622', true),
        );
        $body = $this->area(['titles' => [$row], 'total' => 1], ['view' => 'compare-titles']);

        self::assertMatchesRegularExpression(
            '#<div class="inline-status inline-status--sm inline-status--warning">.*?<span class="inline-status__text">Sonarr names TMDB 314622 for this title, but that ID no longer exists, so TMDB <b>deleted</b> the record or <b>merged</b> it into another title&\#039;s record\. <span class="inline-status__advice">Search TMDB for the title it was merged into rather than adding this title again\. [^<]*</span></span></div>#s',
            $body,
            'The warning is one paragraph: the warning color covers its first sentence, and the advice follows it after a space, inline in the same text, in the text color.',
        );
        self::assertStringNotContainsString('pm-row-gone-advice', $body);
        self::assertStringNotContainsString('aria-label="Add to TMDB"', $body);
        self::assertStringContainsString('aria-label="Search TMDB"', $body);
        self::assertMatchesRegularExpression('#<a class="btn btn--sm" href="http://sonarr\.example:8989/series/famous-last-words" target="_blank" rel="noreferrer noopener" data-tooltip="Open in Sonarr" aria-label="Open in Sonarr">.*?Open in Sonarr</span></a>#s', $body, 'The row opens the title in the media manager it tells the person to change.');
    }

    /** A title with no poster, or that Tabularr draws no card facts of, has the empty frame, which centers its icon, in both views that draw one. */
    public function testATitleWithNoPosterDrawsTheEmptyFrame(): void
    {
        $match = static fn(string $poster): ReviewMatchRow => new ReviewMatchRow(7, 'themoviedb', 'TMDB', 'Heat', 'Heat (1995)', MediaKind::Movie, 1995, $poster, new MatchEvidence(), [], [], 'review', true, []);
        $title = static fn(?ReviewMatchRow $card): CompareTitleRow => new CompareTitleRow(7, MediaKind::Movie, 'Heat', 1995, '949', 'https://www.themoviedb.org/movie/949', '', '', '', match: $card);
        $series = static fn(string $poster): CompareSeasonsRow => new CompareSeasonsRow(5, 'Elena of Avalor', 2016, $poster, '64441', '', '312964', '', '', '', [], [1 => 26], 'Aired', [1 => 25], 'Aired');
        $empty = ['media-panel-poster media-panel-poster--empty pm-poster', 'i'];
        $plain = ['media-panel-poster pm-poster', 'img'];

        foreach ([
            'compare-titles' => [['titles' => [$title(null), $title($match('')), $title($match('/poster/7'))], 'total' => 3], [$empty, $empty, $plain]],
            'compare-seasons' => [['seasons' => [$series(''), $series('/poster/5')], 'total' => 2], [$empty, $plain]],
        ] as $view => [$review, $frames]) {
            preg_match_all('~<span class="(media-panel-poster[^"]*pm-poster)">\s*<(\w+)~', $this->area($review, ['view' => $view, 'has' => 'tmdb']), $found, PREG_SET_ORDER);
            self::assertSame($frames, array_map(static fn(array $frame): array => [$frame[1], $frame[2]], $found), $view);
        }
    }

    /** With two Sonarr connections on, Open in Sonarr says in its tooltip which one it opens. */
    public function testOpenInSonarrNamesTheConnectionItOpensWhenTwoAreOn(): void
    {
        $row = new CompareTitleRow(
            31807,
            MediaKind::Series,
            'Famous Last Words',
            2025,
            '467036',
            'https://thetvdb.com/dereferrer/series/467036',
            CompareTitleRow::knows('TMDB', false, 'Sonarr', '314622'),
            'https://www.themoviedb.org/search/tv?query=Famous%20Last%20Words',
            'https://www.themoviedb.org/login?redirect=%2Ftv%2Fnew',
            managerUrl: 'http://sonarr4k.example:8989/series/famous-last-words',
            managerName: 'Sonarr',
            managerConnection: 'Sonarr 4K',
        );
        $body = $this->area(['titles' => [$row], 'total' => 1], ['view' => 'compare-titles']);

        self::assertMatchesRegularExpression('#<a class="btn btn--sm" href="http://sonarr4k\.example:8989/series/famous-last-words" target="_blank" rel="noreferrer noopener" data-tooltip="Open in Sonarr, the connection named Sonarr 4K" aria-label="Open in Sonarr, the connection named Sonarr 4K">.*?<span class="btn__fold-label">Open in Sonarr</span></a>#s', $body);
    }

    /** The count beside a view's name is the whole view's on the side shown, and the line above the rows counts what a search finds. */
    public function testTheCountBesideTheViewsNameIsTheWholeViewsUnderASearch(): void
    {
        $body = $this->area(['total' => 7, 'whole' => 2696], ['view' => 'compare-titles', 'has' => 'tmdb', 'q' => 'heat']);

        self::assertStringContainsString('Only on TMDB <span class="pm-view-count" id="review-matches-total">2,696</span>', $body);
        self::assertStringContainsString('7 titles match “heat”.', $body);
    }

    public function testTmdbsSideSaysTheBestKnownComeFirstOnlyWhileItsTitlesCarryVotes(): void
    {
        $row = new CompareTitleRow(1, MediaKind::Movie, 'Heat', 1995, '949', 'https://www.themoviedb.org/movie/949', 'A search of TVDB found nothing.', '', '');
        $ranked = $this->area(['titles' => [$row], 'total' => 1, 'ranked' => true], ['view' => 'compare-titles', 'has' => 'tmdb']);
        $unranked = $this->area(['titles' => [$row], 'total' => 1], ['view' => 'compare-titles', 'has' => 'tmdb']);

        self::assertStringContainsString('The best known titles come first, by the number of votes on TMDB.', $ranked);
        self::assertStringNotContainsString('The best known titles come first', $unranked, 'Without the votes the order is by name, and the page does not claim otherwise.');
    }

    /**
     * Unlinked Records shows each title's two links, the TMDB record's to TVDB and the TVDB
     * record's to TMDB, each a tight group of the record's ID, an arrow, and the ID it names, under
     * a heading with each site's logo, with plain IDs and no dots.
     */
    public function testUnlinkedRecordsShowsBothLinksWithAnArrowAndTheSitesLogos(): void
    {
        $rows = [
            new CompareRecordRow(1, MediaKind::Series, 'Go Nagai World', 1991, '44547', 'https://www.themoviedb.org/tv/44547', '178281', '475054', 'https://thetvdb.com/dereferrer/series/475054', '44547', 'https://www.themoviedb.org/tv/44547/edit?active_nav_item=external_ids'),
            new CompareRecordRow(2, MediaKind::Series, 'A Dream Like the True Love', 2025, '292808', 'https://www.themoviedb.org/tv/292808', '', '465844', 'https://thetvdb.com/dereferrer/series/465844', '', 'https://www.themoviedb.org/tv/292808/edit?active_nav_item=external_ids'),
        ];
        $body = $this->area(['records' => $rows, 'total' => 240, 'names' => ['other' => 35, 'none' => 205]], ['view' => 'compare-records']);

        self::assertStringContainsString('Names Another Record <span class="segmented-control__count">35</span>', $body);
        self::assertStringContainsString('Names None <span class="segmented-control__count">205</span>', $body);
        self::assertStringContainsString('<th scope="colgroup" colspan="3" class="pm-links-pair">Links to TVDB</th>', $body);
        self::assertStringContainsString('<th scope="colgroup" colspan="3" class="pm-links-pair">Links to TMDB</th>', $body);
        self::assertStringContainsString('<th scope="col" class="pm-links-site"><span class="logo pm-details-mark" data-logo="tmdb" role="img" aria-label="TMDB"></span></th>', $body);
        self::assertStringNotContainsString('pm-id', $body, 'No ID has a dot or the accent.');
        self::assertMatchesRegularExpression('~<td class="pm-nowrap pm-links-id">44547 <a [^>]*href="https://www\.themoviedb\.org/tv/44547"[^>]*>.*?</a></td>\s*<td class="pm-links-arrow" data-tooltip="Only this record names the other"><i[^>]*fa-arrow-right[^>]*></i></td>\s*<td class="pm-nowrap pm-links-id">178281</td>~', $body, 'The TMDB record names another TVDB record, one way.');
        self::assertStringContainsString('<td class="pm-nowrap pm-links-none">Names none</td>', $body);
        self::assertStringContainsString('href="https://www.themoviedb.org/tv/44547/edit?active_nav_item=external_ids"', $body);
        self::assertStringContainsString('Only series are listed, because the TMDB record of a movie has no place for a TVDB ID.', $body);
    }

    /**
     * An ID cell of Unlinked Records holds the number as plain text, so a person can select and
     * copy it, and a small button after it opens the record's page on its site, which names the
     * site and the ID to a screen reader and in its tooltip. The ID a record names has no page of
     * its own here, so it stays text with no button.
     */
    public function testAnUnlinkedRecordsIdIsTextWithAButtonAfterItThatOpensItsSite(): void
    {
        $row = new CompareRecordRow(1, MediaKind::Series, 'Go Nagai World', 1991, '44547', 'https://www.themoviedb.org/tv/44547', '178281', '475054', 'https://thetvdb.com/dereferrer/series/475054', '44547', '');
        $body = $this->area(['records' => [$row], 'total' => 1, 'names' => ['other' => 1, 'none' => 0]], ['view' => 'compare-records']);

        self::assertStringNotContainsString('>44547</a>', $body, 'The number is not inside the link.');
        self::assertStringNotContainsString('>475054</a>', $body, 'The number is not inside the link.');
        $tmdb = '<td class="pm-nowrap pm-links-id">44547 <a class="btn btn--xs btn--quiet btn--icon pm-links-open" href="https://www.themoviedb.org/tv/44547" target="_blank" rel="noreferrer noopener" aria-label="Open TMDB 44547" data-tooltip="Opens TMDB 44547 in a new tab">';
        self::assertStringContainsString($tmdb, $body);
        $tvdb = '<td class="pm-nowrap pm-links-id">475054 <a class="btn btn--xs btn--quiet btn--icon pm-links-open" href="https://thetvdb.com/dereferrer/series/475054" target="_blank" rel="noreferrer noopener" aria-label="Open TVDB 475054" data-tooltip="Opens TVDB 475054 in a new tab">';
        self::assertStringContainsString($tvdb, $body);
        self::assertStringContainsString('<td class="pm-nowrap pm-links-id">178281</td>', $body, 'An ID a record names has no button.');
    }

    public function testARecordWhoseEditPageIsUnknownOpensItsPageInstead(): void
    {
        $row = new CompareRecordRow(3, MediaKind::Movie, '1883: The Road West', 2022, '346655', 'https://thetvdb.com/dereferrer/movie/346655', '1180138', '1731267', 'https://www.themoviedb.org/movie/1731267', '', '');
        $body = $this->area(['records' => [$row], 'total' => 1, 'names' => ['other' => 1, 'none' => 0]], ['view' => 'compare-records', 'has' => 'tmdb']);

        self::assertStringContainsString('href="https://thetvdb.com/dereferrer/movie/346655" target="_blank" rel="noreferrer noopener" data-tooltip="Open on TVDB" aria-label="Open on TVDB"', $body);
        self::assertStringNotContainsString('aria-label="Edit on TVDB"', $body);
        self::assertStringContainsString('Open on TVDB opens a record&#039;s page where Tabularr does not know its edit page yet.', $body);
    }

    public function testDifferentSeasonsDrawsEverySeasonAndMarksTheClosestOrder(): void
    {
        $row = new CompareSeasonsRow(
            5,
            'Elena of Avalor',
            2016,
            '',
            '64441',
            'https://www.themoviedb.org/tv/64441',
            '312964',
            'https://thetvdb.com/dereferrer/series/312964',
            'https://www.themoviedb.org/tv/64441/edit?active_nav_item=episode_groups',
            'https://thetvdb.com/dereferrer/series/312964#seasons-official',
            [1 => 25, 2 => 25, 3 => 28],
            [0 => 20, 1 => 26, 2 => 24, 3 => 31],
            'Aired',
            [0 => 21, 1 => 25, 2 => 25, 3 => 29],
            'Aired',
        );
        $body = $this->area(['seasons' => [$row], 'total' => 1034], ['view' => 'compare-seasons', 'has' => 'tmdb']);

        self::assertStringContainsString('data-season-picker', $body, 'The view compares through the Episode Matching area\'s comparison picker.');
        self::assertSame(1, substr_count($body, 'data-season-picker '), 'One picker serves every table on the page.');
        self::assertMatchesRegularExpression('~<th scope="col">Specials</th>\s*<th scope="col">1</th>\s*<th scope="col">2</th>\s*<th scope="col">3</th>~', $body);
        self::assertStringContainsString('<tr data-season-row="tmdb best used" data-season-name="TMDB Aired">', $body);
        self::assertStringContainsString('<td data-season="3" data-count="31">31</td>', $body);
        self::assertStringContainsString('<small data-tooltip="The TMDB order with the most episodes at the same episode number">Closest</small>', $body, 'Closest counts episodes, as the On Disk cell of a card does.');
        self::assertStringContainsString('<tr data-season-row="tvdb" data-season-name="TVDB Aired">', $body);
        self::assertStringContainsString('href="https://www.themoviedb.org/tv/64441/edit?active_nav_item=episode_groups"', $body);
        self::assertStringContainsString('href="https://thetvdb.com/dereferrer/series/312964#seasons-official"', $body);
        self::assertStringContainsString('Tabularr compares only the TVDB order it uses for each series, so another TVDB order, such as DVD, may already split one of these series as TMDB does.', $body, 'The TMDB side says what it cannot tell.');
        $tvdb = $this->area(['seasons' => [$row], 'total' => 1034], ['view' => 'compare-seasons', 'has' => 'tvdb']);
        self::assertStringContainsString('Tabularr compares only the TMDB orders it has stored, so an order added to TMDB since may already split one of these series as TVDB does.', $tvdb, 'The TVDB side says what it cannot tell.');
        self::assertStringContainsString('<a class="pm-link" href="https://www.themoviedb.org/tv/64441" target="_blank" rel="noreferrer noopener" aria-label="Open TMDB 64441" data-tooltip="Opens TMDB 64441 in a new tab">TMDB</a>', $body);
        self::assertStringContainsString('<a class="pm-link" href="https://thetvdb.com/dereferrer/series/312964" target="_blank" rel="noreferrer noopener" aria-label="Open TVDB 312964" data-tooltip="Opens TVDB 312964 in a new tab">TVDB</a>', $body);
    }

    /**
     * A series of Different Seasons opens its card on Episode Matching, where its order is changed,
     * from Open in Episode Matching beside its site buttons, in the same tab, and no order's name
     * in its table opens anything. A series no view of Episode Matching lists says why under its
     * IDs, and a page whose places could not be read shows the tables alone.
     */
    public function testADifferentSeasonsSeriesOpensItsCardOnEpisodeMatching(): void
    {
        $row = static fn(?EpisodeMatchingPlace $place): CompareSeasonsRow => (new CompareSeasonsRow(5, 'Elena of Avalor', 2016, '', '64441', '', '312964', '', 'https://www.themoviedb.org/tv/64441/edit', '', [], [1 => 26], 'Aired', [1 => 25], 'Aired'))->withOnDisk([1 => 25], $place);
        $place = EpisodeMatchingPlace::of('switch', 'Elena of Avalor', 2016, '64441', '312964');

        $body = $this->area(['seasons' => [$row($place)], 'total' => 1], ['view' => 'compare-seasons', 'has' => 'tmdb']);
        self::assertMatchesRegularExpression('~<div class="pm-row-actions">\s*<a class="btn btn--sm" href="/metadata-matches/episodes\?view=orders&amp;group=switch&amp;q=tmdb-64441" data-tooltip="Opens Episode: No Match \(Wrong Order\) on the Metadata Matches page, with this series found by its TMDB ID, where you change its episode order on its card"><i [^>]*></i>Open in Episode Matching</a>\s*<a class="btn btn--sm" href="https://www.themoviedb.org/tv/64441/edit" target="_blank"~', $body);
        self::assertStringNotContainsString('set-episode-order.open-dialog', $body);
        self::assertStringNotContainsString('data-set-order-', $body);
        self::assertStringNotContainsString('pm-seasons__pick', $body, 'No order\'s name is a button.');

        $unlisted = $this->area(['seasons' => [$row(EpisodeMatchingPlace::of('uncounted', 'Elena of Avalor', 2016, '64441', ''))], 'total' => 1], ['view' => 'compare-seasons', 'has' => 'tmdb']);
        self::assertStringNotContainsString('Open in Episode Matching', $unlisted);
        self::assertStringContainsString(EpisodeMatchingPlace::NOT_LISTED, $unlisted);

        $unread = $this->area(['seasons' => [$row(null)], 'total' => 1], ['view' => 'compare-seasons', 'has' => 'tmdb']);
        self::assertStringNotContainsString('Open in Episode Matching', $unread);
        self::assertStringNotContainsString(EpisodeMatchingPlace::NOT_LISTED, $unread);
    }

    /** UI text says match, matches, or matched about an episode order, never fit or fits. */
    public function testDifferentSeasonsOnTvdbsSideSaysMatchesAndNeverFits(): void
    {
        $body = $this->area(['seasons' => [], 'total' => 0], ['view' => 'compare-seasons', 'has' => 'tvdb']);

        self::assertStringContainsString('An episode group on TMDB with the seasons of TVDB gives every Tabularr user that order to choose.', $body);
        self::assertStringNotContainsString('an order that fits', $body);
    }

    /**
     * Each view that is not in order by name says in one sentence what comes first, and a part of
     * Unlinked Records says only the order that still sorts it.
     */
    public function testUnlinkedRecordsAndDifferentSeasonsSayWhatComesFirst(): void
    {
        $record = new CompareRecordRow(1, MediaKind::Series, 'Go Nagai World', 1991, '44547', 'https://www.themoviedb.org/tv/44547', '178281', '475054', 'https://thetvdb.com/dereferrer/series/475054', '44547', 'https://www.themoviedb.org/tv/44547/edit?active_nav_item=external_ids');
        $page = ['records' => [$record], 'total' => 240, 'names' => ['other' => 35, 'none' => 205]];
        $all = $this->area($page, ['view' => 'compare-records']);
        $part = $this->area($page, ['view' => 'compare-records', 'group' => 'other']);
        $tmdb = $this->area($page, ['view' => 'compare-records', 'has' => 'tmdb']);

        self::assertStringContainsString('The records that name another TVDB record come first, then the records that name none, and in each of the two parts the records that the title&#039;s TVDB record names in return come first, with titles that tie listed by title.', $all);
        self::assertStringContainsString('The records that the title&#039;s TVDB record names in return come first, with titles that tie listed by title.', $part);
        self::assertStringNotContainsString('name another TVDB record come first', $part, 'A part holds only one kind of record, so the page does not claim the first order there.');
        self::assertStringContainsString('The records that name another TMDB record come first', $tmdb);

        $series = new CompareSeasonsRow(5, 'Elena of Avalor', 2016, '', '64441', '', '312964', '', '', '', [], [1 => 26], 'Aired', [1 => 25], 'Aired');
        foreach (['tvdb', 'tmdb'] as $side) {
            $seasons = $this->area(['seasons' => [$series], 'total' => 1], ['view' => 'compare-seasons', 'has' => $side]);
            self::assertStringContainsString('The series in which the most seasons differ come first, counted between TVDB Aired and Closest TMDB Order, whatever pair the two Compare dropdowns show, and series that tie are listed by series title.', $seasons);
        }
    }

    /**
     * Every note of Compare Providers says one fact, and the order the rows come in, which is how
     * the view works and not what a person needs to read, is the note's tooltip, as the say-only-what-
     * is-needed rule asks. The side switch's note and an empty view's line hold one sentence too.
     */
    public function testEveryNoteHoldsOneFactAndTheOrderOfTheRowsIsItsTooltip(): void
    {
        $title = new CompareTitleRow(1, MediaKind::Movie, 'Heat', 1995, '949', 'https://www.themoviedb.org/movie/949', 'A search of TVDB found nothing.', '', '');
        $record = new CompareRecordRow(3, MediaKind::Movie, '1883: The Road West', 2022, '346655', 'https://thetvdb.com/dereferrer/movie/346655', '1180138', '1731267', 'https://www.themoviedb.org/movie/1731267', '', '');
        $agrees = new CompareSeasonsRow(6, 'Bluey', 2018, '', '82728', '', '353546', '', '', '', [], [1 => 52], 'Aired', [1 => 26, 2 => 26], 'Aired', [['name' => 'Seasons', 'seasons' => [1 => 26, 2 => 26], 'atNumber' => 52]]);
        $pages = [
            'titles, TMDB' => [['titles' => [$title], 'total' => 1, 'undecided' => 3, 'ranked' => true], ['view' => 'compare-titles', 'has' => 'tmdb'], 'The best known titles come first, by the number of votes on TMDB.'],
            'records, TVDB' => [['records' => [$record], 'total' => 1, 'names' => ['other' => 1, 'none' => 0]], ['view' => 'compare-records'], 'The records that name another TVDB record come first'],
            'records, TMDB' => [['records' => [$record], 'total' => 1, 'names' => ['other' => 1, 'none' => 0]], ['view' => 'compare-records', 'has' => 'tmdb'], 'The records that name another TMDB record come first'],
            'seasons, TMDB' => [['seasons' => [$agrees], 'total' => 1], ['view' => 'compare-seasons', 'has' => 'tmdb'], 'The series in which the most seasons differ come first'],
            'empty' => [['total' => 0], ['view' => 'compare-titles'], null],
        ];
        foreach ($pages as $case => [$page, $params, $order]) {
            $notes = self::notes($this->area($page, $params));
            self::assertNotSame([], $notes, $case);
            foreach ($notes as [$text, $tooltip]) {
                self::assertLessThanOrEqual(1, preg_match_all('/[.?!](?=\s|$)/u', $text), $case . ': one fact in “' . $text . '”');
                self::assertStringNotContainsString('come first', $text, $case . ': the order is a tooltip');
            }
            if ($order !== null) {
                self::assertStringContainsString($order, implode("\n", array_column($notes, 1)), $case . ': the order is the tooltip of a note');
            }
        }
    }

    /**
     * The text and the tooltip of each note of the page, the side switch's and the empty view's
     * line included.
     *
     * @return list<array{string, string}>
     */
    private static function notes(string $body): array
    {
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8"><body>' . $body . '</body>');
        $notes = [];
        foreach ((new \DOMXPath($document))->query('//p[contains(concat(" ", @class, " "), " pm-aside ")] | //p[contains(@class, "empty-state__hint")]') ?: [] as $node) {
            if ($node instanceof \DOMElement) {
                $notes[] = [trim((string) preg_replace('/\s+/u', ' ', $node->textContent)), $node->getAttribute('data-tooltip')];
            }
        }

        return $notes;
    }

    public function testWhileEitherSiteIsOffCompareProvidersSaysWhy(): void
    {
        $body = $this->area(['available' => false], ['view' => 'compare-titles'], compare: false);

        self::assertStringContainsString('<span class="option-name">Compare Providers</span> needs both TMDB and TVDB turned on.', $body);
        self::assertStringContainsString('TMDB and TVDB on the Connections page of Settings</a>', $body);
        self::assertStringNotContainsString('on on the Connections', $body);
    }

    public function testTheOverviewCardCountsBothSidesAndOpensCompareProviders(): void
    {
        $on = $this->controller(self::overviewOf(new MatchesFigures(compare: new CompareFigures(self::COUNTS))))->menu(new Request('GET', '/partials/metadata-matches/menu'))->getBody();
        $off = $this->controller(self::overviewOf(new MatchesFigures()))->menu(new Request('GET', '/partials/metadata-matches/menu'))->getBody();

        self::assertStringContainsString('What TVDB has and TMDB lacks', $on);
        self::assertStringContainsString('<b>240</b><span>TMDB records do not name the right TVDB record.</span>', $on);
        self::assertStringContainsString('<b>1,034</b><span>series have seasons that TVDB splits differently.</span>', $on);
        self::assertStringContainsString('href="/metadata-matches/compare">Open Compare Providers</a>', $on);
        self::assertStringContainsString('<span class="option-name">Compare Providers</span> needs both TMDB and TVDB turned on.', $off);
    }

    /**
     * While a Plex connection is turned on, the overview ends with a quiet line to the guide's
     * section that moves a Plex library from TheTVDB's order to TMDB's, whether or not Compare
     * Providers can count, and without one it says nothing of Plex.
     */
    public function testTheOverviewEndsWithTheGuideToMovePlexLibrariesToTmdbOnlyWithPlex(): void
    {
        foreach ([new MatchesFigures(compare: new CompareFigures(self::COUNTS), plexConnected: true), new MatchesFigures(plexConnected: true)] as $figures) {
            $body = $this->controller(self::overviewOf($figures))->menu(new Request('GET', '/partials/metadata-matches/menu'))->getBody();

            self::assertStringContainsString('<p class="pm-guide">', $body);
            self::assertStringContainsString('href="/help/guides/connections/plex-after-thetvdb#move-a-library-from-tvdb-to-tmdb"', $body);
            self::assertStringContainsString('Moving your Plex libraries from TVDB to TMDB?', strip_tags($body));
        }
        $withoutPlex = $this->controller(self::overviewOf(new MatchesFigures(compare: new CompareFigures(self::COUNTS))))->menu(new Request('GET', '/partials/metadata-matches/menu'))->getBody();
        self::assertStringNotContainsString('pm-guide', $withoutPlex, 'Without a Plex connection the overview says nothing of moving Plex libraries.');
    }

    public function testAnEmptyKindOfMissingTheTvdbPointsToCompareProviders(): void
    {
        $review = self::createStub(ProviderMatchReview::class);
        $review->method('page')->willReturn(Result::successWithArray(['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'label' => 'Missing TVDB', 'kinds' => ['movie' => 2714, 'series' => 0]]));
        $review->method('missingProviders')->willReturn(['themoviedb', 'thetvdb']);
        $body = $this->controller(self::overviewOf(new MatchesFigures()), $review)->content(new Request('GET', '/partials/metadata-matches', ['view' => 'missing-thetvdb', 'type' => 'series']))->getBody();

        self::assertStringContainsString('href="/metadata-matches/compare?view=compare-titles&amp;has=tmdb">Compare: Only on TMDB</a> lists the titles that TMDB has and TVDB lacks', $body);
    }

    /**
     * An area page of Compare Providers drawn over a page of its service.
     *
     * @param array<string, mixed> $page
     * @param array<string, string> $params
     */
    /**
     * A series is listed by the TMDB order Tabularr uses while the badge above its table compares
     * the order that fits best, so a series whose best order agrees with TheTVDB ranks last, and
     * the closing note says why it is listed while such a series is on the page.
     */
    public function testDifferentSeasonsSaysWhyASeriesWhoseBestOrderAgreesIsListed(): void
    {
        $agrees = new CompareSeasonsRow(6, 'Bluey', 2018, '', '82728', '', '353546', '', '', '', [], [1 => 52], 'Aired', [1 => 26, 2 => 26], 'Aired', [['name' => 'Seasons', 'seasons' => [1 => 26, 2 => 26], 'atNumber' => 52]]);
        $differs = new CompareSeasonsRow(5, 'Elena of Avalor', 2016, '', '64441', '', '312964', '', '', '', [], [1 => 26], 'Aired', [1 => 25], 'Aired');
        $sentence = 'A series whose seasons differ from TVDB Aired only in the TMDB order Tabularr uses, and not in Closest TMDB Order, comes last, and the badge above its table names that order.';

        self::assertStringContainsString($sentence, $this->area(['seasons' => [$differs, $agrees], 'total' => 2], ['view' => 'compare-seasons', 'has' => 'tmdb']));
        self::assertStringNotContainsString($sentence, $this->area(['seasons' => [$differs], 'total' => 1], ['view' => 'compare-seasons', 'has' => 'tmdb']), 'A page with no such series says nothing of them.');
    }

    /**
     * @param array<string, mixed> $page
     * @param array<string, mixed> $params
     */
    private function area(array $page, array $params, bool $compare = true): string
    {
        $figures = new MatchesFigures(compare: $compare ? new CompareFigures(self::COUNTS) : null);
        $service = self::createStub(CompareProviders::class);
        $service->method('page')->willReturn(Result::successWithArray($page + ['titles' => [], 'records' => [], 'seasons' => [], 'names' => ['other' => 0, 'none' => 0], 'undecided' => 0, 'total' => 0, 'page' => 1, 'pages' => 1, 'available' => true, 'hasType' => ($params['has'] ?? 'tvdb') === 'tmdb' ? 'themoviedb' : 'thetvdb', 'lacksType' => ($params['has'] ?? 'tvdb') === 'tmdb' ? 'thetvdb' : 'themoviedb']));

        return $this->controller(self::overviewOf($figures), compare: $service)
            ->area(new Request('GET', '/metadata-matches/compare', $params, routeParams: ['area' => 'compare']))->getBody();

    }

    private static function overviewOf(MatchesFigures $figures): MatchesOverview
    {
        $model = MatchesOverviewModel::of($figures);
        $overview = self::createStub(MatchesOverview::class);
        $overview->method('page')->willReturnCallback(static fn(?ReviewMatchesQuery $query): array => ['figures' => $figures, 'overview' => $model, 'menu' => MatchesMenu::of($figures, $model, $query)]);

        return $overview;
    }

    private function controller(MatchesOverview $overview, ?ProviderMatchReview $review = null, ?CompareProviders $compare = null): ProviderMatchController
    {
        $logger = self::createStub(LoggerInterface::class);
        if ($review === null) {
            $review = self::createStub(ProviderMatchReview::class);
            $review->method('missingProviders')->willReturn(['themoviedb', 'thetvdb']);
        }

        return new ProviderMatchController(
            $review,
            new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'),
            self::createStub(CsrfService::class),
            new MercureSettings('', null, null, false),
            new ResultHandler($logger),
            $logger,
            $overview,
            $compare ?? self::createStub(CompareProviders::class),
            self::createStub(TitleModalArt::class),
            new ProviderMatchesNotifier(self::createConfiguredStub(MercurePublisher::class, ['publishEvent' => Result::success()]), new ResultHandler($logger)),
        );
    }
}
