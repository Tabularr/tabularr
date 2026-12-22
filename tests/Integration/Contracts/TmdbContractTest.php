<?php

declare(strict_types=1);

namespace Tests\Integration\Contracts;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Connections\Registry\DetailsKept;
use App\Connections\Tmdb\TmdbAddress;
use App\Connections\Tmdb\TmdbClient;
use App\Connections\Tmdb\TmdbEpisodes;
use App\Connections\Tmdb\TmdbModule;
use App\Connections\Tmdb\TmdbTitleMapper;
use App\Connections\Tmdb\TmdbTitles;
use App\Core\Utils\Cast;
use App\Library\TitleNames\TitleName;
use App\Library\TitleNames\TitleNameKind;
use App\MetadataProvider\Details\DetailRole;
use App\MetadataProvider\Details\LinkSite;
use App\MetadataProvider\Details\ProviderRelease;
use App\MetadataProvider\Details\ReleaseType;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderRateLimiters;
use App\MetadataProvider\MetadataProviderRequests;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\FinaleType;
use App\MetadataProvider\Models\MetadataProviderCredit;
use App\MetadataProvider\Models\MetadataProviderEpisode;
use App\MetadataProvider\Models\MetadataProviderEpisodeList;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\MetadataProvider\Models\MetadataProviderTitle;
use App\MetadataProvider\Models\MetadataProviderTitleFacts;
use App\MetadataProvider\Models\SeriesType;
use PHPUnit\Framework\TestCase;
use Tests\Support\Contracts\ContractFixture;
use Tests\Support\Contracts\ContractFixtureLibrary;
use Tests\Support\Contracts\ReplayHttpClient;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingSleeper;

/**
 * TMDB's recorded answers replayed through the real client and its title and episode services:
 * the request each call builds, and the fields each answer maps onto.
 */
final class TmdbContractTest extends TestCase
{
    /** A read access token's shape, so the request carries no key in its URL. */
    private const string TOKEN = 'aaaa.bbbb.cccc';

    private ReplayHttpClient $http;

    private TmdbTitles $titles;

    private TmdbEpisodes $episodes;

    protected function setUp(): void
    {
        $this->http = new ReplayHttpClient(ContractFixtureLibrary::replayable(TmdbModule::TYPE));
        $clock = new RecordingSleeper();
        $client = new TmdbClient($this->http, new MetadataProviderRequests(new MetadataProviderRateLimiters($clock->now(...), $clock->sleep(...)), new SpyLogger()), new TmdbAddress(null, ContractFixtureLibrary::baseUrl(TmdbModule::TYPE)));
        $this->titles = new TmdbTitles($client);
        $this->episodes = new TmdbEpisodes($client);
    }

    protected function tearDown(): void
    {
        self::assertSame([], $this->http->unmatchedRequests(), 'A request no recording answers.');
    }

    public function testASeriesAnswerMapsEveryFieldTheMergeTakes(): void
    {
        $title = $this->title(MediaKind::Series, '1399');

        self::assertSame('1399', $title->providerId);
        self::assertNotSame('', $title->title);
        self::assertSame('en', $title->originalLanguageCode);
        self::assertSame(['US'], $title->originCountries);
        self::assertContains('en', $title->spokenLanguages);
        self::assertArrayHasKey(ExternalIdScheme::Tvdb->value, $title->externalIds);
        self::assertArrayHasKey(ExternalIdScheme::Imdb->value, $title->externalIds);
        self::assertSame('2011-04-17', $title->releaseDate);
        self::assertSame(2011, $title->year);
        self::assertSame('ended', $title->status);
        self::assertSame('TV-MA', $title->certification);
        self::assertNotSame([], $title->genres);
        self::assertNotSame('', $title->studio);
        self::assertNotNull($title->rating);
        self::assertNotSame([], $title->alternateTitles);
    }

    public function testASeriesAnswerOffersItsAiredOrderAbsoluteAndEachEpisodeGroup(): void
    {
        $title = $this->title(MediaKind::Series, '1399');

        self::assertSame(
            [['aired', 'Aired', ''], ['absolute', 'Absolute from Aired', ''], ['alternate', 'Aired Order', '5e9077d2e640d600151f32bd']],
            array_map(static fn(MetadataProviderEpisodeOrder $order): array => [$order->order->value, $order->name, $order->id], $title->episodeOrders),
            'A type 1 group is a named alternate, because TMDB\'s own seasons are its aired order.',
        );
        self::assertSame([0, 1, 2], $title->seasonNumbers, 'The sampler keeps three of the nine seasons.');
        self::assertSame([0 => 300, 1 => 10, 2 => 10], $title->seasonEpisodeCounts, 'Each season lists its episode count, which the matcher compares with the files.');
    }

    public function testAiredSeasonsRideOneRequestAsAppendsWithTheirEpisodes(): void
    {
        $list = $this->episodeList('1399', new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired'), [1, 2]);

        self::assertSame([1, 2], array_map(static fn($season): int => $season->number, $list->seasons));
        $first = $list->episodes[0];
        self::assertSame([1, 1, null], [$first->seasonNumber, $first->episodeNumber, $first->absoluteNumber]);
        self::assertSame('Winter Is Coming', $first->name);
        self::assertSame('2011-04-17', $first->airDate);
        self::assertSame(62 * 60.0, $first->durationSeconds);
        self::assertSame([2, 1], [$list->episodes[3]->seasonNumber, $list->episodes[3]->episodeNumber]);
        self::assertMatchesRegularExpression('~^/\w+\.jpg$~', $list->seasons[0]->posterPath, 'Each season carries its poster.');
        self::assertMatchesRegularExpression('~^/\w+\.jpg$~', $first->stillPath, 'Each episode carries its still.');
    }

    /** The recording scrambles its plots, so each is compared with the recorded answer. */
    public function testEachSeasonAndEpisodeCarriesItsPlotAndItsCrew(): void
    {
        $fixture = ContractFixtureLibrary::load(TmdbModule::TYPE, 'episodes-aired');
        self::assertInstanceOf(ContractFixture::class, $fixture);
        $recorded = Cast::toStringKeyedArray($fixture->bodyArray()['season/1'] ?? null);

        $list = $this->episodeList('1399', new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired'), [1, 2]);

        self::assertNotSame('', $list->seasons[0]->overview);
        self::assertSame(Cast::toString($recorded['overview'] ?? null), $list->seasons[0]->overview);
        self::assertNotSame('', $list->seasons[0]->name, 'The Tabularr Metadata Provider answers a season with its name.');
        self::assertSame(Cast::toString($recorded['name'] ?? null), $list->seasons[0]->name);
        self::assertNotSame('', $list->episodes[0]->overview);
        self::assertSame(Cast::toString(Cast::toStringKeyedArray(Cast::toList($recorded['episodes'] ?? null)[0] ?? null)['overview'] ?? null), $list->episodes[0]->overview);
        self::assertSame(['Tim Van Patten'], $list->episodes[0]->directors);
        self::assertSame(['D. B. Weiss', 'David Benioff'], array_slice($list->episodes[0]->writers, 0, 2));
    }

    public function testATitleCarriesItsPlotAndItsTagline(): void
    {
        foreach ([[MediaKind::Series, '1399', 'title-series'], [MediaKind::Movie, '550', 'title-movie']] as [$kind, $id, $case]) {
            $fixture = ContractFixtureLibrary::load(TmdbModule::TYPE, $case);
            self::assertInstanceOf(ContractFixture::class, $fixture);
            $title = $this->title($kind, $id);

            self::assertNotSame('', $title->overview, $case);
            self::assertSame(Cast::toString($fixture->bodyArray()['overview'] ?? null), $title->overview, $case);
            self::assertNotSame('', $title->tagline, $case);
            self::assertSame(Cast::toString($fixture->bodyArray()['tagline'] ?? null), $title->tagline, $case);
            self::assertNotSame('', $title->originalTitle, $case);
            self::assertSame(Cast::toString($fixture->bodyArray()[$kind === MediaKind::Series ? 'original_name' : 'original_title'] ?? null), $title->originalTitle, $case);
        }
    }

    public function testAnEpisodeGroupNumbersSeasonsByOrderAndEpisodesByTheirPlaceInIt(): void
    {
        $list = $this->episodeList('1437', new MetadataProviderEpisodeOrder(EpisodeOrder::Dvd, 'DVD Order', '6463b4890f3655011907aac2'), []);

        self::assertSame([[0, 'Specials'], [1, 'Season 1']], array_map(static fn($season): array => [$season->number, $season->name], $list->seasons), 'The groups come back out of order and are sorted.');
        $pilot = $list->episodes[3];
        self::assertSame([1, 1], [$pilot->seasonNumber, $pilot->episodeNumber]);
        self::assertSame('1048593', $pilot->providerId, 'DVD order puts the aired eleventh episode first.');
    }

    /** @param list<int> $seasons */
    private function episodeList(string $id, MetadataProviderEpisodeOrder $order, array $seasons): MetadataProviderEpisodeList
    {
        $answers = $this->episodes->episodes($this->connection(), [['id' => $id, 'order' => $order, 'seasons' => $seasons, 'locale' => new MetadataProviderLocale('en-US', 'US')]], new MetadataProviderPass());
        self::assertTrue($answers[0]->isSuccess(), $answers[0]->getMessage());

        return $answers[0]->getValue();
    }

    /** The sampler keeps three of the recorded countries, and the country is no part of the request. */
    public function testAMovieAnswerCarriesNoTvdbIdAndTheCountrysCertification(): void
    {
        $title = $this->title(MediaKind::Movie, '550', 'AU');

        self::assertArrayNotHasKey(ExternalIdScheme::Tvdb->value, $title->externalIds);
        self::assertArrayHasKey(ExternalIdScheme::Imdb->value, $title->externalIds);
        self::assertSame('released', $title->status);
        self::assertNotSame('', $title->certification);
        self::assertGreaterThan(0.0, (float) $title->durationSeconds);
        self::assertSame(1999, $title->year);
    }

    public function testATvdbIdConvertsToASeriesAndAnUnknownIdToNothing(): void
    {
        $series = $this->titles->convert($this->connection(), MediaKind::Series, ExternalIdScheme::Tvdb, '121361', new MetadataProviderPass());
        $miss = $this->titles->convert($this->connection(), MediaKind::Series, ExternalIdScheme::Imdb, 'tt0000000', new MetadataProviderPass());
        $movie = $this->titles->convert($this->connection(), MediaKind::Movie, ExternalIdScheme::Imdb, 'tt0137523', new MetadataProviderPass());

        self::assertTrue($series->isSuccess() && $miss->isSuccess() && $movie->isSuccess());
        self::assertSame('1399', $series->getValue());
        self::assertSame('', $miss->getValue());
        self::assertSame('550', $movie->getValue());
    }

    public function testAMoviesTvdbIdIsNotAsked(): void
    {
        $result = $this->titles->convert($this->connection(), MediaKind::Movie, ExternalIdScheme::Tvdb, '29488', new MetadataProviderPass());

        self::assertTrue($result->isSuccess());
        self::assertSame('', $result->getValue());
    }

    public function testASearchAnswersCandidatesWithTheirYear(): void
    {
        $result = $this->titles->searches($this->connection(), [['kind' => MediaKind::Series, 'name' => 'Game of Thrones', 'year' => 2011]], new MetadataProviderLocale('en-US', 'US'), new MetadataProviderPass())[0];

        self::assertTrue($result->isSuccess());
        self::assertNotSame([], $result->getValue());
        self::assertSame(2011, $result->getValue()[0]->year);
    }

    public function testAChangeFeedPageNamesIdsAndHowManyPagesTheDayHas(): void
    {
        foreach (['changes-series', 'changes-movie'] as $case) {
            $fixture = ContractFixtureLibrary::load(TmdbModule::TYPE, $case);
            self::assertInstanceOf(ContractFixture::class, $fixture);
            $body = $fixture->bodyArray();

            self::assertNotSame([], TmdbTitleMapper::changedIds($body), $case);
            self::assertGreaterThan(1, Cast::toInt($body['total_pages'] ?? null), $case);
            // The recording asks the day alone, as the client does.
            self::assertSame($fixture->queryValue('start_date'), $fixture->queryValue('end_date'), $case . ' asks one day, its start and its end the same.');
        }
    }

    /**
     * A movie's own change list for a day answers whether it changed that day, from the answer the
     * recording holds for a movie the day's list named. A title's list counts its end date out, so the
     * day is asked up to the next day.
     */
    public function testAMoviesOwnChangeListSaysWhetherItChangedThatDay(): void
    {
        $fixture = ContractFixtureLibrary::load(TmdbModule::TYPE, 'change-movie-title');
        self::assertInstanceOf(ContractFixture::class, $fixture);
        $day = $fixture->queryValue('start_date');
        self::assertSame(gmdate('Y-m-d', (int) strtotime($day . ' 00:00:00 UTC') + 86400), $fixture->queryValue('end_date'), 'The title is asked up to the next day.');
        if (preg_match('#/movie/(\d+)/changes#', $fixture->url, $id) !== 1) {
            self::fail('The recording asks no movie\'s change list: ' . $fixture->url);
        }

        $answers = $this->titles->changedBetween($this->connection(), MediaKind::Movie, ['1' => $id[1]], $day, $day, new MetadataProviderPass());

        self::assertTrue($answers['1']->isSuccess(), $answers['1']->getMessage());
        self::assertTrue($answers['1']->getValue(), 'The movie the day\'s list named holds changes of that day.');
    }

    /** A page past the last one TMDB serves of a day answers status_code 22, which the client reads as a day it cannot list in full. */
    public function testAPagePastTheLastTmdbServesIsADayItCannotListInFull(): void
    {
        $fixture = ContractFixtureLibrary::load(TmdbModule::TYPE, 'changes-movie-past-last-page-400');
        self::assertInstanceOf(ContractFixture::class, $fixture);
        self::assertSame(400, $fixture->status);
        self::assertSame(22, Cast::toInt($fixture->bodyArray()['status_code'] ?? null));
    }

    /** A request without credits answers the artwork paths and no people. */
    public function testATitleWithoutCreditsAnswersItsArtworkAndNoPeople(): void
    {
        $title = $this->title(MediaKind::Movie, '550');

        self::assertMatchesRegularExpression('/^\/\w+\.jpg$/', $title->posterPath);
        self::assertMatchesRegularExpression('/^\/\w+\.jpg$/', $title->backdropPath);
        self::assertNull($title->credits);
    }

    /** The recording keeps three actors and three crew members, none of them a director, writer or producer. */
    public function testAMovieWithCreditsAnswersItsActorsInBillingOrderWithPhotos(): void
    {
        $title = $this->title(MediaKind::Movie, '550', credits: true);

        self::assertNotNull($title->credits);
        self::assertSame(['actor', 'actor', 'actor'], array_map(static fn(MetadataProviderCredit $credit): string => $credit->role, $title->credits));
        foreach ($title->credits as $credit) {
            self::assertMatchesRegularExpression('/^\d+$/', $credit->personId);
            self::assertNotSame('', $credit->name);
            self::assertNotSame('', $credit->character);
            self::assertNotSame('', TmdbTitleMapper::imagePath($credit->photoPath));
        }
    }

    /** A series' crew of the Writing department are its writers, and a concept artist is no credit. */
    public function testASeriesWithCreditsAnswersItsWritersBesideItsActors(): void
    {
        $title = $this->title(MediaKind::Series, '1399', credits: true);

        self::assertNotNull($title->credits);
        self::assertSame(['actor', 'actor', 'actor', 'writer', 'writer'], array_map(static fn(MetadataProviderCredit $credit): string => $credit->role, $title->credits));
        self::assertNotSame('', $title->posterPath);
    }

    /** A series still airing answers every fact the media table shows, its next episode included. */
    public function testAnAiringSeriesAnswersItsFacts(): void
    {
        $title = $this->title(MediaKind::Series, '456');

        self::assertEquals(new MetadataProviderTitleFacts(
            networks: ['FOX'],
            voteCount: 11203,
            wikidataId: 'Q570',
            seasonCount: 38,
            seriesType: SeriesType::Scripted,
            inProduction: true,
            lastAirDate: '2026-11-15',
            nextAirDate: '2026-11-29',
            nextSeasonNumber: 38,
            nextEpisodeNumber: 9,
            productionCountries: ['US'],
            homepage: 'http://link.fixture/',
            adult: false,
            softcore: false,
        ), $title->facts);
    }

    /** An ended series has no next episode, and its production countries are every country TMDB lists. */
    public function testAnEndedSeriesAnswersNoNextEpisode(): void
    {
        $facts = $this->title(MediaKind::Series, '1399')->facts;

        self::assertSame([false, null, null, null], [$facts->inProduction, $facts->nextAirDate, $facts->nextSeasonNumber, $facts->nextEpisodeNumber]);
        self::assertSame(['GB', 'US'], $facts->productionCountries);
        self::assertSame(['HBO'], $facts->networks);
        self::assertSame('2019-05-19', $facts->lastAirDate);
    }

    /** A movie in a collection answers the collection's id, and its budget and revenue in dollars. */
    public function testAMovieInACollectionAnswersItsIdAndItsMoney(): void
    {
        $facts = $this->title(MediaKind::Movie, '11')->facts;

        self::assertSame(
            [10, 11000000, 775398007, false, false, 'http://link.fixture/mmbug/dpqn-gqki-mjwlnoy-qc-r-icf-mbug'],
            [$facts->collectionId, $facts->budget, $facts->boxOffice, $facts->video, $facts->adult, $facts->homepage],
        );
        self::assertSame([[], null, null], [$facts->networks, $facts->seasonCount, $facts->seriesType], 'A movie answers no series facts.');
        self::assertNull($this->title(MediaKind::Movie, '550')->facts->collectionId, 'A movie in no collection has no collection id.');
    }

    /** A season with a break answers a mid-season finale and a finale, each episode's rating and votes, and the season's rating. */
    public function testASeasonAnswersEachEpisodesFinaleAndRating(): void
    {
        $list = $this->episodeList('1402', new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired'), [9]);

        self::assertSame([9 => 8.3], array_column(array_map(static fn($season): array => ['n' => $season->number, 'r' => $season->rating], $list->seasons), 'r', 'n'));
        $finales = [];
        foreach ($list->episodes as $episode) {
            $finales[$episode->episodeNumber] = $episode->facts->finale;
        }
        self::assertSame(FinaleType::MidSeason, $finales[8]);
        self::assertSame(FinaleType::Season, $finales[16]);
        self::assertSame(FinaleType::None, $finales[1]);
        $first = $list->episodes[0];
        self::assertInstanceOf(MetadataProviderEpisode::class, $first);
        self::assertSame([7.678, 132, ''], [$first->facts->rating, $first->facts->voteCount, $first->facts->productionCode]);
    }

    /** Game of Thrones' episodes answer their production codes, such as 101. */
    public function testAnEpisodeAnswersItsProductionCode(): void
    {
        $list = $this->episodeList('1399', new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired'), [1, 2]);

        self::assertSame(['101', '102', '103'], array_slice(array_map(static fn(MetadataProviderEpisode $episode): string => $episode->facts->productionCode, $list->episodes), 0, 3));
    }

    /** The sampler keeps three countries of the 51, each with its one release. */
    public function testAMovieAnswerCarriesEveryReleaseWithItsCountryKindNoteAndCertification(): void
    {
        $details = $this->title(MediaKind::Movie, '550')->details;

        self::assertNotNull($details);
        self::assertEquals([
            new ProviderRelease('AE', '2009-11-23', ReleaseType::Physical, 'Blu-ray', ''),
            new ProviderRelease('AR', '1999-11-04', ReleaseType::Theatrical, '', '+18'),
            new ProviderRelease('AU', '1999-11-11', ReleaseType::Theatrical, '', 'R 18+'),
        ], $details->releases);
    }

    public function testATitlesOtherNamesCarryTheirCountryAndType(): void
    {
        $movie = $this->title(MediaKind::Movie, '550')->details;
        $series = $this->title(MediaKind::Series, '1399')->details;

        self::assertNotNull($movie);
        self::assertNotNull($series);
        $romanized = array_values(array_filter($movie->otherNames, static fn(TitleName $name): bool => $name->type === 'romanization'));
        self::assertSame(['IL', 'RU'], array_map(static fn(TitleName $name): ?string => $name->country, $romanized));
        foreach ([...$movie->otherNames, ...$series->otherNames] as $name) {
            if ($name->kind === TitleNameKind::Alternate) {
                self::assertMatchesRegularExpression('/^[A-Z]{2}(,[A-Z]{2})*$/', (string) $name->country, $name->name);
            }
        }
        self::assertSame(TitleNameKind::Original, $series->otherNames[0]->kind);
    }

    public function testASeriesNamesItsSocialAccountsAndAMovieOnlyThoseItHas(): void
    {
        $series = $this->title(MediaKind::Series, '1399')->details;
        $movie = $this->title(MediaKind::Movie, '550')->details;

        self::assertNotNull($series);
        self::assertNotNull($movie);
        self::assertSame([
            LinkSite::Facebook->value  => 'https://www.facebook.com/FmdkCmPjbvian',
            LinkSite::Instagram->value => 'https://www.instagram.com/whzdgmzflzjkv',
            LinkSite::Twitter->value   => 'https://x.com/FmdkCmPjbvian',
        ], $series->links);
        self::assertSame([LinkSite::Facebook->value => 'https://www.facebook.com/SthtuUzlx'], $movie->links);
    }

    /** `created_by` rides every series answer, and its people are kept only beside the credits. */
    public function testASeriesNamesItsCreatorsInTheAnswerThatAsksTheCredits(): void
    {
        $with = $this->title(MediaKind::Series, '1399', credits: true)->details;
        $without = $this->title(MediaKind::Series, '1399')->details;

        self::assertNotNull($with);
        self::assertNotNull($without);
        self::assertEquals([
            new MetadataProviderCredit('9813', 'David Benioff', DetailRole::Creator->value, '', '/xvNN5huL0X8yJ7h3IZfGG4O2zBD.jpg'),
            new MetadataProviderCredit('228068', 'D. B. Weiss', DetailRole::Creator->value, '', '/6Wt006TIQoDSSnl0YaKihfn3w7K.jpg'),
        ], $with->people);
        self::assertSame([], $without->people);
    }

    /**
     * A connection that keeps Detailed asks for the keywords in the same request, and its answer
     * carries the keywords, the companies with their roles, and the ratings by country, which
     * `TmdbTitleMapperDetailsTest` reads field by field from the same recordings.
     */
    public function testADetailedTitleAnswersItsKeywordsCompaniesAndRatingsInOneRequest(): void
    {
        $series = $this->title(MediaKind::Series, '1399', detailed: true);
        $movie = $this->title(MediaKind::Movie, '550', detailed: true);

        self::assertNotNull($series->links);
        self::assertNotNull($movie->links);
        self::assertSame([6, 7, 8], [count($series->links->keywords), count($series->links->companies), count($series->links->ratings)]);
        self::assertSame([8, 5, 7], [count($movie->links->keywords), count($movie->links->companies), count($movie->links->ratings)]);
        self::assertSame(['CA', '18A', 'Violence'], array_values($movie->links->ratings[5]));
        self::assertSame(['Game of Thrones', 'TV-MA'], [$series->title, $series->certification], 'The Detailed answer still maps everything a Standard one does.');
    }

    public function testAStandardTitleAsksNoKeywordsAndAnswersNoDetails(): void
    {
        self::assertNull($this->title(MediaKind::Series, '1399')->links);
        self::assertNull($this->title(MediaKind::Movie, '550')->links);
    }

    private function title(MediaKind $kind, string $id, string $country = 'US', bool $credits = false, bool $detailed = false): MetadataProviderTitle
    {
        $answers = $this->titles->titles($this->connection($detailed), [['kind' => $kind, 'id' => $id, 'credits' => $credits, 'locale' => new MetadataProviderLocale('en-US', $country)]], new MetadataProviderPass());
        self::assertTrue($answers[0]->isSuccess(), $answers[0]->getMessage());

        return $answers[0]->getValue();
    }

    private function connection(bool $detailed = false): Connection
    {
        return new Connection('tmdb', 'TMDB', TmdbModule::TYPE, true, '', 443, true, '', self::TOKEN, '', detailsKept: $detailed ? DetailsKept::Detailed : DetailsKept::Standard);
    }
}
