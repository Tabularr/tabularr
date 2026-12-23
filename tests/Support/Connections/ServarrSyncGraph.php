<?php

declare(strict_types=1);

namespace Tests\Support\Connections;

use App\Connections\Registry\ConnectionRunWatch;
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
use App\Connections\Servarr\Resolution\LidarrArtistResolver;
use App\Connections\Servarr\Resolution\ServarrRunTitleReads;
use App\Connections\Servarr\Resolution\ServarrTitlesElsewhere;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrHistoryLookup;
use App\Connections\Servarr\Services\ServarrRootFolderRecorder;
use App\Connections\Servarr\Services\ServarrSyncService;
use App\Connections\Servarr\Sync\LidarrSyncAdapter;
use App\Connections\Servarr\Sync\RadarrSyncAdapter;
use App\Connections\Servarr\Sync\ServarrFilesOnDisk;
use App\Connections\Servarr\Sync\ServarrFileSync;
use App\Connections\Servarr\Sync\ServarrItemMapper;
use App\Connections\Servarr\Sync\ServarrItemReconcile;
use App\Connections\Servarr\Sync\ServarrSyncPass;
use App\Connections\Servarr\Sync\ServarrSyncWrites;
use App\Connections\Servarr\Sync\ServarrTitleVerdicts;
use App\Connections\Servarr\Sync\SonarrSyncAdapter;
use App\Connections\Servarr\Updates\ServarrOwedPathSender;
use App\Core\Files\DiskQuestions;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LoggerInterface;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\AbsoluteEpisodeLinks;
use App\Library\Merge\MetadataMergeService;
use App\Library\Scanner\ScanFence;
use App\MediaManager\MediaManagerOwedReads;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleAbsenceRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;
use App\MediaManager\SonarrFilePlacer;

/**
 * Builds the media manager sync with every part it is made of, its shared reconcile and the
 * adapters of Sonarr, Radarr, and Lidarr, from the clients and repositories a test hands over,
 * so each test hands its doubles to the part that uses them as the container does.
 */
final class ServarrSyncGraph
{
    public static function service(
        LoggerInterface         $logger,
        ServarrContextProcessor $servarrContextProcessor,
        ServarrBulkClient       $servarrBulkClient,
        ServarrItemClient       $servarrItemClient,
        ServarrLookupClient     $servarrLookupClient,
        ServarrTagClient        $servarrTagClient,
        SonarrEpisodeClient     $sonarrEpisodeClient,
        LidarrAlbumClient       $lidarrAlbumClient,
        LidarrTrackClient       $lidarrTrackClient,
        LidarrTrackFileClient   $lidarrTrackFileClient,
        ServarrFilesClient      $servarrFilesClient,
        MediaManagerSatelliteRepository $mediaManagerSatelliteRepository,
        MediaManagerTitleRepository $servarrTitleRepository,
        MediaManagerTitleAbsenceRepository $mediaManagerTitleAbsenceRepository,
        ServarrQualityProfileClient $servarrQualityProfileClient,
        MetadataMergeService    $metadataMergeService,
        MediaWriteTransaction   $mediaWriteTransaction,
        ResultHandler           $resultHandler,
        ServarrFetchFailureTracker $fetchFailures,
        LidarrArtistResolver    $lidarrArtistResolver,
        ScanExclusionPolicyFactory $exclusionPolicyFactory,
        ServarrCustomFormatClient $customFormatClient,
        ServarrRootFolderRecorder $rootFolderRecorder,
        ServarrOwedPathSender   $owedPaths,
        MediaManagerOwedReads   $owedReads,
        AbsoluteEpisodeLinks    $absoluteLinks,
        SonarrFilePlacer        $filePlacer,
        ServarrHistoryLookup    $historyLookup,
        ServarrTitlesElsewhere  $titlesElsewhere,
        ?HostPlatform $hostPlatform = null,
        ?ConnectionRunWatch $runWatch = null,
        ?ServarrRunTitleReads $runReads = null,
        ?ServarrFilesOnDisk $filesOnDisk = null,
    ): ServarrSyncService {
        $filesOnDisk ??= new ServarrFilesOnDisk(new UnreachableRootGuard($logger, new SystemMonotonicClock(), new DiskQuestions($logger)));
        $writes = new ServarrSyncWrites($logger, $servarrTagClient, $mediaManagerSatelliteRepository, $servarrTitleRepository, $mediaWriteTransaction, $resultHandler, $fetchFailures, $customFormatClient);
        $files = new ServarrFileSync($logger, $mediaManagerSatelliteRepository, $mediaWriteTransaction, $resultHandler, $fetchFailures, $exclusionPolicyFactory, $hostPlatform);
        $verdicts = new ServarrTitleVerdicts($mediaManagerSatelliteRepository, $servarrTitleRepository, $resultHandler, $titlesElsewhere);
        $mapper = new ServarrItemMapper($logger, $servarrQualityProfileClient);
        $items = new ServarrItemReconcile($logger, $servarrContextProcessor, $mediaManagerSatelliteRepository, $servarrTitleRepository, $mediaWriteTransaction, $resultHandler, $fetchFailures, $servarrLookupClient, $historyLookup, $writes, $files, $verdicts, $runReads);

        return new ServarrSyncService(
            $logger,
            $servarrContextProcessor,
            $servarrBulkClient,
            $servarrLookupClient,
            $mediaManagerSatelliteRepository,
            $servarrTitleRepository,
            $mediaManagerTitleAbsenceRepository,
            $metadataMergeService,
            $mediaWriteTransaction,
            $resultHandler,
            $rootFolderRecorder,
            $owedPaths,
            $owedReads,
            $verdicts,
            $filesOnDisk,
            new SonarrSyncAdapter($logger, $servarrBulkClient, $servarrItemClient, $servarrFilesClient, $sonarrEpisodeClient, $mediaManagerSatelliteRepository, $mediaWriteTransaction, $resultHandler, $absoluteLinks, $filePlacer, $mapper, $items),
            new RadarrSyncAdapter($servarrBulkClient, $servarrItemClient, $servarrFilesClient, $mapper, $items),
            new LidarrSyncAdapter($logger, $servarrContextProcessor, $servarrBulkClient, $servarrItemClient, $servarrTagClient, $lidarrAlbumClient, $lidarrTrackClient, $lidarrTrackFileClient, $servarrFilesClient, $servarrQualityProfileClient, $mediaManagerSatelliteRepository, $servarrTitleRepository, $mediaWriteTransaction, $resultHandler, $fetchFailures, $lidarrArtistResolver, $historyLookup, $owedReads, $writes, $files, $filesOnDisk),
            $runWatch,
        );
    }

    /**
     * A pass of the sync as a whole-library force pass opens it, with the service's own path
     * checks, for a test that runs one step of the sync alone.
     *
     * @param list<string> $libraryFolders
     */
    public static function passOf(ServarrSyncService $service, bool $forceCompare = true, bool $allowTargetedLookup = false, bool $preferBulkPathLookup = false, ?ScanFence $catalogFence = null, array $libraryFolders = []): ServarrSyncPass
    {
        return new ServarrSyncPass(
            $forceCompare,
            $allowTargetedLookup,
            $preferBulkPathLookup,
            $catalogFence ?? ScanFence::everyLibrary(),
            $libraryFolders,
            [],
            (new \ReflectionMethod(ServarrSyncService::class, 'titlePathFor'))->getClosure($service),
        );
    }

    /**
     * The part of the sync of the given class, found by walking the parts each holds, so a test
     * reaches the part that holds a step of the sync.
     *
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    public static function partOf(object $whole, string $class): object
    {
        return self::find($whole, $class, []) ?? \PHPUnit\Framework\Assert::fail('The sync holds no ' . $class . '.');
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @param array<int, true> $seen
     * @return T|null
     */
    private static function find(object $object, string $class, array $seen): ?object
    {
        if ($object instanceof $class) {
            return $object;
        }
        $seen[spl_object_id($object)] = true;
        foreach ((new \ReflectionObject($object))->getProperties() as $property) {
            if (!$property->isInitialized($object)) {
                continue;
            }
            $values = $property->getValue($object);
            foreach (is_array($values) ? $values : [$values] as $value) {
                if (is_object($value) && !isset($seen[spl_object_id($value)]) && str_starts_with($value::class, 'App\\Connections\\Servarr\\')) {
                    $found = self::find($value, $class, $seen);
                    if ($found !== null) {
                        return $found;
                    }
                }
            }
        }

        return null;
    }
}
