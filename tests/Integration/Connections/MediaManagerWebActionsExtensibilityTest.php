<?php

declare(strict_types=1);

namespace Tests\Integration\Connections;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionProbe;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Connections\Servarr\Clients\ServarrCustomFormatClient;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrQualityDefinitionClient;
use App\Connections\Servarr\Services\FilenameLayoutPuller;
use App\Connections\Servarr\Services\ServarrConnectionContextFactory;
use App\Connections\Servarr\Services\ServarrLibraryRescan;
use App\Connections\Servarr\Services\ServarrReleaseEditor;
use App\Connections\Servarr\Services\ServarrReleaseEdits;
use App\Connections\Servarr\Services\ServarrReleasePayload;
use App\Connections\Servarr\Services\ServarrReleaseTargetFactory;
use App\Connections\Servarr\Services\VersionTagCustomFormatPusher;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Connections\Servarr\Updates\ServarrFileEditorProcessor;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Kernel\Definitions\MediaManagerDefinitions;
use App\Library\Libraries\LibraryRepository;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\Release\ReleaseFactsParser;
use App\Library\Services\LibraryConfigSyncService;
use App\MediaManager\MediaManagerFilenameLayoutSources;
use App\MediaManager\MediaManagerLibraryRescans;
use App\MediaManager\MediaManagerReleaseEditors;
use App\MediaManager\MediaManagerReleases;
use App\MediaManager\MediaManagerVersionTagFormatPushers;
use App\MediaManager\Models\MediaManagerFileRecord;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaProcessing\Metadata\VersionTagEditor;
use App\MediaProcessing\Metadata\VersionTagPlacement;
use App\MediaProcessing\Metadata\VersionTagPreview;
use App\MediaProcessing\Metadata\VersionTagStyle;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;
use App\MediaProcessing\Metadata\VersionTagWrap;
use App\Realtime\Mercure\MercureSettings;
use App\Web\Controllers\ConnectionsController;
use App\Web\Controllers\VersionTagSettingsController;
use App\Web\Http\Request;
use App\Web\Presenters\VersionTagSettingsPresenter;
use App\Web\Services\ReleaseEditService;
use App\Web\Services\ReleaseEditStateFactory;
use App\Web\Services\WebUrlIdentityProbe;
use App\Web\Templating\ViewRenderer;
use DI\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\MediaManager\FakeManager;
use Tests\Support\MediaManager\FakeManagerLibraryRescan;
use Tests\Support\MediaManager\FakeManagerReleaseEditor;
use Tests\Support\MediaManager\FakeManagerVersionTagFormatPusher;

/**
 * A media manager installed beside the shipped modules reaches the web actions through their ports.
 *
 * `fakemanager` is installed through {@see FakeConnectionModule} with or without each port
 * service. Without one, Release Info and the version tag push answer it as they answer Lidarr,
 * and the connections rescan as it answers Tdarr. With one, they reach the fake through the
 * production DI definitions.
 */
final class MediaManagerWebActionsExtensibilityTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private const int FAKE_FILE = 1;

    private const int LIDARR_FILE = 2;

    /** @var array<int, string> */
    private const array PATHS = [self::FAKE_FILE => '/music/Fake/01.flac', self::LIDARR_FILE => '/music/Lidarr/01.flac'];

    /** @return iterable<string, array{bool}> */
    public static function withAndWithoutThePort(): iterable
    {
        yield 'without the port' => [false];
        yield 'with the port' => [true];
    }

    #[DataProvider('withAndWithoutThePort')]
    public function testReleaseInfoAnswersTheFakeAsLidarrOrReachesItsEditor(bool $withPort): void
    {
        $editor = new FakeManagerReleaseEditor();
        $this->withFakeManager($withPort ? [FakeManagerReleaseEditor::class] : [], function () use ($editor, $withPort): void {
            $satellites = self::createStub(MediaManagerSatelliteRepository::class);
            $satellites->method('findFileByMediaFileId')->willReturnCallback(static fn(int $id): MediaManagerFileRecord => self::assertSucceeded(MediaManagerFileRecord::fromRow([
                'media_file_id' => $id, 'connection_id' => $id, 'remote_file_id' => '7',
                'service' => $id === self::FAKE_FILE ? FakeManager::TYPE : 'lidarr',
            ])));
            $releases = self::createStub(MediaFileReleaseRepository::class);
            $releases->method('findByMediaFileIds')->willReturn(Result::successWithArray([]));
            $releases->method('saveEdited')->willReturn(Result::successWithInt(2));
            $editors = $this->container($this->registry(), $satellites, $editor)->get(MediaManagerReleaseEditors::class);
            self::assertInstanceOf(MediaManagerReleaseEditors::class, $editors);
            $service = new ReleaseEditService(
                $releases,
                new ReleaseFactsParser(),
                new MediaManagerReleases($editors, $satellites),
                new ResultHandler(self::createStub(LoggerInterface::class)),
                new ReleaseEditStateFactory(),
            );

            $loaded = $service->load(self::PATHS);
            self::assertTrue($loaded->isSuccess());
            $remote = $loaded->getValue()->remote;
            $lidarrAnswer = 'No Sonarr or Radarr file match. Run Scan & Update to refresh file matches.';
            self::assertSame($lidarrAnswer, $remote->unavailable[self::LIDARR_FILE]);
            if (!$withPort) {
                self::assertSame([], $remote->targets);
                self::assertSame($lidarrAnswer, $remote->unavailable[self::FAKE_FILE]);
                self::assertSame([], $editor->inspected);
                return;
            }

            self::assertSame([self::FAKE_FILE], array_keys($remote->targets));
            self::assertArrayNotHasKey(self::FAKE_FILE, $remote->unavailable);
            self::assertSame([[self::FAKE_FILE => self::PATHS[self::FAKE_FILE]]], $editor->inspected);
            $saved = $service->save($loaded->getValue(), ['release_group' => 'NEW'], [], true);
            self::assertTrue($saved->isSuccess());
            self::assertSame(1, $saved->getValue()->remoteUpdated);
            self::assertSame([[self::FAKE_FILE => ['group' => 'NEW']]], $editor->updated);
        });
    }

    #[DataProvider('withAndWithoutThePort')]
    public function testTheVersionTagPushAnswersTheFakeAsLidarrOrReachesItsPusher(bool $withPort): void
    {
        $pusher = new FakeManagerVersionTagFormatPusher();
        $this->withFakeManager($withPort ? [FakeManagerVersionTagFormatPusher::class] : [], function () use ($pusher, $withPort): void {
            $push = function (string $type) use ($pusher): string {
                $connection = self::connection($type);
                $pushers = $this->container($this->registry($connection), null, $pusher)->get(MediaManagerVersionTagFormatPushers::class);
                self::assertInstanceOf(MediaManagerVersionTagFormatPushers::class, $pushers);
                $response = $this->versionTagController($this->registry($connection), $pushers)->pushCustomFormats(new Request('POST', '/push', body: [
                    'tasks.version_tag.prefix' => 'AB', 'tasks.version_tag.servarr_format_count' => '2',
                ]));
                self::assertSame(200, $response->getStatusCode());
                return $response->getBody();
            };

            if (!$withPort) {
                $lidarr = $push('lidarr');
                self::assertSame(
                    '<div class="callout callout--danger callout--sm">' . \App\Web\Config\Icon::StatusError->html()
                    . '<span>No usable Sonarr or Radarr connection.</span></div>',
                    $lidarr,
                );
                self::assertSame($lidarr, $push(FakeManager::TYPE));
                self::assertSame([], $pusher->pushes);
                return;
            }

            self::assertSame(
                '<div class="callout callout--success callout--sm">' . \App\Web\Config\Icon::StatusSuccess->html()
                . '<span>Fake: created ABv1.</span></div>',
                $push(FakeManager::TYPE),
            );
            self::assertSame([['AB', 2]], $pusher->pushes);
        });
    }

    #[DataProvider('withAndWithoutThePort')]
    public function testTheConnectionsRescanAnswersTheFakeAsTdarrOrReachesItsRescan(bool $withPort): void
    {
        $rescan = new FakeManagerLibraryRescan();
        $this->withFakeManager($withPort ? [FakeManagerLibraryRescan::class] : [], function () use ($rescan, $withPort): void {
            $registry = $this->registry(self::connection('tdarr'), self::connection(FakeManager::TYPE));
            $container = $this->container($registry, null, $rescan);
            $rescans = $container->get(MediaManagerLibraryRescans::class);
            self::assertInstanceOf(MediaManagerLibraryRescans::class, $rescans);
            $controller = $this->connectionsController($registry, $container, $rescans);
            $answer = static function (string $id) use ($controller): array {
                $response = $controller->rescanConnection(new Request('POST', '/settings/connections/rescan', body: ['id' => $id]));
                return [$response->getStatusCode(), json_decode($response->getBody(), true)];
            };

            $tdarr = $answer('tdarr');
            self::assertSame([400, ['ok' => false, 'error' => 'No Sonarr, Radarr, or Lidarr connection has this ID.']], $tdarr);
            if (!$withPort) {
                self::assertSame(['sonarr', 'radarr', 'lidarr'], $rescans->types());
                self::assertSame($tdarr, $answer(FakeManager::TYPE));
                self::assertSame([], $rescan->rescanned);
                return;
            }

            self::assertSame(['sonarr', 'radarr', 'lidarr', FakeManager::TYPE], $rescans->types());
            self::assertSame([200, ['ok' => true, 'message' => 'Fake was asked to rescan every album.']], $answer(FakeManager::TYPE));
            self::assertSame([FakeManager::TYPE], $rescan->rescanned);
        });
    }

    /**
     * Installs `fakemanager` beside the shipped modules with these services, and restores the real
     * catalog after the test.
     *
     * @param list<class-string> $services
     */
    private function withFakeManager(array $services, \Closure $test): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor(FakeManager::TYPE, ConnectionRole::MediaManager, 'Fake Manager', 1234, null, ScanRequests::All, MediaKind::Music),
        ];
        FakeConnectionModule::$services = $services;
        try {
            ConnectionTypes::install([...ConnectionsDefinitions::MODULES, FakeConnectionModule::class]);
            $test();
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
            FakeConnectionModule::$descriptors = [];
            FakeConnectionModule::$services = [];
        }
    }

    /** The production media manager definitions, with the Servarr services built over doubles and the fake's instance. */
    private function container(ConnectionRegistry $registry, ?MediaManagerSatelliteRepository $satellites, object $fake): Container
    {
        $handler = new ResultHandler(self::createStub(LoggerInterface::class));
        $contexts = new ServarrConnectionContextFactory($registry);
        $satellites ??= self::createStub(MediaManagerSatelliteRepository::class);

        return new Container([
            ...MediaManagerDefinitions::definitions(),
            $fake::class => $fake,
            FilenameLayoutPuller::class => self::createStub(FilenameLayoutPuller::class),
            ServarrLibraryRescan::class => new ServarrLibraryRescan($contexts, self::createStub(ServarrCommandProcessor::class)),
            ServarrReleaseEdits::class => new ServarrReleaseEdits(new ServarrReleaseEditor(
                $satellites,
                $this->connectionRepository(),
                $registry,
                $contexts,
                self::createStub(ServarrFilesClient::class),
                self::createStub(ServarrQualityDefinitionClient::class),
                self::createStub(ServarrFileEditorProcessor::class),
                $handler,
                new ServarrReleaseTargetFactory(),
            ), new ServarrReleasePayload()),
            VersionTagCustomFormatPusher::class => new VersionTagCustomFormatPusher(
                new ProviderAvailability($registry),
                $contexts,
                self::createStub(ServarrCustomFormatClient::class),
                $satellites,
                $this->styleFactory(),
                self::createStub(Config::class),
                $handler,
            ),
        ]);
    }

    private function versionTagController(ConnectionRegistry $registry, MediaManagerVersionTagFormatPushers $pushers): VersionTagSettingsController
    {
        $presenter = self::createStub(VersionTagSettingsPresenter::class);

        return new VersionTagSettingsController(
            new ResultHandler(self::createStub(LoggerInterface::class)),
            new VersionTagPreview(new VersionTagEditor()),
            $this->styleFactory(),
            $presenter,
            new MediaManagerFilenameLayoutSources([]),
            $pushers,
        );
    }

    private function connectionsController(ConnectionRegistry $registry, Container $container, MediaManagerLibraryRescans $rescans): ConnectionsController
    {
        $sources = $container->get(MediaManagerFilenameLayoutSources::class);
        self::assertInstanceOf(MediaManagerFilenameLayoutSources::class, $sources);
        $ledger = self::createStub(ConnectionHealthLedger::class);
        $ledger->method('outages')->willReturn(Result::successWithArray([]));

        return new ConnectionsController(
            self::createStub(LibraryRepository::class),
            self::createStub(ViewRenderer::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LibraryConfigSyncService::class),
            self::createStub(ConnectionProbe::class),
            self::createStub(LoggerInterface::class),
            $registry,
            new MercureSettings('', null, null, false),
            self::createStub(MetadataSourcePrecedence::class),
            self::createStub(WebUrlIdentityProbe::class),
            new ProviderAvailability($registry),
            $ledger,
            $sources,
            $rescans,
            self::createStub(\App\MediaServer\FolderWatchStatusStore::class),
            new \App\Web\Services\MediaServerFolderCheck($registry, self::createStub(\App\Web\Services\ConnectionRootFolderProbe::class), new ResultHandler(self::createStub(LoggerInterface::class))),
            self::createStub(\App\Web\Services\ConnectionFirstFill::class),
            new \App\Web\Services\ConnectionSignInSessions(
                new \App\Connections\Registry\SignIn\HeldSignIns(new \App\Connections\Registry\SignIn\ConnectionSignInRegistry([]), new \App\Connections\Registry\SignIn\ConnectionPasswordSignInRegistry([]), new ResultHandler(self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class)),
                new ResultHandler(self::createStub(LoggerInterface::class)),
            ),
            new \App\Connections\Registry\SignIn\ConnectionSignInRegistry([]),
            new \App\Connections\Registry\SignIn\ConnectionPasswordSignInRegistry([]),
            self::createStub(\App\Web\Services\ConnectionDataStates::class),
            self::createStub(\App\Tasks\System\ConnectionDataClearLauncher::class),
            self::createStub(\App\Connections\Registry\MissingConnections::class),
            self::createStub(\App\Web\Services\ProviderDetailsChange::class),
            new \App\MediaProcessing\Subtitles\Downloads\SubtitleManagerFollowsRegistry([]),
            self::createStub(\App\Library\Statistics\LibraryStatisticsCache::class),
            self::createStub(\App\Web\Setup\ConnectionStartingPermissions::class),
        );
    }

    /** A registry holding these connections, each found by its id. */
    private function registry(Connection ...$connections): ConnectionRegistry
    {
        $byId = [];
        foreach ($connections as $connection) {
            $byId[$connection->id] = $connection;
        }
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn(array_values($byId));
        $registry->method('getEnabledConnections')->willReturn(array_values($byId));
        $registry->method('getConnection')->willReturnCallback(static fn(?string $id): ?Connection => $byId[(string) $id] ?? null);
        $registry->method('buildConnectionBaseUrl')->willReturn('http://host:1');

        return $registry;
    }

    private static function connection(string $type): Connection
    {
        return new Connection($type, $type === 'lidarr' ? 'Lidarr' : 'Fake', $type, true, 'host', 1, false, '', 'key', '');
    }

    private function styleFactory(): VersionTagStyleFactory
    {
        $factory = self::createStub(VersionTagStyleFactory::class);
        $factory->method('fromConfig')->willReturn(new VersionTagStyle(true, 'AB', VersionTagWrap::Brackets, VersionTagPlacement::End, '', ''));

        return $factory;
    }

    private function connectionRepository(): ConnectionRepository
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn(new SqliteConnection(':memory:'));

        return new ConnectionRepository(
            $main,
            new SqliteRunnerFactory(),
            self::createStub(LoggerInterface::class),
            self::createStub(ConnectionTypeChangePurge::class),
            new \App\Connections\Registry\ConnectionDataClearRepository($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory()),
        );
    }
}
