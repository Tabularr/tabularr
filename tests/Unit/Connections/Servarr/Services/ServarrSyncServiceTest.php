<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Clients\LidarrAlbumClient;
use App\Connections\Servarr\Clients\LidarrTrackClient;
use App\Connections\Servarr\Clients\LidarrTrackFileClient;
use App\Connections\Servarr\Clients\ServarrBulkClient;
use App\Connections\Servarr\Clients\ServarrCustomFormatClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrLookupClient;
use App\Connections\Servarr\Clients\ServarrQualityProfileClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Clients\SonarrEpisodeClient;
use App\Connections\Servarr\Models\ServarrApiFile;
use App\Connections\Servarr\Models\ServarrCatalog;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Repositories\MediaManagerArtistFolderRepository;
use App\Connections\Servarr\Resolution\LidarrArtistResolver;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrRootFolderRecorder;
use App\Connections\Servarr\Services\ServarrSyncService;
use App\Connections\Servarr\Sync\LidarrSyncAdapter;
use App\Connections\Servarr\Sync\ServarrItemMapper;
use App\Connections\Servarr\Sync\ServarrSyncWrites;
use App\Connections\Servarr\Updates\ServarrOwedPathSender;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Merge\MetadataMergeService;
use App\Library\Models\ArtworkFlags;
use App\Library\Scanner\ScanFence;
use App\Library\TitleNames\TitleName;
use App\MediaManager\MediaManagerSyncStats;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleAbsenceRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\UnbrokenTimes;
use Tests\Support\Connections\ServarrSyncGraph;

final class ServarrSyncServiceTest extends TestCase
{
    /** The owed reads a test hands the service, a stub when null. */
    private ?\App\MediaManager\MediaManagerOwedReads $owedReads = null;

    public function testRefusedTitleStampWithdrawalDoesNotClaimSuccess(): void
    {
        $this->assertRefusedStampWithdrawal(false);
    }

    public function testRefusedSharedStampWithdrawalDoesNotClaimSuccess(): void
    {
        $this->assertRefusedStampWithdrawal(true);
    }

    /** Checks that a refused withdrawal logs failure without claiming stamps are cleared. */
    private function assertRefusedStampWithdrawal(bool $shared): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');
        $logger->expects(self::once())->method('error')->with(
            'Freshness stamp withdrawal failed for connection 1. The stamps remain unchanged.',
            'ServarrSyncService',
        );
        $titleRepository = $this->createMock(MediaManagerTitleRepository::class);
        $titleRepository->method('release')->willReturn(Result::successWithBool(false));
        $titleRepository->method('heldTitleIds')->willReturn(Result::successWithArray([]));
        $titleRepository->expects(self::never())->method('markTitleSyncIncomplete');
        $transaction = $this->createMock(MediaWriteTransaction::class);
        $transaction->expects(self::once())->method('run')->willReturn(null);
        $failures = new ServarrFetchFailureTracker();
        $failures->recordFailure();
        $service = $this->serviceWith(
            $logger,
            self::createStub(ServarrContextProcessor::class),
            self::emptyBulkClient(),
            self::createStub(ServarrTagClient::class),
            self::createStub(LidarrAlbumClient::class),
            self::createStub(LidarrTrackClient::class),
            self::createStub(LidarrTrackFileClient::class),
            self::createStub(ServarrFilesClient::class),
            self::createStub(MediaManagerSatelliteRepository::class),
            $titleRepository,
            self::createStub(MetadataMergeService::class),
            $transaction,
            failures: $failures,
        );
        $method = $shared ? 'withdrawStampsIfFetchFailed' : 'withdrawStampIfFetchFailed';
        (new \ReflectionMethod(ServarrSyncWrites::class, $method))->invoke(ServarrSyncGraph::partOf($service, ServarrSyncWrites::class), $shared ? [1, 2] : 1, 1, 0, '/title');
    }

    public function testProgressDiscountsTitlesOutsideAnEnabledServarrConnection(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $contextProcessor = $this->createMock(ServarrContextProcessor::class);
        $contextProcessor->expects(self::exactly(2))->method('create')->willReturn(null);

        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findAllTitles')->willReturn([
            ['id' => 1, 'title_path' => '/unconnected/One'],
            ['id' => 2, 'title_path' => '/unconnected/Two'],
        ]);

        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $service = $this->serviceWith(
            $logger,
            $contextProcessor,
            self::emptyBulkClient(),
            self::createStub(ServarrTagClient::class),
            self::createStub(LidarrAlbumClient::class),
            self::createStub(LidarrTrackClient::class),
            self::createStub(LidarrTrackFileClient::class),
            self::createStub(ServarrFilesClient::class),
            $mediaRepository,
            self::createStub(MediaManagerTitleRepository::class),
            self::createStub(MetadataMergeService::class),
            $transaction,
        );

        $advances = [];
        $progress = self::createStub(WorkProgressListener::class);
        $progress->method('advance')->willReturnCallback(
            static function (int $done, int $total, string $detail = '') use (&$advances): void {
                $advances[] = [$done, $total, $detail];
            },
        );

        $stats = $service->syncForce(progress: $progress);

        self::assertSame([[0, 0, '']], $advances);
        self::assertSame(0, $stats->getSkipped(), 'unconnected titles are outside the operation, not skipped work');
    }

    /**
     * Inside a scan, a media manager the connection monitor holds unavailable is asked nothing,
     * its titles keep what they hold, and the scan's watch names it with since when and why.
     */
    public function testAScanAsksAMediaManagerTheMonitorHoldsNothingAndNamesIt(): void
    {
        $meta = \App\Connections\Servarr\Models\ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        $contextProcessor = self::createStub(ServarrContextProcessor::class);
        $contextProcessor->method('create')->willReturnCallback(static fn(string $path): ServarrContext => new ServarrContext($meta, $path, 'http://192.168.1.201:7878', 'key', 1, 'Lab Radarr', [], \App\Connections\Registry\ScanRequests::Off, 'radarr_lab'));

        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findAllTitles')->willReturn([
            ['id' => 1, 'title_path' => '/media/Movies/One (2001)'],
            ['id' => 2, 'title_path' => '/media/Movies/Two (2002)'],
        ]);
        $bulkClient = $this->createMock(ServarrBulkClient::class);
        $bulkClient->expects(self::never())->method('getAllItemsByPath');

        $radarr = new \App\Connections\Registry\Connection('radarr_lab', 'Lab Radarr', 'radarr', true, '192.168.1.201', 7878, false, '', 'k', '');
        $registry = self::createStub(\App\Connections\Registry\ConnectionRegistry::class);
        $registry->method('getConnection')->willReturn($radarr);
        $outage = new \App\Connections\Registry\ConnectionOutage('2026-12-10 16:46:39', 'Lab Radarr did not answer at 192.168.1.201:7878; nothing is accepting connections there.');
        $watch = new \App\Connections\Registry\ConnectionRunWatch(
            \Tests\Support\Connections\ConnectionReaches::with(self::createStub(\App\Connections\Registry\ConnectionHealthLedger::class), self::createStub(\App\Config\Config::class), ['radarr_lab' => $outage]),
            $registry,
        );
        $watch->begin();

        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $logger = self::createStub(LoggerInterface::class);
        $stats = $this->serviceWith(
            $logger,
            $contextProcessor,
            $bulkClient,
            self::createStub(ServarrTagClient::class),
            self::createStub(LidarrAlbumClient::class),
            self::createStub(LidarrTrackClient::class),
            self::createStub(LidarrTrackFileClient::class),
            self::createStub(ServarrFilesClient::class),
            $mediaRepository,
            self::createStub(MediaManagerTitleRepository::class),
            self::createStub(MetadataMergeService::class),
            $transaction,
            runWatch: $watch,
        )->syncForce();

        self::assertSame(2, $stats->getSkipped());
        self::assertSame(0, $stats->getFailed());
        self::assertFalse($stats->settledEveryTitle(), 'Nobody asked about the two titles, so their library is not settled.');
        self::assertSame(
            UnbrokenTimes::in('Lab Radarr was left out, so nothing was read from it, because it has been unavailable since 2026-12-10 16:46:39. Lab Radarr did not answer at 192.168.1.201:7878; nothing is accepting connections there.'),
            $watch->sentences('nothing was read from it', 'nothing was read from them'),
        );
    }

    public function testARunThatDiscountsEveryTitleSaysSoAtWarning(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('warning')
            ->with(
                'No Servarr data was read: all 2 title(s) in scope sit under a library path that is not '
                . 'assigned to a Sonarr, Radarr, or Lidarr connection that is enabled and holds its API key.',
                'ServarrSyncService',
            );
        $contextProcessor = self::createStub(ServarrContextProcessor::class);
        $contextProcessor->method('create')->willReturn(null);

        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findAllTitles')->willReturn([
            ['id' => 1, 'title_path' => '/unconnected/One'],
            ['id' => 2, 'title_path' => '/unconnected/Two'],
        ]);

        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $service = $this->serviceWith(
            $logger,
            $contextProcessor,
            self::emptyBulkClient(),
            self::createStub(ServarrTagClient::class),
            self::createStub(LidarrAlbumClient::class),
            self::createStub(LidarrTrackClient::class),
            self::createStub(LidarrTrackFileClient::class),
            self::createStub(ServarrFilesClient::class),
            $mediaRepository,
            self::createStub(MediaManagerTitleRepository::class),
            self::createStub(MetadataMergeService::class),
            $transaction,
        );

        $stats = $service->syncForce();

        self::assertSame(0, $stats->getFailed(), 'nothing failed, so the run is still a success');
        self::assertSame(0, $stats->getUpdated());
    }

    public function testMovieMapperDistinguishesKnownArtworkFromUnknown(): void
    {
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, '/movies', 'http://radarr.test', 'key', 1, 'Radarr');
        $mappedData = [
            'connection_id' => 1,
            'remote_id' => 7,
            'tags' => [],
            'title' => 'Example',
            'release_date' => null,
            'release_year' => null,
            'original_language' => '',
            'status' => null,
            'duration' => null,
            'tvdb_id' => null,
            'tmdb_id' => null,
            'imdb_id' => null,
            'tvmaze_id' => null,
            'slug' => null,
            'certification' => null,
            'genres' => [],
        ];

        $service = self::withoutConstructor(ServarrItemMapper::class);
        $method = new \ReflectionMethod(ServarrItemMapper::class, 'mapApiItemToServarrTitleData');

        $withArtwork = $method->invoke($service, $context, [
            'images' => [['coverType' => 'poster'], ['coverType' => 'fanart']],
        ], $mappedData);
        $partialClaim = $method->invoke($service, $context, [
            'images' => [['coverType' => 'poster']],
        ], $mappedData);
        $emptyList = $method->invoke($service, $context, ['images' => []], $mappedData);
        $unknown = $method->invoke($service, $context, [], $mappedData);

        self::assertIsArray($withArtwork);
        self::assertIsArray($partialClaim);
        self::assertIsArray($emptyList);
        self::assertIsArray($unknown);
        self::assertSame(ArtworkFlags::POSTER | ArtworkFlags::FANART, $withArtwork['artwork_flags']);
        self::assertSame(ArtworkFlags::POSTER, $partialClaim['artwork_flags']);
        // An empty images array is "no image metadata", NOT "no image": the live audit
        // found such titles still served a poster and a fanart from the MediaCover cache.
        self::assertNull($emptyList['artwork_flags']);
        self::assertNull($unknown['artwork_flags']);
    }

    /**
     * `rating_community` was NULL for every Radarr movie. 35,000 rows, and a column the
     * media table and the detail panel both surface as "Community". Sonarr answers one
     * flat `ratings.value`; Radarr has no such key, so the mapper hardcoded null for it.
     * Radarr's community score is `ratings.trakt` (present on 94.2% of a production catalog,
     * verified live) and it is the only rating key Radarr returns that no other column
     * consumes. Both shapes are pinned here, along with the per-provider columns, so a
     * future edit cannot quietly re-empty one of them.
     *
     * (`qualityProfileId` is deliberately absent from every item: the mapper only reaches
     * for the quality-profile client when it is > 0, and this reflection-built service has
     * no injected client. The same reason the artwork test above omits it.)
     */
    public function testRadarrCommunityRatingComesFromTraktAndSonarrFromItsFlatValue(): void
    {
        $method = new \ReflectionMethod(ServarrItemMapper::class, 'mapApiItemToServarrTitleData');
        $service = self::withoutConstructor(ServarrItemMapper::class);
        $mappedData = [
            'connection_id' => 1, 'remote_id' => 7, 'tags' => [],
            'title' => 'Example', 'release_date' => null, 'release_year' => null,
            'original_language' => '', 'status' => null, 'duration' => null,
            'tvdb_id' => null, 'tmdb_id' => null, 'imdb_id' => null,
            'tvmaze_id' => null,
            'slug' => null, 'certification' => null, 'genres' => [],
        ];

        $radarrMeta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($radarrMeta);
        $radarr = new ServarrContext($radarrMeta, '/movies', 'http://radarr.test', 'key', 1, 'Radarr');

        // Rating block copied verbatim from a live Radarr v3 /movie response.
        $movie = $method->invoke($service, $radarr, [
            'ratings' => [
                'imdb'           => ['votes' => 623545, 'value' => 7.6, 'type' => 'user'],
                'tmdb'           => ['votes' => 11151, 'value' => 7.304, 'type' => 'user'],
                'metacritic'     => ['votes' => 0, 'value' => 76, 'type' => 'user'],
                'rottenTomatoes' => ['votes' => 0, 'value' => 86, 'type' => 'user'],
                'trakt'          => ['votes' => 12408, 'value' => 7.52603, 'type' => 'user'],
            ],
        ], $mappedData);

        self::assertIsArray($movie);
        self::assertSame(7.52603, $movie['rating_community'], 'Radarr community = ratings.trakt.value');
        // The provider columns must be untouched by that change.
        self::assertSame(7.6, $movie['rating_imdb']);
        self::assertSame(7.304, $movie['rating_tmdb']);
        self::assertSame(76, $movie['rating_metacritic']);
        self::assertSame(86, $movie['rating_rt_critic'], 'Radarr sends Rotten Tomatoes as a percent.');

        // A movie Radarr has no trakt score for stays NULL rather than borrowing another.
        $noTrakt = $method->invoke($service, $radarr, [
            'ratings' => ['imdb' => ['value' => 7.6]],
        ], $mappedData);
        self::assertIsArray($noTrakt);
        self::assertNull($noTrakt['rating_community']);

        $sonarrMeta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($sonarrMeta);
        $sonarr = new ServarrContext($sonarrMeta, '/tv', 'http://sonarr.test', 'key', 2, 'Sonarr');

        // Sonarr's own shape is flat, and must NOT start reading trakt.
        $series = $method->invoke($service, $sonarr, [
            'ratings' => ['votes' => 124819, 'value' => 8.0],
        ], $mappedData);
        self::assertIsArray($series);
        self::assertSame(8.0, $series['rating_community']);
        self::assertNull($series['rating_imdb'], 'Sonarr genuinely exposes no per-provider ratings.');
    }

    /**
     * Radarr's `ratings.rottenTomatoes.value` is a whole percent, 97 for Zulu on a live
     * Radarr, and the column stores it unscaled, the unit every reader appends "%" to.
     */
    #[DataProvider('rottenTomatoesPercents')]
    public function testRadarrRottenTomatoesPercentIsStoredUnscaled(mixed $value, ?int $expected): void
    {
        $method = new \ReflectionMethod(ServarrItemMapper::class, 'mapApiItemToServarrTitleData');
        $service = self::withoutConstructor(ServarrItemMapper::class);
        $radarrMeta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($radarrMeta);
        $radarr = new ServarrContext($radarrMeta, '/movies', 'http://radarr.test', 'key', 1, 'Radarr');
        $ratings = $value === null ? [] : ['rottenTomatoes' => ['votes' => 0, 'value' => $value, 'type' => 'user']];

        $movie = $method->invoke($service, $radarr, ['ratings' => $ratings], [
            'connection_id' => 1, 'remote_id' => 7, 'tags' => [],
            'title' => 'Zulu', 'release_date' => null, 'release_year' => 1964,
            'original_language' => '', 'status' => null, 'duration' => null,
            'tvdb_id' => null, 'tmdb_id' => null, 'imdb_id' => null, 'tvmaze_id' => null,
            'slug' => null, 'certification' => null, 'genres' => [],
        ]);

        self::assertIsArray($movie);
        self::assertSame($expected, $movie['rating_rt_critic']);
    }

    /** @return array<string, array{mixed, int|null}> */
    public static function rottenTomatoesPercents(): array
    {
        return [
            'Zulu' => [97, 97],
            'zero is a score' => [0, 0],
            'a low score is not scaled' => [5, 5],
            'the top of the scale' => [100, 100],
            'a fractional value rounds' => [86.6, 87],
            'no score' => [null, null],
        ];
    }

    /**
     * The title variants that back the detail panel's Servarr "Identity" block. Radarr
     * answers all three, a Sonarr 4 series has no `originalTitle` at all, and its
     * `alternateTitles` repeat a title once per scene mapping.
     */
    public function testTitleVariantsAreMappedForBothTypesAndDedupedAgainstTheMainTitle(): void
    {
        $method = new \ReflectionMethod(ServarrItemMapper::class, 'mapApiItemToServarrTitleData');
        $service = self::withoutConstructor(ServarrItemMapper::class);
        $mappedData = [
            'connection_id' => 1, 'remote_id' => 7, 'tags' => [],
            'title' => 'Adventure Time', 'release_date' => null, 'release_year' => null,
            'original_language' => '', 'status' => null, 'duration' => null,
            'tvdb_id' => null, 'tmdb_id' => null, 'imdb_id' => null,
            'tvmaze_id' => null,
            'slug' => null, 'certification' => null, 'genres' => [],
        ];

        $radarrMeta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($radarrMeta);
        $radarr = new ServarrContext($radarrMeta, '/movies', 'http://radarr.test', 'key', 1, 'Radarr');

        $movie = $method->invoke($service, $radarr, [
            'sortTitle'       => 'adventure time',
            'originalTitle'   => 'Hora de Aventura',
            'alternateTitles' => [
                ['sourceType' => 'tmdb', 'title' => 'Hora de aventuras', 'id' => 3],
                // Equal to the item's own title. Repeating it says nothing.
                ['sourceType' => 'tmdb', 'title' => 'Adventure Time', 'id' => 4],
            ],
        ], $mappedData);

        self::assertIsArray($movie);
        self::assertSame('adventure time', $movie['title_sort']);
        self::assertSame('Hora de Aventura', $movie['original_title']);
        self::assertNull($movie['collection'], 'A movie in none.');
        foreach ([[['title' => 'The Films', 'tmdbId' => 8], 'The Films'], [['The Films'], 'The Films'], [['tmdbId' => 8], null], [[], null]] as [$collection, $name]) {
            $in = $method->invoke($service, $radarr, ['collection' => $collection], $mappedData);
            self::assertIsArray($in);
            self::assertSame($name, $in['collection']);
        }
        self::assertSame(['original||Hora de Aventura', 'alternate||Hora de aventuras'], self::nameRows($movie['names'] ?? null));

        $sonarrMeta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($sonarrMeta);
        $sonarr = new ServarrContext($sonarrMeta, '/tv', 'http://sonarr.test', 'key', 2, 'Sonarr');

        $series = $method->invoke($service, $sonarr, [
            'sortTitle'       => 'adventure time',
            'alternateTitles' => [
                ['title' => 'Hora de aventuras', 'seasonNumber' => -1],
                ['title' => 'Hora de aventuras', 'seasonNumber' => -1, 'sceneOrigin' => 'tvdb'],
            ],
        ], $mappedData);

        self::assertIsArray($series);
        self::assertSame('adventure time', $series['title_sort']);
        self::assertNull($series['original_title'], 'A series record carries no originalTitle.');
        self::assertSame(['alternate||Hora de aventuras'], self::nameRows($series['names'] ?? null), 'Scene-mapping repeats collapse.');

        // A title with no variants stores an empty list, not a phantom entry.
        $bare = $method->invoke($service, $radarr, [], $mappedData);
        self::assertIsArray($bare);
        self::assertNull($bare['title_sort']);
        self::assertSame([], $bare['names']);
    }

    /**
     * The Haruhi capture from Sonarr 5 after a refresh maps its episode order, metadata
     * language, original title and translations, and the Sonarr 4 capture maps none of them.
     */
    public function testTheSonarr5HaruhiCaptureMapsItsOrderLanguageAndNames(): void
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, '/tv', 'http://sonarr.test', 'key', 2, 'Sonarr');

        [, $v5] = $this->mapBothWays($context, ['qualityProfileId' => 0] + self::capture('sonarr5-series-haruhi.json'));
        [, $v4] = $this->mapBothWays($context, ['qualityProfileId' => 0] + self::capture('sonarr4-series-haruhi.json'));

        self::assertSame(['official', 'Aired Order', 'English', '涼宮ハルヒの憂鬱'], [$v5['episode_order'] ?? null, $v5['episode_order_name'] ?? null, $v5['metadata_language'] ?? null, $v5['original_title'] ?? null]);
        self::assertSame(['original||涼宮ハルヒの憂鬱', 'translation|German|Die Melancholie der Haruhi Suzumiya'], array_slice(self::nameRows($v5['names'] ?? null), 0, 2));
        self::assertCount(10, self::nameRows($v5['names'] ?? null));
        self::assertSame([null, null, null, null], [$v4['episode_order'] ?? null, $v4['episode_order_name'] ?? null, $v4['metadata_language'] ?? null, $v4['original_title'] ?? null]);
        self::assertSame(['alternate||Suzumiya Haruhi no Yuuutsu', 'alternate||Die Melancholie der Haruhi Suzumiya'], self::nameRows($v4['names'] ?? null));
    }

    /** Each album takes the earliest of its own track files' dates, and a malformed or missing date counts for nothing. */
    public function testAnAlbumIsAddedWhenItsFirstTrackFileArrived(): void
    {
        $earliest = (new \ReflectionMethod(LidarrSyncAdapter::class, 'earliestTrackFileAddedByAlbum'))->invoke(null, [
            1 => ['albumId' => 10, 'dateAdded' => '2026-05-27T08:00:00Z'],
            2 => ['albumId' => 10, 'dateAdded' => '2026-05-26T10:00:00Z'],
            3 => ['albumId' => 10, 'dateAdded' => 'not a date'],
            4 => ['albumId' => 20, 'dateAdded' => '2020-02-02T00:00:00Z'],
            5 => ['albumId' => 30],
            6 => ['albumId' => 0, 'dateAdded' => '2001-01-01T00:00:00Z'],
            7 => 'not a track file',
        ]);

        self::assertSame([10 => '2026-05-26 10:00:00', 20 => '2020-02-02 00:00:00'], $earliest);
    }

    public function testLidarrMapperCombinesAlbumCoverAndArtistFanartClaims(): void
    {
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, '/music', 'http://lidarr.test', 'key', 1, 'Lidarr');
        $service = self::withoutConstructor(LidarrSyncAdapter::class);
        $method = new \ReflectionMethod(LidarrSyncAdapter::class, 'mapLidarrAlbumToTitleData');

        $mapped = $method->invoke(
            $service,
            $context,
            ['images' => [['coverType' => 'fanart']]],
            ['images' => [['coverType' => 'cover']]],
            null,
        );

        self::assertIsArray($mapped);
        self::assertSame(
            ArtworkFlags::POSTER | ArtworkFlags::ARTIST_FANART,
            $mapped['artwork_flags'],
        );
    }

    /**
     * Lidarr sends `0001-01-01T00:00:00Z` for an album with no release date, which stored as a
     * date gave the album the year 1 and sorted it before every other album.
     */
    public function testLidarrsPlaceholderForNoReleaseDateStoresNoDateAndNoYear(): void
    {
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, '/music', 'http://lidarr.test', 'key', 1, 'Lidarr');
        $service = self::withoutConstructor(LidarrSyncAdapter::class);
        $method = new \ReflectionMethod(LidarrSyncAdapter::class, 'mapLidarrAlbumToTitleData');

        $placeholder = $method->invoke($service, $context, [], ['releaseDate' => '0001-01-01T00:00:00Z'], null);
        $dated = $method->invoke($service, $context, [], ['releaseDate' => '1972-10-01T00:00:00Z'], null);

        self::assertIsArray($placeholder);
        self::assertIsArray($dated);
        self::assertSame([null, null], [$placeholder['release_date'], $placeholder['year']]);
        self::assertSame(['1972-10-01 00:00:00', 1972], [$dated['release_date'], $dated['year']]);
    }

    /**
     * The satellite title row is written (and stamped fresh) BEFORE the title's files are
     * fetched. When that fetch fails, the title's mediamanager_files rows are missing while the
     * row claims to be current, and quick sync, which selects on the stamp, would never
     * come back. The stamp must therefore be withdrawn.
     */
    public function testAFailedComponentFetchWithdrawsTheTitlesFreshnessStamp(): void
    {
        $path = '/library/Movies/Example (2026) {tmdb-123}';
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, $path, 'http://radarr.test', 'api-key', 1, 'Radarr');

        $apiItem = [
            'id' => 7, 'title' => 'Example', 'releaseDate' => '2026-01-01', 'year' => 2026,
            'originalLanguage' => ['name' => 'English'], 'status' => 'released', 'runtime' => 90,
            'tmdbId' => 123, 'imdbId' => 'tt123', 'titleSlug' => 'example-123', 'tags' => [], 'genres' => [],
        ];
        $titleRow = ['id' => 42, 'title_path' => $path, 'connection_id' => null, 'remote_id' => null,
            'tags' => null, 'title' => null, 'release_date' => null, 'release_year' => null,
            'original_language' => null, 'status' => null, 'duration' => null, 'tvdb_id' => null,
            'tmdb_id' => null, 'imdb_id' => null, 'slug' => null, 'certification' => null,
            'genres' => null, 'remote_updated_at' => null];

        $logger = self::createStub(LoggerInterface::class);
        $contextProcessor = $this->createMock(ServarrContextProcessor::class);
        $contextProcessor->expects(self::atLeastOnce())->method('create')->with($path)->willReturn($context);

        $bulkClient = self::createStub(ServarrBulkClient::class);
        $bulkClient->method('getAllItemsByPath')->willReturn(ServarrCatalog::fromItems([PathNormalizer::normalize($path) => $apiItem]));

        $tagClient = self::createStub(ServarrTagClient::class);
        $tagClient->method('getAllTags')->willReturn([]);

        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findAllTitles')->willReturn([$titleRow]);

        $titleRepository = $this->createMock(MediaManagerTitleRepository::class);

        $titleRepository->method('release')->willReturn(Result::successWithBool(false));
        $titleRepository->method('heldTitleIds')->willReturn(Result::successWithArray([]));
        $titleRepository->method('holdsTitle')->willReturn(Result::successWithBool(false));
        $titleRepository->method('upsertTitle')->willReturn(Result::success('written', LogLevel::Debug)->withCategory('test'));
        // The whole point: the stamp is withdrawn for exactly this title + connection.
        $titleRepository->expects(self::once())
            ->method('markTitleSyncIncomplete')
            ->with(42, 1)
            ->willReturn(Result::successWithInt(1));

        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $op): mixed => $op());

        $mergeService = self::createStub(MetadataMergeService::class);
        $mergeService->method('mergeTitles')->willReturn(Result::successWithInt(0, 'merged', LogLevel::Debug)->withCategory('test'));

        // The file fetch fails: the client returns [] (as they all do) but records the
        // failure on the shared tracker, which is what makes the two cases separable.
        $fetchFailures = new ServarrFetchFailureTracker();
        $filesClient = self::createStub(ServarrFilesClient::class);
        $filesClient->method('getFiles')->willReturnCallback(
            static function () use ($fetchFailures): array {
                $fetchFailures->recordFailure();
                return [];
            },
        );

        $service = ServarrSyncGraph::service(
            $logger,
            $contextProcessor,
            $bulkClient,
            self::createStub(ServarrItemClient::class),
            self::createStub(ServarrLookupClient::class),
            $tagClient,
            self::createStub(SonarrEpisodeClient::class),
            self::createStub(LidarrAlbumClient::class),
            self::createStub(LidarrTrackClient::class),
            self::createStub(LidarrTrackFileClient::class),
            $filesClient,
            $mediaRepository,
            $titleRepository,
            $this->probeRepositoryMock(),
            self::createStub(ServarrQualityProfileClient::class),
            $mergeService,
            $transaction,
            new ResultHandler($logger),
            $fetchFailures,
            self::createStub(LidarrArtistResolver::class),
            self::createStub(ScanExclusionPolicyFactory::class),
            $this->idleCustomFormatClient(),
            self::createStub(ServarrRootFolderRecorder::class),
            self::createStub(ServarrOwedPathSender::class),
            $this->owedReads ?? self::createStub(\App\MediaManager\MediaManagerOwedReads::class),
            self::createConfiguredStub(\App\Library\Identity\AbsoluteEpisodeLinks::class, ['linkTitle' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\MediaManager\SonarrFilePlacer::class, ['place' => \App\Core\Models\Result::successWithArray(['files' => [], 'entries' => []]), 'withAnotherFilesRecord' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\Connections\Servarr\Services\ServarrHistoryLookup::class, ['recentImports' => \App\Connections\Servarr\Models\ServarrHistoryImports::none()]),
            self::createStub(\App\Connections\Servarr\Resolution\ServarrTitlesElsewhere::class),
        );

        $service->syncForce(preferBulkPathLookup: true);
    }

    /** The mirror case: a clean run must NOT withdraw the stamp it just wrote. */
    public function testACleanRunKeepsItsFreshnessStamp(): void
    {
        $path = '/library/Movies/Example (2026) {tmdb-123}';
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, $path, 'http://radarr.test', 'api-key', 1, 'Radarr');

        $apiItem = [
            'id' => 7, 'title' => 'Example', 'releaseDate' => '2026-01-01', 'year' => 2026,
            'originalLanguage' => ['name' => 'English'], 'status' => 'released', 'runtime' => 90,
            'tmdbId' => 123, 'imdbId' => 'tt123', 'titleSlug' => 'example-123', 'tags' => [], 'genres' => [],
        ];
        $titleRow = ['id' => 42, 'title_path' => $path, 'connection_id' => null, 'remote_id' => null,
            'tags' => null, 'title' => null, 'release_date' => null, 'release_year' => null,
            'original_language' => null, 'status' => null, 'duration' => null, 'tvdb_id' => null,
            'tmdb_id' => null, 'imdb_id' => null, 'slug' => null, 'certification' => null,
            'genres' => null, 'remote_updated_at' => null];

        $logger = self::createStub(LoggerInterface::class);
        $contextProcessor = $this->createMock(ServarrContextProcessor::class);
        $contextProcessor->expects(self::atLeastOnce())->method('create')->with($path)->willReturn($context);

        $bulkClient = self::createStub(ServarrBulkClient::class);
        $bulkClient->method('getAllItemsByPath')->willReturn(ServarrCatalog::fromItems([PathNormalizer::normalize($path) => $apiItem]));

        $tagClient = self::createStub(ServarrTagClient::class);
        $tagClient->method('getAllTags')->willReturn([]);

        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findAllTitles')->willReturn([$titleRow]);

        $titleRepository = $this->createMock(MediaManagerTitleRepository::class);

        $titleRepository->method('release')->willReturn(Result::successWithBool(false));
        $titleRepository->method('heldTitleIds')->willReturn(Result::successWithArray([]));
        $titleRepository->method('holdsTitle')->willReturn(Result::successWithBool(false));
        $titleRepository->method('upsertTitle')->willReturn(Result::success('written', LogLevel::Debug)->withCategory('test'));
        $titleRepository->expects(self::never())->method('markTitleSyncIncomplete');

        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $op): mixed => $op());

        $mergeService = self::createStub(MetadataMergeService::class);
        $mergeService->method('mergeTitles')->willReturn(Result::successWithInt(0, 'merged', LogLevel::Debug)->withCategory('test'));

        // An empty file list with NO recorded failure is a legitimate answer, not a gap.
        $filesClient = self::createStub(ServarrFilesClient::class);
        $filesClient->method('getFiles')->willReturn([]);

        $service = ServarrSyncGraph::service(
            $logger,
            $contextProcessor,
            $bulkClient,
            self::createStub(ServarrItemClient::class),
            self::createStub(ServarrLookupClient::class),
            $tagClient,
            self::createStub(SonarrEpisodeClient::class),
            self::createStub(LidarrAlbumClient::class),
            self::createStub(LidarrTrackClient::class),
            self::createStub(LidarrTrackFileClient::class),
            $filesClient,
            $mediaRepository,
            $titleRepository,
            $this->probeRepositoryMock(),
            self::createStub(ServarrQualityProfileClient::class),
            $mergeService,
            $transaction,
            new ResultHandler($logger),
            new ServarrFetchFailureTracker(),
            self::createStub(LidarrArtistResolver::class),
            self::createStub(ScanExclusionPolicyFactory::class),
            $this->idleCustomFormatClient(),
            self::createStub(ServarrRootFolderRecorder::class),
            self::createStub(ServarrOwedPathSender::class),
            $this->owedReads ?? self::createStub(\App\MediaManager\MediaManagerOwedReads::class),
            self::createConfiguredStub(\App\Library\Identity\AbsoluteEpisodeLinks::class, ['linkTitle' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\MediaManager\SonarrFilePlacer::class, ['place' => \App\Core\Models\Result::successWithArray(['files' => [], 'entries' => []]), 'withAnotherFilesRecord' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\Connections\Servarr\Services\ServarrHistoryLookup::class, ['recentImports' => \App\Connections\Servarr\Models\ServarrHistoryImports::none()]),
            self::createStub(\App\Connections\Servarr\Resolution\ServarrTitlesElsewhere::class),
        );

        $service->syncForce(preferBulkPathLookup: true);
    }

    public function testEachConnectionAtOneAddressGetsTheTagCatalog(): void
    {
        // Two connections can reach one app, each for its own library. A tag link of either is
        // held only while its own catalog shows what the app names its tag now, so the sync
        // writes the list to both rather than to the one it reached first.
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        $movies = '/library/Movies/Example (2026) {tmdb-123}';
        $kids = '/library/Kids/Example (2026) {tmdb-124}';
        $contexts = [
            $movies => new ServarrContext($meta, $movies, 'http://radarr.test', 'api-key', 1, 'Radarr Movies'),
            $kids => new ServarrContext($meta, $kids, 'http://radarr.test', 'api-key', 2, 'Radarr Kids'),
        ];
        $customFormatClient = self::createStub(ServarrCustomFormatClient::class);
        $customFormatClient->method('list')->willReturn(Result::successWithArray([]));

        $written = [];
        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturnCallback(
            static function (int $connectionId, array $tags) use (&$written): Result {
                $written[$connectionId] = array_column($tags, 'label');

                return Result::successWithInt(count($tags));
            },
        );
        $mediaRepository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findAllTitles')->willReturn([$this->connectedTitleRow(42, $movies), $this->connectedTitleRow(43, $kids)]);

        $this->syncForceWithCustomFormats($movies, $contexts[$movies], $customFormatClient, $mediaRepository, null, $contexts, [['id' => 1, 'label' => 'decoy']]);

        ksort($written);
        self::assertSame([1 => ['decoy'], 2 => ['decoy']], $written);
    }

    public function testCustomFormatListIsUpsertedWithTheRenameFlag(): void
    {
        $path = '/library/Movies/Example (2026) {tmdb-123}';
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, $path, 'http://radarr.test', 'api-key', 1, 'Radarr');

        $listed = [
            ['id' => 10, 'name' => 'AMZN', 'includeCustomFormatWhenRenaming' => true],
            ['id' => 11, 'name' => 'HDR', 'includeCustomFormatWhenRenaming' => false],
            ['id' => 12, 'name' => 'Orphan'],
        ];
        $customFormatClient = $this->createMock(ServarrCustomFormatClient::class);
        $customFormatClient->expects(self::once())->method('list')
            ->with($context)
            ->willReturn(Result::successWithArray($listed));

        $mediaRepository = $this->createMock(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findAllTitles')->willReturn([$this->connectedTitleRow(42, $path)]);
        $mediaRepository->expects(self::once())->method('upsertServarrCustomFormats')
            ->with(1, [
                ['id' => 10, 'name' => 'AMZN', 'include_when_renaming' => 1],
                ['id' => 11, 'name' => 'HDR', 'include_when_renaming' => 0],
                ['id' => 12, 'name' => 'Orphan', 'include_when_renaming' => 0],
            ]);
        // The catalog answered in full, so every id it left out is pruned from this
        // connection, including a copy the migration made for a second instance.
        $mediaRepository->expects(self::once())->method('pruneServarrCustomFormats')
            ->with(1, [10, 11, 12]);

        $this->syncForceWithCustomFormats($path, $context, $customFormatClient, $mediaRepository);
    }

    public function testAFailedCustomFormatListDoesNotStopTheFileSync(): void
    {
        $path = '/library/Movies/Example (2026) {tmdb-123}';
        $filePath = $path . '/Example (2026).mkv';
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, $path, 'http://radarr.test', 'api-key', 1, 'Radarr');

        $customFormatClient = $this->createMock(ServarrCustomFormatClient::class);
        $customFormatClient->expects(self::once())->method('list')
            ->willReturn(Result::commandFailure('customformat down')->withCategory('ServarrCustomFormatClient'));

        $file = ServarrApiFile::fromApiData([
            'id' => 9,
            'path' => $filePath,
            'customFormats' => [['id' => 10, 'name' => 'AMZN']],
        ], 'movieId');
        $filesClient = self::createStub(ServarrFilesClient::class);
        $filesClient->method('getFiles')->willReturn([$file]);

        $mediaRepository = $this->createMock(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findAllTitles')->willReturn([$this->connectedTitleRow(42, $path)]);
        $mediaRepository->method('findMediaFileIdAmongPaths')
            ->willReturn(Result::successWithInt(4242, '', LogLevel::Debug)->withCategory('test'));
        $mediaRepository->expects(self::once())->method('upsertServarrCustomFormats')
            ->with(1, [['id' => 10, 'name' => 'AMZN']]);
        $mediaRepository->expects(self::once())->method('upsertFile')->with(4242, 1, self::isArray(), self::isString());

        $this->syncForceWithCustomFormats($path, $context, $customFormatClient, $mediaRepository, $filesClient);
    }

    public function testFailedSatelliteWriteIsNotMergedOrReportedAsUpdated(): void
    {
        $path = '/library/Movies/Example (2026) {tmdb-123}';
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, $path, 'http://radarr.test', 'api-key', 1, 'Radarr');

        $titleRow = [
            'id' => 42,
            'title_path' => $path,
            'connection_id' => 1,
            'remote_id' => 7,
            'tags' => '[]',
            'title' => 'Example',
            'release_date' => '2026-01-01',
            'release_year' => 2026,
            'original_language' => 'English',
            'status' => 'released',
            'runtime' => 90,
            'tvdb_id' => null,
            'tmdb_id' => 123,
            'imdb_id' => 'tt123',
            'slug' => 'example-123',
            'certification' => null,
            'genres' => '[]',
            'remote_updated_at' => '2026-07-13 00:00:00',
        ];
        $apiItem = [
            'id' => 7,
            'title' => 'Example',
            'releaseDate' => '2026-01-01',
            'year' => 2026,
            'originalLanguage' => ['name' => 'English'],
            'status' => 'released',
            'runtime' => 90,
            'tmdbId' => 123,
            'imdbId' => 'tt123',
            'titleSlug' => 'example-123',
            'tags' => [],
            'genres' => [],
        ];

        $logger = self::createStub(LoggerInterface::class);
        $contextProcessor = $this->createMock(ServarrContextProcessor::class);
        $contextProcessor->expects(self::atLeastOnce())->method('create')->with($path)->willReturn($context);

        $bulkClient = $this->createMock(ServarrBulkClient::class);
        $bulkClient->expects(self::atLeastOnce())->method('getAllItemsByPath')->with($context)->willReturn(ServarrCatalog::fromItems([
            PathNormalizer::normalize($path) => $apiItem,
        ]));

        $tagClient = $this->createMock(ServarrTagClient::class);
        $tagClient->expects(self::atLeastOnce())->method('getAllTags')->with($context)->willReturn([]);

        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findAllTitles')->willReturn([$titleRow]);

        $titleRepository = $this->createMock(MediaManagerTitleRepository::class);

        $titleRepository->method('release')->willReturn(Result::successWithBool(false));
        $titleRepository->method('heldTitleIds')->willReturn(Result::successWithArray([]));
        $titleRepository->method('holdsTitle')->willReturn(Result::successWithBool(false));
        $titleRepository->expects(self::once())
            ->method('upsertTitle')
            ->willReturn(Result::databaseFailure('source write failed.')->withCategory('test'));

        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(
            static fn(callable $operation): mixed => $operation(),
        );

        $mergeService = $this->createMock(MetadataMergeService::class);
        $mergeService->expects(self::never())->method('mergeTitles');

        $filesClient = $this->createMock(ServarrFilesClient::class);
        $filesClient->expects(self::never())->method('getFiles');

        $service = ServarrSyncGraph::service(
            $logger,
            $contextProcessor,
            $bulkClient,
            self::createStub(ServarrItemClient::class),
            self::createStub(ServarrLookupClient::class),
            $tagClient,
            self::createStub(SonarrEpisodeClient::class),
            self::createStub(LidarrAlbumClient::class),
            self::createStub(LidarrTrackClient::class),
            self::createStub(LidarrTrackFileClient::class),
            $filesClient,
            $mediaRepository,
            $titleRepository,
            $this->probeRepositoryMock(),
            self::createStub(ServarrQualityProfileClient::class),
            $mergeService,
            $transaction,
            new ResultHandler($logger),
            new ServarrFetchFailureTracker(),
            self::createStub(LidarrArtistResolver::class),
            self::createStub(ScanExclusionPolicyFactory::class),
            $this->idleCustomFormatClient(),
            self::createStub(ServarrRootFolderRecorder::class),
            self::createStub(ServarrOwedPathSender::class),
            $this->owedReads ?? self::createStub(\App\MediaManager\MediaManagerOwedReads::class),
            self::createConfiguredStub(\App\Library\Identity\AbsoluteEpisodeLinks::class, ['linkTitle' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\MediaManager\SonarrFilePlacer::class, ['place' => \App\Core\Models\Result::successWithArray(['files' => [], 'entries' => []]), 'withAnotherFilesRecord' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\Connections\Servarr\Services\ServarrHistoryLookup::class, ['recentImports' => \App\Connections\Servarr\Models\ServarrHistoryImports::none()]),
            self::createStub(\App\Connections\Servarr\Resolution\ServarrTitlesElsewhere::class),
        );

        $stats = $service->syncForce(preferBulkPathLookup: true);

        self::assertSame(1, $stats->getFailed());
        self::assertSame(0, $stats->getUpdated());
        self::assertSame([], $stats->getUpdatedTitleIds());
    }

    /**
     * The Lidarr artist walk: album titles are grouped by their artist folder (parent of
     * title_path), joined to Lidarr albums via trackfile.path → local media_title (grouped by
     * albumId), and only albums with a matched local file are decorated. An album folder with no
     * matched trackfile is a decorate-only skip. Verifies the music satellite columns land and
     * canonical merge runs for the matched title.
     */
    // The satellite row shape, column by column
    //
    // `mapApiItemToTitleData()` and `mapApiItemToServarrTitleData()` between them decide
    // ~30 columns of `mediamanager_titles`, and `MediaManagerTitleRepository::upsertTitle()` reads
    // every one of them as `$data['x'] ?? null`. A key that stops being emitted therefore
    // does not error: the column goes NULL and the /media table renders a blank cell for it
    // for ever. Round 4 measured the same shape on `MediaInfoRepository`. 200 `bindValue()`
    // calls, each individually deletable with the suite green, and closed it with a
    // reflective round trip rather than a hand-picked handful of fields.
    //
    // Here the equivalent is an exact `assertSame` of the WHOLE mapped array against a
    // fully-populated item, plus a reflective check that the array covers every key the
    // repository's own `MediaManagerTitleData` shape declares. A column added to the shape
    // without a mapper entry fails the second; a mapper entry that changes value or
    // disappears fails the first.

    /**
     * Every field a Sonarr/Radarr item contributes, in one exact comparison.
     *
     * `qualityProfileId` is deliberately 0: resolving a profile name is the one branch
     * that reaches a collaborator, and this test drives the mappers through reflection on
     * a constructor-less instance so the mapping itself can be read without a container.
     * The profile lookup has its own coverage in the sync tests above.
     */
    public function testEveryColumnTheSonarrRadarrMappersEmitIsPinnedByValue(): void
    {
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, '/movies', 'http://radarr.test', 'key', 1, 'Radarr');

        $item = [
            'id'               => 4242,
            'title'            => 'A Movie',
            'sortTitle'        => 'movie a',
            'originalTitle'    => 'Un Film',
            'collection'        => ['title' => 'The Films', 'tmdbId' => 8],
            'alternateTitles'  => [['title' => 'Le Film'], ['title' => 'A Movie']],
            'titleSlug'        => 'a-movie-4242',
            'status'           => 'released',
            'year'             => 1999,
            // The premiere is the release date, and the home release keeps its own column.
            'inCinemas'        => '1999-03-24T00:00:00Z',
            'releaseDate'      => '1999-09-21T00:00:00Z',
            'runtime'          => 136,
            'tvdbId'           => 71663,
            'tmdbId'           => 603,
            'imdbId'           => 'tt0133093',
            'certification'    => 'R',
            // Padded, duplicated and out of order, and one tag arrives as a numeric
            // STRING. All three are shapes Servarr really answers with, and each is the
            // only input that can tell the normalizer's cast, trim and filter apart.
            'genres'           => ['Sci-Fi', '  action  ', 'Sci-Fi'],
            'tags'             => ['7', 3, 7, 0, -2],
            'originalLanguage' => ['name' => 'English'],
            'studio'           => 'Village Roadshow',
            // Present, and must LOSE to `studio`. The fallback is for series, which have
            // no studio at all.
            'network'          => 'A Network',
            'overview'         => 'A hacker learns the truth.',
            'monitored'        => true,
            'added'            => '2026-05-26T10:00:00Z',
            'qualityProfileId' => 0,
            'images'           => [['coverType' => 'poster'], ['coverType' => 'fanart']],
            'ratings'          => [
                'imdb'           => ['value' => 8.7],
                'tmdb'           => ['value' => 8.2],
                'metacritic'     => ['value' => 73],
                'rottenTomatoes' => ['value' => 83],
                'trakt'          => ['value' => 7.9],
            ],
        ];

        [$canonical, $satellite] = $this->mapBothWays($context, $item);
        $names = $satellite['names'] ?? null;
        $satelliteColumns = array_diff_key($satellite, ['names' => true]);

        self::assertSame([
            'connection_id'     => 1,
            'remote_id'  => 4242,
            'tags'      => [3, 7],
            'title'             => 'A Movie',
            'release_date'      => '1999-03-24',
            'release_year'      => 1999,
            'original_language' => 'English',
            'status'            => 'released',
            // 136 minutes, stored in seconds.
            'duration'          => 8160.0,
            'tvdb_id'           => 71663,
            'tmdb_id'           => 603,
            'imdb_id'           => 'tt0133093',
            // Radarr answers no TVmaze id. Only Sonarr does.
            'tvmaze_id'         => null,
            'slug'        => 'a-movie-4242',
            'certification'     => 'R',
            // De-duplicated and naturally sorted, case-insensitively.
            'genres'            => ['action', 'Sci-Fi'],
        ], $canonical);

        self::assertSame([
            'artwork_flags'     => ArtworkFlags::POSTER | ArtworkFlags::FANART,
            'remote_id'  => 4242,
            'title'             => 'A Movie',
            'slug'        => 'a-movie-4242',
            'title_sort'        => 'movie a',
            'original_title'    => 'Un Film',
            'collection'        => 'The Films',
            'series_type'        => null,
            'episode_order'      => null,
            'episode_order_name' => null,
            'metadata_language'  => null,
            'status'            => 'released',
            'year'              => 1999,
            'release_date'      => '1999-03-24',
            'home_release_date' => '1999-09-21',
            'duration'          => 8160.0,
            'tvdb_id'           => 71663,
            'tmdb_id'           => 603,
            'imdb_id'           => 'tt0133093',
            'tvmaze_id'         => null,
            'certification'     => 'R',
            'genres'            => ['action', 'Sci-Fi'],
            'tags'              => [3, 7],
            'studio'            => 'Village Roadshow',
            'original_language' => 'English',
            'summary'           => 'A hacker learns the truth.',
            'monitored'         => true,
            'quality_profile'   => null,
            'rating_imdb'       => 8.7,
            'rating_tmdb'       => 8.2,
            'rating_metacritic' => 73,
            // Rotten Tomatoes arrives 0–10 and is stored 0–100.
            'rating_rt_critic'  => 83,
            // Radarr has no flat `ratings.value`; `trakt` is its community score.
            'rating_community'  => 7.9,
            // Normalized to the database's naive-UTC shape, not passed through.
            'remote_added_at'  => '2026-05-26 10:00:00',
        ], $satelliteColumns);
        // The main title is dropped from its own alternates.
        self::assertSame(['original||Un Film', 'alternate||Le Film'], self::nameRows($names));
    }

    /** The type Sonarr gives a series is stored, and one it does not know is stored as none. */
    public function testASonarrSeriesMapsItsType(): void
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        self::assertContains('seriesType', $meta->itemKeys, 'the bulk read keeps the field');
        $context = new ServarrContext($meta, '/tv', 'http://sonarr.test', 'key', 1, 'Sonarr');

        foreach (['standard' => 'standard', 'daily' => 'daily', 'anime' => 'anime', 'weekly' => null] as $answered => $stored) {
            self::assertSame($stored, $this->mapBothWays($context, ['id' => 1, 'title' => 'Show', 'seriesType' => $answered])[1]['series_type'] ?? null);
        }
    }

    /** Sonarr answers a TVmaze id, and a 0 means it has none. */
    public function testASonarrSeriesMapsItsTvMazeId(): void
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, '/tv', 'http://sonarr.test', 'key', 1, 'Sonarr');

        [$canonical, $satellite] = $this->mapBothWays($context, [
            'id' => 1, 'title' => '11.22.63', 'tvdbId' => 301824, 'tvMazeId' => 5529,
            'qualityProfileId' => 0,
        ]);

        self::assertSame(5529, $canonical['tvmaze_id']);
        self::assertSame(5529, $satellite['tvmaze_id']);

        [$none] = $this->mapBothWays($context, ['id' => 2, 'tvMazeId' => 0, 'qualityProfileId' => 0]);
        self::assertNull($none['tvmaze_id']);
    }

    /**
     * The other end of every ternary and null-coalesce in the two mappers: an item that
     * answers nothing must produce nulls and empty lists, never zeros, empty strings or a
     * missing key. A `0` year and a `''` imdb id are both rows the /media table would
     * render, and both are wrong.
     */
    public function testAnEmptyItemMapsToNullsRatherThanZeroesOrBlanks(): void
    {
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, '/movies', 'http://radarr.test', 'key', 1, 'Radarr');

        // Every field present but empty. The shape a partially-filled Servarr record has,
        // and the one that tells `?? null` apart from `?: null`.
        [$canonical, $satellite] = $this->mapBothWays($context, [
            'id' => 0, 'title' => '', 'sortTitle' => '', 'originalTitle' => '',
            'alternateTitles' => [], 'titleSlug' => '', 'status' => '', 'year' => 0,
            'inCinemas' => '', 'releaseDate' => '', 'runtime' => 0, 'tvdbId' => 0, 'tmdbId' => 0,
            'imdbId' => '', 'tvMazeId' => 0,
            'certification' => '', 'genres' => [], 'tags' => [],
            'originalLanguage' => [], 'studio' => '', 'network' => '', 'overview' => '',
            'qualityProfileId' => 0, 'images' => [], 'ratings' => [],
        ]);

        self::assertSame([
            // `servarr_title_id` is `isset(...) ? (int) : null`, so a present-but-zero id
            // stays 0 here while the Lidarr mapper's `?: null` would make it null. Recorded
            // as measured rather than levelled: Servarr never issues id 0, and the two
            // mappers' spellings are not interchangeable.
            'connection_id' => 1, 'remote_id' => 0, 'tags' => [],
            'title' => null, 'release_date' => null, 'release_year' => null,
            'original_language' => '', 'status' => null, 'duration' => null,
            'tvdb_id' => null, 'tmdb_id' => null, 'imdb_id' => null,
            'tvmaze_id' => null,
            'slug' => null, 'certification' => null, 'genres' => [],
        ], $canonical);

        self::assertSame([
            // An empty `images` list is "no image metadata", not "no image". See the
            // artwork test above for the live audit behind that reading.
            'artwork_flags'     => null,
            'remote_id'  => 0,
            'title'             => null,
            'slug'        => null,
            'title_sort'        => null,
            'original_title'    => null,
            'collection'        => null,
            'names'             => [],
            'series_type'        => null,
            'episode_order'      => null,
            'episode_order_name' => null,
            'metadata_language'  => null,
            'status'            => null,
            'year'              => null,
            'release_date'      => null,
            'home_release_date' => null,
            'duration'          => null,
            'tvdb_id'           => null,
            'tmdb_id'           => null,
            'imdb_id'           => null,
            'tvmaze_id'         => null,
            'certification'     => null,
            'genres'            => [],
            'tags'              => [],
            'studio'            => null,
            // The empty string the canonical mapper leaves for "no language" becomes a
            // real null on the way to the column.
            'original_language' => null,
            'summary'           => null,
            'monitored'         => null,
            'quality_profile'   => null,
            'rating_imdb'       => null,
            'rating_tmdb'       => null,
            'rating_metacritic' => null,
            'rating_rt_critic'  => null,
            'rating_community'  => null,
            'remote_added_at'  => null,
        ], $satellite);
    }

    /**
     * The reflective half: the exact assertions above go stale the day a column is added
     * to `mediamanager_titles`, and a new column with no mapper entry is exactly the silent
     * failure this whole block exists for. So the shape the repository declares is read
     * back from its own docblock and compared with what the two mappers emit. Anything
     * missing has to be named here, with the reason it cannot be filled.
     */
    public function testEveryDeclaredSatelliteColumnIsEmittedByOneOfTheTwoMappers(): void
    {
        $declared = $this->declaredServarrTitleDataKeys();
        self::assertGreaterThan(25, count($declared), 'the shape was read, not guessed');

        $radarrMeta = ServarrTypeMeta::forType('radarr');
        $lidarrMeta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($radarrMeta);
        self::assertNotNull($lidarrMeta);

        [, $videoRow] = $this->mapBothWays(
            new ServarrContext($radarrMeta, '/movies', 'http://radarr.test', 'key', 1, 'Radarr'),
            ['id' => 1, 'qualityProfileId' => 0],
        );
        $service = self::withoutConstructor(LidarrSyncAdapter::class);
        $musicRow = (new \ReflectionMethod(LidarrSyncAdapter::class, 'mapLidarrAlbumToTitleData'))->invoke(
            $service,
            new ServarrContext($lidarrMeta, '/music', 'http://lidarr.test', 'key', 1, 'Lidarr'),
            ['id' => 1, 'qualityProfileId' => 0],
            ['id' => 2],
            null,
        );
        self::assertIsArray($musicRow);

        $emitted = array_unique(array_merge(array_keys($videoRow), array_keys($musicRow)));
        sort($declared);
        sort($emitted);
        self::assertSame(
            $declared,
            $emitted,
            'every column MediaManagerTitleData declares is written by the video mapper, the music'
            . ' mapper, or both — and neither mapper invents one the repository cannot bind',
        );

        // The split itself: each mapper omits exactly the columns that belong to the other
        // medium. A key drifting across this line writes the wrong medium's value.
        self::assertSame(
            ['artist_remote_id', 'artist_title', 'musicbrainz_artist_id', 'musicbrainz_release_group_id', 'sub_type'],
            $this->sortedDiff($declared, array_keys($videoRow)),
            'the video mapper omits the music-only columns and nothing else',
        );
        self::assertSame(
            [
                'collection', 'episode_order', 'episode_order_name', 'home_release_date', 'imdb_id', 'metadata_language', 'names',
                'original_title', 'rating_imdb', 'rating_metacritic', 'rating_rt_critic',
                'rating_tmdb', 'series_type', 'title_sort', 'tmdb_id', 'tvdb_id', 'tvmaze_id',
            ],
            $this->sortedDiff($declared, array_keys($musicRow)),
            'and the music mapper omits the video-only columns — Lidarr answers none of them',
        );
    }

    /**
     * Runs an API item through both mappers the way `processTitles()` does, on a
     * constructor-less instance.
     *
     * @param array<string, mixed> $item
     * @return array{0: array<array-key, mixed>, 1: array<array-key, mixed>}
     */
    private function mapBothWays(ServarrContext $context, array $item): array
    {
        $service = self::withoutConstructor(ServarrItemMapper::class);
        $canonical = (new \ReflectionMethod(ServarrItemMapper::class, 'mapApiItemToTitleData'))
            ->invoke($service, $context, $item);
        self::assertIsArray($canonical);
        $satellite = (new \ReflectionMethod(ServarrItemMapper::class, 'mapApiItemToServarrTitleData'))
            ->invoke($service, $context, $item, $canonical);
        self::assertIsArray($satellite);

        return [$canonical, $satellite];
    }

    /** A bulk client whose catalog is empty, for a walk that never matches through it. */
    private static function emptyBulkClient(): ServarrBulkClient
    {
        $bulkClient = self::createStub(ServarrBulkClient::class);
        $bulkClient->method('getAllItemsByPath')->willReturn(new ServarrCatalog());

        return $bulkClient;
    }

    /**
     * Each mapped name as `kind|language|name`, so a comparison reads values, not instances.
     *
     * @return list<string>
     */
    private static function nameRows(mixed $names): array
    {
        self::assertIsArray($names);

        return array_values(array_map(
            static fn(mixed $name): string => $name instanceof TitleName
                ? $name->kind->value . '|' . ($name->language ?? '') . '|' . $name->name
                : 'not a TitleName',
            $names,
        ));
    }

    /** @return array<string, mixed> One series as the lab's Sonarr answered it. */
    private static function capture(string $file): array
    {
        $decoded = json_decode((string) file_get_contents(__DIR__ . '/../../../../Fixtures/Servarr/' . $file), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * The `mediamanager_titles` column set, read from the `@phpstan-type MediaManagerTitleData`
     * shape on {@see MediaManagerTitleRepository}. The one declaration `upsertTitle()` binds
     * against.
     *
     * @return list<string>
     */
    private function declaredServarrTitleDataKeys(): array
    {
        $source = file_get_contents(
            dirname(__DIR__, 5) . '/src/MediaManager/Repositories/MediaManagerTitleRepository.php',
        );
        self::assertIsString($source);
        $start = strpos($source, '@phpstan-type MediaManagerTitleData = array{');
        self::assertIsInt($start, 'the MediaManagerTitleData shape must still be declared there');
        $end = strpos($source, '}', $start);
        self::assertIsInt($end);

        preg_match_all('/([a-z_]+)\?:/', substr($source, $start, $end - $start), $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * @param list<string> $all
     * @param list<array-key> $present
     * @return list<string>
     */
    private function sortedDiff(array $all, array $present): array
    {
        $missing = array_values(array_diff($all, $present));
        sort($missing);

        return $missing;
    }

    /**
     * An album whose stored row already holds what Lidarr says is counted unchanged and not
     * written. Before, every matched album was written and counted updated: 20,000 a run on
     * production while the final merge changed 7 rows. It is still synced, so the scan's final
     * merge still owes it and its tracks are still read.
     */
    public function testALidarrAlbumItsStoredRowAlreadyHoldsIsCountedUnchangedAndNotWritten(): void
    {
        $titleRepository = $this->createMock(MediaManagerTitleRepository::class);
        $titleRepository->method('release')->willReturn(Result::successWithBool(false));
        $titleRepository->method('heldTitleIds')->willReturn(Result::successWithArray([]));
        $titleRepository->expects(self::once())->method('holdsTitle')->with(100, 1, self::anything())
            ->willReturn(Result::successWithBool(true));
        $titleRepository->expects(self::never())->method('upsertTitle');
        $deferred = new \App\Library\Merge\DeferredMerge();

        $stats = $this->syncOneLidarrAlbum($titleRepository, $deferred);

        self::assertSame([1, 0], [$stats->getUnchanged(), $stats->getUpdated()]);
        self::assertSame([], $stats->getUpdatedTitleIds(), 'an unchanged album announces no row update');
        self::assertSame([100], $deferred->titleIds());
    }

    public function testALidarrAlbumThatDiffersFromItsStoredRowIsWrittenAndCountedUpdated(): void
    {
        $titleRepository = $this->createMock(MediaManagerTitleRepository::class);
        $titleRepository->method('release')->willReturn(Result::successWithBool(false));
        $titleRepository->method('heldTitleIds')->willReturn(Result::successWithArray([]));
        $titleRepository->method('holdsTitle')->willReturn(Result::successWithBool(false));
        $titleRepository->expects(self::once())->method('upsertTitle')
            ->willReturn(Result::success('written', LogLevel::Debug)->withCategory('test'));

        $stats = $this->syncOneLidarrAlbum($titleRepository, new \App\Library\Merge\DeferredMerge());

        self::assertSame([0, 1], [$stats->getUnchanged(), $stats->getUpdated()]);
        self::assertSame([100], $stats->getUpdatedTitleIds());
    }

    /** A force pass over one Lidarr artist whose track file reaches album title 100. */
    private function syncOneLidarrAlbum(MediaManagerTitleRepository $titleRepository, \App\Library\Merge\DeferredMerge $deferred): MediaManagerSyncStats
    {
        $artistPath = '/media/Music/M2M';
        $albumPath = $artistPath . '/Shades of Purple (2000)';
        $filePath = $albumPath . '/101 - Track.flac';
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, $artistPath, 'http://lidarr.test', 'api-key', 1, 'Lidarr');
        $contextProcessor = self::createStub(ServarrContextProcessor::class);
        $contextProcessor->method('create')->willReturn($context);

        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findAllTitles')->willReturn([$this->unmatchedTitleRow(100, $albumPath)]);
        $mediaRepository->method('findTitleIdAmongFilePaths')->willReturn(Result::successWithInt(100));
        $bulkClient = self::createStub(ServarrBulkClient::class);
        $bulkClient->method('getAllItemsByPath')->willReturn(ServarrCatalog::fromItems([
            PathNormalizer::normalize($artistPath) => ['id' => 3095, 'artistName' => 'M2M', 'path' => $artistPath],
        ]));
        $trackFileClient = self::createStub(LidarrTrackFileClient::class);
        $trackFileClient->method('getTrackFiles')->willReturn([1 => ['id' => 1, 'albumId' => 86588, 'path' => $filePath]]);
        $albumClient = self::createStub(LidarrAlbumClient::class);
        $albumClient->method('getAlbumsByIds')->willReturn([86588 => ['id' => 86588, 'title' => 'Shades of Purple']]);
        $tagClient = self::createStub(ServarrTagClient::class);
        $tagClient->method('getAllTags')->willReturn([]);
        $filesClient = self::createStub(ServarrFilesClient::class);
        $filesClient->method('getFiles')->willReturn([]);
        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $op): mixed => $op());

        $service = $this->serviceWith(
            self::createStub(LoggerInterface::class),
            $contextProcessor,
            $bulkClient,
            $tagClient,
            $albumClient,
            self::createStub(LidarrTrackClient::class),
            $trackFileClient,
            $filesClient,
            $mediaRepository,
            $titleRepository,
            self::createStub(MetadataMergeService::class),
            $transaction,
        );

        return $service->syncForce(deferredMerge: $deferred);
    }

    public function testLidarrArtistWalkDecoratesMatchedAlbumsAndSkipsUnmatched(): void
    {
        $artistPath = '/srv/library/media/Music/M2M';
        $matchedPath = $artistPath . '/Shades of Purple (2000)';
        $unmatchedPath = $artistPath . '/Ghost Album';
        $filePath = $matchedPath . '/101 - Track.flac';

        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, $artistPath, 'http://lidarr.test', 'api-key', 1, 'Lidarr');

        $titles = [
            ['id' => 100, 'title_path' => $matchedPath],
            ['id' => 200, 'title_path' => $unmatchedPath],
        ];

        $logger = self::createStub(LoggerInterface::class);
        $contextProcessor = self::createStub(ServarrContextProcessor::class);
        $contextProcessor->method('create')->willReturn($context);

        $mediaRepository = $this->createMock(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findAllTitles')->willReturn($titles);
        // Only the matched album's file resolves to a title; every other path is a miss.
        // The candidate list is what the service asks with now (path mappings can give a
        // remote path more than one local meaning); with no mapper it holds the one path.
        $mediaRepository->method('findTitleIdAmongFilePaths')->willReturnCallback(
            static fn(array $paths): Result => Result::successWithInt(
                PathNormalizer::normalize(Cast::toString($paths[0] ?? '')) === PathNormalizer::normalize($filePath) ? 100 : 0,
                '',
                LogLevel::Debug,
            )->withCategory('test'),
        );
        $mediaRepository->method('findVolumeId')->willReturn(9);
        // The track joins the entry of the file Lidarr links to it, and carries the music
        // entry columns.
        $mediaRepository->expects(self::once())->method('trackEntryIdsByRemoteFileId')->with(100, 1)->willReturn(['1250474' => 55]);
        // A track with no file writes nothing, whatever entry its number would name.
        $mediaRepository->expects(self::once())->method('deleteTrackRowsExcept')->with(100, 1, [55]);
        $mediaRepository->expects(self::once())->method('upsertTrack')->with(
            55,
            1,
            self::callback(static function (array $data): bool {
                return ($data['remote_id'] ?? null) === 3155100
                    // Lidarr's own disc and track numbers.
                    && ($data['volume_number'] ?? null) === 1
                    && ($data['entry_number'] ?? null) === 1
                    && ($data['musicbrainz_track_id'] ?? null) === 'ftid-1'
                    && ($data['musicbrainz_recording_id'] ?? null) === 'frid-1'
                    && ($data['explicit'] ?? null) === false;
            }),
            self::anything(),
        );
        $mediaRepository->expects(self::once())->method('upsertVolume')->with(9, 1, true, self::anything(), ['volume_number' => 1]);

        $bulkClient = self::createStub(ServarrBulkClient::class);
        $bulkClient->method('getAllItemsByPath')->willReturn(ServarrCatalog::fromItems([
            PathNormalizer::normalize($artistPath) => [
                'id' => 3095, 'artistName' => 'M2M', 'foreignArtistId' => 'artist-mbid',
                'genres' => ['Pop'], 'tags' => [5], 'qualityProfileId' => 0,
                'added' => '2019-01-01T00:00:00Z', 'status' => 'ended',
            ],
        ]));

        $albumClient = $this->createMock(LidarrAlbumClient::class);
        // Albums are resolved by the ids the trackfile join produced. Never by artist
        // (GET /album?artistId= returns the whole known discography; see LidarrAlbumClient).
        $albumClient->expects(self::once())->method('getAlbumsByIds')->with($context, [86588])->willReturn([
            86588 => [
                'id' => 86588, 'title' => 'Shades of Purple', 'albumType' => 'Album',
                'foreignAlbumId' => 'album-mbid', 'releaseDate' => '2000-02-03T00:00:00Z',
                'duration' => 3268128, 'genres' => ['Electronic'], 'monitored' => true,
                'ratings' => ['value' => 8.4], 'media' => [['mediumNumber' => 1]],
            ],
        ]);

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        // The album's track files arrived on two days, both years after the artist.
        $trackFiles = [
            1250474 => ['id' => 1250474, 'albumId' => 86588, 'path' => $filePath, 'dateAdded' => '2026-05-27T08:00:00Z'],
            1250475 => ['id' => 1250475, 'albumId' => 86588, 'path' => $matchedPath . '/102 - Track.flac', 'dateAdded' => '2026-05-26T10:00:00Z'],
        ];
        $trackFileClient->expects(self::atLeastOnce())->method('getTrackFiles')->with($context, 3095)->willReturn($trackFiles);

        $trackClient = $this->createMock(LidarrTrackClient::class);
        $trackClient->expects(self::atLeastOnce())->method('getTracks')->with($context, 86588)->willReturn([
            3155100 => [
                'id' => 3155100, 'title' => 'Track', 'trackNumber' => '1', 'mediumNumber' => 1,
                'duration' => 224493, 'absoluteTrackNumber' => 1, 'trackFileId' => 1250474,
                'foreignTrackId' => 'ftid-1', 'foreignRecordingId' => 'frid-1', 'explicit' => false,
            ],
            3155101 => [
                'id' => 3155101, 'title' => 'Bonus', 'trackNumber' => '1', 'mediumNumber' => 1,
                'duration' => 1000, 'trackFileId' => 0, 'foreignTrackId' => 'ftid-2',
            ],
        ]);

        $tagClient = self::createStub(ServarrTagClient::class);
        $tagClient->method('getAllTags')->willReturn([]);

        // The matched album decorates mediamanager_titles with the music columns.
        $titleRepository = $this->createMock(MediaManagerTitleRepository::class);
        $titleRepository->method('release')->willReturn(Result::successWithBool(false));
        $titleRepository->method('heldTitleIds')->willReturn(Result::successWithArray([]));
        $titleRepository->method('holdsTitle')->willReturn(Result::successWithBool(false));
        $titleRepository->expects(self::once())->method('upsertTitle')->with(
            100,
            1,
            self::callback(static function (array $data): bool {
                return ($data['sub_type'] ?? null) === 'Album'
                    && ($data['artist_title'] ?? null) === 'M2M'
                    && ($data['artist_remote_id'] ?? null) === 3095
                    && ($data['musicbrainz_release_group_id'] ?? null) === 'album-mbid'
                    && ($data['musicbrainz_artist_id'] ?? null) === 'artist-mbid'
                    && ($data['remote_id'] ?? null) === 86588
                    // mapLidarrAlbumToTitleData derived fields. Exact-shape mutation guards:
                    && ($data['year'] ?? null) === 2000                       // from releaseDate 2000-…
                    && ($data['duration'] ?? null) === 3268.128               // 3268128 ms, to the millisecond
                    && ($data['rating_community'] ?? null) === 8.4            // ratings.value
                    && ($data['genres'] ?? null) === ['Electronic', 'Pop']   // album genres ∪ artist genres
                    // Lidarr keeps a status for an artist and none for an album.
                    && array_key_exists('status', $data) && $data['status'] === null
                    // The album's earliest track file, not the artist's added date.
                    && ($data['remote_added_at'] ?? null) === '2026-05-26 10:00:00'
                    && ($data['monitored'] ?? null) === true;
            }),
            self::anything(),
        )->willReturn(Result::success('ok', LogLevel::Debug)->withCategory('test'));

        $filesClient = $this->createMock(ServarrFilesClient::class);
        $filesClient->expects(self::never())->method('getFiles');
        $filesClient->expects(self::once())->method('hydrateFiles')->with($context, $trackFiles)->willReturn([]);

        $mergeService = $this->createMock(MetadataMergeService::class);
        $mergeService->expects(self::once())->method('mergeTitles')->with([100])
            ->willReturn(Result::success('merged', LogLevel::Debug)->withCategory('test'));

        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $op): mixed => $op());

        $service = ServarrSyncGraph::service(
            $logger,
            $contextProcessor,
            $bulkClient,
            self::createStub(ServarrItemClient::class),
            self::createStub(ServarrLookupClient::class),
            $tagClient,
            self::createStub(SonarrEpisodeClient::class),
            $albumClient,
            $trackClient,
            $trackFileClient,
            $filesClient,
            $mediaRepository,
            $titleRepository,
            $this->probeRepositoryMock(),
            self::createStub(ServarrQualityProfileClient::class),
            $mergeService,
            $transaction,
            new ResultHandler($logger),
            new ServarrFetchFailureTracker(),
            new LidarrArtistResolver(
                self::recordingFolderRepository(),
                $mediaRepository,
                $trackFileClient,
                $transaction,
                new ResultHandler($logger),
                $logger,
                self::createStub(LidarrAlbumClient::class),
            ),
            self::createStub(ScanExclusionPolicyFactory::class),
            $this->idleCustomFormatClient(),
            self::createStub(ServarrRootFolderRecorder::class),
            self::createStub(ServarrOwedPathSender::class),
            $this->owedReads ?? self::createStub(\App\MediaManager\MediaManagerOwedReads::class),
            self::createConfiguredStub(\App\Library\Identity\AbsoluteEpisodeLinks::class, ['linkTitle' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\MediaManager\SonarrFilePlacer::class, ['place' => \App\Core\Models\Result::successWithArray(['files' => [], 'entries' => []]), 'withAnotherFilesRecord' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\Connections\Servarr\Services\ServarrHistoryLookup::class, ['recentImports' => \App\Connections\Servarr\Models\ServarrHistoryImports::none()]),
            self::createStub(\App\Connections\Servarr\Resolution\ServarrTitlesElsewhere::class),
        );

        $advances = [];
        $notes = [];
        $progress = self::createStub(WorkProgressListener::class);
        $progress->method('advance')
            ->willReturnCallback(static function (int $done, int $total, string $detail = '') use (&$advances): void {
                $advances[] = [$done, $total, $detail];
            });
        $progress->method('note')
            ->willReturnCallback(static function (string $detail) use (&$notes): void {
                $notes[] = $detail;
            });

        $stats = $service->syncForce(progress: $progress);

        self::assertSame(1, $stats->getUpdated(), 'the matched album is decorated');
        self::assertSame(1, $stats->getSkipped(), 'the album with no matched trackfile is skipped');
        self::assertSame([100], $stats->getUpdatedTitleIds());
        self::assertSame(0, $stats->getFailed());
        self::assertSame(['Lidarr' => 1], $stats->unlisted()->byConnection(), 'Lidarr answered that it has no file in the folder of the other album.');
        self::assertTrue($stats->settledEveryTitle(), 'An album Lidarr does not have is settled, as before.');
        self::assertSame([
            [0, 2, ''],
            [2, 2, 'Lidarr artists synced: 1 of 1'],
            [2, 2, 'finished Lidarr artists'],
        ], $advances, 'Lidarr albums become complete only after their artist API work finishes.');
        self::assertSame([
            'loading Lidarr artists',
            'syncing Lidarr artists: 0 of 1',
            'merging metadata',
            // The trailing clear is required, not noise: a note is sticky, so a
            // merge that does not clear its label leaves the rest of the phase counting
            // under "merging metadata" long after the merge finished.
            //
            // The per-chunk counter that now sits between these two lines does not appear
            // here because this test mocks MetadataMergeService, so nothing drives the
            // chunk callback. That the callback is passed at all, and what it prints.
            // is pinned in MergeProgressTest, where the merge is driven deliberately.
            '',
        ], $notes);
    }

    /** A failed shared artist fetch withdraws every candidate album's freshness stamp. */
    public function testAFailedArtistFileFetchWithdrawsTheStampOfEveryAlbumItCovered(): void
    {
        $withdrawn = $this->runTwoAlbumArtistWalkWithFileFetch(fileFetchFails: true);

        self::assertSame(
            [[100, 1], [200, 1]],
            $withdrawn,
            'both albums the failed per-artist file fetch covered give their stamp back',
        );
    }

    /** The mirror case: a clean artist file fetch withdraws nothing. */
    public function testACleanArtistFileFetchKeepsEveryAlbumStamp(): void
    {
        self::assertSame([], $this->runTwoAlbumArtistWalkWithFileFetch(fileFetchFails: false));
    }

    /**
     * The per-ALBUM bracket, one level in from the per-artist one above.
     *
     * `ServarrSyncService:1489:MethodCallRemoval` deletes the
     * `withdrawStampIfFetchFailed()` call at the end of the album loop outright. Nothing
     * saw it: the two tests above drive the per-ARTIST bracket, which is a different call
     * on a different line, and a deleted withdrawal has no symptom of its own. The album
     * keeps the fresh stamp `upsertTitle()` just wrote, quick sync selects on that stamp,
     * and the album's `mediamanager_entries` rows are never filled again. Only a Force Update
     * recovers it, which is exactly the runbook entry this bracket exists to close.
     *
     * The failure is scoped to ONE album's track fetch, so the assertion is also that the
     * withdrawal is scoped: its sibling, synced in the same artist pass, keeps its stamp.
     */
    public function testAFailedAlbumTrackFetchWithdrawsOnlyThatAlbumsStamp(): void
    {
        $withdrawn = $this->runTwoAlbumArtistWalkWithFileFetch(
            fileFetchFails: false,
            failTracksForAlbumId: 86589,
        );

        self::assertSame(
            [[200, 1]],
            $withdrawn,
            'only the album whose track fetch failed gives its stamp back',
        );
    }

    /**
     * Reports stamp withdrawals for a shared artist fetch or one album's track fetch.
     * @return list<array{0: int, 1: int}> Title and connection ids per withdrawal.
     */
    private function runTwoAlbumArtistWalkWithFileFetch(bool $fileFetchFails, ?int $failTracksForAlbumId = null): array
    {
        $artistPath = '/srv/library/media/Music/M2M';
        $albumOnePath = $artistPath . '/Shades of Purple (2000)';
        $albumTwoPath = $artistPath . '/The Big Room (2002)';
        $fileOne = $albumOnePath . '/101 - Track.flac';
        $fileTwo = $albumTwoPath . '/101 - Other.flac';

        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, $artistPath, 'http://lidarr.test', 'api-key', 1, 'Lidarr');

        $logger = self::createStub(LoggerInterface::class);
        $contextProcessor = self::createStub(ServarrContextProcessor::class);
        $contextProcessor->method('create')->willReturn($context);

        $titleByFile = [
            PathNormalizer::normalize($fileOne) => 100,
            PathNormalizer::normalize($fileTwo) => 200,
        ];

        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findAllTitles')->willReturn([
            ['id' => 100, 'title_path' => $albumOnePath],
            ['id' => 200, 'title_path' => $albumTwoPath],
        ]);
        $mediaRepository->method('findTitleIdAmongFilePaths')->willReturnCallback(
            static fn(array $paths): Result => Result::successWithInt(
                $titleByFile[PathNormalizer::normalize(Cast::toString($paths[0] ?? ''))] ?? 0,
                '',
                LogLevel::Debug,
            )->withCategory('test'),
        );

        $bulkClient = self::createStub(ServarrBulkClient::class);
        $bulkClient->method('getAllItemsByPath')->willReturn(ServarrCatalog::fromItems([
            PathNormalizer::normalize($artistPath) => [
                'id' => 3095, 'artistName' => 'M2M', 'foreignArtistId' => 'artist-mbid',
                'genres' => [], 'tags' => [], 'qualityProfileId' => 0, 'status' => 'ended',
            ],
        ]));

        $fetchFailures = new ServarrFetchFailureTracker();
        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::once())->method('getTrackFiles')->with($context, 3095)
            ->willReturnCallback(static function () use ($fetchFailures, $fileFetchFails, $fileOne, $fileTwo): array {
                if ($fileFetchFails) {
                    $fetchFailures->recordFailure();
                    return [];
                }
                return [
                    1 => ['id' => 1, 'albumId' => 86588, 'path' => $fileOne],
                    2 => ['id' => 2, 'albumId' => 86589, 'path' => $fileTwo],
                ];
            });

        $albumClient = self::createStub(LidarrAlbumClient::class);
        $albumClient->method('getAlbumsByIds')->willReturn([
            86588 => ['id' => 86588, 'title' => 'Shades of Purple', 'media' => []],
            86589 => ['id' => 86589, 'title' => 'The Big Room', 'media' => []],
        ]);

        // Tracks resolve cleanly unless this run is about the per-album bracket, in which
        // case exactly one album's fetch is the thing that fails.
        $trackClient = self::createStub(LidarrTrackClient::class);
        $trackClient->method('getTracks')->willReturnCallback(
            static function (ServarrContext $context, int $albumId) use ($fetchFailures, $failTracksForAlbumId): array {
                if ($failTracksForAlbumId !== null && $albumId === $failTracksForAlbumId) {
                    $fetchFailures->recordFailure();
                }
                return [];
            },
        );

        $tagClient = self::createStub(ServarrTagClient::class);
        $tagClient->method('getAllTags')->willReturn([]);

        /** @var list<array{0: int, 1: int}> $withdrawn */
        $withdrawn = [];
        $titleRepository = self::createStub(MediaManagerTitleRepository::class);
        $titleRepository->method('release')->willReturn(Result::successWithBool(false));
        $titleRepository->method('heldTitleIds')->willReturn(Result::successWithArray([]));
        $titleRepository->method('holdsTitle')->willReturn(Result::successWithBool(false));
        $titleRepository->method('upsertTitle')->willReturn(Result::success('ok', LogLevel::Debug)->withCategory('test'));
        $titleRepository->method('markTitleSyncIncomplete')->willReturnCallback(
            static function (int $mediaTitleId, int $connectionId) use (&$withdrawn): Result {
                $withdrawn[] = [$mediaTitleId, $connectionId];
                return Result::successWithInt(1);
            },
        );

        $filesClient = $this->createMock(ServarrFilesClient::class);
        $filesClient->expects(self::never())->method('getFiles');
        $filesClient->expects($fileFetchFails ? self::never() : self::once())->method('hydrateFiles')->willReturn([]);

        $mergeService = self::createStub(MetadataMergeService::class);
        $mergeService->method('mergeTitles')->willReturn(Result::success('merged', LogLevel::Debug)->withCategory('test'));

        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $op): mixed => $op());

        $service = ServarrSyncGraph::service(
            $logger,
            $contextProcessor,
            $bulkClient,
            self::createStub(ServarrItemClient::class),
            self::createStub(ServarrLookupClient::class),
            $tagClient,
            self::createStub(SonarrEpisodeClient::class),
            $albumClient,
            $trackClient,
            $trackFileClient,
            $filesClient,
            $mediaRepository,
            $titleRepository,
            $this->probeRepositoryMock(),
            self::createStub(ServarrQualityProfileClient::class),
            $mergeService,
            $transaction,
            new ResultHandler($logger),
            $fetchFailures,
            new LidarrArtistResolver(
                self::recordingFolderRepository(),
                $mediaRepository,
                $trackFileClient,
                $transaction,
                new ResultHandler($logger),
                $logger,
                self::createStub(LidarrAlbumClient::class),
            ),
            self::createStub(ScanExclusionPolicyFactory::class),
            $this->idleCustomFormatClient(),
            self::createStub(ServarrRootFolderRecorder::class),
            self::createStub(ServarrOwedPathSender::class),
            $this->owedReads ?? self::createStub(\App\MediaManager\MediaManagerOwedReads::class),
            self::createConfiguredStub(\App\Library\Identity\AbsoluteEpisodeLinks::class, ['linkTitle' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\MediaManager\SonarrFilePlacer::class, ['place' => \App\Core\Models\Result::successWithArray(['files' => [], 'entries' => []]), 'withAnotherFilesRecord' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\Connections\Servarr\Services\ServarrHistoryLookup::class, ['recentImports' => \App\Connections\Servarr\Models\ServarrHistoryImports::none()]),
            self::createStub(\App\Connections\Servarr\Resolution\ServarrTitlesElsewhere::class),
        );

        $service->syncForce();

        return $withdrawn;
    }

    /**
     * A plain library scan is a gap-fill: it fills in titles that have no Servarr data yet and
     * leaves everything else alone. The Lidarr walk is artist-centric, so it necessarily *reads*
     * an artist's whole set of on-disk albums to run the trackfile->title join, but it must not
     * *write* the ones the caller never asked about. It used to, which is why adding a music
     * library made every plain scan re-sync entire discographies (and drove the field_population
     * counter past 2.1M against a 700k-file library).
     */
    // The trackfile → title join, mutant by mutant
    //
    // Step 2 nominates, step 4 decides, and step 4 is this loop. It is what stops a
    // wrongly nominated artist from writing anything: the join is exact path equality, so
    // a bad candidate matches nothing rather than filing an album under the wrong title.
    // (The exactness itself lives in `MediaManagerSatelliteRepository::findTitleIdAmongFilePaths()`
    // and is pinned in its own test.) Everything the loop decides on top of that.
    // which album ids are valid, which trackfile wins when two name the same album, and
    // what an unmatched path contributes. Was unheld.

    /**
     * The first trackfile to resolve an album is the one that pins it, and a later one for
     * the same album is skipped rather than re-resolved.
     *
     * Kills `ServarrSyncService:1381:LogicalOr` (`$albumId < 1 || isset(…)` → `&&`), which
     * drops the already-seen guard: the LAST trackfile would then win. That is not a
     * cosmetic difference. A multi-disc album whose discs sit in different folders would
     * file under whichever disc Lidarr happened to list last, and the album's metadata
     * would move between runs as Lidarr reordered its response.
     *
     * `:1381:LessThan` (`< 1` → `<= 1`) rides along on the album with id 1: a perfectly
     * valid Lidarr album id that the mutant discards as a sentinel.
     */
    public function testATieBetweenTwoFoldersGoesToTheFirstOneReached(): void
    {
        $join = $this->runArtistWalkCapturingTheAlbumJoin(
            trackFiles: [
                1 => ['id' => 1, 'albumId' => 1, 'path' => '/music/M2M/First/01.flac'],
                2 => ['id' => 2, 'albumId' => 1, 'path' => '/music/M2M/Second/01.flac'],
                // A third file after the second folder, so an album seen twice never stops
                // the join from reaching the albums Lidarr lists after it.
                3 => ['id' => 3, 'albumId' => 2, 'path' => '/music/M2M/Real/01.flac'],
            ],
            titleByPath: [
                '/music/M2M/First/01.flac'  => 100,
                '/music/M2M/Second/01.flac' => 200,
                '/music/M2M/Real/01.flac'   => 300,
            ],
        );

        self::assertSame([1, 2], $join['albumIds'], 'album id 1 is a real album, not a sentinel');
        self::assertSame([1 => 100, 2 => 300], $join['titles']);
        self::assertSame([200 => 100], $join['held'], 'the second folder is answered as held at the first');
    }

    /**
     * Lidarr keeps one album per release group, so `Exploding Head (2010)` and its 2022
     * remaster can share one album. The folder holding most of its track files gets the row.
     */
    public function testAnAlbumInTwoFoldersGoesToTheFolderHoldingMostOfItsTrackFiles(): void
    {
        $join = $this->runArtistWalkCapturingTheAlbumJoin(
            trackFiles: [
                1 => ['id' => 1, 'albumId' => 1, 'path' => '/music/M2M/First/01.flac'],
                2 => ['id' => 2, 'albumId' => 1, 'path' => '/music/M2M/Second/02.flac'],
                3 => ['id' => 3, 'albumId' => 1, 'path' => '/music/M2M/Second/03.flac'],
            ],
            titleByPath: [
                '/music/M2M/First/01.flac'  => 100,
                '/music/M2M/Second/02.flac' => 200,
            ],
        );

        self::assertSame([1 => 200], $join['titles']);
        self::assertSame([100 => 200], $join['held']);
        self::assertSame(2, $join['lookups'], 'one lookup per folder of the album');
    }

    public function testAnAlbumKeepsTheTitleThatAlreadyHoldsIt(): void
    {
        $join = $this->runArtistWalkCapturingTheAlbumJoin(
            trackFiles: [
                1 => ['id' => 1, 'albumId' => 1, 'path' => '/music/M2M/First/01.flac'],
                2 => ['id' => 2, 'albumId' => 1, 'path' => '/music/M2M/Second/02.flac'],
                3 => ['id' => 3, 'albumId' => 1, 'path' => '/music/M2M/Second/03.flac'],
            ],
            titleByPath: [
                '/music/M2M/First/01.flac'  => 100,
                '/music/M2M/Second/02.flac' => 200,
            ],
            holder: 100,
        );

        self::assertSame([1 => 100], $join['titles']);
        self::assertSame([200 => 100], $join['held']);
    }

    /**
     * A trackfile whose path matches no local file contributes nothing at all. No album
     * to fetch, no title to write.
     *
     * Kills `ServarrSyncService:1394:GreaterThan` (`$mediaTitleId > 0` → `>= 0`), which
     * files the miss as a mapping to media_title_id 0, and `:1393:IncrementInteger`, which
     * turns a FAILED lookup into a mapping to media_title_id 1. An album's metadata
     * written onto whatever title happens to hold that id. (`:1393:DecrementInteger`, the
     * `-1` twin, is equivalent: the `> 0` guard on the very next line refuses it either
     * way. Recorded, not chased.)
     */
    public function testATrackFilePathThatResolvesToNothingPinsNoAlbum(): void
    {
        $join = $this->runArtistWalkCapturingTheAlbumJoin(
            trackFiles: [
                1 => ['id' => 1, 'albumId' => 55, 'path' => '/music/M2M/Ghost/01.flac'],
                2 => ['id' => 2, 'albumId' => 66, 'path' => '/music/M2M/Real/01.flac'],
            ],
            titleByPath: ['/music/M2M/Real/01.flac' => 100],
        );

        self::assertSame([66], $join['albumIds'], 'only the album with a matched file is fetched');
        self::assertSame([66 => 100], $join['titles']);
    }

    /**
     * The same claim for a lookup that FAILED rather than returned no match. The two are
     * different Results and only one of them has ever been driven here.
     */
    public function testATrackFileWhoseLookupFailedPinsNoAlbum(): void
    {
        $join = $this->runArtistWalkCapturingTheAlbumJoin(
            trackFiles: [1 => ['id' => 1, 'albumId' => 55, 'path' => '/music/M2M/Real/01.flac']],
            titleByPath: [],
            lookupFails: true,
        );

        self::assertSame([], $join['albumIds']);
        self::assertSame([], $join['titles']);
    }

    /**
     * Runs one Lidarr artist walk and reports what the trackfile→title join produced: the
     * album ids handed to `getAlbumsByIds()`, and the media_title_id each album was
     * written against.
     *
     * @param array<int, array<string, mixed>> $trackFiles keyed by trackfile id
     * @param array<string, int> $titleByPath local path → media_title_id
     * @return array{albumIds: list<int>, titles: array<int, int>, held: array<int, int>, lookups: int}
     */
    private function runArtistWalkCapturingTheAlbumJoin(array $trackFiles, array $titleByPath, bool $lookupFails = false, int $holder = 0): array
    {
        $artistPath = '/music/M2M';
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, $artistPath, 'http://lidarr.test', 'api-key', 1, 'Lidarr');

        $logger = self::createStub(LoggerInterface::class);
        $contextProcessor = self::createStub(ServarrContextProcessor::class);
        $contextProcessor->method('create')->willReturn($context);

        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        // Both album folders are tracked, so neither is filtered out before the join.
        $mediaRepository->method('findAllTitles')->willReturn([
            ['id' => 100, 'title_path' => $artistPath . '/First'],
            ['id' => 200, 'title_path' => $artistPath . '/Second'],
            ['id' => 300, 'title_path' => $artistPath . '/Real'],
            ['id' => 400, 'title_path' => $artistPath . '/Ghost'],
        ]);
        $mediaRepository->method('holdsRetiredFileAmongPaths')->willReturn(Result::successWithBool(false));
        $mediaRepository->method('liveFilesOfTitles')->willReturn(Result::successWithArray([]));
        $lookups = 0;
        $mediaRepository->method('findTitleIdAmongFilePaths')->willReturnCallback(
            static function (array $paths) use ($titleByPath, $lookupFails, &$lookups): Result {
                $lookups++;
                if ($lookupFails) {
                    return Result::databaseFailure('lookup failed')->withCategory('test');
                }

                return Result::successWithInt(
                    $titleByPath[PathNormalizer::normalize(Cast::toString($paths[0] ?? ''))] ?? 0,
                    '',
                    LogLevel::Debug,
                )->withCategory('test');
            },
        );

        $bulkClient = self::createStub(ServarrBulkClient::class);
        $bulkClient->method('getAllItemsByPath')->willReturn(ServarrCatalog::fromItems([
            PathNormalizer::normalize($artistPath) => [
                'id' => 3095, 'artistName' => 'M2M', 'foreignArtistId' => 'artist-mbid',
                'genres' => [], 'tags' => [], 'qualityProfileId' => 0, 'status' => 'ended',
            ],
        ]));

        $trackFileClient = self::createStub(LidarrTrackFileClient::class);
        $trackFileClient->method('getTrackFiles')->willReturn($trackFiles);

        $requestedAlbumIds = [];
        $albumClient = self::createStub(LidarrAlbumClient::class);
        $albumClient->method('getAlbumsByIds')->willReturnCallback(
            static function (ServarrContext $ctx, array $ids) use (&$requestedAlbumIds): array {
                // Narrowed at the boundary: the production signature is list<int>.
                $albumIds = array_values(array_map(Cast::toInt(...), $ids));
                $requestedAlbumIds = $albumIds;
                $albums = [];
                foreach ($albumIds as $id) {
                    $albums[$id] = ['id' => $id, 'title' => 'Album ' . $id, 'media' => []];
                }

                return $albums;
            },
        );

        $trackClient = self::createStub(LidarrTrackClient::class);
        $trackClient->method('getTracks')->willReturn([]);

        $tagClient = self::createStub(ServarrTagClient::class);
        $tagClient->method('getAllTags')->willReturn([]);

        /** @var array<int, int> $titles */
        $titles = [];
        $titleRepository = self::createStub(MediaManagerTitleRepository::class);
        $titleRepository->method('release')->willReturn(Result::successWithBool(false));
        $titleRepository->method('heldTitleIds')->willReturn(Result::successWithArray([]));
        $titleRepository->method('holdsTitle')->willReturn(Result::successWithBool(false));
        $titleRepository->method('findHolderAmong')->willReturn(Result::successWithInt($holder));
        $titleRepository->method('upsertTitle')->willReturnCallback(
            /** @param array<string, mixed> $data */
            static function (int $mediaTitleId, int $connectionId, array $data) use (&$titles): Result {
                $titles[Cast::toInt($data['remote_id'] ?? null)] = $mediaTitleId;
                return Result::success('ok', LogLevel::Debug)->withCategory('test');
            },
        );

        $filesClient = self::createStub(ServarrFilesClient::class);
        $filesClient->method('getFiles')->willReturn([]);

        $mergeService = self::createStub(MetadataMergeService::class);
        $mergeService->method('mergeTitles')->willReturn(Result::success('merged', LogLevel::Debug)->withCategory('test'));

        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $op): mixed => $op());

        /** @var array<int, int> $held */
        $held = [];
        $probeRepository = self::createStub(MediaManagerTitleAbsenceRepository::class);
        $probeRepository->method('recordUnmatched')->willReturn(Result::success());
        $probeRepository->method('forget')->willReturn(Result::success());
        $probeRepository->method('recordHeldElsewhere')->willReturnCallback(
            /** @param array<int, int> $holders */
            static function (array $holders) use (&$held): Result {
                foreach ($holders as $titleId => $holderId) {
                    $held[Cast::toInt($titleId)] = Cast::toInt($holderId);
                }
                return Result::success();
            },
        );

        $service = ServarrSyncGraph::service(
            $logger,
            $contextProcessor,
            $bulkClient,
            self::createStub(ServarrItemClient::class),
            self::createStub(ServarrLookupClient::class),
            $tagClient,
            self::createStub(SonarrEpisodeClient::class),
            $albumClient,
            $trackClient,
            $trackFileClient,
            $filesClient,
            $mediaRepository,
            $titleRepository,
            $probeRepository,
            self::createStub(ServarrQualityProfileClient::class),
            $mergeService,
            $transaction,
            new ResultHandler($logger),
            new ServarrFetchFailureTracker(),
            new LidarrArtistResolver(
                self::recordingFolderRepository(),
                $mediaRepository,
                $trackFileClient,
                $transaction,
                new ResultHandler($logger),
                $logger,
                self::createStub(LidarrAlbumClient::class),
            ),
            self::createStub(ScanExclusionPolicyFactory::class),
            $this->idleCustomFormatClient(),
            self::createStub(ServarrRootFolderRecorder::class),
            self::createStub(ServarrOwedPathSender::class),
            $this->owedReads ?? self::createStub(\App\MediaManager\MediaManagerOwedReads::class),
            self::createConfiguredStub(\App\Library\Identity\AbsoluteEpisodeLinks::class, ['linkTitle' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\MediaManager\SonarrFilePlacer::class, ['place' => \App\Core\Models\Result::successWithArray(['files' => [], 'entries' => []]), 'withAnotherFilesRecord' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\Connections\Servarr\Services\ServarrHistoryLookup::class, ['recentImports' => \App\Connections\Servarr\Models\ServarrHistoryImports::none()]),
            self::createStub(\App\Connections\Servarr\Resolution\ServarrTitlesElsewhere::class),
        );

        $service->syncForce();

        return ['albumIds' => $requestedAlbumIds, 'titles' => $titles, 'held' => $held, 'lookups' => $lookups];
    }

    public function testQuickSyncWritesOnlyTheAlbumTitlesItWasGiven(): void
    {
        $artistPath = '/srv/library/media/Music/M2M';
        $needsSyncPath = $artistPath . '/Shades of Purple (2000)';
        $alreadySyncedPath = $artistPath . '/The Big Room (2002)';
        $needsSyncFile = $needsSyncPath . '/101 - New.flac';
        $alreadySyncedFile = $alreadySyncedPath . '/101 - Old.flac';

        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, $artistPath, 'http://lidarr.test', 'api-key', 1, 'Lidarr');

        $logger = self::createStub(LoggerInterface::class);
        $contextProcessor = self::createStub(ServarrContextProcessor::class);
        $contextProcessor->method('create')->willReturn($context);

        $mediaRepository = $this->createMock(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        // A quick pass that wrote an album title recounts its connection too.
        $mediaRepository->expects(self::once())->method('refreshMediaTagTitleCounts')->with(1)
            ->willReturn(Result::successWithInt(0));
        // Quick mode: only the never-synced album title is handed to the walk.
        $mediaRepository->method('findTitlesNeedingSync')->willReturn([
            ['id' => 100, 'title_path' => $needsSyncPath],
        ]);
        // Both albums' files still resolve. The artist's whole on-disk catalog is visible.
        $mediaRepository->method('findTitleIdAmongFilePaths')->willReturnCallback(
            static function (array $paths): Result {
                $normalized = PathNormalizer::normalize(Cast::toString($paths[0] ?? ''));
                $id = match (true) {
                    str_contains($normalized, 'Shades of Purple') => 100,
                    str_contains($normalized, 'The Big Room') => 200,
                    default => 0,
                };
                return Result::successWithInt($id, '', LogLevel::Debug)->withCategory('test');
            },
        );
        $mediaRepository->method('findVolumeId')->willReturn(0);

        $cacheLifecycle = [];
        $bulkClient = $this->createMock(ServarrBulkClient::class);
        $bulkClient->expects(self::once())->method('getAllItemsByPath')
            ->willReturnCallback(static function () use (&$cacheLifecycle, $artistPath): ServarrCatalog {
                $cacheLifecycle[] = 'load Lidarr';
                return ServarrCatalog::fromItems([
                    PathNormalizer::normalize($artistPath) => [
                        'id' => 3095, 'artistName' => 'M2M', 'foreignArtistId' => 'artist-mbid',
                        'qualityProfileId' => 0, 'statistics' => ['totalTrackCount' => 60],
                    ],
                ]);
            });
        $bulkClient->expects(self::exactly(2))->method('clearCache')
            ->willReturnCallback(static function () use (&$cacheLifecycle): void {
                $cacheLifecycle[] = 'clear';
            });

        $trackFileClient = $this->createMock(LidarrTrackFileClient::class);
        $trackFileClient->expects(self::atLeastOnce())->method('getTrackFiles')->with($context, 3095)->willReturn([
            1 => ['id' => 1, 'albumId' => 86588, 'path' => $needsSyncFile],
            2 => ['id' => 2, 'albumId' => 86589, 'path' => $alreadySyncedFile],
        ]);

        // The scope filter runs BEFORE the album fetch, so the already-synced album is never
        // even requested from Lidarr.
        $albumClient = $this->createMock(LidarrAlbumClient::class);
        $albumClient->expects(self::once())->method('getAlbumsByIds')->with($context, [86588])->willReturn([
            86588 => ['id' => 86588, 'title' => 'Shades of Purple', 'albumType' => 'Album', 'media' => []],
        ]);

        $trackClient = self::createStub(LidarrTrackClient::class);
        $trackClient->method('getTracks')->willReturn([]);

        $tagClient = self::createStub(ServarrTagClient::class);
        $tagClient->method('getAllTags')->willReturn([]);

        // Exactly one satellite write: the title the caller actually asked for.
        $titleRepository = $this->createMock(MediaManagerTitleRepository::class);
        $titleRepository->method('release')->willReturn(Result::successWithBool(false));
        $titleRepository->method('heldTitleIds')->willReturn(Result::successWithArray([]));
        $titleRepository->method('holdsTitle')->willReturn(Result::successWithBool(false));
        $titleRepository->expects(self::once())->method('upsertTitle')
            ->with(100, 1, self::anything(), self::anything())
            ->willReturn(Result::success('ok', LogLevel::Debug)->withCategory('test'));

        $filesClient = self::createStub(ServarrFilesClient::class);
        $filesClient->method('getFiles')->willReturn([]);

        $mergeService = $this->createMock(MetadataMergeService::class);
        $mergeService->expects(self::once())->method('mergeTitles')->with([100])
            ->willReturn(Result::success('merged', LogLevel::Debug)->withCategory('test'));

        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $op): mixed => $op());

        $stats = $this->serviceWith(
            $logger,
            $contextProcessor,
            $bulkClient,
            $tagClient,
            $albumClient,
            $trackClient,
            $trackFileClient,
            $filesClient,
            $mediaRepository,
            $titleRepository,
            $mergeService,
            $transaction,
        )->syncQuick('lidarr');

        self::assertSame(1, $stats->getUpdated(), 'only the requested album title is written');
        self::assertSame([100], $stats->getUpdatedTitleIds());
        self::assertSame(['clear', 'load Lidarr', 'clear'], $cacheLifecycle);
    }

    // Which pass reads the Lidarr artist folder cache
    //
    // A plain scan is a first fill. It reads the artist folder cache, so an album by a known
    // artist resolves for free, and the resolver probes only the artists without a probe
    // within the TTL, so an answered album is never asked about again. A Scan & Update is
    // the refresh, so it bypasses the cache and probes again. The one flag between the two
    // is `bypassCache: !$restrictToRequestedTitles` at the single call site
    // (docs/LIBRARY_SCAN_CONTRACT.md "Tier T3 of the Lidarr artist resolver").
    //
    // LidarrArtistResolverTest covers the resolver honoring the flag. What is pinned here is
    // the half that decides it.

    public function testEveryFirstFillEntryPointReadsTheArtistFolderCache(): void
    {
        $artistFolder = '/srv/library/media/Music/M2M';

        $firstFills = [
            'a plain library scan'
                => static fn(ServarrSyncService $s): mixed => $s->syncQuick('lidarr'),
            'a plain library scan over the titles it changed'
                => static fn(ServarrSyncService $s): mixed => $s->syncChangedTitles('lidarr', [$artistFolder . '/Album']),
            // The owed read pass re-reaches titles an interrupted scan never read. It is still a
            // first fill: it fills the hole that scan left, it does not widen the work.
            'the owed read pass'
                => static fn(ServarrSyncService $s): mixed => $s->syncOwedTitles('lidarr', ScanFence::everyLibrary()),
        ];
        $this->owedReads = $this->owedReadsDue([$artistFolder . '/Shades of Purple (2000)']);

        foreach ($firstFills as $label => $invoke) {
            self::assertFalse(
                $this->captureLidarrResolveRequest($invoke),
                $label . ' must read the artist folder cache, so an album by a known artist '
                . 'resolves for free and an artist that answered within the TTL is not asked again.',
            );
        }
    }

    public function testOnlyAScanAndUpdateBypassesTheArtistFolderCache(): void
    {
        $artistFolder = '/srv/library/media/Music/M2M';

        $forcePasses = [
            'Scan & Update'
                => static fn(ServarrSyncService $s): mixed => $s->syncForce(),
            'Scan & Update scoped to directories'
                => static fn(ServarrSyncService $s): mixed => $s->syncForceForDirectories('lidarr', [$artistFolder]),
        ];

        foreach ($forcePasses as $label => $invoke) {
            self::assertTrue(
                $this->captureLidarrResolveRequest($invoke),
                $label . ' is the refresh, so it probes again rather than trusting a cached answer.',
            );
        }
    }

    /**
     * Runs one Lidarr artist walk against a spy resolver and reports whether the service
     * asked it to bypass the artist folder cache. It asserts on the request, not on any
     * resolved outcome: the flag is the contract between the two, and the resolver's own
     * behavior is tested elsewhere.
     *
     * @param callable(ServarrSyncService): mixed $invoke The entry point under test.
     */
    private function captureLidarrResolveRequest(callable $invoke): bool
    {
        $artistPath = '/srv/library/media/Music/M2M';
        $albumPath = $artistPath . '/Shades of Purple (2000)';

        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, $artistPath, 'http://lidarr.test', 'api-key', 1, 'Lidarr');

        $logger = self::createStub(LoggerInterface::class);
        $contextProcessor = self::createStub(ServarrContextProcessor::class);
        $contextProcessor->method('create')->willReturn($context);
        $contextProcessor->method('coveredLibraryPaths')->willReturn(['/srv/library/media/Music']);

        // One album title, whichever ledger the entry point happens to read.
        $titleRow = ['id' => 100, 'title_path' => $albumPath];
        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findTitlesNeedingSync')->willReturn([$titleRow]);
        $mediaRepository->method('findTitlesAtPaths')->willReturn([$titleRow]);
        $mediaRepository->method('findAllTitles')->willReturn([$titleRow]);
        $mediaRepository->method('findVolumeId')->willReturn(0);

        $bulkClient = self::createStub(ServarrBulkClient::class);
        $bulkClient->method('getAllItemsByPath')->willReturn(ServarrCatalog::fromItems([
            PathNormalizer::normalize($artistPath) => [
                'id' => 3095, 'artistName' => 'M2M', 'foreignArtistId' => 'artist-mbid',
                'qualityProfileId' => 0, 'statistics' => ['totalTrackCount' => 60],
            ],
        ]));

        $tagClient = self::createStub(ServarrTagClient::class);
        $tagClient->method('getAllTags')->willReturn([]);

        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $op): mixed => $op());

        $titleRepository = self::createStub(MediaManagerTitleRepository::class);

        $titleRepository->method('release')->willReturn(Result::successWithBool(false));
        $titleRepository->method('heldTitleIds')->willReturn(Result::successWithArray([]));
        $titleRepository->method('holdsTitle')->willReturn(Result::successWithBool(false));
        $titleRepository->method('upsertTitle')->willReturn(Result::success('ok', LogLevel::Debug)->withCategory('test'));

        $mergeService = self::createStub(MetadataMergeService::class);
        $mergeService->method('mergeTitles')->willReturn(Result::success('merged', LogLevel::Debug)->withCategory('test'));

        $bypassed = null;
        $resolver = $this->createMock(LidarrArtistResolver::class);
        // Reporting the album unplaced is harmless for every pass. Nothing below this line
        // depends on the outcome.
        $resolver->expects(self::once())->method('resolve')->willReturnCallback(
            static function (
                ServarrContext        $_context,
                ServarrCatalog        $_artistMap,
                array                 $_titles,
                bool                  $bypassCache,
            ) use (&$bypassed): array {
                $bypassed = $bypassCache;
                return ['byArtist' => [], 'unresolvedTitleIds' => [100], 'unansweredTitleIds' => [100]];
            },
        );

        $invoke($this->serviceWith(
            $logger,
            $contextProcessor,
            $bulkClient,
            $tagClient,
            self::createStub(LidarrAlbumClient::class),
            self::createStub(LidarrTrackClient::class),
            self::createStub(LidarrTrackFileClient::class),
            self::createStub(ServarrFilesClient::class),
            $mediaRepository,
            $titleRepository,
            $mergeService,
            $transaction,
            $resolver,
        ));

        if ($bypassed === null) {
            self::fail('The walk never reached the Lidarr artist resolver, so it proved nothing.');
        }

        return $bypassed;
    }

    /**
     * The artist-wide track pull is a threshold, not a default. `GET /track?artistId=` returns
     * the artist's whole *known* discography. A win at 110 tracks, 62 MB / 62 s for a classical
     * composer with 123,844 known tracks against 199 files on disk. The guard reads the artist's
     * `statistics.totalTrackCount`, which the bulk artist map already carries.
     */
    public function testArtistWideTrackPullIsSkippedWhenTheKnownDiscographyIsHuge(): void
    {
        $trackClient = $this->createMock(LidarrTrackClient::class);
        // Over the ceiling => no bulk warm, and each matched album is fetched on its own.
        $trackClient->expects(self::never())->method('warmArtistCache');
        $trackClient->expects(self::exactly(3))->method('getTracks')->willReturn([]);

        $this->runThreeAlbumArtistWalk($trackClient, SettingsRegistry::LIDARR_TRACK_BULK_MAX_KNOWN_TRACKS + 1);
    }

    public function testArtistWideTrackPullReplacesPerAlbumFetchesForAnOrdinaryArtist(): void
    {
        $trackClient = $this->createMock(LidarrTrackClient::class);
        // Under the ceiling and at/over the album floor => one call, and getTracks() then reads
        // the warmed per-album cache rather than issuing three more requests.
        $trackClient->expects(self::once())->method('warmArtistCache')
            ->with(self::anything(), 3095, [86588, 86589, 86590])
            ->willReturn(true);
        $trackClient->method('getTracks')->willReturn([]);

        $this->runThreeAlbumArtistWalk($trackClient, 110);
    }

    /**
     * Drives a force sync of one artist holding three matched albums, with the artist's known
     * track count as the only variable. The seam the bulk-vs-per-album threshold reads.
     */
    private function runThreeAlbumArtistWalk(LidarrTrackClient $trackClient, int $knownTrackCount): void
    {
        $artistPath = '/srv/library/media/Music/M2M';
        $albumIds = [86588, 86589, 86590];

        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, $artistPath, 'http://lidarr.test', 'api-key', 1, 'Lidarr');

        $logger = self::createStub(LoggerInterface::class);
        $contextProcessor = self::createStub(ServarrContextProcessor::class);
        $contextProcessor->method('create')->willReturn($context);

        $titles = [];
        $trackFiles = [];
        $albums = [];
        foreach ($albumIds as $i => $albumId) {
            $titleId = 100 + $i;
            $titles[] = ['id' => $titleId, 'title_path' => $artistPath . '/Album ' . $i];
            $trackFiles[$i] = ['id' => $i, 'albumId' => $albumId, 'path' => $artistPath . '/Album ' . $i . '/1.flac'];
            $albums[$albumId] = ['id' => $albumId, 'title' => 'Album ' . $i, 'albumType' => 'Album', 'media' => []];
        }

        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findAllTitles')->willReturn($titles);
        $mediaRepository->method('findTitleIdAmongFilePaths')->willReturnCallback(
            static function (array $paths): Result {
                preg_match('/Album (\d)/', Cast::toString($paths[0] ?? ''), $m);
                return Result::successWithInt($m === [] ? 0 : 100 + (int) $m[1], '', LogLevel::Debug)->withCategory('test');
            },
        );
        $mediaRepository->method('findVolumeId')->willReturn(0);

        $bulkClient = self::createStub(ServarrBulkClient::class);
        $bulkClient->method('getAllItemsByPath')->willReturn(ServarrCatalog::fromItems([
            PathNormalizer::normalize($artistPath) => [
                'id' => 3095, 'artistName' => 'M2M', 'qualityProfileId' => 0,
                'statistics' => ['totalTrackCount' => $knownTrackCount],
            ],
        ]));

        $trackFileClient = self::createStub(LidarrTrackFileClient::class);
        $trackFileClient->method('getTrackFiles')->willReturn($trackFiles);

        $albumClient = self::createStub(LidarrAlbumClient::class);
        $albumClient->method('getAlbumsByIds')->willReturn($albums);

        $tagClient = self::createStub(ServarrTagClient::class);
        $tagClient->method('getAllTags')->willReturn([]);

        $titleRepository = self::createStub(MediaManagerTitleRepository::class);

        $titleRepository->method('release')->willReturn(Result::successWithBool(false));
        $titleRepository->method('heldTitleIds')->willReturn(Result::successWithArray([]));
        $titleRepository->method('holdsTitle')->willReturn(Result::successWithBool(false));
        $titleRepository->method('upsertTitle')->willReturn(Result::success('ok', LogLevel::Debug)->withCategory('test'));

        $filesClient = self::createStub(ServarrFilesClient::class);
        $filesClient->method('getFiles')->willReturn([]);

        $mergeService = self::createStub(MetadataMergeService::class);
        $mergeService->method('mergeTitles')->willReturn(Result::success('merged', LogLevel::Debug)->withCategory('test'));

        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $op): mixed => $op());

        $this->serviceWith(
            $logger,
            $contextProcessor,
            $bulkClient,
            $tagClient,
            $albumClient,
            $trackClient,
            $trackFileClient,
            $filesClient,
            $mediaRepository,
            $titleRepository,
            $mergeService,
            $transaction,
        )->syncForce();
    }

    /**
     * A title nominated under two artists must be written once and counted once.
     *
     * Both artists genuinely own files in the shared folder (a Picard collaboration folder),
     * so both buckets reach the same media_title, but mediamanager_titles holds one row per
     * (media_title_id, connection_id). Before the candidate-set design this could not happen;
     * now it can, and the guard is what keeps `updated` honest and the write idempotent.
     */
    /**
     * A failed album write counts failed, and must NOT also count skipped.
     *
     * The one-pass skip accounting decides "skipped" as "nothing wrote this title", which a
     * failed write also satisfies; without the failed-title exclusion the same title lands
     * in both columns and the run summary over-reports by one.
     */
    public function testAFailedAlbumWriteIsNotAlsoCountedSkipped(): void
    {
        $artistPath = '/srv/library/media/Music/M2M';
        $titlePath = $artistPath . '/Shades of Purple (2000)';

        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, $artistPath, 'http://lidarr.test', 'api-key', 1, 'Lidarr');

        $logger = self::createStub(LoggerInterface::class);
        $contextProcessor = self::createStub(ServarrContextProcessor::class);
        $contextProcessor->method('create')->willReturn($context);

        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findAllTitles')->willReturn([
            ['id' => 100, 'title_path' => $titlePath, 'musicbrainz_artist_id' => null],
        ]);
        $mediaRepository->method('findTitleIdAmongFilePaths')
            ->willReturn(Result::successWithInt(100, '', LogLevel::Debug)->withCategory('test'));

        $bulkClient = self::createStub(ServarrBulkClient::class);
        $bulkClient->method('getAllItemsByPath')->willReturn(ServarrCatalog::fromItems([
            PathNormalizer::normalize($artistPath) => [
                'id' => 3095, 'artistName' => 'M2M', 'path' => $artistPath, 'qualityProfileId' => 0,
                'statistics' => ['trackFileCount' => 1, 'totalTrackCount' => 1],
            ],
        ]));

        $trackFileClient = self::createStub(LidarrTrackFileClient::class);
        $trackFileClient->method('getTrackFiles')->willReturn([
            1 => ['id' => 1, 'albumId' => 86588, 'path' => $titlePath . '/01.flac'],
        ]);

        $albumClient = self::createStub(LidarrAlbumClient::class);
        $albumClient->method('getAlbumsByIds')->willReturn([
            86588 => ['id' => 86588, 'title' => 'Shades of Purple', 'albumType' => 'Album', 'media' => []],
        ]);

        $trackClient = self::createStub(LidarrTrackClient::class);
        $trackClient->method('getTracks')->willReturn([]);

        $tagClient = self::createStub(ServarrTagClient::class);
        $tagClient->method('getAllTags')->willReturn([]);

        $titleRepository = self::createStub(MediaManagerTitleRepository::class);

        $titleRepository->method('release')->willReturn(Result::successWithBool(false));
        $titleRepository->method('heldTitleIds')->willReturn(Result::successWithArray([]));
        $titleRepository->method('holdsTitle')->willReturn(Result::successWithBool(false));
        $titleRepository->method('upsertTitle')
            ->willReturn(Result::databaseFailure('write failed')->withCategory('test'));

        $filesClient = self::createStub(ServarrFilesClient::class);
        $filesClient->method('getFiles')->willReturn([]);

        $mergeService = $this->createMock(MetadataMergeService::class);
        $mergeService->expects(self::never())->method('mergeTitles');

        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $op): mixed => $op());

        $stats = $this->serviceWith(
            $logger,
            $contextProcessor,
            $bulkClient,
            $tagClient,
            $albumClient,
            $trackClient,
            $trackFileClient,
            $filesClient,
            $mediaRepository,
            $titleRepository,
            $mergeService,
            $transaction,
        )->syncForce();

        self::assertSame(1, $stats->getFailed());
        self::assertSame(0, $stats->getSkipped(), 'a failed title must not also count skipped');
        self::assertSame(0, $stats->getUpdated());
    }

    public function testATitleNominatedUnderTwoArtistsIsWrittenAndCountedOnce(): void
    {
        $folder = '/srv/library/media/Music/Above & Beyond';
        $titlePath = $folder . '/Group Therapy (2011)';
        $filePath = $titlePath . '/01.flac';

        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, $folder, 'http://lidarr.test', 'api-key', 1, 'Lidarr');

        $logger = self::createStub(LoggerInterface::class);
        $contextProcessor = self::createStub(ServarrContextProcessor::class);
        $contextProcessor->method('create')->willReturn($context);

        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findAllTitles')->willReturn([
            ['id' => 100, 'title_path' => $titlePath, 'musicbrainz_artist_id' => 'ab-mbid'],
        ]);
        $mediaRepository->method('findTitleIdAmongFilePaths')
            ->willReturn(Result::successWithInt(100, '', LogLevel::Debug)->withCategory('test'));
        $mediaRepository->method('findVolumeId')->willReturn(0);

        // Two artists, neither at the titles' folder: one matched by MBID, one by the probe.
        $bulkClient = self::createStub(ServarrBulkClient::class);
        $bulkClient->method('getAllItemsByPath')->willReturn(ServarrCatalog::fromItems([
            '/srv/library/media/Music/Above and Beyond' => [
                'id' => 11, 'artistName' => 'Above & Beyond', 'path' => '/srv/library/media/Music/Above and Beyond',
                'foreignArtistId' => 'ab-mbid', 'qualityProfileId' => 0,
                'statistics' => ['trackFileCount' => 5, 'totalTrackCount' => 5],
            ],
            '/srv/library/media/Music/tyDi' => [
                'id' => 22, 'artistName' => 'tyDi', 'path' => '/srv/library/media/Music/tyDi',
                'foreignArtistId' => 'tydi-mbid', 'qualityProfileId' => 0,
                'statistics' => ['trackFileCount' => 5, 'totalTrackCount' => 5],
            ],
        ]));

        // Both artists report a track file under the shared folder, so both buckets reach 100.
        $trackFileClient = self::createStub(LidarrTrackFileClient::class);
        $trackFileClient->method('getTrackFiles')->willReturn([
            1 => ['id' => 1, 'albumId' => 500, 'path' => $filePath],
        ]);

        $albumClient = self::createStub(LidarrAlbumClient::class);
        $albumClient->method('getAlbumsByIds')->willReturn([
            500 => ['id' => 500, 'title' => 'Group Therapy', 'albumType' => 'Album', 'media' => []],
        ]);

        $trackClient = self::createStub(LidarrTrackClient::class);
        $trackClient->method('getTracks')->willReturn([]);

        $tagClient = self::createStub(ServarrTagClient::class);
        $tagClient->method('getAllTags')->willReturn([]);

        $titleRepository = $this->createMock(MediaManagerTitleRepository::class);

        $titleRepository->method('release')->willReturn(Result::successWithBool(false));
        $titleRepository->method('heldTitleIds')->willReturn(Result::successWithArray([]));
        $titleRepository->method('holdsTitle')->willReturn(Result::successWithBool(false));
        $titleRepository->expects(self::once())->method('upsertTitle')
            ->willReturn(Result::success('ok', LogLevel::Debug)->withCategory('test'));

        $filesClient = self::createStub(ServarrFilesClient::class);
        $filesClient->method('getFiles')->willReturn([]);

        $mergeService = self::createStub(MetadataMergeService::class);
        $mergeService->method('mergeTitles')->willReturn(Result::success('merged', LogLevel::Debug)->withCategory('test'));

        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $op): mixed => $op());

        $stats = $this->serviceWith(
            $logger,
            $contextProcessor,
            $bulkClient,
            $tagClient,
            $albumClient,
            $trackClient,
            $trackFileClient,
            $filesClient,
            $mediaRepository,
            $titleRepository,
            $mergeService,
            $transaction,
        )->syncForce();

        self::assertSame(1, $stats->getUpdated(), 'counted once despite two nominating artists');
        self::assertSame(0, $stats->getSkipped(), 'and never also counted skipped');
        self::assertSame([100], $stats->getUpdatedTitleIds());
    }

    /**
     * A part of the sync built without its constructor, holding only a logger, for a test of a
     * mapping that reads nothing else.
     *
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private static function withoutConstructor(string $class): object
    {
        $part = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($class, 'logger'))->setValue($part, self::createStub(LoggerInterface::class));

        return $part;
    }

    /**
     * Wires a ServarrSyncService whose non-Lidarr collaborators are all inert mocks.
     *
     * $resolver overrides the real artist resolver. Pass one only to observe how the
     * *service* calls it. The walks below deliberately use the real thing.
     */
    private function serviceWith(
        LoggerInterface $logger,
        ServarrContextProcessor $contextProcessor,
        ServarrBulkClient $bulkClient,
        ServarrTagClient $tagClient,
        LidarrAlbumClient $albumClient,
        LidarrTrackClient $trackClient,
        LidarrTrackFileClient $trackFileClient,
        ServarrFilesClient $filesClient,
        MediaManagerSatelliteRepository $mediaRepository,
        MediaManagerTitleRepository $titleRepository,
        MetadataMergeService $mergeService,
        MediaWriteTransaction $transaction,
        ?LidarrArtistResolver $resolver = null,
        ?ServarrFetchFailureTracker $failures = null,
        ?\App\Connections\Registry\ConnectionRunWatch $runWatch = null,
    ): ServarrSyncService {
        // A REAL resolver over mocked collaborators, deliberately: these walks all use an
        // artist whose Lidarr `path` equals the titles' parent folder, so they exercise the
        // path tier end-to-end and stay a regression check on it. Its folder-cache mock
        // answers nothing, which is the correct "never probed" state for a path-matched run.
        $resolver ??= new LidarrArtistResolver(
            self::recordingFolderRepository(),
            $mediaRepository,
            $trackFileClient,
            $transaction,
            new ResultHandler($logger),
            $logger,
            self::createStub(LidarrAlbumClient::class),
        );

        return ServarrSyncGraph::service(
            $logger,
            $contextProcessor,
            $bulkClient,
            self::createStub(ServarrItemClient::class),
            self::createStub(ServarrLookupClient::class),
            $tagClient,
            self::createStub(SonarrEpisodeClient::class),
            $albumClient,
            $trackClient,
            $trackFileClient,
            $filesClient,
            $mediaRepository,
            $titleRepository,
            $this->probeRepositoryMock(),
            self::createStub(ServarrQualityProfileClient::class),
            $mergeService,
            $transaction,
            new ResultHandler($logger),
            $failures ?? new ServarrFetchFailureTracker(),
            $resolver,
            self::createStub(ScanExclusionPolicyFactory::class),
            $this->idleCustomFormatClient(),
            self::createStub(ServarrRootFolderRecorder::class),
            self::createStub(ServarrOwedPathSender::class),
            $this->owedReads ?? self::createStub(\App\MediaManager\MediaManagerOwedReads::class),
            self::createConfiguredStub(\App\Library\Identity\AbsoluteEpisodeLinks::class, ['linkTitle' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\MediaManager\SonarrFilePlacer::class, ['place' => \App\Core\Models\Result::successWithArray(['files' => [], 'entries' => []]), 'withAnotherFilesRecord' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\Connections\Servarr\Services\ServarrHistoryLookup::class, ['recentImports' => \App\Connections\Servarr\Models\ServarrHistoryImports::none()]),
            self::createStub(\App\Connections\Servarr\Resolution\ServarrTitlesElsewhere::class),
            null,
            $runWatch,
        );
    }

    // "Probed, no match" ledger (V58ServarrTitleProbes)
    //
    // A plain scan's gap-fill asks for titles with no freshness stamp, which cannot tell
    // "never asked" (a scan interrupted before its Servarr phase) from "asked, and no *arr
    // has it". Recording the second case is what lets an owed read retire on the answer
    // instead of re-probing unmatchable titles forever.

    public function testATitleTheServiceHasNoItemForIsRecordedAsProbed(): void
    {
        $path = '/library/Movies/Not In Radarr (2026)';
        $probeRepository = $this->createMock(MediaManagerTitleAbsenceRepository::class);
        $probeRepository->method('forget')->willReturn(Result::success());
        $probeRepository->expects(self::once())
            ->method('recordUnmatched')
            ->with([42], self::isString())
            ->willReturn(Result::success());

        // Radarr answered; it simply has nothing at this path, and nothing failed.
        $this->runQuickSyncForUnmatchedTitle($path, $probeRepository, new ServarrFetchFailureTracker());
    }

    public function testATitleIsNotRecordedAsProbedWhenTheLookupFailed(): void
    {
        // The test that matters most here. A row written because Radarr was DOWN would
        // mark the title "already asked" and retire its owed read for good.
        // an outage silently converted into missing data forever, strictly worse than the
        // gap the probe table exists to close.
        $path = '/library/Movies/Radarr Is Down (2026)';
        $probeRepository = $this->createMock(MediaManagerTitleAbsenceRepository::class);
        $probeRepository->method('forget')->willReturn(Result::success());
        $probeRepository->expects(self::never())->method('recordUnmatched');

        $this->runQuickSyncForUnmatchedTitle(
            $path,
            $probeRepository,
            new ServarrFetchFailureTracker(),
            failDuringLookup: true,
        );
    }

    /** The scan sync serves the module's own types, so the registry keys it by each of them. */
    public function testItServesTheTypesItsModuleDeclares(): void
    {
        $service = (new \ReflectionClass(ServarrSyncService::class))->newInstanceWithoutConstructor();

        self::assertSame(['radarr', 'sonarr', 'lidarr'], $service->types());
    }

    /** A quick pass limited to one type leaves a title of another type to that type's pass. */
    public function testAQuickPassLimitedToOneTypeLeavesATitleOfAnotherTypeAlone(): void
    {
        $path = '/library/Movies/Example (2026) {tmdb-123}';
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, $path, 'http://radarr.test', 'api-key', 1, 'Radarr');

        $contextProcessor = self::createStub(ServarrContextProcessor::class);
        $contextProcessor->method('create')->willReturn($context);

        $bulkClient = $this->createMock(ServarrBulkClient::class);
        $bulkClient->expects(self::never())->method('getAllItemsByPath');

        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findTitlesNeedingSync')->willReturn([$this->unmatchedTitleRow(42, $path)]);

        $stats = $this->makeProbeService(
            $contextProcessor,
            $bulkClient,
            $mediaRepository,
            self::createStub(MediaManagerTitleAbsenceRepository::class),
            new ServarrFetchFailureTracker(),
        )->syncQuick('sonarr');

        self::assertSame(0, $stats->getUpdated() + $stats->getUnchanged() + $stats->getFailed());
    }

    public function testAMatchedTitleHasAnyStaleProbeRowForgotten(): void
    {
        // It now carries a freshness stamp, so an "unmatched" row beside it is a lie that
        // would keep it out of a later sweep's sight.
        $path = '/library/Movies/Example (2026) {tmdb-123}';
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, $path, 'http://radarr.test', 'api-key', 1, 'Radarr');

        $apiItem = [
            'id' => 7, 'title' => 'Example', 'releaseDate' => '2026-01-01', 'year' => 2026,
            'originalLanguage' => ['name' => 'English'], 'status' => 'released', 'runtime' => 90,
            'tmdbId' => 123, 'imdbId' => 'tt123', 'titleSlug' => 'example-123', 'tags' => [], 'genres' => [],
        ];

        $contextProcessor = $this->createMock(ServarrContextProcessor::class);
        $contextProcessor->expects(self::atLeastOnce())->method('create')->with($path)->willReturn($context);

        $bulkClient = self::createStub(ServarrBulkClient::class);
        $bulkClient->method('getAllItemsByPath')->willReturn(ServarrCatalog::fromItems([PathNormalizer::normalize($path) => $apiItem]));

        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findTitlesNeedingSync')->willReturn([$this->unmatchedTitleRow(42, $path)]);

        $probeRepository = $this->createMock(MediaManagerTitleAbsenceRepository::class);
        $probeRepository->expects(self::never())->method('recordUnmatched');
        $probeRepository->expects(self::once())
            ->method('forget')
            ->with(self::callback(static fn(array $ids): bool => in_array(42, $ids, true)))
            ->willReturn(Result::success());

        $this->makeProbeService(
            $contextProcessor,
            $bulkClient,
            $mediaRepository,
            $probeRepository,
            new ServarrFetchFailureTracker(),
        )->syncQuick('radarr');
    }

    // The Lidarr walk's verdicts
    //
    // An album whose candidate artist Lidarr lists, and whose folder none of that artist's
    // track files reach, is an answer. Without a probe row the owed read pass selects it
    // again on every scan, which on the production library was 2,591 albums and 478 artist
    // calls per Scan & Update.

    public function testALidarrAlbumNoTrackFileReachesIsRecordedSoTheSweepStopsSelectingIt(): void
    {
        $probeRepository = $this->createMock(MediaManagerTitleAbsenceRepository::class);
        $probeRepository->method('forget')->willReturn(Result::success());
        $probeRepository->expects(self::once())
            ->method('recordUnmatched')
            ->with([200], self::isString())
            ->willReturn(Result::success());

        $this->runLidarrOwedRead($probeRepository, new ServarrFetchFailureTracker(), artistIds: [3095]);
    }

    public function testAPlacedLidarrAlbumIsNotRecordedWhileAnArtistWithFilesIsUnanswered(): void
    {
        // An artist with no fresh probe may own files in the folder, so Lidarr was not asked.
        $probeRepository = $this->createMock(MediaManagerTitleAbsenceRepository::class);
        $probeRepository->method('forget')->willReturn(Result::success());
        $probeRepository->expects(self::never())->method('recordUnmatched');

        $this->runLidarrOwedRead($probeRepository, new ServarrFetchFailureTracker(), artistIds: [3095], everyFolderAnswered: false);
    }

    public function testAPlacedLidarrAlbumNoWalkReachedGoesToASecondRound(): void
    {
        // The person's walk does not reach the band's album, and the resolver names the band.
        $fetchFailures = new ServarrFetchFailureTracker();
        $titles = [
            $this->unmatchedTitleRow(100, '/media/Music/M2M/Shades of Purple (2000)'),
            $this->unmatchedTitleRow(200, '/media/Music/M2M/Ghost Album'),
        ];
        $resolver = $this->createMock(LidarrArtistResolver::class);
        $resolver->method('resolve')->willReturn([
            'byArtist' => [3095 => ['artist' => ['id' => 3095, 'artistName' => 'M2M'], 'titles' => $titles]],
            'unresolvedTitleIds' => [],
            'unansweredTitleIds' => [],
        ]);
        $resolver->expects(self::once())->method('placeUnreached')
            ->with(self::anything(), self::anything(), self::callback(
                static fn(array $rows): bool => array_column($rows, 'id') === [200],
            ), [3095 => true])
            ->willReturn([4000 => ['artist' => ['id' => 4000, 'artistName' => 'M2M (band)'], 'titles' => [$titles[1]]]]);
        $resolver->expects(self::once())->method('answersEveryFolder')
            ->with(self::anything(), self::anything(), [3095 => true, 4000 => true])
            ->willReturn(true);

        $probeRepository = $this->createMock(MediaManagerTitleAbsenceRepository::class);
        $probeRepository->method('forget')->willReturn(Result::success());
        $probeRepository->expects(self::once())->method('recordUnmatched')->with([200], self::isString())->willReturn(Result::success());

        $this->runLidarrOwedRead($probeRepository, $fetchFailures, artistIds: [3095], resolver: $resolver);
    }

    public function testALidarrAlbumIsNotRecordedWhenAnyCandidateArtistsTrackFilesFailed(): void
    {
        // The first candidate answers with no file in the folder and the second does not
        // answer, so the album may belong to the second, and the sweep must retry it.
        $probeRepository = $this->createMock(MediaManagerTitleAbsenceRepository::class);
        $probeRepository->method('forget')->willReturn(Result::success());
        $probeRepository->expects(self::never())->method('recordUnmatched');

        $this->runLidarrOwedRead(
            $probeRepository,
            new ServarrFetchFailureTracker(),
            artistIds: [3095, 4000],
            failingArtistId: 4000,
        );
    }

    public function testALidarrAlbumATrackFileReachedIsNeverRecordedEvenWhenItWasNotWritten(): void
    {
        // Lidarr has the album, so "no match" would be false. The album list left it out,
        // and the next sweep retries it.
        $probeRepository = $this->createMock(MediaManagerTitleAbsenceRepository::class);
        $probeRepository->method('forget')->willReturn(Result::success());
        $probeRepository->expects(self::once())
            ->method('recordUnmatched')
            ->with([200], self::isString())
            ->willReturn(Result::success());

        $this->runLidarrOwedRead(
            $probeRepository,
            new ServarrFetchFailureTracker(),
            artistIds: [3095],
            albumListed: false,
        );
    }

    public function testNoLidarrAlbumIsRecordedWhenTheArtistResolutionFailed(): void
    {
        // A resolution that lost a fetch leaves albums unplaced because Lidarr did not
        // answer, which is not an album Lidarr lacks. A row an earlier pass wrote stays too.
        $probeRepository = $this->createMock(MediaManagerTitleAbsenceRepository::class);
        $probeRepository->expects(self::never())->method('forget');
        $probeRepository->expects(self::never())->method('recordUnmatched');

        $this->runLidarrOwedRead(
            $probeRepository,
            new ServarrFetchFailureTracker(),
            artistIds: [],
            resolutionFails: true,
        );
    }

    /**
     * An album no answer placed or ruled out holds no probe row, so the sweep asks about it
     * again. The first production scan wrote a row for 2,587 such albums, and the next pass
     * that leaves one unplaced takes its row away.
     */
    public function testALidarrAlbumNoAnswerPlacedLosesItsProbeRow(): void
    {
        $probeRepository = $this->createMock(MediaManagerTitleAbsenceRepository::class);
        $probeRepository->expects(self::once())->method('forget')->with([100, 200])->willReturn(Result::success());
        $probeRepository->expects(self::never())->method('recordUnmatched');

        $this->runLidarrOwedRead($probeRepository, new ServarrFetchFailureTracker(), artistIds: []);
    }

    /**
     * An owed read pass over two album titles under one artist folder: title 100 has a track
     * file in Lidarr and title 200 has none. Each id in `$artistIds` is a candidate artist
     * for both titles.
     *
     * @param list<int> $artistIds
     */
    private function runLidarrOwedRead(
        MediaManagerTitleAbsenceRepository $probeRepository,
        ServarrFetchFailureTracker       $fetchFailures,
        array                            $artistIds,
        int                              $failingArtistId = 0,
        bool                             $albumListed = true,
        bool                             $resolutionFails = false,
        bool                             $everyFolderAnswered = true,
        ?LidarrArtistResolver            $resolver = null,
    ): void {
        $artistPath = '/media/Music/M2M';
        $matchedPath = $artistPath . '/Shades of Purple (2000)';
        $filePath = $matchedPath . '/101 - Track.flac';
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, $artistPath, 'http://lidarr.test', 'api-key', 1, 'Lidarr');
        $titles = [
            $this->unmatchedTitleRow(100, $matchedPath),
            $this->unmatchedTitleRow(200, $artistPath . '/Ghost Album'),
        ];

        $contextProcessor = self::createStub(ServarrContextProcessor::class);
        $contextProcessor->method('create')->willReturn($context);
        $contextProcessor->method('coveredLibraryPaths')->willReturn(['/media/Music']);

        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findTitlesAtPaths')->willReturn($titles);
        $mediaRepository->method('findTitleIdAmongFilePaths')->willReturnCallback(
            static fn(array $paths): Result => Result::successWithInt(
                PathNormalizer::normalize(Cast::toString($paths[0] ?? '')) === PathNormalizer::normalize($filePath) ? 100 : 0,
            ),
        );

        $byArtist = [];
        foreach ($artistIds as $artistId) {
            $byArtist[$artistId] = ['artist' => ['id' => $artistId, 'artistName' => 'M2M'], 'titles' => $titles];
        }
        if ($resolver === null) {
            $resolver = self::createStub(LidarrArtistResolver::class);
            $resolver->method('resolve')->willReturnCallback(
                static function () use ($byArtist, $resolutionFails, $fetchFailures): array {
                    if ($resolutionFails) {
                        $fetchFailures->recordFailure();
                    }
                    $unresolved = $byArtist === [] ? [100, 200] : [];
                    return ['byArtist' => $byArtist, 'unresolvedTitleIds' => $unresolved, 'unansweredTitleIds' => $unresolved];
                },
            );
            $resolver->method('placeUnreached')->willReturn([]);
            $resolver->method('answersEveryFolder')->willReturn($everyFolderAnswered);
        }

        $trackFileClient = self::createStub(LidarrTrackFileClient::class);
        $trackFileClient->method('getTrackFiles')->willReturnCallback(
            static function (ServarrContext $unused, int $artistId) use ($failingArtistId, $fetchFailures, $filePath): array {
                if ($artistId === $failingArtistId) {
                    $fetchFailures->recordFailure();
                    return [];
                }
                return [1 => ['id' => 1, 'albumId' => 86588, 'path' => $filePath]];
            },
        );
        $albumClient = self::createStub(LidarrAlbumClient::class);
        $albumClient->method('getAlbumsByIds')->willReturn(
            $albumListed ? [86588 => ['id' => 86588, 'title' => 'Shades of Purple']] : [],
        );

        $tagClient = self::createStub(ServarrTagClient::class);
        $tagClient->method('getAllTags')->willReturn([]);
        $titleRepository = self::createStub(MediaManagerTitleRepository::class);
        $titleRepository->method('release')->willReturn(Result::successWithBool(false));
        $titleRepository->method('heldTitleIds')->willReturn(Result::successWithArray([]));
        $titleRepository->method('holdsTitle')->willReturn(Result::successWithBool(false));
        $titleRepository->method('upsertTitle')->willReturn(Result::success());
        $titleRepository->method('markTitleSyncIncomplete')->willReturn(Result::success());
        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $op): mixed => $op());
        $mergeService = self::createStub(MetadataMergeService::class);
        $mergeService->method('mergeTitles')->willReturn(Result::successWithInt(0));
        $filesClient = self::createStub(ServarrFilesClient::class);
        $filesClient->method('getFiles')->willReturn([]);
        $logger = self::createStub(LoggerInterface::class);

        $this->owedReads = $this->owedReadsDue(array_map(static fn(array $row): string => Cast::toString($row['title_path'] ?? ''), $titles));
        $service = ServarrSyncGraph::service(
            $logger,
            $contextProcessor,
            self::emptyBulkClient(),
            self::createStub(ServarrItemClient::class),
            self::createStub(ServarrLookupClient::class),
            $tagClient,
            self::createStub(SonarrEpisodeClient::class),
            $albumClient,
            self::createStub(LidarrTrackClient::class),
            $trackFileClient,
            $filesClient,
            $mediaRepository,
            $titleRepository,
            $probeRepository,
            self::createStub(ServarrQualityProfileClient::class),
            $mergeService,
            $transaction,
            new ResultHandler($logger),
            $fetchFailures,
            $resolver,
            self::createStub(ScanExclusionPolicyFactory::class),
            $this->idleCustomFormatClient(),
            self::createStub(ServarrRootFolderRecorder::class),
            self::createStub(ServarrOwedPathSender::class),
            $this->owedReads ?? self::createStub(\App\MediaManager\MediaManagerOwedReads::class),
            self::createConfiguredStub(\App\Library\Identity\AbsoluteEpisodeLinks::class, ['linkTitle' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\MediaManager\SonarrFilePlacer::class, ['place' => \App\Core\Models\Result::successWithArray(['files' => [], 'entries' => []]), 'withAnotherFilesRecord' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\Connections\Servarr\Services\ServarrHistoryLookup::class, ['recentImports' => \App\Connections\Servarr\Models\ServarrHistoryImports::none()]),
            self::createStub(\App\Connections\Servarr\Resolution\ServarrTitlesElsewhere::class),
        );

        $stats = $service->syncOwedTitles('lidarr', ScanFence::everyLibrary());
        self::assertSame($albumListed && $byArtist !== [] ? 1 : 0, $stats->getUpdated(), 'The listed album with a track file is decorated.');
    }

    // The first fill of an album: the walk records, writes what it reaches, and settles the rest

    /**
     * The walk sends the probe's request, so it hands every artist it read to the resolver,
     * which records the folders and probes only the other artists.
     */
    public function testTheWalkHandsEveryArtistItReadToTheResolver(): void
    {
        $recorded = [];
        $this->runLidarrFirstFill(
            byArtist: [3095 => [100]],
            unanswered: [],
            filesByTitle: [100 => '/media/Music/M2M/Shades of Purple (2000)/101 - Track.flac'],
            recorded: $recorded,
        );

        self::assertSame([3095], $recorded);
    }

    /** A walk whose track file fetch failed read nothing, so it records nothing. */
    public function testAWalkWhoseFetchFailedRecordsNothing(): void
    {
        $recorded = [];
        $settledWith = [];
        $this->runLidarrFirstFill(
            byArtist: [3095 => [100]],
            unanswered: [200],
            filesByTitle: [100 => '/media/Music/M2M/Shades of Purple (2000)/101 - Track.flac'],
            recorded: $recorded,
            settledWith: $settledWith,
            failingArtistId: 3095,
        );

        self::assertSame([], $recorded);
        self::assertSame([[200], []], $settledWith, 'the failed artist is not counted walked');
    }

    /**
     * A plain pass writes a requested title under whichever artist's track files reach it.
     * The resolver skips the walked artists when it probes, so a title the walk of another
     * artist reaches would otherwise be left unwritten and answered as missing.
     */
    public function testAPlainPassWritesARequestedTitleAnotherArtistsWalkReached(): void
    {
        $settledWith = [];
        $stats = $this->runLidarrFirstFill(
            byArtist: [3095 => [100]],
            unanswered: [200],
            filesByTitle: [
                100 => '/media/Music/M2M/Shades of Purple (2000)/101 - Track.flac',
                200 => '/media/Music/M2M feat. Guest/Single (2001)/101 - Track.flac',
            ],
            settledWith: $settledWith,
        );

        self::assertSame(2, $stats->getUpdated());
        self::assertSame([], $settledWith, 'a written title is not handed to the settle step');
    }

    /**
     * A Lidarr that did not answer for its artist list lists no artist, which says nothing about any
     * album, so none is asked about or recorded as one Lidarr lacks, and the next scan looks again.
     */
    public function testAnArtistListThatCouldNotBeReadRecordsNoAlbumAsMissing(): void
    {
        $probeRepository = $this->createMock(MediaManagerTitleAbsenceRepository::class);
        $probeRepository->method('forget')->willReturn(Result::success());
        $probeRepository->expects(self::never())->method('recordUnmatched');

        $settledWith = [];
        $this->runLidarrFirstFill(
            byArtist: [],
            unanswered: [100, 200],
            filesByTitle: [],
            settledWith: $settledWith,
            settles: [100, 200],
            probeRepository: $probeRepository,
            artistListFails: true,
        );

        self::assertSame([], $settledWith);
    }

    /**
     * An unplaced title no walk wrote is handed to the resolver after the walk, with the
     * artists the walk read. A title it answers is recorded as one Lidarr holds no file for.
     */
    public function testAnUnplacedTitleTheResolverAnswersAfterTheWalkIsRecorded(): void
    {
        $probeRepository = $this->createMock(MediaManagerTitleAbsenceRepository::class);
        $probeRepository->method('forget')->willReturn(Result::success());
        $probeRepository->expects(self::once())->method('recordUnmatched')->with([200], self::isString())->willReturn(Result::success());

        $settledWith = [];
        $stats = $this->runLidarrFirstFill(
            byArtist: [3095 => [100]],
            unanswered: [200],
            filesByTitle: [100 => '/media/Music/M2M/Shades of Purple (2000)/101 - Track.flac'],
            settledWith: $settledWith,
            settles: [200],
            probeRepository: $probeRepository,
        );

        self::assertSame([[200], [3095]], $settledWith);
        self::assertSame([], $stats->getUnplacedTitleIds());
    }

    /** A title the resolver cannot answer yet stays unplaced, with no row, for the next scan. */
    public function testAnUnplacedTitleTheResolverCannotAnswerStaysUnplaced(): void
    {
        $probeRepository = $this->createMock(MediaManagerTitleAbsenceRepository::class);
        $probeRepository->method('forget')->willReturn(Result::success());
        $probeRepository->expects(self::never())->method('recordUnmatched');

        $stats = $this->runLidarrFirstFill(
            byArtist: [3095 => [100]],
            unanswered: [200],
            filesByTitle: [100 => '/media/Music/M2M/Shades of Purple (2000)/101 - Track.flac'],
            probeRepository: $probeRepository,
        );

        self::assertSame([200], $stats->getUnplacedTitleIds());
    }

    /**
     * A plain owed read pass over two album titles, 100 under `/media/Music/M2M` and 200 under
     * `/media/Music/M2M feat. Guest`. The resolver places the titles `$byArtist` names and
     * leaves `$unanswered` unplaced. Artist 3095's track files reach the titles
     * `$filesByTitle` names, each on its own album.
     *
     * @param array<int, list<int>> $byArtist artist id to title ids
     * @param list<int> $unanswered
     * @param array<int, string> $filesByTitle title id to the track file Lidarr lists for it
     * @param list<int> $recorded Receives the artists handed to recordWalkedArtist().
     * @param list<mixed> $settledWith Receives the title ids and walked artist ids handed to settleUnanswered().
     * @param list<int> $settles The title ids settleUnanswered() answers.
     */
    private function runLidarrFirstFill(
        array                             $byArtist,
        array                             $unanswered,
        array                             $filesByTitle,
        array                             &$recorded = [],
        array                             &$settledWith = [],
        array                             $settles = [],
        int                               $failingArtistId = 0,
        ?MediaManagerTitleAbsenceRepository $probeRepository = null,
        bool                              $artistListFails = false,
    ): MediaManagerSyncStats {
        $musicRoot = '/media/Music';
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, $musicRoot, 'http://lidarr.test', 'api-key', 1, 'Lidarr');
        $titlesById = [
            100 => $this->unmatchedTitleRow(100, $musicRoot . '/M2M/Shades of Purple (2000)'),
            200 => $this->unmatchedTitleRow(200, $musicRoot . '/M2M feat. Guest/Single (2001)'),
        ];
        $fetchFailures = new ServarrFetchFailureTracker();

        $contextProcessor = self::createStub(ServarrContextProcessor::class);
        $contextProcessor->method('create')->willReturn($context);
        $contextProcessor->method('coveredLibraryPaths')->willReturn([$musicRoot]);

        $titleByFile = [];
        $trackFiles = [];
        $albums = [];
        foreach ($filesByTitle as $titleId => $filePath) {
            $titleByFile[PathNormalizer::normalize($filePath)] = $titleId;
            $trackFiles[$titleId] = ['id' => $titleId, 'albumId' => 80000 + $titleId, 'path' => $filePath];
            $albums[80000 + $titleId] = ['id' => 80000 + $titleId, 'title' => 'Album ' . $titleId];
        }

        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findTitlesAtPaths')->willReturn(array_values($titlesById));
        $mediaRepository->method('findTitleIdAmongFilePaths')->willReturnCallback(
            static fn(array $paths): Result => Result::successWithInt(
                $titleByFile[PathNormalizer::normalize(Cast::toString($paths[0] ?? ''))] ?? 0,
            ),
        );

        $buckets = [];
        foreach ($byArtist as $artistId => $titleIds) {
            $buckets[$artistId] = [
                'artist' => ['id' => $artistId, 'artistName' => 'M2M'],
                'titles' => array_map(static fn(int $id): array => $titlesById[$id], $titleIds),
            ];
        }
        $resolver = self::createStub(LidarrArtistResolver::class);
        $resolver->method('resolve')->willReturn([
            'byArtist' => $buckets, 'unresolvedTitleIds' => $unanswered, 'unansweredTitleIds' => $unanswered,
        ]);
        $resolver->method('recordWalkedArtist')->willReturnCallback(
            static function (ServarrContext $_context, int $artistId) use (&$recorded): void {
                $recorded[] = $artistId;
            },
        );
        $resolver->method('settleUnanswered')->willReturnCallback(
            static function (ServarrContext $_context, ServarrCatalog $_artistMap, array $titles, array $walked) use (&$settledWith, $settles): array {
                $settledWith = [array_column($titles, 'id'), array_keys($walked)];
                return $settles;
            },
        );

        $trackFileClient = self::createStub(LidarrTrackFileClient::class);
        $trackFileClient->method('getTrackFiles')->willReturnCallback(
            static function (ServarrContext $_context, int $artistId) use ($failingArtistId, $fetchFailures, $trackFiles): array {
                if ($artistId === $failingArtistId) {
                    $fetchFailures->recordFailure();
                    return [];
                }
                return $trackFiles;
            },
        );
        $albumClient = self::createStub(LidarrAlbumClient::class);
        $albumClient->method('getAlbumsByIds')->willReturnCallback(
            static fn(ServarrContext $_context, array $ids): array => array_filter(
                $albums,
                static fn(int $albumId): bool => in_array($albumId, $ids, true),
                ARRAY_FILTER_USE_KEY,
            ),
        );

        if ($probeRepository === null) {
            $probeRepository = self::createStub(MediaManagerTitleAbsenceRepository::class);
            $probeRepository->method('forget')->willReturn(Result::success());
            $probeRepository->method('recordUnmatched')->willReturn(Result::success());
        }

        $tagClient = self::createStub(ServarrTagClient::class);
        $tagClient->method('getAllTags')->willReturn([]);
        $titleRepository = self::createStub(MediaManagerTitleRepository::class);
        $titleRepository->method('release')->willReturn(Result::successWithBool(false));
        $titleRepository->method('heldTitleIds')->willReturn(Result::successWithArray([]));
        $titleRepository->method('holdsTitle')->willReturn(Result::successWithBool(false));
        $titleRepository->method('upsertTitle')->willReturn(Result::success());
        $titleRepository->method('markTitleSyncIncomplete')->willReturn(Result::success());
        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $op): mixed => $op());
        $mergeService = self::createStub(MetadataMergeService::class);
        $mergeService->method('mergeTitles')->willReturn(Result::successWithInt(0));
        $filesClient = self::createStub(ServarrFilesClient::class);
        $filesClient->method('getFiles')->willReturn([]);
        $logger = self::createStub(LoggerInterface::class);

        $bulkClient = self::createStub(ServarrBulkClient::class);
        $bulkClient->method('getAllItemsByPath')->willReturnCallback(static function () use ($artistListFails, $fetchFailures): ServarrCatalog {
            if ($artistListFails) {
                $fetchFailures->recordFailure();
            }

            return new ServarrCatalog();
        });

        $this->owedReads = $this->owedReadsDue(array_map(static fn(array $row): string => Cast::toString($row['title_path'] ?? ''), array_values($titlesById)));
        $service = ServarrSyncGraph::service(
            $logger,
            $contextProcessor,
            $bulkClient,
            self::createStub(ServarrItemClient::class),
            self::createStub(ServarrLookupClient::class),
            $tagClient,
            self::createStub(SonarrEpisodeClient::class),
            $albumClient,
            self::createStub(LidarrTrackClient::class),
            $trackFileClient,
            $filesClient,
            $mediaRepository,
            $titleRepository,
            $probeRepository,
            self::createStub(ServarrQualityProfileClient::class),
            $mergeService,
            $transaction,
            new ResultHandler($logger),
            $fetchFailures,
            $resolver,
            self::createStub(ScanExclusionPolicyFactory::class),
            $this->idleCustomFormatClient(),
            self::createStub(ServarrRootFolderRecorder::class),
            self::createStub(ServarrOwedPathSender::class),
            $this->owedReads ?? self::createStub(\App\MediaManager\MediaManagerOwedReads::class),
            self::createConfiguredStub(\App\Library\Identity\AbsoluteEpisodeLinks::class, ['linkTitle' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\MediaManager\SonarrFilePlacer::class, ['place' => \App\Core\Models\Result::successWithArray(['files' => [], 'entries' => []]), 'withAnotherFilesRecord' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\Connections\Servarr\Services\ServarrHistoryLookup::class, ['recentImports' => \App\Connections\Servarr\Models\ServarrHistoryImports::none()]),
            self::createStub(\App\Connections\Servarr\Resolution\ServarrTitlesElsewhere::class),
        );

        return $service->syncOwedTitles('lidarr', ScanFence::everyLibrary());
    }

    /**
     * A scan runs one pass per media manager, so a pass limited to Radarr leaves a Sonarr
     * title to the Sonarr pass: no call, and not counted skipped or failed here.
     */
    public function testAPassLimitedToOneTypeLeavesEveryOtherTypeUntouched(): void
    {
        $moviePath = '/library/Movies/Example (2026) {tmdb-123}';
        $seriesPath = '/library/Series/Show {tvdb-9}';
        $radarr = ServarrTypeMeta::forType('radarr');
        $sonarr = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($radarr);
        self::assertNotNull($sonarr);
        $contexts = [
            $moviePath => new ServarrContext($radarr, $moviePath, 'http://radarr.test', 'api-key', 1, 'Radarr'),
            $seriesPath => new ServarrContext($sonarr, $seriesPath, 'http://sonarr.test', 'api-key', 2, 'Sonarr'),
        ];
        $contextProcessor = self::createStub(ServarrContextProcessor::class);
        $contextProcessor->method('create')->willReturnCallback(static fn(string $path): ?ServarrContext => $contexts[$path] ?? null);

        $lookedUp = [];
        $bulkClient = self::createStub(ServarrBulkClient::class);
        $bulkClient->method('getAllItemsByPath')->willReturnCallback(
            static function (ServarrContext $context) use (&$lookedUp): ServarrCatalog {
                $lookedUp[] = $context->getType();
                return new ServarrCatalog();
            },
        );

        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findTitlesAtPaths')->willReturn([
            $this->unmatchedTitleRow(1, $moviePath),
            $this->unmatchedTitleRow(2, $seriesPath),
        ]);

        $logger = new \Tests\Support\Logging\SpyLogger();
        $stats = $this->makeProbeService($contextProcessor, $bulkClient, $mediaRepository, $this->probeRepositoryMock(), new ServarrFetchFailureTracker(), $logger)
            ->syncChangedTitles('radarr', [$moviePath, $seriesPath], null, null);

        self::assertSame(['radarr'], array_values(array_unique($lookedUp)), 'the Sonarr title cost no call');
        self::assertSame([0, 1], [$stats->getFailed(), $stats->unlisted()->total()], 'the unmatched movie is this pass\'s only title');
        self::assertSame(0, $stats->getSkipped());
        // The pass names the title at the info level, so the task log says which one Radarr does not have.
        self::assertContains(
            'Radarr does not have 1 title: "Example (2026) {tmdb-123}".',
            $logger->messagesAt(\App\Core\Models\LogLevel::Info),
        );
    }

    /**
     * SF1: the owed read pass reads every owed title of its type wherever it is, because a scan
     * that stopped before its Servarr phase leaves titles the next scan's folders may not hold.
     * A title of another type is that type's pass's work, and one no media manager covers is
     * dropped, because no pass can read it.
     */
    public function testAnOwedReadPassReadsItsTypesOwedTitlesAndDropsTheUncovered(): void
    {
        $moviePath = '/library/Movies/Example (2026) {tmdb-123}';
        $seriesPath = '/library/Series/Show {tvdb-9}';
        $radarr = ServarrTypeMeta::forType('radarr');
        $sonarr = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($radarr);
        self::assertNotNull($sonarr);
        $contexts = [
            $moviePath => new ServarrContext($radarr, $moviePath, 'http://radarr.test', 'api-key', 1, 'Radarr'),
            $seriesPath => new ServarrContext($sonarr, $seriesPath, 'http://sonarr.test', 'api-key', 2, 'Sonarr'),
        ];
        $contextProcessor = self::createStub(ServarrContextProcessor::class);
        $contextProcessor->method('create')->willReturnCallback(static fn(string $path): ?ServarrContext => $contexts[$path] ?? null);
        $contextProcessor->method('coveredLibraryPaths')->willReturnMap([
            ['sonarr', ['/library/Series']],
            ['radarr', ['/library/Movies']],
            [null, ['/library/Series', '/library/Movies']],
        ]);

        $lookedUp = [];
        $bulkClient = self::createStub(ServarrBulkClient::class);
        $bulkClient->method('getAllItemsByPath')->willReturnCallback(
            static function (ServarrContext $context) use (&$lookedUp): ServarrCatalog {
                $lookedUp[] = $context->getType();
                return new ServarrCatalog();
            },
        );
        $queried = [];
        $series = $this->unmatchedTitleRow(2, $seriesPath);
        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findTitlesAtPaths')->willReturnCallback(
            static function (array $paths) use (&$queried, $seriesPath, $series): array {
                $queried = $paths;
                return in_array($seriesPath, $paths, true) ? [$series] : [];
            },
        );
        $owed = $this->createMock(\App\MediaManager\MediaManagerOwedReads::class);
        $owed->method('due')->willReturn([$moviePath, $seriesPath, '/library/Unassigned/Loose']);
        $owed->expects(self::once())->method('drop')->with(['/library/Unassigned/Loose']);
        $owed->expects(self::once())->method('settle')->with([2]);
        $this->owedReads = $owed;
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');
        $verbose = [];
        $logger->method('verbose')->willReturnCallback(static function (string $message) use (&$verbose): void {
            $verbose[] = $message;
        });

        $stats = $this->makeProbeService($contextProcessor, $bulkClient, $mediaRepository, $this->probeRepositoryMock(), new ServarrFetchFailureTracker(), $logger)
            ->syncOwedTitles('sonarr', ScanFence::everyLibrary());

        self::assertSame([$seriesPath], $queried, 'the Sonarr pass reads only the owed series');
        self::assertSame(['sonarr'], array_values(array_unique($lookedUp)), 'the Radarr title is not the Sonarr pass\'s work');
        self::assertSame([0, 1], [$stats->getFailed(), $stats->unlisted()->total()], 'the unmatched series is the pass\'s only title');
        self::assertContains('Owed read of 1 title(s) a previous scan changed and the media manager has not answered for.', $verbose);
    }

    /**
     * The count a scan's progress bar prices is the titles the type's pass would read. It drops
     * no uncovered title, because only the pass may change the owed list.
     */
    public function testTheOwedTitleCountIsWhatTheTypesPassWouldRead(): void
    {
        $contextProcessor = self::createStub(ServarrContextProcessor::class);
        $contextProcessor->method('coveredLibraryPaths')->willReturnMap([
            ['sonarr', ['/library/Series']],
            ['radarr', ['/library/Movies']],
            ['lidarr', []],
            [null, ['/library/Series', '/library/Movies']],
        ]);
        $owed = $this->createMock(\App\MediaManager\MediaManagerOwedReads::class);
        $owed->method('due')->willReturn(['/library/Movies/A (2026)', '/library/Movies/B (2025)', '/library/Series/Show', '/library/Unassigned/Loose']);
        $owed->expects(self::never())->method('drop');
        $this->owedReads = $owed;
        $service = $this->makeProbeService($contextProcessor, self::emptyBulkClient(), self::createStub(MediaManagerSatelliteRepository::class), $this->probeRepositoryMock(), new ServarrFetchFailureTracker(), self::createStub(LoggerInterface::class));

        self::assertSame(2, $service->countOwedTitles('radarr', ScanFence::everyLibrary()));
        self::assertSame(1, $service->countOwedTitles('sonarr', ScanFence::everyLibrary()));
        self::assertSame(0, $service->countOwedTitles('lidarr', ScanFence::everyLibrary()));
    }

    /**
     * A Lidarr pass reads the artist list only for an owed album with no artist an earlier read
     * stored, so the progress bar prices the list only then.
     */
    public function testTheArtistListIsOwedOnlyForAnAlbumWithNoStoredArtist(): void
    {
        $contextProcessor = self::createStub(ServarrContextProcessor::class);
        $contextProcessor->method('coveredLibraryPaths')->willReturnMap([
            ['lidarr', ['/library/Music']],
            [null, ['/library/Music']],
        ]);
        $owed = self::createStub(\App\MediaManager\MediaManagerOwedReads::class);
        $owed->method('due')->willReturn(['/library/Music/Artist/Album']);
        $this->owedReads = $owed;
        $known = self::createStub(MediaManagerSatelliteRepository::class);
        $known->method('findTitlesAtPaths')->willReturn([['id' => 1, 'title_path' => '/library/Music/Artist/Album', 'artist_remote_id' => 12]]);
        $unknown = self::createStub(MediaManagerSatelliteRepository::class);
        $unknown->method('findTitlesAtPaths')->willReturn([['id' => 1, 'title_path' => '/library/Music/Artist/Album', 'artist_remote_id' => null]]);
        $service = fn(MediaManagerSatelliteRepository $titles): ServarrSyncService => $this->makeProbeService($contextProcessor, self::emptyBulkClient(), $titles, $this->probeRepositoryMock(), new ServarrFetchFailureTracker(), self::createStub(LoggerInterface::class));

        self::assertFalse($service($known)->owesAnArtistList('lidarr', ScanFence::everyLibrary()));
        self::assertTrue($service($unknown)->owesAnArtistList('lidarr', ScanFence::everyLibrary()));
        self::assertTrue($service(self::createStub(MediaManagerSatelliteRepository::class))->owesAnArtistList('lidarr', ScanFence::everyLibrary()), 'a folder no title holds yet has no stored artist');
    }

    public function testAnOwedReadPassWithNothingOwedReadsNothingAndSaysNothing(): void
    {
        $contextProcessor = self::createStub(ServarrContextProcessor::class);
        $contextProcessor->method('create')->willReturn(null);
        $contextProcessor->method('coveredLibraryPaths')->willReturn(['/library/Movies']);
        $mediaRepository = $this->createMock(MediaManagerSatelliteRepository::class);
        $mediaRepository->expects(self::never())->method('findTitlesAtPaths');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');
        $logger->expects(self::never())->method('verbose');
        $progress = $this->createMock(WorkProgressListener::class);
        $progress->expects(self::never())->method('advance');
        $this->owedReads = $this->owedReadsDue([]);

        $stats = $this->makeProbeService($contextProcessor, self::emptyBulkClient(), $mediaRepository, $this->probeRepositoryMock(), new ServarrFetchFailureTracker(), $logger)
            ->syncOwedTitles('radarr', ScanFence::everyLibrary(), $progress, null);

        self::assertSame(0, $stats->getUpdated() + $stats->getUnchanged() + $stats->getFailed() + $stats->getSkipped());
    }

    /** @param list<string> $paths */
    private function owedReadsDue(array $paths): \App\MediaManager\MediaManagerOwedReads
    {
        $owed = self::createStub(\App\MediaManager\MediaManagerOwedReads::class);
        $owed->method('due')->willReturn($paths);

        return $owed;
    }

    public function testAScanPassHandsItsSyncedTitlesToTheScansFinalMerge(): void
    {
        $path = '/library/Movies/Example (2026) {tmdb-123}';
        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findTitlesAtPaths')->willReturn([$this->unmatchedTitleRow(42, $path)]);
        $deferred = new \App\Library\Merge\DeferredMerge();

        $this->serviceForMatchedRadarrTitle($path, $mediaRepository)->syncChangedTitles('radarr', [$path], null, $deferred);

        self::assertSame([42], $deferred->titleIds());
    }

    // The deferred set
    //
    // A force pass that runs in a lane alongside the media-info phase must not conclude
    // anything about a title whose tags that phase is still extracting. The skip set is
    // how the coordinator says so, and the verdict, not the sync, is what it protects.

    public function testAFailedSonarrDetailReadKeepsTheTitleEligibleForRetry(): void
    {
        $path = '/library/Series/Example {tvdb-12345}';
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, $path, 'http://sonarr.test', 'key', 1, 'Sonarr');
        $contexts = self::createStub(ServarrContextProcessor::class);
        $contexts->method('create')->willReturn($context);
        $contexts->method('extractExternalId')->willReturn('12345');
        $bulk = self::createStub(ServarrBulkClient::class);
        $bulk->method('getAllItemsByPath')->willReturn(new ServarrCatalog());
        $media = self::createStub(MediaManagerSatelliteRepository::class);
        $media->method('findTitlesNeedingSync')->willReturn([$this->unmatchedTitleRow(42, $path)]);
        $media->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $media->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $probes = $this->createMock(MediaManagerTitleAbsenceRepository::class);
        $probes->expects(self::never())->method('recordUnmatched');
        $probes->method('forget')->willReturn(Result::success());
        $failures = new ServarrFetchFailureTracker();
        $logger = self::createStub(LoggerInterface::class);
        $requests = [];
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(static function (string $url) use (&$requests): array {
            $requests[] = $url;
            $lookup = $url === 'http://sonarr.test/api/v3/series/lookup?term=tvdb:12345';
            return [
                'ok' => $lookup, 'status' => $lookup ? 200 : 503,
                'body' => $lookup ? '[{"id":101,"tvdbId":12345}]' : '',
                'error' => $lookup ? null : 'HTTP 503', 'content_type' => 'application/json',
            ];
        });
        $lookup = new ServarrLookupClient($logger, $http, $failures, new ServarrItemClient($logger, $http, $failures));

        $stats = $this->makeProbeService($contexts, $bulk, $media, $probes, $failures, $logger, $lookup)
            ->syncQuick('sonarr');

        self::assertSame(1, $stats->getFailed());
        self::assertSame(0, $stats->getUpdated());
        self::assertSame(1, $failures->count());
        self::assertSame([
            'http://sonarr.test/api/v3/series/lookup?term=tvdb:12345',
            'http://sonarr.test/api/v3/series/101',
        ], $requests);
    }

    public function testADeferredTitleIsNeverRecordedAsProbed(): void
    {
        // The invariant. A probe row is permanent and retires the title's owed read;
        // one written for an album before its MusicBrainz tags exist is a lie no later
        // pass revisits, because the read that would revisit it is what the row retires.
        $path = '/library/Music/Artist/Unread Album';
        $probeRepository = $this->createMock(MediaManagerTitleAbsenceRepository::class);
        $probeRepository->method('forget')->willReturn(Result::success());
        $probeRepository->expects(self::never())->method('recordUnmatched');

        $this->runForceSyncWithSkipSet($path, $probeRepository, skipTitleIds: [42]);
    }

    public function testADeferredTitleCostsNoApiCall(): void
    {
        $path = '/library/Music/Artist/Unread Album';
        $probeRepository = self::createStub(MediaManagerTitleAbsenceRepository::class);
        $probeRepository->method('forget')->willReturn(Result::success());
        $probeRepository->method('recordUnmatched')->willReturn(Result::success());

        $bulkClient = $this->createMock(ServarrBulkClient::class);
        $bulkClient->expects(self::never())->method('getAllItemsByPath');

        $this->runForceSyncWithSkipSet($path, $probeRepository, skipTitleIds: [42], bulkClient: $bulkClient);
    }

    public function testADeferredTitleIsCountedSkipped(): void
    {
        $path = '/library/Music/Artist/Unread Album';
        $probeRepository = self::createStub(MediaManagerTitleAbsenceRepository::class);
        $probeRepository->method('forget')->willReturn(Result::success());
        $probeRepository->method('recordUnmatched')->willReturn(Result::success());

        $stats = $this->runForceSyncWithSkipSet($path, $probeRepository, skipTitleIds: [42]);

        self::assertSame(1, $stats->getSkipped());
        self::assertSame(0, $stats->getFailed(), 'A deferred title is postponed, not failed.');
    }

    public function testANonDeferredTitleInTheSamePassStillGetsItsVerdict(): void
    {
        // The skip must be targeted. If it disabled the ledger wholesale, every title in
        // a lane pass would lose its verdict and the owed read pass would re-probe the
        // whole library on every scan forever.
        $deferredPath = '/library/Music/Artist/Unread Album';
        $otherPath = '/library/Movies/Not In Radarr (2026)';

        $probeRepository = $this->createMock(MediaManagerTitleAbsenceRepository::class);
        $probeRepository->method('forget')->willReturn(Result::success());
        $probeRepository->expects(self::once())
            ->method('recordUnmatched')
            ->with([43], self::isString())
            ->willReturn(Result::success());

        $this->runForceSyncWithSkipSet(
            $deferredPath,
            $probeRepository,
            skipTitleIds: [42],
            extraTitles: [$this->unmatchedTitleRow(43, $otherPath)],
        );
    }

    public function testAnEmptySkipSetLeavesTheForcePassUnchanged(): void
    {
        $path = '/library/Movies/Not In Radarr (2026)';
        $probeRepository = $this->createMock(MediaManagerTitleAbsenceRepository::class);
        $probeRepository->method('forget')->willReturn(Result::success());
        $probeRepository->expects(self::once())
            ->method('recordUnmatched')
            ->with([42], self::isString())
            ->willReturn(Result::success());

        $this->runForceSyncWithSkipSet($path, $probeRepository, skipTitleIds: []);
    }

    /**
     * Drive one FORCE sync (the lane shape) over a title the service has no item for,
     * with the given deferred ids withheld.
     *
     * @param list<int> $skipTitleIds
     * @param list<array<string, mixed>> $extraTitles Further rows in the same pass.
     */
    private function runForceSyncWithSkipSet(
        string                      $path,
        MediaManagerTitleAbsenceRepository $probeRepository,
        array                       $skipTitleIds,
        ?ServarrBulkClient          $bulkClient = null,
        array                       $extraTitles = [],
    ): MediaManagerSyncStats {
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);

        $contextProcessor = self::createStub(ServarrContextProcessor::class);
        $contextProcessor->method('create')->willReturnCallback(
            static fn(string $titlePath): ServarrContext => new ServarrContext(
                $meta,
                $titlePath,
                'http://radarr.test',
                'api-key',
                1,
                'Radarr',
            ),
        );

        if ($bulkClient === null) {
            $bulkClient = self::createStub(ServarrBulkClient::class);
            $bulkClient->method('getAllItemsByPath')->willReturn(new ServarrCatalog());
        }

        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findAllTitles')->willReturn(
            [$this->unmatchedTitleRow(42, $path), ...$extraTitles],
        );

        return $this->makeProbeService(
            $contextProcessor,
            $bulkClient,
            $mediaRepository,
            $probeRepository,
            new ServarrFetchFailureTracker(),
        )->syncForceForDirectories('radarr', [], false, null, $skipTitleIds);
    }

    /**
     * Drive one quick sync over a single title the service has no item for.
     *
     * `$failDuringLookup` makes the bulk pull record a transport failure. Both cases
     * return an empty map. That is exactly the ambiguity the failure counter resolves,
     * since every Servarr client collapses a failed fetch to empty.
     */
    private function runQuickSyncForUnmatchedTitle(
        string                      $path,
        MediaManagerTitleAbsenceRepository $probeRepository,
        ServarrFetchFailureTracker  $fetchFailures,
        bool                        $failDuringLookup = false,
    ): void {
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, $path, 'http://radarr.test', 'api-key', 1, 'Radarr');

        $contextProcessor = $this->createMock(ServarrContextProcessor::class);
        $contextProcessor->expects(self::atLeastOnce())->method('create')->with($path)->willReturn($context);

        $bulkClient = self::createStub(ServarrBulkClient::class);
        $bulkClient->method('getAllItemsByPath')->willReturnCallback(
            static function () use ($failDuringLookup, $fetchFailures): ServarrCatalog {
                if ($failDuringLookup) {
                    $fetchFailures->recordFailure();
                }
                return new ServarrCatalog();
            },
        );

        $mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findTitlesNeedingSync')->willReturn([$this->unmatchedTitleRow(42, $path)]);

        $this->makeProbeService($contextProcessor, $bulkClient, $mediaRepository, $probeRepository, $fetchFailures)
            ->syncQuick('radarr');
    }

    public function testAForcePassRecountsTheTagTitlesOfTheConnectionItRead(): void
    {
        $path = '/library/Movies/Example (2026) {tmdb-123}';
        $mediaRepository = $this->createMock(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findAllTitles')->willReturn([$this->unmatchedTitleRow(42, $path)]);
        $mediaRepository->expects(self::once())->method('refreshMediaTagTitleCounts')->with(1)
            ->willReturn(Result::successWithInt(3));

        $this->serviceForMatchedRadarrTitle($path, $mediaRepository)->syncForce();
    }

    public function testAQuickPassThatWroteATitleRecountsItsConnection(): void
    {
        $path = '/library/Movies/Example (2026) {tmdb-123}';
        $mediaRepository = $this->createMock(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $mediaRepository->method('findTitlesNeedingSync')->willReturn([$this->unmatchedTitleRow(42, $path)]);
        $mediaRepository->expects(self::once())->method('refreshMediaTagTitleCounts')->with(1)
            ->willReturn(Result::successWithInt(3));

        $this->serviceForMatchedRadarrTitle($path, $mediaRepository)->syncQuick('radarr');
    }

    public function testAQuickPassThatWroteNoTitleRecountsNothing(): void
    {
        // An empty ledger has no title to write, so the recount, which reads the whole
        // connection, is never paid.
        $mediaRepository = $this->createMock(MediaManagerSatelliteRepository::class);
        $mediaRepository->method('findTitlesNeedingSync')->willReturn([]);
        $mediaRepository->expects(self::never())->method('refreshMediaTagTitleCounts');

        $this->serviceForMatchedRadarrTitle('/library/Movies/Example (2026) {tmdb-123}', $mediaRepository)->syncQuick('radarr');
    }

    public function testACatalogThatCannotBeWrittenDoesNotStopTheSync(): void
    {
        $path = '/library/Movies/Example (2026) {tmdb-123}';
        $mediaRepository = $this->createMock(MediaManagerSatelliteRepository::class);
        $mediaRepository->expects(self::once())->method('upsertMediaTags')
            ->willReturn(Result::databaseFailure('The tag anime of connection 1 could not be written: disk I/O error'));
        $mediaRepository->method('findAllTitles')->willReturn([$this->unmatchedTitleRow(42, $path)]);
        // The pass goes on to its end, where it recounts, and the failure is logged.
        $mediaRepository->expects(self::once())->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));

        $this->serviceForMatchedRadarrTitle($path, $mediaRepository)->syncForce();
    }

    /** A Radarr connection 1 that holds the one title at `$path`, read through the bulk map. */
    private function serviceForMatchedRadarrTitle(string $path, MediaManagerSatelliteRepository $mediaRepository): ServarrSyncService
    {
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, $path, 'http://radarr.test', 'api-key', 1, 'Radarr');
        $contextProcessor = self::createStub(ServarrContextProcessor::class);
        $contextProcessor->method('create')->willReturn($context);
        $bulkClient = self::createStub(ServarrBulkClient::class);
        $bulkClient->method('getAllItemsByPath')->willReturn(ServarrCatalog::fromItems([PathNormalizer::normalize($path) => [
            'id' => 7, 'title' => 'Example', 'releaseDate' => '2026-01-01', 'year' => 2026,
            'originalLanguage' => ['name' => 'English'], 'status' => 'released', 'runtime' => 90,
            'tmdbId' => 123, 'imdbId' => 'tt123', 'titleSlug' => 'example-123', 'tags' => [], 'genres' => [],
        ]]));

        return $this->makeProbeService(
            $contextProcessor,
            $bulkClient,
            $mediaRepository,
            $this->probeRepositoryMock(),
            new ServarrFetchFailureTracker(),
        );
    }

    /** @return array<string, mixed> */
    private function unmatchedTitleRow(int $id, string $path): array
    {
        return [
            'id' => $id, 'title_path' => $path, 'connection_id' => null, 'remote_id' => null,
            'tags' => null, 'title' => null, 'release_date' => null, 'release_year' => null,
            'original_language' => null, 'status' => null, 'duration' => null, 'tvdb_id' => null,
            'tmdb_id' => null, 'imdb_id' => null, 'slug' => null, 'certification' => null,
            'genres' => null, 'remote_updated_at' => null,
        ];
    }

    private function makeProbeService(
        ServarrContextProcessor     $contextProcessor,
        ServarrBulkClient           $bulkClient,
        MediaManagerSatelliteRepository      $mediaRepository,
        MediaManagerTitleAbsenceRepository $probeRepository,
        ServarrFetchFailureTracker  $fetchFailures,
        ?LoggerInterface            $logger = null,
        ?ServarrLookupClient        $lookupClient = null,
    ): ServarrSyncService {
        $logger ??= self::createStub(LoggerInterface::class);

        $tagClient = self::createStub(ServarrTagClient::class);
        $tagClient->method('getAllTags')->willReturn([]);

        $titleRepository = self::createStub(MediaManagerTitleRepository::class);

        $titleRepository->method('release')->willReturn(Result::successWithBool(false));
        $titleRepository->method('heldTitleIds')->willReturn(Result::successWithArray([]));
        $titleRepository->method('holdsTitle')->willReturn(Result::successWithBool(false));
        $titleRepository->method('upsertTitle')->willReturn(Result::success('written', LogLevel::Debug)->withCategory('test'));
        $titleRepository->method('markTitleSyncIncomplete')->willReturn(Result::success());

        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $op): mixed => $op());

        $mergeService = self::createStub(MetadataMergeService::class);
        $mergeService->method('mergeTitles')->willReturn(Result::successWithInt(0, 'merged', LogLevel::Debug)->withCategory('test'));

        $filesClient = self::createStub(ServarrFilesClient::class);
        $filesClient->method('getFiles')->willReturn([]);

        $lookupClient ??= self::createStub(ServarrLookupClient::class);

        return ServarrSyncGraph::service(
            $logger,
            $contextProcessor,
            $bulkClient,
            self::createStub(ServarrItemClient::class),
            $lookupClient,
            $tagClient,
            self::createStub(SonarrEpisodeClient::class),
            self::createStub(LidarrAlbumClient::class),
            self::createStub(LidarrTrackClient::class),
            self::createStub(LidarrTrackFileClient::class),
            $filesClient,
            $mediaRepository,
            $titleRepository,
            $probeRepository,
            self::createStub(ServarrQualityProfileClient::class),
            $mergeService,
            $transaction,
            new ResultHandler($logger),
            $fetchFailures,
            self::createStub(LidarrArtistResolver::class),
            self::createStub(ScanExclusionPolicyFactory::class),
            $this->idleCustomFormatClient(),
            self::createStub(ServarrRootFolderRecorder::class),
            self::createStub(ServarrOwedPathSender::class),
            $this->owedReads ?? self::createStub(\App\MediaManager\MediaManagerOwedReads::class),
            self::createConfiguredStub(\App\Library\Identity\AbsoluteEpisodeLinks::class, ['linkTitle' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\MediaManager\SonarrFilePlacer::class, ['place' => \App\Core\Models\Result::successWithArray(['files' => [], 'entries' => []]), 'withAnotherFilesRecord' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\Connections\Servarr\Services\ServarrHistoryLookup::class, ['recentImports' => \App\Connections\Servarr\Models\ServarrHistoryImports::none()]),
            self::createStub(\App\Connections\Servarr\Resolution\ServarrTitlesElsewhere::class),
        );
    }

    /**
     * The probe repository writes Results, and Result is final so PHPUnit cannot fabricate
     * one. Every construction needs a mock that actually returns success.
     */
    private function probeRepositoryMock(): MediaManagerTitleAbsenceRepository
    {
        $probeRepository = self::createStub(MediaManagerTitleAbsenceRepository::class);
        $probeRepository->method('recordUnmatched')->willReturn(Result::success());
        $probeRepository->method('forget')->willReturn(Result::success());

        return $probeRepository;
    }

    private function idleCustomFormatClient(): ServarrCustomFormatClient
    {
        $client = self::createStub(ServarrCustomFormatClient::class);
        $client->method('list')->willReturn(Result::successWithArray([]));

        return $client;
    }

    /**
     * @return array<string, mixed>
     */
    private function connectedTitleRow(int $id, string $path): array
    {
        return [
            'id' => $id, 'title_path' => $path, 'connection_id' => null, 'remote_id' => null,
            'tags' => null, 'title' => null, 'release_date' => null, 'release_year' => null,
            'original_language' => null, 'status' => null, 'duration' => null, 'tvdb_id' => null,
            'tmdb_id' => null, 'imdb_id' => null, 'slug' => null, 'certification' => null,
            'genres' => null, 'remote_updated_at' => null,
        ];
    }

    /**
     * @param array<string, ServarrContext> $contextsByPath each title path's connection, or the one `$context` when empty
     * @param list<array<string, mixed>> $tags the tag list the app answers
     */
    private function syncForceWithCustomFormats(
        string $path,
        ServarrContext $context,
        ServarrCustomFormatClient $customFormatClient,
        MediaManagerSatelliteRepository $mediaRepository,
        ?ServarrFilesClient $filesClient = null,
        array $contextsByPath = [],
        array $tags = [],
    ): void {
        $contextsByPath = $contextsByPath === [] ? [$path => $context] : $contextsByPath;
        $items = [];
        foreach (array_keys($contextsByPath) as $index => $itemPath) {
            $items[PathNormalizer::normalize($itemPath)] = [
                'id' => 7 + $index, 'title' => 'Example', 'releaseDate' => '2026-01-01', 'year' => 2026,
                'originalLanguage' => ['name' => 'English'], 'status' => 'released', 'runtime' => 90,
                'tmdbId' => 123 + $index, 'imdbId' => 'tt123', 'titleSlug' => 'example-123', 'tags' => [], 'genres' => [],
            ];
        }

        $logger = self::createStub(LoggerInterface::class);
        $contextProcessor = self::createStub(ServarrContextProcessor::class);
        $contextProcessor->method('create')->willReturnCallback(static fn(string $titlePath): ?ServarrContext => $contextsByPath[$titlePath] ?? null);

        $bulkClient = self::createStub(ServarrBulkClient::class);
        $bulkClient->method('getAllItemsByPath')->willReturn(ServarrCatalog::fromItems($items));

        $tagClient = self::createStub(ServarrTagClient::class);
        $tagClient->method('getAllTags')->willReturn($tags);

        $titleRepository = self::createStub(MediaManagerTitleRepository::class);

        $titleRepository->method('release')->willReturn(Result::successWithBool(false));
        $titleRepository->method('heldTitleIds')->willReturn(Result::successWithArray([]));
        $titleRepository->method('holdsTitle')->willReturn(Result::successWithBool(false));
        $titleRepository->method('upsertTitle')->willReturn(Result::success('written', LogLevel::Debug)->withCategory('test'));
        $titleRepository->method('markTitleSyncIncomplete')->willReturn(Result::success());

        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $op): mixed => $op());

        $mergeService = self::createStub(MetadataMergeService::class);
        $mergeService->method('mergeTitles')->willReturn(Result::successWithInt(0, 'merged', LogLevel::Debug)->withCategory('test'));

        if ($filesClient === null) {
            $filesClient = self::createStub(ServarrFilesClient::class);
            $filesClient->method('getFiles')->willReturn([]);
        }

        $service = ServarrSyncGraph::service(
            $logger,
            $contextProcessor,
            $bulkClient,
            self::createStub(ServarrItemClient::class),
            self::createStub(ServarrLookupClient::class),
            $tagClient,
            self::createStub(SonarrEpisodeClient::class),
            self::createStub(LidarrAlbumClient::class),
            self::createStub(LidarrTrackClient::class),
            self::createStub(LidarrTrackFileClient::class),
            $filesClient,
            $mediaRepository,
            $titleRepository,
            $this->probeRepositoryMock(),
            self::createStub(ServarrQualityProfileClient::class),
            $mergeService,
            $transaction,
            new ResultHandler($logger),
            new ServarrFetchFailureTracker(),
            self::createStub(LidarrArtistResolver::class),
            $this->idleExclusionPolicyFactory(),
            $customFormatClient,
            self::createStub(ServarrRootFolderRecorder::class),
            self::createStub(ServarrOwedPathSender::class),
            $this->owedReads ?? self::createStub(\App\MediaManager\MediaManagerOwedReads::class),
            self::createConfiguredStub(\App\Library\Identity\AbsoluteEpisodeLinks::class, ['linkTitle' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\MediaManager\SonarrFilePlacer::class, ['place' => \App\Core\Models\Result::successWithArray(['files' => [], 'entries' => []]), 'withAnotherFilesRecord' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\Connections\Servarr\Services\ServarrHistoryLookup::class, ['recentImports' => \App\Connections\Servarr\Models\ServarrHistoryImports::none()]),
            self::createStub(\App\Connections\Servarr\Resolution\ServarrTitlesElsewhere::class),
        );

        $service->syncForce(preferBulkPathLookup: true);
    }

    private function idleExclusionPolicyFactory(): ScanExclusionPolicyFactory
    {
        $factory = self::createStub(ScanExclusionPolicyFactory::class);
        $factory->method('current')->willReturn(ScanExclusionPolicy::none());

        return $factory;
    }

    /** An artist folder cache whose writes all succeed, for a walk that records its folders. */
    private static function recordingFolderRepository(): MediaManagerArtistFolderRepository
    {
        $ok = Result::successWithInt(0, 'test', LogLevel::Debug)->withCategory('test');
        $repository = self::createStub(MediaManagerArtistFolderRepository::class);
        $repository->method('recordArtistFolders')->willReturn($ok);
        $repository->method('recordNoArtist')->willReturn($ok);
        $repository->method('pruneOlderThan')->willReturn($ok);

        return $repository;
    }
}
