<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\LibraryDataPurger;
use App\Library\Files\MediaFileRemovalRepository;
use App\Library\Libraries\LibraryAffinityRefresh;
use App\Library\Libraries\LibraryRepository;
use App\Library\OwedRefreshes\OwedRefreshSettler;
use App\Library\Services\FilmExtraItemMover;
use App\Library\Services\FilmPartRenumberer;
use App\Library\Services\UnparsedNameRereader;
use App\Library\Statistics\LibraryStatisticsCache;
use App\MediaServer\Notify\RescanConnections;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\RereadMediaInfoSystemTask;
use App\Tasks\User\Manage\AskConnectionsToRescan;
use App\Web\Controllers\LibraryMaintenanceController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\LibraryScanService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

#[AllowMockObjectsWithoutExpectations]
final class LibraryMaintenanceControllerTest extends TestCase
{
    use \Tests\Support\Logging\AssertsNormalLogs;

    use CreatesTemporaryDirectories;

    private LibraryMaintenanceController $controller;
    private \Tests\Support\Logging\SpyLogger $logger;

    /** @var MockObject&LibraryRepository */
    private LibraryRepository $libraryRepo;
    /** @var MockObject&TaskHandler */
    private TaskHandler $taskHandler;
    /** @var Stub&ResultHandler */
    private ResultHandler $resultHandler;
    /** @var MockObject&LibraryDataPurger */
    private LibraryDataPurger $dataPurger;
    /** @var MockObject&MercurePublisher */
    private MercurePublisher $mercurePublisher;

    private UnparsedNameRereader&MockObject $nameRereader;

    private FilmExtraItemMover&Stub $extraMover;
    private FilmPartRenumberer&Stub $partRenumberer;
    private OwedRefreshSettler&MockObject $owedRefreshSettler;
    private string $pathDirectory;

    protected function setUp(): void
    {
        $this->libraryRepo = $this->createMock(LibraryRepository::class);
        $this->taskHandler = $this->createMock(TaskHandler::class);
        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->dataPurger = $this->createMock(LibraryDataPurger::class);
        $this->mercurePublisher = $this->createMock(MercurePublisher::class);
        $this->mercurePublisher->method('publishEvent')->willReturn(Result::success('published.', LogLevel::Debug)->withCategory('test'));

        $this->nameRereader = $this->createMock(UnparsedNameRereader::class);
        $this->extraMover = self::createStub(FilmExtraItemMover::class);
        $this->extraMover->method('moveUnder')->willReturn(Result::successWithArray(['extras' => 0, 'moved' => 0, 'failed' => 0], ''));
        $this->partRenumberer = self::createStub(FilmPartRenumberer::class);
        $this->partRenumberer->method('renumberUnder')->willReturn(Result::successWithArray(['items' => 0, 'failed' => 0], ''));
        $this->owedRefreshSettler = $this->createMock(OwedRefreshSettler::class);

        $this->logger = new \Tests\Support\Logging\SpyLogger();
        $this->controller = $this->controllerWithMover($this->extraMover);
        $this->pathDirectory = $this->createTemporaryDirectory('maintenance-controller');
        file_put_contents($this->pathDirectory . '/movie.mkv', 'fixture');
    }

    /**
     * The real affinity refresh over the mocked repository with no stamp held, so every launch
     * recomputes through the repository's recomputeMediaFileLibraryAffinity() stub.
     */
    private function affinityRefresh(): LibraryAffinityRefresh
    {
        $this->libraryRepo->method('affinityInputs')->willReturn(Result::successWithArray([]));
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $settings->method('upsertRaw')->willReturn(Result::successWithBool(true));

        return new LibraryAffinityRefresh($this->libraryRepo, $settings, $this->resultHandler);
    }

    /** The controller under test, with $mover moving the film extras and $renumberer their parts. */
    private function controllerWithMover(FilmExtraItemMover $mover, ?FilmPartRenumberer $renumberer = null, ?\App\Core\Files\UnreachableRootGuard $guard = null): LibraryMaintenanceController
    {
        // LibraryScanService is final. Use a real instance with mocked deps.
        $scanService = new LibraryScanService($this->libraryRepo, $this->affinityRefresh(), $this->taskHandler, $this->resultHandler, $this->logger, new TaskRegistry());

        return new LibraryMaintenanceController(
            $scanService,
            $this->taskHandler,
            $this->libraryRepo,
            $this->dataPurger,
            $this->nameRereader,
            $mover,
            $renumberer ?? $this->partRenumberer,
            self::createStub(LibraryStatisticsCache::class),
            $this->mercurePublisher,
            $this->resultHandler,
            $this->logger,
            $this->owedRefreshSettler,
            new TaskRegistry(),
            $guard ?? \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            $this->rescanConnections(),
            new \App\Library\Cleanup\AlbumsWithoutMediaCleaner(
                self::createStub(\App\Library\Identity\MediaIdentityPurgeRepository::class),
                new \App\Library\Extensions\AudioVideoExtensions(self::createStub(\App\Library\Extensions\ExtensionGroups::class)),
                $this->dataPurger,
                $this->resultHandler,
            ),
        );
    }

    /** @var list<LibraryPath> */
    private array $rescanPaths = [];

    private function rescanConnections(): RescanConnections
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(static fn(string $key): ?Connection => match ($key) {
            'sonarr' => new Connection('sonarr', 'Sonarr Main', 'sonarr', true, 'host', 1, false, '', 'key', ''),
            'plex'   => new Connection('plex', 'Plex', 'plex', true, 'host', 1, false, '', 'key', ''),
            default  => null,
        });

        return new RescanConnections(FixedLibraryRegistry::of([new Library('all', 'All', '', $this->rescanPaths)]), $registry);
    }

    /** Covers the test's folder with the connections of one library path. */
    private function coverPathDirectory(): void
    {
        $this->rescanPaths = [new LibraryPath(PathNormalizer::normalize($this->pathDirectory), 'series', 1, 'sonarr', false, ['plex'])];
        $this->controller = $this->controllerWithMover($this->extraMover);
    }

    /** The toast names every connection asked, and the run is over the folder. */
    public function testAskingConnectionsNamesThemAndQueuesTheRun(): void
    {
        $this->coverPathDirectory();
        $path = PathNormalizer::normalize($this->pathDirectory);
        $this->libraryRepo->method('listPathStrings')->willReturn(Result::successWithArray([$path]));
        $this->taskHandler->expects(self::once())->method('launch')->with([
            'task_key' => TaskKeys::of(AskConnectionsToRescan::class), 'target_paths' => [$path], 'trigger_source' => 'manual',
        ])->willReturn(Result::successWithArray(['job_id' => 73]));

        $this->assertResponse($this->controller->askConnectionsToRescan($this->request(['path' => $this->pathDirectory])), 200, [
            'ok' => true, 'message' => 'Asking connections to rescan.',
            'data' => ['deduplicated' => false, 'connections' => ['Sonarr Main', 'Plex']],
        ]);
    }

    public function testAskingAboutEveryLibraryTakesEveryLibraryPath(): void
    {
        $this->coverPathDirectory();
        $this->taskHandler->expects(self::once())->method('launch')
            ->with(self::callback(static fn(array $input): bool => is_array($input['target_paths']) && count($input['target_paths']) === 1))
            ->willReturn(Result::successWithArray(['job_id' => 73, 'deduplicated' => true]));

        $response = $this->controller->askConnectionsToRescan($this->request(['all' => '1']));

        $this->assertResponse($response, 200, [
            'ok' => true, 'message' => 'Ask Connections to Rescan is already queued, so nothing was added.',
            'data' => ['deduplicated' => true, 'connections' => ['Sonarr Main', 'Plex']],
        ]);
    }

    /** @return \Generator<string, array{array<string, mixed>, int, string}> */
    public static function askRefusals(): \Generator
    {
        yield 'no path' => [[], 400, 'path is required'];
        yield 'not covered' => [['path' => 'DIR'], 422, 'No connection covers this folder.'];
        yield 'nothing to cover' => [['all' => '1'], 422, 'No connection covers these folders.'];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('askRefusals')]
    public function testAskingWithNothingToAskIsRefusedAndQueuesNothing(array $body, int $status, string $error): void
    {
        $this->libraryRepo->method('listPathStrings')->willReturn(Result::successWithArray([PathNormalizer::normalize($this->pathDirectory)]));
        $this->taskHandler->expects(self::never())->method('launch');
        if (($body['path'] ?? '') === 'DIR') {
            $body['path'] = $this->pathDirectory;
        }

        $this->assertResponse($this->controller->askConnectionsToRescan($this->request($body)), $status, ['ok' => false, 'error' => $error]);
    }

    public function testAskingReportsALaunchThatDidNotHappen(): void
    {
        $this->coverPathDirectory();
        $this->libraryRepo->method('listPathStrings')->willReturn(Result::successWithArray([PathNormalizer::normalize($this->pathDirectory)]));
        $this->taskHandler->method('launch')->willReturn(Result::noOp('busy'), Result::commandFailure('launch unavailable'));
        $request = $this->request(['paths' => [$this->pathDirectory]]);

        $this->assertResponse($this->controller->askConnectionsToRescan($request), 409, ['ok' => false, 'error' => 'The connections are already being asked.']);
        $this->assertResponse($this->controller->askConnectionsToRescan($request), 400, ['ok' => false, 'error' => 'launch unavailable']);
    }

    /** @param array<string, mixed> $body */
    private function request(array $body = []): Request
    {
        return new Request('POST', '/ui/libraries', [], [], $body);
    }

    /** The request with the route's `{type}` set, as the router hands it to a media server action. */
    private static function naming(Request $request, string $type): Request
    {
        return new Request($request->getMethod(), $request->getPath(), $request->getQueryParams(), [], $request->getBodyParams(), ['type' => $type]);
    }

    /** Dispatches each provider case to its controller action. */
    private function action(string $action, Request $request): Response
    {
        return match ($action) {
            'scanAll' => $this->controller->scanAll($request),
            'scanLibrary' => $this->controller->scanLibrary($request),
            'scanPath' => $this->controller->scanPath($request),
            'refreshMediaInfo' => $this->controller->refreshMediaInfo($request),
            'forceServarr' => $this->controller->forceServarr($request),
            'forcePlex' => $this->controller->forceMediaServer(self::naming($request, 'plex')),
            'forceJellyfin' => $this->controller->forceMediaServer(self::naming($request, 'jellyfin')),
            'forceEmby' => $this->controller->forceMediaServer(self::naming($request, 'emby')),
            'rereadNames' => $this->controller->rereadNames($request),
            'purgeOrphaned' => $this->controller->purgeOrphaned($request),
            'purgeTitlesEmptiedByMoves' => $this->controller->purgeTitlesEmptiedByMoves($request),
            'purgeTitlesEmptiedByMovesPreview' => $this->controller->purgeTitlesEmptiedByMovesPreview(),
            default => self::fail('Unknown controller action: ' . $action),
        };
    }

    /**
     * The response exposes the action outcome to the caller.
     * @param array<string, mixed> $body
     */
    private function assertResponse(Response $response, int $status, array $body): void
    {
        self::assertSame([$status, $body], [$response->getStatusCode(), json_decode($response->getBody(), true)]);

    }

    /** File inputs launch a task for the parent directory and return its queue result. */
    #[DataProvider('pathActions')]
    public function testPathActionReturnsTheQueuedTask(string $action, string $task, string $trigger, ?string $gates): void
    {
        $path = PathNormalizer::normalize($this->pathDirectory);
        $this->libraryRepo->method('listPathStrings')->willReturn(Result::successWithArray([$path]));
        $input = ['task_key' => $task, 'target_paths' => [$path], 'trigger_source' => $trigger];
        if ($gates !== null) {
            $input['scan_gates'] = $gates;
        }
        $this->taskHandler->expects(self::once())->method('launch')->with($input)
            ->willReturn(Result::successWithArray(['job_id' => 73, 'status' => 'queued']));

        $response = $this->action($action, $this->request(['path' => ' ' . $this->pathDirectory . '/movie.mkv ']));

        $this->assertResponse($response, 200, ['ok' => true, 'data' => ['job_id' => 73, 'status' => 'queued']]);
    }

    /** @return array<string, array{string, string, string, ?string}> */
    public static function pathActions(): array
    {
        return [
            'scan' => ['scanPath', TaskKeys::scan('scan-and-update'), 'search-bar', 'scan-and-update'],
        ];
    }

    /** Invalid paths and failed launches return their specific refusal. */
    #[DataProvider('pathRefusals')]
    public function testPathActionRefusesInvalidOrFailedRequests(string $action, string $scenario, int $status, string $error): void
    {
        $path = match ($scenario) {
            'missing' => '',
            'absent' => $this->pathDirectory . '/absent',
            default => $this->pathDirectory,
        };
        $this->libraryRepo->method('listPathStrings')->willReturn($scenario === 'repository'
            ? Result::databaseFailure('paths unavailable')
            : Result::successWithArray($scenario === 'outside' ? [$this->pathDirectory . '/other'] : [$this->pathDirectory]));
        $this->taskHandler->method('launch')->willReturn($scenario === 'running'
            ? Result::noOp('busy') : Result::commandFailure('launch unavailable'));

        $response = $this->action($action, $this->request(['path' => $path]));

        $this->assertResponse($response, $status, ['ok' => false, 'error' => $error]);
    }

    /** A path on a share that gives no answer ends the request at once, and no task starts. */
    public function testAPathOnASilentShareIsRefusedWithoutWaiting(): void
    {
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $this->controller = $this->controllerWithMover($this->extraMover, null, \Tests\Support\Files\ProbeGuardFactory::silentShare('//nas/media', $disk));
        $this->libraryRepo->method('listPathStrings')->willReturn(Result::successWithArray(['//nas/media']));
        $this->taskHandler->expects(self::never())->method('launch');

        $response = $this->action('scanPath', $this->request(['path' => '//nas/media/Film (2001)/film.mkv']));

        $this->assertResponse($response, 503, ['ok' => false, 'error' => 'The drive that holds this path is not answering.']);
        self::assertSame(['//nas/media'], $disk->asked, 'The share is asked from a child, never in this process.');
    }

    /** @return \Generator<string, array{string, string, int, string}> */
    public static function pathRefusals(): \Generator
    {
        foreach (self::pathActions() as $label => [$action]) {
            yield $label . ' missing' => [$action, 'missing', 400, 'path is required'];
            yield $label . ' absent' => [$action, 'absent', 400, 'Path does not exist on disk.'];
            yield $label . ' outside' => [$action, 'outside', 403, 'Path is outside any configured library.'];
            yield $label . ' repository' => [$action, 'repository', 403, 'Path is outside any configured library.'];
            yield $label . ' failure' => [$action, 'failure', 400, 'launch unavailable'];
        }
    }

    /** Library actions distinguish queued work, duplicates, active work, and failed launches. */
    #[DataProvider('libraryLaunches')]
    public function testLibraryActionReportsLaunchOutcomes(string $action, string $outcome, string $message): void
    {
        $this->libraryRepo->method('listActivePaths')->willReturn(Result::successWithArray(['/media/movies']));
        $this->taskHandler->method('launch')->willReturn(match ($outcome) {
            'failure' => Result::commandFailure('launch unavailable'),
            'running' => Result::noOp('busy'),
            default => Result::successWithArray(['job_id' => 73, 'deduplicated' => $outcome === 'duplicate']),
        });
        $response = $this->action($action, $this->request(['library_id' => 1]));

        $body = match ($outcome) {
            'failure', 'running' => ['ok' => false, 'error' => $message],
            default => ['ok' => true, 'message' => $message, 'data' => $action === 'refreshMediaInfo'
                ? ['job_id' => 73] : ['job_id' => 73, 'deduplicated' => $outcome === 'duplicate']],
        };
        $this->assertResponse($response, match ($outcome) {
            'failure' => 500, 'running' => 409, default => 200,
        }, $body);
        if ($outcome === 'running') {
            $this->assertNormalLog($this->logger, $action === 'refreshMediaInfo' ? 'Re-read MediaInfo is already running.' : $message);
        }
    }

    /** @return \Generator<string, array{string, string, string}> */
    public static function libraryLaunches(): \Generator
    {
        foreach (['refreshMediaInfo', 'forceServarr', 'forcePlex', 'forceJellyfin', 'forceEmby'] as $action) {
            $label = substr($action, 5);
            yield $action . ' failure' => [$action, 'failure', 'launch unavailable'];
            yield $action . ' running' => [$action, 'running', match ($action) {
                'refreshMediaInfo' => 'Re-read MediaInfo is already running.',
                'forceServarr' => 'Get Latest from Media Managers is already running.',
                default => 'Get Latest from ' . $label . ' is already running.',
            }];
            yield $action . ' queued' => [$action, 'queued', match ($action) {
                'refreshMediaInfo' => 'Re-read MediaInfo is queued.',
                'forceServarr' => 'Get Latest from Media Managers is queued.',
                default => 'Get Latest from ' . $label . ' is queued.',
            }];
            if ($action !== 'refreshMediaInfo') {
                yield $action . ' duplicate' => [$action, 'duplicate', $action === 'forceServarr'
                    ? 'Get Latest from Media Managers is already queued, so nothing was added.'
                    : 'Get Latest from ' . $label . ' is already queued, so nothing was added.'];
            }
        }
    }

    /** A failed scope lookup prevents the action from widening its target. */
    #[DataProvider('scopeRefusals')]
    public function testLibraryActionRefusesUnresolvedScopes(string $action, string $scenario, int $status, string $error): void
    {
        $this->libraryRepo->method('getPathById')->willReturn($scenario === 'path failure'
            ? Result::databaseFailure('path unavailable') : Result::successWithArray([]));
        $this->libraryRepo->method('listActivePaths')->willReturn($scenario === 'paths failure'
            ? Result::databaseFailure('paths unavailable') : Result::successWithArray(['', ' ']));
        $body = str_starts_with($scenario, 'path ') ? ['path_id' => 10] : ['library_id' => 1];

        $response = $this->action($action, $this->request($body));

        $this->assertResponse($response, $status, ['ok' => false, 'error' => $error]);
    }

    /** @return \Generator<string, array{string, string, int, string}> */
    public static function scopeRefusals(): \Generator
    {
        foreach (['scanLibrary', 'refreshMediaInfo', 'forceServarr', 'forcePlex', 'forceJellyfin', 'forceEmby', 'rereadNames'] as $action) {
            yield $action . ' path failure' => [$action, 'path failure', 400, ReaderMessage::DATABASE_ERROR];
            yield $action . ' path missing' => [$action, 'path missing', 404, 'Path not found.'];
            if ($action === 'scanLibrary') {
                continue;
            }
            yield $action . ' empty' => [$action, 'empty', 400, 'No active library paths found.'];
            yield $action . ' paths failure' => [$action, 'paths failure', 400, 'No active library paths found.'];
        }
    }

    /** Folder scans distinguish queued work from duplicates and failures. */
    #[DataProvider('folderOutcomes')]
    public function testScanFoldersReportsTheOutcome(string $outcome): void
    {
        $this->taskHandler->expects(self::once())->method('launch')->with([
            'task_key' => TaskKeys::scan('scan-and-update'), 'target_paths' => ['/media/movies'],
            'trigger_source' => 'manual', 'scan_gates' => 'scan-and-update',
        ])->willReturn(match ($outcome) {
            'failure' => Result::commandFailure('launch unavailable'),
            'running' => Result::noOp('busy'),
            default => Result::successWithArray(['job_id' => 73, 'deduplicated' => $outcome === 'duplicate']),
        });
        $response = $this->controller->scanFolders($this->request(['paths' => ' /media/movies ']));

        $body = match ($outcome) {
            'failure' => ['ok' => false, 'error' => 'launch unavailable'],
            'running' => ['ok' => false, 'error' => 'Scan already running for these paths.',
                'data' => ['queued' => [], 'scanned_paths' => ['/media/movies']]],
            default => ['ok' => true, 'message' => $outcome === 'duplicate'
                ? 'This scan is already queued, so nothing was added.' : 'Queued scan for 1 folder(s).',
                'data' => ['queued' => [['paths' => ['/media/movies'], 'job_id' => 73]],
                    'queued_count' => $outcome === 'duplicate' ? 0 : 1, 'scanned_paths_count' => 1,
                    'task_key' => TaskKeys::scan('scan-and-update'),
                    'deduplicated' => $outcome === 'duplicate']],
        };
        $this->assertResponse($response, match ($outcome) {
            'failure' => 500, 'running' => 409, default => 200,
        }, $body);
        if ($outcome === 'running') {
            $this->assertNormalLog($this->logger, 'A scan is already running for these paths.');
        }
    }

    /** @return array<string, array{string}> */
    public static function folderOutcomes(): array
    {
        return ['queued' => ['queued'], 'duplicate' => ['duplicate'], 'failure' => ['failure'], 'running' => ['running']];
    }

    /** Folder scans refuse a payload without a path string or a path list. */
    public function testScanFoldersRejectsAnInvalidPayload(): void
    {
        $response = $this->controller->scanFolders($this->request(['paths' => 73]));

        $this->assertResponse($response, 400, ['ok' => false, 'error' => 'No folder paths provided.']);
    }

    /** Purge actions return the service counts and the reason for a failure. */
    #[DataProvider('purgeOutcomes')]
    public function testPurgeActionReportsTheServiceOutcome(string $action, string $service, string $outcome, string $message): void
    {
        $this->dataPurger->method($service)->willReturn($outcome === 'failure'
            ? Result::databaseFailure('purge unavailable') : Result::successWithArray(['removed' => 4], $outcome === 'message' ? 'Removed four titles.' : ''));
        $response = $this->action($action, $this->request());

        $this->assertResponse($response, $outcome === 'failure' ? 500 : 200, $outcome === 'failure'
            ? ['ok' => false, 'error' => ReaderMessage::DATABASE_ERROR]
            : (str_ends_with($action, 'Preview') ? ['ok' => true, 'data' => ['removed' => 4]]
                : ['ok' => true, 'message' => $message, 'data' => ['removed' => 4]]));
    }

    /** @return \Generator<string, array{string, string, string, string}> */
    public static function purgeOutcomes(): \Generator
    {
        foreach (['purgeTitlesEmptiedByMoves' => 'purgeTitlesEmptiedByMoves',
            'purgeTitlesEmptiedByMovesPreview' => 'previewTitlesEmptiedByMoves', 'purgeOrphaned' => 'purgeOrphanedFiles'] as $action => $service) {
            yield $action . ' failure' => [$action, $service, 'failure', ''];
            yield $action . ' success' => [$action, $service, 'success', $action === 'purgeOrphaned' ? 'Purge complete.' : 'The empty titles were removed.'];
            if (!str_ends_with($action, 'Preview')) {
                yield $action . ' message' => [$action, $service, 'message', 'Removed four titles.'];
            }
        }
    }

    /** A missing scope or path row prevents a purge. */
    #[DataProvider('purgeScopeRefusals')]
    public function testPurgeDataRefusesAnInvalidScope(string $scenario, int $status, string $error): void
    {
        $this->libraryRepo->method('getPathById')->willReturn($scenario === 'failure'
            ? Result::databaseFailure('path unavailable') : Result::successWithArray([]));
        $response = $this->controller->purgeData($this->request($scenario === 'missing' ? [] : ['path_id' => 10]));

        $this->assertResponse($response, $status, ['ok' => false, 'error' => $error]);
    }

    /** @return array<string, array{string, int, string}> */
    public static function purgeScopeRefusals(): array
    {
        return ['missing' => ['missing', 400, 'library_id or path_id is required.'],
            'deleted' => ['deleted', 404, 'Path not found.'], 'failure' => ['failure', 400, ReaderMessage::DATABASE_ERROR]];
    }

    /** A path purge returns the removed file count. */
    public function testPurgeDataReturnsThePathPurgeCounts(): void
    {
        $this->stubPathRow();
        $this->dataPurger->method('purgeByPath')->willReturn(Result::successWithArray(['media_files' => 4]));
        $response = $this->controller->purgeData($this->request(['path_id' => 10, 'library_id' => 99]));

        $this->assertResponse($response, 200, ['ok' => true, 'message' => 'Purge complete.', 'data' => ['media_files' => 4]]);
    }

    /** Scan actions preserve the failure response from the scan service. */
    #[DataProvider('scanActions')]
    public function testScanActionReturnsTheServiceFailure(string $action): void
    {
        $this->libraryRepo->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::databaseFailure('affinity unavailable'));
        $response = $this->action($action, $this->request(['library_id' => 1]));

        $this->assertResponse($response, 500, ['ok' => false, 'error' => ReaderMessage::DATABASE_ERROR]);
    }

    /** @return array<string, array{string}> */
    public static function scanActions(): array
    {
        return ['all' => ['scanAll'], 'library' => ['scanLibrary']];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function mockRequest(array $body = []): Request
    {
        $request = self::createStub(Request::class);
        $request->method('getBodyParams')->willReturn($body);
        return $request;
    }

    // scans

    public function testScanFoldersRejectsEmptyPaths(): void
    {
        $response = $this->controller->scanFolders($this->mockRequest(['paths' => []]));
        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('No folder paths provided', $response->getBody());
    }

    public function testScanFoldersQueuesScanForPaths(): void
    {
        $this->taskHandler->expects($this->once())->method('launch')
            ->willReturn(Result::successWithArray(['job_id' => 42]));

        $response = $this->controller->scanFolders($this->mockRequest([
            'paths'      => ['/media/movies'],
            'scan_gates' => 'scan-and-update',
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Queued scan', $response->getBody());
    }

    // path-scoped maintenance actions

    // The per-path action menu on /settings/libraries posts `path_id` to these
    // same library-level endpoints. Every one of them must narrow to that one
    // configured path: before this was wired up they ignored `path_id` outright
    // and quietly ran the whole library, which is the failure these assert on.
    // hence checking `target_paths` itself, not just a 200.

    /** The paths a library-wide run would produce, so a leak is visible. */
    private const array LIBRARY_PATHS = ['/media/movies', '/media/movies/anime'];

    /**
     * Capture the payload handed to TaskHandler::launch().
     *
     * @param array<string, mixed>|null $captured
     */
    private function captureLaunch(?array &$captured): void
    {
        $this->taskHandler->expects($this->once())->method('launch')
            ->willReturnCallback(function (array $input) use (&$captured): Result {
                $captured = $input;
                return Result::successWithArray(['job_id' => 7]);
            });
    }

    /** Make path_id=10 resolve to the second library path. */
    private function stubPathRow(): void
    {
        $this->libraryRepo->expects($this->atLeastOnce())->method('getPathById')->with(10)
            ->willReturn(Result::successWithArray(['id' => 10, 'library_id' => 1, 'path' => '/media/movies/anime']));
    }

    public function testScanLibraryScopesToTheSinglePathWhenPathIdGiven(): void
    {
        $this->stubPathRow();
        $this->libraryRepo->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success('ok.')->withCategory('test'));
        // A path-scoped scan must never fall back to enumerating the library.
        $this->libraryRepo->expects($this->never())->method('listActivePaths');

        /** @var array<string, mixed>|null $captured */
        $captured = null;
        $this->captureLaunch($captured);

        $response = $this->controller->scanLibrary($this->mockRequest([
            'path_id' => '10', 'scan_gates' => 'scan',
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotNull($captured);
        $this->assertSame(['/media/movies/anime'], $captured['target_paths']);
    }

    public function testScanLibraryWithoutPathIdStillScansEveryLibraryPath(): void
    {
        $this->libraryRepo->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success('ok.')->withCategory('test'));
        $this->libraryRepo->expects($this->atLeastOnce())->method('listActivePaths')->with([1])
            ->willReturn(Result::successWithArray(self::LIBRARY_PATHS));

        /** @var array<string, mixed>|null $captured */
        $captured = null;
        $this->captureLaunch($captured);

        $response = $this->controller->scanLibrary($this->mockRequest(['library_id' => '1']));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotNull($captured);
        $this->assertSame(self::LIBRARY_PATHS, $captured['target_paths']);
    }

    /** Several libraries go into one task, as the owed refreshes callout's Run sends them. */
    public function testScanLibraryScansSeveralLibrariesInOneTask(): void
    {
        $this->libraryRepo->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success('ok.')->withCategory('test'));
        $this->libraryRepo->expects($this->once())->method('listActivePaths')->with([3, 5])
            ->willReturn(Result::successWithArray(self::LIBRARY_PATHS));

        /** @var array<string, mixed>|null $captured */
        $captured = null;
        $this->captureLaunch($captured);

        $response = $this->controller->scanLibrary($this->mockRequest([
            'library_ids' => '3,5,3, ,0', 'scan_gates' => 'force-populate-servarr',
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotNull($captured);
        $this->assertSame(self::LIBRARY_PATHS, $captured['target_paths']);
        $this->assertSame('force-populate-servarr', $captured['scan_gates']);
        $this->assertSame('manual', $captured['trigger_source']);
    }

    public function testScanLibraryRejectsARequestCarryingNeitherId(): void
    {
        $this->taskHandler->expects($this->never())->method('launch');

        $response = $this->controller->scanLibrary($this->mockRequest([]));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('Library ID is required', $response->getBody());
    }

    public function testScanLibraryRoutesTheDeepPresetToItsDedicatedTaskKey(): void
    {
        $this->libraryRepo->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success('ok.')->withCategory('test'));
        $this->libraryRepo->expects($this->atLeastOnce())->method('listActivePaths')->with([1])
            ->willReturn(Result::successWithArray(self::LIBRARY_PATHS));

        /** @var array<string, mixed>|null $captured */
        $captured = null;
        $this->captureLaunch($captured);

        $response = $this->controller->scanLibrary($this->mockRequest([
            'library_id' => '1', 'scan_gates' => 'deep-scan-and-update',
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotNull($captured);
        $this->assertSame(TaskKeys::scan('deep-scan-and-update'), $captured['task_key']);
        $this->assertSame('deep-scan-and-update', $captured['scan_gates']);
    }

    public function testRefreshMediaInfoScopesToTheSinglePathWhenPathIdGiven(): void
    {
        $this->stubPathRow();
        $this->libraryRepo->expects($this->never())->method('listActivePaths');

        /** @var array<string, mixed>|null $captured */
        $captured = null;
        $this->captureLaunch($captured);

        $response = $this->controller->refreshMediaInfo($this->mockRequest(['path_id' => '10']));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotNull($captured);
        $this->assertSame(TaskKeys::of(RereadMediaInfoSystemTask::class), $captured['task_key']);
        $this->assertSame(['/media/movies/anime'], $captured['target_paths']);
    }

    public function testForceServarrScopesToTheSinglePathWhenPathIdGiven(): void
    {
        $this->stubPathRow();
        $this->libraryRepo->expects($this->never())->method('listActivePaths');

        /** @var array<string, mixed>|null $captured */
        $captured = null;
        $this->captureLaunch($captured);

        $response = $this->controller->forceServarr($this->mockRequest(['path_id' => '10']));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotNull($captured);
        $this->assertSame(TaskKeys::scan('force-populate-servarr'), $captured['task_key']);
        $this->assertSame(['/media/movies/anime'], $captured['target_paths']);
    }

    public function testForcePlexScopesToTheSinglePathWhenPathIdGiven(): void
    {
        $this->stubPathRow();
        $this->libraryRepo->expects($this->never())->method('listActivePaths');

        /** @var array<string, mixed>|null $captured */
        $captured = null;
        $this->captureLaunch($captured);

        $response = $this->controller->forceMediaServer(self::naming($this->mockRequest(['path_id' => '10']), 'plex'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotNull($captured);
        $this->assertSame(TaskKeys::scan('force-populate-plex'), $captured['task_key']);
        $this->assertSame('force-populate-plex', $captured['scan_gates']);
        $this->assertSame(['/media/movies/anime'], $captured['target_paths']);
    }

    public function testForceJellyfinScopesToTheSinglePathAndOnlyUsesTheJellyfinGate(): void
    {
        $this->stubPathRow();
        $this->libraryRepo->expects($this->never())->method('listActivePaths');

        /** @var array<string, mixed>|null $captured */
        $captured = null;
        $this->captureLaunch($captured);

        $response = $this->controller->forceMediaServer(self::naming($this->mockRequest(['path_id' => '10']), 'jellyfin'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotNull($captured);
        $this->assertSame(TaskKeys::scan('force-populate-jellyfin'), $captured['task_key']);
        $this->assertSame('force-populate-jellyfin', $captured['scan_gates']);
        $this->assertSame(['/media/movies/anime'], $captured['target_paths']);
    }

    public function testForceEmbyScopesToTheSinglePathAndOnlyUsesTheEmbyGate(): void
    {
        $this->stubPathRow();
        $this->libraryRepo->expects($this->never())->method('listActivePaths');

        /** @var array<string, mixed>|null $captured */
        $captured = null;
        $this->captureLaunch($captured);

        $response = $this->controller->forceMediaServer(self::naming($this->mockRequest(['path_id' => '10']), 'emby'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotNull($captured);
        $this->assertSame(TaskKeys::scan('force-populate-emby'), $captured['task_key']);
        $this->assertSame('force-populate-emby', $captured['scan_gates']);
        $this->assertSame(['/media/movies/anime'], $captured['target_paths']);
    }

    /** @return iterable<string, array{string}> */
    public static function typesThatAreNoMediaServer(): iterable
    {
        yield 'a media manager' => ['sonarr'];
        yield 'an unknown type' => ['nope'];
        yield 'no type' => [''];
    }

    /** A type that is no media server answers the 404 of an unknown route and launches nothing. */
    #[DataProvider('typesThatAreNoMediaServer')]
    public function testAMediaServerActionNamingNoMediaServerIs404AndLaunchesNothing(string $type): void
    {
        $this->taskHandler->expects($this->never())->method('launch');

        $this->assertResponse(
            $this->controller->forceMediaServer(self::naming($this->request(['library_id' => '1']), $type)),
            404,
            ['ok' => false, 'error' => 'Route not found'],
        );
    }

    public function testPathScopedActionIs404WhenTheRowIsGoneRatherThanWideningToTheLibrary(): void
    {
        // getPathById() answers [] for a deleted path or a deleted library.
        $this->libraryRepo->expects($this->atLeastOnce())->method('getPathById')->with(10)->willReturn(Result::successWithArray([]));
        $this->libraryRepo->expects($this->never())->method('listActivePaths');
        $this->taskHandler->expects($this->never())->method('launch');

        $response = $this->controller->forceServarr($this->mockRequest(['path_id' => '10', 'library_id' => '1']));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringContainsString('Path not found', $response->getBody());
    }

    public function testPathIdWinsOverLibraryIdWhenBothAreSent(): void
    {
        // The per-path menu sends both; the narrower scope must win.
        $this->stubPathRow();
        $this->libraryRepo->expects($this->never())->method('listActivePaths');

        /** @var array<string, mixed>|null $captured */
        $captured = null;
        $this->captureLaunch($captured);

        $response = $this->controller->refreshMediaInfo($this->mockRequest([
            'path_id' => '10', 'library_id' => '1',
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotNull($captured);
        $this->assertSame(['/media/movies/anime'], $captured['target_paths']);
    }

    // rereadNames

    /**
     * A path-scoped re-read reaches that one configured path.
     *
     * It shares resolveActionScope() with the scans above, so the failure it guards against is
     * the same one: a menu action that ignores `path_id` and re-reads the whole library.
     */
    public function testRereadNamesScopesToTheSinglePathWhenPathIdGiven(): void
    {
        $this->stubPathRow();
        $this->libraryRepo->expects($this->never())->method('listActivePaths');
        $this->nameRereader->expects($this->once())->method('rereadUnder')
            ->with(['/media/movies/anime'])
            ->willReturn(Result::successWithArray(
                ['examined' => 14, 'linked' => 8, 'unchanged' => 6],
                'Read 14 unparsed names again and linked 8 to an episode.',
            ));

        $response = $this->controller->rereadNames($this->mockRequest([
            'path_id' => '10', 'library_id' => '1',
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('linked 8 to an episode', $response->getBody());
        $this->assertStringContainsString('"linked":8', $response->getBody());
    }

    /** With no path_id it covers every active path of the library, and settles what it covered. */
    public function testRereadNamesWithoutPathIdCoversEveryLibraryPath(): void
    {
        $this->owedRefreshSettler->expects($this->once())->method('settleRereadNames')->with(self::LIBRARY_PATHS);
        $this->libraryRepo->expects($this->atLeastOnce())->method('listActivePaths')->with([1])
            ->willReturn(Result::successWithArray(self::LIBRARY_PATHS));
        $this->nameRereader->expects($this->once())->method('rereadUnder')
            ->with(self::LIBRARY_PATHS)
            ->willReturn(Result::successWithArray(
                ['examined' => 0, 'linked' => 0, 'unchanged' => 0],
                'Every file under this path had already been read.',
            ));

        $response = $this->controller->rereadNames($this->mockRequest(['library_id' => '1']));

        $this->assertSame(200, $response->getStatusCode());
    }

    /** The film extras the re-read moved are told after the names it linked. */
    public function testRereadNamesTellsTheFilmExtrasItMoved(): void
    {
        $this->stubPathRow();
        $this->nameRereader->method('rereadUnder')->willReturn(Result::successWithArray(
            ['examined' => 0, 'linked' => 0, 'unchanged' => 0],
            'Every file under this path had already been read.',
        ));
        $mover = self::createStub(FilmExtraItemMover::class);
        $mover->method('moveUnder')->willReturn(Result::successWithArray(
            ['extras' => 2, 'moved' => 3, 'failed' => 0],
            'Gave 2 film extras items of their own, moving 3 files.',
        ));

        $response = $this->controllerWithMover($mover)->rereadNames($this->mockRequest(['path_id' => '10']));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('already been read. Gave 2 film extras', $response->getBody());
        $this->assertStringContainsString('"moved":3', $response->getBody());
    }

    /** A failed move of the film extras is a 500 and settles nothing. */
    public function testRereadNamesReportsAFailedExtraMove(): void
    {
        $this->stubPathRow();
        $this->nameRereader->method('rereadUnder')->willReturn(Result::successWithArray(
            ['examined' => 0, 'linked' => 0, 'unchanged' => 0],
            'Every file under this path had already been read.',
        ));
        $mover = self::createStub(FilmExtraItemMover::class);
        $mover->method('moveUnder')->willReturn(Result::databaseFailure('media_items is locked'));
        $this->owedRefreshSettler->expects($this->never())->method('settleRereadNames');

        $response = $this->controllerWithMover($mover)->rereadNames($this->mockRequest(['path_id' => '10']));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringContainsString(ReaderMessage::DATABASE_ERROR, $response->getBody());
    }

    /** The film parts the re-read renumbered are told after the extras it moved. */
    public function testRereadNamesTellsTheFilmPartsItRenumbered(): void
    {
        $this->stubPathRow();
        $this->nameRereader->method('rereadUnder')->willReturn(Result::successWithArray(
            ['examined' => 0, 'linked' => 0, 'unchanged' => 0],
            'Every file under this path had already been read.',
        ));
        $renumberer = self::createStub(FilmPartRenumberer::class);
        $renumberer->method('renumberUnder')->willReturn(Result::successWithArray(['items' => 35, 'failed' => 0], 'Renumbered the parts of 35 film items.'));

        $response = $this->controllerWithMover($this->extraMover, $renumberer)->rereadNames($this->mockRequest(['path_id' => '10']));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('already been read. Renumbered the parts of 35 film items.', $response->getBody());
        $this->assertStringContainsString('"items":35', $response->getBody());
    }

    /** A film the extras or the parts could not finish leaves Re-read Names owed, and says so. */
    public function testRereadNamesLeavesTheRefreshOwedWhenAFilmFails(): void
    {
        $this->stubPathRow();
        $this->nameRereader->method('rereadUnder')->willReturn(Result::successWithArray(
            ['examined' => 0, 'linked' => 0, 'unchanged' => 0],
            'Every file under this path had already been read.',
        ));
        $mover = self::createStub(FilmExtraItemMover::class);
        $mover->method('moveUnder')->willReturn(Result::successWithArray(['extras' => 1, 'moved' => 1, 'failed' => 1], 'Gave 1 film extra an item of its own, moving 1 file.'));
        $renumberer = self::createStub(FilmPartRenumberer::class);
        $renumberer->method('renumberUnder')->willReturn(Result::successWithArray(['items' => 0, 'failed' => 1], ''));
        $this->owedRefreshSettler->expects($this->never())->method('settleRereadNames');

        $response = $this->controllerWithMover($mover, $renumberer)->rereadNames($this->mockRequest(['path_id' => '10']));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('moving 1 file. Could not finish 2 films, so Re-read Names is still owed.', $response->getBody());
    }

    /** A failed part renumbering is a 500 and settles nothing. */
    public function testRereadNamesReportsAFailedPartRenumbering(): void
    {
        $this->stubPathRow();
        $this->nameRereader->method('rereadUnder')->willReturn(Result::successWithArray(
            ['examined' => 0, 'linked' => 0, 'unchanged' => 0],
            'Every file under this path had already been read.',
        ));
        $renumberer = self::createStub(FilmPartRenumberer::class);
        $renumberer->method('renumberUnder')->willReturn(Result::databaseFailure('media_items is busy'));
        $this->owedRefreshSettler->expects($this->never())->method('settleRereadNames');

        $response = $this->controllerWithMover($this->extraMover, $renumberer)->rereadNames($this->mockRequest(['path_id' => '10']));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringContainsString(ReaderMessage::DATABASE_ERROR, $response->getBody());
    }

    /** A failed re-read is a 500 that says so rather than a silent success. */
    public function testRereadNamesReportsAFailure(): void
    {
        $this->stubPathRow();
        $this->nameRereader->method('rereadUnder')
            ->willReturn(Result::databaseFailure('media_files is locked'));

        $this->owedRefreshSettler->expects($this->never())->method('settleRereadNames');

        $response = $this->controller->rereadNames($this->mockRequest(['path_id' => '10']));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringContainsString(ReaderMessage::DATABASE_ERROR, $response->getBody());
    }

    // purgeData

    // The "Purge Scanned Data" confirm modal submits a client-generated request_id
    // and then waits for a Mercure event correlated by that id, not the raw
    // fetch response, before closing. These tests assert the controller side of
    // that contract: a completed/failed TaskProgressEvent carrying the same
    // request_id is published to MercureTopics::tasks() on every purge outcome.

    public function testPurgeDataByLibraryPublishesCompletedMercureEvent(): void
    {
        $this->dataPurger->expects($this->atLeastOnce())->method('purgeByLibrary')->with(1)
            ->willReturn(Result::successWithArray(['media_files' => 3]));

        /** @var array<string, mixed>|null $published */
        $published = null;
        $this->mercurePublisher->expects($this->once())->method('publishEvent')
            ->with(MercureTopics::tasks(), $this->callback(function (MercureEvent $event) use (&$published) {
                $published = $event->toArray();
                return true;
            }))
            ->willReturn(Result::success('published.', LogLevel::Debug)->withCategory('test'));

        $response = $this->controller->purgeData($this->mockRequest([
            'library_id' => '1', 'request_id' => 'req-abc',
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotNull($published);
        $this->assertSame('completed', $published['status']);
        $this->assertSame('req-abc', $published['request_id']);
    }

    public function testPurgeDataByPathPublishesFailedMercureEventOnFailure(): void
    {
        $this->libraryRepo->expects($this->atLeastOnce())->method('getPathById')->with(10)
            ->willReturn(Result::successWithArray(['id' => 10, 'library_id' => 1, 'path' => '/media/movies']));
        $this->dataPurger->expects($this->atLeastOnce())->method('purgeByPath')->with('/media/movies')
            ->willReturn(Result::databaseFailure('boom'));

        /** @var array<string, mixed>|null $published */
        $published = null;
        $this->mercurePublisher->expects($this->once())->method('publishEvent')
            ->with(MercureTopics::tasks(), $this->callback(function (MercureEvent $event) use (&$published) {
                $published = $event->toArray();
                return true;
            }))
            ->willReturn(Result::success('published.', LogLevel::Debug)->withCategory('test'));

        $response = $this->controller->purgeData($this->mockRequest([
            'path_id' => '10', 'request_id' => 'req-xyz',
        ]));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertNotNull($published);
        $this->assertSame('failed', $published['status']);
        $this->assertSame('req-xyz', $published['request_id']);
    }

    // purgeOrphaned and its preview

    /**
     * A refusal is a success with a sentence, not a failure, and both the response and
     * the Mercure outcome carry it. Reporting the generic "Purge complete." there would
     * tell the user their library had nothing to clean up on the one occasion it was
     * about to be offered for deletion.
     */
    public function testPurgeOrphanedReportsWhyNothingWasPurged(): void
    {
        $this->dataPurger->expects($this->once())->method('purgeOrphanedFiles')
            ->willReturn(Result::successWithArray(['files_deleted' => 0], MediaFileRemovalRepository::NO_ORPHAN_SCOPE));

        /** @var array<string, mixed>|null $published */
        $published = null;
        $this->mercurePublisher->expects($this->once())->method('publishEvent')
            ->with(MercureTopics::tasks(), $this->callback(function (MercureEvent $event) use (&$published) {
                $published = $event->toArray();
                return true;
            }))
            ->willReturn(Result::success('published.', LogLevel::Debug)->withCategory('test'));

        $response = $this->controller->purgeOrphaned($this->mockRequest(['request_id' => 'req-scope']));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('No library paths are configured', $response->getBody());
        $this->assertNotNull($published);
        $this->assertSame(MediaFileRemovalRepository::NO_ORPHAN_SCOPE, $published['message']);
    }

    public function testPurgeOrphanedReportsTheOrdinaryOutcomeWhenThereIsNothingToExplain(): void
    {
        $this->dataPurger->expects($this->once())->method('purgeOrphanedFiles')
            ->willReturn(Result::successWithArray(['files_deleted' => 4]));

        $response = $this->controller->purgeOrphaned($this->mockRequest([]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Purge complete.', $response->getBody());
    }

    public function testThePreviewHandsTheDialogTheNumbersItStates(): void
    {
        $this->dataPurger->expects($this->once())->method('previewOrphanedFiles')
            ->willReturn(Result::successWithArray([
                'orphaned' => 1039, 'live_total' => 684970, 'percent' => 0.15,
                'threshold_percent' => 50, 'mass' => false, 'refusal' => '',
            ]));

        $response = $this->controller->purgeOrphanedPreview();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('"orphaned":1039', $response->getBody());
        $this->assertStringContainsString('"mass":false', $response->getBody());
    }

    public function testAPreviewThatCouldNotBeTakenIsAnError(): void
    {
        $this->dataPurger->expects($this->once())->method('previewOrphanedFiles')
            ->willReturn(Result::databaseFailure('boom'));

        $response = $this->controller->purgeOrphanedPreview();

        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringContainsString(ReaderMessage::DATABASE_ERROR, $response->getBody());
    }

    public function testPurgeDataSkipsMercurePublishWhenNoRequestIdGiven(): void
    {
        $this->dataPurger->method('purgeByLibrary')->willReturn(Result::successWithArray([]));
        $this->mercurePublisher->expects($this->never())->method('publishEvent');

        $response = $this->controller->purgeData($this->mockRequest(['library_id' => '1']));
        $this->assertSame(200, $response->getStatusCode());
    }
}
