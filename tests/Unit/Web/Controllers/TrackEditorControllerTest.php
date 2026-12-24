<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Models\MediaFile;
use App\Library\Paths\TitlePathResolver;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\MediaManagerUpdateOptionsResolver;
use App\MediaServer\Notify\AskConnectionsOptionsResolver;
use App\MediaServer\Notify\MediaServerNotifyOptionsResolver;
use App\MediaTable\Presets\UiPresetRepository;
use App\Tasks\Execution\EditorAdjustment;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\TrackEdit\Compiler\TrackConditionEvaluator;
use App\Tasks\TrackEdit\Compiler\TrackKeepSelector;
use App\Tasks\TrackEdit\Compiler\TrackRecipeV2Compiler;
use App\Tasks\TrackEdit\Compiler\TrackSafetyValidator;
use App\Tasks\TrackEdit\Compiler\TrackSortRuleSorter;
use App\Tasks\TrackEdit\Compiler\TrackTitleTransformer;
use App\Tasks\TrackEdit\Recipe\V2\TrackCustomRuleParser;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Tasks\TrackEdit\TrackSourceMatcher;
use App\Web\Controllers\TrackEditorController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\FileIconService;
use App\Web\Services\MixedEditSelectionResolver;
use App\Web\Services\PathActionPlanBuilder;
use App\Web\Services\StagedOutputNote;
use App\Web\Services\TrackEditor\TrackEditorPresenter;
use App\Web\Services\TrackEditor\TrackEditorSelectionResolver;
use App\Web\Services\TrackEditor\TrackEditPreviewService;
use App\Web\Templating\ViewRenderer;
use App\Web\ValueCatalogs\LanguageCatalog;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\UnreadableMediaFiles;
use Tests\Support\Temp\CreatesTemporaryDirectories;

#[AllowMockObjectsWithoutExpectations]
final class TrackEditorControllerTest extends TestCase
{
    use UnreadableMediaFiles;
    use CreatesTemporaryDirectories;
    /** @var MockObject&ViewRenderer */
    private ViewRenderer $viewRenderer;
    /** @var MockObject&TaskHandler */
    private TaskHandler $taskHandler;
    /** @var Stub&MediaFileRepository */
    private MediaFileRepository $mediaFileRepository;
    /** @var Stub&TitlePathResolver */
    private TitlePathResolver $titlePathResolver;
    /** @var MockObject&UiPresetRepository */
    private UiPresetRepository $uiPresetRepository;
    private TrackEditorController $controller;
    private Config&Stub $config;
    private MediaInfoRepository&Stub $mediainfoRepository;

    /** @var EditorAdjustment&Stub */
    private EditorAdjustment $editorAdjustment;

    private \App\Web\Services\TrackEditor\TrackDetailedReads&\PHPUnit\Framework\MockObject\Stub $detailedReads;

    protected function setUp(): void
    {
        $this->editorAdjustment = self::createStub(EditorAdjustment::class);
        $this->viewRenderer = $this->createMock(ViewRenderer::class);
        $this->taskHandler = $this->createMock(TaskHandler::class);
        $this->mediaFileRepository = self::createStub(MediaFileRepository::class);
        $this->titlePathResolver = self::createStub(TitlePathResolver::class);
        $this->uiPresetRepository = $this->createMock(UiPresetRepository::class);

        $mediainfoRepository = self::createStub(MediaInfoRepository::class);
        $this->mediainfoRepository = $mediainfoRepository;
        $resultHandler = self::createStub(ResultHandler::class);
        $logger = self::createStub(LoggerInterface::class);
        $taskPresetRepository = self::createStub(TaskPresetRepository::class);
        $taskPresetRepository->method('listAll')->willReturn(Result::successWithArray([]));
        $languageUtils = self::createStub(LanguageUtils::class);

        // Several collaborators are final and must be real; build them from mocks.
        $normalizer = new TrackLanguageNormalizer(new LanguageUtils());
        $parser = new TrackRecipeV2Parser($normalizer, new TrackCustomRuleParser());
        $snapshotService = new TrackSnapshotService($normalizer);
        $selectionResolver = new TrackEditorSelectionResolver();
        // Every selected file is an episode in an MKV, so it counts toward the dialog's limit.
        $scope = self::createStub(MediaFileScopeRepository::class);
        $scope->method('streamLiveFilesByIds')->willReturnCallback(static function (array $ids, callable $onFile): bool {
            /** @var list<int> $ids */
            foreach ($ids as $id) {
                $onFile($id, '/media/Show/episode ' . $id . '.mkv');
            }

            return true;
        });
        $scope->method('streamLiveFilesByFolderPaths')->willReturn(true);
        $scope->method('firstIdsWithExtension')->willReturnCallback(
            static fn(array $ids, ?array $extensions, int $most): array => array_slice(array_values(array_map(static fn(mixed $id): int => \App\Core\Utils\Cast::toInt($id, 0), $ids)), 0, $most),
        );
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn(true);
        $presenter = new TrackEditorPresenter(
            $this->mediaFileRepository,
            $mediainfoRepository,
            $taskPresetRepository,
            $snapshotService,
            $languageUtils,
            $resultHandler,
            $this->uiPresetRepository,
            $config,
            new FileIconService(),
            new LanguageCatalog(new LanguageUtils()),
            \Tests\Support\TrackIssueTestFactory::checks(),
            new TaskRegistry(),
        );
        $previewService = new TrackEditPreviewService(
            $this->mediaFileRepository,
            $mediainfoRepository,
            $taskPresetRepository,
            $snapshotService,
            $parser,
            new TrackRecipeV2Compiler(
                $normalizer,
                new TrackRoleDetector(),
                new TrackConditionEvaluator(new TrackLanguageNormalizer(new LanguageUtils())),
                new TrackKeepSelector(),
                new TrackSortRuleSorter(),
                new TrackSafetyValidator(),
                new TrackTitleTransformer(),
            ),
            $presenter,
            $languageUtils,
            $resultHandler,
            new TaskRegistry(),
        );

        $this->config = self::createStub(Config::class);
        $this->controller = new TrackEditorController(
            $this->mediaFileRepository,
            $mediainfoRepository,
            $this->viewRenderer,
            $this->taskHandler,
            $logger,
            $resultHandler,
            $selectionResolver,
            new MixedEditSelectionResolver($scope, $this->titlePathResolver),
            $presenter,
            $previewService,
            $snapshotService,
            $this->uiPresetRepository,
            $this->config,
            new AskConnectionsOptionsResolver(
                new MediaManagerUpdateOptionsResolver(
                    self::createStub(MediaManagerPathContexts::class),
                    $this->titlePathResolver,
                    new MediaManagerFileRenamers([]),
                ),
                $this->mediaServerResolver(),
            ),
            new \App\Web\Services\TrackEditor\TrackIssueRefreshService($this->mediaFileRepository, $mediainfoRepository, $snapshotService, \Tests\Support\TrackIssueTestFactory::checks(), $resultHandler),
            new TaskRegistry(),
            new TrackSourceMatcher(new TrackLanguageNormalizer(new LanguageUtils())),
            new StagedOutputNote($this->config, new TaskRegistry()),
            $this->editorAdjustment,
            new \App\Web\Services\Files\CurrentFile(new \App\Library\Files\LiveFileFinder($this->mediaFileRepository, self::createStub(\App\Library\Files\MediaFileEventRepository::class), $logger), $this->mediaFileRepository, $resultHandler),
            $this->detailedReads = self::createStub(\App\Web\Services\TrackEditor\TrackDetailedReads::class),
        );
    }

    private function mediaServerResolver(): MediaServerNotifyOptionsResolver
    {
        $resolver = self::createStub(MediaServerNotifyOptionsResolver::class);
        $resolver->method('resolve')->willReturn(['names' => [], 'reason' => 'No media server.']);

        return $resolver;
    }

    public function testPreviewWithValidCsrfButNoFilesReturns400(): void
    {
        $this->viewRenderer->method('render')->willReturn('<div>ERR</div>');

        // No file_ids in the body to the selection resolver yields no ids.
        $response = $this->controller->editTracksPreview($this->request());

        self::assertSame(400, $response->getStatusCode());
    }

    public function testLaunchWithValidCsrfButNoPlanReturns400(): void
    {
        $this->taskHandler->expects($this->never())->method('launch');

        $response = $this->controller->editTracksLaunch($this->request());

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('A track-edit plan is required.', $response->getBody());
    }

    public function testMp4DefaultOffIsRefusedEvenWhenThePlanClaimsMkv(): void
    {
        $path = 'C:/library/movie.mp4';
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(new \App\Library\Models\MediaFile(
            1,
            10,
            1,
            $path,
            'movie.mp4',
            'mp4',
            1,
            null,
            1,
            null,
            null,
            '2026-01-01 00:00:00',
            'en',
        )));
        $this->mediainfoRepository->method('findRecordByMediaFileId')->willReturn(Result::successWithObject(new \App\MediaInfo\Models\MediaInfoRecord(
            audioTracks: [new \App\MediaInfo\Models\MediaInfoAudio(streamOrder: 1, default: true)],
        )));
        $plan = [
            'version' => 2,
            'entries' => [['media_file_id' => 1, 'path' => $path, 'container' => 'mkv', 'tracks' => [[
                'source_stream_order' => 1, 'uid' => null, 'stream_kind' => 'audio', 'language_edit' => null,
                'title_edit' => ['operation' => 'leave', 'value' => null], 'flags' => ['default' => 'off'],
            ]], 'source' => [['source_stream_order' => 1, 'uid' => null, 'stream_kind' => 'audio', 'language' => '', 'title' => '']]]],
        ];
        $launched = [];
        $this->taskHandler->expects(self::once())->method('launch')->willReturnCallback(static function (array $input) use (&$launched): Result {
            $launched[] = $input['options'] ?? null;

            return Result::successWithArray(['job_id' => 1]);
        });

        $response = $this->controller->editTracksLaunch(new Request('POST', '/', body: ['plan' => $plan]));
        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString(NameMark::fromStars('An MP4 cannot hold this edit, because it needs a *Default* audio track. Turn on *Convert Unsupported Videos to MKV* to edit it.'), $response->getBody());

        $response = $this->controller->editTracksLaunch(new Request('POST', '/', body: ['plan' => $plan, 'convert_to_mkv' => true]));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame([['convert_to_mkv' => true]], $launched, 'the yes is the task option of the run');
    }

    /**
     * Apply in a dialog Open in Edit Tracks opened names the staged row it replaces, and its new
     * output waits in Staged Files beside the others, as Open in Edit Subtitles does.
     */
    public function testALaunchThatReplacesAStagedOutputWaitsInStagedFiles(): void
    {
        $path = 'C:/library/movie.mkv';
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(new \App\Library\Models\MediaFile(1, 10, 1, $path, 'movie.mkv', 'mkv', 1, null, 1, null, null, '2026-01-01 00:00:00', 'en')));
        $this->mediainfoRepository->method('findRecordByMediaFileId')->willReturn(Result::successWithObject(new \App\MediaInfo\Models\MediaInfoRecord(
            audioTracks: [new \App\MediaInfo\Models\MediaInfoAudio(streamOrder: 1, default: true)],
        )));
        $plan = [
            'version' => 2,
            'entries' => [['media_file_id' => 1, 'path' => $path, 'container' => 'mkv', 'tracks' => [[
                'source_stream_order' => 1, 'uid' => null, 'stream_kind' => 'audio', 'language_edit' => 'fre',
                'title_edit' => ['operation' => 'leave', 'value' => null], 'flags' => [],
            ]], 'source' => [['source_stream_order' => 1, 'uid' => null, 'stream_kind' => 'audio', 'language' => '', 'title' => '']]]],
        ];
        $launched = [];
        $this->taskHandler->method('launch')->willReturnCallback(static function (array $input) use (&$launched): Result {
            $launched[] = $input;

            return Result::successWithArray(['job_id' => 1]);
        });

        $response = $this->controller->editTracksLaunch(new Request('POST', '/', body: ['plan' => $plan, 'replaces_staged' => 7]));

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame([7], $launched[0][\App\Tasks\Jobs\TaskJob::REPLACES_STAGED_OPTION] ?? null);
        $options = $launched[0]['options'] ?? null;
        self::assertIsArray($options);
        self::assertSame('always-wait', $options['finished_output'] ?? null);
    }

    /** A dialog opened from a staged row opens on its video with the run's presets and plan, and its Apply names the row. */
    public function testADialogOpenedFromAStagedOutputOpensOnItsVideoWithTheRunsPresetsAndPlan(): void
    {
        $entry = ['media_file_id' => 1, 'tracks' => []];
        $this->editorAdjustment->method('forStaged')->willReturn(Result::successWithArray([
            'staged_id' => 7, 'editor' => 'track-editor', 'step' => '', 'video_ids' => [1], 'folder' => '', 'opened_ids' => [], 'opened_keys' => [],
            'options' => [], 'preset_ids' => [5], 'plan_entry' => $entry, 'notice' => '',
        ]));
        $rendered = [];
        $this->viewRenderer->method('render')->willReturnCallback(static function (string $view, array $data) use (&$rendered): string {
            $rendered = $data;

            return 'dialog';
        });
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(new \App\Library\Models\MediaFile(1, 10, 1, 'C:/library/movie.mkv', 'movie.mkv', 'mkv', 1, null, 1, null, null, '2026-01-01 00:00:00', 'en')));
        $this->mediainfoRepository->method('findRecordByMediaFileId')->willReturn(Result::successWithNullableObject(null, MediaInfoRecord::class));
        $this->uiPresetRepository->method('getTrackTitleFormats')->willReturn(Result::successWithArray([]));

        $this->controller->editTracksDialogPartial(new Request('GET', '/x', ['staged_id' => '7']));

        self::assertSame(7, $rendered['replacesStaged'] ?? null);
        self::assertSame(['preset_ids' => ['5'], 'plan_entry' => $entry, 'notice' => ''], $rendered['opening'] ?? null);
        self::assertTrue($rendered['stagesOutput'] ?? null);
    }

    public function testDialogPartialRendersErrorWhenFolderOutsideTitleTree(): void
    {
        $this->titlePathResolver->method('isTitleOrBelowPath')->willReturn(false);

        $request = new Request('GET', '/x', ['folder_paths' => ['/random']]);
        $response = $this->controller->editTracksDialogPartial($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('inline-status--error', $response->getBody());
        self::assertStringContainsString('title folders', $response->getBody());
    }

    /**
     * A selection of table rows is held to the same limit as a folder, because the browser draws
     * every file either way, and the dialog says what it counts rather than opening at all.
     */
    public function testATableSelectionPastTheLimitIsRefused(): void
    {
        $response = $this->controller->editTracksDialogPartial(new Request('GET', '/x', ['file_ids' => range(1, 2_001)]));

        self::assertStringContainsString('inline-status--error', $response->getBody());
        self::assertStringContainsString('Edit Tracks opens at most 2,000 video files at once', $response->getBody());
    }

    /**
     * A file read the database did not answer is not a file the library lost, so Edit Tracks
     * says the database did not answer and opens no editor.
     */
    public function testEditTracksWhoseFileReadFailsSaysTheDatabaseDidNotAnswer(): void
    {
        $unreadable = $this->unreadableMediaFiles($this->createTemporaryDirectory('unreadable'));
        $this->mediaFileRepository->method('findFileById')->willReturnCallback(static fn(int $id): mixed => $unreadable->findFileById($id));
        $this->viewRenderer->expects(self::never())->method('render');

        $response = $this->controller->editTracksDialogPartial(new Request('GET', '/x', ['file_ids' => [1, 2]]));

        self::assertStringContainsString(PathActionPlanBuilder::DATABASE_SILENT, $response->getBody());
    }

    public function testDialogPartialReportsNoFilesWhenSelectionEmpty(): void
    {
        // No folder_path and no file_ids to resolver returns an empty id list.
        $response = $this->controller->editTracksDialogPartial(new Request('GET', '/x'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('No files selected.', $response->getBody());
    }

    #[DataProvider('selectorVisibility')]
    public function testDialogReadsTheSelectorVisibilitySetting(bool $shown): void
    {
        $this->uiPresetRepository->method('getTrackTitleFormats')->willReturn(Result::successWithArray([]));
        $this->mediainfoRepository->method('findRecordByMediaFileId')->willReturn(Result::successWithNullableObject(null, MediaInfoRecord::class));
        $this->config->method('settingBool')->willReturnCallback(static fn(string $key): bool => $key === 'ui.edit_tracks_selector_shown' && $shown);
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(new MediaFile(
            1,
            10,
            1,
            '/tv/episode.mkv',
            'episode.mkv',
            'mkv',
            1,
            null,
            1,
            null,
            null,
            '2026-01-01 00:00:00',
        )));
        $this->viewRenderer->expects($this->once())->method('render')->with(
            'partials/ctx-dialog-edit-tracks.php',
            self::callback(static fn(array $data): bool => $data['selectorShown'] === $shown),
        )->willReturn('<div>dialog</div>');

        self::assertSame(200, $this->controller->editTracksDialogPartial(new Request('GET', '/x', ['file_ids' => [1]]))->getStatusCode());
    }

    /** @return array<string, array{bool}> */
    public static function selectorVisibility(): array
    {
        return ['shown' => [true], 'hidden' => [false]];
    }

    public function testSaveTitleFormatReturnsSavedIdAndList(): void
    {
        $this->uiPresetRepository->expects($this->once())
            ->method('saveTrackTitleFormat')
            ->with('My Format', '{language_name} ({properties})', null)
            ->willReturn(Result::successWithArray([
                'saved_preset_id' => '5',
                'formats' => [['id' => '5', 'name' => 'My Format', 'template' => '{language_name} ({properties})']],
            ]));

        $response = $this->controller->saveTitleFormat(new Request('POST', '/x', [], [], [
            'name' => 'My Format',
            'template' => '{language_name} ({properties})',
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"saved_preset_id":"5"', $response->getBody());
        self::assertStringContainsString('My Format', $response->getBody());
    }

    public function testSaveTitleFormatSurfacesRepositoryFailureAs400(): void
    {
        $this->uiPresetRepository->method('saveTrackTitleFormat')
            ->willReturn(Result::invalidArgumentFailure('Title format name is required.')->withCategory('UiPresetRepository'));

        $response = $this->controller->saveTitleFormat(new Request('POST', '/x', [], [], ['name' => '', 'template' => '{codec}']));

        self::assertSame(400, $response->getStatusCode());
    }

    public function testDeleteTitleFormatRequiresAnId(): void
    {

        $response = $this->controller->deleteTitleFormat(new Request('DELETE', '/x'));

        self::assertSame(400, $response->getStatusCode());
    }

    public function testDeleteTitleFormatReturnsTheRemainingList(): void
    {
        $this->uiPresetRepository->expects($this->once())
            ->method('deleteTrackTitleFormat')
            ->with('7')
            ->willReturn(Result::successWithArray(['formats' => []]));

        $response = $this->controller->deleteTitleFormat(new Request('DELETE', '/x', [], [], [], ['id' => '7']));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"ok":true', $response->getBody());
    }

    private function request(): Request
    {
        return new Request('POST', '/x');
    }
    // The JSON envelope

    /**
     * Every refusal here answers `['ok' => false, 'error' => …]` and the track editor
     * branches on `ok` alone: on true it closes the format dialog and replaces its list
     * from `formats`. A mutation baseline found the flag flippable on all four failure
     * paths. The cases above assert the status and stop there. So a refused save closes
     * the dialog over an unchanged list, and the format the user typed is gone.
     *
     * `editTracksPreview` is not here: its refusals render the preview PANEL rather than a
     * JSON envelope.
     */
    #[DataProvider('trackEditorRefusals')]
    public function testEveryRefusalIsAWellFormedFailureEnvelope(
        string $method,
        int    $status,
        string $expectedError,
    ): void {
        $this->uiPresetRepository->method('saveTrackTitleFormat')
            ->willReturn(Result::databaseFailure('the presets table is locked'));

        $response = $this->call($method, $this->request());

        self::assertSame($status, $response->getStatusCode(), $method);
        $decoded = self::decodeEnvelope($response);
        self::assertFalse($decoded['ok'] ?? null, $method . ' must report ok=false');
        self::assertSame($expectedError, $decoded['error'] ?? null, $method);
        self::assertArrayNotHasKey('formats', $decoded, $method . ' must not hand back a list');
    }

    /** @return array<string, array{string, int, string}> */
    public static function trackEditorRefusals(): array
    {
        return [
            'a launch with no plan'         => ['editTracksLaunch', 400, 'A track-edit plan is required.'],
            'a delete with no id'           => ['deleteTitleFormat', 400, 'A title format ID is required.'],
            'a format save the repository refused' => ['saveTitleFormat', 400, ReaderMessage::DATABASE_ERROR],
        ];
    }

    /** …and a save that lands answers the success flag with the list beside it. */
    public function testASavedFormatIsAWellFormedSuccessEnvelope(): void
    {
        $this->uiPresetRepository->method('saveTrackTitleFormat')->willReturn(
            Result::successWithArray([
                'saved_preset_id' => 'fmt-7',
                'formats'         => [['id' => 'fmt-7', 'name' => 'Plain']],
            ], 'saved'),
        );

        $response = $this->controller->saveTitleFormat($this->request());

        self::assertSame(200, $response->getStatusCode());
        $decoded = self::decodeEnvelope($response);
        self::assertTrue($decoded['ok'] ?? null);
        self::assertSame('fmt-7', $decoded['saved_preset_id'] ?? null);
        self::assertSame([['id' => 'fmt-7', 'name' => 'Plain']], $decoded['formats'] ?? null);
        self::assertArrayNotHasKey('error', $decoded);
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
        self::assertIsArray($decoded, 'not a JSON envelope: ' . $response->getBody());

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /** The button of a file's fast read notice posts the files that wait, and gets each file's tracks as they are now. */
    public function testReadDetailedGivesTheTracksOfTheFilesItRead(): void
    {
        $asked = [];
        $this->detailedReads->method('read')->willReturnCallback(static function (array $ids) use (&$asked): Result {
            $asked[] = $ids;

            return Result::successWithArray([['mediaFileId' => 5, 'fastRead' => false, 'tracks' => [['id' => 1, 'codec' => 'DTS-HD MA']]]]);
        });

        $response = $this->controller->readDetailed(new Request('POST', '/', body: ['file_ids' => '[5,0,"6"]']));

        self::assertSame([[5, 6]], $asked);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['ok' => true, 'files' => [['mediaFileId' => 5, 'fastRead' => false, 'tracks' => [['id' => 1, 'codec' => 'DTS-HD MA']]]]], json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR));
        self::assertSame(400, $this->controller->readDetailed(new Request('POST', '/', body: ['file_ids' => 'nothing']))->getStatusCode());
    }
}
