<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Sync;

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
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Resolution\LidarrArtistResolver;
use App\Connections\Servarr\Resolution\ServarrTitlePath;
use App\Connections\Servarr\Resolution\ServarrTitlesElsewhere;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrHistoryLookup;
use App\Connections\Servarr\Services\ServarrRootFolderRecorder;
use App\Connections\Servarr\Services\ServarrSyncService;
use App\Connections\Servarr\Sync\ServarrSyncPass;
use App\Connections\Servarr\Updates\ServarrOwedPathSender;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\AbsoluteEpisodeLinks;
use App\Library\Merge\MetadataMergeService;
use App\Library\Scanner\ScanFence;
use App\MediaManager\MediaManagerOwedReads;
use App\MediaManager\MediaManagerReadPace;
use App\MediaManager\MediaManagerReadPaces;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleAbsenceRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;
use App\MediaManager\SonarrFilePlacer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\ServarrSyncGraph;

/**
 * The owed reads a scan prices before its media manager passes, and the path checks a pass
 * builds for each connection.
 */
final class ServarrSyncOwedReadsTest extends TestCase
{
    /** @var list<string> the owed title folders whose read is due */
    private array $due = [];

    /** @var list<array<string, mixed>> the title rows at the owed folders */
    private array $rows = [];

    private ?MediaManagerReadPace $pace = null;
    private int $titleReads = 0;

    /** A scan over selected paths counts only the owed folders it holds, and leaves the rest for a scan that holds them. */
    public function testAScanOverSelectedPathsCountsOnlyTheOwedFoldersItHolds(): void
    {
        $this->due = ['/movies/Zulu (1964)', '/movies/Ran (1985)'];

        self::assertSame(1, $this->service()->countOwedTitles('radarr', ScanFence::selected(['/movies/Zulu (1964)'])));
        self::assertSame(2, $this->service()->countOwedTitles('radarr', ScanFence::everyLibrary()));
    }

    /** With nothing owed there is no artist list to read, and no title is looked up to say so. */
    public function testNothingOwedOwesNoArtistList(): void
    {
        self::assertFalse($this->service()->owesAnArtistList('lidarr', ScanFence::everyLibrary()));
        self::assertSame(0, $this->titleReads);
    }

    /** Only Lidarr's owed reads are priced, at the slowest pace of their connections, and nothing is priced while no pace is known. */
    public function testOwedReadsArePricedAtTheirConnectionsPaceForLidarrAlone(): void
    {
        $this->due = ['/music/M2M/Shades of Purple', '/music/M2M/The Big Room', '/movies/Zulu (1964)'];
        $this->rows = [['id' => 10, 'title_path' => '/music/M2M/Shades of Purple', 'artist_remote_id' => 3], ['id' => 20, 'title_path' => '/music/M2M/The Big Room', 'artist_remote_id' => 0]];
        $fence = ScanFence::everyLibrary();

        self::assertNull($this->service()->owedReadSeconds('lidarr', $fence));
        $this->pace = new MediaManagerReadPace(1_000_000, 100_000, 2_000_000);
        self::assertNull($this->service()->owedReadSeconds('radarr', $fence));
        // Two artists, one stored and one album without, two albums, and the list for the album without one.
        self::assertSame(4.2, $this->service()->owedReadSeconds('lidarr', $fence));
        $this->due = [];
        self::assertNull($this->service()->owedReadSeconds('lidarr', $fence));
    }

    /** Only a pass that walks artists keeps a read pace. */
    public function testOnlyLidarrHasAReadPace(): void
    {
        $this->pace = new MediaManagerReadPace(1, 2, 3);

        self::assertNull($this->service()->readPace('sonarr'));
        self::assertSame($this->pace, $this->service()->readPace('lidarr'));
    }

    /** A pass builds one path check for each connection, and one each time for a context without a connection. */
    public function testAPassBuildsOnePathCheckForEachConnection(): void
    {
        $built = 0;
        $pass = new ServarrSyncPass(true, false, false, ScanFence::everyLibrary(), [], [], static function (ServarrContext $context) use (&$built): ServarrTitlePath {
            $built++;
            return new ServarrTitlePath($context->getPathMappings());
        });
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        $connected = new ServarrContext($meta, '/movies', 'http://radarr.fixture', 'fixture-token', 1, 'Movies');
        $alone = new ServarrContext($meta, '/movies', 'http://radarr.fixture', 'fixture-token', null, 'Movies');

        $pass->titlePath($connected);
        $pass->titlePath($connected);
        self::assertSame(1, $built);
        $pass->titlePath($alone);
        $pass->titlePath($alone);
        self::assertSame(3, $built);
    }

    /** Each pass of the service reads the connection's path mappings again, so a mapping edited between runs takes effect. */
    public function testEachPassReadsThePathMappingsAgain(): void
    {
        $service = $this->service();
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        $before = new ServarrContext($meta, '/movies', 'http://radarr.fixture', 'fixture-token', 1, 'Movies', [['remote' => '/data/movies', 'local' => '/movies']]);
        $after = new ServarrContext($meta, '/movies', 'http://radarr.fixture', 'fixture-token', 1, 'Movies', [['remote' => '/srv/movies', 'local' => '/movies']]);

        self::assertSame(['/data/movies/Zulu'], ServarrSyncGraph::passOf($service)->pathMapper($before)->toRemoteCandidates('/movies/Zulu'));
        self::assertSame(['/srv/movies/Zulu'], ServarrSyncGraph::passOf($service)->pathMapper($after)->toRemoteCandidates('/movies/Zulu'));
    }

    private function service(): ServarrSyncService
    {
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $contexts = self::createStub(ServarrContextProcessor::class);
        $contexts->method('coveredLibraryPaths')->willReturnCallback(static fn(?string $type = null): array => match ($type) {
            'lidarr' => ['/music'],
            'radarr' => ['/movies'],
            default => ['/music', '/movies'],
        });
        $contexts->method('create')->willReturn(new ServarrContext($meta, '/music', 'http://lidarr.fixture', 'fixture-token', 4, 'Music'));
        $contexts->method('usableConnectionIds')->willReturn([4]);

        $repository = self::createStub(MediaManagerSatelliteRepository::class);
        $repository->method('findTitlesAtPaths')->willReturnCallback(function (): array {
            $this->titleReads++;
            return $this->rows;
        });
        $paces = self::createStub(MediaManagerReadPaces::class);
        $paces->method('slowest')->willReturnCallback(fn(): ?MediaManagerReadPace => $this->pace);
        $owedReads = self::createStub(MediaManagerOwedReads::class);
        $owedReads->method('due')->willReturnCallback(fn(): array => $this->due);
        $owedReads->method('paces')->willReturn($paces);
        $logger = self::createStub(LoggerInterface::class);

        return ServarrSyncGraph::service(
            $logger,
            $contexts,
            self::createStub(ServarrBulkClient::class),
            self::createStub(ServarrItemClient::class),
            self::createStub(ServarrLookupClient::class),
            self::createStub(ServarrTagClient::class),
            self::createStub(SonarrEpisodeClient::class),
            self::createStub(LidarrAlbumClient::class),
            self::createStub(LidarrTrackClient::class),
            self::createStub(LidarrTrackFileClient::class),
            self::createStub(ServarrFilesClient::class),
            $repository,
            self::createStub(MediaManagerTitleRepository::class),
            self::createStub(MediaManagerTitleAbsenceRepository::class),
            self::createStub(ServarrQualityProfileClient::class),
            self::createStub(MetadataMergeService::class),
            self::createStub(MediaWriteTransaction::class),
            new ResultHandler($logger),
            new ServarrFetchFailureTracker(),
            self::createStub(LidarrArtistResolver::class),
            self::createStub(ScanExclusionPolicyFactory::class),
            self::createStub(ServarrCustomFormatClient::class),
            self::createStub(ServarrRootFolderRecorder::class),
            self::createStub(ServarrOwedPathSender::class),
            $owedReads,
            self::createStub(AbsoluteEpisodeLinks::class),
            self::createStub(SonarrFilePlacer::class),
            self::createStub(ServarrHistoryLookup::class),
            self::createStub(ServarrTitlesElsewhere::class),
        );
    }
}
