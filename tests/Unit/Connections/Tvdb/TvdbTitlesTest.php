<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tvdb;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Tvdb\TvdbClient;
use App\Connections\Tvdb\TvdbLocale;
use App\Connections\Tvdb\TvdbModule;
use App\Connections\Tvdb\TvdbTitles;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\Matching\MatchQueryForm;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderRateLimiters;
use App\MetadataProvider\MetadataProviderRequests;
use App\MetadataProvider\Models\ExternalIdScheme;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\InMemoryMetadataProviderTokens;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingSleeper;
use Tests\Unit\Connections\Tmdb\ScriptedHttpClient;

/** The updates feed read one day at a time, and the ids TheTVDB converts without asking. */
final class TvdbTitlesTest extends TestCase
{
    public function testTheSearchIsRetriedByTheFirstWordsOfAName(): void
    {
        self::assertSame([MatchQueryForm::FirstWords], $this->titles(new ScriptedHttpClient([]))->searchRetries());
    }

    public function testADayOfSeriesUpdatesReadsSeriesAndTheSeriesOfEachEpisodeUntilTheDayEnds(): void
    {
        $day = gmdate('Y-m-d', strtotime('-2 days'));
        $start = (int) strtotime($day . ' 00:00 UTC');
        $http = new ScriptedHttpClient([
            TvdbAnswers::login(),
            TvdbAnswers::ok([['recordId' => 10, 'timeStamp' => $start + 5], ['recordId' => 11, 'timeStamp' => $start + 9]], ['next' => 'page=1']),
            TvdbAnswers::ok([['recordId' => 10, 'timeStamp' => $start + 80_000], ['recordId' => 99, 'timeStamp' => $start + 86_400]], ['next' => 'page=2']),
            TvdbAnswers::ok([['recordId' => 500, 'seriesId' => 12, 'timeStamp' => $start + 7], ['recordId' => 501, 'timeStamp' => $start + 8]], ['next' => null]),
        ]);

        $result = $this->titles($http)->changedIds($this->connection(), MediaKind::Series, $day, new MetadataProviderPass());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['10', '11', '12'], $result->getValue(), 'Record 99 is the next day, and an episode with no series names none.');
        self::assertSame(
            [
                'https://api4.thetvdb.com/v4/updates?since=' . $start . '&type=series&page=0',
                'https://api4.thetvdb.com/v4/updates?since=' . $start . '&type=series&page=1',
                'https://api4.thetvdb.com/v4/updates?since=' . $start . '&type=episodes&page=0',
            ],
            array_slice(array_column($http->sent, 'url'), 1),
        );
    }

    public function testADayOfMovieUpdatesReadsMoviesAlone(): void
    {
        $day = gmdate('Y-m-d', strtotime('-1 day'));
        $http = new ScriptedHttpClient([TvdbAnswers::login(), TvdbAnswers::ok([['recordId' => 247, 'timeStamp' => (int) strtotime($day . ' 12:00 UTC')]])]);

        $result = $this->titles($http)->changedIds($this->connection(), MediaKind::Movie, $day, new MetadataProviderPass());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['247'], $result->getValue());
        self::assertStringContainsString('type=movies', $http->sent[1]['url']);
    }

    public function testTheOldestDayARefreshReadsIsInsideTheFeedsNinetyDays(): void
    {
        $day = gmdate('Y-m-d', strtotime('-' . SettingsRegistry::METADATA_PROVIDER_CHANGE_FEED_WINDOW_DAYS . ' days'));
        $start = (int) strtotime($day . ' 00:00 UTC');
        $http = new ScriptedHttpClient([TvdbAnswers::login(), TvdbAnswers::ok([['recordId' => 247, 'timeStamp' => $start + 60]])]);

        $result = $this->titles($http)->changedIds($this->connection(), MediaKind::Movie, $day, new MetadataProviderPass());

        self::assertLessThan(TvdbTitles::UPDATES_WINDOW_DAYS, SettingsRegistry::METADATA_PROVIDER_CHANGE_FEED_WINDOW_DAYS);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['247'], $result->getValue());
        self::assertSame('https://api4.thetvdb.com/v4/updates?since=' . $start . '&type=movies&page=0', $http->sent[1]['url']);
    }

    public function testADayPastTheFeedsNinetyDaysIsRefusedWithoutARequest(): void
    {
        $http = new ScriptedHttpClient([]);

        $day = gmdate('Y-m-d', strtotime('-120 days'));
        $result = $this->titles($http)->changedIds($this->connection(), MediaKind::Series, $day, new MetadataProviderPass());

        self::assertTrue($result->isFailure());
        self::assertSame(MetadataProviderFailure::FeedDayUnlisted, $result->getFailureReason());
        self::assertSame('TVDB keeps updates for 90 days, so ' . gmdate('M j, Y', (int) strtotime($day . ' UTC')) . ' cannot be read.', $result->getMessage());
        self::assertSame([], $http->sent);
    }

    /** A day whose updates run past the pages Tabularr reads names the day as the refresh's warning does. */
    public function testADayPastThePageCapNamesTheDayInTheWarningsForm(): void
    {
        $day = gmdate('Y-m-d', strtotime('-2 days'));
        $start = (int) strtotime($day . ' 00:00 UTC');
        $answers = [TvdbAnswers::login()];
        for ($page = 0; $page < TvdbTitles::UPDATES_PAGE_CAP; $page++) {
            $answers[] = TvdbAnswers::ok([['recordId' => 247 + $page, 'timeStamp' => $start + 60]], ['next' => 'more']);
        }

        $result = $this->titles(new ScriptedHttpClient($answers))->changedIds($this->connection(), MediaKind::Movie, $day, new MetadataProviderPass());

        self::assertTrue($result->isFailure());
        self::assertSame(MetadataProviderFailure::FeedDayUnlisted, $result->getFailureReason());
        self::assertSame('TVDB lists more than 200 pages of movies updates on ' . gmdate('M j, Y', $start) . '.', $result->getMessage());
    }

    /** TheTVDB keeps no change list per title, so it names no window, and an ask sends nothing. */
    public function testNoTitleIsAskedAboutADayBecauseTheTvdbKeepsNoChangeListPerTitle(): void
    {
        $http = new ScriptedHttpClient([]);

        self::assertNull($this->titles($http)->titleChangeWindowDays(MediaKind::Series));
        self::assertNull($this->titles($http)->titleChangeWindowDays(MediaKind::Movie));
        $answers = $this->titles($http)->changedBetween($this->connection(), MediaKind::Series, [1 => '81189'], gmdate('Y-m-d'), gmdate('Y-m-d'), new MetadataProviderPass());
        self::assertSame(MetadataProviderFailure::NotFound, $answers[1]->getFailureReason());
        self::assertSame([], $http->sent);
    }

    public function testAFeedPageAnsweredWithAnErrorIsAFailedReadAndNotADayTooOldToList(): void
    {
        $http = new ScriptedHttpClient([TvdbAnswers::login(), TvdbAnswers::json(503, ['status' => 'failure'])]);

        $result = $this->titles($http)->changedIds($this->connection(), MediaKind::Movie, gmdate('Y-m-d', strtotime('-2 days')), new MetadataProviderPass());

        self::assertTrue($result->isFailure());
        self::assertSame(MetadataProviderFailure::BadAnswer, $result->getFailureReason(), 'A refresh reads the day again, and fetches no title again for it.');
    }

    /** TheTVDB's own id and an IMDb id that is no IMDb id need no request. */
    public function testOnlyTheIdsTheTvdbCanTellApartAreConverted(): void
    {
        $http = new ScriptedHttpClient([]);
        $titles = $this->titles($http);

        $own = $titles->convert($this->connection(), MediaKind::Series, ExternalIdScheme::Tvdb, '121361', new MetadataProviderPass());
        $badTmdb = $titles->convert($this->connection(), MediaKind::Movie, ExternalIdScheme::Tmdb, 'x550', new MetadataProviderPass());
        $badImdb = $titles->convert($this->connection(), MediaKind::Series, ExternalIdScheme::Imdb, '0944947', new MetadataProviderPass());

        self::assertTrue($own->isSuccess() && $badTmdb->isSuccess() && $badImdb->isSuccess());
        self::assertSame(['121361', '', ''], [$own->getValue(), $badTmdb->getValue(), $badImdb->getValue()]);
        self::assertSame([], $http->sent);
    }

    /** A movie's TMDB id converts when the answer names one movie, and an answer naming two converts to none. */
    public function testAMoviesTmdbIdConvertsWhenTheAnswerNamesOneMovie(): void
    {
        $http = new ScriptedHttpClient([
            TvdbAnswers::login(),
            TvdbAnswers::ok([['movie' => ['id' => 148, 'name' => 'Fight Club']], ['series' => ['id' => 9, 'name' => 'Another']]]),
            TvdbAnswers::ok([['movie' => ['id' => 148, 'name' => 'Fight Club']], ['movie' => ['id' => 7, 'name' => 'Another']]]),
        ]);
        $titles = $this->titles($http);

        $one = $titles->convert($this->connection(), MediaKind::Movie, ExternalIdScheme::Tmdb, '550', new MetadataProviderPass());
        $two = $titles->convert($this->connection(), MediaKind::Movie, ExternalIdScheme::Tmdb, '551', new MetadataProviderPass());

        self::assertSame(['148', ''], [$one->getValue(), $two->getValue()]);
        self::assertSame(
            ['https://api4.thetvdb.com/v4/search/remoteid/550', 'https://api4.thetvdb.com/v4/search/remoteid/551'],
            array_slice(array_column($http->sent, 'url'), 1),
        );
    }

    /** A dereferrer address names the id, and anything else is not TheTVDB's, both without a request. */
    public function testADereferrerAddressNamesTheIdWithoutARequest(): void
    {
        $http = new ScriptedHttpClient([]);
        $titles = $this->titles($http);

        $series = $titles->addressId($this->connection(), MediaKind::Series, 'https://thetvdb.com/dereferrer/series/442177', new MetadataProviderPass());
        $movieUnderSeries = $titles->addressId($this->connection(), MediaKind::Movie, 'https://thetvdb.com/dereferrer/series/442177', new MetadataProviderPass());
        $tmdb = $titles->addressId($this->connection(), MediaKind::Series, 'https://www.themoviedb.org/tv/2316', new MetadataProviderPass());

        self::assertSame(['442177', '', ''], [$series->getValue(), $movieUnderSeries->getValue(), $tmdb->getValue()]);
        self::assertSame([], $http->sent);
    }

    /** A title page names a slug, even one made of digits alone, and the slug lookup answers the id. */
    public function testASlugAddressIsLookedUpByItsSlug(): void
    {
        $http = new ScriptedHttpClient([
            TvdbAnswers::login(),
            TvdbAnswers::ok(['id' => 386167, 'slug' => '24', 'name' => 'H24I']),
            TvdbAnswers::ok(['id' => 2187, 'slug' => 'heat', 'name' => 'Heat']),
            TvdbAnswers::json(404, ['status' => 'failure', 'message' => 'NotFoundException', 'data' => null]),
        ]);
        $titles = $this->titles($http);

        $digits = $titles->addressId($this->connection(), MediaKind::Series, 'https://thetvdb.com/series/24/seasons', new MetadataProviderPass());
        $movie = $titles->addressId($this->connection(), MediaKind::Movie, 'thetvdb.com/movies/Heat', new MetadataProviderPass());
        $gone = $titles->addressId($this->connection(), MediaKind::Series, 'https://thetvdb.com/series/no-such-show', new MetadataProviderPass());

        self::assertTrue($gone->isSuccess(), 'A slug TheTVDB does not hold is no title, not a failure.');
        self::assertSame(['386167', '2187', ''], [$digits->getValue(), $movie->getValue(), $gone->getValue()], 'The slug 24 is not the series of id 24.');
        self::assertSame(
            [
                'https://api4.thetvdb.com/v4/series/slug/24',
                'https://api4.thetvdb.com/v4/movies/slug/heat',
                'https://api4.thetvdb.com/v4/series/slug/no-such-show',
            ],
            array_slice(array_column($http->sent, 'url'), 1),
        );
    }

    public function testATitleIdThatIsNoNumberIsNotFoundWithoutARequest(): void
    {
        $http = new ScriptedHttpClient([]);

        $answers = $this->titles($http)->titles($this->connection(), [['kind' => MediaKind::Series, 'id' => 'tt123', 'locale' => new \App\MetadataProvider\Models\MetadataProviderLocale('en-US', 'US')]], new MetadataProviderPass());

        self::assertTrue($answers[0]->isFailure());
        self::assertSame(MetadataProviderFailure::NotFound, $answers[0]->getFailureReason());
        self::assertSame([], $http->sent);
    }

    private function titles(ScriptedHttpClient $http): TvdbTitles
    {
        $clock = new RecordingSleeper();
        $logger = new SpyLogger();
        $client = new TvdbClient($http, new MetadataProviderRequests(new MetadataProviderRateLimiters($clock->now(...), $clock->sleep(...)), $logger), new InMemoryMetadataProviderTokens(), new ResultHandler($logger), $logger);

        return new TvdbTitles($client, new TvdbLocale(new LanguageUtils()));
    }

    private function connection(): Connection
    {
        return new Connection('tvdb', 'TheTVDB', TvdbModule::TYPE, true, '', 443, true, '', 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee', '');
    }
}
