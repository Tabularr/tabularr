<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\EpisodeOrders;

use App\Config\SettingsRegistry;
use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\EpisodeOrders\PlexMetadataClient;
use App\Connections\Plex\EpisodeOrders\PlexShowOrders;
use App\Connections\Registry\Connection;
use App\Core\Http\HttpClient;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaServer\EpisodeOrders\OrderServer;
use App\MediaServer\EpisodeOrders\OrderSettler;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ServerActivity;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShowOrder;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;

/** The requests Plex's episode orders take and give, in the shapes measured on 1.43.3. */
final class PlexShowOrdersTest extends TestCase
{
    private const string GUID = 'plex://show/5d9c0874705e7a001e6ddd35';

    private const string ORDERS = ':Library default|tmdbAiring:The Movie Database (Aired)|tvdbAiring:TheTVDB (Aired)|tmdbGroup-62e3:The Movie Database (Intended Order)';

    /** @var list<string> every request, as "METHOD url" */
    private array $requests = [];

    /** @var list<string> the tokens of the requests to Plex's metadata service */
    private array $tokens = [];

    private SpyLogger $logger;

    private string $libraryOrder = 'aired';

    private string $orders = self::ORDERS;

    private int $metadataStatus = 200;

    /** @var array<string, int> the status of the metadata service for one item, by its key */
    private array $metadataStatusOf = [];

    private int $episodesOfSeason = 2;

    private int $seasons = 1;

    /** @var list<int> the window of each request of several at once */
    private array $windows = [];

    private int $updatedAt = 1_795_570_521;

    /** @var list<array<string, mixed>> what Plex lists under its activities */
    private array $activities = [];

    /** @var list<list<array<string, mixed>>> what Plex lists under its activities at each ask, before $activities */
    private array $activitiesAtEachAsk = [];

    /** @var list<int> the milliseconds of each pause of a wait */
    private array $slept = [];

    protected function setUp(): void
    {
        $this->logger = new SpyLogger();
    }

    public function testAShowIsReadInEveryLibraryThatHoldsIt(): void
    {
        $shows = $this->service()->shows($this->connection(), 'http://plex:32400', ['6546'])->getValue();

        self::assertSame([['6546', '1', 'Anime'], ['7001', '2', 'Anime 4K']], array_map(static fn(ServerShow $show): array => [$show->remoteId, $show->libraryId, $show->libraryName], $shows));
        self::assertSame('tmdbGroup-62e3', $shows[0]->orderId, 'The item\'s own showOrdering is stale and never read.');
        self::assertEquals([new ShowOrder('tmdbAiring', 'The Movie Database (Aired)', 'aired'), new ShowOrder('tvdbAiring', 'TheTVDB (Aired)'), new ShowOrder('tmdbGroup-62e3', 'The Movie Database (Intended Order)', '62e3')], $shows[0]->orders);
        self::assertSame('tvdbAiring', $shows[0]->libraryOrderId, 'A library calls TheTVDB\'s order aired.');
        self::assertSame(1_795_570_521, $shows[0]->refreshedAt);
    }

    /**
     * 7Seeds as the lab's Plex 1.43.3 answered after a refresh (verify/plex-orders-lab-2026-11-23,
     * out/baseline-731-tmdb-aired.json.gz), with TMDB's group Netflix Parts. Each order names the
     * TMDB order it is, so the list Tabularr keeps says what the Episode Matching area of Metadata Matches
     * compares with TMDB's orders.
     */
    public function testEachOrderNamesTheTmdbOrderItIs(): void
    {
        $this->orders = ':Library default|tmdbAiring:The Movie Database (Aired)|tvdbAiring:TheTVDB (Aired)|tvdbDvd:TheTVDB (DVD)|tvdbAbsolute:TheTVDB (Absolute)|tmdbGroup-638e16530e64af00deabedd4:The Movie Database (Netflix Parts)';

        $orders = $this->service()->shows($this->connection(), 'http://plex:32400', ['6546'])->getValue()[0]->orders;

        self::assertSame(
            [['tmdbAiring', 'aired'], ['tvdbAiring', ''], ['tvdbDvd', ''], ['tvdbAbsolute', ''], ['tmdbGroup-638e16530e64af00deabedd4', '638e16530e64af00deabedd4']],
            array_map(static fn(ShowOrder $order): array => [$order->id, $order->tmdb], $orders),
        );
    }

    /**
     * A Plex signed in to plex.tv names an order it no longer offers "Deprecated - TheTVDB
     * (Aired)", and the show keeps the order's own name, with the mark that Plex stopped offering it.
     */
    public function testAnOrderPlexMarksDeprecatedKeepsItsNameAndSaysPlexStoppedOfferingIt(): void
    {
        $this->orders = ':Library default|tmdbAiring:The Movie Database (Aired)|tvdbAiring:Deprecated - TheTVDB (Aired)|tvdbDvd:Deprecated - TheTVDB (DVD)';

        $show = $this->service()->shows($this->connection(), 'http://plex:32400', ['6546'])->getValue()[0];

        self::assertSame(
            [['tmdbAiring', 'The Movie Database (Aired)', false], ['tvdbAiring', 'TheTVDB (Aired)', true], ['tvdbDvd', 'TheTVDB (DVD)', true]],
            array_map(static fn(ShowOrder $order): array => [$order->id, $order->name, $order->stopped], $show->orders),
        );
        self::assertSame(['TheTVDB (Aired)', true, false], [$show->nameOf('tvdbAiring'), $show->stoppedOffering('tvdbAiring'), $show->stoppedOffering('tmdbAiring')]);
    }

    public function testAShowPlexDidNotRefreshNamesTheLibrarysOrderAsTheLibraryDoes(): void
    {
        $this->orders = ':Library default|aired:TheTVDB|dvd:DVD';

        self::assertSame('aired', $this->service()->shows($this->connection(), 'http://plex:32400', ['6546'])->getValue()[0]->libraryOrderId);
    }

    public function testAnOrderTheShowDoesNotOfferIsNeverSent(): void
    {
        $set = $this->service()->setOrder($this->connection(), 'http://plex:32400', $this->show(), 'nonsense');

        self::assertTrue($set->isFailure());
        self::assertSame([], $this->requests);
    }

    public function testAnOrderIsSetOnTheShowAndEmptyIsTheLibrarys(): void
    {
        self::assertTrue($this->service()->setOrder($this->connection(), 'http://plex:32400', $this->show(), 'tvdbAiring')->isSuccess());
        self::assertTrue($this->service()->setOrder($this->connection(), 'http://plex:32400', $this->show(), '')->isSuccess());
        self::assertTrue($this->service()->refresh($this->connection(), 'http://plex:32400', $this->show())->isSuccess());

        self::assertSame([
            'PUT http://plex:32400/library/metadata/6546/prefs?showOrdering=tvdbAiring',
            'PUT http://plex:32400/library/metadata/6546/prefs?showOrdering=',
            'PUT http://plex:32400/library/metadata/6546/refresh',
        ], $this->requests);
    }

    /**
     * Plex updates a show's metadata by itself after its order changes and lists that work under its
     * activities until it is done, which is how a wait for the change knows Plex is still at it.
     * Another kind of activity, such as a scan, is no update of metadata. Plex names the item only
     * in the subtitle, so an update is of this show when the subtitle is its title, alone or with
     * the season Plex works on.
     */
    public function testPlexListsItsUpdatesOfMetadataEachMarkedByWhetherItIsOfTheShow(): void
    {
        $this->activities = [['uuid' => 'u-0', 'type' => 'library.update.section', 'title' => 'Scanning']];
        self::assertSame([], $this->service()->updating($this->connection(), 'http://plex:32400', $this->show())->getValue());

        foreach (['Samurai Jack S01', 'Samurai Jack (2001)', 'Samurai Jacket S01', 'Firefly S01', 'Samurai'] as $index => $subtitle) {
            $this->activities[] = ['uuid' => 'u-' . ($index + 1), 'type' => 'library.update.item.metadata', 'title' => 'Updating Metadata', 'subtitle' => $subtitle, 'progress' => 24];
        }
        $listed = $this->service()->updating($this->connection(), 'http://plex:32400', $this->show())->getValue();

        self::assertEquals([
            new ServerActivity('u-1', 'Updating Metadata', 'Samurai Jack S01', true),
            new ServerActivity('u-2', 'Updating Metadata', 'Samurai Jack (2001)', true),
            new ServerActivity('u-3', 'Updating Metadata', 'Samurai Jacket S01', false),
            new ServerActivity('u-4', 'Updating Metadata', 'Firefly S01', false),
            new ServerActivity('u-5', 'Updating Metadata', 'Samurai', false),
        ], $listed);
        self::assertContains('GET http://plex:32400/activities', $this->requests);
    }

    /**
     * Plex names the series it updates by its title, alone, with its year, or with the season it
     * works on. A series whose title only starts with this one's, such as Samurai Jack Classics
     * beside Samurai Jack, and a series of the same title from another year are other series, so
     * their updates never hold the wait. A title Plex writes with a colon, right-to-left text, or
     * marks is matched as it is written.
     */
    public function testAnUpdateIsOfTheShowOnlyWhenPlexNamesItsTitleAloneWithItsYearOrWithASeason(): void
    {
        $subtitles = [
            'Samurai Jack' => true,
            'Samurai Jack S01' => true,
            'Samurai Jack S00' => true,
            'Samurai Jack S105' => true,
            'Samurai Jack (2001)' => true,
            'Samurai Jack (2017)' => false,
            'Samurai Jack Classics S01' => false,
            'Samurai Jack Classics (2001)' => false,
            'Samurai Jack S01 Extras' => false,
            'Samurai Jack Season 1' => false,
            'Samurai Jack (US) S01' => false,
            'Samurai Jacks S01' => false,
            'samurai jack S01' => false,
        ];
        foreach (array_keys($subtitles) as $index => $subtitle) {
            $this->activities[] = ['uuid' => 'u-' . $index, 'type' => 'library.update.item.metadata', 'title' => 'Updating Metadata', 'subtitle' => $subtitle];
        }

        $listed = $this->service()->updating($this->connection(), 'http://plex:32400', $this->show())->getValue();

        self::assertSame($subtitles, array_combine(
            array_map(static fn(ServerActivity $activity): string => $activity->subtitle, $listed),
            array_map(static fn(ServerActivity $activity): bool => $activity->ofShow, $listed),
        ));

        foreach (['Star Trek: Discovery' => 2017, 'עמק השווה' => 2019, 'Ōoku: The Inner Chambers' => null, 'Dragon Ball' => 1986] as $title => $year) {
            $show = new ServerShow('6546', self::GUID, $title, $year, '1', 'Anime', '', [], 'tmdbAiring', null, 62);
            $this->activities = [
                ['uuid' => 'a', 'type' => 'library.update.item.metadata', 'title' => 'Updating Metadata', 'subtitle' => $title . ' S02'],
                ['uuid' => 'b', 'type' => 'library.update.item.metadata', 'title' => 'Updating Metadata', 'subtitle' => $title . ' (' . ($year ?? 2023) . ')'],
                ['uuid' => 'c', 'type' => 'library.update.item.metadata', 'title' => 'Updating Metadata', 'subtitle' => $title . ' Z S01'],
            ];
            $marks = array_map(static fn(ServerActivity $activity): bool => $activity->ofShow, $this->service()->updating($this->connection(), 'http://plex:32400', $show)->getValue());
            self::assertSame([true, true, false], $marks, $title);
        }
    }

    /**
     * A Plex server can list an update of another series' metadata, or of a whole library, for
     * minutes, and a wait that took any update for this series' own would read nothing for 180 s
     * after each series it set. Only an update Plex names this series in, "Samurai Jack S01", holds the
     * wait. While Plex updates something else, this series' update may wait behind it, so its
     * episodes are read three seconds apart until two reads agree with the episode moved.
     */
    public function testAnUpdateOfAnotherItemNeverHoldsTheWaitForThisSeries(): void
    {
        $other = ['uuid' => 'u-2', 'type' => 'library.update.item.metadata', 'title' => 'Updating Metadata', 'subtitle' => 'Firefly S01', 'progress' => 10];
        $this->activities = [$other];

        $differing = $this->settle();

        self::assertSame(0, $differing);
        self::assertSame(2, $this->episodeReads(), 'Two equal reads end the wait.');
        self::assertSame([500, SettingsRegistry::EPISODE_ORDER_SETTLE_POLL_SECONDS * 1000], $this->slept, 'The wait takes 3.5 s, not 180.');
    }

    public function testAnUpdateOfThisSeriesHoldsTheWaitUntilPlexIsDoneAndIsLoggedOnce(): void
    {
        $own = ['uuid' => 'u-1', 'type' => 'library.update.item.metadata', 'title' => 'Updating Metadata', 'subtitle' => 'Samurai Jack S01', 'progress' => 24];
        $other = ['uuid' => 'u-2', 'type' => 'library.update.item.metadata', 'title' => 'Updating Metadata', 'subtitle' => 'Firefly S01', 'progress' => 10];
        $this->activitiesAtEachAsk = [[$own, $other], [$own, $other], [$own], [], []];

        self::assertSame(0, $this->settle());
        self::assertSame(2, $this->episodeReads(), 'No episode is read while Plex updates this series.');
        self::assertSame([500, 500, 500, 500, 500], $this->slept);
        $held = array_values(array_filter($this->logged(), static fn(string $line): bool => str_contains($line, 'Samurai Jack S01')));
        self::assertCount(1, $held, 'Each activity the wait holds for is logged once.');
        self::assertStringContainsString('Updating Metadata', $held[0]);
        self::assertSame([], array_values(array_filter($this->logged(), static fn(string $line): bool => str_contains($line, 'Firefly'))), 'An activity the wait does not hold for is not logged as one.');
    }

    public function testTheEpisodesOfAnOrderComeFromPlexsMetadataServicePageByPage(): void
    {
        $this->episodesOfSeason = 130;
        $episodes = $this->service()->inOrder($this->connection(), 'http://plex:32400', $this->show(), 'tvdbAiring')->getValue();

        self::assertCount(130, $episodes);
        self::assertSame(['S01E01', 'plex://episode/1', 'Episode 1', '2001-08-10', ['tvdb' => ['9001']]], [$episodes[0]->code(), $episodes[0]->guid, $episodes[0]->title, $episodes[0]->date, $episodes[0]->ids]);
        $asked = array_values(array_filter($this->requests, static fn(string $request): bool => str_contains($request, 'metadata.provider.plex.tv')));
        self::assertSame([
            'GET https://metadata.provider.plex.tv/library/metadata/5d9c0874705e7a001e6ddd35/children?episodeOrder=tvdbAiring&includeGuids=1&X-Plex-Container-Start=0&X-Plex-Container-Size=100',
            'GET https://metadata.provider.plex.tv/library/metadata/season1/children?episodeOrder=tvdbAiring&includeGuids=1&X-Plex-Container-Start=0&X-Plex-Container-Size=100',
            'GET https://metadata.provider.plex.tv/library/metadata/season1/children?episodeOrder=tvdbAiring&includeGuids=1&X-Plex-Container-Start=100&X-Plex-Container-Size=100',
        ], $asked);
        self::assertSame(['owner-token'], array_values(array_unique($this->tokens)));
        self::assertStringNotContainsString('owner-token', implode(' ', $this->requests), 'The token travels in a header and never in an address.');
    }

    /**
     * The seasons of an order are asked a few at a time in one go, not one after another, because a
     * series with forty seasons waited forty round trips to plex.tv for one preview.
     */
    public function testTheSeasonsOfAnOrderAreAskedAFewAtATime(): void
    {
        $this->seasons = 6;
        $episodes = $this->service()->inOrder($this->connection(), 'http://plex:32400', $this->show(), 'tvdbAiring')->getValue();

        self::assertCount(12, $episodes);
        self::assertSame(['S01E01', 'S01E02', 'S02E01', 'S02E02', 'S06E02'], [$episodes[0]->code(), $episodes[1]->code(), $episodes[2]->code(), $episodes[3]->code(), $episodes[11]->code()], 'The seasons keep their order.');
        self::assertSame([SettingsRegistry::PLEX_METADATA_SERVICE_AT_ONCE], $this->windows, 'One request of several asks every season, a few at a time.');
        self::assertCount(7, array_filter($this->requests, static fn(string $request): bool => str_contains($request, 'metadata.provider.plex.tv')));
    }

    public function testASeasonTheServiceRefusesFailsTheOrder(): void
    {
        $this->seasons = 3;
        $service = $this->service();
        $this->metadataStatusOf = ['season2' => 503];

        $read = $service->inOrder($this->connection(), 'http://plex:32400', $this->show(), 'tvdbAiring');

        self::assertTrue($read->isFailure());
        self::assertSame('Plex\'s metadata service answered HTTP 503.', $read->getMessage());
    }

    public function testAnOrderTheServiceDoesNotKnowIsAFailureAndNoEmptySeries(): void
    {
        $this->episodesOfSeason = 0;

        $read = $this->service()->inOrder($this->connection(), 'http://plex:32400', $this->show(), 'nonsense');

        self::assertTrue($read->isFailure());
        self::assertSame('Plex\'s metadata service lists no episodes of this series in the order.', $read->getMessage());
    }

    public function testAServiceThatDoesNotAnswerIsNamedWithoutTheToken(): void
    {
        foreach ([[0, 'Plex\'s metadata service could not be reached.'], [503, 'Plex\'s metadata service answered HTTP 503.']] as [$status, $message]) {
            $this->metadataStatus = $status;
            $read = $this->service()->inOrder($this->connection(), 'http://plex:32400', $this->show(), 'tvdbAiring');
            self::assertTrue($read->isFailure());
            self::assertSame($message, $read->getMessage());
        }
        self::assertStringNotContainsString('owner-token', print_r($this->logger, true));
    }

    /**
     * The Set Episode Order in Plex dialog asks whether a kept read still holds with one request for
     * a whole page of shows, and the fingerprint it compares is the one the read kept. A show Plex no
     * longer holds has none, and a refresh changes the fingerprint.
     */
    public function testTheFingerprintsOfManyShowsTakeOneRequestAndMatchTheirRead(): void
    {
        $read = $this->service()->shows($this->connection(), 'http://plex:32400', ['6546'])->getValue();
        $this->requests = [];

        $fingerprints = $this->service()->fingerprints($this->connection(), 'http://plex:32400', ['6546', '7001', '9999'])->getValue();

        self::assertCount(1, $this->requests, 'One request answers every show.');
        self::assertStringContainsString('/library/metadata/6546,7001,9999?includeGuids=1&includePreferences=1', implode("
", $this->requests));
        self::assertSame(['6546' => $read[0]->fingerprint, '7001' => $read[1]->fingerprint], $fingerprints);
        self::assertNotSame($read[0]->fingerprint, $read[1]->fingerprint);
        $this->updatedAt++;
        self::assertNotSame($read[0]->fingerprint, $this->service()->fingerprints($this->connection(), 'http://plex:32400', ['6546', '7001', '9999'])->getValue()['6546'], 'A refresh changes it.');
    }

    public function testTheEpisodesOfAShowAreReadWithTheirFilesAndIds(): void
    {
        $episodes = $this->service()->episodes($this->connection(), 'http://plex:32400', $this->show())->getValue();

        self::assertEquals([
            new ServerEpisode('77', 1, 2, 'plex://episode/a', 'One', '2001-08-10', ['tvdb' => ['1']], ['/data/a.mkv']),
            new ServerEpisode('78', 1, 3, 'local://5', 'Episode 3', null, [], ['/data/b.mkv']),
        ], $episodes);
        self::assertFalse($episodes[1]->matched());
    }

    private function service(): PlexShowOrders
    {
        $http = self::createStub(HttpClient::class);
        $http->method('request')->willReturnCallback(function (string $method, string $url): array {
            $this->requests[] = $method . ' ' . $url;

            return self::response('');
        });
        $get = function (string $url, array $headers = []): array {
            $this->requests[] = 'GET ' . $url;
            foreach (str_contains($url, 'metadata.provider.plex.tv') ? $headers : [] as $header) {
                if (is_string($header) && str_starts_with($header, 'X-Plex-Token: ')) {
                    $this->tokens[] = substr($header, strlen('X-Plex-Token: '));
                }
            }

            return $this->answer($url);
        };
        $http->method('get')->willReturnCallback($get);
        $http->method('getEach')->willReturnCallback(
            function (array $requests, array $options = [], int $window = 0) use ($get): array {
                $this->windows[] = $window;
                $answers = [];
                foreach ($requests as $key => $request) {
                    $request = Cast::toStringKeyedArray($request);
                    $answers[$key] = $get(Cast::toString($request['url'] ?? ''), Cast::toStringList($request['headers'] ?? []));
                }

                return $answers;
            },
        );

        return new PlexShowOrders(new PlexApiClient($this->logger, $http), new PlexMetadataClient($http));
    }

    /** @return array{ok: bool, status: int, body: string, error: string|null} */
    private function answer(string $url): array
    {
        if (str_contains($url, 'metadata.provider.plex.tv')) {
            $refused = array_find_key($this->metadataStatusOf, static fn(int $status, string $key): bool => str_contains($url, '/' . $key . '/'));

            return match (true) {
                $refused !== null          => self::response('', $this->metadataStatusOf[$refused]),
                $this->metadataStatus === 200 => self::container($this->metadata($url)),
                default                    => self::response('', $this->metadataStatus),
            };
        }
        $show = fn(string $key, int $library, string $name, string $orders): array => [
            'ratingKey' => $key, 'type' => 'show', 'guid' => self::GUID, 'title' => 'Samurai Jack', 'year' => 2001, 'librarySectionID' => $library, 'librarySectionTitle' => $name,
            'updatedAt' => $this->updatedAt, 'leafCount' => 62, 'showOrdering' => 'stale',
            'Preferences' => ['Setting' => [['id' => 'flattenSeasons', 'value' => '-1'], ['id' => 'showOrdering', 'value' => 'tmdbGroup-62e3', 'enumValues' => $orders]]],
        ];

        return match (true) {
            str_ends_with($url, '/identity')          => self::container(['machineIdentifier' => 'machine-1']),
            str_ends_with($url, '/activities')        => $this->activities(),
            str_contains($url, '/prefs')              => self::container(['Setting' => [['id' => 'showOrdering', 'value' => $this->libraryOrder]]]),
            str_contains($url, '/library/all?')       => self::container(['Metadata' => [['ratingKey' => '6546'], ['ratingKey' => '7001']]]),
            str_contains($url, '/metadata/6546,7001,9999?') => self::container(['Metadata' => [$show('6546', 1, 'Anime', $this->orders), $show('7001', 2, 'Anime 4K', $this->orders)]]),
            str_contains($url, '/metadata/6546?')     => self::container(['Metadata' => [$show('6546', 1, 'Anime', $this->orders)]]),
            str_contains($url, '/metadata/7001?')     => self::container(['Metadata' => [$show('7001', 2, 'Anime 4K', $this->orders)]]),
            default                                   => self::container(['totalSize' => 2, 'Metadata' => [
                ['ratingKey' => '77', 'type' => 'episode', 'guid' => 'plex://episode/a', 'title' => 'One', 'parentIndex' => 1, 'index' => 2, 'originallyAvailableAt' => '2001-08-10', 'Guid' => [['id' => 'tvdb://1']], 'Media' => [['Part' => [['file' => '/data/a.mkv']]]]],
                ['ratingKey' => '78', 'type' => 'episode', 'guid' => 'local://5', 'title' => 'Episode 3', 'parentIndex' => 1, 'index' => 3, 'Media' => [['Part' => [['file' => '/data/b.mkv']]]]],
            ]]),
        };
    }

    /** @return array{ok: bool, status: int, body: string, error: string|null} */
    private function activities(): array
    {
        $listed = $this->activitiesAtEachAsk === [] ? $this->activities : array_shift($this->activitiesAtEachAsk);

        return self::container(['size' => count($listed), 'Activity' => $listed]);
    }

    /** @return array<string, mixed> */
    private function metadata(string $url): array
    {
        if (preg_match('#/metadata/season(\d+)/#', $url, $season) !== 1) {
            return $this->episodesOfSeason === 0 ? ['size' => 0] : ['totalSize' => $this->seasons, 'Metadata' => array_map(static fn(int $index): array => ['ratingKey' => 'season' . $index, 'index' => $index], range(1, $this->seasons))];
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $start = (int) ($query['X-Plex-Container-Start'] ?? 0);
        $rows = [];
        for ($number = $start + 1; $number <= min($this->episodesOfSeason, $start + 100); $number++) {
            $key = (int) $season[1] === 1 ? $number : $season[1] . '-' . $number;
            $rows[] = ['ratingKey' => 'e' . $key, 'guid' => 'plex://episode/' . $key, 'title' => 'Episode ' . $number, 'parentIndex' => (int) $season[1], 'index' => $number, 'originallyAvailableAt' => '2001-08-10', 'Guid' => [['id' => 'tvdb://' . (9000 + $number)]]];
        }

        return ['totalSize' => $this->episodesOfSeason, 'Metadata' => $rows];
    }

    /**
     * @param array<string, mixed> $container
     * @return array{ok: bool, status: int, body: string, error: string|null}
     */
    private static function container(array $container): array
    {
        return self::response((string) json_encode(['MediaContainer' => $container]));
    }

    /** @return array{ok: bool, status: int, body: string, error: string|null} */
    private static function response(string $body, int $status = 200): array
    {
        return ['ok' => $status < 300, 'status' => $status, 'body' => $body, 'error' => null];
    }

    /** Has the settler wait for one episode of Samurai Jack to move to the GUID the read shows, and gives how many differ. */
    private function settle(): int
    {
        $planned = new PlannedEpisode(new ServerEpisode('77', 1, 2, 'plex://episode/before', 'One'), null, new ServerEpisode('77', 1, 2, 'plex://episode/a', 'One'), []);
        $clock = new SettableMonotonicClock();
        $settler = new OrderSettler(new ResultHandler($this->logger), function (int $milliseconds) use ($clock): void {
            $this->slept[] = $milliseconds;
            $clock->advance($milliseconds / 1000);
        }, $clock);
        $wait = $settler->wait(new OrderServer($this->service(), $this->connection(), 'http://plex:32400'), $this->show(), [$planned]);
        self::assertTrue($wait->isSuccess());

        return Cast::toInt($wait->getValue());
    }

    /** @return list<string> every line logged */
    private function logged(): array
    {
        return array_map(static fn(array $entry): string => is_array($entry['message']) ? implode(' ', $entry['message']) : $entry['message'], $this->logger->entries);
    }

    private function episodeReads(): int
    {
        return count(array_filter($this->requests, static fn(string $request): bool => str_contains($request, '/allLeaves')));
    }

    private function show(): ServerShow
    {
        return new ServerShow('6546', self::GUID, 'Samurai Jack', 2001, '1', 'Anime', '', [new ShowOrder('tvdbAiring', 'TheTVDB (Aired)')], 'tmdbAiring', null, 62);
    }

    private function connection(): Connection
    {
        return new Connection('plex-1', 'Plex', 'plex', true, 'plex', 32400, false, '', 'owner-token', '');
    }
}
