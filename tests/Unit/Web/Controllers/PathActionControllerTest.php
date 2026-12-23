<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrPathContexts;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Models\MediaFile;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerUpdateOptionsResolver;
use App\MediaServer\Notify\AskConnectionsOptionsResolver;
use App\MediaServer\Notify\MediaServerNotifyOptionsResolver;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Plans\FileOperationNamePlanner;
use App\Tasks\User\Manage\CopyFiles;
use App\Tasks\User\Manage\MoveFiles;
use App\Tasks\User\Manage\RenameFiles;
use App\Web\Controllers\PathActionController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\ModalArt;
use App\Web\Repositories\PathNavRepository;
use App\Web\Security\CsrfService;
use App\Web\Services\PathActionPlanBuilder;
use App\Web\Services\TitleModalArt;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\FileRowLookup;
use Tests\Support\Files\UnreadableMediaFiles;
use Tests\Support\FileTransferFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\ReadsTriggerRows;

/**
 * Direct coverage for PathActionController. 593 lines and six move/copy/rename endpoints
 * that had none.
 *
 * Unlike the other classes the mock-away audit turned up, this one did not merely *look*
 * covered: the class name appeared ZERO times anywhere under tests/. It builds the plan
 * payloads that the move-files / copy-files / rename-files tasks then execute against real
 * files on disk, so an error here is a wrong path written to a real library.
 * See docs/CODING_STANDARDS.md, "Never let the development machine decide what a test
 * covers".
 *
 * The two contracts pinned here
 * The controller itself moves nothing. It resolves a selection into a plan and hands that
 * plan to {@see TaskHandler::launch()}, and it hands a data array to {@see ViewRenderer}.
 * Those two payloads ARE its behavior, so both are captured whole rather than sampled.
 * assertions on a rendered HTML string would be testing the view instead.
 *
 * What the ENVIRONMENT decides here, and how it is handled
 *  - The filesystem. renameDialogPost()'s folder branch calls `is_dir($folderPath)`
 *    directly. A test that passed an imaginary path would take the "Folder not found."
 *    branch and prove nothing about the rename, so the folder tests run against a REAL
 *    temporary directory created in setUp(), and the missing-directory answer is pinned
 *    separately ({@see testRenamingAFolderThatIsNotOnDiskIsRejected}).
 *  - The separator. A plan joins its new paths through `PathNormalizer::join()`, so they
 *    read `a/b` on every host, and the expectations below are written as literals.
 *    {@see testAFolderMoveJoinsNewPathsWithTheCanonicalSeparator} pins it.
 *  - The clock / entropy. Neither is read on these paths, so nothing is stubbed for them.
 */
#[AllowMockObjectsWithoutExpectations]
final class PathActionControllerTest extends TestCase
{
    use ReadsTriggerRows;

    use UnreadableMediaFiles;
    use \Tests\Support\Config\BuildsWebSettings;

    use CreatesTemporaryDirectories;

    private MediaFileRepository&MockObject $mediaFileRepository;
    private MediaFileScopeRepository&MockObject $mediaFileScopeRepository;
    private CsrfService&Stub $csrfService;
    private ViewRenderer&Stub $viewRenderer;
    private Config&Stub $config;
    private ServarrContextProcessor&MockObject $servarrContextProcessor;
    private TitlePathResolver&MockObject $titlePathResolver;
    private string $titleWithArt = '';
    private TaskHandler&Stub $taskHandler;
    private PathActionController $controller;

    /** @var list<int>|null The files the table's filters show, or null when they hide none. */
    private ?array $shownIds = null;

    /** The draft a move of whole folders writes its plan into, or null for a controller built without one. */
    private ?\App\Tasks\Jobs\PlanEntryDraft $planDraft = null;

    /** How many times the table's filters were asked which files they show. */
    private int $filterQuestions = 0;

    /** @var \Closure(\App\Core\Files\UnreachableRootGuard): PathActionController */
    private \Closure $buildController;
    private AppSettingsRepository&Stub $settingsRepository;
    private LoggerInterface $logger;
    /** @var list<array{key: string, value: array<mixed>}> */
    private array $settingWrites = [];
    private bool $failRecentWrite = false;
    /** The Long Name Handling setting the dialog's name planner follows. */
    private string $longNames = 'fit_file_names';

    /**
     * Every ViewRenderer::render() call, in order.
     *
     * The key type is left open here on purpose. willReturnCallback() hands the closure a
     * plain `array`, so `array<string, mixed>` would be a claim this capture cannot support;
     * the accessors below narrow per key with assertArrayHasKey instead, which fails loudly
     * rather than asserting something untrue at the type level.
     *
     * @var list<array{template: string, data: array<mixed>}>
     */
    private array $rendered = [];

    /**
     * Every TaskHandler::launch() payload, in order.
     *
     * @var list<array<mixed>>
     */
    private array $launched = [];

    /** A real directory, because is_dir() is not injectable. */
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('pathaction');

        $this->mediaFileRepository = $this->createMock(MediaFileRepository::class);
        $this->mediaFileScopeRepository = $this->scopeWithFiles([]);
        $this->csrfService = self::createStub(CsrfService::class);
        $this->viewRenderer = self::createStub(ViewRenderer::class);
        $this->config = self::createStub(Config::class);
        $this->servarrContextProcessor = $this->createMock(ServarrContextProcessor::class);
        $this->titlePathResolver = $this->createMock(TitlePathResolver::class);
        $this->taskHandler = self::createStub(TaskHandler::class);
        $this->logger = self::createStub(LoggerInterface::class);

        // Sensible neutral defaults. A collaborator a test wants a different answer from is
        // REPLACED wholesale (see rebuildController), never re-stubbed: a second
        // ->method('x') call on an already-configured mock does not override the first, it
        // is silently ignored. So the default would quietly win and the test would pass
        // while proving nothing.

        // MediaFileRepository is deliberately left unstubbed here: PHPUnit already generates
        // null for `?MediaFile` and [] for `array`, which is exactly the neutral answer, and
        // stubbing it would make every folder test below un-overridable.
        $this->csrfService->method('validateRequest')->willReturn(true);
        $this->csrfService->method('ensureSessionToken')->willReturn('csrf-token');
        // The servarr-update checkbox default reads through Config::settingBool().
        $this->config->method('settingBool')->willReturn(true);
        $this->servarrContextProcessor->method('create')->willReturn(null);
        $this->taskHandler->method('launch')->willReturn(Result::success());

        $this->viewRenderer->method('render')->willReturnCallback(
            /** @param array<string, mixed> $data */
            function (string $template, array $data = []): string {
                $this->rendered[] = ['template' => $template, 'data' => $data];

                return '<div class="dialog">rendered</div>';
            },
        );

        $this->settingsRepository = self::createStub(AppSettingsRepository::class);
        $this->settingsRepository->method('getByKey')->willReturn(Result::successWithArray([]));
        $this->settingsRepository->method('upsertJson')->willReturnCallback(
            /** @param array<mixed> $value */
            function (string $key, array $value): Result {
                $this->settingWrites[] = ['key' => $key, 'value' => $value];
                return $this->failRecentWrite
                    ? Result::databaseFailure('Recent write failed.')
                    : Result::successWithBool(true);
            },
        );

        $this->buildController = fn(\App\Core\Files\UnreachableRootGuard $guard): PathActionController => new PathActionController(
            $this->mediaFileRepository,
            new PathActionPlanBuilder(
                $this->mediaFileScopeRepository,
                $this->titlePathResolver,
                \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            ),
            $this->csrfService,
            $this->viewRenderer,
            $this->logger,
            new PathNavRepository($this->settingsRepository, $this->webSettings()),
            $this->config,
            new AskConnectionsOptionsResolver($this->mediaManagerResolver(), $this->mediaServerResolver()),
            $this->taskHandler,
            new ResultHandler($this->logger),
            new TaskRegistry(),
            FileTransferFactory::renamedNameFitter(),
            new FileOperationNamePlanner(FixedLongNameConfig::policy($this->longNames), new ResultHandler($this->logger)),
            $guard,
            $this->titleArt(),
            $this->folderCoverage(),
            $this->tableService(),
        );
        $this->controller = ($this->buildController)(\Tests\Support\Files\ProbeGuardFactory::probesEverything());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function acceptedDestinations(): iterable
    {
        foreach (['move', 'copy'] as $action) {
            yield $action . ' files' => [$action, false];
            yield $action . ' titles' => [$action, true];
        }
    }

    #[DataProvider('acceptedDestinations')]
    public function testAcceptedOperationsRecordTheChosenDestinationOnce(string $action, bool $titles): void
    {
        $this->givenFile(7, '/media/tv/Show/S01/ep.mkv');
        if ($titles) {
            $this->titlePathResolver->method('isTitleOrBelowPath')->willReturn(true);
            $this->titlePathResolver->method('getTitlePath')->willReturn('/media/tv/Show');
            $this->givenLiveFiles([['id' => 7, 'file_path' => '/media/tv/Show/S01/ep.mkv']]);
        }
        $this->captureLaunches();
        $response = $this->submitPathOperation($action, [
            'file_ids' => $titles ? [] : ['7'],
            'folder_paths' => $titles ? ['/media/tv/Show/S01'] : [],
            'destination_path' => '  /media/destination/  ',
            'operation_mode' => $titles ? 'titles' : 'files',
        ]);

        self::assertArrayHasKey('HX-Trigger-After-Swap', $response->getHeaders());
        self::assertCount(1, $this->settingWrites);
        self::assertSame(PathNavRepository::RECENT_PATHS_KEY, $this->settingWrites[0]['key']);
        $entry = $this->settingWrites[0]['value'][0];
        self::assertIsArray($entry);
        self::assertSame('/media/destination', $entry['path']);
        self::assertIsInt($entry['at']);
        self::assertCount(1, $this->launched);
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedDestinations(): iterable
    {
        foreach (['move', 'copy'] as $action) {
            foreach (['selection', 'destination', 'mode', 'inside', 'unresolved', 'collision', 'launch', 'noop'] as $refusal) {
                yield $action . ' ' . $refusal => [$action, $refusal];
            }
        }
    }

    #[DataProvider('refusedDestinations')]
    public function testRefusedOperationsRecordNothing(string $action, string $refusal): void
    {
        $body = ['file_ids' => ['7'], 'destination_path' => '/media/destination', 'operation_mode' => 'files'];
        if ($refusal !== 'unresolved') {
            $this->givenFile(7, '/media/tv/Show/ep.mkv');
        }
        switch ($refusal) {
            case 'selection':
                $body['file_ids'] = [];
                break;
            case 'destination':
                $body['destination_path'] = ' ';
                break;
            case 'mode':
                $body['operation_mode'] = 'titles';
                break;
            case 'inside':
                $body = ['folder_paths' => ['/media/tv/Show'], 'destination_path' => '/media/tv/Show/S01', 'operation_mode' => 'folders'];
                $this->givenLiveFiles([['id' => 7, 'file_path' => '/media/tv/Show/ep.mkv']]);
                break;
            case 'collision':
                file_put_contents($this->tempDir . '/ep.mkv', 'occupied');
                $body['destination_path'] = $this->tempDir;
                break;
        }
        if ($refusal === 'launch' || $refusal === 'noop') {
            $this->taskHandler = self::createStub(TaskHandler::class);
            $this->taskHandler->method('launch')->willReturn(
                $refusal === 'launch' ? Result::runtimeFailure('Queue is full.') : Result::noOp('Already queued.'),
            );
            $this->rebuildController();
        }
        $response = $this->submitPathOperation($action, $body);

        self::assertNotSame('', $this->renderedError());
        self::assertArrayNotHasKey('HX-Trigger-After-Swap', $response->getHeaders());
        self::assertSame([], $this->settingWrites);
    }

    #[DataProvider('acceptedDestinations')]
    public function testFailedRecordingIsLoggedWithoutFailingAnAcceptedOperation(string $action, bool $titles): void
    {
        $this->failRecentWrite = true;
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('log')->with(
            self::anything(),
            'Recent write failed.',
            self::anything(),
            PathActionController::class . '::' . $action . 'DialogPost',
            self::anything(),
        );
        $this->logger = $logger;
        $this->testAcceptedOperationsRecordTheChosenDestinationOnce($action, $titles);
    }

    /** @param array<string, mixed> $body */
    private function submitPathOperation(string $action, array $body): Response
    {
        return $action === 'move'
            ? $this->controller->moveDialogPost($this->post($body))
            : $this->controller->copyDialogPost($this->post($body));
    }

    public function testTheFittedNameIsTheShortenedNameTheRunWrites(): void
    {
        // 249 bytes fits the name limit but not the room a later `.en.forced.srt` needs.
        $name = 'Show - S01E01 - ' . str_repeat('Title ', 37) . '[1080p].mkv';
        self::assertSame(249, strlen($name));
        $this->givenLiveSource('/media/tv/Show/' . $name);

        $data = $this->fittedDestination('/media/tv/Show/' . $name, ' /media/archive ');

        self::assertSame('/media/archive/' . $name, $data['requested']);
        self::assertSame('', $data['refusal']);
        $fitted = basename($data['path']);
        self::assertSame('/media/archive', dirname($data['path']));
        self::assertLessThanOrEqual(245, strlen($fitted));
        self::assertStringStartsWith('Show - S01E01 - Title', $fitted);
        self::assertStringEndsWith('... [1080p].mkv', $fitted);
    }

    public function testARefusedNameAnswersTheRefusalAndTheRequestedPath(): void
    {
        $this->longNames = 'refuse';
        $this->rebuildController();
        $name = 'Show - S01E01 - ' . str_repeat('Title ', 37) . '[1080p].mkv';
        $this->givenLiveSource('/media/tv/Show/' . $name);

        $data = $this->fittedDestination('/media/tv/Show/' . $name, '/media/archive');

        self::assertSame('/media/archive/' . $name, $data['path']);
        self::assertStringContainsString(NameMark::of(SettingsPath::FileNaming->then('Long Name Handling')), $data['refusal']);
    }

    public function testAFileAlreadyInTheDestinationKeepsItsName(): void
    {
        $this->longNames = 'refuse';
        $this->rebuildController();
        $name = 'Show - S01E01 - ' . str_repeat('Title ', 37) . '[1080p].mkv';
        $this->givenLiveSource('/media/tv/Show/' . $name);

        $data = $this->fittedDestination('/media/tv/Show/' . $name, '/media/tv/Show/');

        self::assertSame('/media/tv/Show/' . $name, $data['path']);
        self::assertSame('', $data['refusal']);
    }

    public function testASourceThatIsNotALiveLibraryFileIsNotFitted(): void
    {
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $response = $this->controller->fittedDestinationName(new Request(
            'POST',
            '/partials/ctx-dialog/path-operation/fitted-name',
            body: ['source_path' => '/etc/passwd', 'destination_path' => '/media/archive'],
        ));

        self::assertSame(404, $response->getStatusCode());
        $payload = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertFalse($payload['ok']);
    }

    /** A source the database did not answer about is not called missing, and nothing is fitted. */
    public function testASourceWhoseReadFailsAnswersUnavailable(): void
    {
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::failed());

        $response = $this->controller->fittedDestinationName(new Request(
            'POST',
            '/partials/ctx-dialog/path-operation/fitted-name',
            body: ['source_path' => '/media/Show/a.mkv', 'destination_path' => '/media/archive'],
        ));

        self::assertSame(
            [503, ['ok' => false, 'error' => PathActionPlanBuilder::DATABASE_SILENT]],
            [$response->getStatusCode(), json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * The decoded data of a fitted-name answer.
     *
     * @return array{requested: string, path: string, refusal: string}
     */
    private function fittedDestination(string $source, string $destination): array
    {
        $response = $this->controller->fittedDestinationName(new Request(
            'POST',
            '/partials/ctx-dialog/path-operation/fitted-name',
            body: ['source_path' => $source, 'destination_path' => $destination],
        ));
        self::assertSame(200, $response->getStatusCode());
        $payload = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertTrue($payload['ok']);
        $data = $payload['data'];
        self::assertIsArray($data);

        return [
            'requested' => Cast::toString($data['requested'] ?? ''),
            'path'      => Cast::toString($data['path'] ?? ''),
            'refusal'   => Cast::toString($data['refusal'] ?? ''),
        ];
    }

    /** Answers the live-file lookup for `$path` alone. */
    private function givenLiveSource(string $path): void
    {
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturnCallback(FileRowLookup::answering(static fn(string $asked): ?array => $asked === $path ? ['id' => 7, 'file_path' => $path] : null, ));
    }

    /** @return iterable<string, array{string}> */
    public static function dialogActions(): iterable
    {
        yield 'move' => ['move'];
        yield 'copy' => ['copy'];
    }

    #[DataProvider('dialogActions')]
    public function testDialogRenderSeedsPathsWithoutEmbeddingEitherList(string $action): void
    {
        $this->givenFile(7, '/media/tv/Show/ep.mkv');
        $this->settingsRepository = self::createStub(AppSettingsRepository::class);
        $this->settingsRepository->method('getByKey')->willReturnCallback(
            static fn(string $key): Result => Result::successWithArray([
                'value' => $key === PathNavRepository::FAVORITES_KEY
                    ? [['id' => 'a', 'path' => '/media/Movies', 'label' => 'Films', 'group' => 'Library']]
                    : [],
            ]),
        );
        $this->rebuildController();
        if ($action === 'move') {
            $this->controller->moveDialogPartial($this->get(['file_ids' => ['7']]));
        } else {
            $this->controller->copyDialogPartial($this->get(['file_ids' => ['7']]));
        }
        $data = $this->renderedData();
        self::assertSame(['/media/Movies'], $data['favoritePaths']);
        self::assertArrayNotHasKey('favorites', $data);
        self::assertArrayNotHasKey('recent', $data);
        self::assertSame([], $this->settingWrites);
    }

    // Move / copy dialog partials (GET)

    public function testTheMoveDialogRefusesToOpenOnAnEmptySelection(): void
    {
        $response = $this->controller->moveDialogPartial($this->get([]));

        self::assertStringContainsString('No files or folders are selected.', $response->getBody());
        self::assertSame([], $this->rendered, 'The dialog template is not rendered at all.');
    }

    /**
     * Each dialog loads every selected file, and a selection of every row of a large library
     * ran PHP out of memory, so past SELECTION_PATHS_MAX it says why it does not open
     * before it reads anything.
     */
    public function testMoveAndCopyRefuseASelectionPastTheirCeilingBeforeReadingIt(): void
    {
        $over = array_map(strval(...), range(1, SettingsRegistry::SELECTION_PATHS_MAX + 1));
        $at = array_map(strval(...), range(1, SettingsRegistry::SELECTION_PATHS_MAX));

        $move = $this->controller->moveDialogPartial($this->get(['file_ids' => $over]));
        $copy = $this->controller->copyDialogPartial($this->get(['file_ids' => $over]));

        self::assertStringContainsString('Move opens at most 10,000 files at once, and this selection holds 10,001. Select fewer files, or select their folders, which move whole.', $move->getBody());
        self::assertStringContainsString('Copy opens at most 10,000 files at once, and this selection holds 10,001. Select fewer files, or select their folders, which copy whole.', $copy->getBody());
        self::assertSame([], $this->rendered, 'The dialog template is not rendered at all.');
        $this->controller->moveDialogPartial($this->get(['file_ids' => $at]));
        self::assertNotSame([], $this->rendered, 'A selection at the ceiling opens.');
    }

    public function testTheCopyDialogRefusesToOpenOnAnEmptySelection(): void
    {
        $response = $this->controller->copyDialogPartial($this->get([]));

        self::assertStringContainsString('No files or folders are selected.', $response->getBody());
        self::assertSame([], $this->rendered);
    }

    /** The whole view payload, not a sampled field. This is the controller's output. */
    public function testTheMoveDialogHandsTheViewTheFullSelectionAndPickerData(): void
    {
        $this->givenFile(7, '/media/tv/Show/ep.mkv');

        $this->controller->moveDialogPartial($this->get([
            'file_ids'     => ['7'],
            'prefill_path' => '  /media/dest  ',
            'note_text'    => '  a note  ',
        ]));

        self::assertSame('partials/ctx-dialog-path-move.php', $this->rendered[0]['template']);
        self::assertSame(
            [
                'filterQuery'            => '',
                'fileIds'                => [7],
                'folderPaths'            => [],
                'prefillPath'            => '/media/dest',
                'noteText'               => 'a note',
                'errorMessage'           => '',
                'operationModeData'       => [
                    'mode'        => 'files',
                    'options'     => [
                        [
                            'value' => 'files',
                            'label' => 'Files',
                            'enabled' => true,
                            'reason' => '',
                            'help' => 'Puts each file straight into the destination, without its folders.',
                            'sourceLabel' => '1 file',
                            'sourceDisplay' => '/media/tv/Show/ep.mkv',
                            'destination' => '/media/dest',
                            'resultSuffix' => 'ep.mkv',
                            'resultCount' => 1,
                            'fileCount' => 1,
                            'note' => '',
                            'submitLabel' => 'Move 1 File',
                            'submitTone' => 'primary',
                        ],
                        [
                            'value' => 'folders',
                            'label' => 'Folders',
                            'enabled' => false,
                            // The file's folder is in no title, so a folder would take other titles too.
                            'reason' => 'A selected item sits above a title folder, so a folder would hold other titles.',
                            'help' => 'Keeps the name and the subfolders of each selected folder and of each folder a selected file is in, and takes every file they hold, the ones the filters hide included.',
                            'sourceLabel' => 'Show',
                            'sourceDisplay' => '/media/tv/Show',
                            'destination' => '/media/tv',
                            'resultSuffix' => 'Show',
                            'resultCount' => 1,
                            'fileCount' => 0,
                            'note' => '',
                            'submitLabel' => 'Move 1 Folder (0 Files)',
                            'submitTone' => 'danger',
                        ],
                        [
                            'value' => 'titles',
                            'label' => 'Titles',
                            'enabled' => false,
                            'reason' => 'Titles works on a selection of folders alone.',
                            'help' => 'Takes the whole title folder each selected folder is in.',
                            'sourceLabel' => '0 titles',
                            'sourceDisplay' => '0 titles',
                            'destination' => '',
                            'resultSuffix' => '',
                            'resultCount' => 0,
                            'fileCount' => 0,
                            'note' => '',
                            'submitLabel' => 'Move 0 Titles (0 Files)',
                            'submitTone' => 'primary',
                        ],
                    ],
                    'folderPaths' => ['/media/tv/Show'],
                    'titlePaths' => [],
                    'movingTitle'         => false,
                ],
                'csrfToken'              => 'csrf-token',
                'affectedByMode'         => [
                    'files' => [
                        'affectedFiles' => [['id' => 7, 'filename' => 'ep.mkv', 'dir' => '/media/tv/Show']],
                        // Exact, so the view can say how many names it did not list.
                        'affectedFileTotal' => 1,
                        'affectedFolders' => [],
                        'listing' => ['groups' => [['folder' => '/media/tv/Show', 'files' => [['name' => 'ep.mkv', 'hidden' => false]]]], 'more' => 0],
                    ],
                    'folders' => ['affectedFiles' => [], 'affectedFileTotal' => 0, 'affectedFolders' => [
                        ['path' => '/media/tv/Show', 'name' => 'Show', 'fileCount' => 0, 'files' => [], 'hidden' => []],
                    ]],
                    'titles' => ['affectedFiles' => [], 'affectedFileTotal' => 0, 'affectedFolders' => []],
                ],
                'askConnectionsData' => [
                    'enabled' => false,
                    'label'   => 'Ask Connections to Rescan',
                    'reason'  => 'No media manager connection has a root folder covering this selection. No media server covers this path.',
                    'names'   => [],
                ],
                'askConnectionsDefaultChecked' => false,
                'fileUseDefaultChecked'  => true,
                'art'                    => null,
                'favoritePaths'          => [],
            ],
            $this->renderedData(),
        );
    }

    /**
     * Under the table's filters a checked folder the table shows part of stands for the files of
     * it the table shows, so Move opens on Files and moves no file the filters hide, and Folders
     * takes the folder whole and says what the filters hide in it.
     */
    public function testAMoveUnderFiltersTakesOnlyTheFilesTheTableShows(): void
    {
        $this->givenFiles([11 => '/media/tv/Show/ep1.mkv']);
        $this->givenLiveFiles([
            ['id' => 11, 'file_path' => '/media/tv/Show/ep1.mkv'],
            ['id' => 12, 'file_path' => '/media/tv/Show/ep1.en.srt'],
        ]);
        $this->shownIds = [11];
        $this->titlePathResolver = $this->createMock(TitlePathResolver::class);
        $this->titlePathResolver->method('isTitleOrBelowPath')->willReturn(true);
        $this->captureLaunches();

        $this->controller->moveDialogPartial($this->get(['folder_paths' => ['/media/tv/Show'], 'q' => 'ep1.mkv']));

        $data = $this->renderedData();
        self::assertSame([[11], [], 'q=ep1.mkv'], [$data['fileIds'] ?? null, $data['folderPaths'] ?? null, $data['filterQuery'] ?? null]);
        $modeData = (array) ($data['operationModeData'] ?? []);
        self::assertSame('files', $modeData['mode'] ?? null);
        $options = array_map(static fn(mixed $option): array => (array) $option, array_column((array) ($modeData['options'] ?? []), null, 'value'));
        self::assertSame('Move 1 File', $options['files']['submitLabel'] ?? null);
        self::assertSame('Move 1 Folder (2 Files)', $options['folders']['submitLabel'] ?? null);
        self::assertSame('danger', $options['folders']['submitTone'] ?? null);
        self::assertSame('The folder also holds 1 file the filters hide, a subtitle.', $options['folders']['note'] ?? null);

        $this->controller->moveDialogPost(new Request('POST', '/partials/ctx-dialog/move', query: ['q' => 'ep1.mkv'], body: [
            'folder_paths' => ['/media/tv/Show'],
            'destination_path' => '/media/dest',
            'operation_mode' => 'files',
        ]));
        self::assertSame([11], array_column($this->launchedEntries(), 'media_file_id'));
    }

    /**
     * Each open of Move and Copy asks the table's filters once, about the selected files and the
     * folders Folders mode can take, and the coverage and Folders mode read that one answer.
     * Each question reads the filter again, which took about 1.9 seconds a question on a large
     * library with Also Show on.
     */
    public function testEachOpenAsksTheFiltersOnce(): void
    {
        $this->givenFiles([11 => '/media/tv/Show/ep1.mkv']);
        $this->givenLiveFiles([
            ['id' => 11, 'file_path' => '/media/tv/Show/ep1.mkv'],
            ['id' => 12, 'file_path' => '/media/tv/Show/ep1.en.srt'],
        ]);
        $this->shownIds = [11];
        $this->titlePathResolver = $this->createMock(TitlePathResolver::class);
        $this->titlePathResolver->method('isTitleOrBelowPath')->willReturn(true);
        $this->rebuildController();

        $this->controller->moveDialogPartial($this->get(['file_ids' => ['11'], 'q' => 'ep1.mkv']));
        self::assertSame(1, $this->filterQuestions, 'Move asked the filters more than once.');

        $this->filterQuestions = 0;
        $this->controller->copyDialogPartial($this->get(['folder_paths' => ['/media/tv/Show'], 'q' => 'ep1.mkv']));
        self::assertSame(1, $this->filterQuestions, 'Copy asked the filters more than once.');
    }

    public function testTheCopyDialogRendersItsOwnTemplate(): void
    {
        $this->givenFile(7, '/media/tv/Show/ep.mkv');

        $this->controller->copyDialogPartial($this->get(['file_ids' => ['7']]));

        self::assertSame('partials/ctx-dialog-path-copy.php', $this->rendered[0]['template']);
    }

    public function testTheMoveDialogBatchesLooseFileResolutionAndDeduplicatesServarrTitles(): void
    {
        $pathsById = [];
        for ($id = 1; $id <= 30; $id++) {
            $pathsById[$id] = '/media/tv/Show/Season 01/episode-' . $id . '.mkv';
        }

        $this->mediaFileRepository = $this->createMock(MediaFileRepository::class);
        $lookups = [];
        $this->mediaFileScopeRepository = $this->scopeWithFiles($pathsById, $lookups);
        $this->mediaFileRepository->expects(self::never())->method('findFileById');

        $this->titlePathResolver = $this->createMock(TitlePathResolver::class);
        $this->titlePathResolver->expects(self::exactly(30))
            ->method('getTitlePath')
            ->willReturn('/media/tv/Show');

        $context = self::createStub(ServarrContext::class);
        $context->method('getType')->willReturn('sonarr');
        $context->method('notifiesOnChanges')->willReturn(true);
        $this->servarrContextProcessor = $this->createMock(ServarrContextProcessor::class);
        $this->servarrContextProcessor->expects(self::once())
            ->method('create')
            ->with('/media/tv/Show')
            ->willReturn($context);
        $this->rebuildController();

        $this->controller->moveDialogPartial($this->get([
            'file_ids' => array_map(static fn(int $id): string => (string) $id, array_keys($pathsById)),
        ]));

        self::assertSame([array_keys($pathsById)], $lookups, 'The loose files resolve in one lookup.');
        $affectedByMode = $this->renderedData()['affectedByMode'] ?? null;
        self::assertIsArray($affectedByMode);
        $filesMode = $affectedByMode['files'] ?? null;
        self::assertIsArray($filesMode);
        $affectedFiles = $filesMode['affectedFiles'] ?? null;
        self::assertIsArray($affectedFiles);
        self::assertCount(30, $affectedFiles);
        self::assertSame(
            ['enabled' => true, 'label' => 'Ask Connections to Rescan', 'reason' => '', 'names' => ['Sonarr']],
            $this->renderedData()['askConnectionsData'],
        );
    }

    /** Ids are cast, and junk or non-positive ones drop out rather than reaching the plan. */
    public function testNonPositiveAndJunkFileIdsAreDiscarded(): void
    {
        $this->givenFile(7, '/media/tv/Show/ep.mkv');

        $this->controller->moveDialogPartial($this->get(['file_ids' => ['7', '0', '-3', 'abc', '']]));

        self::assertSame([7], $this->renderedData()['fileIds']);
    }

    /** Blank folder paths drop out, and the survivors are kept as given, because a folder name may end in a space. */
    public function testBlankFolderPathsAreDiscardedAndTheRestKeptAsGiven(): void
    {
        $this->givenLiveFiles([]);
        $this->controller->moveDialogPartial($this->get(['folder_paths' => ['/media/tv/Show ', '', '   ']]));

        self::assertSame(['/media/tv/Show '], $this->renderedData()['folderPaths']);
    }

    /** A file that is soft-deleted is not shown as affected, though it stays in the selection. */
    public function testASoftDeletedFileIsNotListedAsAffected(): void
    {
        $this->givenFile(7, '/media/tv/Show/ep.mkv', deletedAt: '2026-07-01 00:00:00');

        $this->controller->moveDialogPartial($this->get(['file_ids' => ['7']]));

        $affectedByMode = $this->renderedData()['affectedByMode'] ?? null;
        self::assertIsArray($affectedByMode);
        $filesMode = $affectedByMode['files'] ?? null;
        self::assertIsArray($filesMode);
        self::assertSame([], $filesMode['affectedFiles']);
        self::assertSame([7], $this->renderedData()['fileIds'], 'The selection itself is unchanged.');
    }

    public function testAffectedFoldersReportTheirLiveFilesSortedNaturally(): void
    {
        $this->givenLiveFiles([
            ['id' => 2, 'file_path' => '/media/tv/Show/ep10.mkv'],
            ['id' => 1, 'file_path' => '/media/tv/Show/ep2.mkv'],
        ]);

        $this->controller->moveDialogPartial($this->get(['folder_paths' => ['/media/tv/Show']]));

        $affectedByMode = $this->renderedData()['affectedByMode'] ?? null;
        self::assertIsArray($affectedByMode);
        $foldersMode = $affectedByMode['folders'] ?? null;
        self::assertIsArray($foldersMode);
        self::assertSame(
            [['path' => '/media/tv/Show', 'name' => 'Show', 'fileCount' => 2, 'files' => ['ep2.mkv', 'ep10.mkv'], 'hidden' => []]],
            $foldersMode['affectedFolders'],
            'Natural sort puts ep2 before ep10.',
        );
    }

    /**
     * The dialog must not grow one element per file.
     *
     * Opening Move on a music-library folder used to read every live row under
     * it with `SELECT *` and build an entry per file. 402 MB against the web
     * tier's 256 MB, so the dialog fataled instead of opening. The count the
     * user is asked to confirm therefore has to stay exact while the *listing*
     * is capped; a fix that capped the count instead would quietly under-report
     * what is about to be moved.
     */
    public function testAFolderLargerThanThePreviewCapReportsAnExactCountButACappedList(): void
    {
        $rows = [];
        for ($i = 1; $i <= 1500; $i++) {
            $rows[] = ['id' => $i, 'file_path' => sprintf('/media/music/Big/track%04d.mp3', $i)];
        }
        $this->givenLiveFiles($rows);

        $this->controller->moveDialogPartial($this->get(['folder_paths' => ['/media/music/Big']]));

        $affectedByMode = $this->renderedData()['affectedByMode'] ?? null;
        self::assertIsArray($affectedByMode);
        $foldersMode = $affectedByMode['folders'] ?? null;
        self::assertIsArray($foldersMode);
        $folders = $foldersMode['affectedFolders'] ?? null;
        self::assertIsArray($folders);
        self::assertCount(1, $folders);
        $folder = $folders[0] ?? null;
        self::assertIsArray($folder);
        $listed = $folder['files'] ?? null;
        self::assertIsArray($listed);

        self::assertSame(1500, $folder['fileCount'] ?? null, 'The count stays exact.');
        self::assertLessThan(1500, count($listed), 'The listing is capped.');
        self::assertNotSame([], $listed, 'A capped listing is still a listing.');

        $filesMode = $affectedByMode['files'] ?? null;
        self::assertIsArray($filesMode);
        $flatList = $filesMode['affectedFiles'] ?? null;
        self::assertIsArray($flatList);
        self::assertSame(1500, $filesMode['affectedFileTotal'] ?? null, 'Files mode reports the same exact total.');
        self::assertLessThan(1500, count($flatList), 'And caps its flat list too.');
    }

    /**
     * A whole-library folder must never reach the dialog as rows at all.
     *
     * The repository answers a folder of half a million files with a count, two
     * extremes and a capped sample. So the summary the controller is handed is
     * already small, and the dialog must build its preview from THAT rather than
     * ask for the subtree behind its back. Asserting on peak memory would be
     * flaky; this pins the structural property instead.
     */
    public function testTheDialogNeverReadsAFolderSubtreeToDescribeIt(): void
    {
        $sample = [];
        for ($i = 1; $i <= 200; $i++) {
            $sample[] = sprintf('/media/music/Huge/t%06d.mp3', $i);
        }
        $this->mediaFileScopeRepository->method('summarizeLiveFilesByFolderPaths')->willReturn(Result::successWithArray([
            '/media/music/Huge' => [
                'count'   => 500000,
                'minPath' => '/media/music/Huge/t000001.mp3',
                'maxPath' => '/media/music/Huge/t500000.mp3',
                'sample'  => $sample,
            ],
        ]));
        // The row-by-row read is what this replaced. Opening the dialog must not
        // fall back to it. That is the 1.35 s (and, before that, the 402 MB).
        $this->mediaFileScopeRepository->expects(self::never())->method('streamLiveFilesByFolderPaths');

        $this->controller->moveDialogPartial($this->get(['folder_paths' => ['/media/music/Huge']]));

        $affectedByMode = $this->renderedData()['affectedByMode'] ?? null;
        self::assertIsArray($affectedByMode);
        $foldersMode = $affectedByMode['folders'] ?? null;
        self::assertIsArray($foldersMode);
        $folders = $foldersMode['affectedFolders'] ?? null;
        self::assertIsArray($folders);
        $folder = $folders[0] ?? null;
        self::assertIsArray($folder);
        $listed = $folder['files'] ?? null;
        self::assertIsArray($listed);

        self::assertSame(500000, $folder['fileCount'] ?? null, 'The count comes from the database, not the sample.');
        self::assertLessThanOrEqual(200, count($listed), 'Retained names stay bounded.');
    }

    /**
     * The common parent the "files" destination prefills with comes from the two
     * extremes, so it must survive a folder whose files sit in different
     * subdirectories. The case a `dirname()` of either bound alone gets wrong.
     */
    public function testTheFilesDestinationFoldsToTheDeepestFolderHoldingEverySelectedFile(): void
    {
        $this->mediaFileScopeRepository->method('summarizeLiveFilesByFolderPaths')->willReturn(Result::successWithArray([
            '/media/tv/Show' => [
                'count'   => 4000,
                'minPath' => '/media/tv/Show/Season 01/ep01.mkv',
                'maxPath' => '/media/tv/Show/Season 09/ep24.mkv',
                'sample'  => ['/media/tv/Show/Season 01/ep01.mkv'],
            ],
        ]));

        $this->controller->moveDialogPartial($this->get([
            'folder_paths'   => ['/media/tv/Show'],
            'operation_mode' => 'files',
        ]));

        $modeData = $this->renderedData()['operationModeData'] ?? null;
        self::assertIsArray($modeData);
        $options = $modeData['options'] ?? null;
        self::assertIsArray($options);
        self::assertSame(
            '/media/tv/Show',
            array_column($options, 'destination', 'value')['files'] ?? null,
            'Not Season 01, and not /media/tv.',
        );
    }

    /**
     * Two selections that share nothing above the filesystem root have no common
     * folder to prefill, and the dialog must offer none rather than invent one.
     */
    public function testAFilesDestinationIsBlankWhenTheSelectionSharesNoFolder(): void
    {
        $this->mediaFileScopeRepository->method('summarizeLiveFilesByFolderPaths')->willReturn(Result::successWithArray([
            '/mediaA/Show'  => ['count' => 2, 'minPath' => '/mediaA/Show/a.mkv', 'maxPath' => '/mediaA/Show/b.mkv', 'sample' => []],
            '/mediaB/Other' => ['count' => 1, 'minPath' => '/mediaB/Other/c.mkv', 'maxPath' => '/mediaB/Other/c.mkv', 'sample' => []],
        ]));

        $this->controller->moveDialogPartial($this->get([
            'folder_paths'   => ['/mediaA/Show', '/mediaB/Other'],
            'operation_mode' => 'files',
        ]));

        $modeData = $this->renderedData()['operationModeData'] ?? null;
        self::assertIsArray($modeData);
        $options = $modeData['options'] ?? null;
        self::assertIsArray($options);
        self::assertSame('', array_column($options, 'destination', 'value')['files'] ?? null);
    }

    /**
     * The dialog's cost must not grow with the size of the selection.
     *
     * Opening it used to resolve the folders one at a time, and each of those
     * lookups was a full walk of the live media_files table. ~145 ms apiece on
     * the reference library, twice per folder, so a 30-folder selection sat on an
     * 11-second modal. The fix is structural on two axes: the lookup is now
     * index-visible (pinned in MediaFileRepositoryLookupTest), and the whole
     * selection resolves in ONE call. This pins the second axis, because a
     * reintroduced per-folder loop would still be correct and still be slow.
     *
     * Two calls, not one: the selection's own folders, and. For the Titles
     * option's preview. The title folders they promote to, which are a
     * different set of paths. Both are batched; neither scales with the
     * selection.
     *
     * The lookup this counts is now the summary, not the row stream: the whole
     * selection's counts, extremes and samples come back from one call per set
     * of paths. A per-folder loop reintroduced INSIDE the repository would be
     * just as slow and would not show up here. That half is pinned by
     * {@see \Tests\Unit\Core\Database\MediaFilesScopeQueryPlanTest}, which reads
     * the real statement's query plan.
     */
    public function testFolderSelectionsResolveInAFixedNumberOfLookups(): void
    {
        $folders = [];
        for ($i = 1; $i <= 30; $i++) {
            $folders[] = '/media/tv/Show ' . $i;
        }
        $this->mediaFileScopeRepository->expects(self::atMost(2))
            ->method('summarizeLiveFilesByFolderPaths')
            ->willReturnCallback(static fn(array $folderPaths, int $sampleLimit): Result => Result::successWithArray(self::summarizeRows(
                [['id' => 1, 'file_path' => '/media/tv/Show 1/ep.mkv']],
                $folderPaths,
                $sampleLimit,
            )));

        $this->controller->moveDialogPartial($this->get(['folder_paths' => $folders]));

        $affectedByMode = $this->renderedData()['affectedByMode'] ?? null;
        self::assertIsArray($affectedByMode);
        $foldersMode = $affectedByMode['folders'] ?? null;
        self::assertIsArray($foldersMode);
        $affectedFolders = $foldersMode['affectedFolders'] ?? null;
        self::assertIsArray($affectedFolders);
        self::assertCount(30, $affectedFolders, 'every selected folder is still previewed');
    }

    public function testASeasonFolderOffersAnExplicitEntireTitleScope(): void
    {
        $seasonPath = '/media/Series/ANIME/Akane-banashi (2026)/Season 01';
        $titlePath = '/media/Series/ANIME/Akane-banashi (2026)';
        $this->givenFolderFiles([
            $seasonPath => [['id' => 11, 'file_path' => $seasonPath . '/episode.mkv']],
            $titlePath  => [
                ['id' => 11, 'file_path' => $seasonPath . '/episode.mkv'],
                ['id' => 12, 'file_path' => $titlePath . '/Season 02/episode.mkv'],
            ],
        ]);
        $this->titlePathResolver = $this->createMock(TitlePathResolver::class);
        $this->titlePathResolver->expects(self::atLeastOnce())->method('isTitleOrBelowPath')->with($seasonPath)->willReturn(true);
        $this->titlePathResolver->expects(self::atLeastOnce())->method('getTitlePath')->with($seasonPath)->willReturn($titlePath);
        $this->rebuildController();

        $this->controller->moveDialogPartial($this->get([
            'folder_paths' => [$seasonPath],
            'prefill_path' => $titlePath,
        ]));

        $modeData = $this->renderedData()['operationModeData'] ?? null;
        self::assertIsArray($modeData);
        $options = $modeData['options'] ?? null;
        self::assertIsArray($options);
        self::assertSame('folders', $modeData['mode']);
        self::assertSame([$seasonPath], $modeData['folderPaths']);
        self::assertSame([$titlePath], $modeData['titlePaths']);
        self::assertSame(
            ['files' => true, 'folders' => true, 'titles' => true],
            array_column($options, 'enabled', 'value'),
        );
        $affectedByMode = $this->renderedData()['affectedByMode'] ?? null;
        self::assertIsArray($affectedByMode);
        $titlesMode = $affectedByMode['titles'] ?? null;
        self::assertIsArray($titlesMode);
        $affectedFolders = $titlesMode['affectedFolders'] ?? null;
        self::assertIsArray($affectedFolders);
        $firstAffectedFolder = $affectedFolders[0] ?? null;
        self::assertIsArray($firstAffectedFolder);
        self::assertSame(
            2,
            $firstAffectedFolder['fileCount'],
        );
    }

    public function testATitleFolderIsClearlyMarkedWithoutOfferingASecondScope(): void
    {
        $titlePath = '/media/Series/ANIME/Akane-banashi (2026)';
        $this->titlePathResolver = $this->createMock(TitlePathResolver::class);
        $this->titlePathResolver->expects(self::atLeastOnce())->method('isTitleOrBelowPath')->with($titlePath)->willReturn(true);
        $this->titlePathResolver->expects(self::atLeastOnce())->method('getTitlePath')->with($titlePath)->willReturn($titlePath);
        $this->rebuildController();
        $this->givenLiveFiles([['id' => 31, 'file_path' => $titlePath . '/Season 01/episode.mkv']]);

        $this->controller->moveDialogPartial($this->get([
            'folder_paths' => [$titlePath],
            'prefill_path' => '/media/Series/ANIME',
        ]));

        $modeData = $this->renderedData()['operationModeData'] ?? null;
        self::assertIsArray($modeData);
        $options = $modeData['options'] ?? null;
        self::assertIsArray($options);
        self::assertSame('folders', $modeData['mode']);
        self::assertSame([$titlePath], $modeData['titlePaths']);
        self::assertTrue($modeData['movingTitle']);
        self::assertTrue(array_column($options, 'enabled', 'value')['titles']);
    }

    /** Move Title moves the title or nothing, so the lock outlives every post it refuses. */
    public function testMoveTitleStaysLockedToTheTitle(): void
    {
        $this->givenLiveFiles([]);
        $titlePath = '/media/Series/ANIME/Akane-banashi (2026)';
        $this->titleWithArt = $titlePath;
        $this->titlePathResolver = $this->createMock(TitlePathResolver::class);
        $this->titlePathResolver->expects(self::atLeastOnce())->method('isTitleOrBelowPath')->willReturn(true);
        $this->titlePathResolver->expects(self::atLeastOnce())->method('getTitlePath')->willReturn($titlePath);
        $this->rebuildController();

        $this->controller->moveDialogPartial($this->get(['folder_paths' => [$titlePath], 'title_locked' => '1', 'operation_mode' => 'files']));

        self::assertSame(['titles', true], [$this->modeData()['mode'], $this->modeData()['locked']]);
        self::assertInstanceOf(ModalArt::class, $this->renderedData()['art'] ?? null);

        $this->controller->moveDialogPost($this->post(['folder_paths' => [$titlePath], 'title_locked' => '1', 'operation_mode' => 'files', 'destination_path' => '']));

        self::assertSame(NameMark::fromStars('*Destination Path* is required.'), $this->renderedError(1));
        self::assertSame(['titles', true], [$this->modeData(1)['mode'], $this->modeData(1)['locked']]);
    }

    /** A locked post moves the title whatever mode it names. */
    public function testALockedPostMovesTheTitle(): void
    {
        $titlePath = '/media/tv/Show';
        $this->givenFolderFiles([$titlePath => [['id' => 11, 'file_path' => $titlePath . '/Season 01/episode.mkv']]]);
        $this->titlePathResolver = $this->createMock(TitlePathResolver::class);
        $this->titlePathResolver->expects(self::atLeastOnce())->method('isTitleOrBelowPath')->willReturn(true);
        $this->titlePathResolver->expects(self::atLeastOnce())->method('getTitlePath')->willReturn($titlePath);
        $this->captureLaunches();

        $this->controller->moveDialogPost($this->post([
            'folder_paths' => [$titlePath . '/Season 01'], 'title_locked' => '1', 'operation_mode' => 'folders', 'destination_path' => '/media/other',
        ]));

        self::assertSame([$titlePath], $this->launchedPlan()['prune_roots'] ?? null);
    }

    /**
     * A move of whole folders writes its entries into the draft of its request a page at a time and
     * launches with the plan without them, naming its folders as what it works on, so the request never
     * holds a plan of 200,000 files whole. Each file keeps its place below its folder's new one.
     */
    public function testAFolderMoveWritesItsEntriesIntoTheDraftAndNamesItsFolders(): void
    {
        $db = new \App\Core\Database\SqliteConnection(':memory:');
        $main = self::createStub(\App\Core\Database\MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $this->planDraft = new \App\Tasks\Jobs\PlanEntryDraft($main, new \App\Core\Database\SqliteRunnerFactory(), $this->logger);
        $rows = [];
        for ($i = 1; $i <= 2_500; $i++) {
            $rows[] = ['id' => $i, 'file_path' => sprintf('/media/tv/Show/Season %02d/e%04d.mkv', intdiv($i, 100) + 1, $i)];
        }
        $this->givenFolderFiles(['/media/tv/Show' => $rows]);
        $this->captureLaunches();

        $this->controller->moveDialogPost($this->post([
            'folder_paths' => ['/media/tv/Show'], 'operation_mode' => 'folders', 'destination_path' => '/media/other',
        ]));

        $plan = $this->launchedPlan();
        self::assertArrayNotHasKey('entries', $plan);
        self::assertSame(['/media/tv/Show'], $plan['prune_roots'] ?? null);
        self::assertTrue($this->launched[0]['plan_from_draft'] ?? false);
        self::assertSame(['/media/tv/Show'], $this->launched[0]['target_paths'] ?? null);
        self::assertSame(2_500, $db->querySingle('SELECT COUNT(*) FROM temp.job_plan_entry_draft'));
        self::assertSame(
            '{"media_file_id":7,"path":"/media/tv/Show/Season 01/e0007.mkv","new_path":"/media/other/Show/Season 01/e0007.mkv"}',
            $db->querySingle("SELECT entry_json FROM temp.job_plan_entry_draft WHERE entry_json LIKE '%e0007.mkv%' AND entry_json NOT LIKE '%e00070%'"),
        );
        $db->close();
    }

    /**
     * A copy of whole folders writes its entries into the draft of its request a page at a time and
     * launches Copy Files with the plan without them, naming its folders as what it works on, as a move of
     * whole folders does, so the request never holds a plan of 200,000 files whole.
     */
    public function testAFolderCopyWritesItsEntriesIntoTheDraftAndNamesItsFolders(): void
    {
        $db = new \App\Core\Database\SqliteConnection(':memory:');
        $main = self::createStub(\App\Core\Database\MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $this->planDraft = new \App\Tasks\Jobs\PlanEntryDraft($main, new \App\Core\Database\SqliteRunnerFactory(), $this->logger);
        $rows = [];
        for ($i = 1; $i <= 2_500; $i++) {
            $rows[] = ['id' => $i, 'file_path' => sprintf('/media/tv/Show/Season %02d/e%04d.mkv', intdiv($i, 100) + 1, $i)];
        }
        $this->givenFolderFiles(['/media/tv/Show' => $rows]);
        $this->captureLaunches();

        $this->controller->copyDialogPost($this->post([
            'folder_paths' => ['/media/tv/Show'], 'operation_mode' => 'folders', 'destination_path' => '/media/other',
        ]));

        $plan = $this->launchedPlan();
        self::assertArrayNotHasKey('entries', $plan);
        self::assertTrue($this->launched[0]['plan_from_draft'] ?? false);
        self::assertSame(['/media/tv/Show'], $this->launched[0]['target_paths'] ?? null);
        self::assertSame(2_500, $db->querySingle('SELECT COUNT(*) FROM temp.job_plan_entry_draft'));
        self::assertSame(
            '{"media_file_id":7,"path":"/media/tv/Show/Season 01/e0007.mkv","new_path":"/media/other/Show/Season 01/e0007.mkv"}',
            $db->querySingle("SELECT entry_json FROM temp.job_plan_entry_draft WHERE entry_json LIKE '%e0007.mkv%' AND entry_json NOT LIKE '%e00070%'"),
        );
        $db->close();
    }

    /** A folder no title holds is refused under the lock rather than moved as a folder. */
    public function testMoveTitleRefusesAFolderNoTitleHolds(): void
    {
        $this->givenLiveFiles([]);
        $this->titlePathResolver = $this->createMock(TitlePathResolver::class);
        $this->titlePathResolver->expects(self::atLeastOnce())->method('isTitleOrBelowPath')->willReturn(false);
        $this->rebuildController();

        $this->controller->moveDialogPartial($this->get(['folder_paths' => ['/media/Series'], 'title_locked' => '1']));

        self::assertSame('Cannot continue: this folder is in no title.', $this->renderedData()['errorMessage'] ?? null);
        self::assertSame(['titles', true], [$this->modeData()['mode'], $this->modeData()['locked']]);
    }

    /** A folder inside a title is a part of it, so its dialog is not about the title. */
    public function testAFolderInsideATitleKeepsThePlainHeader(): void
    {
        $this->givenLiveFiles([]);
        $titlePath = '/media/tv/Show';
        $this->titleWithArt = $titlePath;
        $this->titlePathResolver = $this->createMock(TitlePathResolver::class);
        $this->titlePathResolver->expects(self::atLeastOnce())->method('isTitleOrBelowPath')->willReturn(true);
        $this->titlePathResolver->expects(self::atLeastOnce())->method('getTitlePath')->willReturn($titlePath);
        $this->rebuildController();

        $this->controller->moveDialogPartial($this->get(['folder_paths' => [$titlePath . '/Season 01']]));
        self::assertNull($this->renderedData()['art']);
        self::assertArrayNotHasKey('locked', $this->modeData());

        $this->controller->copyDialogPartial($this->get(['folder_paths' => [$titlePath]]));
        self::assertInstanceOf(ModalArt::class, $this->renderedData(1)['art']);
    }

    /** @return array<mixed> */
    private function modeData(int $index = 0): array
    {
        $modeData = $this->renderedData($index)['operationModeData'] ?? null;
        self::assertIsArray($modeData);

        return $modeData;
    }

    /** The concise toggle label follows the resolved Sonarr/Radarr product. */
    public function testTheAskBoxNamesTheConnection(): void
    {
        $this->givenFiles([
            8 => '/media/tv/A/ep.mkv',
            9 => '/media/tv/B/ep.mkv',
        ]);
        $context = self::createStub(ServarrContext::class);
        $context->method('getType')->willReturn('sonarr');
        $context->method('notifiesOnChanges')->willReturn(true);
        $this->servarrContextProcessor = $this->createMock(ServarrContextProcessor::class);
        $this->servarrContextProcessor->method('create')->willReturn($context);
        $this->rebuildController();

        $this->controller->moveDialogPartial($this->get(['file_ids' => ['8', '9']]));

        self::assertSame(
            ['enabled' => true, 'label' => 'Ask Connections to Rescan', 'reason' => '', 'names' => ['Sonarr']],
            $this->renderedData()['askConnectionsData'],
        );
    }

    public function testTheAskBoxNamesRadarrForAMoviePath(): void
    {
        $this->givenFile(7, '/media/movies/Movie/movie.mkv');
        $context = self::createStub(ServarrContext::class);
        $context->method('getType')->willReturn('radarr');
        $context->method('notifiesOnChanges')->willReturn(true);
        $this->servarrContextProcessor = $this->createMock(ServarrContextProcessor::class);
        $this->servarrContextProcessor->method('create')->willReturn($context);
        $this->rebuildController();

        $this->controller->moveDialogPartial($this->get(['file_ids' => ['7']]));

        self::assertSame(
            ['enabled' => true, 'label' => 'Ask Connections to Rescan', 'reason' => '', 'names' => ['Radarr']],
            $this->renderedData()['askConnectionsData'],
        );
    }

    public function testTheAskBoxIsDisabledForAnUncoveredPath(): void
    {
        $this->givenFile(7, '/media/manual/video.mkv');

        $this->controller->moveDialogPartial($this->get(['file_ids' => ['7']]));

        self::assertSame(
            [
                'enabled' => false,
                'label'   => 'Ask Connections to Rescan',
                // The dialog states the cause; a disabled box that explains nothing was the bug.
                'reason'  => 'No media manager connection has a root folder covering this selection. No media server covers this path.',
                'names'   => [],
            ],
            $this->renderedData()['askConnectionsData'],
        );
        self::assertFalse($this->renderedData()['askConnectionsDefaultChecked']);
    }

    /** An eligible connection starts checked regardless of unrelated settings. */
    public function testTheAskBoxStartsCheckedForAnEligibleConnection(): void
    {
        $context = self::createStub(ServarrContext::class);
        $context->method('getType')->willReturn('sonarr');
        $context->method('notifiesOnChanges')->willReturn(true);
        $this->servarrContextProcessor = $this->createMock(ServarrContextProcessor::class);
        $this->servarrContextProcessor->method('create')->willReturn($context);

        foreach ([true, false] as $configured) {
            $this->rendered = [];
            $this->config = self::createStub(Config::class);
            $this->config->method('settingBool')->willReturn($configured);
            $this->rebuildController();
            $this->givenFile(7, '/media/tv/Show/ep.mkv');

            $this->controller->moveDialogPartial($this->get(['file_ids' => ['7']]));

            self::assertTrue($this->renderedData()['askConnectionsDefaultChecked']);
        }
    }

    // ---------------------------------------------------------------------
    // Move (POST)
    // ---------------------------------------------------------------------

    public function testAMoveWithNoDestinationIsRejected(): void
    {
        $this->givenFile(7, '/media/tv/Show/ep.mkv');

        $this->controller->moveDialogPost($this->post(['file_ids' => ['7'], 'destination_path' => '   ']));

        self::assertSame(NameMark::fromStars('*Destination Path* is required.'), $this->renderedError());
        self::assertSame([], $this->launched);
    }

    public function testAMoveWithNoSelectionIsRejected(): void
    {
        $this->controller->moveDialogPost($this->post(['destination_path' => '/media/dest']));

        self::assertSame('No files or folders are selected.', $this->renderedError());
        self::assertSame([], $this->launched);
    }

    /**
     * A selection whose ids no longer resolve to live records produces no entries, and the
     * controller stops rather than launching a task with an empty plan.
     */
    public function testAMoveWhoseSelectionResolvesToNothingIsRejected(): void
    {
        $this->controller->moveDialogPost($this->post([
            'file_ids'         => ['404'],
            'destination_path' => '/media/dest',
        ]));

        self::assertSame('The library holds no file of this selection.', $this->renderedError());
        self::assertSame([], $this->launched);
    }

    /** The whole launch payload. This is what the move-files task executes. */
    public function testMovingFilesLaunchesTheWholePlan(): void
    {
        $this->givenFiles([7 => '/media/tv/Show/ep.mkv', 8 => '/media/tv/Show/ep2.mkv']);
        $this->captureLaunches();

        $response = $this->controller->moveDialogPost($this->post([
            'file_ids'             => ['7', '8'],
            'destination_path'     => '/media/dest',
            'ask_connections_to_rescan' => '1',
        ], host: 'media.example'));

        self::assertSame([[
            'task_key'        => TaskKeys::of(MoveFiles::class),
            'plan'           => [
                'version'         => 1,
                'destination_dir' => '/media/dest',
                'ask_connections_to_rescan' => true,
                'entries'         => [
                    [
                        'media_file_id' => 7,
                        'path' => '/media/tv/Show/ep.mkv',
                        'new_path' => '/media/dest/ep.mkv',
                    ],
                    [
                        'media_file_id' => 8,
                        'path' => '/media/tv/Show/ep2.mkv',
                        'new_path' => '/media/dest/ep2.mkv',
                    ],
                ],
                'prune_roots'     => [],
            ],
            'trigger_source' => 'manual',
        ]], $this->launched);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            '{"ctx:pathMoved":{"succeeded":2,"jobId":42,"destinationPath":"/media/dest"}}',
            $response->getHeaders()['HX-Trigger-After-Swap'] ?? '',
            'The header names the run alone, so it is one size for any selection.',
        );
        self::assertSame(
            ['succeeded' => 2, 'jobId' => 42, 'destinationPath' => '/media/dest', 'fileIds' => [7, 8], 'folderPaths' => []],
            self::triggerDetail($response, 'ctx:pathMoved', ['fileIds', 'folderPaths']),
        );
    }

    /**
     * An unchecked checkbox posts NOTHING, so absence on its own cannot mean "off".
     * The dialog therefore posts an always-present marker beside it, and only a
     * request carrying that marker may answer the question. Without this, any
     * caller unaware of the option (an older cached page, a script) would look
     * exactly like a deliberate uncheck and silently disable the safety check.
     */
    public function testARequestWithoutTheMarkerSendsNoFileUseOptionAndRidesTheSettingsDefault(): void
    {
        $this->givenFiles([7 => '/media/tv/Show/ep.mkv']);
        $this->captureLaunches();

        $this->controller->moveDialogPost($this->post([
            'file_ids'         => ['7'],
            'destination_path' => '/media/dest',
        ], host: 'media.example'));

        self::assertArrayNotHasKey(
            'options',
            $this->launched[0] ?? [],
            'no marker means no opinion — the run must fall through to tasks.default_check_file_use',
        );
    }

    public function testAnUncheckedCheckboxWithTheMarkerTurnsTheCheckOffForThatRun(): void
    {
        $this->givenFiles([7 => '/media/tv/Show/ep.mkv']);
        $this->captureLaunches();

        $this->controller->moveDialogPost($this->post([
            'file_ids'               => ['7'],
            'destination_path'       => '/media/dest',
            'check_file_use_present' => '1',
            // 'check_file_use' absent. Exactly what an unchecked box posts.
        ], host: 'media.example'));

        self::assertSame(['check_file_use' => false], $this->launched[0]['options'] ?? null);
    }

    public function testACheckedCheckboxSendsTheOptionOn(): void
    {
        $this->givenFiles([7 => '/media/tv/Show/ep.mkv']);
        $this->captureLaunches();

        $this->controller->moveDialogPost($this->post([
            'file_ids'               => ['7'],
            'destination_path'       => '/media/dest',
            'check_file_use_present' => '1',
            'check_file_use'         => '1',
        ], host: 'media.example'));

        self::assertSame(['check_file_use' => true], $this->launched[0]['options'] ?? null);
    }

    /**
     * A soft-deleted file must never reach the plan. The task would move a real file the
     * library considers gone.
     *
     * Added because a mutation SURVIVED: dropping `$file->deletedAt !== null` from
     * buildPlanEntries() broke no test. The soft-delete case was covered for the dialog
     * PREVIEW ({@see testASoftDeletedFileIsNotListedAsAffected}) and nowhere for the plan
     * itself, so the suite looked like it covered soft deletion and did not.
     */
    public function testASoftDeletedFileIsNeverPlannedForAMove(): void
    {
        $this->mediaFileRepository = $this->createMock(MediaFileRepository::class);
        $this->mediaFileScopeRepository = $this->scopeWithFiles([7 => '/media/tv/Show/ep7.mkv']);
        $this->rebuildController();
        $this->captureLaunches();

        $this->controller->moveDialogPost($this->post([
            'file_ids'         => ['7', '8'],
            'destination_path' => '/media/dest',
        ]));

        self::assertSame([7], array_column($this->launchedEntries(), 'media_file_id'));
    }

    /** The same guard, on the copy path. It shares buildPlanEntries(). */
    public function testASoftDeletedFileIsNeverPlannedForACopy(): void
    {
        $this->mediaFileRepository = $this->createMock(MediaFileRepository::class);
        $this->mediaFileScopeRepository = $this->scopeWithFiles([]);
        $this->rebuildController();
        $this->captureLaunches();

        $this->controller->copyDialogPost($this->post([
            'file_ids'         => ['8'],
            'destination_path' => '/media/dest',
        ]));

        self::assertSame([], $this->launched, 'Nothing resolved, so nothing was launched.');
    }

    /** A record with an empty file_path is not a movable target either. */
    public function testAFileWithNoPathIsNeverPlanned(): void
    {
        $this->mediaFileRepository = $this->createMock(MediaFileRepository::class);
        $this->mediaFileScopeRepository = $this->scopeWithFiles([9 => '']);
        $this->mediaFileRepository->method('findFileById')->willReturn(
            FileLookup::found(MediaFile::fromRow(['id' => 9, 'file_path' => '', 'filename' => '', 'deleted_at' => null])),
        );
        $this->rebuildController();
        $this->captureLaunches();

        $this->controller->moveDialogPost($this->post([
            'file_ids'         => ['9'],
            'destination_path' => '/media/dest',
        ]));

        self::assertSame([], $this->launched);
    }

    /** Unresolvable ids are dropped from the plan; the rest still move. */
    public function testAPartiallyResolvableMoveLaunchesOnlyTheResolvedEntries(): void
    {
        $this->givenFiles([7 => '/media/tv/Show/ep.mkv']);
        $this->captureLaunches();

        $this->controller->moveDialogPost($this->post([
            'file_ids'         => ['7', '404'],
            'destination_path' => '/media/dest',
        ]));

        self::assertSame(
            [[
                'media_file_id' => 7,
                'path' => '/media/tv/Show/ep.mkv',
                'new_path' => '/media/dest/ep.mkv',
            ]],
            $this->launchedEntries(),
        );
    }

    /**
     * The move trigger counts plan ENTRIES, matching the copy trigger
     * ({@see testCopyingReportsTheEntryCountRatherThanTheSelectionCount}).
     *
     * It used to report the size of the SELECTION, so two ids of which one resolved still
     * said "2". And a folder counted as 1 however many files it expanded into. Neither
     * count is a completion: the task is async and only just launched, which is why the
     * front-end words this as work in progress rather than work done.
     */
    public function testMovingReportsTheEntryCountRatherThanTheSelectionCount(): void
    {
        $this->givenFiles([7 => '/media/tv/Show/ep.mkv']);

        $response = $this->controller->moveDialogPost($this->post([
            'file_ids'         => ['7', '404'],
            'destination_path' => '/media/dest',
        ]));

        self::assertStringContainsString('"succeeded":1', $response->getHeaders()['HX-Trigger-After-Swap'] ?? '');
    }

    /**
     * A FOLDER CANNOT BE PLACED INSIDE ITSELF, AND NO COLLISION TEST CAN SEE THAT.
     *
     * Moving `/media/tv/Show` into `/media/tv/Show/S01` builds entries
     * `Show/a.mkv to Show/S01/Show/a.mkv`: source and target differ, no two entries share a
     * target, and nothing exists at the target yet. So every check in
     * `destinationCollisionMessage()` passes and the move proceeds, burying the folder inside
     * its own subtree and leaving `prune_roots` pointing at a tree that is no longer empty.
     *
     * Reachable by typing the destination, and trivially reachable by dragging now that a row
     * can be dropped on a folder in another window. Explorer refuses it outright.
     */
    public function testAFolderCannotBeMovedInsideItself(): void
    {
        $this->givenLiveFiles([
            ['id' => 11, 'file_path' => '/media/tv/Show/a.mkv'],
            ['id' => 12, 'file_path' => '/media/tv/Show/S01/ep.mkv'],
        ]);

        $this->controller->moveDialogPost($this->post([
            'folder_paths'     => ['/media/tv/Show'],
            'destination_path' => '/media/tv/Show/S01',
            'operation_mode'   => 'folders',
        ]));

        self::assertStringContainsString('cannot be placed inside itself', $this->renderedError());
        self::assertSame([], $this->launched);
    }

    /** The destination being the folder itself is the same nonsense: it would land at Show/Show. */
    public function testAFolderCannotBeMovedOntoItself(): void
    {
        $this->givenLiveFiles([['id' => 11, 'file_path' => '/media/tv/Show/a.mkv']]);

        $this->controller->moveDialogPost($this->post([
            'folder_paths'     => ['/media/tv/Show'],
            'destination_path' => '/media/tv/Show',
            'operation_mode'   => 'folders',
        ]));

        self::assertStringContainsString('cannot be placed inside itself', $this->renderedError());
        self::assertSame([], $this->launched);
    }

    /** The copy is refused for the same reason: it would write a copy inside what it is reading. */
    public function testAFolderCannotBeCopiedInsideItself(): void
    {
        $this->givenLiveFiles([['id' => 11, 'file_path' => '/media/tv/Show/a.mkv']]);

        $this->controller->copyDialogPost($this->post([
            'folder_paths'     => ['/media/tv/Show'],
            'destination_path' => '/media/tv/Show/S01',
            'operation_mode'   => 'folders',
        ]));

        self::assertStringContainsString('cannot be placed inside itself', $this->renderedError());
        self::assertSame([], $this->launched);
    }

    /**
     * FILES MODE IS NOT REFUSED, and must not be. There the folders are containers being
     * READ for the files they hold, not things being moved. So flattening `Show`'s files into
     * `Show/S01` is an ordinary operation the user may well have meant, and the collision check
     * is the right authority over it.
     */
    public function testFilesModeStillMovesAFoldersFilesIntoASubfolderOfIt(): void
    {
        $this->givenLiveFiles([['id' => 11, 'file_path' => '/media/tv/Show/a.mkv']]);
        $this->captureLaunches();

        $this->controller->moveDialogPost($this->post([
            'folder_paths'     => ['/media/tv/Show'],
            'destination_path' => '/media/tv/Show/S01',
            'operation_mode'   => 'files',
        ]));

        self::assertCount(1, $this->launched, 'files mode must not inherit the folder refusal');
    }

    /** A folder counts once per live file it expands into, not once for itself. */
    public function testMovingAFolderCountsItsFilesRatherThanTheFolder(): void
    {
        $this->givenLiveFiles([
            ['id' => 11, 'file_path' => '/media/tv/Show/a.mkv'],
            ['id' => 12, 'file_path' => '/media/tv/Show/b.mkv'],
            ['id' => 13, 'file_path' => '/media/tv/Show/c.mkv'],
        ]);

        $response = $this->controller->moveDialogPost($this->post([
            'folder_paths'     => ['/media/tv/Show'],
            'destination_path' => '/media/dest',
        ]));

        self::assertStringContainsString('"succeeded":3', $response->getHeaders()['HX-Trigger-After-Swap'] ?? '');
    }

    /**
     * There is no `failed` in the payload.
     *
     * It was there, both callers passed a hardcoded 0, and the front-end carried an
     * unreachable branch formatting a failure count that could never arrive. Dead state
     * across the PHP/JS boundary, the same shape as the subcleaner reporting removed in
     * c1eb1e14.
     */
    public function testTheLaunchEventCarriesNoFailureCount(): void
    {
        $this->givenFiles([7 => '/media/tv/Show/ep.mkv']);

        $response = $this->controller->moveDialogPost($this->post([
            'file_ids'         => ['7'],
            'destination_path' => '/media/dest',
        ]));

        self::assertStringNotContainsString('failed', $response->getHeaders()['HX-Trigger-After-Swap'] ?? '');
    }

    /** A folder expands to per-file entries that preserve its subtree, and is pruned after. */
    public function testMovingAFolderExpandsItToPerFileEntriesAndPrunesTheSource(): void
    {
        $this->givenLiveFiles([
            ['id' => 11, 'file_path' => '/media/tv/Show/S01/ep.mkv'],
            ['id' => 12, 'file_path' => '/media/tv/Show/poster.jpg'],
        ]);
        $this->captureLaunches();

        $this->controller->moveDialogPost($this->post([
            'folder_paths'     => ['/media/tv/Show'],
            'destination_path' => '/media/dest',
        ]));

        self::assertSame([
            ['media_file_id' => 11, 'path' => '/media/tv/Show/S01/ep.mkv', 'new_path' => '/media/dest/Show/S01/ep.mkv'],
            ['media_file_id' => 12, 'path' => '/media/tv/Show/poster.jpg', 'new_path' => '/media/dest/Show/poster.jpg'],
        ], $this->launchedEntries(), 'The S01 subtree survives the move.');

        self::assertSame(['/media/tv/Show'], $this->launchedPlan()['prune_roots'] ?? null);
    }

    public function testFilesModeFlattensASelectedFolderIntoIndividualFiles(): void
    {
        $this->givenLiveFiles([
            ['id' => 11, 'file_path' => '/media/tv/Show/Season 01/episode.mkv'],
            ['id' => 12, 'file_path' => '/media/tv/Show/extras/trailer.mkv'],
        ]);
        $this->captureLaunches();

        $this->controller->moveDialogPost($this->post([
            'folder_paths'     => ['/media/tv/Show'],
            'destination_path' => '/media/loose',
            'operation_mode'   => 'files',
        ]));

        self::assertSame([
            '/media/loose/episode.mkv',
            '/media/loose/trailer.mkv',
        ], array_column($this->launchedEntries(), 'new_path'));
        self::assertSame(['/media/tv/Show'], $this->launchedPlan()['prune_roots'] ?? null);
    }

    public function testSparseMixedSelectionDisablesFolderAndTitleModes(): void
    {
        $this->givenFile(7, '/media/tv/Loose/episode.mkv');
        $this->givenLiveFiles([
            ['id' => 11, 'file_path' => '/media/tv/Show/episode.mkv'],
        ]);

        $this->controller->moveDialogPartial($this->get([
            'file_ids' => ['7'],
            'folder_paths' => ['/media/tv/Show'],
            'operation_mode' => 'files',
        ]));

        $modeData = $this->renderedData()['operationModeData'] ?? null;
        self::assertIsArray($modeData);
        $options = $modeData['options'] ?? null;
        self::assertIsArray($options);
        self::assertSame('files', $modeData['mode']);
        self::assertSame(
            ['files' => true, 'folders' => false, 'titles' => false],
            array_column($options, 'enabled', 'value'),
        );
        $reasons = array_column($options, 'reason', 'value');
        $foldersReason = $reasons['folders'] ?? null;
        self::assertIsString($foldersReason);
        // The loose file's folder is in no title, so a folder would take other titles too.
        self::assertStringContainsString(
            'sits above a title folder',
            $foldersReason,
        );
    }

    public function testFilesModeRejectsTwoSourcesWithTheSameDestinationName(): void
    {
        $this->givenFiles([
            7 => '/media/tv/Show A/episode.mkv',
            8 => '/media/tv/Show B/episode.mkv',
        ]);

        $this->controller->moveDialogPost($this->post([
            'file_ids' => ['7', '8'],
            'destination_path' => '/media/combined',
            'operation_mode' => 'files',
        ]));

        self::assertSame(
            "Cannot continue: multiple selected files would use the same destination path:\nepisode.mkv",
            $this->renderedError(),
        );
        self::assertSame([], $this->launched);
    }

    public function testMoveRejectsAnExistingDestinationBeforeLaunching(): void
    {
        $destination = $this->tempDir . DIRECTORY_SEPARATOR . 'episode.mkv';
        file_put_contents($destination, 'occupied');
        try {
            $this->givenFile(7, '/media/tv/Show/episode.mkv');

            $this->controller->moveDialogPost($this->post([
                'file_ids' => ['7'],
                'destination_path' => $this->tempDir,
                'operation_mode' => 'files',
            ]));

            self::assertSame(
                "Cannot continue: destination files already exist:\nepisode.mkv",
                $this->renderedError(),
            );
            self::assertSame([], $this->launched);
        } finally {
            unlink($destination);
        }
    }

    public function testSelectedFolderScopeMovesOnlyTheSeasonThatWasClicked(): void
    {
        $seasonPath = '/media/Series/ANIME/Akane-banashi (2026)/Season 01';
        $this->givenLiveFiles([
            ['id' => 11, 'file_path' => $seasonPath . '/episode.mkv'],
        ]);
        // The selected scope moves the clicked folder verbatim, so the title resolver is
        // never consulted here. Unlike the 'title' scope below.
        $this->captureLaunches();

        $this->controller->moveDialogPost($this->post([
            'folder_paths'     => [$seasonPath],
            'destination_path' => '/media/Series/Other title',
            'move_scope'       => 'selected',
        ]));

        self::assertSame([$seasonPath], $this->launchedPlan()['prune_roots'] ?? null);
        self::assertSame(
            '/media/Series/Other title/Season 01/episode.mkv',
            $this->launchedEntryField(0, 'new_path'),
        );
    }

    public function testEntireTitleScopePromotesASeasonSelectionOnTheServer(): void
    {
        $titlePath = '/media/Series/ANIME/Akane-banashi (2026)';
        $seasonPath = $titlePath . '/Season 01';
        $this->givenFolderFiles([
            $titlePath => [
                ['id' => 11, 'file_path' => $seasonPath . '/episode.mkv'],
                ['id' => 12, 'file_path' => $titlePath . '/Season 02/episode.mkv'],
            ],
        ]);
        $this->titlePathResolver = $this->createMock(TitlePathResolver::class);
        $this->titlePathResolver->expects(self::atLeastOnce())->method('isTitleOrBelowPath')->with($seasonPath)->willReturn(true);
        $this->titlePathResolver->expects(self::atLeastOnce())->method('getTitlePath')->with($seasonPath)->willReturn($titlePath);
        $this->captureLaunches();

        $this->controller->moveDialogPost($this->post([
            'folder_paths'         => [$seasonPath],
            'destination_path'     => '/media/Series/ANIME-DUB',
            'move_scope'           => 'title',
            'ask_connections_to_rescan' => '1',
        ]));

        self::assertSame([$titlePath], $this->launchedPlan()['prune_roots'] ?? null);
        self::assertSame([
            '/media/Series/ANIME-DUB/Akane-banashi (2026)/Season 01/episode.mkv',
            '/media/Series/ANIME-DUB/Akane-banashi (2026)/Season 02/episode.mkv',
        ], array_column($this->launchedEntries(), 'new_path'));
        self::assertTrue($this->launchedPlan()['ask_connections_to_rescan'] ?? false);
    }

    public function testTitleModePromotesSeveralSelectedFoldersAcrossTitles(): void
    {
        $titleA = '/media/Series/Title A';
        $titleB = '/media/Series/Title B';
        $seasonA = $titleA . '/Season 01';
        $seasonB = $titleB . '/Season 02';
        $this->givenFolderFiles([
            $titleA => [['id' => 11, 'file_path' => $seasonA . '/a.mkv']],
            $titleB => [['id' => 12, 'file_path' => $seasonB . '/b.mkv']],
        ]);
        $this->titlePathResolver = $this->createMock(TitlePathResolver::class);
        $this->titlePathResolver->method('isTitleOrBelowPath')->willReturn(true);
        $this->titlePathResolver->method('getTitlePath')->willReturnCallback(
            static fn(string $path): string => str_starts_with($path, $titleA) ? $titleA : $titleB,
        );
        $this->captureLaunches();

        $this->controller->moveDialogPost($this->post([
            'folder_paths' => [$seasonA, $seasonB],
            'destination_path' => '/media/Archive',
            'operation_mode' => 'titles',
        ]));

        self::assertSame([$titleA, $titleB], $this->launchedPlan()['prune_roots'] ?? null);
        self::assertSame([
            '/media/Archive/Title A/Season 01/a.mkv',
            '/media/Archive/Title B/Season 02/b.mkv',
        ], array_column($this->launchedEntries(), 'new_path'));
    }

    public function testEntireTitleScopeIsRejectedForAMixedSelection(): void
    {
        $this->givenFile(7, '/media/Series/ANIME/Akane-banashi (2026)/Season 01/episode.mkv');
        $this->givenLiveFiles([]);

        $this->controller->moveDialogPost($this->post([
            'file_ids'         => ['7'],
            'folder_paths'     => ['/media/Series/ANIME/Akane-banashi (2026)/Season 01'],
            'destination_path' => '/media/Series/ANIME-DUB',
            'move_scope'       => 'title',
        ]));

        self::assertSame('Titles works on a selection of folders alone.', $this->renderedError());
        self::assertSame([], $this->launched);
    }

    /**
     * A new path is joined with `/` on every host. Joined with `DIRECTORY_SEPARATOR` it read
     * '/media/dest\Show\S01\ep.mkv' on Windows, a spelling no stored path has.
     */
    public function testAFolderMoveJoinsNewPathsWithTheCanonicalSeparator(): void
    {
        $this->givenLiveFiles([
            ['id' => 11, 'file_path' => '/media/tv/Show/S01/ep.mkv'],
        ]);
        $this->captureLaunches();

        $this->controller->moveDialogPost($this->post([
            'folder_paths'     => ['/media/tv/Show'],
            'destination_path' => '/media/dest',
        ]));

        $newPath = $this->launchedEntryField(0, 'new_path');
        self::assertSame('/media/dest/Show/S01/ep.mkv', $newPath);
    }

    /** A trailing separator on the selected folder must not double up in the new path. */
    public function testAFolderPathWithATrailingSeparatorStillResolvesItsName(): void
    {
        $this->givenLiveFiles([
            ['id' => 11, 'file_path' => '/media/tv/Show/ep.mkv'],
        ]);
        $this->captureLaunches();

        $this->controller->moveDialogPost($this->post([
            'folder_paths'     => ['/media/tv/Show/'],
            'destination_path' => '/media/dest/',
        ]));

        self::assertSame(
            '/media/dest/Show/ep.mkv',
            $this->launchedEntryField(0, 'new_path'),
        );
    }

    /**
     * Defensive branch: a file the repository returned that is not under the folder is kept
     * flat in the destination rather than silently dropped.
     */
    public function testAFileOutsideTheSelectedFolderIsKeptFlatRatherThanDropped(): void
    {
        $this->givenLiveFiles([
            ['id' => 11, 'file_path' => '/elsewhere/stray.mkv'],
        ]);
        $this->captureLaunches();

        $this->controller->moveDialogPost($this->post([
            'folder_paths'     => ['/media/tv/Show'],
            'destination_path' => '/media/dest',
        ]));

        self::assertSame(
            '/media/dest/Show/stray.mkv',
            $this->launchedEntryField(0, 'new_path'),
        );
    }

    /** Rows with no usable id or path are skipped rather than planned as garbage. */
    public function testFolderRowsWithoutAnIdOrPathAreSkipped(): void
    {
        $this->givenLiveFiles([
            ['id' => 0, 'file_path' => '/media/tv/Show/no-id.mkv'],
            ['id' => 13, 'file_path' => ''],
            ['id' => 14, 'file_path' => '/media/tv/Show/ok.mkv'],
        ]);
        $this->captureLaunches();

        $this->controller->moveDialogPost($this->post([
            'folder_paths'     => ['/media/tv/Show'],
            'destination_path' => '/media/dest',
        ]));

        self::assertSame([14], array_column($this->launchedEntries(), 'media_file_id'));
    }

    /** A failed launch re-renders the dialog carrying the engine's own message. */
    public function testAFailedLaunchIsReportedInTheDialogRatherThanSwallowed(): void
    {
        $this->givenFile(7, '/media/tv/Show/ep.mkv');
        $this->taskHandler = self::createStub(TaskHandler::class);
        $this->taskHandler->method('launch')->willReturn(
            Result::runtimeFailure('Queue is full.')->withCategory('TaskHandler'),
        );
        $this->rebuildController();

        $response = $this->controller->moveDialogPost($this->post([
            'file_ids'         => ['7'],
            'destination_path' => '/media/dest',
        ]));

        self::assertSame('Queue is full.', $this->renderedError());
        self::assertArrayNotHasKey('HX-Trigger-After-Swap', $response->getHeaders(), 'A failure is not a success event.');
    }

    /**
     * A no-op launch is treated as a failure too. IsFailureOrNoOp(). A queued duplicate
     * reports "nothing to do", and firing the success event then would tell the UI files had
     * moved when none had.
     */
    public function testANoOpLaunchIsReportedRatherThanCelebrated(): void
    {
        $this->givenFile(7, '/media/tv/Show/ep.mkv');
        $this->taskHandler = self::createStub(TaskHandler::class);
        $this->taskHandler->method('launch')->willReturn(Result::noOp('Already queued.')->withCategory('TaskHandler'));
        $this->rebuildController();

        $response = $this->controller->moveDialogPost($this->post([
            'file_ids'         => ['7'],
            'destination_path' => '/media/dest',
        ]));

        self::assertSame('Already queued.', $this->renderedError());
        self::assertArrayNotHasKey('HX-Trigger-After-Swap', $response->getHeaders());
    }

    // ---------------------------------------------------------------------
    // Copy (POST)
    // ---------------------------------------------------------------------

    /** A copy never removes the source, so its plan carries no prune roots at all. */
    public function testCopyingAFolderPlansNoPruneRoots(): void
    {
        $this->givenLiveFiles([
            ['id' => 11, 'file_path' => '/media/tv/Show/ep.mkv'],
        ]);
        $this->captureLaunches();

        $this->controller->copyDialogPost($this->post([
            'folder_paths'     => ['/media/tv/Show'],
            'destination_path' => '/media/dest',
        ]));

        self::assertSame(TaskKeys::of(CopyFiles::class), $this->launched[0]['task_key']);
        self::assertArrayNotHasKey('prune_roots', $this->launchedPlan(), 'A copy must never prune the source.');
    }

    public function testCopyingFilesLaunchesTheWholePlan(): void
    {
        $this->givenFiles([7 => '/media/tv/Show/ep.mkv']);
        $this->captureLaunches();

        $this->controller->copyDialogPost($this->post([
            'file_ids'             => ['7'],
            'destination_path'     => '/media/dest',
            'ask_connections_to_rescan' => '0',
        ], host: 'media.example'));

        self::assertSame([[
            'task_key'        => TaskKeys::of(CopyFiles::class),
            'plan'           => [
                'version'         => 1,
                'destination_dir' => '/media/dest',
                'ask_connections_to_rescan' => false,
                'entries'         => [[
                    'media_file_id' => 7,
                    'path' => '/media/tv/Show/ep.mkv',
                    'new_path' => '/media/dest/ep.mkv',
                ]],
            ],
            'trigger_source' => 'manual',
        ]], $this->launched);
    }

    public function testCopyFilesModeFlattensSelectedFolderContents(): void
    {
        $this->givenLiveFiles([
            ['id' => 11, 'file_path' => '/media/tv/Show/Season 01/episode.mkv'],
            ['id' => 12, 'file_path' => '/media/tv/Show/extras/trailer.mkv'],
        ]);
        $this->captureLaunches();

        $this->controller->copyDialogPost($this->post([
            'folder_paths'     => ['/media/tv/Show'],
            'destination_path' => '/media/loose',
            'operation_mode'   => 'files',
        ]));

        self::assertSame([
            '/media/loose/episode.mkv',
            '/media/loose/trailer.mkv',
        ], array_column($this->launchedEntries(), 'new_path'));
        self::assertArrayNotHasKey('prune_roots', $this->launchedPlan());
    }

    /** Characterization. The counterpart to the move handler's selection count. */
    public function testCopyingReportsTheEntryCountRatherThanTheSelectionCount(): void
    {
        $this->givenFiles([7 => '/media/tv/Show/ep.mkv']);

        $response = $this->controller->copyDialogPost($this->post([
            'file_ids'         => ['7', '404'],
            'destination_path' => '/media/dest',
        ]));

        self::assertSame(
            '{"ctx:pathCopied":{"succeeded":1}}',
            $response->getHeaders()['HX-Trigger-After-Swap'] ?? '',
            'One of the two selected ids resolved.',
        );
    }

    // ---------------------------------------------------------------------
    // Rename dialog partial (GET)
    // ---------------------------------------------------------------------

    public function testTheRenameDialogRejectsAnEmptyFolderPath(): void
    {
        $response = $this->controller->renameDialogPartial($this->get(['kind' => 'folder', 'folder_path' => '  ']));

        self::assertStringContainsString('Invalid folder path.', $response->getBody());
        self::assertSame([], $this->rendered);
    }

    public function testTheRenameDialogRejectsANonPositiveFileId(): void
    {
        $response = $this->controller->renameDialogPartial($this->get(['kind' => 'file', 'file_id' => '0']));

        self::assertStringContainsString('Invalid file ID.', $response->getBody());
        self::assertSame([], $this->rendered);
    }

    /**
     * A file read the database did not answer is not a file the library lost, so Rename says the
     * database did not answer, offers nothing to run, and the post launches nothing.
     */
    public function testARenameWhoseFileReadFailsSaysTheDatabaseDidNotAnswer(): void
    {
        $unreadable = $this->unreadableMediaFiles($this->createTemporaryDirectory('unreadable'));
        $this->mediaFileRepository->method('findFileById')->willReturnCallback(static fn(int $id): mixed => $unreadable->findFileById($id));

        $dialog = $this->controller->renameDialogPartial($this->get(['kind' => 'file', 'file_id' => '7']));
        $post = $this->controller->renameDialogPost($this->post(['kind' => 'file', 'file_id' => '7', 'new_name' => 'new.mkv']));

        self::assertSame(
            [true, true, [], []],
            [str_contains($dialog->getBody(), PathActionPlanBuilder::DATABASE_SILENT), str_contains($post->getBody(), PathActionPlanBuilder::DATABASE_SILENT), $this->rendered, $this->launched],
        );
    }

    public function testTheRenameDialogRejectsAnUnknownFile(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(null));
        $response = $this->controller->renameDialogPartial($this->get(['kind' => 'file', 'file_id' => '404']));

        self::assertStringContainsString('File not found.', $response->getBody());
    }

    public function testTheRenameDialogRejectsASoftDeletedFile(): void
    {
        $this->givenFile(7, '/media/tv/Show/ep.mkv', deletedAt: '2026-07-01 00:00:00');

        $response = $this->controller->renameDialogPartial($this->get(['kind' => 'file', 'file_id' => '7']));

        self::assertStringContainsString('File not found.', $response->getBody());
    }

    /** Anything that is not the literal 'folder' is treated as a file rename. */
    public function testAnUnrecognizedRenameKindFallsBackToFile(): void
    {
        $response = $this->controller->renameDialogPartial($this->get(['kind' => 'something-else']));

        self::assertStringContainsString('Invalid file ID.', $response->getBody(), 'It took the file branch.');
    }

    public function testTheRenameDialogPrefillsTheCurrentFilename(): void
    {
        $this->givenFile(7, '/media/tv/Show/ep.mkv', filename: 'ep.mkv');

        $this->controller->renameDialogPartial($this->get(['kind' => 'file', 'file_id' => '7']));

        self::assertSame('partials/ctx-dialog-path-rename.php', $this->rendered[0]['template']);
        self::assertSame('ep.mkv', $this->renderedData()['currentName']);
        self::assertSame('file', $this->renderedData()['kind']);
        self::assertSame(7, $this->renderedData()['fileId']);
    }

    /** A record with a blank filename column falls back to the basename of its path. */
    public function testABlankFilenameColumnFallsBackToThePathBasename(): void
    {
        $this->givenFile(7, '/media/tv/Show/ep.mkv', filename: '');

        $this->controller->renameDialogPartial($this->get(['kind' => 'file', 'file_id' => '7']));

        self::assertSame('ep.mkv', $this->renderedData()['currentName']);
    }

    // ---------------------------------------------------------------------
    // Rename (POST)
    // ---------------------------------------------------------------------

    /** The filesystem answers this one, so the path deliberately does not exist. */
    public function testRenamingAFolderThatIsNotOnDiskIsRejected(): void
    {
        $this->controller->renameDialogPost($this->post([
            'kind'        => 'folder',
            'folder_path' => $this->tempDir . DIRECTORY_SEPARATOR . 'no-such-folder',
            'new_name'    => 'New',
        ]));

        self::assertSame('Folder not found.', $this->renderedError());
        self::assertSame([], $this->launched);
    }

    /** A folder on a share that gives no answer is refused at once, and nothing is renamed. */
    public function testRenamingAFolderOnASilentShareIsRejectedWithoutWaiting(): void
    {
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $this->controller = ($this->buildController)(\Tests\Support\Files\ProbeGuardFactory::silentShare('//nas/media', $disk));

        $this->controller->renameDialogPost($this->post([
            'kind'        => 'folder',
            'folder_path' => '//nas/media/Show',
            'new_name'    => 'New',
        ]));

        self::assertSame('The drive that holds this folder is not answering.', $this->renderedError());
        self::assertSame([], $this->launched);
        self::assertSame(['//nas/media'], $disk->asked, 'The share is asked from a child, never in this process.');
    }

    public function testRenamingAFolderWithNoPathIsRejected(): void
    {
        $this->controller->renameDialogPost($this->post(['kind' => 'folder', 'new_name' => 'New']));

        self::assertSame('Folder path is required.', $this->renderedError());
    }

    /** Renaming to the current name is a no-op: an empty 200 that swaps nothing in. */
    public function testRenamingAFolderToItsCurrentNameDoesNothing(): void
    {
        $response = $this->controller->renameDialogPost($this->post([
            'kind'        => 'folder',
            'folder_path' => $this->tempDir,
            'new_name'    => basename($this->tempDir),
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', $response->getBody());
        self::assertSame([], $this->launched);
        self::assertSame([], $this->rendered, 'Not even the dialog is re-rendered.');
    }

    /** A new name is a bare folder name. Never a path, and never a traversal. */
    public function testAFolderCannotBeRenamedIntoAnotherDirectory(): void
    {
        // On Linux and macOS a backslash is part of a name, so only Windows refuses one.
        foreach (['sub/dir', ...(DIRECTORY_SEPARATOR === '\\' ? ['sub\\dir'] : []), '.', '..', ''] as $badName) {
            $this->rendered = [];
            $this->controller->renameDialogPost($this->post([
                'kind'        => 'folder',
                'folder_path' => $this->tempDir,
                'new_name'    => $badName,
            ]));

            self::assertSame(
                NameMark::fromStars('*New Name* must be a bare folder name, with no slashes, and not "." or "..".'),
                $this->renderedError(),
                'Rejected name: ' . var_export($badName, true),
            );
            self::assertSame([], $this->launched);
        }
    }

    public function testRenamingAFolderWithNoTrackedFilesIsRejected(): void
    {
        $this->givenLiveFiles([]);
        $this->controller->renameDialogPost($this->post([
            'kind'        => 'folder',
            'folder_path' => $this->tempDir,
            'new_name'    => 'Renamed',
        ]));

        self::assertSame('The library holds no file in this folder, so there is nothing to rename.', $this->renderedError());
        self::assertSame([], $this->launched);
    }

    /**
     * A folder rename is a move into a same-parent, renamed directory. So it launches
     * move-files, not rename-files, and prunes the old folder afterwards.
     */
    public function testRenamingAFolderLaunchesAMoveIntoTheRenamedDirectory(): void
    {
        $this->givenLiveFiles([
            ['id' => 11, 'file_path' => $this->tempDir . DIRECTORY_SEPARATOR . 'ep.mkv'],
        ]);
        $this->captureLaunches();

        $response = $this->controller->renameDialogPost($this->post([
            'kind'        => 'folder',
            'folder_path' => $this->tempDir,
            'new_name'    => 'Renamed',
        ], host: 'media.example'));

        $expectedNew = PathNormalizer::join(dirname($this->tempDir), 'Renamed');
        self::assertSame([[
            'task_key'        => TaskKeys::of(MoveFiles::class),
            'plan'           => [
                'version'         => 1,
                'destination_dir' => dirname($this->tempDir),
                'ask_connections_to_rescan' => false,
                'entries'         => [[
                    'media_file_id' => 11,
                    'path'          => $this->tempDir . DIRECTORY_SEPARATOR . 'ep.mkv',
                    'new_path'      => $expectedNew . '/ep.mkv',
                ]],
                'prune_roots'     => [$this->tempDir],
            ],
            'trigger_source' => 'manual',
        ]], $this->launched);

        self::assertSame(
            '{"ctx:pathRenamed":{"taskKey":"' . TaskKeys::of(MoveFiles::class) . '","jobId":42,"kind":"folder","fileId":null,"folderPath":"' . str_replace('\\', '\\\\', $this->tempDir) . '","newName":"Renamed"}}',
            $response->getHeaders()['HX-Trigger-After-Swap'] ?? '',
        );
    }

    /**
     * A folder read that fails is not a folder with no file. Each folder dialog says the database
     * did not answer, opens nothing with a button, and launches nothing, where it once said the
     * library holds no file there and Rename refused.
     */
    public function testAFailedFolderReadSaysTheDatabaseDidNotAnswer(): void
    {
        $this->mediaFileScopeRepository->method('summarizeLiveFilesByFolderPaths')
            ->willReturn(Result::databaseFailure('database is locked'));
        $this->mediaFileScopeRepository->method('streamLiveFilesByFolderPaths')->willReturn(false);
        $folder = $this->tempDir;
        $post = ['folder_paths' => [$folder], 'destination_path' => '/media/elsewhere', 'operation_mode' => 'folders'];

        foreach ([
            'move dialog' => $this->controller->moveDialogPartial($this->get(['folder_paths' => [$folder]])),
            'copy dialog' => $this->controller->copyDialogPartial($this->get(['folder_paths' => [$folder]])),
            'move' => $this->controller->moveDialogPost($this->post($post)),
            'copy' => $this->controller->copyDialogPost($this->post($post)),
            'rename dialog' => $this->controller->renameDialogPartial($this->get(['kind' => 'folder', 'folder_path' => $folder])),
            'rename' => $this->controller->renameDialogPost($this->post(['kind' => 'folder', 'folder_path' => $folder, 'new_name' => 'Renamed'])),
        ] as $action => $response) {
            self::assertStringContainsString(PathActionPlanBuilder::DATABASE_SILENT, $response->getBody(), $action);
            self::assertStringNotContainsString('holds no file', $response->getBody(), $action);
        }
        self::assertSame([], $this->rendered);
        self::assertSame([], $this->launched);
    }

    /**
     * Move and Copy open on the first mode that can run, as Delete does. A folder whose own files
     * are not in the library opens on Titles when its title holds files, rather than on Folders,
     * which is off.
     */
    public function testMoveAndCopyOpenOnTheFirstModeThatCanRun(): void
    {
        $titlePath = '/media/tv/Show';
        $this->titlePathResolver = $this->createMock(TitlePathResolver::class);
        $this->titlePathResolver->method('isTitleOrBelowPath')->willReturn(true);
        $this->titlePathResolver->method('getTitlePath')->willReturn($titlePath);
        $this->rebuildController();
        $this->givenFolderFiles([$titlePath => [['id' => 11, 'file_path' => $titlePath . '/Season 01/ep.mkv']]]);

        $this->controller->moveDialogPartial($this->get(['folder_paths' => [$titlePath . '/Extras']]));
        $this->controller->copyDialogPartial($this->get(['folder_paths' => [$titlePath . '/Extras'], 'operation_mode' => 'folders']));

        foreach ([0, 1] as $index) {
            self::assertSame('titles', $this->modeData($index)['mode']);
            self::assertSame([false, false, true], array_column((array) $this->modeData($index)['options'], 'enabled'));
        }
    }

    /** A folder with no file of the library has nothing to rename, so no dialog opens with a button for it. */
    public function testTheRenameDialogRefusesAFolderWithNoLibraryFile(): void
    {
        $this->givenLiveFiles([]);
        $response = $this->controller->renameDialogPartial($this->get(['kind' => 'folder', 'folder_path' => '/media/tv/Show (2020)/Extras']));

        self::assertSame([], $this->rendered);
        self::assertStringContainsString('The library holds no file in this folder, so there is nothing to rename.', $response->getBody());
    }

    /** The hidden field names a folder on disk, which may end in a space, so the dialog keeps it as given. */
    public function testTheRenameDialogKeepsAFolderPathThatEndsInASpace(): void
    {
        $this->givenLiveFiles([['id' => 11, 'file_path' => '/media/tv/Show (2020) /ep.mkv']]);
        $this->controller->renameDialogPartial($this->get(['kind' => 'folder', 'folder_path' => '/media/tv/Show (2020) ']));

        $data = $this->rendered[0]['data'];
        self::assertSame(['/media/tv/Show (2020) ', 'Show (2020) '], [$data['folderPath'] ?? null, $data['currentName'] ?? null]);
    }

    /** A folder whose name ends in a space is renamed through the dialog, not refused as missing. */
    public function testAFolderWhoseNameEndsInASpaceIsRenamed(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Windows drops a trailing space from a folder name, so it cannot hold this folder.');
        }
        $folder = $this->tempDir . '/Show (2020) ';
        mkdir($folder);
        $this->givenLiveFiles([['id' => 11, 'file_path' => $folder . '/ep.mkv']]);
        $this->captureLaunches();

        $this->controller->renameDialogPost($this->post(['kind' => 'folder', 'folder_path' => $folder, 'new_name' => 'Show (2020)']));

        self::assertCount(1, $this->launched);
        $plan = $this->launched[0]['plan'] ?? [];
        self::assertIsArray($plan);
        self::assertSame([$folder], $plan['prune_roots'] ?? null);
    }

    public function testRenamingAFileWithABadIdIsRejected(): void
    {
        $this->controller->renameDialogPost($this->post(['kind' => 'file', 'file_id' => '0', 'new_name' => 'new.mkv']));

        self::assertSame('Invalid file ID.', $this->renderedError());
        self::assertSame([], $this->launched);
    }

    public function testRenamingAnUnknownFileIsRejected(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(null));
        $this->controller->renameDialogPost($this->post(['kind' => 'file', 'file_id' => '404', 'new_name' => 'new.mkv']));

        self::assertSame('The file is no longer in the library.', $this->renderedError());
        self::assertSame([], $this->launched);
    }

    public function testRenamingASoftDeletedFileIsRejected(): void
    {
        $this->givenFile(7, '/media/tv/Show/ep.mkv', deletedAt: '2026-07-01 00:00:00');

        $this->controller->renameDialogPost($this->post(['kind' => 'file', 'file_id' => '7', 'new_name' => 'new.mkv']));

        self::assertSame('The file is no longer in the library.', $this->renderedError());
    }

    public function testRenamingAFileToItsCurrentNameDoesNothing(): void
    {
        $this->givenFile(7, '/media/tv/Show/ep.mkv', filename: 'ep.mkv');

        $response = $this->controller->renameDialogPost($this->post([
            'kind'     => 'file',
            'file_id'  => '7',
            'new_name' => 'ep.mkv',
        ]));

        self::assertSame('', $response->getBody());
        self::assertSame([], $this->launched);
    }

    /** A file rename is an explicit-mode rename-files plan with exactly one entry. */
    public function testRenamingAFileLaunchesAnExplicitRenamePlan(): void
    {
        $this->givenFile(7, '/media/tv/Show/ep.mkv', filename: 'ep.mkv');
        $this->captureLaunches();

        $response = $this->controller->renameDialogPost($this->post([
            'kind'                 => 'file',
            'file_id'              => '7',
            'new_name'             => 'renamed.mkv',
            'ask_connections_to_rescan' => '1',
        ], host: 'media.example'));

        self::assertSame([[
            'task_key'        => TaskKeys::of(RenameFiles::class),
            'plan'           => [
                'version'        => 1,
                'mode'           => 'explicit',
                'ask_connections_to_rescan' => true,
                'entries'        => [[
                    'media_file_id' => 7,
                    'path'          => '/media/tv/Show/ep.mkv',
                    'new_name'      => 'renamed.mkv',
                ]],
            ],
            'trigger_source' => 'manual',
        ]], $this->launched);

        self::assertSame(
            '{"ctx:pathRenamed":{"taskKey":"' . TaskKeys::of(RenameFiles::class) . '","jobId":42,"kind":"file","fileId":7,"folderPath":null,"newName":"renamed.mkv"}}',
            $response->getHeaders()['HX-Trigger-After-Swap'] ?? '',
        );
    }

    /** The run fits a long name under the Long Name Handling setting, so the library shows the name it writes. */
    public function testALongFileNameShowsAsTheRunWritesIt(): void
    {
        $this->givenFile(7, '/media/tv/Show/ep.mkv', filename: 'ep.mkv');
        $this->captureLaunches();
        $long = 'Show (2020) - S01E01 - ' . trim(str_repeat('Long Title ', 24)) . ' [WEBDL-1080p][x264]-GRP.mkv';

        $response = $this->controller->renameDialogPost($this->post(['kind' => 'file', 'file_id' => '7', 'new_name' => $long]));

        self::assertSame($long, $this->launchedEntryField(0, 'new_name'), 'the plan carries the name asked for, and the run fits it');
        $trigger = json_decode($response->getHeaders()['HX-Trigger-After-Swap'] ?? '', true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($trigger);
        self::assertIsArray($trigger['ctx:pathRenamed']);
        $shown = $trigger['ctx:pathRenamed']['newName'] ?? '';
        self::assertIsString($shown);
        self::assertStringEndsWith('... [WEBDL-1080p][x264]-GRP.mkv', $shown);
        self::assertLessThanOrEqual(255, strlen($shown));
    }

    /** A name the run would refuse is refused in the dialog, before any task starts. */
    public function testAFileNameTheRunWouldRefuseIsRefusedInTheDialog(): void
    {
        $this->givenFile(7, '/media/tv/Show/ep.mkv', filename: 'ep.mkv');
        $this->captureLaunches();

        $this->controller->renameDialogPost($this->post(['kind' => 'file', 'file_id' => '7', 'new_name' => '[' . str_repeat('x', 300) . '].mkv']));

        self::assertSame([], $this->launched);
        self::assertStringContainsString('cannot be written', $this->renderedError());
        self::assertStringEndsWith(NameMark::of(SettingsPath::FileNaming->then('Long Name Handling')) . '.', $this->renderedError());
    }

    /**
     * A file rename does not restate the naming rule, because RenamePlan is the single owner
     * of what a legal name is. The controller asks the plan about the exact plan it would
     * launch, so a name the plan refuses launches nothing, and a name it accepts reaches the
     * launch as typed.
     *
     * The folder branch validates inline instead, and must, because a folder rename launches
     * move-files, so RenamePlan never sees it.
     */
    public function testAFileRenameDefersNewNameValidationToThePlan(): void
    {
        $this->givenFile(7, '/media/tv/Show/ep.mkv', filename: 'ep.mkv');
        $this->captureLaunches();

        $this->controller->renameDialogPost($this->post([
            'kind'     => 'file',
            'file_id'  => '7',
            'new_name' => '../escaped.mkv',
        ]));
        self::assertSame([], $this->launched, 'A name the plan refuses launches nothing.');

        $this->controller->renameDialogPost($this->post([
            'kind'     => 'file',
            'file_id'  => '7',
            'new_name' => 'renamed.mkv',
        ]));
        self::assertSame('renamed.mkv', $this->launchedEntryField(0, 'new_name'));
    }

    /**
     * The plan owns the rule, and the controller owns how its verdict reads. RenamePlan's
     * message is written for a log, which is accurate and useless in a dialog, so a name the
     * plan refuses is answered with a sentence rather than echoed raw.
     */
    public function testAnInvalidFileNameIsReportedAsASentenceRatherThanThePlansInternalMessage(): void
    {
        $this->givenFile(7, '/media/tv/Show/ep.mkv', filename: 'ep.mkv');
        $this->taskHandler = $this->createMock(TaskHandler::class);
        $this->taskHandler->expects(self::never())->method('launch');
        $this->rebuildController();

        $this->controller->renameDialogPost($this->post([
            'kind'     => 'file',
            'file_id'  => '7',
            'new_name' => '../escaped.mkv',
        ]));

        self::assertSame(
            NameMark::fromStars('*New Name* must be a bare file name, with no slashes, and not "." or "..".'),
            $this->renderedError(),
        );
        self::assertStringNotContainsString('[RenamePlan]', $this->renderedError());
    }

    /**
     * Only the name case is rephrased. A queue refusal or a runtime failure is passed
     * through, because the controller cannot improve on it. Mapping every failure to the
     * name sentence would tell the user to fix a name that was never the problem.
     */
    public function testANonValidationRenameFailureIsPassedThroughUnchanged(): void
    {
        $this->givenFile(7, '/media/tv/Show/ep.mkv', filename: 'ep.mkv');
        $this->taskHandler = self::createStub(TaskHandler::class);
        $this->taskHandler->method('launch')->willReturn(Result::noOp('Already queued.')->withCategory('TaskHandler'));
        $this->rebuildController();

        $this->controller->renameDialogPost($this->post([
            'kind'     => 'file',
            'file_id'  => '7',
            'new_name' => 'renamed.mkv',
        ]));

        self::assertSame('Already queued.', $this->renderedError());
    }

    /**
     * A launch refused for a reason that has nothing to do with the name, such as a title tag's
     * safety policy, shows that reason, because the name sentence would tell the user to fix a
     * name that was never the problem.
     */
    public function testARenameASafetyPolicyRefusesShowsThePolicyRatherThanTheNameSentence(): void
    {
        $this->givenFile(7, '/media/tv/Show/ep.mkv', filename: 'ep.mkv');
        $this->taskHandler = self::createStub(TaskHandler::class);
        $this->taskHandler->method('launch')->willReturn(Result::invalidArgumentFailure(
            'Rename Files cannot run: the safety policy "Dry run first" protects ep.mkv.',
        )->withCategory('TaskHandler'));
        $this->rebuildController();

        $this->controller->renameDialogPost($this->post([
            'kind'     => 'file',
            'file_id'  => '7',
            'new_name' => 'renamed.mkv',
        ]));

        self::assertSame('Rename Files cannot run: the safety policy "Dry run first" protects ep.mkv.', $this->renderedError());
    }

    /**
     * A record with no path is not a usable rename target, and is rejected here rather than
     * by the plan.
     *
     * This is what keeps the mapping above honest: PlanValidation::parseBaseEntry() answers
     * an empty path with an invalid-argument failure too, so without this guard that case
     * would reach the user as "New Name must be a bare file name". Advice about a name that
     * was never the problem. buildPlanEntries() already guarded it for move/copy.
     */
    public function testAFileRecordWithNoPathIsRejectedBeforeTheLaunch(): void
    {
        $this->mediaFileRepository = $this->createMock(MediaFileRepository::class);
        $this->mediaFileScopeRepository = $this->scopeWithFiles([]);
        $this->mediaFileRepository->method('findFileById')->willReturn(
            FileLookup::found(MediaFile::fromRow(['id' => 7, 'file_path' => '', 'filename' => 'ep.mkv', 'deleted_at' => null])),
        );
        $this->rebuildController();
        $this->captureLaunches();

        $this->controller->renameDialogPost($this->post([
            'kind'     => 'file',
            'file_id'  => '7',
            'new_name' => 'renamed.mkv',
        ]));

        self::assertSame('The file is no longer in the library.', $this->renderedError());
        self::assertSame([], $this->launched);
    }

    public function testAFailedRenameLaunchIsReportedInTheDialog(): void
    {
        $this->givenFile(7, '/media/tv/Show/ep.mkv', filename: 'ep.mkv');
        $this->taskHandler = self::createStub(TaskHandler::class);
        $this->taskHandler->method('launch')->willReturn(Result::runtimeFailure('Nope.')->withCategory('TaskHandler'));
        $this->rebuildController();

        $response = $this->controller->renameDialogPost($this->post([
            'kind'     => 'file',
            'file_id'  => '7',
            'new_name' => 'renamed.mkv',
        ]));

        self::assertSame('Nope.', $this->renderedError());
        self::assertArrayNotHasKey('HX-Trigger-After-Swap', $response->getHeaders());
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * Narrowing accessors for the two captured payloads.
     *
     * Both arrive through willReturnCallback(), which hands the closure a plain `array`, so
     * every `['plan']['entries'][0]['new_path']` below would otherwise be a phpstan "cannot
     * access offset on mixed". These assert the narrowing in the test rather than widening
     * the controller's or TaskHandler's types to suit it. A failed narrowing is a real test
     * failure with a useful message, not a cast that hides one.
     *
     * @return array<mixed>
     */
    private function launchedPlan(int $index = 0): array
    {
        self::assertArrayHasKey($index, $this->launched, 'No launch was captured.');
        $plan = $this->launched[$index]['plan'] ?? null;
        self::assertIsArray($plan);

        return $plan;
    }

    /** @return list<array<mixed>> */
    private function launchedEntries(int $index = 0): array
    {
        $entries = $this->launchedPlan($index)['entries'] ?? null;
        self::assertIsArray($entries);

        $out = [];
        foreach ($entries as $entry) {
            self::assertIsArray($entry);
            $out[] = $entry;
        }

        return $out;
    }

    /** A single string field of a captured plan entry. */
    private function launchedEntryField(int $entryIndex, string $key): string
    {
        $entries = $this->launchedEntries();
        self::assertArrayHasKey($entryIndex, $entries);
        self::assertArrayHasKey($key, $entries[$entryIndex]);
        $value = $entries[$entryIndex][$key];
        self::assertIsString($value);

        return $value;
    }

    /** @return array<mixed> */
    private function renderedData(int $index = 0): array
    {
        self::assertArrayHasKey($index, $this->rendered, 'Nothing was rendered.');

        return $this->rendered[$index]['data'];
    }

    /** The error message the dialog was re-rendered with. */
    private function renderedError(int $index = 0): string
    {
        $data = $this->renderedData($index);
        self::assertArrayHasKey('errorMessage', $data);
        $message = $data['errorMessage'];
        self::assertIsString($message);

        return $message;
    }

    /** @param array<string, mixed> $query */
    private function get(array $query): Request
    {
        return new Request('GET', '/partials/ctx-dialog/move', query: $query);
    }

    /** @param array<string, mixed> $body */
    private function post(array $body, string $host = ''): Request
    {
        return new Request('POST', '/partials/ctx-dialog/move', body: $body, headers: ['Host' => $host]);
    }

    /**
     * Stub the folder lookup for a selection whose folders answer differently.
     *
     * The repository resolves a whole selection in ONE call, so the stub is handed
     * the folder list rather than one folder at a time. It answers the way the real
     * statement does: the union of the folders asked for, de-duplicated by id
     * (folders may nest) and ordered by `file_path` across the whole result.
     *
     * @param array<string, list<array{id: int, file_path: string}>> $rowsByFolder
     */
    private function givenFolderFiles(array $rowsByFolder): void
    {
        $this->mediaFileScopeRepository->method('streamLiveFilesByFolderPaths')->willReturnCallback(
            static function (array $folderPaths, callable $onFile) use ($rowsByFolder): bool {
                return self::streamRows(self::unionFolderRows($rowsByFolder, $folderPaths), $onFile);
            },
        );
        $this->mediaFileScopeRepository->method('summarizeLiveFilesByFolderPaths')->willReturnCallback(
            static fn(array $folderPaths, int $sampleLimit): Result => Result::successWithArray(self::summarizeRows(
                self::unionFolderRows($rowsByFolder, $folderPaths),
                $folderPaths,
                $sampleLimit,
            )),
        );
    }

    /**
     * Stub the folder stream with one fixed row set, delivered whatever roots
     * are asked for. The shape the old `willReturn([...])` mocks had.
     *
     * The summary half is NOT delivered wholesale the same way: the real
     * statement asks one scoped question per folder, so a fixture row outside the
     * folder under test does not reach it. Answering "everything, whatever you
     * asked" there would let a test pass on a count the database cannot produce.
     *
     * @param list<array{id: int, file_path: string}> $rows
     */
    private function givenLiveFiles(array $rows): void
    {
        $this->mediaFileScopeRepository->method('streamLiveFilesByFolderPaths')->willReturnCallback(
            static fn(array $folderPaths, callable $onFile): bool => self::streamRows($rows, $onFile),
        );
        $this->mediaFileScopeRepository->method('summarizeLiveFilesByFolderPaths')->willReturnCallback(
            static fn(array $folderPaths, int $sampleLimit): Result => Result::successWithArray(self::summarizeRows(
                $rows,
                $folderPaths,
                $sampleLimit,
            )),
        );
    }

    /**
     * The in-memory twin of
     * {@see MediaFileScopeRepository::summarizeLiveFilesByFolderPaths()}: per folder,
     * the rows its half-open path range covers, in `file_path` order. Which is
     * the order the index scan delivers, and therefore which names the real
     * `LIMIT` keeps.
     *
     * @param list<array{id: int, file_path: string}> $rows
     * @param array<array-key, mixed> $folderPaths
     * @return array<string, array{count: int, minPath: string, maxPath: string, sample: list<string>}>
     */
    private static function summarizeRows(array $rows, array $folderPaths, int $sampleLimit): array
    {
        $summary = [];
        foreach ($folderPaths as $folderPath) {
            $root = PathNormalizer::normalize(Cast::toString($folderPath));
            if ($root === '') {
                continue;
            }
            [$lo, $hi] = PathNormalizer::prefixRange($root);
            $matched = [];
            foreach ($rows as $row) {
                $path = Cast::toString($row['file_path'] ?? '');
                if ($path === $root || ($path >= $lo && $path < $hi)) {
                    $matched[] = $path;
                }
            }
            sort($matched, SORT_STRING);
            $summary[$root] = [
                'count'   => count($matched),
                'minPath' => $matched === [] ? '' : $matched[0],
                'maxPath' => $matched === [] ? '' : $matched[count($matched) - 1],
                'sample'  => array_slice($matched, 0, max(1, $sampleLimit)),
            ];
        }

        return $summary;
    }

    /**
     * @param list<array{id: int, file_path: string}> $rows
     * @param callable(int, string): bool $onFile
     */
    private static function streamRows(array $rows, callable $onFile): bool
    {
        foreach ($rows as $row) {
            if ($onFile(Cast::toInt($row['id'] ?? 0), Cast::toString($row['file_path'] ?? '')) === false) {
                break;
            }
        }

        return true;
    }

    /**
     * @param array<string, list<array{id: int, file_path: string}>> $rowsByFolder
     * @param array<array-key, mixed> $folderPaths
     * @return list<array{id: int, file_path: string}>
     */
    private static function unionFolderRows(array $rowsByFolder, array $folderPaths): array
    {
        $byId = [];
        foreach ($folderPaths as $folderPath) {
            foreach ($rowsByFolder[Cast::toString($folderPath)] ?? [] as $row) {
                $byId[$row['id']] = $row;
            }
        }
        $rows = array_values($byId);
        usort($rows, static fn(array $left, array $right): int => $left['file_path'] <=> $right['file_path']);

        return $rows;
    }

    /**
     * A scope repository whose id read answers from $pathsById, as the live files the database
     * holds, and records each list of ids it was asked for in $lookups.
     *
     * @param array<int, string> $pathsById
     * @param list<list<int>> $lookups
     * @param-out list<list<int>> $lookups
     */
    private function scopeWithFiles(array $pathsById, array &$lookups = []): MediaFileScopeRepository&MockObject
    {
        $lookups = [];
        $scope = $this->createMock(MediaFileScopeRepository::class);
        $scope->method('streamLiveFilesByIds')->willReturnCallback(
            /** @param list<int> $wanted */
            static function (array $wanted, callable $onFile) use ($pathsById, &$lookups): bool {
                $lookups[] = $wanted;
                foreach ($wanted as $id) {
                    $id = Cast::toInt($id);
                    if (isset($pathsById[$id])) {
                        $onFile($id, $pathsById[$id]);
                    }
                }

                return true;
            },
        );

        return $scope;
    }

    private function givenFile(int $id, string $path, string $filename = 'ep.mkv', ?string $deletedAt = null): void
    {
        $this->mediaFileRepository = $this->createMock(MediaFileRepository::class);
        $this->mediaFileScopeRepository = $this->scopeWithFiles($deletedAt === null ? [$id => $path] : []);
        $this->mediaFileRepository->method('findFileById')->willReturnCallback(FileLookup::answering(
            static fn(int $wanted): ?MediaFile => $wanted === $id
                ? self::makeFile($id, $path, $filename, $deletedAt)
                : null,
        ));
        $this->rebuildController();
    }

    /** @param array<int, string> $filesById */
    private function givenFiles(array $filesById): void
    {
        $this->mediaFileRepository = $this->createMock(MediaFileRepository::class);
        $this->mediaFileScopeRepository = $this->scopeWithFiles($filesById);
        $this->mediaFileRepository->method('findFileById')->willReturnCallback(FileLookup::answering(
            static fn(int $wanted): ?MediaFile => isset($filesById[$wanted])
                ? self::makeFile($wanted, $filesById[$wanted], basename($filesById[$wanted]), null)
                : null,
        ));
        $this->rebuildController();
    }

    private static function makeFile(int $id, string $path, string $filename, ?string $deletedAt): MediaFile
    {
        return MediaFile::fromRow([
            'id'         => $id,
            'file_path'  => $path,
            'filename'   => $filename,
            'deleted_at' => $deletedAt,
        ]);
    }

    /** Start recording launch payloads. Must precede the call under test. */
    private function captureLaunches(): void
    {
        $this->taskHandler = self::createStub(TaskHandler::class);
        $this->taskHandler->method('launch')->willReturnCallback(
            /** @param array<string, mixed> $input */
            function (array $input): Result {
                $this->launched[] = $input;

                return Result::successWithArray(['job_id' => 42]);
            },
        );
        $this->rebuildController();
    }

    /**
     * Rebuild the controller after a collaborator is swapped.
     *
     * PHPUnit mocks cannot be re-stubbed once configured, and the controller holds its deps
     * in readonly promoted properties, so a test that wants a different answer replaces the
     * mock and rebuilds rather than trying to reconfigure in place.
     */
    private function rebuildController(): void
    {
        $this->controller = new PathActionController(
            $this->mediaFileRepository,
            new PathActionPlanBuilder(
                $this->mediaFileScopeRepository,
                $this->titlePathResolver,
                \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            ),
            $this->csrfService,
            $this->viewRenderer,
            $this->logger,
            new PathNavRepository($this->settingsRepository, $this->webSettings()),
            $this->config,
            new AskConnectionsOptionsResolver($this->mediaManagerResolver(), $this->mediaServerResolver()),
            $this->taskHandler,
            new ResultHandler($this->logger),
            new TaskRegistry(),
            FileTransferFactory::renamedNameFitter(),
            new FileOperationNamePlanner(FixedLongNameConfig::policy($this->longNames), new ResultHandler($this->logger)),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            $this->titleArt(),
            $this->folderCoverage(),
            $this->tableService(),
            $this->planDraft,
        );
    }

    /**
     * The table's answer about a selection: while {@see $shownIds} is null the filters hide
     * nothing, and otherwise they show those files alone, so a checked folder that holds another
     * stands for the files of it the table shows.
     */
    private function folderCoverage(): \App\Web\Services\SelectionFolderCoverage
    {
        $coverage = self::createStub(\App\Web\Services\SelectionFolderCoverage::class);
        $coverage->method('shownUnder')->willReturnCallback(fn(array $shownIds): Result => Result::successWithArray($shownIds));
        // The coverage asks the table itself when it is given no answer.
        $coverage->method('cover')->willReturnCallback(function (mixed $request, array $fileIds, array $folders, ?array $answer = null): Result {
            if ($answer === null) {
                $this->filterQuestions++;
            }
            if ($this->shownIds === null) {
                return Result::successWithArray(['narrows' => false, 'ids' => [], 'folders' => $folders, 'paths' => []]);
            }
            $ids = $folders === [] ? array_values(array_filter($fileIds, fn(mixed $id): bool => in_array($id, $this->shownIds, true))) : $this->shownIds;

            return Result::successWithArray(['narrows' => true, 'ids' => $ids, 'folders' => [], 'paths' => []]);
        });

        return $coverage;
    }

    private function tableService(): \App\Web\Services\MediaTableService
    {
        $table = self::createStub(\App\Web\Services\MediaTableService::class);
        $table->method('fetchTaskSelection')->willReturnCallback(function (): Result {
            $this->filterQuestions++;
            return Result::successWithArray(['narrows' => $this->shownIds !== null, 'ids' => $this->shownIds ?? []]);
        });
        $table->method('fetchTaskSelectionOf')->willReturnCallback(function (mixed $request, array $fileIds, callable $folders): Result {
            $this->filterQuestions++;
            if ($this->shownIds !== null) {
                $folders();
            }
            return Result::successWithArray(['narrows' => $this->shownIds !== null, 'ids' => $this->shownIds ?? []]);
        });

        return $table;
    }

    private function titleArt(): TitleModalArt
    {
        $titleArt = self::createStub(TitleModalArt::class);
        $titleArt->method('forFolder')->willReturnCallback(fn(string $folder): ?ModalArt => $folder === $this->titleWithArt
            ? ModalArt::fromArtwork(['poster' => '/poster'], 'Show', [])
            : null);

        return $titleArt;
    }

    private function mediaServerResolver(): MediaServerNotifyOptionsResolver
    {
        $resolver = self::createStub(MediaServerNotifyOptionsResolver::class);
        $resolver->method('resolve')->willReturn(
            ['names' => [], 'reason' => 'No media server covers this path.'],
        );

        return $resolver;
    }

    /**
     * A real {@see MediaManagerUpdateOptionsResolver} wrapping the test's mocked
     * context processor + title resolver, so the servarr-update data the
     * controller resolves still flows through the same expectations the tests
     * set up on those collaborators.
     */
    private function mediaManagerResolver(): MediaManagerUpdateOptionsResolver
    {
        return new MediaManagerUpdateOptionsResolver(new ServarrPathContexts($this->servarrContextProcessor), $this->titlePathResolver, new MediaManagerFileRenamers([]));
    }
    // The move dialog's three scope options, as a matrix

    /**
     * The dialog offers Files / Folders / Titles, each with an `enabled` flag and, when
     * disabled, a `reason` the user reads instead of a grayed-out control with no
     * explanation. A mutation baseline found every one of those conditions individually
     * mutable. The enabled tests could be `>= 0` (so a scope with nothing in it offers
     * itself), the `&&`s could be `||`s, and each reason could be swapped for its
     * neighbor's.
     *
     * The failure is a scope the user can pick that then moves nothing, or a scope they
     * cannot pick with a reason describing a selection they did not make. Both read as the
     * dialog being wrong about their selection rather than about itself.
     *
     * One selection shape per row, all three options asserted at once.
     *
     * @param list<string>       $folderPaths
     * @param array<string,bool> $expected value => enabled
     */
    #[DataProvider('selectionShapesAndTheirEnabledScopes')]
    public function testEachScopeIsOfferedOnlyWhenItsOwnSelectionSupportsIt(
        bool  $withLooseFile,
        array $folderPaths,
        array $expected,
    ): void {
        $this->givenFile(7, '/media/tv/Loose/episode.mkv');
        $this->givenLiveFiles([['id' => 11, 'file_path' => '/media/tv/Show/episode.mkv']]);

        $query = ['folder_paths' => $folderPaths];
        if ($withLooseFile) {
            $query['file_ids'] = ['7'];
        }
        $this->controller->moveDialogPartial($this->get($query));

        self::assertSame($expected, $this->scopeFlags('enabled'));
    }

    /** @return array<string, array{bool, list<string>, array<string, bool>}> */
    public static function selectionShapesAndTheirEnabledScopes(): array
    {
        return [
            'a loose file alone offers only Files' => [
                true,
                [],
                ['files' => true, 'folders' => false, 'titles' => false],
            ],
            'a folder alone offers Files and Folders' => [
                false,
                ['/media/tv/Show'],
                ['files' => true, 'folders' => true, 'titles' => false],
            ],
            'a loose file beside a folder offers only Files' => [
                true,
                ['/media/tv/Show'],
                ['files' => true, 'folders' => false, 'titles' => false],
            ],
        ];
    }

    /**
     * A disabled scope always says WHY, and the two reasons are different sentences: a
     * loose file in the selection is one situation and a folder outside every configured
     * title is another, and the user's next move differs between them.
     */
    public function testADisabledScopeAlwaysCarriesItsOwnReason(): void
    {
        $this->givenFile(7, '/media/tv/Loose/episode.mkv');
        $this->givenLiveFiles([['id' => 11, 'file_path' => '/media/tv/Show/episode.mkv']]);

        $this->controller->moveDialogPartial($this->get([
            'file_ids'     => ['7'],
            'folder_paths' => ['/media/tv/Show'],
        ]));

        $reasons = $this->scopeFlags('reason');
        self::assertSame('', $reasons['files'], 'an enabled scope carries no reason');
        self::assertSame(
            'A selected item sits above a title folder, so a folder would hold other titles.',
            $reasons['folders'],
        );
        self::assertSame(
            'Titles works on a selection of folders alone.',
            $reasons['titles'],
        );
    }

    /**
     * With no loose file in the selection, a folder that belongs to no configured title
     * gets the title-specific reason rather than the loose-files one.
     */
    public function testAFolderOutsideEveryTitleSaysSoRatherThanBlamingLooseFiles(): void
    {
        $this->givenLiveFiles([['id' => 11, 'file_path' => '/media/tv/Show/episode.mkv']]);

        $this->controller->moveDialogPartial($this->get(['folder_paths' => ['/media/tv/Show']]));

        $reasons = $this->scopeFlags('reason');
        self::assertSame('', $reasons['folders'], 'the folder scope is offered');
        self::assertSame(
            'A selected folder is in no title.',
            $reasons['titles'],
        );
    }

    /**
     * A folder holding no live files leaves the Files scope disabled with its own reason.
     * the one case where the selection is well formed and there is still nothing to move.
     */
    public function testAScopeWithNothingResolvedSaysItResolvedNothing(): void
    {
        $this->givenLiveFiles([]);

        $this->controller->moveDialogPartial($this->get(['folder_paths' => ['/media/tv/Empty']]));

        self::assertFalse($this->scopeFlags('enabled')['files']);
        self::assertSame('The library holds no file of this selection.', $this->scopeFlags('reason')['files']);
    }

    /**
     * The source label is singular-aware, and the single case shows the PATH rather than
     * a count. "1 folder" tells the user nothing they did not already know, while the path
     * is the whole confirmation that they are moving what they meant to.
     *
     * The `=== 1` tests behind that were each mutable to `=== 2`, which shows the path for
     * a two-item selection and the count for a one-item one.
     */
    public function testASingleSelectionIsNamedByItsPathAndSeveralByTheirCount(): void
    {
        $this->givenLiveFiles([
            ['id' => 11, 'file_path' => '/media/tv/Show/one.mkv'],
            ['id' => 12, 'file_path' => '/media/tv/Show/two.mkv'],
        ]);

        $this->controller->moveDialogPartial($this->get(['folder_paths' => ['/media/tv/Show']]));

        $options = $this->scopeOptions();
        self::assertSame('/media/tv/Show', $options['folders']['sourceDisplay'], 'one folder shows its path');
        // One folder is labeled by its own basename, not by a count.
        self::assertSame('Show', $options['folders']['sourceLabel']);
        self::assertSame('2 files from 1 folder', $options['files']['sourceLabel']);
        self::assertSame(2, $options['files']['resultCount']);
        self::assertSame(1, $options['folders']['resultCount']);
    }

    /** Two folders are named by their count, not by the first one's path. */
    public function testSeveralFoldersAreNamedByTheirCountRatherThanTheFirstPath(): void
    {
        $this->givenLiveFiles([
            ['id' => 11, 'file_path' => '/media/tv/Show A/one.mkv'],
            ['id' => 12, 'file_path' => '/media/tv/Show B/two.mkv'],
        ]);

        $this->controller->moveDialogPartial($this->get([
            'folder_paths' => ['/media/tv/Show A', '/media/tv/Show B'],
        ]));

        $options = $this->scopeOptions();
        self::assertSame('2 folders', $options['folders']['sourceLabel']);
        self::assertSame('2 folders', $options['folders']['sourceDisplay']);
        self::assertSame('', $options['folders']['resultSuffix'], 'no single name to append');
    }

    /**
     * One field of every scope option, keyed by the option's own value.
     *
     * @return array<string, mixed>
     */
    private function scopeFlags(string $field): array
    {
        $out = [];
        foreach ($this->scopeOptions() as $value => $option) {
            $out[$value] = $option[$field] ?? null;
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    private function scopeOptions(): array
    {
        $modeData = $this->renderedData()['operationModeData'] ?? null;
        self::assertIsArray($modeData);
        $options = $modeData['options'] ?? null;
        self::assertIsArray($options);

        $byValue = [];
        foreach ($options as $option) {
            self::assertIsArray($option);
            /** @var array<string, mixed> $option */
            $byValue[Cast::toString($option['value'] ?? '')] = $option;
        }

        return $byValue;
    }

    /** The field shows U+FFFD for a byte that is not UTF-8, so submitting it unchanged renames nothing. */
    public function testSubmittingANameThatIsNotUtf8UnchangedLaunchesNothing(): void
    {
        $this->givenFile(7, "/media/tv/Show/ep \xE9.mkv", filename: "ep \xE9.mkv");
        $this->captureLaunches();

        $response = $this->controller->renameDialogPost($this->post(['kind' => 'file', 'file_id' => '7', 'new_name' => "ep \u{FFFD}.mkv"]));

        self::assertSame('', $response->getBody());
        self::assertSame([], $this->rendered, 'Not even the dialog is re-rendered.');
        self::assertSame([], $this->launched);
    }
}
