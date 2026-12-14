<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Model\Library;
use App\Config\Model\LibraryDefaultView;
use App\Config\Model\LibraryPath;
use App\Config\Model\TitleFolderException;
use App\Config\Registry\LibraryRegistry;
use App\Config\Registry\ProviderAvailability;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Files\ChildProcessPathAnswerProbe;
use App\Core\Files\DirectoryWriteProbe;
use App\Core\Files\DirectoryWriteProbeRecord;
use App\Core\Files\DirectoryWriteProbeRepository;
use App\Core\Files\MountTable;
use App\Core\Files\NetworkShareLookup;
use App\Core\Files\PathAnswerChild;
use App\Core\Files\PathAnswerProbe;
use App\Core\Files\PathAnswers;
use App\Core\Files\WriteProbeKind;
use App\Core\Files\WriteProbeStatus;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Access\LibraryRootWriteVerifier;
use App\Library\Libraries\LibraryRepository;
use App\Library\Libraries\TopLevelFolderRepository;
use App\Library\Services\LibraryConfigSyncService;
use App\Library\Statistics\LibraryStatisticsService;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\RebuildTitleMetadataSystemTask;
use App\Web\Controllers\LibraryController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\ConnectionRootFolderProbe;
use App\Web\Services\MediaServerFolderCheck;
use App\Web\Services\RebuildTitleMetadataTaskLauncher;
use App\Web\Services\TitleFolderList;
use App\Web\Services\TitleFolderListPage;
use App\Web\Services\TitleFolderRow;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\HeldPathAnswerProbe;
use Tests\Support\Files\InstrumentedRootGuard;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Process\SlowStartPhp;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Watch\InMemoryWatchScopeRecord;

#[AllowMockObjectsWithoutExpectations]
final class LibraryControllerEndpointsTest extends TestCase
{
    use CreatesTemporaryDirectories;
    private LibraryController $controller;

    /** @var MockObject&LibraryRepository */
    private LibraryRepository $libraryRepo;
    /** @var Stub&Config */
    private Config $config;
    /** @var MockObject&LibraryConfigSyncService */
    private LibraryConfigSyncService $syncService;
    /** @var MockObject&ViewRenderer */
    private ViewRenderer $viewRenderer;
    /** @var Stub&ResultHandler */
    private ResultHandler $resultHandler;
    /** @var MockObject&TaskHandler */
    private TaskHandler $taskHandler;
    /** @var MockObject&ConnectionRegistry */
    private ConnectionRegistry $connectionRegistry;
    /** @var Stub&LibraryRegistry */
    private LibraryRegistry $libraryRegistry;
    /** @var Stub&LibraryStatisticsService */
    private LibraryStatisticsService $statsService;
    private InstrumentedRootGuard $rootGuard;

    /** @var Result<array<string, DirectoryWriteProbeRecord>>|null */
    private ?Result $writeProbeResult = null;

    /** @var Result<array<string, mixed>>|null */
    private ?Result $verificationResult = null;

    /** @var list<string> The paths the answer probe reports as silent, none by default. */
    private array $silentPaths = [];

    /** The probe the path field asks through instead of the silent-paths stand-in, when set. */
    private ?PathAnswerProbe $probe = null;

    private SpyLogger $logger;

    private \App\Web\Services\ConnectionFirstFill&\PHPUnit\Framework\MockObject\Stub $firstFill;
    private \App\Web\Services\LibraryPathMetadata&\PHPUnit\Framework\MockObject\Stub $pathMetadata;
    private \App\Web\Services\LibraryPathMoveFollowUp&MockObject $moveFollowUp;

    /** The folder under the system temp that holds the lock the edits of the libraries take. */
    private string $lockDir;

    /** @var Result<array<string, string>>|null What the posted metadata choices read as, or null for what the request posts. */
    private ?Result $postedMetadata = null;

    /** @var array<string, mixed> */
    private array $cachedStats = [];

    /** @var array<string, list<string>> the folders each media server reports, by connection id */
    private array $serverFolders = [];

    /** What the path-verification probe answers: true, false, or null for not checked. */
    private ?bool $pathIsWritable = true;

    /** @var list<string> The folders the index holds under every path. */
    private array $indexedFolders = [];

    /** @var list<string> The folders holding media the index holds under every path. */
    private array $mediaDirectories = [];

    protected function setUp(): void
    {
        $this->libraryRepo = $this->createMock(LibraryRepository::class);
        $this->config = self::createStub(Config::class);
        $this->connectionRegistry = $this->createMock(ConnectionRegistry::class);
        $this->libraryRegistry = self::createStub(LibraryRegistry::class);
        $this->syncService = $this->createMock(LibraryConfigSyncService::class);
        // The live path hint asks whether the folder can be written, and a mock cannot invent
        // a final Result. Writable is the ordinary answer, and the case about a refusal says
        // so for itself.
        $this->syncService->method('verifyLibraryPath')->willReturnCallback(
            fn(string $path): Result => $this->verificationResult ?? Result::successWithArray([
                'path'     => $path,
                'exists'   => true,
                'writable' => $this->pathIsWritable,
                'detail'   => $this->pathIsWritable === false ? 'Permission denied' : '',
            ]),
        );
        $this->viewRenderer = $this->createMock(ViewRenderer::class);
        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->taskHandler = $this->createMock(TaskHandler::class);

        $this->statsService = self::createStub(LibraryStatisticsService::class);
        // The Libraries partial reads each library's cached statistics, and a stub cannot
        // invent a final Result, so the cache answers empty here.
        $this->statsService->method('getStats')->willReturnCallback(
            fn(): Result => Result::successWithArray($this->cachedStats),
        );

        $this->rootGuard = new InstrumentedRootGuard();
        $this->logger = new SpyLogger();
        $this->controller = new LibraryController(
            $this->libraryRepo,
            $this->statsService,
            $this->viewRenderer,
            $this->resultHandler,
            $this->taskHandler,
            $this->syncService,
            $this->logger,
            $this->connectionRegistry,
            $this->libraryRegistry,
            new \App\Realtime\Mercure\MercureSettings('', null, null, false),
            new \App\Library\Watch\WatcherCapability(\App\Core\Platform\HostPlatform::Linux, static fn(): bool => true),
            $this->config,
            new ProviderAvailability($this->connectionRegistry),
            // A real guard with a frozen clock, so no probe is ever slow enough to mark a
            // root and pathReachability() stats every path exactly as it did before the
            // guard was in front of it. The cases that need a marked root say so through
            // the guard itself. UnreachableRootGuardTest owns the marking behavior.
            $this->rootGuard,
            // The write verdict of a saved or deleted path, and the record the Access chip
            // reads. A stub verifier writes nothing, and an empty table is the never-probed
            // state every chip in these cases shows.
            self::createStub(LibraryRootWriteVerifier::class),
            $this->emptyWriteProbes(),
            $this->noOwedRefreshes(),
            new MediaServerFolderCheck($this->connectionRegistry, $this->rootFolderProbe(), self::createStub(ResultHandler::class)),
            new TaskRegistry(),
            new TitleFolderList($this->topLevelFolders(), self::createStub(\App\Library\Libraries\TitleFolderEvidence::class), $this->rootGuard, self::createStub(ResultHandler::class)),
            $this->answerProbe(),
            new InMemoryWatchScopeRecord(),
            // Only a UNC spelling is a share here, so no case reads this machine's mounts.
            new NetworkShareLookup(new MountTable(sys_get_temp_dir() . '/no-mount-table'), HostPlatform::Linux),
            $this->firstFill = self::createStub(\App\Web\Services\ConnectionFirstFill::class),
            $this->pathMetadata = self::createStub(\App\Web\Services\LibraryPathMetadata::class),
            new RebuildTitleMetadataTaskLauncher($this->taskHandler, new TaskRegistry(), self::createStub(\App\Library\Merge\MediaTitleOwedMergeRepository::class), self::createStub(\App\Library\EpisodeGuard\ShownEpisodeRepository::class), self::createConfiguredStub(\App\Library\Statistics\FileAddedDatesOwed::class, ['anyOwed' => \App\Core\Models\Result::successWithBool(false), 'repay' => \App\Core\Models\Result::successWithInt(0)])),
            // Read MediaInfo in Library Scans is on, so the page loads no MediaInfo callout.
            new \App\Web\Presenters\MediaInfoWaitingCallout(
                new \App\Library\Scanner\ScanMediaInfoSwitch(self::createConfiguredStub(Config::class, ['settingBool' => true])),
                self::createStub(\App\MediaInfo\Database\MediaInfoRepository::class),
                new TaskRegistry(),
                self::createStub(ResultHandler::class),
            ),
            $this->moveFollowUp = $this->createMock(\App\Web\Services\LibraryPathMoveFollowUp::class),
            \App\Library\Libraries\LibraryEditLock::in($this->lockDir = $this->createTemporaryDirectory('library-edit-lock')),
            new \App\Library\Libraries\LibraryRemoval(
                $this->libraryRepo,
                $this->libraryRegistry,
                $this->syncService,
                self::createStub(LibraryRootWriteVerifier::class),
                \App\Library\Libraries\LibraryEditLock::in($this->lockDir),
                self::createStub(ResultHandler::class),
            ),
            new \App\Tasks\System\PurgeScannedDataLauncher($this->taskHandler, new TaskRegistry(), self::createStub(ResultHandler::class)),
            new \App\Web\Presenters\PathDisplay($this->config, new \App\Core\Utils\MountMapResolver($this->config, $this->logger)),
        );
        $this->pathMetadata->method('posted')->willReturnCallback(fn(array $body): Result => $this->postedMetadata ?? Result::successWithArray(
            array_intersect_key($body, ['metadata_source' => 1, 'episode_order' => 1, 'provider_language' => 1, 'certification_country' => 1]),
        ));
    }

    /**
     * An answer probe that hands each question to {@see $probe} when a case sets one, and
     * otherwise reports the paths in {@see $silentPaths} as silent and asks nothing.
     */
    private function answerProbe(): PathAnswerProbe
    {
        return new class (fn(): array => $this->silentPaths, fn(): ?PathAnswerProbe => $this->probe) implements PathAnswerProbe {
            /**
             * @param \Closure(): list<string> $silent
             * @param \Closure(): ?PathAnswerProbe $probe
             */
            public function __construct(private readonly \Closure $silent, private readonly \Closure $probe) {}

            public function await(
                array    $paths,
                float    $patienceSeconds,
                \Closure $onSilence,
                float    $startSeconds = SettingsRegistry::CHILD_START_SECONDS,
            ): PathAnswers {
                $probe = ($this->probe)();
                if ($probe !== null) {
                    return $probe->await($paths, $patienceSeconds, $onSilence, $startSeconds);
                }
                $silent = array_values(array_intersect($paths, ($this->silent)()));
                foreach ($silent as $path) {
                    $onSilence($path, $patienceSeconds);
                }

                return $silent === [] ? PathAnswers::answered() : PathAnswers::silent($silent);
            }
        };
    }

    /**
     * The index answering with {@see $indexedFolders}, as the folders under any path.
     *
     * @return TopLevelFolderRepository&Stub
     */
    private function topLevelFolders(): TopLevelFolderRepository
    {
        $repository = self::createStub(TopLevelFolderRepository::class);
        $repository->method('namesUnder')->willReturnCallback(
            fn(): Result => Result::successWithArray(['folders' => $this->indexedFolders, 'files' => []]),
        );
        $repository->method('mediaDirectoriesUnder')->willReturnCallback(
            fn(): Result => Result::successWithArray($this->mediaDirectories),
        );

        return $repository;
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
            : Result::invalidArgumentFailure('The media server could not be reached.', \App\Core\Models\LogLevel::Debug);
        $probe = self::createStub(ConnectionRootFolderProbe::class);
        $probe->method('rootsFor')->willReturnCallback($answer);
        $probe->method('rootsForEach')->willReturnCallback(static function (array $connections) use ($answer): array {
            $answers = [];
            foreach ($connections as $connection) {
                self::assertInstanceOf(Connection::class, $connection);
                $answers[] = $answer($connection);
            }

            return $answers;
        });

        return $probe;
    }

    /**
     * A record holding nothing, because a stub cannot invent a final Result.
     *
     * @return DirectoryWriteProbeRepository&Stub
     */
    private function emptyWriteProbes(): DirectoryWriteProbeRepository
    {
        $probes = self::createStub(DirectoryWriteProbeRepository::class);
        $probes->method('all')->willReturnCallback(
            fn(): Result => $this->writeProbeResult ?? Result::successWithArray([]),
        );

        return $probes;
    }

    /** The callout above the list renders nothing, which is the state of a database nothing upgraded. */
    private function noOwedRefreshes(): \App\Web\Presenters\OwedRefreshCallout
    {
        $reader = self::createStub(\App\Library\OwedRefreshes\OwedRefreshReader::class);
        $reader->method('open')->willReturn(Result::successWithObject(new \App\Library\OwedRefreshes\OpenOwedRefreshes([], [])));

        return new \App\Web\Presenters\OwedRefreshCallout($reader, new \App\Tasks\Execution\TaskRegistry(), self::createStub(ResultHandler::class));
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

    /** Pins the JSON projection and the two templates against the same library state. */
    public function testIndexReturnsJsonAndHtmlFromTheSameProjection(): void
    {
        $libraries = [['id' => 7, 'config_key' => 'movies', 'paths' => [['path' => '/media/movies']]]];
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray($libraries));
        $this->libraryRegistry->method('getLibraries')->willReturn([
            new Library('movies', 'Movies', '', [new LibraryPath('/media/movies', 'movie', 1, null, true, readOnly: true)]),
        ]);
        $usable = new Connection('plex', 'Living room', 'plex', true, 'plex.test', 32400, false, '', 'test-key', '');
        $disabled = new Connection('sonarr', 'Disabled manager', 'sonarr', false, 'sonarr.test', 8989, false, '', 'test-key', '');
        $keyless = new Connection('radarr', 'Missing key', 'radarr', true, 'radarr.test', 7878, false, '', '', '');
        $this->connectionRegistry->method('getConnections')->willReturn([$usable, $disabled, $keyless]);
        $this->connectionRegistry->method('getEnabledConnections')->willReturn([$usable, $keyless]);
        $this->cachedStats = [
            'title_count' => '2', 'file_count' => '3', 'folder_count' => '4', 'total_size_bytes' => '500',
            'recently_added_30d' => '1', 'missing_mediainfo_count' => '2',
            'computed_at' => '2026-10-05 12:00:00', '_is_stale' => true,
        ];
        $this->writeProbeResult = Result::successWithArray([
            '/media/movies' => new DirectoryWriteProbeRecord('/media/movies', WriteProbeKind::Library, WriteProbeStatus::NotWritable, 'Permission denied', '', ''),
            '/app/temp' => new DirectoryWriteProbeRecord('/app/temp', WriteProbeKind::App, WriteProbeStatus::NotWritable, 'An app folder', '', ''),
            '/media/fine' => new DirectoryWriteProbeRecord('/media/fine', WriteProbeKind::Library, WriteProbeStatus::Writable, '', '', ''),
            '/media/gone' => new DirectoryWriteProbeRecord('/media/gone', WriteProbeKind::Library, WriteProbeStatus::Missing, 'The folder does not exist.', '', ''),
            '/media/refused' => new DirectoryWriteProbeRecord('/media/refused', WriteProbeKind::Library, WriteProbeStatus::NotWritable, DirectoryWriteProbe::REFUSED_DETAIL, '', ''),
        ]);
        $libraries[0]['default_view'] = 'last_used';
        $libraries[0]['paths'][0]['episode_notations'] = 'strict';
        $libraries[0]['paths'][0]['inotify_enabled'] = true;
        $libraries[0]['paths'][0]['read_only'] = true;
        $libraries[0]['paths'][0]['title_folder_exceptions'] = [];
        $libraries[0]['paths'][0]['episode_order'] = '';
        $libraries[0]['paths'][0]['read_nfo'] = false;
        $libraries[0]['paths'][0] += ['metadata_source' => '', 'provider_language' => '', 'certification_country' => '', 'use_original_title' => null];
        $payload = [
            'libraries' => $libraries,
            'connections' => [$usable->toBrowserArray()],
            'all_connections' => [$usable->toBrowserArray(), $disabled->toBrowserArray(), $keyless->toBrowserArray()],
            'enabled_provider_services' => ['plex', 'mediainfo'],
            'library_stats' => ['movies' => [
                'title_count' => 2, 'file_count' => 3, 'folder_count' => 4, 'total_size_bytes' => 500,
                'recently_added_30d' => 1, 'missing_mediainfo_count' => 2,
                'computed_at' => '2026-10-05 12:00:00', 'stale' => true,
            ]],
            'connection_names' => ['plex' => 'Living room', 'sonarr' => 'Disabled manager', 'radarr' => 'Missing key'],
            'connection_types' => ['plex' => 'plex', 'sonarr' => 'sonarr', 'radarr' => 'radarr'],
            'inotify_supported' => true,
            'inotify_unsupported_reason' => '',
            'unwritable_paths' => ['/media/movies' => 'Permission denied'],
            'watch_scope' => [],
            'path_metadata' => ['/media/movies' => ''],
        ];
        $request = self::createStub(Request::class);
        $request->method('wantsJson')->willReturn(true);
        $json = $this->controller->index($request);
        self::assertSame([200, ['Content-Type' => 'application/json; charset=UTF-8'], ['ok' => true, 'data' => $payload]], self::jsonSnapshot($json));
        self::assertStringNotContainsString('test-key', $json->getBody());

        $renders = [];
        $this->viewRenderer->method('render')->willReturnCallback(
            static function (string $template, array $data) use (&$renders): string {
                $renders[] = [$template, $data];
                return $template === 'layout.php' ? '<main>Libraries</main>' : '<section>Movies</section>';
            },
        );
        $response = $this->controller->index($this->mockRequest());
        self::assertSame([
            ['pages/settings/libraries.php', [...$payload, 'owed_refresh_groups' => [], 'mediainfo_waiting_shown' => false, 'new_path_reads_nfo' => false]],
            ['layout.php', [
                'pageTitle' => 'Library Settings', 'activeNav' => 'libraries', 'contentHtml' => '<section>Movies</section>',
                'mercureUrl' => '/.well-known/mercure?match=%2Ftasks&match=%2Fmem',
            ]],
        ], $renders);
        self::assertSame([200, ['Content-Type' => 'text/html; charset=UTF-8'], '<main>Libraries</main>'], [$response->getStatusCode(), $response->getHeaders(), $response->getBody()]);
    }

    public function testAFailedIndexSaysTheDatabaseReportedAnError(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::databaseFailure('Library read failed'));
        self::assertSame([500, ['Content-Type' => 'application/json; charset=UTF-8'], ['ok' => false, 'error' => ReaderMessage::DATABASE_ERROR]], self::jsonSnapshot($this->controller->index($this->mockRequest())));
    }

    public function testIndexKeepsUnmeasuredStatsAndFailedProbeReadsEmpty(): void
    {
        $libraries = [
            ['id' => 7, 'config_key' => 'movies'], ['id' => 0, 'config_key' => 'unindexed'], ['id' => 8, 'config_key' => ''],
        ];
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray($libraries));
        $this->writeProbeResult = Result::databaseFailure('Probe read failed');
        $request = self::createStub(Request::class);
        $request->method('wantsJson')->willReturn(true);
        self::assertSame([200, ['Content-Type' => 'application/json; charset=UTF-8'], ['ok' => true, 'data' => [
            'libraries' => $libraries, 'connections' => [], 'all_connections' => [],
            'enabled_provider_services' => ['mediainfo'], 'library_stats' => ['movies' => null], 'connection_names' => [],
            'connection_types' => [], 'inotify_supported' => true, 'inotify_unsupported_reason' => '', 'unwritable_paths' => [], 'watch_scope' => [], 'path_metadata' => [],
        ]]], self::jsonSnapshot($this->controller->index($request)));
    }

    /** @return iterable<string, array{string, int, array<string, mixed>}> */
    public static function verificationOutcomes(): iterable
    {
        yield 'exists' => ['exists', 200, ['ok' => true, 'message' => 'Path exists on disk.', 'data' => ['path' => '/verified', 'exists' => true, 'writable' => false]]];
        yield 'absent' => ['absent', 400, ['ok' => false, 'error' => 'Path does not exist on disk: /verified', 'data' => ['path' => '/verified', 'exists' => false]]];
        yield 'absent without resolved path' => ['no-path', 400, ['ok' => false, 'error' => 'Path does not exist on disk: /submitted', 'data' => []]];
        yield 'verification failure' => ['failure', 400, ['ok' => false, 'error' => 'Cannot inspect folder']];
    }

    /** @param array{ok: bool, message?: string, error?: string, data?: array<string, mixed>} $expected */
    #[DataProvider('verificationOutcomes')]
    public function testVerifyPathPinsSuccessAndFailureResponses(string $outcome, int $status, array $expected): void
    {
        $this->verificationResult = $outcome === 'failure'
            ? Result::fileSystemFailure('Cannot inspect folder')
            : Result::successWithArray($expected['data'] ?? []);
        self::assertSame([$status, ['Content-Type' => 'application/json; charset=UTF-8'], $expected], self::jsonSnapshot($this->controller->verifyPath($this->mockRequest(['path' => '/submitted']))));
    }

    /** Pins query input when the request has no body path. */
    public function testVerifyPathFallsBackToTheRequestInput(): void
    {
        $request = self::createStub(Request::class);
        $request->method('getBodyParams')->willReturn([]);
        $request->method('getStringInput')->willReturn('/query-folder');
        self::assertSame([200, ['Content-Type' => 'application/json; charset=UTF-8'], [
            'ok' => true, 'message' => 'Path exists on disk.',
            'data' => ['path' => '/query-folder', 'exists' => true, 'writable' => true, 'detail' => ''],
        ]], self::jsonSnapshot($this->controller->verifyPath($request)));
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function failedSaves(): iterable
    {
        yield 'library save' => ['upsertLibrary', ['name' => 'Movies']];
        yield 'library delete' => ['deleteLibrary', ['id' => 'movies']];
        yield 'path save' => ['upsertPath', ['library_config_key' => 'movies', 'path' => '/media/new']];
        yield 'path delete' => ['deletePath', ['library_config_key' => 'movies', 'orig_path' => '/media/old']];
    }

    /**
     * @param 'upsertLibrary'|'deleteLibrary'|'upsertPath'|'deletePath' $action
     * @param array<string, mixed> $body
     */
    #[DataProvider('failedSaves')]
    public function testSaveFailuresReturnTheServiceError(string $action, array $body): void
    {
        $libraries = $action === 'upsertLibrary' ? [] : [['id' => 7, 'config_key' => 'movies', 'paths' => [['path' => '/media/old']]]];
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray($libraries));
        $this->syncService->method('saveLibraries')->willReturn(Result::fileSystemFailure('Configuration is read only'));
        self::assertSame([400, ['Content-Type' => 'application/json; charset=UTF-8'], ['ok' => false, 'error' => 'Configuration is read only']], self::jsonSnapshot($this->controller->{$action}($this->mockRequest($body))));
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function editsOfTheLibraries(): iterable
    {
        yield from self::failedSaves();
        yield 'path move' => ['movePath', ['library_config_key' => 'movies', 'orig_path' => '/media/old', 'target_library_config_key' => 'films']];
    }

    /**
     * Every edit on Settings, Libraries reads the libraries and saves them while it holds the
     * edit lock, so a second edit from another page waits and then reads the list this one
     * saved, rather than saving a list that puts back what this one changed.
     *
     * @param 'upsertLibrary'|'deleteLibrary'|'upsertPath'|'deletePath'|'movePath' $action
     * @param array<string, mixed> $body
     */
    #[DataProvider('editsOfTheLibraries')]
    public function testAnEditReadsAndSavesTheLibrariesWhileItHoldsTheEditLock(string $action, array $body): void
    {
        $libraries = $action === 'upsertLibrary' ? [] : [
            ['id' => 7, 'config_key' => 'movies', 'paths' => [['path' => '/media/old', 'media_type' => 'movie']]],
            ['id' => 8, 'config_key' => 'films', 'paths' => []],
        ];
        $held = [];
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturnCallback(function () use (&$held, $libraries): Result {
            $held[] = 'read ' . ($this->editLockIsHeld() ? 'held' : 'free');

            return Result::successWithArray($libraries);
        });
        $this->syncService->expects(self::once())->method('saveLibraries')->willReturnCallback(function () use (&$held): Result {
            $held[] = 'save ' . ($this->editLockIsHeld() ? 'held' : 'free');

            return Result::fileSystemFailure('Configuration is read only');
        });

        $this->controller->{$action}($this->mockRequest($body));

        self::assertSame(['read held', 'save held'], array_slice($held, 0, 2));
        self::assertFalse($this->editLockIsHeld(), 'The lock is let go when the edit ends.');
    }

    /** Whether another holder has the edit lock, which a second handle on its file shows. */
    private function editLockIsHeld(): bool
    {
        $file = $this->lockDir . '/' . \App\Library\Libraries\LibraryEditLock::FILE_NAME;
        if (!is_file($file)) {
            return false;
        }
        $handle = fopen($file, 'c');
        self::assertNotFalse($handle);
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                return true;
            }
            flock($handle, LOCK_UN);

            return false;
        } finally {
            fclose($handle);
        }
    }

    public function testADeleteWhosePurgeCannotBeQueuedDeletesNothing(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'movies', 'paths' => [['path' => '/media/old']]],
        ]));
        $this->taskHandler->method('launch')->willReturn(Result::databaseFailure('Queue storage failed'));
        $this->syncService->expects(self::never())->method('saveLibraries');
        self::assertSame(
            [500, ['Content-Type' => 'application/json; charset=UTF-8'], ['ok' => false, 'error' => 'The purge could not be queued, and nothing was deleted. ' . ReaderMessage::DATABASE_ERROR]],
            self::jsonSnapshot($this->controller->deletePath($this->mockRequest([
                'library_config_key' => 'movies', 'orig_path' => '/media/old', 'purge' => '1',
            ]))),
        );
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function additionalRefusals(): iterable
    {
        yield 'delete without id' => ['deleteLibrary', [], 'Library ID is required.'];
        yield 'path without library' => ['upsertPath', ['path' => '/media/new'], 'Library is required.'];
        yield 'path with no media type chosen' => ['upsertPath', ['library_config_key' => 'movies', 'path' => '/media/new', 'media_type' => ''], "Choose the path's Media Type: Movie, Series, Music, or Other."];
        yield 'path delete unknown library' => ['deletePath', ['library_config_key' => 'missing', 'orig_path' => '/media/old'], 'Unknown library.'];
        yield 'library without a name' => ['upsertLibrary', ['name' => ' '], 'Enter a name for the library.'];
        yield 'edit of a library that is gone' => ['upsertLibrary', ['_prev_id' => 'gone', 'name' => 'Gone'], 'The library was not found, because it was deleted. Reload the page.'];
        yield 'equal path' => ['upsertPath', ['library_config_key' => 'movies', 'path' => '/media/old'], 'This path is already a library path, and one folder can be a library path only once.'];
        yield 'child path' => ['upsertPath', ['library_config_key' => 'movies', 'path' => '/media/old/child'], 'This path is inside "/media/old", which is already a library path, and one library path cannot hold another.'];
        yield 'parent path' => ['upsertPath', ['library_config_key' => 'movies', 'path' => '/media'], 'This path holds "/media/old", which is already a library path, and one library path cannot hold another.'];
    }

    /**
     * @param 'upsertLibrary'|'deleteLibrary'|'upsertPath'|'deletePath' $action
     * @param array<string, mixed> $body
     */
    #[DataProvider('additionalRefusals')]
    public function testAdditionalRefusalsPinTheStatusAndEnvelope(string $action, array $body, string $error): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'series'], ['config_key' => 'movies', 'paths' => [['path' => '/media/old']]],
        ]));
        $expected = ['ok' => false, 'error' => $error];
        // An overlap is what the line under the Path field already says, so the refusal names the field.
        if (str_contains($error, 'library path')) {
            $expected['field'] = 'path';
        }
        self::assertSame([400, ['Content-Type' => 'application/json; charset=UTF-8'], $expected], self::jsonSnapshot($this->controller->{$action}($this->mockRequest($body))));
    }

    public function testUpsertLibraryKeepsItsIdWhenEdited(): void
    {
        $library = ['id' => 7, 'config_key' => 'movies', 'name' => 'Movies', 'paths' => [['path' => '/media/movies']]];
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([$library]));
        $saved = [];
        $previousKeys = null;
        $this->syncService->method('saveLibraries')->willReturnCallback(static function (array $libraries, bool $requirePathsExist = true, array $acknowledgedPaths = [], bool $keepUnsubmittedWorkFolders = true, array $renamed = []) use (&$saved, &$previousKeys): Result {
            $saved = $libraries;
            $previousKeys = $renamed;
            return Result::success();
        });
        $this->viewRenderer->method('render')->willReturn('<div>Edited</div>');
        $response = $this->controller->upsertLibrary($this->mockRequest(['_prev_id' => 'movies', 'id' => 'films', 'name' => 'Films', 'description' => 'Features']));
        self::assertSame([array_replace($library, ['name' => 'Films', 'description' => 'Features'])], $saved);
        self::assertSame([], $previousKeys);
        self::assertSame([200, '<div>Edited</div>', 'movies'], [$response->getStatusCode(), $response->getBody(), $response->getHeaders()[LibraryController::SAVED_KEY_HEADER] ?? '']);
    }

    /** The dialog's Default View is saved with the library, a new one and an edited one alike. */
    public function testUpsertLibrarySavesTheDefaultViewTheDialogNames(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['id' => 7, 'config_key' => 'movies', 'name' => 'Movies', 'paths' => []],
        ]));
        $saved = [];
        $this->syncService->method('saveLibraries')->willReturnCallback(static function (array $libraries) use (&$saved): Result {
            $saved[] = array_map(static fn(mixed $library): mixed => is_array($library) ? ($library['default_view'] ?? null) : null, $libraries);
            return Result::success();
        });
        $this->viewRenderer->method('render')->willReturn('<div>Saved</div>');

        $this->controller->upsertLibrary($this->mockRequest(['_prev_id' => 'movies', 'name' => 'Movies', 'default_view' => 'flat']));
        $this->controller->upsertLibrary($this->mockRequest(['name' => 'TV Shows', 'default_view' => 'folder']));
        $this->controller->upsertLibrary($this->mockRequest(['name' => 'Music', 'default_view' => 'titles']));

        self::assertSame('flat', $saved[0][0] ?? null);
        self::assertSame('folder', $saved[1][1] ?? null);
        self::assertSame('last_used', $saved[2][1] ?? null);
    }

    /** No table holds a library's Default View, so a save that starts from the tables takes it from config.json. */
    public function testASaveFromTheTablesKeepsEachLibrarysDefaultView(): void
    {
        $this->libraryRegistry->method('getLibraries')->willReturn([
            new Library('movies', 'Movies', '', [], defaultView: LibraryDefaultView::Tree),
            new Library('series', 'Series', '', []),
        ]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['id' => 7, 'config_key' => 'movies', 'name' => 'Movies', 'paths' => []],
            ['id' => 8, 'config_key' => 'series', 'name' => 'Series', 'paths' => []],
        ]));
        $saved = [];
        $this->syncService->method('saveLibraries')->willReturnCallback(static function (array $libraries) use (&$saved): Result {
            $saved = $libraries;
            return Result::success();
        });
        $this->viewRenderer->method('render')->willReturn('<div>Saved</div>');

        $this->controller->upsertLibrary($this->mockRequest(['_prev_id' => 'series', 'name' => 'TV Shows']));

        $views = [];
        foreach ($saved as $library) {
            $views[] = is_array($library) ? ($library['default_view'] ?? null) : null;
        }
        self::assertSame(['tree', 'last_used'], $views);
    }

    public function testUpsertLibraryTakesItsIdFromTheNameWithANumberWhileTheIdIsTaken(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['id' => 7, 'config_key' => 'movies', 'name' => 'Feature Films'], ['id' => 8, 'config_key' => 'movies-2', 'name' => 'Old Movies'],
        ]));
        $saved = [];
        $this->syncService->method('saveLibraries')->willReturnCallback(static function (array $libraries) use (&$saved): Result {
            $saved = $libraries;
            return Result::success();
        });
        $this->viewRenderer->method('render')->willReturn('<div>Added</div>');
        $response = $this->controller->upsertLibrary($this->mockRequest(['id' => 'ignored', 'name' => 'Movies']));
        self::assertSame(['movies', 'movies-2', 'movies-3'], array_column($saved, 'config_key'));
        self::assertSame([200, 'movies-3'], [$response->getStatusCode(), $response->getHeaders()[LibraryController::SAVED_KEY_HEADER] ?? '']);
    }

    public function testReachabilityReadFailureReturnsAnEmptyPartial(): void
    {
        $this->libraryRepo->method('listPathStrings')->willReturn(Result::databaseFailure('Paths unavailable'));
        $response = $this->controller->pathReachability($this->mockRequest());
        self::assertSame([200, ['Content-Type' => 'text/html; charset=UTF-8'], ''], [$response->getStatusCode(), $response->getHeaders(), $response->getBody()]);
    }

    /** @return array{int, array<string, string>, mixed} */
    private static function jsonSnapshot(Response $response): array
    {
        return [$response->getStatusCode(), $response->getHeaders(), json_decode($response->getBody(), true, flags: JSON_THROW_ON_ERROR)];
    }

    public function testUpsertLibraryCreatesNewAndReturnsHtml(): void
    {
        $this->connectionRegistry->method("getConnections")->willReturn([]);
        $this->libraryRepo->method('listLibrariesWithPaths')
            ->willReturn(Result::successWithArray([]));
        $this->syncService->method('saveLibraries')->willReturn(Result::success());
        $this->viewRenderer->expects($this->atLeastOnce())->method('render')
            ->with('partials/settings/libraries/master-detail.php', $this->arrayHasKey('libraries'))
            ->willReturn('<div>libs</div>');

        $response = $this->controller->upsertLibrary($this->mockRequest([
            'name' => 'Movies',
        ]));
        $this->assertSame(200, $response->getStatusCode());
    }

    public function testUpsertLibraryRejectsEmptyName(): void
    {
        $response = $this->controller->upsertLibrary($this->mockRequest([
            'id' => 'movies', 'name' => '',
        ]));
        $this->assertSame(400, $response->getStatusCode());
    }

    public function testDeleteLibrarySucceeds(): void
    {
        $this->connectionRegistry->method("getConnections")->willReturn([]);
        $this->libraryRepo->method('listLibrariesWithPaths')
            ->willReturn(Result::successWithArray([['config_key' => 'movies']]));
        $this->syncService->method('saveLibraries')->willReturn(Result::success());
        $this->viewRenderer->method('render')->willReturn('<div>empty</div>');

        $response = $this->controller->deleteLibrary($this->mockRequest(['_prev_id' => 'movies']));
        $this->assertSame(200, $response->getStatusCode());
    }

    public function testDeleteLibraryKeepsScannedDataWhenPurgeIsNotRequested(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')
            ->willReturn(Result::successWithArray([['id' => 7, 'config_key' => 'movies']]));
        $this->syncService->expects($this->once())->method('saveLibraries')->with([])->willReturn(Result::success());
        $this->viewRenderer->method('render')->willReturn('<div>empty</div>');
        $this->taskHandler->expects($this->never())->method('launch');

        $response = $this->controller->deleteLibrary($this->mockRequest(['_prev_id' => 'movies']));
        $this->assertSame(200, $response->getStatusCode());
    }

    public function testDeleteLibraryWithItsPurgeQueuesThePurgeThatRemovesTheLibraryAfterIt(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')
            ->willReturn(Result::successWithArray([['id' => 7, 'config_key' => 'movies', 'name' => 'Movies']]));

        // Order is load-bearing, not cosmetic: purgeByLibrary() resolves its rows through the
        // library's own affinity, so the request removes nothing and the job removes the
        // library once its purge is done.
        $this->syncService->expects($this->never())->method('saveLibraries');
        $this->taskHandler->expects($this->once())->method('launch')
            ->with($this->callback(static fn(array $launch): bool => $launch['options'] === [
                'purge_library_id' => 7, 'then_remove' => 'library', 'remove_key' => 'movies',
            ] && $launch['target_summary'] === 'Movies'))
            ->willReturn(Result::successWithArray(['job_id' => 31]));

        $response = $this->controller->deleteLibrary($this->mockRequest([
            '_prev_id' => 'movies', 'purge' => '1',
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['ok' => true, 'message' => 'Purge Scanned Data queued.', 'data' => ['job_id' => 31]], json_decode($response->getBody(), true));
    }

    public function testDeleteLibraryLeavesTheLibraryAloneWhenThePurgeCannotBeQueued(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')
            ->willReturn(Result::successWithArray([['id' => 7, 'config_key' => 'movies']]));
        $this->taskHandler->method('launch')->willReturn(Result::databaseFailure('disk on fire'));
        $this->syncService->expects($this->never())->method('saveLibraries');

        $response = $this->controller->deleteLibrary($this->mockRequest([
            '_prev_id' => 'movies', 'purge' => '1',
        ]));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringContainsString('nothing was deleted', $response->getBody());
    }

    public function testDeleteLibraryRefusesToPurgeAnUnknownLibrary(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')
            ->willReturn(Result::successWithArray([['id' => 7, 'config_key' => 'movies']]));
        $this->taskHandler->expects($this->never())->method('launch');
        $this->syncService->expects($this->never())->method('saveLibraries');

        $response = $this->controller->deleteLibrary($this->mockRequest([
            '_prev_id' => 'nope', 'purge' => '1',
        ]));

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testDeletePathPurgesTheRowsOwnPathString(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'movies', 'paths' => [['path' => '/media/movies/']]],
        ]));
        $this->syncService->expects($this->never())->method('saveLibraries');

        // The request's orig_path is matched through a NORMALIZED key, but the
        // purge matches media_files rows on the path as stored. So the row's
        // own string has to be what reaches the purge, trailing slash and all.
        $this->taskHandler->expects($this->once())->method('launch')
            ->with($this->callback(static fn(array $launch): bool => $launch['options'] === [
                'purge_path' => '/media/movies/', 'then_remove' => 'path', 'remove_key' => 'movies',
            ]))
            ->willReturn(Result::successWithArray(['job_id' => 32]));

        $response = $this->controller->deletePath($this->mockRequest([
            'library_config_key' => 'movies', 'orig_path' => '/media/movies', 'purge' => '1',
        ]));

        $this->assertSame(200, $response->getStatusCode());
    }

    /** The two libraries a move reads, with the moved path's own settings. */
    private function librariesToMoveBetween(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['id' => 7, 'config_key' => 'movies', 'name' => 'Movies', 'paths' => [
                ['path' => '/media/4K', 'media_type' => 'movie', 'title_depth' => 2, 'connection_id' => 'radarr', 'media_servers' => ['plex'], 'inotify_enabled' => true, 'read_only' => true],
                ['path' => '/media/movies', 'media_type' => 'movie'],
            ]],
            ['id' => 8, 'config_key' => 'films', 'name' => 'Films', 'paths' => [['path' => '/media/films', 'media_type' => 'movie']]],
        ]));
    }

    /**
     * A move takes the path out of its library and adds it, with every setting it has, to the
     * other library, in one save, and tells what follows of both libraries.
     */
    public function testMovePathMovesThePathWithItsSettingsInOneSave(): void
    {
        $this->librariesToMoveBetween();
        $saved = null;
        $this->syncService->expects(self::once())->method('saveLibraries')->willReturnCallback(
            static function (array $libraries) use (&$saved): Result {
                $saved = $libraries;

                return Result::successWithArray(['affinity_paths' => ['/media/4K'], 'config_hash' => 'h1']);
            },
        );
        $this->moveFollowUp->expects(self::once())->method('afterMove')->with([7, 8], ['/media/4K'], 'h1');
        $this->viewRenderer->method('render')->willReturn('<div>libraries</div>');

        $response = $this->controller->movePath($this->mockRequest([
            'library_config_key' => 'movies', 'orig_path' => '/media/4K/', 'target_library_config_key' => 'films',
        ]));
        foreach ($response->afterSendWork() as $work) {
            $work();
        }

        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($saved);
        $pathsByLibrary = [];
        foreach ($saved as $library) {
            self::assertIsArray($library);
            $pathsByLibrary[Cast::toString($library['config_key'] ?? '')] = $library['paths'] ?? null;
        }
        self::assertSame([
            'movies' => [['path' => '/media/movies', 'media_type' => 'movie']],
            'films'  => [
                ['path' => '/media/films', 'media_type' => 'movie'],
                ['path' => '/media/4K', 'media_type' => 'movie', 'title_depth' => 2, 'connection_id' => 'radarr', 'media_servers' => ['plex'], 'inotify_enabled' => true, 'read_only' => true],
            ],
        ], $pathsByLibrary);
    }

    /**
     * The notice of a move names a Windows path with backslashes, as the Libraries page shows
     * it, although config.json holds it with forward slashes, and it ends with one period.
     */
    public function testMovePathSaysWhichPathMovedAsTheLibrariesPageShowsIt(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['id' => 7, 'config_key' => 'movies', 'name' => 'Movies', 'paths' => [['path' => 'S:/Media/4K', 'media_type' => 'movie']]],
            ['id' => 8, 'config_key' => 'films', 'name' => 'Films', 'paths' => [['path' => 'S:/Media/Films', 'media_type' => 'movie']]],
        ]));
        $this->syncService->method('saveLibraries')->willReturn(Result::successWithArray(['affinity_paths' => [], 'config_hash' => 'h1']));
        $this->viewRenderer->method('render')->willReturn('<div>libraries</div>');

        $response = $this->controller->movePath($this->mockRequest([
            'library_config_key' => 'movies', 'orig_path' => 'S:/Media/4K', 'target_library_config_key' => 'films',
        ]));

        self::assertSame(
            ['connection-saved' => ['message' => 'Moved the path "S:\\Media\\4K" to the library "Films".']],
            json_decode($response->getHeaders()['HX-Trigger'] ?? '', true),
        );
    }

    /** A path that overlaps a Windows path of the library names that path as the Libraries page shows it. */
    public function testAnOverlappingPathIsNamedAsTheLibrariesPageShowsIt(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'movies', 'paths' => [['path' => 'S:/Media/Old']]],
        ]));

        self::assertSame(
            [400, ['Content-Type' => 'application/json; charset=UTF-8'], ['ok' => false, 'error' => 'This path is inside "S:\\Media\\Old", which is already a library path, and one library path cannot hold another.', 'field' => 'path']],
            self::jsonSnapshot($this->controller->upsertPath($this->mockRequest(['library_config_key' => 'movies', 'path' => 'S:/Media/Old/Child', 'media_type' => 'movie']))),
        );
    }

    /**
     * With Show Paths As set to Client Paths, a refusal written below the web layer names its
     * path as the person's own computer names it, as the Libraries page lists it, although the
     * refusal itself holds the server path.
     *
     * @param \Closure(): Result<mixed> $refusal
     * @param non-empty-string $expected
     */
    #[DataProvider('refusalsNamingAServerPath')]
    public function testARefusedSaveNamesItsPathAsTheClientSeesIt(\Closure $refusal, string $expected): void
    {
        $this->showClientPaths();
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([['config_key' => 'shows', 'paths' => []]]));
        $this->syncService->method('saveLibraries')->willReturn($refusal());

        $answer = self::jsonSnapshot($this->controller->upsertPath($this->mockRequest(['library_config_key' => 'shows', 'path' => 'Z:/Shows', 'media_type' => 'series'])));

        self::assertSame(400, $answer[0]);
        $body = $answer[2];
        self::assertIsArray($body);
        $error = $body['error'] ?? null;
        self::assertIsString($error);
        self::assertStringStartsWith($expected, $error);
    }

    /** @return iterable<string, array{\Closure(): Result<mixed>, non-empty-string}> */
    public static function refusalsNamingAServerPath(): iterable
    {
        yield 'a save the database refused' => [
            static fn(): Result => \App\Library\Libraries\LibrarySaveFailure::named(Result::databaseFailure('refused for the test'), 'Shows', '/srv/library/media/Shows'),
            'Tabularr could not save the path "Z:\\Shows" of the library "Shows", because the database refused the change.',
        ];
        yield 'a folder that does not exist' => [
            static fn(): Result => (new ConfigNormalizer())->normalizeLibraries(
                [['id' => 'shows', 'name' => 'Shows', 'paths' => [['path' => 'Z:/Shows', 'media_type' => 'series']]]],
                [],
                requirePathsExist: true,
                mountMap: new \App\Config\Model\MountMap(['z:' => '/srv/library/media']),
            ),
            'The library "Shows" cannot use the path "Z:\\Shows".',
        ];
        // 510 item 5: the Media Type mismatch, an invalid media_type, and the title folder exception refusals.
        $refused = static fn(array $path, array $connections = []): \Closure => static fn(): Result => (new ConfigNormalizer())->normalizeLibraries(
            [['id' => 'shows', 'name' => 'Shows', 'paths' => [['path' => 'Z:/Shows', 'media_type' => 'series', ...$path]]]],
            $connections === [] ? [] : (new ConfigNormalizer())->normalizeConnections($connections)->getValue(),
            mountMap: new \App\Config\Model\MountMap(['z:' => '/srv/library/media']),
        );
        yield 'a Media Type the connection does not hold' => [
            $refused(['connection_id' => 'radarr_main'], ['radarr_main' => ['type' => 'radarr', 'address' => 'localhost', 'name' => 'Radarr']]),
            'Radarr holds movies, so Media Type of Z:\\Shows must be Movie.',
        ];
        yield 'an invalid media_type' => [
            $refused(['media_type' => 'bluray']),
            'A path of library shows has media_type "bluray" in config.json, which may be movie, series, music, or unknown: Z:\\Shows',
        ];
        $exceptions = [
            'title folder exceptions that are not a list' => ['Kids', 'The title folder exceptions of path Z:\\Shows must be a list.'],
            'a title folder exception that is not an object' => [['Kids'], 'Each title folder exception of path Z:\\Shows must name a folder and a depth.'],
            'a title folder exception with no folder' => [[['folder' => '', 'title_depth' => 1]], 'A title folder exception of path Z:\\Shows names no folder.'],
            'a title folder exception deeper than one folder' => [[['folder' => 'Kids/Bluey', 'title_depth' => 1]], 'The title folder exception "Kids/Bluey" of path Z:\\Shows must name one folder directly under the path.'],
            'a title folder exception with no depth' => [[['folder' => 'Kids', 'title_depth' => 4]], 'The title folder exception "Kids" of path Z:\\Shows must set a depth from 0 to 3.'],
            'two title folder exceptions of one folder' => [[['folder' => 'Kids', 'title_depth' => 1], ['folder' => 'Kids', 'title_depth' => 2]], 'Path Z:\\Shows names the folder "Kids" in two title folder exceptions.'],
        ];
        foreach ($exceptions as $case => [$raw, $expected]) {
            yield $case => [$refused(['title_folder_exceptions' => $raw]), $expected];
        }
    }

    /** Two library paths that overlap, as a save of every library refuses them, are named as the person's own computer names them. */
    public function testAnOverlapTheSaveRefusesNamesBothPathsAsTheClientSeesThem(): void
    {
        $this->showClientPaths();
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([['config_key' => 'shows', 'paths' => []]]));
        $this->syncService->method('saveLibraries')->willReturn((new ConfigNormalizer())->normalizeLibraries([
            ['id' => 'shows', 'name' => 'Shows', 'paths' => [['path' => '/srv/library/media/Shows/Anime', 'media_type' => 'series']]],
            ['id' => 'foreign', 'name' => 'Foreign Shows', 'paths' => [['path' => '/srv/library/media/Shows', 'media_type' => 'series']]],
        ], []));

        self::assertSame(
            // The folder does not exist here, which the line under the Path field says, so the refusal names the field.
            ['ok' => false, 'error' => 'The path "Z:\\Shows\\Anime" of the library "Shows" is inside "Z:\\Shows", which is already a path of the library "Foreign Shows", and one library path cannot hold another.', 'field' => 'path'],
            self::jsonSnapshot($this->controller->upsertPath($this->mockRequest(['library_config_key' => 'shows', 'path' => 'Z:/Shows/Anime', 'media_type' => 'series'])))[2],
        );
    }

    /**
     * A save refused for a reason the line under the Path field already says, a folder that does
     * not exist or one that overlaps a library path, names the field, so the dialog says it once.
     */
    public function testARefusalThePathLineSaysNamesTheField(): void
    {
        $root = $this->createTemporaryDirectory('field-refused-509');
        mkdir($root . '/Shows');
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'shows', 'name' => 'Shows', 'paths' => []],
            ['config_key' => 'foreign', 'name' => 'Foreign Shows', 'paths' => [['path' => PathNormalizer::normalize($root . '/Shows')]]],
        ]));
        // The save refuses with a sentence about the path, as the refusal of a missing folder and of an overlap carry one.
        $this->syncService->method('saveLibraries')->willReturnCallback(static fn(): Result => Result::invalidArgumentFailure('refused for the test')
            ->withPathMessage(\App\Core\Models\PathMessage::of('The path "{path}" is refused for the test.', ['{path}' => $root])));

        foreach (['a folder that does not exist' => $root . '/No Such Folder', 'a folder inside a path of another library' => $root . '/Shows'] as $case => $path) {
            $body = self::jsonSnapshot($this->controller->upsertPath($this->mockRequest(['library_config_key' => 'shows', 'path' => $path, 'media_type' => 'series'])))[2];
            self::assertIsArray($body, $case);
            self::assertSame('path', $body['field'] ?? null, $case);
        }
    }

    /**
     * WORK-FOLDER-PATH-LINE: a folder inside a work folder, a folder a task was pointed at, is
     * refused on save, so the line under the Path field says so at once, with the work folder's path
     * as Show Paths As writes it, rather than "Folder exists", and the save's refusal names the field.
     */
    public function testAPathInsideAWorkFolderIsRefusedUnderThePathField(): void
    {
        $root = $this->createTemporaryDirectory('work-folder-line-519');
        mkdir($root . '/Task Output');
        mkdir($root . '/Task Output/Season 1');
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([['config_key' => 'shows', 'name' => 'Shows', 'paths' => []]]));
        $this->libraryRegistry->method('getWorkFolders')->willReturn([
            new \App\Config\Model\Library('task-output', 'Task <Output>', '', [new \App\Config\Model\LibraryPath(PathNormalizer::normalize($root . '/Task Output'), 'unknown', 1, null, false)], \App\Config\Model\LibraryKind::WorkFolder),
        ]);
        $this->showClientPathsFrom($root);

        $line = $this->controller->validatePath($this->mockRequest(['path' => $root . '/Task Output/Season 1', 'library_config_key' => 'shows']))->getBody();
        self::assertStringContainsString(ViewEscape::escape('This path is inside the work folder "Task <Output>" at "Q:\\Task Output". Remove the work folder first.'), $line);
        self::assertStringNotContainsString('Folder exists', $line);
        self::assertStringNotContainsString('data-folder-exists', $line, 'The dialog asks no media server about a folder the save refuses.');

        $this->syncService->method('saveLibraries')->willReturnCallback(static fn(): Result => Result::invalidArgumentFailure('refused for the test')
            ->withPathMessage(\App\Core\Models\PathMessage::of('The path "{path}" is inside the work folder.', ['{path}' => $root])));
        $body = self::jsonSnapshot($this->controller->upsertPath($this->mockRequest(['library_config_key' => 'shows', 'path' => $root . '/Task Output/Season 1', 'media_type' => 'series'])))[2];
        self::assertIsArray($body);
        self::assertSame('path', $body['field'] ?? null, 'The save names the Path field, whose line already says why.');
    }

    /**
     * A save refused for a reason the line under the Path field does not say names no field, so
     * the dialog says it, also when the folder is missing and the refusal is about something else.
     */
    public function testARefusalThePathLineDoesNotSayNamesNoField(): void
    {
        $root = $this->createTemporaryDirectory('field-not-refused-509');
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([['config_key' => 'shows', 'name' => 'Shows', 'paths' => []]]));
        $this->syncService->method('saveLibraries')->willReturn(Result::fileSystemFailure('Configuration is read only'));

        foreach ([$root, $root . '/No Such Folder'] as $path) {
            $body = self::jsonSnapshot($this->controller->upsertPath($this->mockRequest(['library_config_key' => 'shows', 'path' => $path, 'media_type' => 'series'])))[2];

            self::assertIsArray($body);
            self::assertArrayNotHasKey('field', $body, $path);
        }
    }

    /**
     * A missing folder the person chose Add Anyway for is no longer what the save refuses, so a
     * refusal about the path for another reason names no field. Named, the line beside Save stayed
     * empty and the line under Path offered Add Anyway again, so the reason never showed.
     */
    public function testARefusalOfAMissingFolderAddedAnywayNamesNoField(): void
    {
        $missing = $this->createTemporaryDirectory('field-added-anyway-516') . '/No Such Folder';
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([['config_key' => 'shows', 'name' => 'Shows', 'paths' => []]]));
        $this->syncService->method('saveLibraries')->willReturnCallback(static fn(): Result => Result::invalidArgumentFailure('refused for the test')
            ->withPathMessage(\App\Core\Models\PathMessage::of('Radarr holds movies, so Media Type of {path} must be Movie.', ['{path}' => $missing])));

        $body = self::jsonSnapshot($this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'shows', 'path' => $missing, 'media_type' => 'series', 'allow_unreachable' => $missing,
        ])))[2];

        self::assertIsArray($body);
        self::assertArrayNotHasKey('field', $body);
        self::assertStringStartsWith('Radarr holds movies', Cast::toString($body['error'] ?? ''));
    }

    /** Show Paths As set to Client Paths, with `$root` mounted as `Q:` on the person's computer. */
    private function showClientPathsFrom(string $root): void
    {
        $this->config->method('settingString')->willReturnCallback(static fn(string $key): string => $key === 'ui.path_display' ? 'client' : '');
        $this->config->method('getMountMap')->willReturn(new \App\Config\Model\MountMap(['q:' => PathNormalizer::normalize($root)]));
    }

    /** Show Paths As set to Client Paths, with the server's `/srv/library/media` mounted as `Z:` on the person's computer. */
    private function showClientPaths(): void
    {
        $this->config->method('settingString')->willReturnCallback(static fn(string $key): string => $key === 'ui.path_display' ? 'client' : '');
        $this->config->method('getMountMap')->willReturn(new \App\Config\Model\MountMap(['z:' => '/srv/library/media']));
    }

    /**
     * The save leaves the files under the moved path to the follow-up, which runs once the
     * answer is sent, because pointing 317,117 files at their new library took 2.7 s and the
     * save itself takes well under a second without it.
     */
    public function testMovePathPointsTheFilesAtTheirLibraryOnlyAfterTheAnswer(): void
    {
        $this->librariesToMoveBetween();
        $deferred = null;
        $this->syncService->expects(self::once())->method('saveLibraries')->willReturnCallback(
            static function (mixed ...$arguments) use (&$deferred): Result {
                // The eighth argument is deferAffinity.
                $deferred = $arguments[7] ?? null;

                return Result::successWithArray(['affinity_paths' => ['/media/4K'], 'config_hash' => 'h1']);
            },
        );
        $moved = [];
        $this->moveFollowUp->method('afterMove')->willReturnCallback(static function (array $libraryIds, array $paths, string $configHash) use (&$moved): void {
            $moved[] = [$libraryIds, $paths, $configHash];
        });
        $this->viewRenderer->method('render')->willReturn('<div>libraries</div>');

        $response = $this->controller->movePath($this->mockRequest([
            'library_config_key' => 'movies', 'orig_path' => '/media/4K', 'target_library_config_key' => 'films',
        ]));

        self::assertTrue($deferred, 'The save is asked to leave the files to the follow-up.');
        self::assertSame([], $moved, 'Nothing follows the move before the answer is sent.');
        self::assertCount(1, $response->afterSendWork());
        $response->afterSendWork()[0]();
        self::assertSame([[[7, 8], ['/media/4K'], 'h1']], $moved);
    }

    /** @return iterable<string, array{array<string, string>, int, string}> */
    public static function refusedMoves(): iterable
    {
        $move = ['library_config_key' => 'movies', 'orig_path' => '/media/4K', 'target_library_config_key' => 'films'];
        yield 'no path' => [['orig_path' => ''] + $move, 400, 'Library and path are required.'];
        yield 'no library to move to' => [['target_library_config_key' => ''] + $move, 400, 'Choose the library to move the path to.'];
        yield 'the library it is in' => [['target_library_config_key' => 'movies'] + $move, 400, 'The path is already in that library. Choose another library.'];
        yield 'an unknown library' => [['library_config_key' => 'gone'] + $move, 400, 'Unknown library.'];
        yield 'a library that is gone or a work folder' => [['target_library_config_key' => 'downloads'] + $move, 400, 'The library to move the path to was not found, because it was deleted. Reload the page.'];
        yield 'a path the library does not hold' => [['orig_path' => '/media/films'] + $move, 400, 'Path not found.'];
    }

    /**
     * A move that names nothing to move, the library the path is in already, a library or a path
     * that is not there is refused before anything is saved.
     *
     * @param array<string, string> $body
     */
    #[DataProvider('refusedMoves')]
    public function testMovePathRefusesAMoveItCannotMake(array $body, int $status, string $error): void
    {
        $this->librariesToMoveBetween();
        $this->syncService->expects(self::never())->method('saveLibraries');
        $this->moveFollowUp->expects(self::never())->method('afterMove');

        self::assertSame([$status, ['Content-Type' => 'application/json; charset=UTF-8'], ['ok' => false, 'error' => $error]], self::jsonSnapshot($this->controller->movePath($this->mockRequest($body))));
    }

    /** A move is refused while a removal of libraries is held, as every other change of the libraries is. */
    public function testMovePathIsRefusedWhileARemovalIsHeld(): void
    {
        $this->librariesToMoveBetween();
        $this->syncService->method('heldRefusal')->willReturn(Result::invalidArgumentFailure(\App\Library\Cleanup\HeldLibraries::REFUSAL, \App\Core\Models\LogLevel::Warning));
        $this->syncService->expects(self::never())->method('saveLibraries');

        self::assertSame(
            [409, ['Content-Type' => 'application/json; charset=UTF-8'], ['ok' => false, 'error' => \App\Library\Cleanup\HeldLibraries::REFUSAL]],
            self::jsonSnapshot($this->controller->movePath($this->mockRequest(['library_config_key' => 'movies', 'orig_path' => '/media/4K', 'target_library_config_key' => 'films']))),
        );
    }

    /** A save the library rules refuse, as a path that overlaps a path of the other library is, answers with the rule's message and nothing follows. */
    public function testMovePathAnswersWithTheRefusalOfTheSave(): void
    {
        $this->librariesToMoveBetween();
        $overlap = 'The path "/media/films" of the library "Films" holds "/media/films/4K", which is already a path of the library "Films", and one library path cannot hold another.';
        $this->syncService->expects(self::once())->method('saveLibraries')->willReturn(Result::invalidArgumentFailure($overlap, \App\Core\Models\LogLevel::Warning));
        $this->moveFollowUp->expects(self::never())->method('afterMove');

        self::assertSame(
            [400, ['Content-Type' => 'application/json; charset=UTF-8'], ['ok' => false, 'error' => $overlap]],
            self::jsonSnapshot($this->controller->movePath($this->mockRequest(['library_config_key' => 'movies', 'orig_path' => '/media/4K', 'target_library_config_key' => 'films']))),
        );
    }

    public function testDeletePathIgnoresAnUnsetPurgeFlag(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'movies', 'paths' => [['path' => '/media/movies']]],
        ]));
        $this->syncService->method('saveLibraries')->willReturn(Result::success());
        $this->viewRenderer->method('render')->willReturn('<div>empty</div>');
        $this->taskHandler->expects($this->never())->method('launch');

        $response = $this->controller->deletePath($this->mockRequest([
            'library_config_key' => 'movies', 'orig_path' => '/media/movies', 'purge' => '0',
        ]));

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testUpsertPathAddsNewPathByLibraryConfigKey(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')
            ->willReturn(Result::successWithArray([['config_key' => 'movies', 'paths' => []]]));
        $this->syncService->expects($this->once())->method('saveLibraries')->willReturn(Result::success());
        $this->taskHandler->method('launch')->willReturn(Result::success());
        $this->viewRenderer->method('render')->willReturn('<div>paths</div>');

        // No orig_path to a new path added to the "movies" library.
        $response = $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'movies',
            'path'               => '/media/movies', 'media_type' => 'movie', 'title_depth' => '1',
        ]));
        $this->assertSame(200, $response->getStatusCode());
    }

    public function testUpsertPathEditsExistingPathByOrigPath(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'movies', 'paths' => [['path' => '/media/old', 'media_type' => 'movie']]],
        ]));
        $this->syncService->expects($this->once())->method('saveLibraries')->willReturn(Result::success());
        $this->taskHandler->method('launch')->willReturn(Result::success());
        $this->viewRenderer->method('render')->willReturn('<div>paths</div>');

        $response = $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'movies', 'orig_path' => '/media/old',
            'path'               => '/media/new', 'media_type' => 'movie', 'title_depth' => '1',
        ]));
        $this->assertSame(200, $response->getStatusCode());
    }

    /**
     * Re-point Files in the path dialog keeps the stored path, saves the rest of the edit,
     * queues no scan, and opens the Change Media Location dialog with the two paths once the
     * swap settles.
     */
    public function testUpsertPathMoveChoiceKeepsTheStoredPathAndOpensTheLocationDialog(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'movies', 'paths' => [['path' => '/media/old', 'media_type' => 'movie']]],
        ]));
        $saved = [];
        $this->syncService->expects($this->once())->method('saveLibraries')
            ->willReturnCallback(static function (array $libraries) use (&$saved): Result {
                $saved = $libraries;
                return Result::success();
            });
        $this->taskHandler->expects($this->never())->method('launch');
        $this->viewRenderer->method('render')->willReturn('<div>paths</div>');

        $response = $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'movies', 'orig_path' => '/media/old',
            'path'               => '/media/new', 'media_type' => 'series', 'title_depth' => '1',
            'location_choice'    => 'move', 'scan_after_save' => '1',
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([['path' => '/media/old', 'media_type' => 'series']], array_map(
            static fn(array $path): array => ['path' => $path['path'] ?? null, 'media_type' => $path['media_type'] ?? null],
            self::savedPaths($saved),
        ));
        $this->assertSame(
            '{"media-location-open":{"old_prefix":"/media/old","new_prefix":"/media/new"}}',
            $response->getHeaders()['HX-Trigger-After-Settle'] ?? null,
        );
    }

    /** With nothing else edited, Re-point Files saves nothing and still opens the dialog. */
    public function testUpsertPathMoveChoiceWithNoOtherEditSkipsTheSave(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'movies', 'paths' => [['path' => '/media/old', 'media_type' => 'movie']]],
        ]));
        $this->syncService->expects($this->never())->method('saveLibraries');
        $this->viewRenderer->method('render')->willReturn('<div>paths</div>');

        $response = $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'movies', 'orig_path' => '/media/old',
            'path'               => 'Z:\\media\\new', 'media_type' => 'movie', 'title_depth' => '1',
            'location_choice'    => 'move',
        ]));

        $this->assertSame(
            '{"media-location-open":{"old_prefix":"/media/old","new_prefix":"Z:/media/new"}}',
            $response->getHeaders()['HX-Trigger-After-Settle'] ?? null,
        );
    }

    /** Save as New Folder, or no answer at all, saves the new path as before and opens nothing. */
    public function testUpsertPathKeepChoiceSavesTheNewPath(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'movies', 'paths' => [['path' => '/media/old', 'media_type' => 'movie']]],
        ]));
        $saved = [];
        $this->syncService->expects($this->once())->method('saveLibraries')
            ->willReturnCallback(static function (array $libraries) use (&$saved): Result {
                $saved = $libraries;
                return Result::success();
            });
        $this->viewRenderer->method('render')->willReturn('<div>paths</div>');

        $response = $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'movies', 'orig_path' => '/media/old',
            'path'               => '/media/new', 'media_type' => 'movie', 'title_depth' => '1',
            'location_choice'    => 'keep',
        ]));

        $this->assertSame('/media/new', self::savedPaths($saved)[0]['path'] ?? null);
        $this->assertArrayNotHasKey('HX-Trigger-After-Settle', $response->getHeaders());
    }

    /**
     * The paths of the first library a save handed to saveLibraries().
     *
     * @param array<mixed> $saved
     * @return list<array<mixed>>
     */
    private static function savedPaths(array $saved): array
    {
        $library = $saved[0] ?? null;
        $paths = is_array($library) && is_array($library['paths'] ?? null) ? $library['paths'] : [];

        return array_values(array_filter($paths, is_array(...)));
    }

    public function testUpsertPathEditKeepsEnabledInotifyFlagFromConfigRegistry(): void
    {
        $this->libraryRegistry->method('getLibraries')->willReturn([
            new Library('movies', 'Movies', '', [
                new LibraryPath('/media/old', 'movie', 1, null, true),
            ]),
        ]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'movies', 'paths' => [['path' => '/media/old', 'media_type' => 'movie']]],
        ]));
        $this->syncService->expects($this->never())->method('saveLibraries');
        $this->taskHandler->expects($this->never())->method('launch');
        $this->viewRenderer->method('render')->willReturn('<div>paths</div>');

        // The checkbox is checked as it was rendered from config.json. The DB
        // projection does not contain this config-only flag, so the controller
        // must hydrate it before change detection.
        $response = $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'movies', 'orig_path' => '/media/old',
            'path'               => '/media/old', 'media_type' => 'movie', 'title_depth' => '1',
            'inotify_enabled'    => '1',
        ]));

        $this->assertSame(200, $response->getStatusCode());
    }

    /**
     * The read-only flag is config-only, exactly as `inotify_enabled` is, so the settings
     * page's database-backed projection does not carry it and the controller hydrates it
     * from the registry before comparing. Without that a reopened dialog reads "Read and
     * write" for a read-only path and the next save silently makes it true.
     */
    public function testUpsertPathEditKeepsTheReadOnlyFlagFromConfigRegistry(): void
    {
        $this->libraryRegistry->method('getLibraries')->willReturn([
            new Library('movies', 'Movies', '', [
                new LibraryPath('/media/old', 'movie', 1, null, false, readOnly: true),
            ]),
        ]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'movies', 'paths' => [['path' => '/media/old', 'media_type' => 'movie']]],
        ]));
        $this->syncService->expects($this->never())->method('saveLibraries');
        $this->viewRenderer->method('render')->willReturn('<div>paths</div>');

        $response = $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'movies', 'orig_path' => '/media/old',
            'path'               => '/media/old', 'media_type' => 'movie', 'title_depth' => '1',
            'read_only'          => '1',
        ]));

        $this->assertSame(200, $response->getStatusCode());
    }

    /** Changing the access alone is a change, and it is what gets written. */
    public function testUpsertPathSavesAPathTurnedBackToReadAndWrite(): void
    {
        $this->libraryRegistry->method('getLibraries')->willReturn([
            new Library('movies', 'Movies', '', [
                new LibraryPath('/media/old', 'movie', 1, null, false, readOnly: true),
            ]),
        ]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'movies', 'paths' => [['path' => '/media/old', 'media_type' => 'movie']]],
        ]));
        $savedAccess = null;
        $this->syncService->expects($this->once())->method('saveLibraries')
            ->willReturnCallback(static function (array $libraries) use (&$savedAccess): Result {
                $library = $libraries[0] ?? [];
                $paths = is_array($library) ? ($library['paths'] ?? []) : [];
                $path = is_array($paths) ? ($paths[0] ?? []) : [];
                $savedAccess = is_array($path) ? ($path['read_only'] ?? null) : null;

                return Result::success();
            });
        $this->viewRenderer->method('render')->willReturn('<div>paths</div>');

        $response = $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'movies', 'orig_path' => '/media/old',
            'path'               => '/media/old', 'media_type' => 'movie', 'title_depth' => '1',
            'read_only'          => '0',
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertFalse($savedAccess);
    }

    /** The checked cards are saved as one sorted list, and an unchanged set saves nothing. */
    public function testUpsertPathSavesTheCheckedMediaServers(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'movies', 'paths' => [['path' => '/media/old', 'media_type' => 'movie', 'media_servers' => ['plex']]]],
        ]));
        $saved = null;
        $this->syncService->expects($this->once())->method('saveLibraries')
            ->willReturnCallback(static function (array $libraries) use (&$saved): Result {
                $library = $libraries[0] ?? [];
                $paths = is_array($library) ? ($library['paths'] ?? []) : [];
                $path = is_array($paths) ? ($paths[0] ?? []) : [];
                $saved = is_array($path) ? $path : null;

                return Result::success();
            });
        $this->viewRenderer->method('render')->willReturn('<div>paths</div>');

        $response = $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'movies', 'orig_path' => '/media/old',
            'path'               => '/media/old', 'media_type' => 'movie', 'title_depth' => '1',
            'media_servers'      => ['plex', 'emby', 'plex', ' '],
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertIsArray($saved);
        $this->assertSame(['emby', 'plex'], $saved['media_servers'] ?? null);
        $this->assertArrayNotHasKey('media_servers_disabled', $saved);
        $this->assertArrayNotHasKey('media_server_connection_ids', $saved);
    }

    /** No card checked posts no key, which is None and a change from a named server. */
    public function testUpsertPathSavesNoCheckedServerAsAnEmptyList(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'movies', 'paths' => [['path' => '/media/old', 'media_type' => 'movie', 'media_servers' => ['plex']]]],
        ]));
        $saved = null;
        $this->syncService->expects($this->once())->method('saveLibraries')
            ->willReturnCallback(static function (array $libraries) use (&$saved): Result {
                $library = $libraries[0] ?? [];
                $paths = is_array($library) ? ($library['paths'] ?? []) : [];
                $path = is_array($paths) ? ($paths[0] ?? []) : [];
                $saved = is_array($path) ? ($path['media_servers'] ?? null) : null;

                return Result::success();
            });
        $this->viewRenderer->method('render')->willReturn('<div>paths</div>');

        $response = $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'movies', 'orig_path' => '/media/old',
            'path'               => '/media/old', 'media_type' => 'movie', 'title_depth' => '1',
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], $saved);
    }

    public function testUpsertPathKeepsAnUnchangedSetOfMediaServers(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'movies', 'paths' => [['path' => '/media/old', 'media_type' => 'movie', 'media_servers' => ['emby', 'plex']]]],
        ]));
        $this->syncService->expects($this->never())->method('saveLibraries');
        $this->viewRenderer->method('render')->willReturn('<div>paths</div>');

        $response = $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'movies', 'orig_path' => '/media/old',
            'path'               => '/media/old', 'media_type' => 'movie', 'title_depth' => '1',
            'media_servers'      => ['plex', 'emby'],
        ]));

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testUpsertPathDoesNotScanUnlessAsked(): void
    {
        // Saving a path used to queue a scan of it every time, so building a
        // library one path at a time queued a scan per path over a setup that
        // was not finished. The dialog's checkbox is unchecked by default, and an
        // unchecked checkbox posts nothing at all. Which must mean "no scan".
        $this->libraryRepo->method('listLibrariesWithPaths')
            ->willReturn(Result::successWithArray([['config_key' => 'movies', 'paths' => []]]));
        $this->syncService->expects($this->once())->method('saveLibraries')->willReturn(Result::success());
        $this->taskHandler->expects($this->never())->method('launch');
        $this->viewRenderer->method('render')->willReturn('<div>paths</div>');

        $response = $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'movies',
            'path'               => '/media/movies', 'media_type' => 'movie', 'title_depth' => '1',
        ]));

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testUpsertPathScansThePathWhenTheBoxIsChecked(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')
            ->willReturn(Result::successWithArray([['config_key' => 'movies', 'paths' => []]]));
        $this->syncService->method('saveLibraries')->willReturn(Result::success());
        $this->viewRenderer->method('render')->willReturn('<div>paths</div>');
        // Scoped to the saved path, not the whole library.
        $this->taskHandler->expects($this->once())->method('launch')
            ->with([
                'task_key'        => TaskKeys::scan('scan'),
                'target_paths'   => ['/media/movies'],
                'trigger_source' => 'manual',
            ])
            ->willReturn(Result::success());

        $response = $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'movies',
            'path'               => '/media/movies', 'media_type' => 'movie', 'title_depth' => '1',
            'scan_after_save'    => '1',
        ]));

        $this->assertSame(200, $response->getStatusCode());
    }

    /** A path that gives a connection its first library says which read the save queued. */
    public function testUpsertPathSaysWhichReadItQueued(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')
            ->willReturn(Result::successWithArray([['config_key' => 'movies', 'paths' => []]]));
        $this->syncService->method('saveLibraries')->willReturn(Result::success());
        $this->viewRenderer->method('render')->willReturn('<div>paths</div>');
        $this->firstFill->method('afterSave')->willReturn(['Get Latest from Media Managers']);

        $response = $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'movies',
            'path'               => '/media/movies', 'media_type' => 'movie', 'title_depth' => '1', 'connection_id' => 'radarr',
        ]));

        self::assertSame(
            ['connection-saved' => ['message' => 'The path is saved, and Get Latest from Media Managers is queued to read every title in the libraries its connections serve.']],
            json_decode($response->getHeaders()['HX-Trigger'] ?? '', true),
        );
    }

    /**
     * The libraries of the several-path cases: two series paths and a movie path in one library, and a
     * path with no media type in another. Only the first reads its NFO files and only the movie is read only.
     */
    private function severalPaths(): void
    {
        $this->libraryRegistry->method('getLibraries')->willReturn([
            new Library('tv', 'TV', '', [
                new LibraryPath('/media/tv/a', 'series', 1, null, true, readNfo: true, metadataSource: 'themoviedb'),
                new LibraryPath('/media/tv/b', 'series', 2, null, false),
                new LibraryPath('/media/films', 'movie', 1, null, false, readOnly: true),
            ]),
            new Library('misc', 'Misc', '', [new LibraryPath('/media/misc', 'unknown', 1, null, false)]),
        ]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'tv', 'paths' => [
                ['path' => '/media/tv/a', 'media_type' => 'series', 'title_depth' => 1],
                ['path' => '/media/tv/b', 'media_type' => 'series', 'title_depth' => 2],
                ['path' => '/media/films', 'media_type' => 'movie', 'title_depth' => 1],
            ]],
            ['config_key' => 'misc', 'paths' => [['path' => '/media/misc', 'media_type' => 'unknown', 'title_depth' => 1]]],
        ]));
        $this->viewRenderer->method('render')->willReturn('<div>paths</div>');
    }

    /** The error a refused save answers with. */
    private static function errorOf(Response $response): ?string
    {
        $body = json_decode($response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        return is_array($body) && is_string($body['error'] ?? null) ? $body['error'] : null;
    }

    /** @param list<array{0: string, 1: string}> $targets Each selected path, as its library and its folder. */
    private static function targets(array $targets): string
    {
        return (string) json_encode(array_map(static fn(array $target): array => ['library' => $target[0], 'path' => $target[1]], $targets));
    }

    /**
     * @param array<array-key, mixed> $saved
     * @return array<string, array<array-key, mixed>> Every saved path, by its folder.
     */
    private static function savedByFolder(array $saved): array
    {
        $byFolder = [];
        foreach ($saved as $library) {
            foreach (is_array($library) && is_array($library['paths'] ?? null) ? $library['paths'] : [] as $path) {
                if (is_array($path)) {
                    $byFolder[Cast::toString($path['path'] ?? '')] = $path;
                }
            }
        }

        return $byFolder;
    }

    /**
     * Saving several paths at once writes only the fields the person changed, to every selected path, and
     * keeps each path's own value of every other field, so a setting that differs by path stays as it was.
     */
    public function testSavingSeveralPathsChangesOnlyTheChangedFieldsOfEachSelectedPath(): void
    {
        $this->severalPaths();
        $saved = [];
        $this->syncService->expects($this->once())->method('saveLibraries')
            ->willReturnCallback(static function (array $libraries) use (&$saved): Result {
                $saved = $libraries;

                return Result::success();
            });

        $response = $this->controller->upsertPath($this->mockRequest([
            'targets'          => self::targets([['tv', '/media/tv/a'], ['tv', '/media/tv/b'], ['tv', '/media/films']]),
            'bulk_changed'     => 'read_nfo,inotify_enabled',
            'read_nfo'         => '1',
            'metadata_source'  => 'sonarr',
            'read_only'        => '0',
            'path'             => '',
        ]));

        self::assertSame(200, $response->getStatusCode());
        $paths = self::savedByFolder($saved);
        self::assertSame([true, true, true], [$paths['/media/tv/a']['read_nfo'], $paths['/media/tv/b']['read_nfo'], $paths['/media/films']['read_nfo']]);
        self::assertSame([false, false, false], [$paths['/media/tv/a']['inotify_enabled'], $paths['/media/tv/b']['inotify_enabled'], $paths['/media/films']['inotify_enabled']]);
        self::assertSame('themoviedb', $paths['/media/tv/a']['metadata_source'], 'A field the person did not change keeps each path\'s own value.');
        self::assertSame('', $paths['/media/tv/b']['metadata_source'] ?? '');
        self::assertTrue($paths['/media/films']['read_only'], 'Access was not changed, so the read-only path stays read only.');
        self::assertSame(2, $paths['/media/tv/b']['title_depth']);
        self::assertSame(false, $paths['/media/misc']['read_nfo'] ?? false, 'A path that was not selected is left alone.');
        self::assertSame(
            ['connection-saved' => ['message' => '3 paths are saved.']],
            json_decode($response->getHeaders()['HX-Trigger'] ?? '', true),
        );
    }

    /** A selected path that already had the changed settings is not counted, and the message says so. */
    public function testSavingSeveralPathsSaysHowManyItChanged(): void
    {
        $this->severalPaths();
        $this->syncService->expects($this->once())->method('saveLibraries')->willReturn(Result::success());

        $response = $this->controller->upsertPath($this->mockRequest([
            'targets'      => self::targets([['tv', '/media/tv/a'], ['tv', '/media/tv/b'], ['misc', '/media/misc']]),
            'bulk_changed' => 'inotify_enabled',
            'inotify_enabled' => '1',
        ]));

        self::assertSame(
            ['connection-saved' => ['message' => '2 of the 3 selected paths are saved. The other path already had these settings.']],
            json_decode($response->getHeaders()['HX-Trigger'] ?? '', true),
        );
    }

    /** Nothing to change saves nothing, and says why. */
    public function testSavingSeveralPathsThatAlreadyHaveTheSettingsSavesNothing(): void
    {
        $this->severalPaths();
        $this->syncService->expects($this->never())->method('saveLibraries');

        $response = $this->controller->upsertPath($this->mockRequest([
            'targets'      => self::targets([['tv', '/media/tv/b'], ['misc', '/media/misc']]),
            'bulk_changed' => 'read_only',
            'read_only'    => '0',
        ]));

        self::assertSame(
            ['connection-saved' => ['message' => 'No path is saved, because every selected path already had these settings.']],
            json_decode($response->getHeaders()['HX-Trigger'] ?? '', true),
        );
    }

    /**
     * A metadata field reaches only the selected paths whose media type has it, and NFO reading only the
     * paths with a media type, as the dialog of each path offers them.
     */
    public function testSavingSeveralPathsGivesEachPathOnlyWhatItsMediaTypeHas(): void
    {
        $this->severalPaths();
        $saved = [];
        $this->syncService->expects($this->once())->method('saveLibraries')
            ->willReturnCallback(static function (array $libraries) use (&$saved): Result {
                $saved = $libraries;

                return Result::success();
            });

        $this->controller->upsertPath($this->mockRequest([
            'targets'       => self::targets([['tv', '/media/tv/b'], ['tv', '/media/films'], ['misc', '/media/misc']]),
            'bulk_changed'  => 'episode_order,read_nfo',
            'episode_order' => 'dvd',
            'read_nfo'      => '1',
        ]));

        $paths = self::savedByFolder($saved);
        self::assertSame('dvd', $paths['/media/tv/b']['episode_order']);
        self::assertNotSame('dvd', $paths['/media/films']['episode_order'] ?? '', 'A movie has no episode order.');
        self::assertSame([true, true, false], [$paths['/media/tv/b']['read_nfo'], $paths['/media/films']['read_nfo'], $paths['/media/misc']['read_nfo'] ?? false]);
    }

    /**
     * A setting the dialog of several paths does not show never changes through it, even when the
     * request posts a new value for every setting of a path and names each one as changed.
     */
    public function testSavingSeveralPathsNeverChangesASettingTheDialogDoesNotShow(): void
    {
        $this->severalPaths();
        $saved = [];
        $this->syncService->expects($this->once())->method('saveLibraries')
            ->willReturnCallback(static function (array $libraries) use (&$saved): Result {
                $saved = $libraries;

                return Result::success();
            });
        $everything = [
            'path' => '/media/elsewhere', 'media_type' => 'music', 'title_depth' => '3', 'connection_id' => 'sonarr_main',
            'connection_config_key' => 'sonarr_main', 'media_servers' => ['plex_main'], 'episode_notations' => 'x',
            'title_folder_exceptions' => '[{"folder":"A","title_depth":2}]', 'location_choice' => 'move', 'allow_unreachable' => '/media/elsewhere',
            'library_config_key' => 'misc', 'orig_path' => '/media/misc', 'read_only' => '1', 'inotify_enabled' => '1', 'read_nfo' => '1',
        ];

        $this->controller->upsertPath($this->mockRequest([
            'targets'      => self::targets([['tv', '/media/tv/a'], ['tv', '/media/films']]),
            'bulk_changed' => implode(',', array_keys($everything)),
            ...$everything,
        ]));

        $paths = self::savedByFolder($saved);
        self::assertSame(['/media/tv/a', '/media/tv/b', '/media/films', '/media/misc'], array_keys($paths));
        $before = ['/media/tv/a' => ['media_type' => 'series', 'title_depth' => 1], '/media/films' => ['media_type' => 'movie', 'title_depth' => 1]];
        foreach ($before as $folder => $kept) {
            self::assertSame($kept, array_intersect_key($paths[$folder], $kept), $folder . ' keeps the settings the dialog does not show.');
            self::assertSame([], array_diff(array_keys($paths[$folder]), ['path', 'media_type', 'title_depth', ...LibraryPath::CONFIG_ONLY_KEYS]), $folder . ' gains no setting.');
            self::assertSame([true, true, true], [$paths[$folder]['read_only'], $paths[$folder]['inotify_enabled'], $paths[$folder]['read_nfo']]);
        }
        self::assertSame([], $paths['/media/tv/a']['title_folder_exceptions'], 'The posted exceptions never reach a path.');
        self::assertSame('strict', $paths['/media/tv/a']['episode_notations'], 'The path keeps its own episode notations.');
    }

    /** A selected path that is gone since the list was drawn refuses the whole save. */
    public function testSavingSeveralPathsRefusesAPathThatIsGone(): void
    {
        $this->severalPaths();
        $this->syncService->expects($this->never())->method('saveLibraries');

        $response = $this->controller->upsertPath($this->mockRequest([
            'targets'      => self::targets([['tv', '/media/tv/a'], ['tv', '/media/tv/gone']]),
            'bulk_changed' => 'read_nfo',
            'read_nfo'     => '1',
        ]));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(
            'A selected path is no longer in ' . SettingsPath::Libraries->value . ': /media/tv/gone. Close the dialog and select the paths again.',
            self::errorOf($response),
        );
    }

    /** An empty selection is refused. */
    public function testSavingSeveralPathsRefusesAnEmptySelection(): void
    {
        $this->severalPaths();
        $this->syncService->expects($this->never())->method('saveLibraries');

        $response = $this->controller->upsertPath($this->mockRequest(['targets' => '[]', 'bulk_changed' => 'read_nfo', 'read_nfo' => '1']));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('Select at least one path.', self::errorOf($response));
    }

    /** A scan that is refused after the path is saved says why, in the dialog. */
    public function testUpsertPathSaysWhyTheScanWasRefused(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')
            ->willReturn(Result::successWithArray([['config_key' => 'movies', 'paths' => []]]));
        $this->syncService->method('saveLibraries')->willReturn(Result::success());
        $this->viewRenderer->method('render')->willReturn('<div>paths</div>');
        $this->taskHandler->method('launch')->willReturn(Result::invalidArgumentFailure('A scan of this folder is already queued.'));

        $response = $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'movies',
            'path'               => '/media/movies', 'media_type' => 'movie', 'title_depth' => '1',
            'scan_after_save'    => '1',
        ]));

        self::assertSame(200, $response->getStatusCode(), 'The path is saved.');
        self::assertSame(
            ['library-path-scan-refused' => ['path' => '/media/movies', 'message' => 'The path is saved, but its scan was not queued. A scan of this folder is already queued.']],
            json_decode($response->getHeaders()['HX-Trigger-After-Settle'] ?? '', true),
        );
    }

    /** Save and Scan on a path stored as posted saves nothing and still scans, as after a refusal. */
    public function testSaveAndScanScansAPathThatDidNotChange(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'movies', 'paths' => [['path' => '/media/movies', 'media_type' => 'movie']]],
        ]));
        $this->syncService->expects($this->never())->method('saveLibraries');
        $this->viewRenderer->method('render')->willReturn('<div>paths</div>');
        $this->taskHandler->expects($this->once())->method('launch')->willReturn(Result::invalidArgumentFailure('Still refused.'));

        $response = $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'movies', 'orig_path' => '/media/movies',
            'path'               => '/media/movies', 'media_type' => 'movie', 'title_depth' => '1',
            'scan_after_save'    => '1',
        ]));

        self::assertStringContainsString('Still refused.', $response->getHeaders()['HX-Trigger-After-Settle'] ?? '');
    }

    public function testUpsertPathRejectsAFileAsALibraryPath(): void
    {
        // A folder that is merely absent is accepted (the app may run on another
        // host); a regular file is wrong everywhere, and is the typo this rejects.
        $file = $this->createTemporaryFile('lib-path', 'lib-path.tmp');
        $this->syncService->expects($this->never())->method('saveLibraries');

        $response = $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'movies', 'path' => $file,
        ]));

        unlink($file);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('not a folder', $response->getBody());
    }

    /**
     * A folder that gives no answer within the patience gets its own line with Check Again,
     * and nothing is asked of it in this process. On a Mac the line names the privacy prompt.
     */
    public function testValidatePathSaysAFolderThatDoesNotAnswerHasNotAnswered(): void
    {
        $this->silentPaths[] = '/Volumes/Media/Movies';
        $this->syncService->expects($this->never())->method('verifyLibraryPath');

        $body = $this->controller->validatePath($this->mockRequest(['path' => '/Volumes/Media/Movies']))->getBody();

        $this->assertStringContainsString('No answer from this folder after 3 s', $body);
        $this->assertStringContainsString('data-path-recheck', $body);
        $this->assertStringNotContainsString('data-folder-exists', $body);
        $this->assertStringNotContainsString('data-path-allow-unreachable', $body);
    }

    /**
     * The path field gives a slow start only its patience. A child that has not started by then
     * leaves the folder not checked, with Check Again and one notice, and nothing is asked of
     * it in this process. With three busy processes per core a Windows PHP start took a median
     * 6 s on 2026-11-12.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testValidatePathSaysAFolderIsNotCheckedWhenItsChildStartsTooLate(): void
    {
        $this->probe = new ChildProcessPathAnswerProbe(PathAnswerChild::windows(
            SlowStartPhp::prefix(30.0),
            'foreach (array_slice($argv, 2) as $p) { fwrite(STDOUT, "
"); }',
        ));
        $this->syncService->expects($this->never())->method('verifyLibraryPath');
        $startedAt = hrtime(true);

        $body = $this->controller->validatePath($this->mockRequest(['path' => '//nas/media/Movies']))->getBody();

        $elapsed = (hrtime(true) - $startedAt) / 1e9;
        $this->assertGreaterThanOrEqual(SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS, $elapsed);
        $this->assertLessThan(SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS + 2.0, $elapsed, 'The request waits only its patience for the start.');
        $this->assertStringContainsString('Not checked yet', $body);
        $this->assertStringContainsString('data-path-recheck', $body);
        $this->assertStringNotContainsString('No answer from this folder', $body);
        $this->assertStringNotContainsString('data-folder-exists', $body);
        $this->assertStringNotContainsString('data-path-allow-unreachable', $body);
        $this->assertSame(
            ['The process that asks whether //nas/media/Movies answers did not start within 3 s, so the library path field shows it as not checked yet.'],
            $this->logger->messagesAt(LogLevel::Notice),
        );
    }

    /**
     * A child that starts within the patience given to its start is not blamed for that start,
     * and the folder, the temp folder over the loopback admin share, is judged on its answer.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testValidatePathJudgesAFolderWhoseChildStartsLateOnItsAnswer(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));
        $this->probe = new ChildProcessPathAnswerProbe(PathAnswerChild::windows(
            SlowStartPhp::prefix(1.0),
            'foreach (array_slice($argv, 2) as $p) { fwrite(STDOUT, "
"); } usleep(200000);',
        ));

        $share = '//127.0.0.1/' . str_replace(':', '$', str_replace('\\', '/', sys_get_temp_dir()));

        $body = $this->controller->validatePath($this->mockRequest(['path' => $share]))->getBody();

        $this->assertStringNotContainsString('Not checked yet', $body);
        $this->assertStringNotContainsString('No answer from this folder', $body);
        $this->assertSame([], $this->logger->messagesAt(LogLevel::Notice));
    }

    /**
     * The probe is handed the patience as the child's time to start, so the request never
     * waits {@see SettingsRegistry::CHILD_START_SECONDS} for it.
     */
    public function testValidatePathGivesTheChildsStartOnlyThePatience(): void
    {
        $held = new HeldPathAnswerProbe(started: false);
        $this->probe = $held;

        $body = $this->controller->validatePath($this->mockRequest(['path' => '/Volumes/Media/Movies']))->getBody();

        $this->assertSame(SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS, $held->starts[0]);
        $this->assertStringContainsString('Not checked yet', $body);
    }

    /** The dialog asks the media servers only after an answer that carries this marker. */
    public function testValidatePathMarksAFolderThatExists(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));

        $found = $this->controller->validatePath($this->mockRequest(['path' => sys_get_temp_dir()]))->getBody();
        $missing = $this->controller->validatePath($this->mockRequest(['path' => sys_get_temp_dir() . '/no-such-folder-' . bin2hex(random_bytes(4))]))->getBody();

        $this->assertStringContainsString('data-folder-exists', $found);
        $this->assertStringNotContainsString('data-folder-exists', $missing);
    }

    /** The dialog opens its monitoring note for a share, read from the path without touching it. */
    public function testValidatePathMarksANetworkShare(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));

        $local = $this->controller->validatePath($this->mockRequest(['path' => sys_get_temp_dir()]))->getBody();
        // Windows asks the network for a share's host, and gives this one up within seconds.
        $share = $this->controller->validatePath($this->mockRequest(['path' => '//0.0.0.0/media/Movies']))->getBody();

        $this->assertStringNotContainsString('data-network-share', $local);
        $this->assertStringContainsString('data-network-share', $share);
    }

    public function testMediaServerFoldersAnswersOneEntryPerUsableMediaServer(): void
    {
        $this->connectionRegistry->method('getConnections')->willReturn([
            new Connection('plex_main', 'Plex Main', 'plex', true, 'plex.test', 32400, false, '', 'test-key', ''),
            new Connection('sonarr', 'Sonarr', 'sonarr', true, 'sonarr.test', 8989, false, '', 'test-key', ''),
            new Connection('plex_music', 'Plex Music', 'plex', true, 'plex.test', 32401, false, '', 'test-key', ''),
            new Connection('jellyfin_main', 'Jellyfin', 'jellyfin', true, 'jellyfin.test', 8096, false, '', 'test-key', ''),
            new Connection('emby_main', 'Emby', 'emby', true, 'emby.test', 8097, false, '', 'test-key', ''),
        ]);
        $this->serverFolders = [
            'plex_main'     => ['/media/Videos'],
            'plex_music'    => ['/media/Music'],
            'jellyfin_main' => ['/media/Videos/Movies/Action'],
        ];

        $response = $this->controller->mediaServerFolders($this->mockRequest(['path' => ' /media/Videos/Movies ']));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'ok'      => true,
            'path'    => '/media/Videos/Movies',
            'servers' => [
                ['id' => 'plex_main', 'state' => 'holds', 'reason' => ''],
                ['id' => 'plex_music', 'state' => 'holds none', 'reason' => ''],
                ['id' => 'jellyfin_main', 'state' => 'holds part', 'reason' => ''],
                ['id' => 'emby_main', 'state' => 'unknown', 'reason' => 'The media server could not be reached.'],
            ],
        ], json_decode($response->getBody(), true));
    }

    public function testMediaServerFoldersRefusesABlankPath(): void
    {
        $response = $this->controller->mediaServerFolders($this->mockRequest(['path' => '']));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(['ok' => false, 'error' => 'Enter a folder path.'], json_decode($response->getBody(), true));
    }

    public function testValidatePathReportsAFolderThatExists(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));

        $response = $this->controller->validatePath($this->mockRequest(['path' => sys_get_temp_dir()]));

        $this->assertStringContainsString('Folder exists', $response->getBody());
        $this->assertStringNotContainsString('read only', $response->getBody());
    }

    /**
     * The dialog says the share refuses writes while it is open, rather than leaving it to
     * the first task that tries.
     *
     * The Access field is untouched on purpose. Read only is a choice, and the app selecting
     * it here would hide a fault behind a setting the user never made.
     */
    public function testValidatePathReportsAFolderThatCannotBeWritten(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));
        $this->pathIsWritable = false;

        $response = $this->controller->validatePath($this->mockRequest(['path' => sys_get_temp_dir()]));

        $this->assertStringContainsString('read and not written', $response->getBody());
        $this->assertStringContainsString('Permission denied', $response->getBody());
        $this->assertStringContainsString('treats it as read only', $response->getBody());
    }

    /** A folder that takes new files and refuses their delete is named for what it refuses. */
    public function testValidatePathSaysTabularrCanAddFilesAndNotDeleteThem(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));
        $this->verificationResult = Result::successWithArray([
            'path'     => sys_get_temp_dir(),
            'exists'   => true,
            'writable' => false,
            'detail'   => \App\Core\Files\DirectoryWriteProbe::UNDELETABLE_DETAIL,
        ]);

        $body = $this->controller->validatePath($this->mockRequest(['path' => sys_get_temp_dir()]))->getBody();

        $this->assertStringContainsString(
            'Folder exists, but Tabularr can add files here and not delete them. Tabularr treats it as read only until that changes.',
            $body,
        );
        $this->assertStringNotContainsString('read and not written', $body);
    }

    /** A probe the guard skipped says nothing, so the hint stays on the plain answer. */
    public function testValidatePathSaysNothingAboutWritingWhenTheProbeWasSkipped(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([]));
        $this->pathIsWritable = null;

        $response = $this->controller->validatePath($this->mockRequest(['path' => sys_get_temp_dir()]));

        $this->assertStringContainsString('Folder exists', $response->getBody());
        $this->assertStringNotContainsString('read only', $response->getBody());
    }

    public function testValidatePathCallsOutAFilePickedInsteadOfItsFolder(): void
    {
        $file = $this->createTemporaryFile('lib-path', 'lib-path.tmp');

        $response = $this->controller->validatePath($this->mockRequest(['path' => $file]));

        unlink($file);
        $this->assertStringContainsString('is a file, not a folder', $response->getBody());
    }

    /**
     * The hint is a preview of the save, so it must not promise something the save will
     * refuse. It used to end "Save it anyway if this path exists where the app runs" while
     * `upsertPath()` rejected the very same path through `requirePathsExist: true`. The
     * sequence a mapped network drive walks a Windows user through, ending in a raw
     * `[ConfigNormalizer]` line.
     *
     * The parent here is a directory that exists on every host, and that used to make
     * the *reason* half empty by construction. A plain missing folder had no explanation
     * to give, so the line fell back to the generic "Not found on this machine, so it
     * cannot be saved yet". It has one now: the filesystem is asked, and the answer that
     * the folder above it exists is what separates a typo from an unmounted drive.
     *
     * A specific reason standing in for the generic line is the presenter's existing rule,
     * not a new one. An unreachable drive letter or share has always replaced it
     * outright. What still has to hold is the thing the generic line was rewritten for:
     * the hint is a preview of the save, so it must never invite a save that
     * `requirePathsExist: true` will then refuse. "Add Anyway" is the sanctioned way past,
     * and it is still the only one offered.
     */
    public function testValidatePathExplainsWhyAnAbsentFolderCannotBeSavedYet(): void
    {
        $response = $this->controller->validatePath($this->mockRequest([
            'path' => sys_get_temp_dir() . '/definitely-not-there-' . bin2hex(random_bytes(4)),
        ]));

        $this->assertStringContainsString('the folder above it', $response->getBody());
        $this->assertStringContainsString('Add Anyway', $response->getBody());
        $this->assertStringNotContainsString('Save it anyway', $response->getBody());
    }

    /**
     * A folder that overlaps a library path is refused by the save, so the line under the Path
     * field says which path holds which, in the sentence the save's refusal uses.
     *
     * @param \Closure(string): array{string, string, string} $paths the typed path, the stored path, and the expected sentence, from the temporary root
     */
    #[DataProvider('overlappingFolders')]
    public function testValidatePathSaysWhichPathHoldsWhich(\Closure $paths, string $storedLibrary): void
    {
        $root = $this->createTemporaryDirectory('overlap-509');
        mkdir($root . '/Child');
        [$typed, $stored, $expected] = $paths($root);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => $storedLibrary, 'name' => $storedLibrary === 'shows' ? 'Shows' : 'Foreign Shows', 'paths' => [['path' => $stored]]],
        ]));

        $response = $this->controller->validatePath($this->mockRequest(['path' => $typed, 'library_config_key' => 'shows']));

        $this->assertStringContainsString(ViewEscape::escape($expected), $response->getBody());
        $this->assertStringNotContainsString('covered', $response->getBody());
    }

    /** @return iterable<string, array{\Closure(string): array{string, string, string}, string}> */
    public static function overlappingFolders(): iterable
    {
        yield 'a folder inside a path of the same library' => [
            static fn(string $root): array => [$root . '/Child', $root, 'This path is inside "' . PathNormalizer::forDisplay($root) . '", which is already a library path, and one library path cannot hold another.'],
            'shows',
        ];
        yield 'a folder that holds a path of the same library' => [
            static fn(string $root): array => [$root, $root . '/Child', 'This path holds "' . PathNormalizer::forDisplay($root . '/Child') . '", which is already a library path, and one library path cannot hold another.'],
            'shows',
        ];
        yield 'a folder that is a path already' => [
            static fn(string $root): array => [$root, $root, 'This path is already a library path, and one folder can be a library path only once.'],
            'shows',
        ];
        yield 'a folder inside a path of another library' => [
            static fn(string $root): array => [$root . '/Child', $root, 'This path is inside "' . PathNormalizer::forDisplay($root) . '", which is already a path of the library "Foreign Shows", and one library path cannot hold another.'],
            'foreign',
        ];
    }

    /** With Show Paths As set to Client Paths, the line names the path that holds the folder as the person's own computer does. */
    public function testValidatePathNamesTheOverlappingPathAsTheClientSeesIt(): void
    {
        $root = $this->createTemporaryDirectory('overlap-client-509');
        mkdir($root . '/Shows');
        mkdir($root . '/Shows/Extras');
        $this->showClientPathsFrom($root);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'shows', 'name' => 'Shows', 'paths' => [['path' => PathNormalizer::normalize($root . '/Shows')]]],
        ]));

        $response = $this->controller->validatePath($this->mockRequest(['path' => $root . '/Shows/Extras', 'library_config_key' => 'shows']));

        $this->assertStringContainsString(ViewEscape::escape('This path is inside "Q:\\Shows", which is already a library path'), $response->getBody());
    }

    /** With Show Paths As set to Client Paths, the line under the Path field names the folder above a missing path as the person's own computer does. */
    public function testValidatePathNamesTheFolderAboveAMissingPathAsTheClientSeesIt(): void
    {
        $root = $this->createTemporaryDirectory('missing-client-509');
        $this->showClientPathsFrom($root);

        $response = $this->controller->validatePath($this->mockRequest(['path' => $root . '/No Such Folder']));
        // The Add Anyway button carries the path as the server holds it, which the save reads.
        $line = explode('<button', $response->getBody())[0];

        $this->assertStringContainsString('the folder above it (Q:) does.', $line);
        $this->assertStringNotContainsString(PathNormalizer::forDisplay($root), $line);
    }

    public function testValidatePathDoesNotAccuseAnEditedPathOfDuplicatingItself(): void
    {
        $dir = sys_get_temp_dir();
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'shows', 'name' => 'Shows', 'paths' => [['path' => $dir]]],
        ]));

        // Editing the very path that is configured: orig_path names it, so the
        // row it already owns must not be reported as a clash.
        $response = $this->controller->validatePath($this->mockRequest([
            'path' => $dir, 'orig_path' => $dir,
        ]));

        $this->assertStringContainsString('Folder exists', $response->getBody());
        $this->assertStringNotContainsString('library path', $response->getBody());
    }

    /**
     * The ordinary case on a working install, and it must render as nothing rather than
     * as a reassuring banner. The wrapper collapses on `:empty`.
     */
    public function testReachabilityReportsNothingWhenEveryPathIsReachable(): void
    {
        $this->libraryRepo->method('listPathStrings')
            ->willReturn(Result::successWithArray([sys_get_temp_dir()]));

        $response = $this->controller->pathReachability($this->mockRequest([]));

        $this->assertSame('', $response->getBody());
    }

    public function testReachabilityNamesAPathThatIsNotThere(): void
    {
        $missing = $this->createTemporaryDirectory('definitely-not-there') . '/definitely-not-there';
        $this->libraryRepo->method('listPathStrings')
            ->willReturn(Result::successWithArray([sys_get_temp_dir(), $missing]));

        $response = $this->controller->pathReachability($this->mockRequest([]));

        $this->assertStringContainsString('1&nbsp;library path cannot be opened', $response->getBody());
        $this->assertStringContainsString(htmlspecialchars($missing, ENT_QUOTES, 'UTF-8'), $response->getBody());
    }

    /**
     * Each probe of an unreachable share costs a network timeout, so a path configured
     * twice must not be paid for twice.
     */
    public function testReachabilityProbesEachDistinctPathOnce(): void
    {
        $missing = $this->createTemporaryDirectory('definitely-not-there') . '/definitely-not-there';
        $this->libraryRepo->method('listPathStrings')
            ->willReturn(Result::successWithArray([$missing, $missing]));

        $response = $this->controller->pathReachability($this->mockRequest([]));

        $this->assertStringContainsString('1&nbsp;library path cannot be opened', $response->getBody());
    }

    public function testReachabilityRetryBypassesARecentlyMarkedRoot(): void
    {
        $missing = $this->createTemporaryDirectory('retry-not-there') . '/retry-not-there';
        $this->libraryRepo->method('listPathStrings')
            ->willReturn(Result::successWithArray([$missing]));
        $this->rootGuard->recordChildProbe($missing, 2_301.0);

        $skipped = $this->controller->pathReachability($this->mockRequest([]))->getBody();
        self::assertStringContainsString('1&nbsp;library path was not checked', $skipped);

        $retried = $this->controller->pathReachability($this->mockRequest(['retry' => '1']));
        self::assertStringContainsString('1&nbsp;library path cannot be opened', $retried->getBody());
    }

    /**
     * The guard is shared with every other caller, so the Media Table can mark a root
     * before this endpoint has checked anything. Dropping the path from the answer renders
     * as an empty callout, which is this surface's way of saying every path opens.
     */
    public function testReachabilityReportsAPathItCouldNotCheck(): void
    {
        $missing = $this->createTemporaryDirectory('already-marked') . '/already-marked';
        $this->libraryRepo->method('listPathStrings')
            ->willReturn(Result::successWithArray([$missing]));
        $this->rootGuard->recordChildProbe($missing, 2_301.0);

        $body = $this->controller->pathReachability($this->mockRequest([]))->getBody();

        self::assertStringContainsString('1&nbsp;library path was not checked', $body);
        self::assertStringContainsString(htmlspecialchars($missing, ENT_QUOTES, 'UTF-8'), $body);
        self::assertStringNotContainsString('cannot be opened', $body);
    }

    /**
     * The first slow path marks the root the second one is under, so one pass produces both
     * states at once. Both paths are named, and only the probed one is called unopenable.
     */
    public function testReachabilitySeparatesTheProbedPathFromTheOneItThenSkipped(): void
    {
        $root = $this->createTemporaryDirectory('mixed-verdicts');
        $first = $root . '/first-not-there';
        $second = $root . '/second-not-there';
        $this->libraryRepo->method('listPathStrings')
            ->willReturn(Result::successWithArray([$first, $second]));
        $this->rootGuard->stopAnsweringFor($first);

        $body = $this->controller->pathReachability($this->mockRequest([]))->getBody();

        self::assertStringContainsString('1&nbsp;library path cannot be opened right now', $body);
        self::assertStringContainsString('1&nbsp;library path was not checked', $body);
        self::assertStringContainsString(htmlspecialchars($first, ENT_QUOTES, 'UTF-8'), $body);
        self::assertStringContainsString(htmlspecialchars($second, ENT_QUOTES, 'UTF-8'), $body);
    }

    /** A spent budget is not a fault of the path it stopped at, and the wording says so. */
    public function testReachabilitySaysWhenTheCheckRanOutOfProbingTime(): void
    {
        $missing = $this->createTemporaryDirectory('budget-spent') . '/budget-spent';
        $this->libraryRepo->method('listPathStrings')
            ->willReturn(Result::successWithArray([$missing]));
        // Another root, so this path's own root is unmarked and only the window budget
        // stands between it and a probe.
        $this->rootGuard->recordProbe('//elsewhere/share/anything', 2_100.0);

        $body = $this->controller->pathReachability($this->mockRequest([]))->getBody();

        self::assertStringContainsString('1&nbsp;library path was not checked', $body);
        self::assertStringContainsString('ran out of probing time', $body);
    }

    /**
     * Reporting the skipped paths must not reach the filesystem to do it. The bound this
     * endpoint keeps is one timeout per root per retry window, and a reason phrased by
     * asking the same dead storage again would spend it on wording.
     */
    public function testReachabilityAddsNoProbesWhileARootIsInsideItsRetryWindow(): void
    {
        $missing = $this->createTemporaryDirectory('no-extra-probes') . '/no-extra-probes';
        $this->libraryRepo->method('listPathStrings')
            ->willReturn(Result::successWithArray([$missing]));
        $this->rootGuard->recordChildProbe($missing, 2_301.0);
        $probesAfterMarking = $this->rootGuard->probes;

        $this->controller->pathReachability($this->mockRequest([]));
        $this->controller->pathReachability($this->mockRequest([]));

        self::assertSame($probesAfterMarking, $this->rootGuard->probes);
    }

    /** Past the retry window the path is probed again, and a path that opens says nothing. */
    public function testReachabilityClearsTheReportOnceTheRootAnswersAgain(): void
    {
        $present = $this->createTemporaryDirectory('recovered');
        $this->libraryRepo->method('listPathStrings')
            ->willReturn(Result::successWithArray([$present]));
        $this->rootGuard->recordChildProbe($present, 2_301.0);

        self::assertStringContainsString(
            'was not checked',
            $this->controller->pathReachability($this->mockRequest([]))->getBody(),
        );

        $this->rootGuard->testClock->advance(SettingsRegistry::UNREACHABLE_ROOT_RETRY_SECONDS + 1);

        self::assertSame('', $this->controller->pathReachability($this->mockRequest([]))->getBody());
    }

    /** One empty library called "movies", ready to receive a path. */
    private function libraryReadyForPathSave(): void
    {
        $this->connectionRegistry->method('getConnections')->willReturn([]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'movies', 'name' => 'Movies', 'paths' => []],
        ]));
        $this->viewRenderer->method('render')->willReturn('<div>libs</div>');
    }

    public function testUpsertPathForwardsAnAcknowledgmentThatMatchesThePathBeingSaved(): void
    {
        $this->libraryReadyForPathSave();
        $path = 'Z:\\Videos\\Anime';

        $this->syncService->expects($this->once())->method('saveLibraries')
            ->with($this->anything(), $this->anything(), [$path])
            ->willReturn(Result::success());

        $response = $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'movies',
            'path'               => $path,
            'allow_unreachable'  => $path,
        ]));

        $this->assertSame(200, $response->getStatusCode());
    }

    /**
     * Edit the field after clicking "Add Anyway" and the acknowledgment is withdrawn:
     * the warning the user accepted was about a different path. The save then refuses
     * again, which is the correct answer rather than a regression.
     */
    public function testUpsertPathDropsAnAcknowledgmentForADifferentPath(): void
    {
        $this->libraryReadyForPathSave();

        $this->syncService->expects($this->once())->method('saveLibraries')
            ->with($this->anything(), $this->anything(), [])
            ->willReturn(Result::success());

        $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'movies',
            'path'               => 'Z:\\Videos\\Something-Else',
            'allow_unreachable'  => 'Z:\\Videos\\Anime',
        ]));
    }

    /** No acknowledgment posted is the ordinary case, and must stay strict. */
    public function testUpsertPathSendsNoAcknowledgmentWhenNoneWasGiven(): void
    {
        $this->libraryReadyForPathSave();

        $this->syncService->expects($this->once())->method('saveLibraries')
            ->with($this->anything(), $this->anything(), [])
            ->willReturn(Result::success());

        $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'movies',
            'path'               => 'Z:\\Videos\\Anime',
        ]));
    }

    public function testUpsertPathRejectsEmptyPath(): void
    {
        $response = $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'movies', 'path' => '',
        ]));
        $this->assertSame(400, $response->getStatusCode());
    }

    public function testUpsertPathRejectsUnknownLibrary(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')
            ->willReturn(Result::successWithArray([]));

        $response = $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'nope', 'path' => '/media/movies',
        ]));
        $this->assertSame(400, $response->getStatusCode());
    }

    public function testUpsertPathRejectsMissingEditTarget(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'movies', 'paths' => [['path' => '/media/existing']]],
        ]));

        // orig_path names a path that no longer exists in the library.
        $response = $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'movies', 'orig_path' => '/media/gone',
            'path'               => '/media/renamed', 'media_type' => 'movie',
        ]));
        $this->assertSame(400, $response->getStatusCode());
    }

    public function testDeletePathSucceedsByPath(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'movies', 'paths' => [['path' => '/media/movies']]],
        ]));
        $this->syncService->expects($this->once())->method('saveLibraries')->willReturn(Result::success());
        $this->viewRenderer->method('render')->willReturn('<div>empty</div>');

        $response = $this->controller->deletePath($this->mockRequest([
            'library_config_key' => 'movies', 'orig_path' => '/media/movies',
        ]));
        $this->assertSame(200, $response->getStatusCode());
    }

    public function testDeletePathRejectsMissingFields(): void
    {
        $response = $this->controller->deletePath($this->mockRequest([]));
        $this->assertSame(400, $response->getStatusCode());
    }

    public function testDeletePathRejectsUnknownPath(): void
    {
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'movies', 'paths' => [['path' => '/media/movies']]],
        ]));

        $response = $this->controller->deletePath($this->mockRequest([
            'library_config_key' => 'movies', 'orig_path' => '/media/not-here',
        ]));
        $this->assertSame(400, $response->getStatusCode());
    }

    /**
     * Every refusal here is `['ok' => false, 'error' => …]`, and the Libraries &
     * Connections screen branches on `ok` alone: on true it closes the dialog and swaps
     * the returned markup into the list. A mutation baseline found the flag flippable on
     * all eleven of these. The cases above assert the status code and the message and
     * never the flag. So a refused save would close the dialog over an unchanged list and
     * the operator would believe the connection was stored.
     *
     * Every refusal in the file, driven at once, so a new one added without the flag fails
     * here.
     *
     * @param array<string, mixed> $body
     */
    #[DataProvider('libraryRefusals')]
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
    public static function libraryRefusals(): array
    {
        return [
            'an edit of a library that is gone' => [
                'upsertLibrary',
                ['_prev_id' => 'movies', 'name' => 'Movies'],
                400,
                'The library was not found, because it was deleted. Reload the page.',
            ],
            'a library with no name' => [
                'upsertLibrary',
                ['name' => ''],
                400,
                'Enter a name for the library.',
            ],
            'a path with no path' => [
                'upsertPath',
                ['library_config_key' => 'movies', 'path' => ''],
                400,
                'Path is required.',
            ],
            'a path delete with no library' => [
                'deletePath',
                ['library_config_key' => '', 'orig_path' => '/media/Movies'],
                400,
                'Library and path are required.',
            ],
            'a path delete with no path' => [
                'deletePath',
                ['library_config_key' => 'movies', 'orig_path' => ''],
                400,
                'Library and path are required.',
            ],
        ];
    }

    /**
     * The two "unknown" refusals differ in their status. A library the config does not
     * carry is a 400 on the path dialog and a 404 on the purge. And both must say so
     * with the failure flag.
     */
    public function testAnUnknownLibraryIsRefusedWithItsOwnStatusOnEachDialog(): void
    {
        $this->connectionRegistry->method('getConnections')->willReturn([]);
        $this->libraryRepo->method('listLibrariesWithPaths')
            ->willReturn(Result::successWithArray([['id' => 7, 'config_key' => 'movies']]));

        $onPath = $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'not-a-library',
            'path'               => '/media/Movies',
        ]));
        self::assertSame(400, $onPath->getStatusCode());
        self::assertFalse(self::decodeEnvelope($onPath)['ok'] ?? null);
        self::assertSame('Unknown library.', self::decodeEnvelope($onPath)['error'] ?? null);

        $onPurge = $this->controller->deleteLibrary($this->mockRequest(['_prev_id' => 'not-a-library', 'purge' => '1']));
        self::assertSame(404, $onPurge->getStatusCode());
        self::assertFalse(self::decodeEnvelope($onPurge)['ok'] ?? null);
        self::assertSame('Unknown library.', self::decodeEnvelope($onPurge)['error'] ?? null);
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

    /**
     * A path edit keeps the config-only keys the dialog does not post.
     *
     * The dialog posts no `episode_notations` and no `title_folder_exceptions`, and the
     * database projection holds neither, so a save that rebuilt the entry from the posted
     * fields reset a hand-set `extended` to `strict`.
     */
    public function testAPathSaveKeepsTheConfigOnlyKeysTheDialogDoesNotPost(): void
    {
        $this->libraryRegistry->method('getLibraries')->willReturn([
            new Library('tv', 'TV', '', [new LibraryPath('/media/tv', 'series', 1, null, false, [], 'extended', false, [new TitleFolderException('Kids', 1)], 'dvd')]),
        ]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'tv', 'paths' => [['path' => '/media/tv', 'media_type' => 'series', 'title_depth' => 1]]],
        ]));
        $saved = [];
        $this->syncService->expects($this->once())->method('saveLibraries')
            ->willReturnCallback(static function (array $libraries) use (&$saved): Result {
                $saved = $libraries;

                return Result::success();
            });
        $this->viewRenderer->method('render')->willReturn('<div>paths</div>');

        $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'tv', 'orig_path' => '/media/tv',
            'path'               => '/media/tv', 'media_type' => 'series', 'title_depth' => '1',
            'read_only'          => '1', 'read_nfo' => '1',
        ]));

        $path = self::savedPaths($saved)[0] ?? [];
        $this->assertSame(
            ['extended', [['folder' => 'Kids', 'title_depth' => 1]], true, 'dvd', true],
            [$path['episode_notations'] ?? null, $path['title_folder_exceptions'] ?? null, $path['read_only'] ?? null, $path['episode_order'] ?? null, $path['read_nfo'] ?? null],
        );
    }

    /** The Metadata fields are saved as they are posted, and a request that posts none keeps what is stored. */
    public function testAPathSaveWritesThePostedMetadataChoicesAndSaysWhatItAsked(): void
    {
        $stored = new LibraryPath('/media/tv', 'series', 1, null, false, episodeOrder: 'dvd', metadataSource: 'plex', providerLanguage: 'ja-JP', certificationCountry: 'JP');
        $this->libraryRegistry->method('getLibraries')->willReturn([new Library('tv', 'TV', '', [$stored])]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'tv', 'paths' => [['path' => '/media/tv', 'media_type' => 'series', 'title_depth' => 1]]],
        ]));
        $saved = [];
        $this->syncService->method('saveLibraries')->willReturnCallback(static function (array $libraries) use (&$saved): Result {
            $saved = $libraries;

            return Result::success();
        });
        $this->viewRenderer->method('render')->willReturn('<div>paths</div>');
        $this->pathMetadata->method('stored')->willReturn($stored);
        $this->pathMetadata->method('plan')->willReturn(new \App\Web\Services\LibraryPathMetadataPlan([]));
        $this->pathMetadata->method('saved')->willReturn(new \App\Web\Services\LibraryPathMetadataSaved(['TMDB is asked again in the background.']));
        $body = ['library_config_key' => 'tv', 'orig_path' => '/media/tv', 'path' => '/media/tv', 'media_type' => 'series', 'title_depth' => '1'];
        $choices = static fn(array $saved): array => array_intersect_key(self::savedPaths($saved)[0] ?? [], ['metadata_source' => 1, 'episode_order' => 1, 'provider_language' => 1, 'certification_country' => 1]);

        $response = $this->controller->upsertPath($this->mockRequest($body + ['metadata_source' => 'themoviedb', 'episode_order' => '', 'provider_language' => 'fr-FR', 'certification_country' => '']));
        self::assertEquals(['metadata_source' => 'themoviedb', 'episode_order' => '', 'provider_language' => 'fr-FR', 'certification_country' => ''], $choices($saved));
        self::assertStringContainsString('The path is saved. TMDB is asked again in the background.', implode(' ', $response->getHeaders()));

        $this->controller->upsertPath($this->mockRequest($body + ['read_only' => '1']));
        self::assertEquals(['metadata_source' => 'plex', 'episode_order' => 'dvd', 'provider_language' => 'ja-JP', 'certification_country' => 'JP'], $choices($saved));

        $saved = [];
        $this->controller->upsertPath($this->mockRequest($body + ['metadata_source' => 'plex', 'episode_order' => 'dvd', 'provider_language' => 'ja-JP', 'certification_country' => 'JP']));
        self::assertSame([], $saved, 'The same choices are no change.');
    }

    public function testAPathSaveRefusesAMetadataChoiceNoListOffers(): void
    {
        $this->postedMetadata = Result::invalidArgumentFailure('Choose a value from the list.', \App\Core\Models\LogLevel::Notice);
        $this->syncService->expects($this->never())->method('saveLibraries');

        self::assertSame(400, $this->controller->upsertPath($this->mockRequest(['library_config_key' => 'tv', 'path' => '/media/tv', 'metadata_source' => 'nowhere']))->getStatusCode());
    }

    /**
     * A path that stops reading its NFO files takes their values back, which Rebuild Canonical
     * Metadata does. One that reads them still, or never did, queues nothing.
     */
    #[DataProvider('nfoReadingSaves')]
    public function testAPathThatStopsReadingItsNfoFilesQueuesTheMerge(bool $before, bool $after, bool $queues): void
    {
        $this->libraryRegistry->method('getLibraries')->willReturn([
            new Library('tv', 'TV', '', [new LibraryPath('/media/tv', 'series', 1, null, false, readNfo: $before)]),
        ]);
        $reads = new \ArrayObject([$before]);
        $this->libraryRegistry->method('findLibraryPathForPath')->willReturnCallback(
            static fn(): LibraryPath => new LibraryPath('/media/tv', 'series', 1, null, false, readNfo: $reads[0] === true),
        );
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'tv', 'paths' => [['path' => '/media/tv', 'media_type' => 'series', 'title_depth' => 1]]],
        ]));
        $this->syncService->method('saveLibraries')->willReturnCallback(static function () use ($reads, $after): Result {
            $reads[0] = $after;

            return Result::success();
        });
        $this->viewRenderer->method('render')->willReturn('<div>paths</div>');
        $this->taskHandler->expects($queues ? $this->once() : $this->never())->method('launch')
            ->with(self::callback(static fn(array $request): bool => ($request['task_key'] ?? null) === new TaskRegistry()->keyFor(RebuildTitleMetadataSystemTask::class)))
            ->willReturn(Result::success());

        $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'tv', 'orig_path' => '/media/tv',
            'path'               => '/media/tv', 'media_type' => 'series', 'title_depth' => '1', 'read_only' => '1',
            ...($after ? ['read_nfo' => '1'] : []),
        ]));
    }

    /** @return iterable<string, array{bool, bool, bool}> */
    public static function nfoReadingSaves(): iterable
    {
        yield 'turned off' => [true, false, true];
        yield 'still on' => [true, true, false];
        yield 'turned on' => [false, true, false];
        yield 'still off' => [false, false, false];
    }

    /** A new path carries no unposted key, so the normalizer gives it the defaults. */
    public function testANewPathTakesTheDefaultsForTheUnpostedKeys(): void
    {
        $this->libraryRegistry->method('getLibraries')->willReturn([
            new Library('tv', 'TV', '', [new LibraryPath('/media/tv', 'series', 1, null, false, [], 'extended', false, [new TitleFolderException('Kids', 1)])]),
        ]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'tv', 'paths' => [['path' => '/media/tv', 'media_type' => 'series', 'title_depth' => 1]]],
        ]));
        $saved = [];
        $this->syncService->method('saveLibraries')->willReturnCallback(static function (array $libraries) use (&$saved): Result {
            $saved = $libraries;

            return Result::success();
        });
        $this->viewRenderer->method('render')->willReturn('<div>paths</div>');

        $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'tv', 'path' => '/media/anime', 'media_type' => 'series', 'title_depth' => '1',
        ]));

        $paths = self::savedPaths($saved);
        $this->assertSame('/media/anime', $paths[1]['path'] ?? null);
        $this->assertArrayNotHasKey('episode_notations', $paths[1]);
        $this->assertArrayNotHasKey('title_folder_exceptions', $paths[1]);
        $this->assertSame('extended', $paths[0]['episode_notations'] ?? null, 'the sibling path keeps its own');
    }

    /** Saving one library keeps the config-only keys of every path in every other library. */
    public function testALibrarySaveKeepsTheConfigOnlyKeysOfEveryPath(): void
    {
        $this->libraryRegistry->method('getLibraries')->willReturn([
            new Library('tv', 'TV', '', [new LibraryPath('/media/tv', 'series', 1, null, true, [], 'extended', true, [new TitleFolderException('Kids', 1)], 'dvd', true)]),
            new Library('movies', 'Movies', '', [new LibraryPath('/media/movies', 'movie', 1, null, false)]),
        ]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['id' => 1, 'config_key' => 'tv', 'name' => 'TV', 'paths' => [['path' => '/media/tv', 'media_type' => 'series']]],
            ['id' => 2, 'config_key' => 'movies', 'name' => 'Movies', 'paths' => [['path' => '/media/movies', 'media_type' => 'movie']]],
        ]));
        $saved = [];
        $this->syncService->method('saveLibraries')->willReturnCallback(static function (array $libraries) use (&$saved): Result {
            $saved = $libraries;

            return Result::success();
        });
        $this->viewRenderer->method('render')->willReturn('<div>libraries</div>');

        $this->controller->upsertLibrary($this->mockRequest(['_prev_id' => 'movies', 'id' => 'movies', 'name' => 'Movies', 'description' => 'Edited']));

        self::assertSame([
            'path'                    => '/media/tv',
            'media_type'              => 'series',
            'episode_notations'       => 'extended',
            'inotify_enabled'         => true,
            'read_only'               => true,
            'title_folder_exceptions' => [['folder' => 'Kids', 'title_depth' => 1]],
            'episode_order'           => 'dvd',
            'read_nfo'                => true,
            'metadata_source'         => '',
            'provider_language'       => '',
            'certification_country'   => '',
            'use_original_title'      => null,
        ], self::savedPaths($saved)[0] ?? null);
    }

    /** The dialog posts its exceptions as JSON, and the save writes them onto the path. */
    public function testAPathSaveWritesThePostedExceptions(): void
    {
        $saved = $this->savePathWithStoredExceptions([], [
            'title_folder_exceptions' => '[{"folder":"Kids","title_depth":1},{"folder":"Collections","title_depth":2}]',
        ]);

        self::assertSame(
            [['folder' => 'Kids', 'title_depth' => 1], ['folder' => 'Collections', 'title_depth' => 2]],
            self::savedPaths($saved)[0]['title_folder_exceptions'] ?? null,
        );
    }

    /** An empty list posted by the dialog removes every stored exception. */
    public function testAnEmptyPostedListRemovesTheStoredExceptions(): void
    {
        $saved = $this->savePathWithStoredExceptions([new TitleFolderException('Kids', 1)], ['title_folder_exceptions' => '[]']);

        self::assertSame([], self::savedPaths($saved)[0]['title_folder_exceptions'] ?? null);
    }

    /**
     * A change to the exceptions alone is a change, so the save goes through and the
     * dialog's Scan This Path box applies.
     */
    public function testChangingOnlyTheExceptionsSavesThePath(): void
    {
        $saved = $this->savePathWithStoredExceptions(
            [new TitleFolderException('Kids', 1)],
            ['title_folder_exceptions' => '[{"folder":"Kids","title_depth":2}]'],
        );

        self::assertSame([['folder' => 'Kids', 'title_depth' => 2]], self::savedPaths($saved)[0]['title_folder_exceptions'] ?? null);
    }

    /** The same exceptions in another order, or with a no-op entry added, change nothing. */
    public function testTheSameExceptionsInAnotherOrderSkipTheSave(): void
    {
        $saved = $this->savePathWithStoredExceptions(
            [new TitleFolderException('Kids', 1), new TitleFolderException('Collections', 2)],
            ['title_folder_exceptions' => '[{"folder":"Collections","title_depth":2},{"folder":"Show","title_depth":0},{"folder":"Kids","title_depth":1}]'],
            expectSave: false,
        );

        self::assertSame([], $saved);
    }

    /** An entry equal to the path's own setting is left out of what is saved. */
    public function testAPostedNoOpEntryIsNotSaved(): void
    {
        $saved = $this->savePathWithStoredExceptions([], [
            'title_folder_exceptions' => '[{"folder":"Show","title_depth":0},{"folder":"Kids","title_depth":1}]',
        ]);

        self::assertSame([['folder' => 'Kids', 'title_depth' => 1]], self::savedPaths($saved)[0]['title_folder_exceptions'] ?? null);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedExceptions(): iterable
    {
        yield 'not JSON' => ['Kids'];
        yield 'an object' => ['{"folder":"Kids","title_depth":1}'];
        yield 'a depth as text' => ['[{"folder":"Kids","title_depth":"1"}]'];
        yield 'no folder' => ['[{"title_depth":1}]'];
    }

    #[DataProvider('malformedExceptions')]
    public function testAMalformedExceptionsFieldIsRefused(string $posted): void
    {
        $this->syncService->expects($this->never())->method('saveLibraries');

        $response = $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'tv', 'orig_path' => '/media/tv', 'path' => '/media/tv',
            'media_type' => 'series', 'title_depth' => '1', 'title_folder_exceptions' => $posted,
        ]));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('The title folder exceptions could not be read.', self::decodeEnvelope($response)['error'] ?? null);
    }

    /**
     * The list reads the dialog's working exceptions, unsaved, and draws the Changed view
     * from them alone.
     */
    public function testTheFolderListDrawsThePostedExceptions(): void
    {
        $this->indexedFolders = ['Show'];
        $rendered = $this->renderedFolderList([
            'path' => '/media/tv', 'title_depth' => '2', 'view' => 'changed',
            'title_folder_exceptions' => '[{"folder":"Kids","title_depth":0},{"folder":"Show","title_depth":1}]',
        ]);

        $page = $rendered['folderPage'] ?? null;
        self::assertInstanceOf(TitleFolderListPage::class, $page);
        self::assertSame(['Kids'], array_map(static fn(TitleFolderRow $row): string => $row->folder, $page->rows), 'the no-op entry for Show is dropped');
        self::assertSame([TitleFolderList::VIEW_CHANGED, 2, ''], [$rendered['folderView'] ?? null, $rendered['pathTitleDepth'] ?? null, $rendered['folderError'] ?? null]);
    }

    /** The Changed view adds the suggested folders, read against the posted Title Folders setting. */
    public function testTheFolderListSuggestsAgainstThePostedSetting(): void
    {
        $this->mediaDirectories = ['Kids/Kid One', 'Kids/Kid Two', 'Show/Season 1'];

        $depthOne = $this->renderedFolderList(['path' => '/media/tv', 'title_depth' => '1', 'title_folder_exceptions' => '[]']);
        $depthTwo = $this->renderedFolderList(['path' => '/media/tv', 'title_depth' => '2', 'title_folder_exceptions' => '[]']);

        $suggested = static function (array $rendered): array {
            $page = $rendered['folderPage'] ?? null;
            self::assertInstanceOf(TitleFolderListPage::class, $page);

            return array_map(static fn(TitleFolderRow $row): string => $row->folder . ' ' . $row->suggestedDepth, $page->rows);
        };
        self::assertSame(['Kids 1'], $suggested($depthOne));
        self::assertSame(['Show 0'], $suggested($depthTwo));
    }

    /** The All view adds what the index holds, and an unknown view reads as Changed. */
    public function testTheFolderListAllViewAddsTheIndexedFolders(): void
    {
        $this->indexedFolders = ['Show'];

        $all = $this->renderedFolderList(['path' => '/media/tv', 'view' => 'all', 'title_folder_exceptions' => '[{"folder":"Kids","title_depth":1}]']);
        $unknown = $this->renderedFolderList(['path' => '/media/tv', 'view' => 'bogus', 'title_folder_exceptions' => '[]']);

        $page = $all['folderPage'] ?? null;
        self::assertInstanceOf(TitleFolderListPage::class, $page);
        self::assertSame(['Kids', 'Show'], array_map(static fn(TitleFolderRow $row): string => $row->folder, $page->rows));
        self::assertSame(TitleFolderList::VIEW_CHANGED, $unknown['folderView'] ?? null);
    }

    /** A list the server cannot read, or a path it cannot list, renders the reason. */
    public function testTheFolderListSaysWhyItCouldNotBeRead(): void
    {
        $badList = $this->renderedFolderList(['path' => '/media/tv', 'title_folder_exceptions' => 'Kids']);
        $noPath = $this->renderedFolderList(['path' => '', 'title_folder_exceptions' => '[]']);

        self::assertSame([null, 'The title folder exceptions could not be read.'], [$badList['folderPage'] ?? null, $badList['folderError'] ?? null]);
        self::assertSame([null, 'The title folder list needs a library path.'], [$noPath['folderPage'] ?? null, $noPath['folderError'] ?? null]);
    }

    /**
     * Saves the TV path at depth 1 with the stored exceptions and the posted fields, and
     * returns what reached the save, or an empty list when it was skipped.
     *
     * @param list<TitleFolderException> $stored
     * @param array<string, string> $posted
     * @return array<mixed>
     */
    private function savePathWithStoredExceptions(array $stored, array $posted, bool $expectSave = true): array
    {
        $this->libraryRegistry->method('getLibraries')->willReturn([
            new Library('tv', 'TV', '', [new LibraryPath('/media/tv', 'series', 1, null, false, [], 'strict', false, $stored)]),
        ]);
        $this->libraryRepo->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['config_key' => 'tv', 'paths' => [['path' => '/media/tv', 'media_type' => 'series', 'title_depth' => 1]]],
        ]));
        $saved = [];
        $this->syncService->expects($expectSave ? $this->once() : $this->never())->method('saveLibraries')
            ->willReturnCallback(static function (array $libraries) use (&$saved): Result {
                $saved = $libraries;

                return Result::success();
            });
        $this->viewRenderer->method('render')->willReturn('<div>paths</div>');

        $this->controller->upsertPath($this->mockRequest([
            'library_config_key' => 'tv', 'orig_path' => '/media/tv',
            'path'               => '/media/tv', 'media_type' => 'series', 'title_depth' => '1',
        ] + $posted));

        return $saved;
    }

    /**
     * The data the folder list partial was rendered with.
     *
     * @param array<string, string> $body
     * @return array<string, mixed>
     */
    private function renderedFolderList(array $body): array
    {
        $rendered = [];
        $this->viewRenderer->method('render')->willReturnCallback(
            static function (string $template, array $data) use (&$rendered): string {
                self::assertSame('partials/settings/libraries/title-folder-exceptions-list.php', $template);
                $rendered = $data;

                return '<table></table>';
            },
        );

        $response = $this->controller->titleFolders($this->mockRequest($body));
        self::assertSame(200, $response->getStatusCode());

        /** @var array<string, mixed> $rendered */
        return $rendered;
    }
}
