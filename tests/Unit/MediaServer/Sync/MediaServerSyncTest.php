<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Sync;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Library\Libraries\LibraryPathCache;
use App\Library\Merge\MetadataMergeService;
use App\MediaServer\MediaServerService;
use App\MediaServer\Repositories\MediaServerOwedReadRepository;
use App\MediaServer\Repositories\MediaServerUnmatchedSyncRepository;
use App\MediaServer\Sync\MediaServerAdapters;
use App\MediaServer\Sync\MediaServerLibrary;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\Sync\MediaServerSyncPipeline;
use App\MediaServer\Sync\MediaServerSyncRequest;
use App\MediaServer\ValueObjects\MediaServerLibraryState;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\FakeMediaServerSyncAdapter;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaServerSatelliteDatabase;

/**
 * The entry points reach the adapter the registry holds for the connection's type, build its
 * options from the request, and pass the request's pass knobs to the pipeline. The fake
 * adapter serves `fakeserver`, a media server type no module of the app declares, so a type
 * reaches the pipeline through its descriptor alone.
 */
final class MediaServerSyncTest extends TestCase
{
    use MediaServerSatelliteDatabase;

    private const string OLD = '2000-01-01 00:00:00';

    private SpyLogger $logger;

    protected function setUp(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('fakeserver', ConnectionRole::MediaServer, 'FakeServer', 9100, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([...ConnectionsDefinitions::MODULES, FakeConnectionModule::class]);
        $this->setUpSatelliteDatabase();
        $this->logger = new SpyLogger();
        $old = self::OLD;
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'fake_main', 'FakeServer', 'fakeserver')");
        $db->exec("INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES (1, 'Movie', '/media/Movie', '{$old}', '{$old}')");
        // A row no run has restamped, in library 1, which a sweep of library 1 deletes.
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (1, 1, 'fakeserver', '1', '99', 'movie', '{$old}', '{$old}')");
    }

    protected function tearDown(): void
    {
        FakeConnectionModule::$descriptors = [];
        ConnectionTypes::install(ConnectionsDefinitions::MODULES);
    }

    public function testSyncAllReachesTheAdapterTheRegistryHoldsForTheType(): void
    {
        $adapter = $this->adapter();
        $request = new MediaServerSyncRequest(checkFiles: true, enrichLeaves: true, fullWalk: false);

        $out = $this->sync(['fakeserver' => $adapter])->syncAll(MediaServerService::from('fakeserver'), $request);

        self::assertSame(['fake_main'], array_keys($out));
        self::assertSame([$request], $adapter->requests);
        self::assertSame(['openWalk', 'listLibraries', 'finishWalks'], $adapter->calls);
        self::assertSame(['1'], $adapter->walked);
        self::assertSame(1, $out['fake_main']->getSwept(), 'The default request is a full sync with the sweep.');
    }

    public function testSyncAllPassesTheRequestsPassKnobsToThePipeline(): void
    {
        $adapter = $this->adapter();

        $out = $this->sync(['fakeserver' => $adapter])->syncAll(MediaServerService::from('fakeserver'), new MediaServerSyncRequest(sweep: false));

        self::assertSame(['1'], $adapter->walked);
        self::assertSame(0, $out['fake_main']->getSwept());
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles'));
    }

    public function testAScopedSyncFetchesTheKnownTitleThroughTheAdapter(): void
    {
        $old = self::OLD;
        $this->seedTitleChain(2, '/media/Film', '/media/Film/film.mkv');
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (2, 1, 'fakeserver', '1', '100', 'movie', '{$old}', '{$old}')");
        $adapter = $this->adapter();
        $request = new MediaServerSyncRequest(sweep: false, respectWatermark: true);

        $out = $this->sync(['fakeserver' => $adapter])->syncScopedForPaths(MediaServerService::from('fakeserver'), ['/media/Film'], $request);

        self::assertSame(['fake_main'], array_keys($out));
        self::assertSame([$request], $adapter->requests);
        self::assertSame(['100'], $adapter->targetedRemoteIds);
    }

    public function testSyncConnectionWalksOnlyTheLibrariesInItsScope(): void
    {
        $adapter = $this->adapter();

        $stats = $this->sync(['fakeserver' => $adapter])->syncConnection($this->fakeServer(), new MediaServerSyncRequest(sweep: false), ['/elsewhere']);

        self::assertSame([], $adapter->walked);
        self::assertSame(1, $stats->getSectionsOutOfScope());
    }

    public function testLibraryMarksComeFromTheAdapterForTheConnectionsType(): void
    {
        $adapter = $this->adapter();

        $marks = $this->sync(['fakeserver' => $adapter])->libraryMarks($this->fakeServer(), ['/media/Movie']);

        self::assertSame(['1' => ['mark' => 'uuid-1|500|500|500|500', 'scan' => '500', 'title_paths' => ['/media/Movie'], 'walked_through' => null, 'walked_mark' => '', 'state_read' => true]], $marks);
        self::assertSame(['listLibraries', 'libraryState'], $adapter->calls);
        self::assertNull($this->sync(['jellyfin' => $adapter])->libraryMarks($this->fakeServer(), ['/media/Movie']));
    }

    public function testATypeNoAdapterServesIsLoggedAndSyncsNothing(): void
    {
        $adapter = $this->adapter();
        $sync = $this->sync(['jellyfin' => $adapter]);

        self::assertSame([], $sync->syncAll(MediaServerService::from('fakeserver')));
        self::assertSame([], $sync->syncScopedForPaths(MediaServerService::from('fakeserver'), ['/media'], new MediaServerSyncRequest()));
        $stats = $sync->syncConnection($this->fakeServer());

        self::assertSame(1, $stats->getPagesFailed());
        self::assertSame([], $adapter->calls);
        self::assertSame(array_fill(0, 3, 'No sync adapter serves FakeServer.'), $this->logger->messagesAt(LogLevel::Error));
    }

    public function testAConnectionWhoseTypeIsNoMediaServerIsRefusedBeforeAnyRequest(): void
    {
        $adapter = $this->adapter();
        $connection = new Connection('sonarr_main', 'Sonarr', 'sonarr', true, 'sonarr.local', 8989, false, '', 'tok', '');

        $stats = $this->sync(['fakeserver' => $adapter])->syncConnection($connection);

        self::assertSame(1, $stats->getPagesFailed());
        self::assertSame([], $adapter->calls);
        self::assertSame(
            ['Connection sonarr_main has type "sonarr", which no media server sync supports.'],
            $this->logger->messagesAt(LogLevel::Error),
        );
    }

    private function adapter(): FakeMediaServerSyncAdapter
    {
        $library = new MediaServerLibrary(
            id: '1',
            name: 'Library 1',
            label: 'FakeServer/Library 1',
            kind: MediaKind::Movie,
            type: 'movie',
            locations: ['/media'],
            raw: [],
            listingState: new MediaServerLibraryState('1', 'uuid-1', 'Library 1', 'movie', 500, 500, 500),
        );

        return new FakeMediaServerSyncAdapter([$library], types: ['fakeserver']);
    }

    private function fakeServer(): Connection
    {
        return new Connection('fake_main', 'FakeServer', 'fakeserver', true, 'fake.local', 9100, false, '', 'tok', '');
    }

    /** @param array<string, FakeMediaServerSyncAdapter> $byType */
    private function sync(array $byType): MediaServerSync
    {
        return new MediaServerSync($this->pipeline(), new MediaServerAdapters($byType), $this->logger);
    }

    private function pipeline(): MediaServerSyncPipeline
    {
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();

        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('buildConnectionBaseUrl')->willReturn('http://fake.local:9100');
        $registry->method('getEnabledConnections')->willReturn([$this->fakeServer()]);

        $libraryPathCache = self::createStub(LibraryPathCache::class);
        $libraryPathCache->method('getAll')->willReturn(\App\Core\Models\Result::successWithArray([
            ['id' => 1, 'path' => '/media', 'media_type' => 'movie', 'title_depth' => 1, 'media_server_connection_ids' => [1]],
        ]));

        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitles')->willReturn(Result::successWithInt(0, 'merged', LogLevel::Debug)->withCategory('test'));

        $misses = self::createStub(MediaServerUnmatchedSyncRepository::class);
        $misses->method('recordMiss')->willReturn(Result::successWithInt(1));
        $misses->method('clear')->willReturn(Result::successWithInt(0));

        $owedReads = self::createStub(MediaServerOwedReadRepository::class);
        $owedReads->method('forgetConnection')->willReturn(Result::successWithInt(0));
        $owedReads->method('answered')->willReturn(Result::successWithArray([]));

        return new MediaServerSyncPipeline(
            $registry,
            new ConnectionRepository($this->mainDatabase(), $factory, $logger, $this->sweeps(), new \App\Connections\Registry\ConnectionDataClearRepository($this->mainDatabase(), $logger, $factory)),
            $libraryPathCache,
            $this->libraries(),
            $this->sweeps(),
            $this->largeLibraryTargets(),
            $merge,
            new ResultHandler($logger),
            $logger,
            $misses,
            $owedReads,
            self::createStub(\App\Library\Identity\MusicTagIdentityRefiner::class),
            new \App\MediaServer\Repositories\MediaServerTagRepository($this->mainDatabase(), $factory, $logger),
            self::createStub(\App\MediaServer\MediaServerPause::class),
        );
    }
}
