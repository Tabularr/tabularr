<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionProbe;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionTestPass;
use App\Connections\Registry\DetailsKept;
use App\Connections\Registry\WebUrlIdentityVerdict;
use App\Connections\Servarr\Models\ServarrCommand;
use App\Connections\Servarr\Models\ServarrCommandStatus;
use App\Connections\Servarr\Services\FilenameLayoutPuller;
use App\Connections\Servarr\Services\ServarrConnectionContextFactory;
use App\Connections\Servarr\Services\ServarrLibraryRescan;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Libraries\LibraryRepository;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\Services\LibraryConfigSyncService;
use App\MediaManager\MediaManagerFilenameLayoutSources;
use App\MediaManager\MediaManagerLibraryRescans;
use App\Web\Controllers\ConnectionsController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\ConnectionRootFolderProbe;
use App\Web\Services\MediaServerFolderCheck;
use App\Web\Services\WebUrlIdentityProbe;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeKeyAtSaveSignIn;
use Tests\Support\MediaManager\MediaManagerPorts;

/**
 * The Connections page endpoints {@see ConnectionsController} serves: the connection dialog's
 * save, key reveal, test, Web URL check and delete.
 */
#[AllowMockObjectsWithoutExpectations]
final class ConnectionsControllerTest extends TestCase
{
    private int $clearLaunches = 0;

    /** @var list<\App\Connections\Registry\MissingConnection> */
    private array $missing = [];

    /** @var list<array{string, string}> */
    private array $takenKeys = [];

    private bool $keyIsFree = true;
    private ConnectionsController $controller;

    /** @var MockObject&LibraryRepository */
    private LibraryRepository $libraryRepo;
    /** @var MockObject&LibraryConfigSyncService */
    private LibraryConfigSyncService $syncService;
    /** @var MockObject&ViewRenderer */
    private ViewRenderer $viewRenderer;
    /** @var MockObject&ConnectionRegistry */
    private ConnectionRegistry $connectionRegistry;
    private WebUrlIdentityProbe&MockObject $webUrlIdentityProbe;
    /** @var Stub&ConnectionProbe */
    private ConnectionProbe $connectionProbe;
    private ServarrCommandProcessor&MockObject $servarrCommands;
    private \App\Web\Services\ConnectionSignInSessions $signInSessions;
    private FakeKeyAtSaveSignIn $jellyfin;
    private \Tests\Support\Logging\SpyLogger $log;

    private \App\Web\Services\ProviderDetailsChange&Stub $detailsChange;

    /** How many times a save closed the bracket, whose end merges the titles a toggle left waiting. */
    private int $bracketsClosed = 0;
    private \App\Web\Services\ConnectionFirstFill&Stub $firstFill;

    /** @var array<string, list<string>> the folders each media server reports, by connection id */
    private array $serverFolders = [];

    /** How many times the folder check asked the servers. */
    private int $folderRequests = 0;

    /** The Plex sign-in, which keeps the account's devices as plex.tv does. */
    private \Tests\Support\Connections\FakeDeviceSignIn $plex;

    protected function setUp(): void
    {
        $this->bracketsClosed = 0;
        $this->jellyfin = new FakeKeyAtSaveSignIn();
        $this->plex = new \Tests\Support\Connections\FakeDeviceSignIn();
        $this->signInSessions = new \App\Web\Services\ConnectionSignInSessions(
            new \App\Connections\Registry\SignIn\HeldSignIns(
                new \App\Connections\Registry\SignIn\ConnectionSignInRegistry(['jellyfin' => $this->jellyfin, 'plex' => $this->plex]),
                new \App\Connections\Registry\SignIn\ConnectionPasswordSignInRegistry([]),
                self::createStub(ResultHandler::class),
                self::createStub(\App\Core\Logging\LoggerInterface::class),
            ),
            self::createStub(ResultHandler::class),
        );
        $this->libraryRepo = $this->createMock(LibraryRepository::class);
        $this->connectionRegistry = $this->createMock(ConnectionRegistry::class);
        $this->webUrlIdentityProbe = $this->createMock(WebUrlIdentityProbe::class);
        $this->syncService = $this->createMock(LibraryConfigSyncService::class);
        $this->syncService->method('syncFromConfigIfNeeded')->willReturn(Result::noOp());
        $this->viewRenderer = $this->createMock(ViewRenderer::class);
        $this->connectionProbe = self::createStub(ConnectionProbe::class);
        $this->servarrCommands = $this->createMock(ServarrCommandProcessor::class);

        $this->controller = new ConnectionsController(
            $this->libraryRepo,
            $this->viewRenderer,
            new ResultHandler($this->log = new \Tests\Support\Logging\SpyLogger()),
            $this->syncService,
            $this->connectionProbe,
            self::createStub(LoggerInterface::class),
            $this->connectionRegistry,
            new \App\Realtime\Mercure\MercureSettings('', null, null, false),
            self::createStub(MetadataSourcePrecedence::class),
            $this->webUrlIdentityProbe,
            new ProviderAvailability($this->connectionRegistry),
            $this->healthLedger(),
            new MediaManagerFilenameLayoutSources(MediaManagerPorts::keyedLike(FilenameLayoutPuller::class, $this->idleLayoutPuller())),
            new MediaManagerLibraryRescans(MediaManagerPorts::keyed(new ServarrLibraryRescan(
                new ServarrConnectionContextFactory($this->connectionRegistry),
                $this->servarrCommands,
            ))),
            self::createStub(\App\MediaServer\FolderWatchStatusStore::class),
            new MediaServerFolderCheck($this->connectionRegistry, $this->rootFolderProbe(), self::createStub(ResultHandler::class)),
            $this->firstFill = self::createStub(\App\Web\Services\ConnectionFirstFill::class),
            $this->signInSessions,
            new \App\Connections\Registry\SignIn\ConnectionSignInRegistry([]),
            new \App\Connections\Registry\SignIn\ConnectionPasswordSignInRegistry([]),
            self::createStub(\App\Web\Services\ConnectionDataStates::class),
            $this->clearLauncher(),
            $this->missingConnections(),
            $this->detailsChange = self::createStub(\App\Web\Services\ProviderDetailsChange::class),
            new \App\MediaProcessing\Subtitles\Downloads\SubtitleManagerFollowsRegistry(['bazarr' => $this->bazarrFollows()]),
            $this->statisticsCache(),
            self::createStub(\App\Web\Setup\ConnectionStartingPermissions::class),
        );
    }

    /** How many times a request marked every library's statistics stale. */
    private int $statisticsMarkedStale = 0;

    private function statisticsCache(): \App\Library\Statistics\LibraryStatisticsCache
    {
        $cache = self::createStub(\App\Library\Statistics\LibraryStatisticsCache::class);
        $cache->method('markAllStale')->willReturnCallback(function (): Result {
            $this->statisticsMarkedStale++;

            return Result::success();
        });

        return $cache;
    }

    /**
     * The library statistics count a source only while its connection is in use, so turning a
     * connection on or off marks them stale, as a change of the enrichment rules does, and a save
     * that leaves the switch as it was marks nothing.
     *
     * @return iterable<string, array{bool, string, int}>
     */
    public static function switchChanges(): iterable
    {
        yield 'turned off' => [true, '0', 1];
        yield 'turned on' => [false, '1', 1];
        yield 'left on' => [true, '1', 0];
        yield 'left off' => [false, '0', 0];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('switchChanges')]
    public function testTurningAConnectionOnOrOffMarksTheLibraryStatisticsStale(bool $wasOn, string $enabled, int $marked): void
    {
        $this->captureSavedConnections([
            new Connection('plex_main', 'Plex', 'plex', $wasOn, 'host', 32400, false, '', 'stored-key', ''),
        ], [
            'id'      => 'plex_main', '_prev_id' => 'plex_main', 'name' => 'Plex', 'type' => 'plex',
            'enabled' => $enabled, 'address' => 'host', 'port' => '32400', 'ssl' => '0', 'base_url' => '', 'api_key' => '',
        ]);

        self::assertSame($marked, $this->statisticsMarkedStale);
    }

    /** Counts in `$this->bracketsClosed` each save that closes the first-fill bracket. */
    private function countClosedBrackets(): void
    {
        $this->firstFill->method('afterSave')->willReturnCallback(function (): array {
            $this->bracketsClosed++;

            return [];
        });
    }

    /** What the Bazarr settings name, matched to the connections the reader is handed. */
    private function bazarrFollows(): \App\MediaProcessing\Subtitles\Downloads\SubtitleManagerFollows
    {
        return new class implements \App\MediaProcessing\Subtitles\Downloads\SubtitleManagerFollows {
            public function types(): array
            {
                return ['bazarr'];
            }

            public function followed(Connection $connection, array $mediaManagers): Result
            {
                $keys = array_map(static fn(Connection $manager): string => $manager->id, $mediaManagers);

                return Result::successWithArray(in_array('sonarr-4k', $keys, true) && $connection->apiKey === 'bazarr-key' ? ['series' => 'sonarr-4k'] : []);
            }
        };
    }

    /** The missing connections a test puts in `$this->missing`. */
    private function missingConnections(): \App\Connections\Registry\MissingConnections
    {
        $missing = self::createStub(\App\Connections\Registry\MissingConnections::class);
        $missing->method('list')->willReturnCallback(fn(): Result => Result::successWithArray($this->missing));
        $missing->method('takeKey')->willReturnCallback(function (\App\Connections\Registry\MissingConnection $connection, string $key): Result {
            $this->takenKeys[] = [$connection->configKey, $key];

            return Result::successWithBool($this->keyIsFree);
        });

        return $missing;
    }

    /** Every delete launches the task that deletes the connection's data. */
    private function clearLauncher(): \App\Tasks\System\ConnectionDataClearLauncher
    {
        $launcher = self::createStub(\App\Tasks\System\ConnectionDataClearLauncher::class);
        $launcher->method('launchIfOwed')->willReturnCallback(function (): Result {
            $this->clearLaunches++;

            return Result::successWithBool(true);
        });

        return $launcher;
    }

    protected function tearDown(): void
    {
        unset($_SESSION['connection_key_grants'], $_SESSION['connection_sign_ins']);
    }

    /**
     * A probe answering from {@see $serverFolders}, where a missing id is a server that
     * cannot be reached.
     *
     * @return ConnectionRootFolderProbe&Stub
     */
    private function rootFolderProbe(): ConnectionRootFolderProbe
    {
        $answer = fn(Connection $connection): Result => isset($this->serverFolders[$connection->id])
            ? Result::successWithArray($this->serverFolders[$connection->id])
            : Result::invalidArgumentFailure('The media server could not be reached.', LogLevel::Debug);
        $probe = self::createStub(ConnectionRootFolderProbe::class);
        $probe->method('rootsForEach')->willReturnCallback(function (array $connections) use ($answer): array {
            $this->folderRequests++;
            $answers = [];
            foreach ($connections as $connection) {
                self::assertInstanceOf(Connection::class, $connection);
                $answers[] = $answer($connection);
            }

            return $answers;
        });

        return $probe;
    }

    /** A ledger that holds no connection unavailable. */
    private function healthLedger(): ConnectionHealthLedger
    {
        $ledger = self::createStub(ConnectionHealthLedger::class);
        $ledger->method('outages')->willReturn(Result::successWithArray([]));

        return $ledger;
    }

    /**
     * Every refusal on the connection dialog is `['ok' => false, 'error' => …]`, because the
     * screen branches on `ok` alone and a refused save must not close the dialog.
     * {@see LibraryControllerEndpointsTest::testEveryRefusalIsAWellFormedFailureEnvelope()}
     * holds the library and path dialogs to the same shape.
     *
     * @param array<string, mixed> $body
     */
    #[DataProvider('connectionRefusals')]
    public function testEveryRefusalIsAWellFormedFailureEnvelope(
        string $method,
        array  $body,
        int    $status,
        string $expectedError,
    ): void {
        $this->connectionRegistry->method('getConnections')->willReturn([]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));

        $response = $this->call($method, $this->mockRequest($body));

        self::assertSame($status, $response->getStatusCode(), $method);
        $decoded = self::decodeEnvelope($response);
        self::assertFalse($decoded['ok'] ?? null, $method . ' must report ok=false');
        self::assertSame($expectedError, $decoded['error'] ?? null, $method);
        self::assertArrayNotHasKey('data', $decoded, $method . ' must carry no data');
    }

    /** @return array<string, array{string, array<string, mixed>, int, string}> */
    public static function connectionRefusals(): array
    {
        return [
            'a connection with no id' => [
                'upsertConnection',
                ['id' => '', 'name' => 'X', 'address' => 'host', 'port' => '80'],
                400,
                'Connection ID, address, and port are required.',
            ],
            'a connection with no address' => [
                'upsertConnection',
                ['id' => 'sonarr_main', 'name' => 'X', 'address' => '', 'port' => '80'],
                400,
                'Connection ID, address, and port are required.',
            ],
            'a connection with no port' => [
                'upsertConnection',
                ['id' => 'sonarr_main', 'name' => 'X', 'address' => 'host', 'port' => '0'],
                400,
                'Connection ID, address, and port are required.',
            ],
        ];
    }

    private function idleLayoutPuller(): FilenameLayoutPuller
    {
        $puller = self::createStub(FilenameLayoutPuller::class);
        $puller->method('pullIfAutomatic')->willReturn(Result::noOp());

        return $puller;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function mockRequest(array $body = []): Request
    {
        $request = self::createStub(Request::class);
        $request->method('getBodyParams')->willReturn($body);
        $request->method('getStringInput')->willReturnCallback(
            static fn(string $key, string $default = ''): string => isset($body[$key])
                ? Cast::toString($body[$key], $default)
                : $default,
        );
        $request->method('getBoolInput')->willReturnCallback(
            static fn(string $key, bool $default = false): bool => isset($body[$key])
                ? Cast::toBool($body[$key], $default)
                : $default,
        );
        return $request;
    }

    public function testRevealConnectionKeyReturnsOnlyTheRequestedStoredKey(): void
    {
        $this->connectionRegistry->method('getConnections')->willReturn([
            new Connection('sonarr_main', 'Sonarr', 'sonarr', true, 'host', 8989, false, '', 'sonarr-secret', ''),
            new Connection('plex_main', 'Plex', 'plex', true, 'host', 32400, false, '', 'plex-secret', ''),
        ]);

        $response = $this->controller->revealConnectionKey($this->mockRequest(['id' => 'sonarr_main']));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('sonarr-secret', $response->getBody());
        self::assertStringNotContainsString('plex-secret', $response->getBody());
    }

    /**
     * A library list that could not be read reaches the page and the table it swaps in as unread,
     * so the Bound To column says so rather than that nothing is bound.
     */
    public function testThePageAndItsTableSayWhenTheLibraryPathsWereNotRead(): void
    {
        $this->connectionRegistry->method('getConnections')->willReturn([
            new Connection('sonarr_main', 'Sonarr', 'sonarr', true, 'host', 8989, false, '', 'k', ''),
        ]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::databaseFailure('no such table: library_path_media_servers'));
        $unread = [];
        $this->viewRenderer->method('render')->willReturnCallback(
            static function (string $view, array $data) use (&$unread): string {
                if (array_key_exists('libraries_unread', $data)) {
                    $unread[$view] = $data['libraries_unread'];
                }

                return '';
            },
        );

        $this->controller->connections($this->mockRequest());
        $this->controller->list($this->mockRequest());

        self::assertSame(['pages/settings/connections.php' => true, 'partials/settings/connections/table.php' => true], $unread);
    }

    /** The page and the table it swaps in say whether a key is stored, and carry none. */
    public function testThePageAndItsTableCarryNoStoredKey(): void
    {
        $this->connectionRegistry->method('getConnections')->willReturn([
            new Connection('sonarr_main', 'Sonarr', 'sonarr', true, 'host', 8989, false, '', 'sak-sonarr-sentinel', ''),
            new Connection('plex_main', 'Plex', 'plex', true, 'host', 32400, false, '', 'sak-plex-sentinel', ''),
            new Connection('tdarr_main', 'Tdarr', 'tdarr', true, 'host', 8265, false, '', '', ''),
        ]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));
        $this->syncService->method('saveConnections')->willReturn(Result::success());
        $rendered = [];
        $this->viewRenderer->method('render')->willReturnCallback(
            static function (string $view, array $data) use (&$rendered): string {
                if (isset($data['connections'])) {
                    $rendered[$view] = $data['connections'];
                }
                return '';
            },
        );

        $this->controller->connections($this->mockRequest());
        $this->controller->upsertConnection($this->mockRequest([
            'id' => 'radarr_main', 'name' => 'Radarr', 'type' => 'radarr', 'enabled' => '1',
            'address' => 'host', 'port' => '7878', 'ssl' => '0', 'base_url' => '', 'web_url' => '',
            'api_key' => 'sak-radarr-sentinel',
        ]));

        self::assertSame(['pages/settings/connections.php', 'partials/settings/connections/table.php'], array_keys($rendered));
        foreach ($rendered as $view => $connections) {
            $printed = (string) json_encode($connections);
            self::assertStringNotContainsString('sentinel', $printed, $view);
            self::assertStringNotContainsString('"api_key"', $printed, $view);
        }
        $page = $rendered['pages/settings/connections.php'];
        $table = $rendered['partials/settings/connections/table.php'];
        self::assertIsArray($page);
        self::assertIsArray($table);
        self::assertSame(['sonarr_main' => true, 'plex_main' => true, 'tdarr_main' => false], array_column($page, 'has_api_key', 'id'));
        self::assertTrue(array_column($table, 'has_api_key', 'id')['radarr_main']);
    }

    /** @return iterable<string, array{?Connection}> */
    public static function connectionsThatCannotRescan(): iterable
    {
        yield 'unknown' => [null];
        yield 'a media server' => [new Connection('plex_main', 'Plex', 'plex', true, 'host', 32400, false, '', 'key', '')];
        yield 'Lidarr' => [new Connection('lidarr_main', 'Lidarr', 'lidarr', true, 'host', 8686, false, '', 'key', '')];
        yield 'disabled' => [new Connection('sonarr_main', 'Sonarr', 'sonarr', false, 'host', 8989, false, '', 'key', '')];
    }

    #[DataProvider('connectionsThatCannotRescan')]
    public function testRescanConnectionRefusesAnythingButAUsableSonarrOrRadarr(?Connection $connection): void
    {
        $this->connectionRegistry->method('getConnection')->willReturn($connection);
        $this->servarrCommands->expects(self::never())->method('rescanEverything');

        $response = $this->controller->rescanConnection($this->mockRequest(['id' => 'x']));

        self::assertSame(400, $response->getStatusCode());
        $body = json_decode($response->getBody(), true);
        self::assertIsArray($body);
        self::assertFalse($body['ok']);
    }

    public function testRescanConnectionSendsTheWholeLibraryRescanAndAnswersWithoutWaiting(): void
    {
        $this->connectionRegistry->expects(self::once())->method('getConnection')->with('radarr_main')
            ->willReturn(new Connection('radarr_main', 'Radarr', 'radarr', true, 'host', 7878, false, '', 'key', ''));
        $this->connectionRegistry->method('buildConnectionBaseUrl')->willReturn('http://host:7878');
        $this->servarrCommands->expects(self::once())->method('rescanEverything')
            ->willReturn(Result::successWithObject(new ServarrCommand(5, 'RescanMovie', ServarrCommandStatus::Queued)));

        $response = $this->controller->rescanConnection($this->mockRequest(['id' => 'radarr_main']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['ok' => true, 'message' => 'Radarr was asked to rescan every movie.'], json_decode($response->getBody(), true));
    }

    public function testRescanConnectionReportsACommandRadarrRefused(): void
    {
        $this->connectionRegistry->method('getConnection')
            ->willReturn(new Connection('radarr_main', 'Radarr', 'radarr', true, 'host', 7878, false, '', 'key', ''));
        $this->connectionRegistry->method('buildConnectionBaseUrl')->willReturn('http://host:7878');
        $this->servarrCommands->method('rescanEverything')->willReturn(Result::commandFailure('HTTP 401'));

        $response = $this->controller->rescanConnection($this->mockRequest(['id' => 'radarr_main']));

        self::assertSame(502, $response->getStatusCode());
        self::assertSame(['ok' => false, 'error' => 'HTTP 401'], json_decode($response->getBody(), true));
    }

    public function testRevealConnectionKeyRejectsAnUnknownConnection(): void
    {
        $this->connectionRegistry->method('getConnections')->willReturn([]);

        $response = $this->controller->revealConnectionKey($this->mockRequest(['id' => 'missing']));

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('No such connection', $response->getBody());
    }

    public function testUpsertConnectionCreatesNewAndReturnsHtml(): void
    {
        $body = [
            'id'      => 'sonarr_main', 'name' => 'Sonarr Main', 'type' => 'sonarr',
            'enabled' => '1', 'address' => 'localhost', 'port' => '8989',
            'ssl'     => '0', 'base_url' => '', 'web_url' => '', 'api_key' => 'abc',
        ];

        $this->connectionRegistry->expects($this->once())->method("getConnections")->willReturn([]);
        $this->libraryRepo->expects($this->once())->method('listLibrariesWithPaths')
            ->willReturn(Result::successWithArray([]));
        $this->syncService->expects($this->once())->method('saveConnections')->willReturn(Result::success());
        $this->viewRenderer->expects($this->once())->method('render')
            ->with('partials/settings/connections/table.php')
            ->willReturn('<div>list</div>');

        $response = $this->controller->upsertConnection($this->mockRequest($body));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('<div>list</div>', $response->getBody());
    }

    /** A media server added again whose paths still name it has nothing to join. */
    public function testAServerAddedAgainThatServesItsPathsOpensNoStep(): void
    {
        $this->missing = [$this->missingPlex('plex_main')];
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([['name' => 'Music', 'paths' => [['path' => '/m', 'media_servers' => ['plex_main']]]]]));
        $response = $this->saveWithStep([], ['id' => 'plex_music', 'name' => 'Plex Music', 'type' => 'plex', 'port' => '32400']);

        self::assertSame(200, $response->getStatusCode());
        self::assertArrayNotHasKey('HX-Trigger', $response->getHeaders());
    }

    /**
     * A save that queued a full read says which task, and what it reads. The save bracket queues
     * Get Latest from a provider the save added or turned on, see
     * {@see \Tests\Unit\Web\Services\ConnectionFirstFillTest}.
     */
    public function testANewProviderSaysWhatItFetches(): void
    {
        $this->firstFill->method('afterSave')->willReturn(['Get Latest from TMDB']);

        $provider = $this->saveWithStep([], ['id' => 'tmdb', 'name' => 'TMDB', 'type' => 'themoviedb', 'port' => '443']);
        self::assertSame(
            ['connection-saved' => ['message' => 'TMDB is added, and Get Latest from TMDB is queued to fetch every movie and series.']],
            json_decode($provider->getHeaders()['HX-Trigger'] ?? '', true),
        );

    }

    /** A connection that starts serving its first library says what it reads. */
    public function testAConnectionThatStartsServingSaysWhatItReads(): void
    {
        $this->firstFill->method('afterSave')->willReturn(['Get Latest from Plex']);

        $server = $this->saveWithStep(
            [new Connection('plex_main', 'Plex', 'plex', false, 'host', 32400, false, '', 'key', '')],
            ['id' => 'plex_main', '_prev_id' => 'plex_main', 'name' => 'Plex', 'type' => 'plex', 'port' => '32400'],
        );
        self::assertSame(
            ['connection-saved' => ['message' => 'Plex is saved, and Get Latest from Plex is queued to read every title in the libraries it serves.']],
            json_decode($server->getHeaders()['HX-Trigger'] ?? '', true),
        );
    }

    /** A fetch that could not be queued is not promised. */
    public function testASaveThatQueuesNothingSaysNothing(): void
    {
        $this->firstFill->method('afterSave')->willReturn(['']);

        $response = $this->saveWithStep([], ['id' => 'tmdb', 'name' => 'TMDB', 'type' => 'themoviedb', 'port' => '443']);

        self::assertArrayNotHasKey('HX-Trigger', $response->getHeaders());
    }

    /** A new media server's save goes on to the Library paths step, named by its id. */
    public function testANewMediaServerSaveOpensTheLibraryPathsStep(): void
    {
        $response = $this->saveWithStep([], ['id' => 'plex_new', 'type' => 'plex', 'port' => '32400']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['connection-library-paths' => ['id' => 'plex_new']],
            json_decode($response->getHeaders()['HX-Trigger'] ?? '', true),
        );
    }

    /** @return iterable<string, array{list<Connection>, array<string, string>}> */
    public static function savesWithoutTheStep(): iterable
    {
        yield 'an edit of an existing media server' => [
            [new Connection('plex_main', 'Plex', 'plex', true, 'host', 32400, false, '', 'key', '')],
            ['id' => 'plex_main', '_prev_id' => 'plex_main', 'type' => 'plex', 'port' => '32400'],
        ];
        yield 'a new media manager' => [[], ['id' => 'sonarr_new', 'type' => 'sonarr', 'port' => '8989']];
        yield 'a new Tdarr' => [[], ['id' => 'tdarr_new', 'type' => 'tdarr', 'port' => '8265']];
    }

    /**
     * Editing a server changes no path, and no other role has paths to join.
     *
     * @param list<Connection> $existing
     * @param array<string, string> $body
     */
    #[DataProvider('savesWithoutTheStep')]
    public function testASaveOtherThanANewMediaServerShowsNoStep(array $existing, array $body): void
    {
        $response = $this->saveWithStep($existing, $body);

        self::assertSame(200, $response->getStatusCode());
        self::assertArrayNotHasKey('HX-Trigger', $response->getHeaders());
    }

    /**
     * The step's list: every library path, each with the server's answer, from one request to
     * the server, and nothing written by showing it.
     */
    public function testLibraryPathsGivesEachPathTheServersAnswerFromOneRequest(): void
    {
        $this->stubLibraryPaths();
        $this->serverFolders = ['plex_new' => ['/media/Videos/Movies', '/media/Series']];
        $this->syncService->expects(self::never())->method('addMediaServerToPaths');
        $this->syncService->expects(self::never())->method('saveLibraries');

        $response = $this->controller->libraryPaths($this->mockRequest(['id' => 'plex_new']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $this->folderRequests);
        self::assertSame([
            'ok'    => true,
            'id'    => 'plex_new',
            'paths' => [
                ['path' => '/media/Videos', 'state' => 'holds part', 'reason' => '', 'library' => 'Films'],
                ['path' => '/media/Videos/Movies/Action', 'state' => 'holds', 'reason' => '', 'library' => 'Films'],
                ['path' => '/media/Music', 'state' => 'holds none', 'reason' => '', 'library' => 'Music'],
                ['path' => '/media/Series', 'state' => 'holds', 'reason' => '', 'library' => 'Shows'],
            ],
        ], json_decode($response->getBody(), true));
    }

    /** A server that cannot be reached still lists every path, each unknown with the reason, so the dialog ticks none. */
    public function testLibraryPathsOfAServerThatCannotBeReachedAreAllUnknown(): void
    {
        $this->stubLibraryPaths();
        $this->serverFolders = [];

        $response = $this->controller->libraryPaths($this->mockRequest(['id' => 'plex_new']));

        self::assertSame(200, $response->getStatusCode());
        $paths = self::decodeEnvelope($response)['paths'] ?? [];
        self::assertIsArray($paths);
        self::assertCount(4, $paths);
        foreach ($paths as $path) {
            self::assertIsArray($path);
            self::assertSame('unknown', $path['state'] ?? null);
            self::assertSame('The media server could not be reached.', $path['reason'] ?? null);
        }
    }

    /** Only a media server has a Library paths step. */
    public function testLibraryPathsRefusesAConnectionThatIsNotAMediaServer(): void
    {
        $this->stubLibraryPaths();

        foreach (['sonarr_main', 'missing'] as $id) {
            $response = $this->controller->libraryPaths($this->mockRequest(['id' => $id]));

            self::assertSame(404, $response->getStatusCode(), $id);
            self::assertSame(['ok' => false, 'error' => 'No media server has this ID.'], json_decode($response->getBody(), true), $id);
        }
        self::assertSame(0, $this->folderRequests);
    }

    /** Add hands the save exactly the checked paths, and answers with the list the save changed. */
    public function testAddToLibraryPathsSavesExactlyTheCheckedPaths(): void
    {
        $this->stubLibraryPaths();
        $this->syncService->expects(self::once())->method('addMediaServerToPaths')
            ->with('plex_new', ['/media/Videos', '/media/Series'])
            ->willReturn(Result::successWithArray(['added' => 2]));
        $this->viewRenderer->method('render')->willReturnCallback(
            static fn(string $view): string => $view === 'partials/settings/connections/table.php' ? '<div>list</div>' : '',
        );

        $response = $this->controller->addToLibraryPaths($this->mockRequest([
            'id'    => 'plex_new',
            'paths' => ['/media/Videos', ' ', '/media/Series'],
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('<div>list</div>', $response->getBody());
    }

    public function testAddToLibraryPathsSaysWhatItReads(): void
    {
        $this->stubLibraryPaths();
        $this->syncService->method('addMediaServerToPaths')->willReturn(Result::successWithArray(['added' => 1]));
        $this->firstFill->method('afterSave')->willReturn(['Get Latest from Plex']);

        $response = $this->controller->addToLibraryPaths($this->mockRequest(['id' => 'plex_new', 'paths' => ['/media/Videos']]));

        self::assertSame(
            ['connection-saved' => ['message' => 'Plex New is added, and Get Latest from Plex is queued to read every title in the libraries it serves.']],
            json_decode($response->getHeaders()['HX-Trigger'] ?? '', true),
        );
    }

    /** A refused Add keeps the step open with the save's own sentence. */
    public function testAddToLibraryPathsReportsARefusal(): void
    {
        $this->stubLibraryPaths();
        $this->syncService->method('addMediaServerToPaths')
            ->willReturn(Result::invalidArgumentFailure('This library path is no longer configured: /media/Gone.'));

        $response = $this->controller->addToLibraryPaths($this->mockRequest(['id' => 'plex_new', 'paths' => ['/media/Gone']]));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(
            ['ok' => false, 'error' => 'This library path is no longer configured: /media/Gone.'],
            json_decode($response->getBody(), true),
        );
    }

    /**
     * Saves `$body` over `$existing` connections and returns the response.
     *
     * @param list<Connection> $existing
     * @param array<string, string> $body
     */
    private function saveWithStep(array $existing, array $body): Response
    {
        $this->connectionRegistry->method('getConnections')->willReturn($existing);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));
        $this->syncService->method('saveConnections')->willReturn(Result::success());
        $this->viewRenderer->method('render')->willReturn('<div>list</div>');

        return $this->controller->upsertConnection($this->mockRequest([
            'name' => 'New', 'enabled' => '1', 'address' => 'host', 'ssl' => '0',
            'base_url' => '', 'web_url' => '', 'api_key' => 'key',
            ...$body,
        ]));
    }

    /** Three libraries holding four paths, a new Plex and a Sonarr. */
    private function stubLibraryPaths(): void
    {
        $connections = [
            'plex_new'    => new Connection('plex_new', 'Plex New', 'plex', true, 'plex.test', 32400, false, '', 'key', ''),
            'sonarr_main' => new Connection('sonarr_main', 'Sonarr', 'sonarr', true, 'sonarr.test', 8989, false, '', 'key', ''),
        ];
        $this->connectionRegistry->method('getConnections')->willReturn(array_values($connections));
        $this->connectionRegistry->method('getConnection')->willReturnCallback(
            static fn(?string $id): ?Connection => $connections[(string) $id] ?? null,
        );
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['name' => 'Films', 'paths' => [['path' => '/media/Videos'], ['path' => '/media/Videos/Movies/Action']]],
            ['name' => 'Music', 'paths' => [['path' => '/media/Music']]],
            ['name' => 'Shows', 'paths' => [['path' => '/media/Series']]],
        ]));
    }

    /**
     * The connections page renders no API key, so the edit dialog posts a blank field for
     * a connection whose key is unchanged, and blank has to mean keep. Saving any other
     * field would otherwise wipe the credential.
     */
    public function testUpsertConnectionKeepsTheStoredKeyWhenTheFieldIsBlank(): void
    {
        $saved = $this->captureSavedConnections([
            new Connection('sonarr_main', 'Sonarr', 'sonarr', true, 'host', 8989, false, '', 'stored-key', ''),
        ], [
            'id'      => 'sonarr_main', '_prev_id' => 'sonarr_main', 'name' => 'Sonarr Renamed',
            'type'    => 'sonarr', 'address' => 'host', 'port' => '8989', 'ssl' => '0',
            'base_url' => '', 'api_key' => '',
        ]);

        $this->assertSame('stored-key', $saved[0]['api_key'] ?? null);
    }

    /**
     * The stored key is released only to a request still pointed at the address it was
     * stored for.
     *
     * Without that, a caller who cannot read the key posts the connection's id beside an
     * address of its own and the app carries the credential there on the next sync. A
     * genuine address change re-enters the key, because it is a credential for a different
     * server.
     */
    public function testUpsertConnectionDropsTheStoredKeyWhenTheAddressChanged(): void
    {
        $saved = $this->captureSavedConnections([
            new Connection('sonarr_main', 'Sonarr', 'sonarr', true, 'host', 8989, false, '', 'stored-key', ''),
        ], [
            'id'      => 'sonarr_main', '_prev_id' => 'sonarr_main', 'name' => 'Sonarr',
            'type'    => 'sonarr', 'address' => 'attacker.example.com', 'port' => '8989',
            'ssl'     => '0', 'base_url' => '', 'api_key' => '',
        ]);

        $this->assertSame('', $saved[0]['api_key'] ?? null);
    }

    /** A typed key always wins, because it is the one the user just decided on. */
    public function testUpsertConnectionPrefersATypedKeyOverTheStoredOne(): void
    {
        $saved = $this->captureSavedConnections([
            new Connection('sonarr_main', 'Sonarr', 'sonarr', true, 'host', 8989, false, '', 'stored-key', ''),
        ], [
            'id'      => 'sonarr_main', '_prev_id' => 'sonarr_main', 'name' => 'Sonarr',
            'type'    => 'sonarr', 'address' => 'host', 'port' => '8989', 'ssl' => '0',
            'base_url' => '', 'api_key' => 'new-key',
        ]);

        $this->assertSame('new-key', $saved[0]['api_key'] ?? null);
    }

    /**
     * Blank means keep, so removing a key needs its own signal. The dialog's Remove control
     * sets it, and without this there would be no way to clear a key short of deleting the
     * connection.
     */
    public function testUpsertConnectionClearsTheStoredKeyWhenTheRemoveFlagIsSet(): void
    {
        $saved = $this->captureSavedConnections([
            new Connection('tdarr_main', 'Tdarr', 'tdarr', true, 'host', 8265, false, '', 'stored-key', ''),
        ], [
            'id'      => 'tdarr_main', '_prev_id' => 'tdarr_main', 'name' => 'Tdarr',
            'type'    => 'tdarr', 'address' => 'host', 'port' => '8265', 'ssl' => '0',
            'base_url' => '', 'api_key' => '', 'api_key_cleared' => '1',
        ]);

        $this->assertSame('', $saved[0]['api_key'] ?? null);
    }

    /**
     * A new connection has no stored key to keep, and a type that needs none is still
     * saved without one rather than refused.
     */
    public function testUpsertConnectionSavesANewConnectionWithNoKey(): void
    {
        $saved = $this->captureSavedConnections([], [
            'id'      => 'tdarr_main', 'name' => 'Tdarr', 'type' => 'tdarr',
            'address' => 'host', 'port' => '8265', 'ssl' => '0', 'base_url' => '', 'api_key' => '',
        ]);

        $this->assertSame('', $saved[0]['api_key'] ?? null);
    }

    /**
     * A metadata provider's dialog posts no address, port or path, because its fields are
     * disabled, and the save stores what config.json keeps for a fixed internet API.
     */
    public function testUpsertConnectionSavesAMetadataProviderWithNoAddress(): void
    {
        $saved = $this->captureSavedConnections([], [
            'id' => 'tmdb', 'name' => 'TMDB', 'type' => 'themoviedb', 'api_key' => '',
        ]);

        $this->assertSame(
            ['address' => '', 'port' => 443, 'ssl' => false, 'base_url' => '', 'web_url' => ''],
            array_intersect_key($saved[0], array_flip(['address', 'port', 'ssl', 'base_url', 'web_url'])),
        );
    }

    /**
     * Turning a metadata provider or a media server connection off or on leaves the titles it holds
     * waiting for a merge, so each save closes the first-fill bracket, whose end queues Rebuild Title
     * Metadata over those titles alone. {@see \Tests\Unit\Web\Services\ConnectionFirstFillTest} holds
     * the bracket to that.
     */
    public function testTurningAConnectionOnOrOffClosesTheBracketThatMergesItsTitles(): void
    {
        $this->countClosedBrackets();
        $this->captureSavedConnections([new Connection('tmdb', 'TMDB', 'themoviedb', true, '', 443, false, '', 'own-key', '')], ['id' => 'tmdb', '_prev_id' => 'tmdb', 'name' => 'TMDB', 'type' => 'themoviedb', 'api_key' => '', 'enabled' => '0']);
        self::assertSame(1, $this->bracketsClosed, 'A metadata provider turned off.');

        $this->setUp();
        $this->countClosedBrackets();
        $this->captureSavedConnections([new Connection('plex', 'Plex', 'plex', true, '192.168.1.10', 32400, false, '', 'token', '')], [
            'id' => 'plex', '_prev_id' => 'plex', 'name' => 'Plex', 'type' => 'plex', 'address' => '192.168.1.10', 'port' => '32400', 'ssl' => '0', 'base_url' => '', 'api_key' => '', 'enabled' => '0',
        ]);
        self::assertSame(1, $this->bracketsClosed, 'A media server turned off.');
    }

    /** An edit of a metadata provider keeps its stored key, because its address never changes. */
    public function testUpsertConnectionKeepsAMetadataProvidersStoredKey(): void
    {
        $saved = $this->captureSavedConnections([
            new Connection('tmdb', 'TMDB', 'themoviedb', true, '', 443, false, '', 'own-key', ''),
        ], [
            'id' => 'tmdb', '_prev_id' => 'tmdb', 'name' => 'TMDB renamed', 'type' => 'themoviedb', 'api_key' => '',
        ]);

        $this->assertSame('own-key', $saved[0]['api_key'] ?? null);
    }

    /** A key a sign-in granted is saved for the type and address it was granted for. */
    public function testUpsertConnectionSavesTheKeyASignInGrantedForThisAddress(): void
    {
        $grant = $this->grantFor('plex', ['address' => '192.168.1.10', 'port' => 32400, 'ssl' => false]);

        $saved = $this->captureSavedConnections([], [
            'id' => 'plex', 'name' => 'Plex', 'type' => 'plex', 'address' => '192.168.1.10', 'port' => '32400',
            'ssl' => '0', 'base_url' => '', 'api_key' => '', 'api_key_grant' => $grant,
        ]);

        $this->assertSame('granted-token', $saved[0]['api_key'] ?? null);
        $this->assertNull($this->signInSessions->grantedKey($grant, 'plex', \App\Connections\Registry\ConnectionTarget::of(['address' => '192.168.1.10', 'port' => 32400, 'ssl' => false]), time()));
    }

    /**
     * A grant is withheld from another address, so a form cannot carry a signed-in key to a
     * server of its own choosing. The save is refused, because it would store no key.
     */
    public function testUpsertConnectionWithholdsAGrantFromAnotherAddress(): void
    {
        $grant = $this->grantFor('plex', ['address' => '192.168.1.10', 'port' => 32400, 'ssl' => false]);

        $refused = $this->saveRefusedOnItsGrant([], [
            'id' => 'plex', 'name' => 'Plex', 'type' => 'plex', 'address' => 'attacker.example.com', 'port' => '32400',
            'ssl' => '0', 'base_url' => '', 'api_key' => '', 'api_key_grant' => $grant,
        ]);

        self::assertStringNotContainsString('granted-token', $refused->getBody());
    }

    /**
     * A grant that expired, or that another tab's sign-ins pushed out, refuses the save rather
     * than storing a connection without a key, and an edit does not fall back on the old one.
     */
    public function testUpsertConnectionRefusesAGrantThatIsGone(): void
    {
        $grant = $this->heldGrant();
        $end = $this->signInSessions->prune(time() + \App\Web\Services\ConnectionSignInSessions::GRANT_LIFETIME_SECONDS + 1);
        self::assertNotNull($end);
        $end();
        self::assertSame(['session-1'], $this->jellyfin->signedOut);

        $this->saveRefusedOnItsGrant([
            new Connection('jellyfin', 'Jellyfin', 'jellyfin', true, '192.168.1.30', 8096, false, '', 'old-key', ''),
        ], [...self::jellyfinSave($grant), '_prev_id' => 'jellyfin']);

        self::assertSame([], $this->jellyfin->keys);
    }

    /**
     * A typed key and a removed key are saved past a grant that is gone, because neither needs it.
     *
     * @param array<string, string> $fields
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('keysThatNeedNoGrant')]
    public function testAKeyTheUserDecidedIsSavedPastAGrantThatIsGone(array $fields, string $stored): void
    {
        $saved = $this->captureSavedConnections([], [...self::jellyfinSave('no-such-grant'), ...$fields]);

        self::assertSame($stored, $saved[0]['api_key'] ?? null);
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function keysThatNeedNoGrant(): array
    {
        return [
            'typed' => [['api_key' => 'typed-key'], 'typed-key'],
            'removed' => [['api_key_cleared' => '1'], ''],
        ];
    }

    /**
     * @param list<Connection> $existing
     * @param array<string, string> $body
     */
    private function saveRefusedOnItsGrant(array $existing, array $body): \App\Web\Http\Response
    {
        $this->connectionRegistry->method('getConnections')->willReturn($existing);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));
        $this->syncService->expects($this->never())->method('saveConnections');

        $refused = $this->controller->upsertConnection($this->mockRequest($body));

        self::assertSame(400, $refused->getStatusCode(), $refused->getBody());
        self::assertStringContainsString('Sign in again, or enter an API key.', $refused->getBody());

        return $refused;
    }

    public function testRevealConnectionKeyRevealsAGrantOnlyForItsAddress(): void
    {
        $grant = $this->grantFor('jellyfin', ['address' => 'media.lan', 'port' => 8096, 'ssl' => false]);
        $fields = ['api_key_grant' => $grant, 'type' => 'jellyfin', 'port' => '8096', 'ssl' => '0', 'base_url' => ''];

        $granted = $this->controller->revealConnectionKey($this->mockRequest([...$fields, 'address' => 'media.lan']));
        $withheld = $this->controller->revealConnectionKey($this->mockRequest([...$fields, 'address' => 'other.lan']));

        $answer = json_decode($granted->getBody(), true);
        self::assertIsArray($answer);
        self::assertSame([200, 'granted-token'], [$granted->getStatusCode(), $answer['api_key'] ?? null]);
        self::assertSame(404, $withheld->getStatusCode());
        self::assertStringNotContainsString('granted-token', $withheld->getBody());
    }

    /** Quick Connect's key is created by the save that stores it, once, and its session signs out. */
    public function testUpsertConnectionCreatesTheKeyOfAHeldSignInAndSignsItOut(): void
    {
        $grant = $this->heldGrant();

        $saved = $this->captureSavedConnections([], self::jellyfinSave($grant));

        self::assertSame(['key-1-of-session-1'], $this->jellyfin->keys);
        self::assertSame('key-1-of-session-1', $saved[0]['api_key'] ?? null);
        self::assertSame(['session-1'], $this->jellyfin->signedOut);
        self::assertSame([], $_SESSION['connection_key_grants'] ?? []);
    }

    /** A refused save deletes the key it created and keeps the sign-in, so the retry leaves exactly one key. */
    public function testARefusedSaveLeavesNoKeyAndARetryLeavesOne(): void
    {
        $grant = $this->heldGrant();
        $this->connectionRegistry->method('getConnections')->willReturn([]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));
        $this->viewRenderer->method('render')->willReturn('');
        $answers = [Result::invalidArgumentFailure('The config sync guard refused the save.', LogLevel::Notice), Result::success()];
        $saved = [];
        $this->syncService->method('saveConnections')->willReturnCallback(static function (array $connections) use (&$answers, &$saved): Result {
            $saved = $connections;
            return array_shift($answers) ?? Result::success();
        });

        $refused = $this->controller->upsertConnection($this->mockRequest(self::jellyfinSave($grant)));
        self::assertSame(400, $refused->getStatusCode());
        self::assertSame([[], []], [$this->jellyfin->keys, $this->jellyfin->signedOut]);

        $retried = $this->controller->upsertConnection($this->mockRequest(self::jellyfinSave($grant)));
        self::assertSame(200, $retried->getStatusCode(), $retried->getBody());
        self::assertSame(['key-2-of-session-1'], $this->jellyfin->keys);
        $stored = $saved[0] ?? null;
        self::assertIsArray($stored);
        self::assertSame('key-2-of-session-1', $stored['api_key'] ?? null);
        self::assertSame(['session-1'], $this->jellyfin->signedOut);
    }

    /** A save the controller refuses before it writes creates no key, and keeps the sign-in for the corrected save. */
    public function testASaveRefusedOnItsFieldsCreatesNoKey(): void
    {
        $grant = $this->heldGrant();

        $this->refusedSave([], [...self::jellyfinSave($grant), 'id' => '', 'name' => '  ']);

        self::assertSame([[], []], [$this->jellyfin->keys, $this->jellyfin->signedOut]);
        self::assertTrue($this->signInSessions->holdsSignIn($grant, 'jellyfin', self::jellyfinTarget(), time()));
    }

    /** A typed key wins over the sign-in, so the save creates nothing it would not store. */
    public function testATypedKeyCreatesNoKeyFromTheSignIn(): void
    {
        $saved = $this->captureSavedConnections([], [...self::jellyfinSave($this->heldGrant()), 'api_key' => 'typed-key']);

        self::assertSame(['typed-key', []], [$saved[0]['api_key'] ?? null, $this->jellyfin->keys]);
    }

    /** Show has no key to reveal before the save, and never reveals the session. */
    public function testRevealConnectionKeyRevealsNothingForAHeldSignIn(): void
    {
        $response = $this->controller->revealConnectionKey($this->mockRequest(self::jellyfinSave($this->heldGrant())));

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('created when you save', $response->getBody());
        self::assertStringNotContainsString('session-1', $response->getBody());
    }

    /** Test reaches Jellyfin with the held session, and creates no key. */
    public function testConnectionTestsAHeldSignInWithItsSession(): void
    {
        $grant = $this->heldGrant();
        $this->connectionRegistry->method('getConnections')->willReturn([]);
        $seen = null;
        $this->connectionProbe->method('test')
            ->willReturnCallback(static function (array $connection) use (&$seen): Result {
                $seen = $connection['api_key'] ?? null;
                return Result::successWithObject(new ConnectionTestPass('ok'), '');
            });

        $this->controller->testConnection($this->mockRequest(self::jellyfinSave($grant)));

        self::assertSame(['session-1', []], [$seen, $this->jellyfin->keys]);
    }

    /** A second sign-in deletes the key the first one created, and records the new key in its place. */
    public function testASecondSignInDeletesTheKeyTheFirstSignInCreated(): void
    {
        $this->jellyfin->keys = ['key-old'];

        [$saved, $message] = $this->signInAgain([self::signedInJellyfin('key-old')]);

        self::assertSame(['key-old'], $this->jellyfin->deleted);
        self::assertSame(['key-1-of-session-1'], $this->jellyfin->keys);
        self::assertSame('key-1-of-session-1', $saved[0]['api_key'] ?? null);
        self::assertSame(Connection::signedInKeyRecord('key-1-of-session-1'), $saved[0]['signed_in_key_sha256'] ?? null);
        self::assertSame(['session-1'], $this->jellyfin->signedOut);
        self::assertSame(['message' => "Jellyfin is saved. Its earlier key is deleted from Jellyfin's list of API keys, because Tabularr created that key when you signed in before."], $message);
    }

    /**
     * A key Tabularr did not create, or that the record does not name, stays on the server: a
     * pasted key even when it is named Tabularr, which is a connection saved before the record
     * existed too, and a record that names another key.
     *
     * @return iterable<string, array{Connection}>
     */
    public static function keysTabularrDidNotCreate(): iterable
    {
        yield 'a pasted key' => [new Connection('jellyfin', 'Jellyfin', 'jellyfin', true, '192.168.1.30', 8096, false, '', 'key-old', '')];
        yield 'a record of another key' => [new Connection('jellyfin', 'Jellyfin', 'jellyfin', true, '192.168.1.30', 8096, false, '', 'key-old', '', signedInKeySha256: Connection::signedInKeyRecord('key-other'))];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('keysTabularrDidNotCreate')]
    public function testASignInNeverDeletesAKeyTabularrDidNotCreate(Connection $stored): void
    {
        $this->jellyfin->keys = ['key-old'];

        [$saved, $message] = $this->signInAgain([$stored]);

        self::assertSame([], $this->jellyfin->deleted);
        self::assertSame(['key-old', 'key-1-of-session-1'], $this->jellyfin->keys);
        self::assertSame('key-1-of-session-1', $saved[0]['api_key'] ?? null);
        self::assertNull($message);
    }

    /** A key another connection holds stays on the server, because that connection still uses it. */
    public function testASignInNeverDeletesAKeyAnotherConnectionHolds(): void
    {
        $this->jellyfin->keys = ['key-old'];
        $other = new Connection('jellyfin-2', 'Jellyfin Two', 'jellyfin', true, '192.168.1.30', 8096, false, '', 'key-old', '', signedInKeySha256: Connection::signedInKeyRecord('key-old'));

        [$saved] = $this->signInAgain([self::signedInJellyfin('key-old'), $other]);

        self::assertSame([], $this->jellyfin->deleted);
        self::assertSame('key-old', $saved[1]['api_key'] ?? null);
    }

    /** A key on the server at the earlier address is not the new sign-in's to delete. */
    public function testASignInAtAnotherAddressLeavesTheEarlierKey(): void
    {
        $stored = new Connection('jellyfin', 'Jellyfin', 'jellyfin', true, '192.168.1.31', 8096, false, '', 'key-old', '', signedInKeySha256: Connection::signedInKeyRecord('key-old'));

        $this->signInAgain([$stored]);

        self::assertSame([], $this->jellyfin->deleted);
    }

    /** A save refused at the write keeps the earlier key, which the connection still holds. */
    public function testARefusedSaveDeletesNoEarlierKey(): void
    {
        $this->jellyfin->keys = ['key-old'];
        $this->connectionRegistry->method('getConnections')->willReturn([self::signedInJellyfin('key-old')]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));
        $this->syncService->method('saveConnections')->willReturn(Result::invalidArgumentFailure('The config sync guard refused the save.', LogLevel::Notice));

        $response = $this->controller->upsertConnection($this->mockRequest([...self::jellyfinSave($this->heldGrant()), '_prev_id' => 'jellyfin']));

        self::assertSame(400, $response->getStatusCode());
        // The refused save deletes the key it created, and nothing else.
        self::assertSame(['key-1-of-session-1'], $this->jellyfin->deleted);
        self::assertSame(['key-old'], $this->jellyfin->keys);
    }

    /**
     * A server that refuses the deletion, or does not answer it, leaves the save as it is, and
     * the message and the Events page say where the earlier key is to be deleted.
     */
    public function testADeletionTheServerRefusesKeepsTheSaveAndSaysWhereToDeleteTheKey(): void
    {
        $this->jellyfin->keys = ['key-old'];
        $this->jellyfin->deleteFails = true;

        [$saved, $message] = $this->signInAgain([self::signedInJellyfin('key-old')]);

        self::assertSame('key-1-of-session-1', $saved[0]['api_key'] ?? null);
        self::assertSame(['key-old', 'key-1-of-session-1'], $this->jellyfin->keys);
        self::assertSame(['session-1'], $this->jellyfin->signedOut);
        self::assertSame([
            'message' => "Jellyfin is saved. Its earlier key is still in Jellyfin's list of API keys, because Jellyfin did not delete it."
                . ' To delete it yourself, open ' . SettingsPath::of('Dashboard', 'API Keys') . ' in Jellyfin and delete the older key named Tabularr, because the newest one is the key this connection uses now.',
            'warns' => true,
        ], $message);
        $warnings = array_values(array_filter($this->log->entries, static fn(array $entry): bool => $entry['level'] === LogLevel::Warning));
        self::assertCount(1, $warnings);
        self::assertStringContainsString("The earlier key of the connection Jellyfin is still in Jellyfin's list of API keys", Cast::toString($warnings[0]['message']));
    }

    /** An edit that keeps its key keeps the record of it. */
    public function testTheRecordStaysWithTheKey(): void
    {
        $kept = $this->captureSavedConnections([self::signedInJellyfin('key-old')], [...self::jellyfinSave(''), '_prev_id' => 'jellyfin', 'name' => 'Jellyfin Renamed']);

        self::assertSame(['key-old', Connection::signedInKeyRecord('key-old')], [$kept[0]['api_key'] ?? null, $kept[0]['signed_in_key_sha256'] ?? null]);
    }

    /** A pasted key clears the record and deletes nothing. */
    public function testAPastedKeyClearsTheRecord(): void
    {
        $pasted = $this->captureSavedConnections([self::signedInJellyfin('key-old')], [...self::jellyfinSave(''), '_prev_id' => 'jellyfin', 'api_key' => 'pasted-key']);

        self::assertSame(['pasted-key', ''], [$pasted[0]['api_key'] ?? null, $pasted[0]['signed_in_key_sha256'] ?? '']);
        self::assertSame([], $this->jellyfin->deleted);
    }

    /** A new connection saved with a sign-in's key records that key. */
    public function testANewConnectionRecordsTheKeyItsSignInCreated(): void
    {
        $saved = $this->captureSavedConnections([], self::jellyfinSave($this->heldGrant()));

        self::assertSame(Connection::signedInKeyRecord('key-1-of-session-1'), $saved[0]['signed_in_key_sha256'] ?? null);
    }

    /** A first Plex sign-in records the key it granted and the device it signed in as. */
    public function testAPlexSignInRecordsItsKeyAndItsDevice(): void
    {
        $saved = $this->captureSavedConnections([], self::plexSave($this->plexGrant()));

        self::assertSame(
            ['token-new', Connection::signedInKeyRecord('token-new'), self::NEW_DEVICE],
            [$saved[0]['api_key'] ?? null, $saved[0]['signed_in_key_sha256'] ?? null, $saved[0]['signed_in_device'] ?? null],
        );
    }

    /**
     * A second Plex sign-in removes from plex.tv the device of the sign-in the connection held
     * before, with the new sign-in's account session, and records the new device in its place.
     */
    public function testASecondPlexSignInRemovesTheDeviceTheFirstSignInCreated(): void
    {
        $this->plex->devices = [self::EARLIER_DEVICE, self::NEW_DEVICE];

        [$saved, $message] = $this->plexSignInAgain([self::signedInPlex('token-old', self::EARLIER_DEVICE)]);

        self::assertSame([[self::EARLIER_DEVICE, 'account-2']], $this->plex->removed);
        self::assertSame([self::NEW_DEVICE], $this->plex->devices);
        self::assertSame(['token-new', self::NEW_DEVICE], [$saved[0]['api_key'] ?? null, $saved[0]['signed_in_device'] ?? null]);
        self::assertSame(['message' => 'Plex is saved. Its earlier device named Tabularr is removed from Authorized Devices on plex.tv, because Tabularr created that device when you signed in before.'], $message);
        self::assertNull($this->signInSessions->grantedKey($this->lastPlexGrant, 'plex', self::plexTarget(), time()), 'The save drops the grant and the account session with it.');
    }

    /**
     * A device Tabularr's own sign-in did not create for this key, or that another connection
     * still needs, stays on plex.tv: a pasted key, a record of another key, a connection saved
     * before the device was recorded, another connection that holds the earlier key, and another
     * connection that records the same device.
     *
     * @return iterable<string, array{list<Connection>}>
     */
    public static function devicesTabularrMayNotRemove(): iterable
    {
        yield 'a pasted key' => [[new Connection('plex', 'Plex', 'plex', true, '192.168.1.10', 32400, false, '', 'token-old', '', signedInDevice: self::EARLIER_DEVICE)]];
        yield 'a record of another key' => [[new Connection('plex', 'Plex', 'plex', true, '192.168.1.10', 32400, false, '', 'token-old', '', signedInKeySha256: Connection::signedInKeyRecord('token-other'), signedInDevice: self::EARLIER_DEVICE)]];
        yield 'no device recorded' => [[new Connection('plex', 'Plex', 'plex', true, '192.168.1.10', 32400, false, '', 'token-old', '', signedInKeySha256: Connection::signedInKeyRecord('token-old'))]];
        yield 'another connection holds the key' => [[
            self::signedInPlex('token-old', self::EARLIER_DEVICE),
            new Connection('plex-2', 'Plex Two', 'plex', true, '192.168.1.11', 32400, false, '', 'token-old', ''),
        ]];
        yield 'another connection records the device' => [[
            self::signedInPlex('token-old', self::EARLIER_DEVICE),
            self::signedInPlex('token-two', self::EARLIER_DEVICE, 'plex-2', 'Plex Two'),
        ]];
    }

    /** @param list<Connection> $existing */
    #[\PHPUnit\Framework\Attributes\DataProvider('devicesTabularrMayNotRemove')]
    public function testAPlexSignInNeverRemovesADeviceTabularrMayNotRemove(array $existing): void
    {
        $this->plex->devices = [self::EARLIER_DEVICE, self::NEW_DEVICE];

        [$saved, $message] = $this->plexSignInAgain($existing);

        self::assertSame([], $this->plex->removed);
        self::assertSame('token-new', $saved[0]['api_key'] ?? null);
        self::assertNull($message);
    }

    /** A device plex.tv no longer lists, which a removal by hand or another account leaves, is no warning. */
    public function testADevicePlexTvNoLongerListsSaysNothing(): void
    {
        $this->plex->devices = [self::NEW_DEVICE];

        [$saved, $message] = $this->plexSignInAgain([self::signedInPlex('token-old', self::EARLIER_DEVICE)]);

        self::assertSame(['token-new', [], null], [$saved[0]['api_key'] ?? null, $this->plex->removed, $message]);
        self::assertSame([], array_values(array_filter($this->log->entries, static fn(array $entry): bool => $entry['level'] === LogLevel::Warning)));
    }

    /**
     * plex.tv refusing the removal, or not answering it, leaves the save as it is, and the
     * message and a Warning on the Events page say where to remove the device by hand.
     */
    public function testARemovalPlexTvRefusesKeepsTheSaveAndSaysWhereToRemoveTheDevice(): void
    {
        $this->plex->devices = [self::EARLIER_DEVICE, self::NEW_DEVICE];
        $this->plex->removeFails = true;

        [$saved, $message] = $this->plexSignInAgain([self::signedInPlex('token-old', self::EARLIER_DEVICE)]);

        $where = 'To remove it yourself, open Plex Web at app.plex.tv, select Settings, then Authorized Devices under your account, and remove the older device named Tabularr, because the newest one is the device this connection uses now.';
        self::assertSame(['token-new', self::NEW_DEVICE], [$saved[0]['api_key'] ?? null, $saved[0]['signed_in_device'] ?? null]);
        self::assertSame([
            'message' => 'Plex is saved. Its earlier device named Tabularr is still listed under Authorized Devices on plex.tv, because plex.tv did not remove it. ' . $where,
            'warns' => true,
        ], $message);
        $warnings = array_values(array_filter($this->log->entries, static fn(array $entry): bool => $entry['level'] === LogLevel::Warning));
        self::assertCount(1, $warnings);
        self::assertStringStartsWith('The earlier device of the connection Plex is still listed under Authorized Devices on plex.tv, because plex.tv did not remove it. ' . $where, Cast::toString($warnings[0]['message']));
    }

    /** An edit that keeps its key keeps the record of its device, and a pasted key clears it. */
    public function testTheDeviceRecordStaysWithTheKeyAndGoesWithIt(): void
    {
        $kept = $this->captureSavedConnections([self::signedInPlex('token-old', self::EARLIER_DEVICE)], [...self::plexSave(''), '_prev_id' => 'plex', 'name' => 'Plex Renamed']);
        self::assertSame(['token-old', self::EARLIER_DEVICE], [$kept[0]['api_key'] ?? null, $kept[0]['signed_in_device'] ?? null]);

        $this->setUp();
        $pasted = $this->captureSavedConnections([self::signedInPlex('token-old', self::EARLIER_DEVICE)], [...self::plexSave(''), '_prev_id' => 'plex', 'api_key' => 'token-pasted']);
        self::assertSame(['token-pasted', null, null], [$pasted[0]['api_key'] ?? null, $pasted[0]['signed_in_key_sha256'] ?? null, $pasted[0]['signed_in_device'] ?? null]);
        self::assertSame([], $this->plex->removed);
    }

    private const string EARLIER_DEVICE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const string NEW_DEVICE = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /** The grant the last Plex sign-in left. */
    private string $lastPlexGrant = '';

    /** A stored Plex connection whose key a sign-in as `$device` created. */
    private static function signedInPlex(string $key, string $device, string $id = 'plex', string $name = 'Plex'): Connection
    {
        return new Connection($id, $name, 'plex', true, '192.168.1.10', 32400, false, '', $key, '', signedInKeySha256: Connection::signedInKeyRecord($key), signedInDevice: $device);
    }

    /**
     * Edits the stored Plex connection with a new sign-in, and returns what was saved and the
     * message the save carries, or null when it carries none.
     *
     * @param list<Connection> $existing
     * @return array{list<array<string, mixed>>, array<mixed, mixed>|null}
     */
    private function plexSignInAgain(array $existing): array
    {
        $this->connectionRegistry->method('getConnections')->willReturn($existing);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));
        $this->viewRenderer->method('render')->willReturn('');
        $saved = [];
        $this->syncService->method('saveConnections')
            ->willReturnCallback(static function (array $connections) use (&$saved): Result {
                $saved = $connections;
                return Result::success();
            });

        $response = $this->controller->upsertConnection($this->mockRequest([...self::plexSave($this->plexGrant()), '_prev_id' => 'plex']));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        $trigger = $response->getHeaders()['HX-Trigger'] ?? null;
        $events = is_string($trigger) ? json_decode($trigger, true) : null;
        $message = is_array($events) && is_array($events['connection-saved'] ?? null) ? $events['connection-saved'] : null;

        /** @var list<array<string, mixed>> $saved */
        return [$saved, $message];
    }

    private function plexGrant(): string
    {
        return $this->lastPlexGrant = $this->signInSessions->grant(
            'plex',
            [self::plexTarget()],
            'token-new',
            time(),
            'pin-2',
            deviceOf: new \App\Connections\Registry\SignIn\SignInRequest('plex', '', '', '', self::NEW_DEVICE, 'Tabularr', '0.1.0'),
            deviceSession: 'account-2',
        );
    }

    private static function plexTarget(): string
    {
        return \App\Connections\Registry\ConnectionTarget::of(['address' => '192.168.1.10', 'port' => 32400, 'ssl' => false, 'base_url' => '']);
    }

    /** @return array<string, string> */
    private static function plexSave(string $grant): array
    {
        return [
            'id' => 'plex', '_prev_id' => '', 'name' => 'Plex', 'type' => 'plex', 'address' => '192.168.1.10', 'port' => '32400',
            'ssl' => '0', 'base_url' => '', 'web_url' => '', 'api_key' => '', 'api_key_grant' => $grant,
        ];
    }

    /** The stored Jellyfin connection whose key a sign-in created. */
    private static function signedInJellyfin(string $key): Connection
    {
        return new Connection('jellyfin', 'Jellyfin', 'jellyfin', true, '192.168.1.30', 8096, false, '', $key, '', signedInKeySha256: Connection::signedInKeyRecord($key));
    }

    /**
     * Edits the stored Jellyfin connection with a new sign-in, and returns what was saved and
     * the message the save carries, or null when it carries none.
     *
     * @param list<Connection> $existing
     * @return array{list<array<string, mixed>>, array<mixed, mixed>|null}
     */
    private function signInAgain(array $existing): array
    {
        $this->connectionRegistry->method('getConnections')->willReturn($existing);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));
        $this->viewRenderer->method('render')->willReturn('');
        $saved = [];
        $this->syncService->method('saveConnections')
            ->willReturnCallback(static function (array $connections) use (&$saved): Result {
                $saved = $connections;
                return Result::success();
            });

        $response = $this->controller->upsertConnection($this->mockRequest([...self::jellyfinSave($this->heldGrant()), '_prev_id' => 'jellyfin']));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        $trigger = $response->getHeaders()['HX-Trigger'] ?? null;
        $events = is_string($trigger) ? json_decode($trigger, true) : null;
        $message = is_array($events) && is_array($events['connection-saved'] ?? null) ? $events['connection-saved'] : null;

        /** @var list<array<string, mixed>> $saved */
        return [$saved, $message];
    }

    private function heldGrant(): string
    {
        return $this->signInSessions->grant('jellyfin', [self::jellyfinTarget()], 'session-1', time(), 'qc', self::jellyfinRequest());
    }

    private static function jellyfinTarget(): string
    {
        return \App\Connections\Registry\ConnectionTarget::of(['address' => '192.168.1.30', 'port' => 8096, 'ssl' => false, 'base_url' => '']);
    }

    private static function jellyfinRequest(): \App\Connections\Registry\SignIn\SignInRequest
    {
        return new \App\Connections\Registry\SignIn\SignInRequest('jellyfin', 'http://192.168.1.30:8096', '', '', 'client-1', 'Tabularr', '0.1.0');
    }

    /** @return array<string, string> */
    private static function jellyfinSave(string $grant): array
    {
        return [
            'id' => 'jellyfin', '_prev_id' => '', 'name' => 'Jellyfin', 'type' => 'jellyfin', 'address' => '192.168.1.30', 'port' => '8096',
            'ssl' => '0', 'base_url' => '', 'web_url' => '', 'api_key' => '', 'api_key_grant' => $grant,
        ];
    }

    /** @param array<string, mixed> $address */
    private function grantFor(string $type, array $address): string
    {
        return $this->signInSessions->grant($type, [\App\Connections\Registry\ConnectionTarget::of($address)], 'granted-token', time());
    }

    /**
     * Run an upsert against a given set of stored connections and return what was saved.
     *
     * @param list<Connection>     $existing
     * @param array<string, mixed> $body
     * @return list<array<string, mixed>>
     */
    private function captureSavedConnections(array $existing, array $body): array
    {
        $this->connectionRegistry->method('getConnections')->willReturn($existing);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));
        $this->viewRenderer->method('render')->willReturn('');

        $saved = [];
        $this->syncService->method('saveConnections')
            ->willReturnCallback(static function (array $connections) use (&$saved): Result {
                $saved = $connections;
                return Result::success();
            });

        $response = $this->controller->upsertConnection($this->mockRequest($body));
        $this->assertSame(200, $response->getStatusCode(), $response->getBody());

        /** @var list<array<string, mixed>> $saved */
        return $saved;
    }

    public function testUpsertConnectionRefusesASubmissionWithNoType(): void
    {
        // The dialog opens with the type unchosen. It used to default to Sonarr, which
        // is unrecoverable here, since a connection's type is immutable after creation.
        $response = $this->controller->upsertConnection($this->mockRequest([
            'id' => 'plex_main', 'name' => 'Plex', 'address' => 'host', 'port' => '32400',
        ]));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('Choose a connection type', $response->getBody());
    }

    public function testUpsertConnectionRefusesAWebUrlWithNoScheme(): void
    {
        // A bare hostname lands in an href and the browser reads it as a path, producing
        // links back into this app. Refused where it is typed, not discovered later.
        $response = $this->controller->upsertConnection($this->mockRequest([
            'id'      => 'radarr_main', 'name' => 'Radarr', 'type' => 'radarr',
            'address' => 'host', 'port' => '7878', 'web_url' => 'media-server.example.com',
        ]));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('http://', $response->getBody());
    }

    /**
     * An unchecked checkbox posts nothing, and the controller used to read that as ON.
     * so a connection could not be disabled from the dialog at all. The form now posts a
     * hidden "0" beside each box; this pins that the value is what decides.
     */
    public function testUpsertConnectionHonorsAnUncheckedEnabledBox(): void
    {
        $this->connectionRegistry->method('getConnections')->willReturn([]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));
        $this->viewRenderer->method('render')->willReturn('');

        $savedEnabled = null;
        $this->syncService->method('saveConnections')
            ->willReturnCallback(static function (array $connections) use (&$savedEnabled): Result {
                $first = $connections[0] ?? null;
                $savedEnabled = is_array($first) ? ($first['enabled'] ?? null) : null;
                return Result::success();
            });

        $this->controller->upsertConnection($this->mockRequest([
            'id'      => 'sonarr_main', 'name' => 'Sonarr', 'type' => 'sonarr',
            'address' => 'host', 'port' => '8989', 'enabled' => '0',
        ]));

        $this->assertFalse($savedEnabled);
    }

    public function testUpsertConnectionStoresFileChangeUpdatesForServarrAndMediaServersButNotTdarr(): void
    {
        $this->connectionRegistry->method('getConnections')->willReturn([]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));
        $this->viewRenderer->method('render')->willReturn('');

        $saved = [];
        $this->syncService->method('saveConnections')
            ->willReturnCallback(static function (array $connections) use (&$saved): Result {
                $first = $connections[0] ?? null;
                $saved[] = is_array($first) ? [$first['scan_requests'] ?? null, $first['notify_on_changes'] ?? null] : null;
                return Result::success();
            });

        foreach (
            [['plex_main', 'plex', 32400], ['sonarr_main', 'sonarr', 8989], ['tdarr_main', 'tdarr', 8265]] as [$id, $type, $port]
        ) {
            $this->controller->upsertConnection($this->mockRequest([
                'id' => $id,
                'name' => ucfirst($type),
                'type' => $type,
                'address' => 'host',
                'port' => (string) $port,
                'notify_on_changes' => '1',
                'scan_requests' => 'all',
            ]));
        }

        $this->assertSame([['all', null], ['all', null], [null, null]], $saved);
    }

    public function testUpsertStoresWhatTheAppMayChangeAndKeepsABoxTheFormLeavesOut(): void
    {
        $stored = new Connection('plex_main', 'Plex', 'plex', true, 'host', 32400, false, '', 'key', '', allowedChanges: [ConnectionChange::WatchHistory]);
        $this->connectionRegistry->method('getConnections')->willReturn([$stored]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));
        $this->viewRenderer->method('render')->willReturn('');
        $saved = [];
        $this->syncService->method('saveConnections')->willReturnCallback(static function (array $connections) use (&$saved): Result {
            $saved[] = array_column($connections, 'allowed_changes', 'id');
            return Result::success();
        });
        $body = ['name' => 'Plex', 'type' => 'plex', 'address' => 'host', 'port' => '32400'];
        $this->controller->upsertConnection($this->mockRequest(['id' => 'plex_main', '_prev_id' => 'plex_main', 'allow_watch_history' => '0'] + $body));
        $this->controller->upsertConnection($this->mockRequest(['id' => 'plex_main', '_prev_id' => 'plex_main'] + $body));
        $this->controller->upsertConnection($this->mockRequest(['id' => 'plex_two', 'name' => 'Plex 2', 'allow_watch_history' => '1'] + $body));
        $this->controller->upsertConnection($this->mockRequest(['id' => 'lidarr', 'name' => 'Lidarr', 'type' => 'lidarr', 'allow_watch_history' => '1'] + $body));
        $this->controller->upsertConnection($this->mockRequest(['id' => 'sonarr', 'name' => 'Sonarr', 'type' => 'sonarr', 'allow_watch_history' => '1', 'allow_file_qualities' => '1'] + $body));

        self::assertSame([], $saved[0]['plex_main']);
        self::assertSame(['watch_history'], $saved[1]['plex_main']);
        self::assertSame(['watch_history'], $saved[2]['plex_two']);
        self::assertArrayNotHasKey('lidarr', $saved[3], 'A type that offers no change stores none.');
        self::assertSame(['file_qualities'], $saved[4]['sonarr'], 'A type stores only the changes it offers.');
    }

    public function testServarrUpsertPreservesEveryScanChoiceAndUsesTheTypeDefault(): void
    {
        $this->connectionRegistry->method('getConnections')->willReturn([]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));
        $this->viewRenderer->method('render')->willReturn('');
        $saved = [];
        $this->syncService->method('saveConnections')->willReturnCallback(static function (array $connections) use (&$saved): Result {
            $saved[] = $connections[0];
            return Result::success();
        });
        foreach (['sonarr', 'radarr', 'lidarr'] as $type) {
            foreach ([null, 'off', 'app', 'all'] as $choice) {
                $body = ['id' => 'manager', 'type' => $type, 'address' => 'host', 'port' => '8989', 'notify_on_changes' => '0'];
                if ($choice !== null) {
                    $body['scan_requests'] = $choice;
                }
                self::assertSame(200, $this->controller->upsertConnection($this->mockRequest($body))->getStatusCode());
                $connection = array_pop($saved);
                self::assertIsArray($connection);
                self::assertSame($choice ?? 'all', $connection['scan_requests']);
                self::assertArrayNotHasKey('notify_on_changes', $connection);
            }
        }
    }

    /**
     * A TMDB or TheTVDB connection stores Details to Keep as the form posts it, keeps what it
     * stored when the form posts none, and reads an unknown value as Standard. Any other type
     * stores no choice.
     */
    public function testUpsertStoresDetailsToKeepForTheTypesThatOfferIt(): void
    {
        $stored = new Connection('tmdb', 'TMDB', 'themoviedb', true, '', 443, true, '', 'key', '', detailsKept: DetailsKept::Detailed);
        $this->connectionRegistry->method('getConnections')->willReturn([$stored]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));
        $this->viewRenderer->method('render')->willReturn('');
        $saved = [];
        $this->syncService->method('saveConnections')->willReturnCallback(static function (array $connections) use (&$saved): Result {
            $kept = [];
            foreach ($connections as $connection) {
                if (!is_array($connection)) {
                    continue;
                }
                $kept[Cast::toString($connection['id'] ?? '')] = isset($connection['details_kept']) ? Cast::toString($connection['details_kept']) : null;
            }
            $saved[] = $kept;
            return Result::success();
        });
        $body = ['id' => 'tmdb', '_prev_id' => 'tmdb', 'name' => 'TMDB', 'type' => 'themoviedb'];
        $this->controller->upsertConnection($this->mockRequest($body));
        $this->controller->upsertConnection($this->mockRequest(['details_kept' => 'standard'] + $body));
        $this->controller->upsertConnection($this->mockRequest(['details_kept' => 'everything'] + $body));
        $this->controller->upsertConnection($this->mockRequest(['id' => 'tvdb', 'name' => 'TheTVDB', 'type' => 'thetvdb', 'details_kept' => 'detailed']));
        $this->controller->upsertConnection($this->mockRequest(['id' => 'sonarr', 'name' => 'Sonarr', 'type' => 'sonarr', 'address' => 'host', 'port' => '8989', 'details_kept' => 'detailed']));

        self::assertSame('detailed', $saved[0]['tmdb']);
        self::assertSame('standard', $saved[1]['tmdb']);
        self::assertSame('standard', $saved[2]['tmdb']);
        self::assertSame('detailed', $saved[3]['tvdb']);
        self::assertNull($saved[4]['sonarr']);
    }

    /**
     * A Plex connection stores Allow Setting Folder Times as the dialog's switch posts it, keeps what
     * it stored when the form posts none, and a new one starts on. Any other type stores no choice.
     */
    public function testUpsertStoresAllowSettingFolderTimesForPlex(): void
    {
        $stored = new Connection('plex', 'Plex', 'plex', true, 'plex', 32400, false, '', 'key', '', folderTimes: false);
        $this->connectionRegistry->method('getConnections')->willReturn([$stored]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));
        $this->viewRenderer->method('render')->willReturn('');
        $saved = [];
        $this->syncService->method('saveConnections')->willReturnCallback(static function (array $connections) use (&$saved): Result {
            $kept = [];
            foreach ($connections as $connection) {
                if (is_array($connection)) {
                    $kept[Cast::toString($connection['id'] ?? '')] = $connection['folder_times'] ?? null;
                }
            }
            $saved[] = $kept;
            return Result::success();
        });
        $body = ['id' => 'plex', '_prev_id' => 'plex', 'name' => 'Plex', 'type' => 'plex', 'address' => 'plex', 'port' => '32400'];
        $this->controller->upsertConnection($this->mockRequest($body));
        $this->controller->upsertConnection($this->mockRequest(['folder_times' => '1'] + $body));
        $this->controller->upsertConnection($this->mockRequest(['id' => 'plex-2', 'name' => 'Plex 2', 'type' => 'plex', 'address' => 'plex2', 'port' => '32400']));
        $this->controller->upsertConnection($this->mockRequest(['id' => 'sonarr', 'name' => 'Sonarr', 'type' => 'sonarr', 'address' => 'host', 'port' => '8989', 'folder_times' => '0']));

        self::assertFalse($saved[0]['plex'], 'What was stored stays when the form posts nothing.');
        self::assertTrue($saved[1]['plex']);
        self::assertTrue($saved[2]['plex-2'], 'A new Plex connection starts on.');
        self::assertNull($saved[3]['sonarr']);
    }

    /**
     * A subtitle manager stores the media manager connection it follows for each kind as the form
     * posts it: a key, None as a blank, and a blank post as nothing, which leaves the kind to the
     * service's own settings. A kind the form posts nothing for keeps what was stored, and any
     * other type stores no follows.
     */
    public function testUpsertStoresTheMediaManagersASubtitleManagerFollows(): void
    {
        $stored = new Connection('bazarr', 'Bazarr', 'bazarr', true, 'host', 6767, false, '', 'key', '', follows: ['series' => 'sonarr', 'movie' => 'radarr']);
        $this->connectionRegistry->method('getConnections')->willReturn([$stored]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));
        $this->viewRenderer->method('render')->willReturn('');
        $saved = [];
        $this->syncService->method('saveConnections')->willReturnCallback(static function (array $connections) use (&$saved): Result {
            $follows = [];
            foreach ($connections as $connection) {
                if (is_array($connection)) {
                    $follows[Cast::toString($connection['id'] ?? '')] = $connection['follows'] ?? null;
                }
            }
            $saved[] = $follows;

            return Result::success();
        });
        $body = ['id' => 'bazarr', '_prev_id' => 'bazarr', 'name' => 'Bazarr', 'type' => 'bazarr', 'address' => 'host', 'port' => '6767'];
        $this->controller->upsertConnection($this->mockRequest(['follows_series' => 'sonarr-4k'] + $body));
        $this->controller->upsertConnection($this->mockRequest(['follows_series' => Connection::FOLLOWS_NONE, 'follows_movie' => ''] + $body));
        $this->controller->upsertConnection($this->mockRequest(['id' => 'sonarr', 'name' => 'Sonarr', 'type' => 'sonarr', 'address' => 'host', 'port' => '8989', 'follows_series' => 'sonarr']));

        self::assertSame(['series' => 'sonarr-4k', 'movie' => 'radarr'], $saved[0]['bazarr']);
        self::assertSame(['series' => ''], $saved[1]['bazarr']);
        self::assertNull($saved[2]['sonarr']);
    }

    /** A passing test of a subtitle manager answers the media manager connections its own settings name. */
    public function testATestOfASubtitleManagerAnswersTheConnectionsItsSettingsName(): void
    {
        $this->connectionRegistry->method('getConnections')->willReturn([
            new Connection('sonarr-4k', 'Sonarr 4K', 'sonarr', true, 'host', 8989, false, '', 'key', ''),
        ]);
        $this->connectionProbe->method('test')->willReturn(Result::successWithObject(new ConnectionTestPass('Connected to Bazarr 1.6.2.'), ''));

        $bazarr = $this->controller->testConnection($this->mockRequest(['type' => 'bazarr', 'address' => 'host', 'port' => '6767', 'api_key' => 'bazarr-key']));
        $sonarr = $this->controller->testConnection($this->mockRequest(['type' => 'sonarr', 'address' => 'host', 'port' => '8989', 'api_key' => 'key']));

        self::assertSame(['ok' => true, 'message' => 'Connected to Bazarr 1.6.2.', 'follows' => ['series' => 'sonarr-4k']], Json::decodeValue($bazarr->getBody(), $error));
        self::assertArrayNotHasKey('follows', (array) Json::decodeValue($sonarr->getBody(), $error));
    }

    /** A save that changes Details to Keep hands the change to the service, and its sentences join the notice. */
    public function testASaveThatChangesDetailsToKeepActsOnTheChangeAndSaysWhatItDid(): void
    {
        $stored = new Connection('tmdb', 'TMDB', 'themoviedb', true, '', 443, true, '', 'key', '', detailsKept: DetailsKept::Detailed);
        $this->connectionRegistry->method('getConnections')->willReturn([$stored]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));
        $this->viewRenderer->method('render')->willReturn('');
        $this->syncService->method('saveConnections')->willReturn(Result::success());
        $changes = [];
        $this->detailsChange->method('afterSave')->willReturnCallback(static function (DetailsKept $before, DetailsKept $after, string $key, string $name) use (&$changes): array {
            $changes[] = [$before, $after, $key, $name];

            return $before === $after ? [] : ['Delete Provider Details is queued to delete the details TMDB kept.'];
        });

        $response = $this->controller->upsertConnection($this->mockRequest(['id' => 'tmdb', '_prev_id' => 'tmdb', 'name' => 'TMDB', 'type' => 'themoviedb', 'details_kept' => 'standard']));
        $this->controller->upsertConnection($this->mockRequest(['id' => 'tvdb', 'name' => 'TheTVDB', 'type' => 'thetvdb', 'details_kept' => 'detailed']));

        self::assertSame([[DetailsKept::Detailed, DetailsKept::Standard, 'tmdb', 'TMDB']], $changes, 'A new connection fetches everything once anyway, so only an edit acts.');
        self::assertStringContainsString('Delete Provider Details is queued', Cast::toString($response->getHeaders()['HX-Trigger'] ?? ''));
    }

    public function testUpsertConnectionRejectsEmptyId(): void
    {
        $response = $this->controller->upsertConnection($this->mockRequest([
            'id' => '', 'name' => 'Test', 'address' => 'host', 'port' => '80',
        ]));
        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('required', $response->getBody());
    }

    public function testUpsertConnectionRejectsIdContainingSpaces(): void
    {
        $response = $this->controller->upsertConnection($this->mockRequest([
            'id' => 'Sonarr Main', 'name' => 'Sonarr Main', 'type' => 'sonarr', 'address' => 'host', 'port' => '8989',
        ]));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('lowercase letters', $response->getBody());
    }

    /**
     * Saves a connection against these existing ones and answers the refusal's envelope,
     * after checking that nothing was written.
     *
     * @param list<Connection> $existing
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function refusedSave(array $existing, array $body): array
    {
        $this->connectionRegistry->method('getConnections')->willReturn($existing);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));
        $this->syncService->expects($this->never())->method('saveConnections');

        // A blank `_prev_id` is what the dialog posts for a new connection. Without it, a
        // post naming an existing ID updates that connection.
        $response = $this->controller->upsertConnection($this->mockRequest($body + [
            '_prev_id' => '', 'type' => 'sonarr', 'address' => 'host', 'port' => '8989',
        ]));

        self::assertSame(409, $response->getStatusCode(), $response->getBody());

        return self::decodeEnvelope($response);
    }

    /** A blank name is refused on the name before the ID it would have set. */
    public function testUpsertConnectionRefusesABlankNameOnTheNameField(): void
    {
        self::assertSame(
            ['ok' => false, 'error' => 'Enter a name.', 'field' => 'name'],
            $this->refusedSave([], ['id' => '', 'name' => '  ']),
        );
    }

    /** A name of punctuation alone folds to no ID, so it counts as blank. */
    public function testUpsertConnectionRefusesANameWithNoLettersOrDigits(): void
    {
        self::assertSame('Enter a name.', $this->refusedSave([], ['id' => '', 'name' => '--'])['error'] ?? null);
    }

    /** A second Sonarr under the first one's name is refused, naming it and a free name. */
    public function testUpsertConnectionRefusesANewConnectionWithATakenName(): void
    {
        $existing = [new Connection('sonarr', 'Sonarr', 'sonarr', true, 'host', 8989, false, '', '', '')];

        self::assertSame(
            ['ok' => false, 'error' => 'Another connection is named Sonarr. Choose another name, such as Sonarr 4K.', 'field' => 'name'],
            $this->refusedSave($existing, ['id' => 'sonarr', 'name' => 'Sonarr']),
        );
    }

    /** Two names that differ but fold to one ID clash, and the message says how. */
    public function testUpsertConnectionRefusesANameThatFoldsToAnotherConnectionsId(): void
    {
        $existing = [new Connection('sonarr_4k', 'Sonarr-4K', 'sonarr', true, 'host', 8989, false, '', '', '')];

        self::assertSame(
            'This name is too close to Sonarr-4K, another connection\'s name. Choose another, such as Sonarr 2.',
            $this->refusedSave($existing, ['id' => 'sonarr_4k', 'name' => 'Sonarr 4K'])['error'] ?? null,
        );
    }

    /** A posted ID another connection holds clashes even under a name of its own. */
    public function testUpsertConnectionRefusesAnIdAnotherConnectionHolds(): void
    {
        $existing = [new Connection('sonarr_main', 'Existing', 'sonarr', true, 'host', 8989, false, '', '', '')];

        self::assertSame(
            'This name is too close to Existing, another connection\'s name. Choose another, such as Sonarr 4K.',
            $this->refusedSave($existing, ['id' => 'sonarr_main', 'name' => 'New', '_prev_id' => 'old_different'])['error'] ?? null,
        );
    }

    /** An edit may not take another connection's name, though its ID stays its own. */
    public function testUpsertConnectionRefusesARenameToAnotherConnectionsName(): void
    {
        $existing = [
            new Connection('sonarr', 'Sonarr', 'sonarr', true, 'host', 8989, false, '', '', ''),
            new Connection('sonarr_anime', 'Sonarr Anime', 'sonarr', true, 'host', 8990, false, '', '', ''),
        ];

        self::assertSame(
            'Another connection is named Sonarr. Choose another name, such as Sonarr 4K.',
            $this->refusedSave($existing, ['id' => 'sonarr_anime', '_prev_id' => 'sonarr_anime', 'name' => 'Sonarr'])['error'] ?? null,
        );
    }

    /** An edit that keeps its own name saves, since the only holder of the name is itself. */
    public function testUpsertConnectionLetsAnEditKeepItsOwnName(): void
    {
        $this->connectionRegistry->method('getConnections')->willReturn([
            new Connection('sonarr', 'Sonarr', 'sonarr', true, 'host', 8989, false, '', '', ''),
        ]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));
        $this->syncService->expects($this->once())->method('saveConnections')->willReturn(Result::success());

        $response = $this->controller->upsertConnection($this->mockRequest([
            'id' => 'sonarr', '_prev_id' => 'sonarr', 'name' => 'Sonarr', 'type' => 'sonarr', 'address' => 'host', 'port' => '8989',
        ]));

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
    }

    /**
     * The Test button waits 20 seconds for an answer, so an address that accepts the connection and
     * never answers holds a web worker that long and not the two minutes a scan's request may take.
     */
    public function testConnectionGivesUpAfterTheTestButtonsTimeLimit(): void
    {
        $seen = null;
        $this->connectionProbe->method('test')
            ->willReturnCallback(static function (array $connection, array $httpOptions = []) use (&$seen): Result {
                $seen = $httpOptions;
                return Result::successWithObject(new ConnectionTestPass('ok'), '');
            });

        $this->controller->testConnection($this->mockRequest(['type' => 'sonarr', 'address' => 'host', 'port' => '8989', 'api_key' => 'key']));

        $this->assertSame(['timeout' => 20], $seen);
    }

    public function testConnectionErrorOmitsInternalServicePrefix(): void
    {
        $this->connectionProbe->method('test')->willReturn(Result::invalidArgumentFailure(
            'Sonarr unreachable: Connection refused.',
        )->withCategory('ConnectionTester'));

        $response = $this->controller->testConnection($this->mockRequest([]));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('Sonarr unreachable: Connection refused.', $response->getBody());
        $this->assertStringNotContainsString('[ConnectionTester]', $response->getBody());
    }

    /**
     * Test on an unchanged connection posts a blank key, because the dialog never received
     * one. It tests what saving would store.
     */
    public function testConnectionTestsWithTheStoredKeyWhenTheFieldIsBlank(): void
    {
        $this->connectionRegistry->method('getConnections')->willReturn([
            new Connection('sonarr_main', 'Sonarr', 'sonarr', true, 'host', 8989, false, '', 'stored-key', ''),
        ]);

        $seen = null;
        $this->connectionProbe->method('test')
            ->willReturnCallback(static function (array $connection) use (&$seen): Result {
                $seen = $connection['api_key'] ?? null;
                return Result::successWithObject(new ConnectionTestPass('ok'), '');
            });

        $this->controller->testConnection($this->mockRequest([
            '_prev_id' => 'sonarr_main', 'type' => 'sonarr', 'address' => 'host',
            'port'     => '8989', 'ssl' => false, 'base_url' => '', 'api_key' => '',
        ]));

        $this->assertSame('stored-key', $seen);
    }

    /**
     * The same binding the save has. Test calls out to whatever address the request names,
     * so a request naming another address must not be handed the stored credential to
     * carry there.
     */
    public function testConnectionWithholdsTheStoredKeyFromAnotherAddress(): void
    {
        $this->connectionRegistry->method('getConnections')->willReturn([
            new Connection('sonarr_main', 'Sonarr', 'sonarr', true, 'host', 8989, false, '', 'stored-key', ''),
        ]);

        $seen = null;
        $this->connectionProbe->method('test')
            ->willReturnCallback(static function (array $connection) use (&$seen): Result {
                $seen = $connection['api_key'] ?? null;
                return Result::successWithObject(new ConnectionTestPass('ok'), '');
            });

        $this->controller->testConnection($this->mockRequest([
            '_prev_id' => 'sonarr_main', 'type' => 'sonarr', 'address' => 'attacker.example.com',
            'port'     => '8989', 'ssl' => false, 'base_url' => '', 'api_key' => '',
        ]));

        $this->assertSame('', $seen);
    }

    /**
     * A metadata provider's dialog posts no address, so the address of TMDB and of TheTVDB is the
     * one their type fixes. A request that names one provider's connection under the other's type
     * is a request for another address, and gets no stored key to carry there.
     */
    #[DataProvider('providerPairs')]
    public function testConnectionWithholdsAProvidersStoredKeyFromAnotherProvider(string $storedType, string $postedType): void
    {
        $this->connectionRegistry->method('getConnections')->willReturn([
            new Connection('provider', 'Provider', $storedType, true, '', 443, false, '', 'stored-key', ''),
        ]);

        $seen = null;
        $this->connectionProbe->method('test')
            ->willReturnCallback(static function (array $connection) use (&$seen): Result {
                $seen = $connection['api_key'] ?? null;
                return Result::successWithObject(new ConnectionTestPass('ok'), '');
            });

        $this->controller->testConnection($this->mockRequest(['_prev_id' => 'provider', 'type' => $postedType, 'api_key' => '']));

        $this->assertSame('', $seen);
    }

    /** @return array<string, array{string, string}> */
    public static function providerPairs(): array
    {
        return [
            'TMDB key under TheTVDB' => ['themoviedb', 'thetvdb'],
            'TheTVDB key under TMDB' => ['thetvdb', 'themoviedb'],
        ];
    }

    /**
     * The Web URL probe calls a URL the request names, so it never resolves a stored key at
     * all. The probe reads the resulting 401 as "something is answering here", which is the
     * weaker verdict and the honest one.
     */
    public function testValidateWebUrlNeverCarriesAStoredKey(): void
    {
        $this->connectionRegistry->method('getConnections')->willReturn([
            new Connection('sonarr_main', 'Sonarr', 'sonarr', true, 'host', 8989, false, '', 'stored-key', ''),
        ]);

        $seen = null;
        $this->webUrlIdentityProbe->method('check')
            ->willReturnCallback(static function (string $url, string $type, string $apiKey) use (&$seen): array {
                $seen = $apiKey;
                return ['verdict' => WebUrlIdentityVerdict::Unknown, 'message' => ''];
            });

        $this->controller->validateWebUrl($this->mockRequest([
            '_prev_id' => 'sonarr_main', 'type' => 'sonarr', 'api_key' => '',
            'web_url'  => 'https://attacker.example.com',
        ]));

        $this->assertSame('', $seen);
    }

    public function testDeleteConnectionSucceedsAndReturnsHtml(): void
    {
        $this->connectionRegistry->method("getConnections")->willReturn([new Connection('sonarr_main', 'Sonarr Main', 'sonarr', true, 'host', 8989, false, '', '', '')]);
        $this->libraryRepo->method('listLibrariesWithPaths')
            ->willReturn(Result::successWithArray([]));
        $this->syncService->expects(self::once())->method('saveConnections')->with([], ['sonarr_main'])->willReturn(Result::success());
        $this->viewRenderer->method('render')->willReturn('<div>empty</div>');

        $response = $this->controller->deleteConnection($this->mockRequest(['_prev_id' => 'sonarr_main']));
        $this->assertSame(200, $response->getStatusCode());
        self::assertSame(1, $this->clearLaunches);
        self::assertSame(1, $this->statisticsMarkedStale, 'A deleted connection is no longer in use, so the statistics are stale.');
    }

    /** A connection added with the service and name of a missing one gets its key back, and so its data. */
    public function testAddingAMissingConnectionAgainByNameTakesItsKey(): void
    {
        $this->missing = [$this->missingPlex('plex_main')];

        self::assertSame(['plex_main'], $this->savedIds(['id' => 'plex_music', 'name' => 'plex  Music', 'type' => 'plex']));
        self::assertSame([], $this->takenKeys);
    }

    /** Add Again names the connection, so another name keeps the data too. */
    public function testAddAgainTakesItsKeyUnderAnotherName(): void
    {
        $this->missing = [$this->missingPlex('plex_main')];

        self::assertSame(['plex_main'], $this->savedIds(['id' => 'music', 'name' => 'Music', 'type' => 'plex', '_missing_key' => 'plex_main']));
    }

    /** Another service or another name is another connection, and an edit brings nothing back. */
    public function testAnotherConnectionTakesNoMissingKey(): void
    {
        $this->missing = [$this->missingPlex('plex_main')];

        self::assertSame(['plex_music'], $this->savedIds(['id' => 'plex_music', 'name' => 'Plex Music', 'type' => 'emby']));
        self::assertSame(['plex'], $this->savedIds(['id' => 'plex', 'name' => 'Plex', 'type' => 'plex']));
        self::assertSame(['plex'], $this->savedIds(['id' => 'plex', 'name' => 'Plex', 'type' => 'plex', '_missing_key' => 'gone']));
    }

    /** A key another service holds now is not taken from it, and the missing row moves to the new key. */
    public function testAMissingConnectionWhoseKeyIsTakenMovesToTheNewKey(): void
    {
        $this->missing = [$this->missingPlex('media@plex')];
        $emby = new Connection('media', 'Media', 'emby', true, 'host', 8096, false, '', 'key', '');
        $this->connectionRegistry->method('getConnections')->willReturn([$emby]);

        self::assertSame(['media', 'plex_music'], $this->savedIds(['id' => 'plex_music', 'name' => 'Plex Music', 'type' => 'plex', '_missing_key' => 'media@plex']));
        self::assertSame([['media@plex', 'plex_music']], $this->takenKeys);
    }

    /** A key a deleted connection still holds is refused, and a refused save gives the key back. */
    public function testAMissingConnectionThatCannotComeBackStaysAsItWas(): void
    {
        $this->missing = [$this->missingPlex('media@plex')];
        $this->connectionRegistry->method('getConnections')->willReturn([new Connection('media', 'Media', 'emby', true, 'host', 8096, false, '', 'key', '')]);
        $this->syncService->method('saveConnections')->willReturn(Result::databaseFailure('storage refused'));
        $body = ['_prev_id' => '', 'id' => 'plex_music', 'name' => 'Plex Music', 'type' => 'plex', '_missing_key' => 'media@plex', 'address' => 'host', 'port' => 32400, 'api_key' => 'k', 'enabled' => '1'];
        self::assertSame(400, $this->controller->upsertConnection($this->mockRequest($body))->getStatusCode());
        self::assertSame([['media@plex', 'plex_music'], ['media@plex', 'media@plex']], $this->takenKeys);

        $this->takenKeys = [];
        $this->keyIsFree = false;
        $refused = $this->controller->upsertConnection($this->mockRequest($body));
        self::assertSame(409, $refused->getStatusCode());
        self::assertStringContainsString('the data of Plex Music cannot go with it', $refused->getBody());
        self::assertSame([['media@plex', 'plex_music']], $this->takenKeys);
    }

    /** A missing connection whose own key config.json has again is not moved off it. */
    public function testAMissingConnectionBackInTheFileIsNotMoved(): void
    {
        $this->missing = [$this->missingPlex('plex_main')];
        $this->connectionRegistry->method('getConnections')->willReturn([new Connection('plex_main', 'Other', 'plex', true, 'host', 32400, false, '', 'key', '')]);

        self::assertSame(['plex_main', 'plex_music'], $this->savedIds(['id' => 'plex_music', 'name' => 'Plex Music', 'type' => 'plex']));
        self::assertSame([], $this->takenKeys);
    }

    public function testADeleteWhosePathsCannotBeReadIsRefused(): void
    {
        $this->connectionRegistry->method('getConnections')->willReturn([]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::databaseFailure('unreadable'));
        $this->syncService->expects(self::never())->method('saveConnections');

        self::assertSame(500, $this->controller->deleteConnection($this->mockRequest(['_prev_id' => 'sonarr_main']))->getStatusCode());
    }

    private function missingPlex(string $configKey): \App\Connections\Registry\MissingConnection
    {
        return new \App\Connections\Registry\MissingConnection(5, $configKey, new Connection($configKey, 'Plex Music', 'plex', true, 'host', 32400, false, '', '', ''), []);
    }

    /**
     * The ids the save of an upsert stores.
     *
     * @param array<string, mixed> $body
     * @return list<string>
     */
    private function savedIds(array $body): array
    {
        $saved = [];
        $this->syncService->method('saveConnections')->willReturnCallback(static function (array $connections) use (&$saved): Result {
            $saved = array_map(static fn(mixed $connection): string => Cast::toString(is_array($connection) ? ($connection['id'] ?? '') : ''), array_values($connections));

            return Result::success();
        });
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));
        $this->viewRenderer->method('render')->willReturn('');
        $response = $this->controller->upsertConnection($this->mockRequest($body + ['_prev_id' => '', 'address' => 'host', 'port' => 32400, 'api_key' => 'k', 'enabled' => '1']));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return $saved;
    }

    public function testDeleteConnectionRejectsInUse(): void
    {
        $this->connectionRegistry->method("getConnections")->willReturn([new Connection('sonarr_main', 'Sonarr Main', 'sonarr', true, 'host', 8989, false, '', '', '')]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['paths' => [['connection_config_key' => 'sonarr_main']]],
        ]));

        $response = $this->controller->deleteConnection($this->mockRequest(['_prev_id' => 'sonarr_main']));
        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('assigned', $response->getBody());
    }

    /**
     * A path's media servers are the second way a path can reference a connection.
     * Without this guard the delete succeeds at the connections layer and leaves a
     * dangling `media_servers` key in config.json, so every later library save fails
     * with a raw "[ConfigNormalizer] Unknown media_servers entry". A validation error
     * pointing at the wrong edit.
     */
    public function testDeleteConnectionRejectsMediaServerBinding(): void
    {
        $this->connectionRegistry->method("getConnections")->willReturn([new Connection('jf_main', 'Jellyfin', 'jellyfin', true, 'host', 8096, false, '', '', '')]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['paths' => [['media_servers' => ['jf_main']]]],
        ]));
        // The reject must fire BEFORE any save is attempted.
        $this->syncService->expects($this->never())->method('saveConnections');

        $response = $this->controller->deleteConnection($this->mockRequest(['_prev_id' => 'jf_main']));
        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('Media Servers', $response->getBody());
    }

    /**
     * A connection test that failed reports the failure flag and the tester's own message
     * with its internal prefix stripped. That string is shown verbatim beside the Test
     * button, and the prefix is noise to whoever reads it.
     */
    public function testAFailedConnectionTestIsAWellFormedRefusal(): void
    {
        // The prefix is what `withCategory()` puts on the message on its way out, so the
        // fixture builds it the same way rather than embedding the bracket literal, which
        // the logging rule forbids in source.
        $this->connectionProbe->method('test')->willReturn(
            Result::invalidArgumentFailure('Sonarr unreachable: Connection refused.')
                ->withCategory('ConnectionTester'),
        );

        $response = $this->controller->testConnection($this->mockRequest([]));

        self::assertSame(400, $response->getStatusCode());
        $decoded = self::decodeEnvelope($response);
        self::assertFalse($decoded['ok'] ?? null);
        self::assertSame('Sonarr unreachable: Connection refused.', $decoded['error'] ?? null);
        self::assertStringNotContainsString('ConnectionTester', $decoded['error'] ?? '');
    }

    /** One dispatch, so each provider row can name a real handler. */
    private function call(string $method, Request $request): Response
    {
        $response = $this->controller->{$method}($request);
        self::assertInstanceOf(Response::class, $response, $method . ' must return a Response');

        return $response;
    }

    /** @return array<string, mixed> */
    private static function decodeEnvelope(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded, 'the response is not a JSON envelope: ' . $response->getBody());

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
    /** @return iterable<string, array{bool}> */
    public static function connectionWriteKinds(): iterable
    {
        yield 'new connection' => [false];
        yield 'renamed connection' => [true];
    }

    /** Saving retains submitted fields and the edited connection's path mappings. */
    #[DataProvider('connectionWriteKinds')]
    public function testSaveForwardsTheCompleteConnection(bool $editing): void
    {
        $mappings = [['remote' => '/remote', 'local' => '/library']];
        $existing = $editing ? [
            new Connection('before', 'Old name', 'radarr', true, 'old.invalid', 7878, false, '', 'old-key', '', $mappings),
        ] : [];
        $this->connectionRegistry->method('getConnections')->willReturn($existing);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));
        $expected = [
            'id' => 'after', 'name' => 'Saved name', 'type' => 'radarr', 'enabled' => false,
            'address' => 'new.invalid', 'port' => 1, 'ssl' => true, 'base_url' => '/radarr',
            'web_url' => 'https://browser.invalid/radarr', 'api_key' => 'new-key', 'scan_requests' => 'off',
            'allowed_changes' => [],
        ];
        if ($editing) {
            $expected['path_mappings'] = $mappings;
        }
        $this->syncService->expects(self::once())->method('saveConnections')->with([$expected])
            ->willReturn(Result::success());
        $this->viewRenderer->method('render')->willReturn('<div>saved</div>');
        $body = [
            'id' => ' after ', 'name' => 'Saved name', 'type' => ' RADARR ', 'enabled' => '0',
            'address' => 'new.invalid', 'port' => '1', 'ssl' => '1', 'base_url' => '/radarr',
            'web_url' => ' https://browser.invalid/radarr ', 'api_key' => 'new-key', 'scan_requests' => 'off',
        ];
        if ($editing) {
            $body['_prev_id'] = 'before';
        }
        $response = $this->controller->upsertConnection($this->mockRequest($body));
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('<div>saved</div>', $response->getBody());
    }


}
