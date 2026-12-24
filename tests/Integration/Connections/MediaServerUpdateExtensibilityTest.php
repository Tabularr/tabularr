<?php

declare(strict_types=1);

namespace Tests\Integration\Connections;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\ResultHandler;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Library\Cleanup\LibraryDataPurger;
use App\Library\Libraries\LibraryRepository;
use App\Library\Merge\MetadataMergeService;
use App\Library\Services\UnparsedNameRereader;
use App\Library\Statistics\LibraryStatisticsCache;
use App\Library\TitleTags\Sync\TagSyncTrigger;
use App\Library\ValueObjects\ScanGates;
use App\MediaServer\MediaServerService;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\Sync\MediaServerSyncRequest;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\EpisodeMismatchNotifier;
use App\Tasks\System\LibraryScanSystemTask;
use App\Tasks\System\MediaServerSyncSystemTask;
use App\Web\Controllers\LibraryMaintenanceController;
use App\Web\Http\Request;
use App\Web\Presenters\LibraryVocabulary;
use App\Web\Presenters\MediaServerTypes;
use App\Web\Routing\Router;
use App\Web\Routing\RouteTable;
use App\Web\Services\LibraryScanService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\Connections\FakeServer\FakeServerModule;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * A media server type declared by its module alone gets its own Update from action: the force
 * preset, the scan-family task, the Sync task, the routes and the menu item.
 *
 * Each test installs `fakeserver` through {@see FakeConnectionModule} beside
 * `ConnectionsDefinitions::MODULES`, and restores the real catalog in `finally`.
 */
final class MediaServerUpdateExtensibilityTest extends TestCase
{
    private const string TYPE = 'fakeserver';

    /** The memoized folds of the catalog, which a test that changes the catalog must reset. */
    private const array MEMOIZED_CATALOGS = [
        MediaColumnReferenceCatalog::class,
        LibraryVocabulary::class,
        MediaTableMetadata::class,
        MetadataMergeService::class,
    ];

    public function testTheTypeGetsItsForcePresetAndScanFamilyTask(): void
    {
        $this->withFakeServer(false, function (): void {
            $registry = new TaskRegistry();

            self::assertSame('force-populate-fakeserver', ScanGates::mediaServerPreset(self::TYPE));
            self::assertEquals(new ScanGates(forcedMediaServers: [self::TYPE]), ScanGates::fromString('force-populate-fakeserver'));
            self::assertSame('force-populate-fakeserver', ScanGates::fromString('force-populate-fakeserver')->presetName());
            self::assertSame(FakeServerModule::UPDATE_TASK_KEY, $registry->forScanPreset('force-populate-fakeserver')?->getKey());
            self::assertSame(FakeServerModule::UPDATE_TASK_KEY, $registry->scanFamily()[9]->getKey());
            self::assertTrue($registry->isScanFamily(FakeServerModule::UPDATE_TASK_KEY));
        });
    }

    /** A type that walks from an incremental baseline re-reads every item when forced, as Jellyfin does. */
    public function testAnIncrementalWalkerIsForcedWithAFullWalk(): void
    {
        $this->withFakeServer(true, function (): void {
            self::assertEquals(
                new ScanGates(forcedMediaServers: [self::TYPE], fullMediaServerWalk: true),
                ScanGates::fromString('force-populate-fakeserver'),
            );
            self::assertTrue(MediaServerTypes::forBrowser()[3]['incrementalWalk'] ?? false);
        });
    }

    public function testTheTypeGetsItsGetLatestAndSyncTasks(): void
    {
        $this->withFakeServer(false, function (): void {
            $registry = new TaskRegistry();

            $update = $registry->get(FakeServerModule::UPDATE_TASK_KEY);
            self::assertNotNull($update);
            self::assertSame(LibraryScanSystemTask::class, $update->getClassName());
            self::assertSame('Get Latest from FakeServer', $update->getLabel());
            self::assertSame(
                'FakeServer data is read again for every library in scope that overlaps a Tabularr library. No file discovery, MediaInfo, Plex, Jellyfin, or Emby work runs.',
                $update->getDescription(),
            );
            self::assertSame(
                'Jellyfin data is read again for every library in scope that overlaps a Tabularr library. No file discovery, MediaInfo, Plex, Emby, or FakeServer work runs.',
                $registry->get(TaskKeys::scan('force-populate-jellyfin'))?->getDescription(),
            );

            $sync = $registry->get(FakeServerModule::SYNC_TASK_KEY);
            self::assertSame($sync, $registry->forMediaServerSync(self::TYPE));
            self::assertNotNull($sync);
            self::assertSame(MediaServerSyncSystemTask::class, $sync->getClassName());
            self::assertSame('Get Latest from All FakeServer Libraries', $sync->getLabel());
            self::assertSame(['run_time_limit_seconds'], array_keys($sync->getDefaultOptions()));
        });
    }

    public function testItsSyncTaskSyncsItsOwnType(): void
    {
        $this->withFakeServer(false, function (): void {
            $service = $this->createMock(MediaServerSync::class);
            $service->expects(self::once())->method('syncAll')
                ->with(MediaServerService::from(self::TYPE), new MediaServerSyncRequest())
                ->willReturn([]);
            $trigger = self::createStub(TagSyncTrigger::class);
            $logger = self::createStub(LoggerInterface::class);
            $task = new MediaServerSyncSystemTask($service, $logger, $trigger, new ResultHandler($logger), new TaskRegistry(), self::createStub(EpisodeMismatchNotifier::class), self::createStub(\App\Tasks\System\ChangedRowsAnnouncer::class), self::createStub(\App\Connections\Registry\ConnectionRegistry::class), self::createStub(\App\Connections\Registry\ConnectionReach::class));

            $result = $task->execute(
                new TaskExecutionContext(7, FakeServerModule::SYNC_TASK_KEY, [], [], null),
                self::createStub(TaskProgressReporter::class),
            );

            self::assertTrue($result->isSuccess(), $result->getMessage());
        });
    }

    /** The route of the real routing table launches the type's own task with its own preset. */
    public function testItsRouteLaunchesItsOwnTask(): void
    {
        $this->withFakeServer(false, function (): void {
            $launched = [];
            $router = $this->routerLaunchingInto($launched);

            $router->dispatch(new Request('POST', '/ui/libraries/force-media-server/fakeserver', [], [], ['path_id' => '10']));

            self::assertSame([
                [FakeServerModule::UPDATE_TASK_KEY, 'force-populate-fakeserver'],
            ], $launched);
        });
    }

    /** A path that names a connection of the type offers that type in its Get Latest Data submenu. */
    public function testTheLibrariesPageOffersItsGetLatestItem(): void
    {
        $this->withFakeServer(false, function (): void {
            $html = (new CheckedViewRenderer(dirname(__DIR__, 3) . '/src/Web/Views'))->render('pages/settings/libraries.php', [
                'libraries' => [['id' => 1, 'config_key' => 'movies', 'name' => 'Movies', 'description' => '', 'paths' => [
                    ['id' => 11, 'path' => '/media/movies', 'media_type' => 'movie', 'title_depth' => 1, 'media_servers' => ['fake_main']],
                ]]],
                'connections' => [],
                'all_connections' => [],
                'enabled_provider_services' => ['plex', self::TYPE],
                'library_stats' => [],
                'connection_names' => [],
                'connection_types' => ['fake_main' => self::TYPE],
                'inotify_supported' => true,
                'byteFormatter' => new ByteFormatter(),
            ]);

            self::assertStringContainsString('&quot;value&quot;:&quot;force-fakeserver&quot;,&quot;label&quot;:&quot;FakeServer&quot;', $html);
        });
    }

    /**
     * The real routing table, with a LibraryMaintenanceController whose task launches are
     * recorded as task id and preset pairs.
     *
     * @param list<array{string, string}> $launched
     */
    private function routerLaunchingInto(array &$launched): Router
    {
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('getPathById')->willReturn(Result::successWithArray(['id' => 10, 'library_id' => 1, 'path' => '/media/movies']));
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray([sys_get_temp_dir()]));
        $tasks = self::createStub(TaskHandler::class);
        $tasks->method('launch')->willReturnCallback(static function (array $input) use (&$launched): Result {
            $launched[] = [$input['task_key'], $input['scan_gates']];

            return Result::successWithArray(['job_id' => 7]);
        });
        $logger = self::createStub(LoggerInterface::class);
        $results = new ResultHandler($logger);
        $controller = new LibraryMaintenanceController(
            new LibraryScanService($libraries, self::createStub(\App\Library\Libraries\LibraryAffinityRefresh::class), $tasks, $results, $logger, new TaskRegistry()),
            $tasks,
            $libraries,
            self::createStub(LibraryDataPurger::class),
            self::createStub(UnparsedNameRereader::class),
            self::createStub(\App\Library\Services\FilmExtraItemMover::class),
            self::createStub(\App\Library\Services\FilmPartRenumberer::class),
            self::createStub(LibraryStatisticsCache::class),
            $results,
            $logger,
            self::createStub(\App\Library\OwedRefreshes\OwedRefreshSettler::class),
            new TaskRegistry(),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            new \App\MediaServer\Notify\RescanConnections(
                self::createStub(\App\Config\Registry\LibraryRegistry::class),
                self::createStub(\App\Connections\Registry\ConnectionRegistry::class),
            ),
            new \App\Library\Cleanup\AlbumsWithoutMediaCleaner(
                self::createStub(\App\Library\Identity\MediaIdentityPurgeRepository::class),
                new \App\Library\Extensions\AudioVideoExtensions(self::createStub(\App\Library\Extensions\ExtensionGroups::class)),
                self::createStub(LibraryDataPurger::class),
                $results,
            ),
            new \App\Tasks\System\PurgeScannedDataLauncher($tasks, new TaskRegistry(), $results),
        );

        $router = new Router();
        $register = new ReflectionMethod(RouteTable::class, 'register');
        $arguments = [];
        foreach ($register->getParameters() as $parameter) {
            $type = $parameter->getType();
            self::assertInstanceOf(ReflectionNamedType::class, $type);
            $name = $type->getName();
            self::assertTrue(class_exists($name), $name . ' must be a real class.');
            $arguments[] = match ($name) {
                Router::class => $router,
                LibraryMaintenanceController::class => $controller,
                default => (new ReflectionClass($name))->newInstanceWithoutConstructor(),
            };
        }
        $register->invokeArgs(null, $arguments);

        return $router;
    }

    /** Runs `$test` with `fakeserver` installed, and restores the real catalog after it. */
    private function withFakeServer(bool $incrementalWalk, \Closure $test): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor(self::TYPE, ConnectionRole::MediaServer, 'FakeServer', 9100, null, ScanRequests::Off, incrementalWalk: $incrementalWalk, updateTaskKey: FakeServerModule::UPDATE_TASK_KEY, syncTaskKey: FakeServerModule::SYNC_TASK_KEY),
        ];
        ConnectionTypes::install([...ConnectionsDefinitions::MODULES, FakeConnectionModule::class]);
        self::resetMemoizedCatalogs();
        try {
            $test();
        } finally {
            FakeConnectionModule::$descriptors = [];
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
            self::resetMemoizedCatalogs();
        }
    }

    private static function resetMemoizedCatalogs(): void
    {
        foreach (self::MEMOIZED_CATALOGS as $class) {
            foreach ((new ReflectionClass($class))->getProperties() as $property) {
                if ($property->isStatic() && str_ends_with($property->getName(), 'Memo')) {
                    $property->setValue(null, null);
                }
            }
        }
    }
}
