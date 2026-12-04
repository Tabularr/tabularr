<?php

declare(strict_types=1);

namespace Tests\Integration\Contracts;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Connections\Registry\DetailsKept;
use App\Connections\Tvdb\TvdbClient;
use App\Connections\Tvdb\TvdbCredential;
use App\Connections\Tvdb\TvdbEpisodes;
use App\Connections\Tvdb\TvdbLocale;
use App\Connections\Tvdb\TvdbModule;
use App\Connections\Tvdb\TvdbTitles;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\TitleNames\TitleName;
use App\Library\TitleNames\TitleNameKind;
use App\MetadataProvider\Details\LinkSite;
use App\MetadataProvider\Details\ProviderAward;
use App\MetadataProvider\Details\ProviderInspiration;
use App\MetadataProvider\Details\ProviderRelease;
use App\MetadataProvider\EpisodeText\SeasonName;
use App\MetadataProvider\EpisodeText\SeasonText;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderRateLimiters;
use App\MetadataProvider\MetadataProviderRequests;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\FinaleType;
use App\MetadataProvider\Models\MetadataProviderCompanyRole;
use App\MetadataProvider\Models\MetadataProviderCredit;
use App\MetadataProvider\Models\MetadataProviderEpisode;
use App\MetadataProvider\Models\MetadataProviderEpisodeList;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\MetadataProvider\Models\MetadataProviderSeason;
use App\MetadataProvider\Models\MetadataProviderTitle;
use App\MetadataProvider\Models\MetadataProviderTitleFacts;
use App\MetadataProvider\Models\TvdbSeasonType;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\InMemoryMetadataProviderTokens;
use Tests\Support\Contracts\ContractFixture;
use Tests\Support\Contracts\ContractFixtureLibrary;
use Tests\Support\Contracts\ReplayHttpClient;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingSleeper;

/**
 * TheTVDB's recorded answers replayed through the real client and its title and episode
 * services: the login, the request each call builds, and the fields each answer maps onto.
 */
final class TvdbContractTest extends TestCase
{
    /** A key's shape. The recordings hold none, and the login answer's token is redacted. */
    private const string KEY = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';

    private ReplayHttpClient $http;

    private InMemoryMetadataProviderTokens $tokens;

    private TvdbClient $client;

    private TvdbTitles $titles;

    private TvdbEpisodes $episodes;

    protected function setUp(): void
    {
        $this->http = new ReplayHttpClient(ContractFixtureLibrary::replayable(TvdbModule::TYPE));
        $this->tokens = new InMemoryMetadataProviderTokens();
        $clock = new RecordingSleeper();
        $logger = new SpyLogger();
        $this->client = new TvdbClient(
            $this->http,
            new MetadataProviderRequests(new MetadataProviderRateLimiters($clock->now(...), $clock->sleep(...)), $logger),
            $this->tokens,
            new ResultHandler($logger),
            $logger,
            ContractFixtureLibrary::baseUrl(TvdbModule::TYPE),
        );
        $locale = new TvdbLocale(new LanguageUtils());
        $this->titles = new TvdbTitles($this->client, $locale);
        $this->episodes = new TvdbEpisodes($this->client, $locale);
    }

    protected function tearDown(): void
    {
        self::assertSame([], $this->http->unmatchedRequests(), 'A request no recording answers.');
    }

    public function testTheFirstRequestLogsInOnceAndKeepsTheToken(): void
    {
        $this->title(MediaKind::Series, '121361');
        $this->title(MediaKind::Movie, '190');

        self::assertSame(1, $this->tokens->saves, 'The second request reuses the stored token.');
        self::assertSame(['[redacted]'], array_values($this->tokens->tokens));
    }

    public function testASeriesAnswerMapsEveryFieldTheMergeTakes(): void
    {
        $title = $this->title(MediaKind::Series, '121361');

        self::assertSame('121361', $title->providerId);
        self::assertSame('Game of Thrones', $title->title, 'The sampled translations hold no English one, so the record name stands.');
        self::assertSame('Game of Thrones', $title->originalTitle, 'The record names the series in its original language, which the Tabularr Metadata Provider answers beside a translated title.');
        self::assertSame('eng', $title->originalLanguageCode);
        self::assertSame(['US'], $title->originCountries, 'TheTVDB names countries in alpha-3, mapped to alpha-2.');
        self::assertSame([], $title->spokenLanguages, 'A series record names no spoken languages.');
        self::assertSame(['tvdb' => '121361', 'imdb' => 'tt0944947', 'tmdb' => '1399'], $title->externalIds, 'EIDR is no scheme the app keeps.');
        self::assertSame('2011-04-17', $title->releaseDate);
        self::assertSame(2011, $title->year);
        self::assertSame('ended', $title->status);
        self::assertSame(57 * 60.0, $title->durationSeconds);
        self::assertSame('TV-MA', $title->certification);
        self::assertSame(['Fantasy', 'Drama', 'Adventure'], $title->genres);
        self::assertSame('HBO', $title->studio);
        self::assertNull($title->rating, 'TheTVDB keeps no rating the app shows.');
        self::assertNotSame([], $title->alternateTitles);
    }

    public function testASeriesAnswerOffersItsSeasonTypesAsOrders(): void
    {
        $title = $this->title(MediaKind::Series, '121361');

        self::assertSame(
            [['aired', 'Aired', ''], ['dvd', 'DVD', ''], ['absolute', 'Absolute', '']],
            array_map(static fn(MetadataProviderEpisodeOrder $order): array => [$order->order->value, $order->name, $order->id], $title->episodeOrders),
        );
        self::assertSame([0, 1, 2], $title->seasonNumbers, 'The sampler keeps three of the seasons.');
    }

    public function testAShortSeriesAnswerCarriesItsPosterAndEachSeasonsButNoPeople(): void
    {
        $title = $this->title(MediaKind::Series, '121361');

        self::assertStringContainsString('short=true', implode(' ', $this->http->servedRequests()));
        self::assertSame('/banners/posters/121361-4.jpg', $title->posterPath, 'The record names its poster by address, kept as a path.');
        self::assertSame('', $title->backdropPath, 'The short record lists no artwork.');
        self::assertSame('', $title->bannerPath);
        self::assertNull($title->credits, 'A fetch that does not want the people gets none.');
        self::assertSame([
            0 => '/banners/series/121361/seasons/137481/posters/62035582.jpg',
            1 => '/banners/seasons/121361-1-6.jpg',
            2 => '/banners/v4/season/473271/posters/637fa4ddb1b98.jpg',
        ], $title->episodeOrders[0]->seasonPosterPaths, 'Aired carries the posters of the official seasons.');
    }

    public function testASeriesFetchThatWantsThePeopleReadsTheWholeRecord(): void
    {
        $title = $this->title(MediaKind::Series, '121361', true);

        self::assertStringContainsString('short=false', implode(' ', $this->http->servedRequests()));
        self::assertSame('/banners/posters/121361-4.jpg', $title->posterPath);
        self::assertSame(
            [
                ['247831', 'Michelle Fairley', 'actor', 'Catelyn Stark', '/banners/v4/actor/247831/photo/62742718e0819.jpg'],
                ['247840', 'Oona Chaplin', 'actor', 'Talisa Maegyr', '/banners/v4/actor/247840/photo/65edd47269e12.jpg'],
                ['247836', 'Joe Dempsie', 'actor', 'Gendry', '/banners/v4/actor/247836/photo/6080b05a1c408.jpg'],
            ],
            array_map(static fn(MetadataProviderCredit $credit): array => [$credit->personId, $credit->name, $credit->role, $credit->character, $credit->photoPath], $title->credits ?? []),
            'The actors follow the sort TheTVDB answers, each with the photo of the person.',
        );
    }

    public function testAMovieAnswerCarriesItsArtworkAndItsPeopleWhenAsked(): void
    {
        $title = $this->title(MediaKind::Movie, '190', true);

        self::assertStringContainsString('short=true', implode(' ', $this->http->servedRequests()), 'A movie answers its people in the short record.');
        self::assertSame('/banners/v4/movie/190/posters/6089f8cd44f59.jpg', $title->posterPath);
        self::assertSame('/banners/movies/190/backgrounds/190.jpg', $title->backdropPath);
        self::assertSame('', $title->bannerPath, 'The sample holds no movie banner.');
        self::assertSame(
            [['293587', 'actor', 'Andy Dufresne'], ['255114', 'actor', 'Ellis Boyd'], ['315205', 'actor', 'Warden Samuel Norton']],
            array_map(static fn(MetadataProviderCredit $credit): array => [$credit->personId, $credit->role, $credit->character], $title->credits ?? []),
        );
        self::assertNull($this->title(MediaKind::Movie, '190')->credits);
    }

    public function testASeriesThatKeepsDetailedReadsItsTagsCompaniesRatingsAndOfficialLists(): void
    {
        $details = $this->title(MediaKind::Series, '121361', false, DetailsKept::Detailed)->links;

        self::assertNotNull($details);
        self::assertSame(
            [['250', 'Betrayal', 'Plot Characteristics'], ['252', 'Deception', 'Plot Characteristics'], ['264', 'Revenge', 'Plot Characteristics']],
            array_map(static fn(array $keyword): array => [$keyword['id'], $keyword['name'], $keyword['category']], $details->keywords),
            'A series names its keywords under tags, each with the tag group as its category.',
        );
        self::assertSame(
            [['328', 'HBO', 'US', MetadataProviderCompanyRole::Network]],
            array_map(static fn(array $company): array => [$company['id'], $company['name'], $company['country'], $company['role']], $details->companies),
            'A series names its companies in a list, each with its company type.',
        );
        self::assertSame(
            [
                ['country' => 'PT', 'rating' => 'M16', 'description' => 'Suitable for viewers aged 16 and older'],
                ['country' => 'US', 'rating' => 'TV-MA', 'description' => 'Not suitable for children and teens under 17'],
            ],
            $details->ratings,
        );
        self::assertSame([['id' => '7038', 'name' => 'Game of Thrones Franchise']], $details->lists, 'Only an official list is kept, never a list a person made.');
    }

    public function testAMovieThatKeepsDetailedReadsItsTagOptionsAndItsCompaniesByRole(): void
    {
        $details = $this->title(MediaKind::Movie, '190', false, DetailsKept::Detailed)->links;

        self::assertNotNull($details);
        self::assertSame(
            [['175', 'Friends', 'Relationship Types'], ['32', 'Adaptation', 'Sub-Genre'], ['39', 'Critically Acclaimed', 'Sub-Genre']],
            array_map(static fn(array $keyword): array => [$keyword['id'], $keyword['name'], $keyword['category']], $details->keywords),
            'A movie names its keywords under tagOptions.',
        );
        self::assertSame(
            [['9402', 'Castle Rock Entertainment', '', MetadataProviderCompanyRole::Production], ['2053', 'Columbia Pictures', 'US', MetadataProviderCompanyRole::Distributor]],
            array_map(static fn(array $company): array => [$company['id'], $company['name'], $company['country'], $company['role']], $details->companies),
            'A movie groups its companies under their roles.',
        );
        self::assertSame(['DE 12+', 'RU 16+', 'US R'], array_map(static fn(array $rating): string => $rating['country'] . ' ' . $rating['rating'], $details->ratings));
        self::assertSame([], $details->lists, 'The sampled lists are all lists people made.');
    }

    public function testAConnectionThatKeepsStandardReadsNoLinkedLists(): void
    {
        self::assertNull($this->title(MediaKind::Series, '121361')->links);
        self::assertNull($this->title(MediaKind::Movie, '190')->links);
    }

    public function testAnEpisodePageNamesEachEpisodesStillByPath(): void
    {
        $list = $this->episodeList('71663', new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired'));

        self::assertSame(
            ['/banners/episodes/71663/4350173.jpg', '/banners/episodes/71663/4350174.jpg', '/banners/episodes/71663/4350175.jpg'],
            array_slice(array_map(static fn(MetadataProviderEpisode $episode): string => $episode->stillPath, $list->episodes), 0, 3),
        );
    }

    /** The recording scrambles its plots, so each is compared with the recorded answer. */
    public function testAnEpisodePageCarriesEachEpisodesPlot(): void
    {
        $fixture = ContractFixtureLibrary::load(TvdbModule::TYPE, 'episodes-official');
        self::assertInstanceOf(ContractFixture::class, $fixture);
        $recorded = Cast::toStringKeyedArray(Cast::toList(Cast::toStringKeyedArray($fixture->bodyArray()['data'] ?? null)['episodes'] ?? null)[0] ?? null);

        $first = $this->episodeList('71663', new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired'))->episodes[0];

        self::assertNotSame('', $first->overview);
        self::assertSame(Cast::toString($recorded['overview'] ?? null), $first->overview);
        self::assertSame([[], []], [$first->directors, $first->writers], 'Only the episode record itself carries its crew.');
    }

    /** A movie's translations carry its tagline beside its plot, in the language asked alone. */
    public function testAMovieCarriesThePlotAndTheTaglineOfItsLanguage(): void
    {
        $fixture = ContractFixtureLibrary::load(TvdbModule::TYPE, 'title-movie');
        self::assertInstanceOf(ContractFixture::class, $fixture);
        $recorded = [];
        foreach (Cast::toList(Cast::toStringKeyedArray(Cast::toStringKeyedArray($fixture->bodyArray()['data'] ?? null)['translations'] ?? null)['overviewTranslations'] ?? null) as $entry) {
            $row = Cast::toStringKeyedArray($entry);
            $recorded[Cast::toString($row['language'] ?? null)] = [Cast::toString($row['overview'] ?? null), Cast::toString($row['tagline'] ?? null)];
        }
        self::assertArrayHasKey('jpn', $recorded);
        self::assertNotSame('', $recorded['jpn'][1]);

        $answers = $this->titles->titles($this->connection(), [['kind' => MediaKind::Movie, 'id' => '190', 'locale' => new MetadataProviderLocale('ja-JP', 'JP')]], new MetadataProviderPass());

        self::assertTrue($answers[0]->isSuccess(), $answers[0]->getMessage());
        self::assertSame($recorded['jpn'], [$answers[0]->getValue()->overview, $answers[0]->getValue()->tagline]);
    }

    /** Each season names the languages its plot is held in, as one string joined by commas. */
    public function testASeriesNamesTheLanguagesOfEachSeasonsPlot(): void
    {
        $title = $this->title(MediaKind::Series, '121361');

        self::assertNotSame('', $title->overview, 'The record is in its original language, English.');
        $plot = $title->episodeOrders[0]->seasonPlots[1] ?? ['id' => '', 'languages' => []];
        self::assertSame('364731', $plot['id']);
        self::assertContains('eng', $plot['languages']);
        self::assertContains('spa', $plot['languages']);
        self::assertArrayNotHasKey(0, $title->episodeOrders[0]->seasonPlots, 'The specials have no plot in any language.');
    }

    public function testAMovieAnswerCarriesItsReleaseSpokenLanguagesAndTheCountrysCertification(): void
    {
        $title = $this->title(MediaKind::Movie, '190');

        self::assertSame('190', $title->providerId);
        self::assertSame('tt0111161', $title->externalIds[ExternalIdScheme::Imdb->value] ?? null);
        self::assertSame('278', $title->externalIds[ExternalIdScheme::Tmdb->value] ?? null);
        self::assertSame('1994-09-10', $title->releaseDate);
        self::assertSame(1994, $title->year);
        self::assertSame('released', $title->status);
        self::assertSame(142 * 60.0, $title->durationSeconds);
        self::assertSame('R', $title->certification);
        self::assertSame(['eng'], $title->spokenLanguages);
        self::assertSame(['US'], $title->originCountries);
        self::assertSame([], $title->episodeOrders);
    }

    public function testAGermanLocaleReadsTheGermanCertification(): void
    {
        $answers = $this->titles->titles($this->connection(), [['kind' => MediaKind::Movie, 'id' => '190', 'locale' => new MetadataProviderLocale('de-DE', 'DE')]], new MetadataProviderPass());

        self::assertTrue($answers[0]->isSuccess(), $answers[0]->getMessage());
        self::assertSame('12+', $answers[0]->getValue()->certification);
    }

    public function testAnOrderPastOnePageReadsEveryPageTheFirstAnnounces(): void
    {
        $list = $this->episodeList('71663', new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired'));

        self::assertSame(
            [[0, 1, 'Good Night'], [0, 2, 'Watching TV'], [0, 3, 'Jumping Bart'], [20, 7, 'Mypods and Boomsticks'], [20, 8, 'The Burns and the Bees'], [20, 9, 'Lisa the Drama Queen']],
            array_map(static fn(MetadataProviderEpisode $episode): array => [$episode->seasonNumber, $episode->episodeNumber, $episode->name], $list->episodes),
            'Page 1 is asked for because links.total_items is 890, and the sampler kept three episodes a page.',
        );
        $first = $list->episodes[0];
        self::assertSame(['4350173', '1987-04-19', 2 * 60.0, null], [$first->providerId, $first->airDate, $first->durationSeconds, $first->absoluteNumber]);
        self::assertSame([[0, '1987-04-19', 3], [20, '2008-11-30', 3]], array_map(static fn($season): array => [$season->number, $season->airDate, $season->episodeCount], $list->seasons));
    }

    public function testANamedAlternateIsRequestedByItsTypeAndKeepsItsNumbers(): void
    {
        $list = $this->episodeList('404602', new MetadataProviderEpisodeOrder(EpisodeOrder::Alternate, 'Four Episode Split', 'alternate'));

        self::assertSame(
            [[1, 1, '10748646'], [1, 2, '10748647'], [1, 3, '10748648']],
            array_map(static fn(MetadataProviderEpisode $episode): array => [$episode->seasonNumber, $episode->episodeNumber, $episode->providerId], $list->episodes),
        );
        self::assertNull($list->episodes[0]->airDate, 'A split that never aired keeps no date.');
        self::assertNull($list->episodes[0]->durationSeconds);
    }

    public function testRemoteIdsConvertWhenTheyNameOneTitleOfTheKind(): void
    {
        $movie = $this->titles->convert($this->connection(), MediaKind::Movie, ExternalIdScheme::Imdb, 'tt0137523', new MetadataProviderPass());
        $series = $this->titles->convert($this->connection(), MediaKind::Series, ExternalIdScheme::Tmdb, '1399', new MetadataProviderPass());
        $miss = $this->titles->convert($this->connection(), MediaKind::Series, ExternalIdScheme::Imdb, 'tt0000000', new MetadataProviderPass());

        self::assertTrue($movie->isSuccess() && $series->isSuccess() && $miss->isSuccess());
        self::assertSame('247', $movie->getValue());
        self::assertSame('121361', $series->getValue());
        self::assertSame('', $miss->getValue());
    }

    public function testASearchAnswersCandidatesWithTheirYearAndLanguage(): void
    {
        $result = $this->titles->searches($this->connection(), [['kind' => MediaKind::Series, 'name' => 'Game of Thrones', 'year' => 2011]], new MetadataProviderLocale('en-US', 'US'), new MetadataProviderPass())[0];

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertCount(2, $result->getValue());
        $first = $result->getValue()[0];
        self::assertMatchesRegularExpression('/^[1-9]\d*$/', $first->providerId);
        self::assertSame(2011, $first->year);
        self::assertSame('eng', $first->originalLanguageCode);
    }

    public function testAnUpdatesPageIsInTimeOrderAndAnEpisodeRecordMayNameItsSeries(): void
    {
        foreach (['updates-series', 'updates-episodes', 'updates-movies'] as $case) {
            $fixture = ContractFixtureLibrary::load(TvdbModule::TYPE, $case);
            self::assertInstanceOf(ContractFixture::class, $fixture);
            $body = $fixture->bodyArray();
            $stamps = array_map(static fn(mixed $row): int => Cast::toInt(Cast::toStringKeyedArray($row)['timeStamp'] ?? null), Cast::toList($body['data'] ?? null));

            self::assertNotSame([], $stamps, $case);
            $sorted = $stamps;
            sort($sorted);
            self::assertSame($sorted, $stamps, $case);
            self::assertSame(500, Cast::toInt(Cast::toStringKeyedArray($body['links'] ?? null)['page_size'] ?? null), $case);
        }
        $episodes = ContractFixtureLibrary::load(TvdbModule::TYPE, 'updates-episodes');
        self::assertInstanceOf(ContractFixture::class, $episodes);
        $seriesIds = array_filter(array_map(static fn(mixed $row): int => Cast::toInt(Cast::toStringKeyedArray($row)['seriesId'] ?? null), Cast::toList($episodes->bodyArray()['data'] ?? null)));
        self::assertNotSame([], $seriesIds);
    }

    public function testTheLoginAnswersATokenUnderData(): void
    {
        $token = $this->client->login(TvdbCredential::forConnectionKey(self::KEY), new MetadataProviderPass());

        self::assertTrue($token->isSuccess(), $token->getMessage());
        self::assertSame('[redacted]', $token->getValue());
    }

    /**
     * A series still airing answers its networks, its Wikidata and EIDR ids, its air dates, days, and time, and its default order.
     * Its `lastAired` was recorded as 2027-01-03, the episode TheTVDB had scheduled last, so it is no last air date until that day.
     */
    public function testAnAiringSeriesAnswersItsFacts(): void
    {
        $title = $this->title(MediaKind::Series, '71663');

        self::assertEquals(new MetadataProviderTitleFacts(
            networks: ['FOX'],
            wikidataId: 'Q886',
            eidrId: '10.5240/58DD-06EB-3EED-A705-EE28-7',
            lastAirDate: gmdate('Y-m-d') < '2027-01-03' ? null : '2027-01-03',
            nextAirDate: '2026-11-29',
            defaultSeasonType: TvdbSeasonType::Aired,
            orderRandomized: false,
            airsDays: ['Sunday'],
            airsTime: '20:00',
        ), $title->facts);
        self::assertNotSame('', $title->slug);
    }

    /** TheTVDB names X "X (Twitter)" among a title's remote ids, which is the account a Detailed connection keeps. */
    public function testAnAiringSeriesNamesItsXAccount(): void
    {
        $details = $this->title(MediaKind::Series, '71663', false, DetailsKept::Detailed)->details;

        self::assertNotNull($details);
        self::assertSame('https://x.com/thesimpsons', $details->links[LinkSite::Twitter->value] ?? null);
    }

    /** An ended series has no next air date, which TheTVDB answers as an empty string. */
    public function testAnEndedSeriesAnswersNoNextAirDate(): void
    {
        $facts = $this->title(MediaKind::Series, '121361')->facts;

        self::assertSame([null, '2019-05-19', '21:00'], [$facts->nextAirDate, $facts->lastAirDate, $facts->airsTime]);
        self::assertSame('10.5240/C1B5-3BA1-8991-A571-8472-W', $facts->eidrId);
        self::assertSame('', $facts->wikidataId, 'Game of Thrones lists no Wikidata id on TheTVDB.');
    }

    /** A movie answers its budget and box office as text with cents, and its production countries as alpha-3 codes. */
    public function testAMovieAnswersItsMoneyAndCountries(): void
    {
        $facts = $this->title(MediaKind::Movie, '190')->facts;

        self::assertSame([25000000, 58300000, null], [$facts->budget, $facts->boxOffice, $facts->boxOfficeUs]);
        self::assertSame(['US'], $facts->productionCountries);
        self::assertSame([[], null, ''], [$facts->networks, $facts->defaultSeasonType, $facts->airsTime], 'A movie answers no series facts.');
    }

    /** Firefly's episodes answer a season finale, the series finale, a special placed after a season, and a movie. */
    public function testAnEpisodePageAnswersFinalesSpecialPlacesAndMovies(): void
    {
        $order = $this->title(MediaKind::Series, '78874')->episodeOrders[0];
        $list = $this->episodeList('78874', $order);
        $byPlace = [];
        foreach ($list->episodes as $episode) {
            $byPlace[$episode->seasonNumber . 'x' . $episode->episodeNumber] = $episode->facts;
        }

        self::assertSame([FinaleType::Season, 1, true], [$byPlace['0x1']->finale, $byPlace['0x1']->airsAfterSeason, $byPlace['0x1']->isMovie]);
        self::assertSame(FinaleType::Series, $byPlace['1x14']->finale);
        self::assertSame([FinaleType::None, null, false], [$byPlace['1x1']->finale, $byPlace['1x1']->airsAfterSeason, $byPlace['1x1']->isMovie]);
    }

    /** The Simpsons' first specials answer the season and episode they air before. */
    public function testASpecialAnswersWhereItAirsAmongTheEpisodes(): void
    {
        $first = $this->episodeList('71663', new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired'))->episodes[0];

        self::assertSame([0, 1, 1, null], [$first->seasonNumber, $first->facts->airsBeforeSeason, $first->facts->airsBeforeEpisode, $first->facts->airsAfterSeason]);
    }

    /** A season's translation answers its name beside its plot, which is the name a season keeps in that language. */
    public function testASeasonTranslationAnswersItsName(): void
    {
        $answer = $this->client->get(TvdbCredential::forConnectionKey(self::KEY), '/seasons/364731/translations/eng', [], new MetadataProviderPass());

        self::assertTrue($answer->isSuccess(), $answer->getMessage());
        self::assertSame('Winter is Coming', Cast::toStringKeyedArray($answer->getValue()['data'] ?? null)['name'] ?? null);
    }

    /**
     * The Tabularr Metadata Provider answers a season's own name as its title when the name says more
     * than its number, so Game of Thrones' first season reaches Plex by its name, while Firefly's,
     * whose translation answers a plot and no name, reaches Plex as Season 1.
     */
    public function testASeasonNameReachesPlexAsTheSeasonsTitle(): void
    {
        $answer = $this->client->get(TvdbCredential::forConnectionKey(self::KEY), '/seasons/364731/translations/eng', [], new MetadataProviderPass());
        self::assertTrue($answer->isSuccess(), $answer->getMessage());
        $named = Cast::toString(Cast::toStringKeyedArray($answer->getValue()['data'] ?? null)['name'] ?? null);
        self::assertSame('Winter is Coming', self::plexSeasonTitle($named, 1));

        $order = $this->title(MediaKind::Series, '78874')->episodeOrders[0];
        $first = array_find($this->episodeList('78874', $order)->seasons, static fn(MetadataProviderSeason $season): bool => $season->number === 1);
        self::assertNotNull($first);
        self::assertSame(['', 'Season 1'], [$first->name, self::plexSeasonTitle($first->name, 1)]);
        self::assertNotSame('', $first->overview, 'The translation answered the plot that Plex is given as the season summary.');
    }

    /** The title the Tabularr Metadata Provider gives a season with this stored name. */
    private static function plexSeasonTitle(string $name, int $season): string
    {
        return new SeasonText($season, SeasonName::saysMore($name, $season) ? $name : null)->title();
    }

    private function episodeList(string $id, MetadataProviderEpisodeOrder $order): MetadataProviderEpisodeList
    {
        $answers = $this->episodes->episodes($this->connection(), [['id' => $id, 'order' => $order, 'seasons' => [], 'locale' => new MetadataProviderLocale('en-US', 'US')]], new MetadataProviderPass());
        self::assertTrue($answers[0]->isSuccess(), $answers[0]->getMessage());

        return $answers[0]->getValue();
    }

    /** A movie's one release is marked `global`, which names no country. */
    public function testAMovieAnswerCarriesItsReleasesAwardsAndWhatItIsBasedOn(): void
    {
        $details = $this->title(MediaKind::Movie, '190')->details;

        self::assertNotNull($details);
        self::assertEquals([new ProviderRelease('', '1994-09-10')], $details->releases);
        self::assertEquals([
            new ProviderAward('Academy Awards', 'Music (Original Score)', 1995, false),
            new ProviderAward('Academy Awards', 'Film Editing', 1995, false),
            new ProviderAward('Academy Awards', 'Cinematography', 1995, false),
        ], $details->awards);
        // The recorder redacts every `url` field of TheTVDB, so the recorded link is no address.
        self::assertEquals([new ProviderInspiration('Book', '')], $details->inspirations);
        self::assertSame([LinkSite::OfficialSite->value => 'https://movie.example.com/'], $details->links);
    }

    /** A trailer is kept with its link, and the recorded one, whose link the recorder redacts, is not. */
    public function testATrailerWithoutAnAddressIsLeftOut(): void
    {
        $details = $this->title(MediaKind::Movie, '190')->details;

        self::assertNotNull($details);
        self::assertSame([], $details->trailers);
    }

    public function testATitlesOtherNamesAreItsTranslationsAndAliasesWithTheirLanguage(): void
    {
        $movie = $this->title(MediaKind::Movie, '190')->details;
        $series = $this->title(MediaKind::Series, '121361')->details;

        self::assertNotNull($movie);
        self::assertNotNull($series);
        self::assertEquals([
            new TitleName(TitleNameKind::Alternate, '쇼생크 탈출', 'kor', null, 'translation'),
            new TitleName(TitleNameKind::Alternate, 'ショーシャンクの空に', 'jpn', null, 'translation'),
            new TitleName(TitleNameKind::Alternate, 'Le ali della libertà', 'ita', null, 'translation'),
            new TitleName(TitleNameKind::Alternate, 'ชอว์แชงค์', 'tha', null, 'alias'),
        ], $movie->otherNames);
        self::assertSame(
            ['Hra o trůny ces', '权力的游戏 zho', 'GoT eng', 'Le Trône de fer fra'],
            array_map(static fn(TitleName $name): string => $name->name . ' ' . $name->language, $series->otherNames),
        );
    }

    /** The recorded long record keeps three characters, all actors, so it names nobody of the four roles. */
    public function testOnlyAFetchThatAsksThePeopleReadsTheirRoles(): void
    {
        $short = $this->title(MediaKind::Series, '121361')->details;
        $long = $this->title(MediaKind::Series, '121361', people: true)->details;

        self::assertNotNull($short);
        self::assertNotNull($long);
        self::assertSame([], $short->people);
        self::assertSame([], $long->people);
    }

    /**
     * TheTVDB lists a series' crew among its characters after the actors, and only in the long
     * record. The producer is no role of the four, so the one person who is Creator, Producer, and
     * Showrunner is kept twice, once a role.
     */
    public function testASeriesThatWantsThePeopleReadsItsCreatorsAndItsShowrunner(): void
    {
        $details = $this->title(MediaKind::Series, '83610', true, DetailsKept::Detailed)->details;

        self::assertNotNull($details);
        self::assertSame(
            [
                ['Ryan Murphy', 'creator'],
                ['Ryan Murphy', 'showrunner'],
                ['Brad Falchuk', 'creator'],
                ['Ian Brennan', 'creator'],
            ],
            array_map(static fn(MetadataProviderCredit $credit): array => [$credit->name, $credit->role], $details->people),
        );
    }

    /** A movie answers its crew in the short record, before its actors and guest stars. */
    public function testAMovieThatWantsThePeopleReadsItsHostAndItsExecutiveProducers(): void
    {
        $details = $this->title(MediaKind::Movie, '364064', true, DetailsKept::Detailed)->details;

        self::assertNotNull($details);
        self::assertSame(
            [
                ['Jimmy Fallon', 'host'],
                ['Lorne Michaels', 'executive_producer'],
                ['Mark Ronson', 'executive_producer'],
            ],
            array_map(static fn(MetadataProviderCredit $credit): array => [$credit->name, $credit->role], $details->people),
        );
        $withoutPeople = $this->title(MediaKind::Movie, '364064', false, DetailsKept::Detailed)->details;
        self::assertNotNull($withoutPeople);
        self::assertSame([], $withoutPeople->people, 'A fetch that asks no people reads none of the four roles.');
    }

    private function title(MediaKind $kind, string $id, bool $people = false, DetailsKept $kept = DetailsKept::Standard): MetadataProviderTitle
    {
        $answers = $this->titles->titles($this->connection($kept), [['kind' => $kind, 'id' => $id, 'credits' => $people, 'locale' => new MetadataProviderLocale('en-US', 'US')]], new MetadataProviderPass());
        self::assertTrue($answers[0]->isSuccess(), $answers[0]->getMessage());

        return $answers[0]->getValue();
    }

    private function connection(DetailsKept $kept = DetailsKept::Standard): Connection
    {
        return new Connection('tvdb', 'TheTVDB', TvdbModule::TYPE, true, '', 443, true, '', self::KEY, '', detailsKept: $kept);
    }
}
