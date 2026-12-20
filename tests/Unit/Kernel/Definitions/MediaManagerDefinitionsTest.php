<?php

declare(strict_types=1);

namespace Tests\Unit\Kernel\Definitions;

use App\Connections\Registry\ConnectionPortRegistry;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Resolution\ServarrTitleListing;
use App\Connections\Servarr\Services\FilenameLayoutPuller;
use App\Connections\Servarr\Services\LidarrFolderRescan;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrPathContexts;
use App\Connections\Servarr\Services\ServarrSyncService;
use App\Connections\Servarr\Services\ServarrTitleAdder;
use App\Connections\Servarr\Services\ServarrTitleCommands;
use App\Connections\Servarr\Services\ServarrTitleRecords;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Connections\Servarr\Updates\ServarrSyncCoordinator;
use App\Connections\Servarr\Updates\ServarrTitleRemovalProcessor;
use App\Connections\Servarr\Updates\ServarrTrashUnmonitorProcessor;
use App\Core\Logging\LoggerInterface;
use App\Kernel\Definitions\MediaManagerDefinitions;
use App\MediaManager\MediaManagerChangeSink;
use App\MediaManager\MediaManagerFileLanguageEditors;
use App\MediaManager\MediaManagerFilenameLayoutSources;
use App\MediaManager\MediaManagerFileReaders;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerFolderRenamers;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\MediaManagerScanSyncs;
use App\MediaManager\MediaManagerTitleAdders;
use App\MediaManager\MediaManagerTitleListings;
use App\MediaManager\MediaManagerTitleRemovers;
use App\MediaManager\MediaManagerTitleRescans;
use App\MediaManager\MediaManagerTitleTaggers;
use App\MediaManager\MediaManagerTrashUnmonitors;
use DI\Container;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaManager\RecordingFileRecords;

/** Each media manager port reaches the services the connection modules list. */
final class MediaManagerDefinitionsTest extends TestCase
{
    public function testTheScanSyncOfEachMediaManagerTypeIsTheServarrSync(): void
    {
        $sync = (new \ReflectionClass(ServarrSyncService::class))->newInstanceWithoutConstructor();
        $syncs = $this->container([ServarrSyncService::class => $sync])->get(MediaManagerScanSyncs::class);

        self::assertInstanceOf(MediaManagerScanSyncs::class, $syncs);
        foreach (['radarr', 'sonarr', 'lidarr'] as $type) {
            self::assertSame($sync, $syncs->forType($type), $type);
        }
        self::assertNull($syncs->forType('plex'));
    }

    public function testThePathContextsAskTheServarrAdapter(): void
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        $processor = self::createStub(ServarrContextProcessor::class);
        $processor->method('create')->willReturn(new ServarrContext($meta, '/series/show', 'http://sonarr.test', 'key', 1, 'Main'));

        $contexts = $this->container([ServarrPathContexts::class => new ServarrPathContexts($processor)])
            ->get(MediaManagerPathContexts::class);

        self::assertInstanceOf(MediaManagerPathContexts::class, $contexts);
        self::assertSame('Main', $contexts->contextFor('/series/show')?->connectionName);
    }

    public function testTheChangeSinkReachesTheServarrCoordinator(): void
    {
        $processor = $this->createMock(ServarrProcessor::class);
        $processor->expects(self::once())->method('rescan')->with('/movies/copy');
        $coordinator = new ServarrSyncCoordinator($processor, self::createStub(LoggerInterface::class), self::createStub(\App\Connections\Servarr\Updates\ServarrRefreshPassGuard::class), self::createStub(\App\Connections\Servarr\Services\ServarrSyncService::class), new RecordingFileRecords());

        $sink = $this->container([ServarrSyncCoordinator::class => $coordinator])->get(MediaManagerChangeSink::class);

        self::assertInstanceOf(MediaManagerChangeSink::class, $sink);
        $sink->afterCopy(['/movies/copy']);
    }

    /**
     * Each task capability's registry serves the types the Servarr service for it declares, in
     * its order. Rescan, file rename and the filename layout refresh are Sonarr's and Radarr's, and
     * maintenance refreshes Sonarr's layout first.
     */
    public function testEachTaskCapabilityServesTheTypesItsServarrServiceDeclares(): void
    {
        $container = $this->container([]);
        $expected = [
            MediaManagerTitleRescans::class          => [
                ['sonarr' => ServarrTitleCommands::class, 'radarr' => ServarrTitleCommands::class, 'lidarr' => LidarrFolderRescan::class],
                ['sonarr', 'radarr', 'lidarr'],
            ],
            MediaManagerFileRenamers::class          => [ServarrTitleCommands::class, ['sonarr', 'radarr']],
            MediaManagerFolderRenamers::class        => [ServarrTitleRecords::class, ['radarr', 'sonarr', 'lidarr']],
            MediaManagerTitleTaggers::class          => [ServarrTitleRecords::class, ['radarr', 'sonarr', 'lidarr']],
            MediaManagerFileLanguageEditors::class   => [ServarrTitleRecords::class, ['radarr', 'sonarr', 'lidarr']],
            MediaManagerFileReaders::class           => [ServarrTitleRecords::class, ['radarr', 'sonarr', 'lidarr']],
            MediaManagerTitleRemovers::class         => [ServarrTitleRemovalProcessor::class, ['radarr', 'sonarr', 'lidarr']],
            MediaManagerTitleAdders::class           => [ServarrTitleAdder::class, ['radarr', 'sonarr', 'lidarr']],
            MediaManagerTrashUnmonitors::class       => [ServarrTrashUnmonitorProcessor::class, ['radarr', 'sonarr', 'lidarr']],
            MediaManagerFilenameLayoutSources::class => [FilenameLayoutPuller::class, ['sonarr', 'radarr']],
            MediaManagerTitleListings::class         => [ServarrTitleListing::class, ['radarr', 'sonarr', 'lidarr']],
        ];

        foreach ($expected as $registryClass => [$serviceClass, $types]) {
            $registry = $container->get($registryClass);
            self::assertInstanceOf(ConnectionPortRegistry::class, $registry);
            self::assertSame($types, $registry->types(), $registryClass);
            foreach ($types as $type) {
                $expectedClass = is_array($serviceClass) ? $serviceClass[$type] : $serviceClass;
                self::assertInstanceOf($expectedClass, $registry->forType($type), $registryClass . ' ' . $type);
            }
            self::assertNull($registry->forType('plex'), $registryClass);
        }
    }

    public function testWebhookReadersReachTheServarrModuleInCatalogOrder(): void
    {
        $readers = $this->container([])->get(\App\MediaManager\MediaManagerWebhookReaders::class);
        self::assertInstanceOf(\App\MediaManager\MediaManagerWebhookReaders::class, $readers);
        self::assertSame(['radarr', 'sonarr', 'lidarr'], $readers->types());
        foreach ($readers->types() as $type) {
            self::assertInstanceOf(\App\Connections\Servarr\ServarrWebhookReader::class, $readers->forType($type));
        }
        self::assertNull($readers->forType('bazarr'));
        self::assertNull($readers->forType('plex'));
    }

    /** @param array<string, object> $services */
    private function container(array $services): Container
    {
        $defaults = [
            ServarrSyncService::class => (new \ReflectionClass(ServarrSyncService::class))->newInstanceWithoutConstructor(),
            ServarrPathContexts::class => new ServarrPathContexts(self::createStub(ServarrContextProcessor::class)),
            ServarrSyncCoordinator::class => new ServarrSyncCoordinator(self::createStub(ServarrProcessor::class), self::createStub(LoggerInterface::class), self::createStub(\App\Connections\Servarr\Updates\ServarrRefreshPassGuard::class), self::createStub(\App\Connections\Servarr\Services\ServarrSyncService::class), new RecordingFileRecords()),
        ];
        foreach ([ServarrTitleCommands::class, LidarrFolderRescan::class, ServarrTitleRecords::class, ServarrTitleRemovalProcessor::class, ServarrTitleAdder::class, ServarrTrashUnmonitorProcessor::class, FilenameLayoutPuller::class, ServarrTitleListing::class] as $class) {
            $defaults[$class] = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        }

        return new Container(array_merge(MediaManagerDefinitions::definitions(), $defaults, $services));
    }
}
