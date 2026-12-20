<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\EpisodeTitles;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Models\MediaFile;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\RenameRuleEngine;
use App\Library\Rename\TemplateContext;
use App\Library\Rename\TemplateContextLoader;
use App\Library\Rename\TemplateContextSource;
use App\Library\Scanner\FilmFileRoleParser;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\MediaManagerUpdateOptionsResolver;
use App\MediaServer\Notify\AskConnectionsOptionsResolver;
use App\MediaServer\Notify\MediaServerNotifyOptionsResolver;
use App\MediaTable\Presets\UiPresetRepository;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Manage\RenameFiles;
use App\Web\Controllers\FileDialogController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\CsrfService;
use App\Web\Services\FilterVocabularyProvider;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Services\MediaTableContextResolver;
use App\Web\Services\PathActionPlanBuilder;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Files\UnreadableMediaFiles;
use Tests\Support\FileTransferFactory;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The bulk-rename dialog boundary. Two things matter here and both are pinned by
 * these tests: the POST is CSRF-gated before it launches anything, and only files
 * that still resolve to a live, on-disk record are eligible (an unavailable id
 * blocks the whole selection). The happy path launches
 * the plan-driven `rename-files` task and echoes the *advisory* optimistic names.
 * which must never contain a path separator, since those names are spliced straight
 * into the visible rows.
 *
 * MediaFileRepository / TaskHandler are mocked; the real RenameRuleEngine computes
 * the optimistic names so the numbering + separator-rejection logic is exercised for
 * real. The view layer is captured (not rendered) so error messages are assertable.
 */
#[AllowMockObjectsWithoutExpectations]
final class FileDialogControllerTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use UnreadableMediaFiles;
    /** The titles the test holds back as matched only by search, or null for none. */
    private ?\Tests\Support\MetadataProvider\FixedSearchMatchHolds $searchMatchHolds = null;

    private MediaFileRepository&MockObject $mediaFileRepository;
    private MediaFileScopeRepository&MockObject $mediaFileScopeRepository;
    private CsrfService&Stub $csrf;
    private ViewRenderer&Stub $viewRenderer;
    private TaskHandler&MockObject $taskHandler;
    private UiPresetRepository&Stub $uiPresetRepository;
    private Config&Stub $config;

    /** @var array{template: string, data: array<array-key, mixed>}|null */
    private ?array $rendered = null;

    /**
     * The payload the task handler was launched with, captured so the rename PLAN. The
     * thing the worker actually renames files from. Can be asserted whole.
     *
     * @var array<string, mixed>|null
     */
    private ?array $launchedPayload = null;

    /**
     * What findPrimaryEpisodeNumbersByIds() answers, by file id, or null for a failed read.
     *
     * @var array<int, array{season: int, episode: int}>|null
     */
    private ?array $episodes = [];

    /** @var list<\App\Connections\Registry\Connection> The connections the token list's catalog sees. */
    private array $connections = [];

    private string $dir;
    private string $fileA;
    private string $fileB;

    protected function setUp(): void
    {
        $this->mediaFileRepository = $this->createMock(MediaFileRepository::class);
        $this->mediaFileScopeRepository = $this->createMock(MediaFileScopeRepository::class);
        $this->csrf = self::createStub(CsrfService::class);
        $this->viewRenderer = self::createStub(ViewRenderer::class);
        $this->taskHandler = $this->createMock(TaskHandler::class);
        $this->config = self::createStub(Config::class);
        $this->config->method('settingInt')->willReturn(100);
        $this->csrf->method('ensureSessionToken')->willReturn('tok');

        // The dialog render loads rename presets; Result is final and cannot be
        // auto-mocked, so return a real success Result with an empty preset list.
        $this->uiPresetRepository = self::createStub(UiPresetRepository::class);
        $this->uiPresetRepository->method('getRenamePresets')->willReturn(
            Result::successWithArray(['presets' => []], 'test presets'),
        );

        $sep = DIRECTORY_SEPARATOR;
        $this->dir = str_replace('/', $sep, $this->createTemporaryDirectory('filedialog'));
        $this->fileA = $this->dir . $sep . 'alpha.mkv';
        $this->fileB = $this->dir . $sep . 'beta.mkv';
        file_put_contents($this->fileA, 'a');
        file_put_contents($this->fileB, 'b');

        $this->mediaFileRepository->method('findPrimaryEpisodeNumbersByIds')->willReturnCallback(
            fn(): Result => $this->episodes === null
                ? Result::databaseFailure('episode numbers unreadable')
                : Result::successWithArray($this->episodes),
        );

        $this->viewRenderer->method('render')->willReturnCallback(
            function (string $template, array $data): string {
                $this->rendered = ['template' => $template, 'data' => $data];
                return 'RENDERED:' . $template;
            },
        );
    }

    private function controller(?MediaFileScopeRepository $scope = null, ?TemplateContextSource $contexts = null, ?AppSettingsRepository $settings = null): FileDialogController
    {
        $mediaManagerResolver = new MediaManagerUpdateOptionsResolver(
            self::createStub(MediaManagerPathContexts::class),
            self::createStub(TitlePathResolver::class),
            new MediaManagerFileRenamers([]),
        );
        $mediaServerResolver = self::createStub(MediaServerNotifyOptionsResolver::class);
        $mediaServerResolver->method('resolve')->willReturn(['names' => [], 'reason' => 'No media server.']);

        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn(new SqliteConnection(':memory:'));
        $loader = new TemplateContextLoader(
            $library,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
            new FilmFileRoleParser(),
        );
        if ($settings === null) {
            $settings = self::createStub(AppSettingsRepository::class);
            $settings->method('upsertRaw')->willReturn(Result::successWithBool(false, 'already current'));
        }

        return new FileDialogController(
            $this->mediaFileRepository,
            $scope ?? $this->mediaFileScopeRepository,
            $this->csrf,
            $this->viewRenderer,
            self::createStub(LoggerInterface::class),
            new RenameRuleEngine(),
            $this->taskHandler,
            self::createStub(ResultHandler::class),
            $this->uiPresetRepository,
            $this->config,
            new AskConnectionsOptionsResolver($mediaManagerResolver, $mediaServerResolver),
            ProbeGuardFactory::probesEverything(),
            $contexts ?? $loader,
            $settings,
            new FilterVocabularyProvider(
                self::createStub(LibraryRepository::class),
                self::createStub(MediaTableContextResolver::class),
                self::createStub(ResultHandler::class),
                new MediaServerGroupVisibility(StubConnectionRegistry::of($this->connections)->providers()),
                self::createStub(\App\Config\Registry\LibraryRegistry::class),
            ),
            new \App\Library\Rename\SubtitleRenamePolicy(new \App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser(new \App\Core\Utils\LanguageUtils()), new RenameRuleEngine()),
            new \App\Library\Rename\RenameEditEngine(new \App\Library\Rename\SubtitleRenamePolicy(new \App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser(new \App\Core\Utils\LanguageUtils()), new RenameRuleEngine()), new RenameRuleEngine()),
            \Tests\Support\FileTransferFactory::sidecarFiles(),
            new TaskRegistry(),
            FileTransferFactory::renamedNameFitter(),
            $this->searchMatchHolds ?? \Tests\Support\MetadataProvider\FixedSearchMatchHolds::none(),
            new \App\Library\Rename\TypedFileName(self::createStub(\App\Library\Extensions\ExtensionGroups::class)),
        );
    }

    private function file(int $id, string $path, ?string $deletedAt = null, int $modified = 0): MediaFile
    {
        return new MediaFile(
            id: $id,
            mediaItemId: 1,
            libraryId: 1,
            filePath: $path,
            filename: basename($path),
            fileExtension: 'mkv',
            fileSize: 1,
            edgeHash: null,
            fileMtime: $modified,
            deletedAt: $deletedAt,
            deletedReason: null,
            createdAt: '',
        );
    }

    /** Map id to MediaFile (or null) for findFileById. */
    private function repoReturns(MediaFile ...$files): void
    {
        $byId = [];
        foreach ($files as $f) {
            $byId[$f->id] = $f;
        }
        $this->mediaFileRepository->method('findFileById')
            ->willReturnCallback(FileLookup::answering(static fn(int $id): ?MediaFile => $byId[$id] ?? null));
    }

    /** @return array<array-key, mixed> */
    private function renderedData(): array
    {
        self::assertNotNull($this->rendered, 'expected the controller to render a dialog');
        return $this->rendered['data'];
    }

    private function renderedError(): string
    {
        $message = $this->renderedData()['errorMessage'] ?? null;
        self::assertIsString($message);
        return $message;
    }

    /**
     * Decode the `ctx:filesRenamed` payload off the HX-Trigger-After-Swap header.
     *
     * @return list<array<string, mixed>>
     */
    private function renamedFromTrigger(Response $response): array
    {
        $trigger = $response->getHeaders()['HX-Trigger-After-Swap'] ?? null;
        self::assertIsString($trigger);
        $decoded = json_decode($trigger, true);
        self::assertIsArray($decoded);
        $event = $decoded['ctx:filesRenamed'] ?? null;
        self::assertIsArray($event);
        $renamed = $event['renamed'] ?? null;
        self::assertIsArray($renamed);
        $out = [];
        foreach ($renamed as $row) {
            self::assertIsArray($row);
            /** @var array<string, mixed> $row */
            $out[] = $row;
        }
        return $out;
    }

    // bulkRenameDialogPartial (GET)

    public function testDialogRejectsAnEmptySelection(): void
    {
        $response = $this->controller()->bulkRenameDialogPartial(
            new Request('GET', '/partials/ctx-dialog/bulk-rename'),
        );

        self::assertStringContainsString('No files selected.', $response->getBody());
        self::assertNull($this->rendered);
    }

    /**
     * A file read the database did not answer is not a file the library lost, so Bulk Rename
     * says the database did not answer and offers nothing to run, and the post launches nothing.
     */
    public function testABulkRenameWhoseFileReadFailsSaysTheDatabaseDidNotAnswer(): void
    {
        $unreadable = $this->unreadableMediaFiles($this->createTemporaryDirectory('unreadable'));
        $this->mediaFileRepository->method('findFileById')->willReturnCallback(static fn(int $id): mixed => $unreadable->findFileById($id));
        $this->taskHandler->expects(self::never())->method('launch');

        $dialog = $this->controller()->bulkRenameDialogPartial(
            new Request('GET', '/partials/ctx-dialog/bulk-rename', ['file_ids' => ['7', '8']]),
        );
        $post = $this->controller()->bulkRenameDialogPost(new Request('POST', '/partials/ctx-dialog/bulk-rename', body: ['file_ids' => ['7'], 'prefix' => 'x']));

        self::assertSame(
            [true, true, null],
            [str_contains($dialog->getBody(), PathActionPlanBuilder::DATABASE_SILENT), str_contains($post->getBody(), PathActionPlanBuilder::DATABASE_SILENT), $this->rendered],
        );
    }

    /**
     * The dialog draws a row for every file, about 5 KB each, and 10,000 files ran PHP out of
     * memory, so past BULK_RENAME_MAX_FILES it says why it does not open before it reads any.
     */
    public function testDialogRefusesASelectionPastItsCeilingBeforeReadingIt(): void
    {
        $this->mediaFileRepository->expects(self::never())->method('findFileById');
        $ids = array_map(strval(...), range(1, SettingsRegistry::BULK_RENAME_MAX_FILES + 1));

        $response = $this->controller()->bulkRenameDialogPartial(
            new Request('GET', '/partials/ctx-dialog/bulk-rename', ['file_ids' => $ids]),
        );

        self::assertStringContainsString('Bulk Rename opens at most 5,000 files at once, and this selection holds 5,001. Select fewer files, or rename one season folder of a show at a time.', $response->getBody());
        self::assertNull($this->rendered);
    }

    public function testDialogReportsWhenNoSelectedFileIsStillValid(): void
    {
        // The id resolves, but the record is soft-deleted to not renameable.
        $this->repoReturns($this->file(7, $this->fileA, deletedAt: '2026-01-01'));

        $response = $this->controller()->bulkRenameDialogPartial(
            new Request('GET', '/partials/ctx-dialog/bulk-rename', ['file_ids' => ['7']]),
        );

        self::assertStringContainsString('None of the selected files is in the library.', $response->getBody());
        self::assertNull($this->rendered);
    }

    public function testDialogRendersTheValidFilesForRenaming(): void
    {
        $this->repoReturns($this->file(7, $this->fileA), $this->file(8, $this->fileB));

        $this->controller()->bulkRenameDialogPartial(
            new Request('GET', '/partials/ctx-dialog/bulk-rename', ['file_ids' => ['7', '8']]),
        );

        self::assertSame('partials/ctx-dialog-bulk-rename.php', $this->rendered['template'] ?? null);
        $files = $this->renderedData()['files'];
        self::assertIsArray($files);
        self::assertCount(2, $files);
        self::assertSame(true, $this->renderedData()['keepOriginalExtension']);
        self::assertSame(false, $this->renderedData()['numberConflicts']);
        self::assertSame(RenameRuleEngine::caseVocabulary(), $this->renderedData()['caseVocabulary']);
    }

    /**
     * The dialog reads every library field for its first file alone, whose values the token
     * builder shows, and only the core values for the rest, because every field of 1,000 files
     * took 5.7 seconds. It names the fields every file already holds, so the script asks only
     * for the others.
     */
    public function testTheDialogReadsEveryFieldForItsFirstFileAlone(): void
    {
        $this->repoReturns($this->file(7, $this->fileA), $this->file(8, $this->fileB));
        $contexts = new RecordingTemplateContextSource();

        $this->controller(contexts: $contexts)->bulkRenameDialogPartial(
            new Request('GET', '/partials/ctx-dialog/bulk-rename', ['file_ids' => ['7', '8']]),
        );

        self::assertSame([[[7, 8], []], [[7], null]], $contexts->asked);
        $loaded = $this->renderedData()['templateContexts'];
        self::assertIsArray($loaded);
        self::assertIsArray($loaded['7'] ?? null);
        self::assertIsArray($loaded['8'] ?? null);
        self::assertSame(['music.album' => 'Every field'], $loaded['7']['values'] ?? null);
        self::assertSame(['seriestitle' => 'Core'], $loaded['8']['values'] ?? null);
        self::assertSame(TemplateContextLoader::SUPPORTED_FIELDS, $this->renderedData()['loadedFields']);
    }

    /**
     * A file whose title's only match is one TMDB found by searching its name carries the sentence
     * the preview shows in place of a new name, because the run leaves it as it is, and another
     * file carries none.
     */
    public function testAFileOfATitleMatchedOnlyBySearchCarriesWhyItKeepsItsName(): void
    {
        $this->repoReturns($this->file(7, $this->fileA), $this->file(8, $this->fileB));
        $this->searchMatchHolds = new \Tests\Support\MetadataProvider\FixedSearchMatchHolds([40 => ['TMDB']], [8 => 40]);

        $this->controller(contexts: new RecordingTemplateContextSource())->bulkRenameDialogPartial(
            new Request('GET', '/partials/ctx-dialog/bulk-rename', ['file_ids' => ['7', '8']]),
        );

        $loaded = $this->renderedData()['templateContexts'];
        self::assertIsArray($loaded);
        self::assertArrayNotHasKey('held', Cast::toStringKeyedArray($loaded['7'] ?? []));
        self::assertSame(
            NameMark::fromStars('The title\'s TMDB match must be confirmed first. Confirm it in *Metadata Matches*, in the *Edit* menu of the title\'s right-click menu.'),
            Cast::toStringKeyedArray($loaded['8'] ?? [])['held'] ?? null,
        );
    }

    /** The field-values route reads only the fields it is asked for, and those a template may name. */
    public function testTheFieldValuesRouteReadsOnlyTheFieldsAskedFor(): void
    {
        $contexts = new RecordingTemplateContextSource();

        $response = $this->controller(contexts: $contexts)->bulkRenameFieldValues($this->postWith([
            'file_ids' => '[7, 8, "x"]', 'fields' => '["music.album", "file.file_path", "nothing"]',
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([[[7, 8], ['music.album']]], $contexts->asked);
        self::assertSame(
            ['ok' => true, 'data' => ['values' => ['7' => ['music.album' => 'Discovery'], '8' => ['music.album' => null]]]],
            json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR),
        );

        $none = new RecordingTemplateContextSource();
        $empty = $this->controller(contexts: $none)->bulkRenameFieldValues($this->postWith(['file_ids' => '[7]', 'fields' => '["file.file_path"]']));
        self::assertSame([], $none->asked, 'A blocked field alone reads nothing.');
        self::assertSame(['ok' => true, 'data' => ['values' => []]], json_decode($empty->getBody(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testDialogGivesEachRowItsModifiedTimeAndEpisodeNumbers(): void
    {
        $this->repoReturns($this->file(7, $this->fileA, modified: 1700), $this->file(8, $this->fileB, modified: 1600));
        $this->episodes = [8 => ['season' => 2, 'episode' => 5]];

        $this->controller()->bulkRenameDialogPartial(
            new Request('GET', '/partials/ctx-dialog/bulk-rename', ['file_ids' => ['7', '8']]),
        );

        $files = $this->renderedData()['files'];
        self::assertIsArray($files);
        self::assertSame([1700, 1600], array_column($files, 'modified'));
        self::assertSame([8 => ['season' => 2, 'episode' => 5]], $this->renderedData()['episodes']);
    }

    /** Each video row carries its sidecars from the folder, and the folder's names for the conflict check. */
    public function testDialogListsEachVideosSidecars(): void
    {
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'alpha.en.srt', 's');
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'alpha.nfo', 'n');
        $subtitle = $this->dir . DIRECTORY_SEPARATOR . 'alpha.en.srt';
        $this->repoReturns($this->file(7, $this->fileA), $this->file(8, $this->fileB), $this->file(9, $subtitle));

        $this->controller()->bulkRenameDialogPartial(
            new Request('GET', '/partials/ctx-dialog/bulk-rename', ['file_ids' => ['7', '8', '9']]),
        );

        self::assertSame([7 => ['alpha.en.srt', 'alpha.nfo']], $this->renderedData()['sidecars']);
        self::assertSame([dirname($this->fileA) => ['alpha.en.srt', 'alpha.mkv', 'alpha.nfo', 'beta.mkv']], $this->renderedData()['folderNames']);
        self::assertArrayHasKey('renameSidecars', $this->renderedData());
    }

    /** Rename sidecars reaches the plan with the checked files no entry names, and is remembered. */
    public function testRenameSidecarsReachesThePlanAndIsRemembered(): void
    {
        $this->repoReturns($this->file(7, $this->fileA), $this->file(8, $this->fileB));
        $settings = $this->createMock(AppSettingsRepository::class);
        $remembered = [];
        $settings->method('upsertRaw')->willReturnCallback(function (string $key, string $value) use (&$remembered): Result {
            $remembered[$key] = $value;

            return Result::successWithBool(true, 'saved');
        });

        $this->controller(settings: $settings)->bulkRenameDialogPost($this->postWith([
            'file_ids' => ['7', '8'],
            'ordered_file_ids' => ['7', '8'],
            'mode' => 'name_list',
            'name_list' => "new-alpha.mkv\n",
            'rename_sidecars' => '1',
        ]));

        $plan = $this->launchedPlan();
        self::assertTrue($plan['rename_sidecars']);
        self::assertSame([$this->fileB], $plan['held_paths']);
        self::assertSame('1', $remembered['ui.bulk_rename_sidecars'] ?? null);
    }

    public function testRenameSidecarsOffSendsNoHeldPathsAndStaysOutOfTheRules(): void
    {
        $this->repoReturns($this->file(7, $this->fileA));

        $this->controller()->bulkRenameDialogPost($this->postWith(['file_ids' => ['7'], 'prefix' => 'x']));

        $plan = $this->launchedPlan();
        self::assertFalse($plan['rename_sidecars']);
        self::assertArrayNotHasKey('held_paths', $plan);
        self::assertIsArray($plan['rules']);
        self::assertArrayNotHasKey('rename_sidecars', $plan['rules']);
    }

    public function testDialogStillOpensWhenTheEpisodeNumbersCannotBeRead(): void
    {
        $this->repoReturns($this->file(7, $this->fileA));
        $this->episodes = null;

        $this->controller()->bulkRenameDialogPartial(
            new Request('GET', '/partials/ctx-dialog/bulk-rename', ['file_ids' => ['7']]),
        );

        self::assertSame([], $this->renderedData()['episodes']);
        self::assertSame('', $this->renderedError());
    }

    public function testDialogRefusesASelectionWithAnUnavailableFile(): void
    {
        $this->repoReturns($this->file(7, $this->fileA), $this->file(8, $this->fileB, deletedAt: '2026-01-01'));

        $response = $this->controller()->bulkRenameDialogPartial(
            new Request('GET', '/partials/ctx-dialog/bulk-rename', ['file_ids' => ['7', '8']]),
        );

        self::assertStringContainsString('1 selected file is unavailable', $response->getBody());
        self::assertNull($this->rendered);
    }

    public function testTheFieldPickerShowsTheCatalogAndDisablesUnsafeValues(): void
    {
        $this->repoReturns($this->file(7, $this->fileA));

        $this->controller()->bulkRenameDialogPartial(
            new Request('GET', '/partials/ctx-dialog/bulk-rename', ['file_ids' => ['7']]),
        );

        $groups = $this->renderedData()['fieldGroups'];
        self::assertIsArray($groups);
        self::assertContains('Season', array_column($groups, 'label'));
        self::assertContains('Episode', array_column($groups, 'label'));
        self::assertNotContains('Season / Disc', array_column($groups, 'label'));
        $optionsByKey = [];
        foreach ($groups as $group) {
            self::assertIsArray($group);
            foreach ((array) ($group['options'] ?? []) as $option) {
                self::assertIsArray($option);
                $columnKey = $option['column_key'] ?? null;
                self::assertIsString($columnKey);
                $optionsByKey[$columnKey] = $option;
            }
        }
        self::assertArrayHasKey('music.musicbrainz_recording_id', $optionsByKey);
        self::assertFalse($optionsByKey['music.musicbrainz_recording_id']['disabled']);
        self::assertArrayHasKey('audio.sampling_rate', $optionsByKey);
        self::assertFalse($optionsByKey['audio.sampling_rate']['disabled']);
        self::assertTrue($optionsByKey['file.file_path']['disabled']);
        self::assertTrue($optionsByKey['title.title_path']['disabled']);
        self::assertTrue($optionsByKey['general.extra']['disabled']);
        self::assertTrue($optionsByKey['calc_file.item_file_count']['disabled']);
    }

    /**
     * The token list reads the column builder's catalog, so each group says whether it has what
     * it needs: with Radarr alone the media manager's Title has its rows and its Season / Disc does
     * not, and a provider's Details group names the setting that brings it.
     */
    public function testTheFieldGroupsCarryTheBuildersAvailability(): void
    {
        $this->connections = [StubConnectionRegistry::connection('radarr')];
        $this->repoReturns($this->file(7, $this->fileA));

        $this->controller()->bulkRenameDialogPartial(
            new Request('GET', '/partials/ctx-dialog/bulk-rename', ['file_ids' => ['7']]),
        );

        $groups = [];
        foreach (Cast::toList($this->renderedData()['fieldGroups']) as $group) {
            $group = Cast::toStringKeyedArray($group);
            $groups[Cast::toString($group['key'] ?? '')] = $group;
        }
        self::assertTrue($groups['file']['available']);
        self::assertTrue($groups['mediamanager_title']['available']);
        self::assertFalse($groups['mediamanager_volume']['available']);
        self::assertSame('Sonarr or Lidarr', $groups['mediamanager_volume']['required_connection']);
        self::assertFalse($groups['plex_title']['available']);
        self::assertSame('Plex', $groups['plex_title']['required_connection']);
        self::assertFalse($groups['themoviedb_details']['available']);
        self::assertSame('Set Details to Keep to Detailed in the settings of a TMDB connection to use this source.', $groups['themoviedb_details']['unavailable_title']);
        self::assertArrayNotHasKey('unavailable_title', $groups['file']);
    }

    // bulkRenameDialogPost

    public function testPostRejectsAnEmptySelection(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->taskHandler->expects(self::never())->method('launch');

        $this->controller()->bulkRenameDialogPost(new Request(
            'POST',
            '/partials/ctx-dialog/bulk-rename',
            [],
            [],
            ['prefix' => 'New-'],
        ));

        self::assertSame('No files selected.', $this->renderedError());
    }

    public function testPostRejectsANoOpRuleSet(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->repoReturns($this->file(7, $this->fileA));
        $this->taskHandler->expects(self::never())->method('launch');

        // Every rule field left at its neutral default to RenameRules::isNoop().
        $this->controller()->bulkRenameDialogPost(new Request(
            'POST',
            '/partials/ctx-dialog/bulk-rename',
            [],
            [],
            ['file_ids' => ['7']],
        ));

        self::assertStringContainsString('No rename rules are set', $this->renderedError());
    }

    public function testPostRejectsWhenNoSelectedFileIsValid(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        // Real rules, but the only file is off-disk (record present, file missing).
        $this->repoReturns($this->file(7, $this->dir . DIRECTORY_SEPARATOR . 'ghost.mkv'));
        $this->taskHandler->expects(self::never())->method('launch');

        $this->controller()->bulkRenameDialogPost(new Request(
            'POST',
            '/partials/ctx-dialog/bulk-rename',
            [],
            [],
            ['file_ids' => ['7'], 'prefix' => 'New-'],
        ));

        self::assertSame('1 selected file is unavailable, so refresh the selection before renaming.', $this->renderedError());
    }

    public function testPostDoesNotLaunchPartOfAnUnavailableSelection(): void
    {
        $this->repoReturns($this->file(7, $this->fileA), $this->file(8, $this->fileB, deletedAt: '2026-01-01'));
        $this->taskHandler->expects(self::never())->method('launch');

        $this->controller()->bulkRenameDialogPost($this->postWith([
            'file_ids' => ['7', '8'],
            'prefix' => 'New-',
        ]));

        self::assertSame('1 selected file is unavailable, so refresh the selection before renaming.', $this->renderedError());
        $files = $this->renderedData()['files'];
        self::assertIsArray($files);
        self::assertCount(1, $files);
    }

    public function testPostLaunchesTheRenameTaskAndEchoesOptimisticNames(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->repoReturns($this->file(7, $this->fileA), $this->file(8, $this->fileB));

        $captured = null;
        $this->taskHandler->expects(self::once())->method('launch')
            ->willReturnCallback(function (array $input) use (&$captured): Result {
                $captured = $input;
                return Result::successWithInt(1);
            });

        $response = $this->controller()->bulkRenameDialogPost(new Request(
            'POST',
            '/partials/ctx-dialog/bulk-rename',
            [],
            [],
            ['file_ids' => ['7', '8'], 'prefix' => 'New-'],
        ));

        self::assertSame(200, $response->getStatusCode());

        // The task is launched in rules mode with an entry per valid file, in order.
        self::assertIsArray($captured);
        self::assertSame(TaskKeys::of(RenameFiles::class), $captured['task_key']);
        $plan = $captured['plan'];
        self::assertIsArray($plan);
        self::assertSame('rules', $plan['mode']);
        $entries = $plan['entries'];
        self::assertIsArray($entries);
        self::assertCount(2, $entries);

        // Optimistic UI names travel back on the HX trigger header, prefixed as asked.
        $renamed = $this->renamedFromTrigger($response);
        self::assertSame('New-alpha.mkv', $renamed[0]['newFilename']);
        self::assertSame(7, $renamed[0]['fileId']);
        self::assertSame('New-beta.mkv', $renamed[1]['newFilename']);
    }

    /** An episode name of 302 bytes, whose title carries the excess. */
    private const string LONG_NAME = 'Show (2020) - S01E01 - Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title [WEBDL-1080p][x264]-GRP.mkv';

    /** The dialog's Long Name Handling choice reaches the run as its option, and stays out of the rules. */
    public function testPostLaunchesWithTheLongNamesChoice(): void
    {
        $this->repoReturns($this->file(7, $this->fileA));
        $captured = null;
        $this->taskHandler->expects(self::once())->method('launch')
            ->willReturnCallback(function (array $input) use (&$captured): Result {
                $captured = $input;
                return Result::successWithInt(1);
            });

        $this->controller()->bulkRenameDialogPost($this->postWith(['file_ids' => ['7'], 'prefix' => 'New-', 'long_names' => 'refuse']));

        self::assertIsArray($captured);
        self::assertSame(['long_names' => 'refuse'], $captured['options']);
        $plan = $captured['plan'];
        self::assertIsArray($plan);
        self::assertIsArray($plan['rules']);
        self::assertArrayNotHasKey('long_names', $plan['rules']);
    }

    /** A missing or unknown choice launches with File Naming Setting. */
    public function testPostLaunchesWithAppSettingForAnUnknownChoice(): void
    {
        $this->repoReturns($this->file(7, $this->fileA));
        $captured = null;
        $this->taskHandler->method('launch')->willReturnCallback(function (array $input) use (&$captured): Result {
            $captured = $input;
            return Result::successWithInt(1);
        });

        $this->controller()->bulkRenameDialogPost($this->postWith(['file_ids' => ['7'], 'prefix' => 'New-', 'long_names' => 'shorten_somehow']));

        self::assertIsArray($captured);
        self::assertSame(['long_names' => 'app_setting'], $captured['options']);
    }

    /** The choice survives an inline error, so the dialog shows it again. */
    public function testTheLongNamesChoiceSurvivesAnInlineError(): void
    {
        $this->repoReturns($this->file(7, $this->fileA));
        $this->taskHandler->expects(self::never())->method('launch');

        $this->controller()->bulkRenameDialogPost($this->postWith(['file_ids' => ['7'], 'long_names' => 'fit_windows_paths']));

        $rules = $this->renderedData()['rules'];
        self::assertIsArray($rules);
        self::assertSame('fit_windows_paths', $rules['long_names']);
    }

    /** The optimistic names are the ones the run writes, and a refused one is left out. */
    public function testOptimisticNamesAreFittedUnderTheChoice(): void
    {
        $this->repoReturns($this->file(7, $this->fileA));
        $this->taskHandler->method('launch')->willReturn(Result::successWithInt(1));
        $prefix = substr(self::LONG_NAME, 0, -strlen('alpha.mkv') - 40);

        $fitted = $this->renamedFromTrigger($this->controller()->bulkRenameDialogPost($this->postWith(['file_ids' => ['7'], 'prefix' => $prefix])));
        $refused = $this->renamedFromTrigger($this->controller()->bulkRenameDialogPost($this->postWith(['file_ids' => ['7'], 'prefix' => $prefix, 'long_names' => 'refuse'])));

        self::assertCount(1, $fitted);
        self::assertIsString($fitted[0]['newFilename']);
        self::assertLessThanOrEqual(255, strlen($fitted[0]['newFilename']));
        self::assertStringEndsWith('....mkv', $fitted[0]['newFilename']);
        self::assertSame([], $refused);
    }

    /** The preview asks for each new name as the run would write it, in the order asked. */
    public function testFittedNamesAnswerEachNameAsTheRunWritesIt(): void
    {
        $this->repoReturns($this->file(7, $this->fileA), $this->file(8, $this->fileB));
        $names = json_encode([
            ['id' => 7, 'name' => 'short.mkv'],
            ['id' => 8, 'name' => self::LONG_NAME],
            ['id' => 9, 'name' => 'unknown.mkv'],
            ['id' => 7, 'name' => 'sub/dir.mkv'],
        ], JSON_THROW_ON_ERROR);

        $fitted = $this->fittedNames(['names' => $names]);
        $refused = $this->fittedNames(['names' => $names, 'long_names' => 'refuse']);

        self::assertSame('the new name is too long', $fitted['reason']);
        self::assertSame([7, 8], array_column($fitted['names'], 'id'));
        self::assertSame(['short.mkv', ''], [$fitted['names'][0]['fitted'], $fitted['names'][0]['refusal']]);
        self::assertStringEndsWith('... [WEBDL-1080p][x264]-GRP.mkv', $fitted['names'][1]['fitted']);
        self::assertSame('', $fitted['names'][1]['refusal']);
        self::assertSame('short.mkv', $refused['names'][0]['fitted']);
        self::assertSame('', $refused['names'][1]['fitted']);
        self::assertStringEndsWith(NameMark::fromStars('the *Long Name Handling* option of this task.'), $refused['names'][1]['refusal']);
    }

    /**
     * A preview of a template cuts a name of two episodes whose titles hold " and " where the first
     * title ends, by the titles of the file's episodes, as the run cuts a name its template wrote.
     * Any other preview cuts the joined titles at their end.
     */
    public function testATemplatePreviewCutsByTheTitlesOfTheFilesEpisodes(): void
    {
        $this->repoReturns($this->file(7, $this->fileA));
        $first = 'Pride and Prejudice ' . str_repeat('a', 100);
        $name = 'Show - S01E01E02 - ' . $first . ' and Second ' . str_repeat('b', 120) . '.mkv';
        $contexts = new class implements TemplateContextSource {
            #[\Override]
            public function load(array $mediaFileIds, ?array $fieldKeys = null): Result
            {
                return Result::successWithArray([7 => TemplateContext::fromArray([], null, new EpisodeTitles([], ['Pride and Prejudice ' . str_repeat('a', 100), 'Second ' . str_repeat('b', 120)]))], 'Fixed contexts.');
            }
        };
        $names = json_encode([['id' => 7, 'name' => $name]], JSON_THROW_ON_ERROR);

        $template = $this->controller(contexts: $contexts)->bulkRenameFittedNames($this->postWith(['names' => $names, 'template' => '1']));
        $other = $this->controller(contexts: $contexts)->bulkRenameFittedNames($this->postWith(['names' => $names]));

        self::assertSame('Show - S01E01E02 - ' . $first . '....mkv', self::firstFitted($template));
        self::assertStringStartsWith('Show - S01E01E02 - ' . $first . ' and Second b', self::firstFitted($other));
    }

    private static function firstFitted(Response $response): string
    {
        $payload = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertIsArray($payload['data']);
        self::assertIsArray($payload['data']['names']);
        self::assertIsArray($payload['data']['names'][0]);

        return Cast::toString($payload['data']['names'][0]['fitted'] ?? '');
    }

    public function testFittedNamesRejectAPayloadThatIsNotAList(): void
    {
        $response = $this->controller()->bulkRenameFittedNames($this->postWith(['names' => 'not json']));

        self::assertSame(400, $response->getStatusCode());
    }

    /** A field is held to the limit of members in one object that holds for the body it came in. */
    public function testFittedNamesAreNotReadFromAnObjectPastTheMemberLimit(): void
    {
        $members = [];
        for ($index = 0; $index <= SettingsRegistry::REQUEST_BODY_MAX_OBJECT_MEMBERS; $index++) {
            $members[] = '"k' . $index . '":1';
        }
        $names = '[{' . implode(',', $members) . '}]';

        $response = $this->controller()->bulkRenameFittedNames($this->postWith(['names' => $names]));

        self::assertSame(400, $response->getStatusCode());
    }

    /**
     * The decoded data of a fitted-names answer.
     *
     * @param array<string, string> $fields
     * @return array{names: list<array{id: int, name: string, fitted: string, refusal: string}>, reason: string}
     */
    private function fittedNames(array $fields): array
    {
        $response = $this->controller()->bulkRenameFittedNames($this->postWith($fields));
        self::assertSame(200, $response->getStatusCode());
        $payload = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertTrue($payload['ok']);
        $data = $payload['data'];
        self::assertIsArray($data);
        self::assertIsArray($data['names']);
        $names = [];
        foreach ($data['names'] as $item) {
            self::assertIsArray($item);
            $names[] = [
                'id'      => Cast::toInt($item['id'] ?? 0),
                'name'    => Cast::toString($item['name'] ?? ''),
                'fitted'  => Cast::toString($item['fitted'] ?? ''),
                'refusal' => Cast::toString($item['refusal'] ?? ''),
            ];
        }

        return ['names' => $names, 'reason' => Cast::toString($data['reason'] ?? '')];
    }

    public function testSubtitleTagPreferenceReachesTheWorkerAndOptimisticPreview(): void
    {
        $path = $this->dir . DIRECTORY_SEPARATOR . 'old.en.forced.srt';
        file_put_contents($path, 'subtitle');
        $this->repoReturns($this->file(7, $path));
        $captured = null;
        $this->taskHandler->expects(self::once())->method('launch')
            ->willReturnCallback(function (array $input) use (&$captured): Result {
                $captured = $input;
                return Result::successWithInt(1);
            });
        $response = $this->controller()->bulkRenameDialogPost($this->postWith([
            'file_ids' => ['7'], 'suffix' => '.1', 'preserve_subtitle_tags' => '1',
        ]));

        self::assertIsArray($captured);
        self::assertArrayHasKey('plan', $captured);
        $plan = $captured['plan'];
        self::assertIsArray($plan);
        self::assertTrue($plan['preserve_subtitle_tags']);
        self::assertIsArray($plan['rules']);
        self::assertArrayNotHasKey('preserve_subtitle_tags', $plan['rules']);
        self::assertSame([['fileId' => 7, 'newFilename' => 'old.1.en.forced.srt']], $this->renamedFromTrigger($response));
    }

    public function testSubtitleTagPreferenceSurvivesAnInlineError(): void
    {
        $this->repoReturns($this->file(7, $this->fileA));
        $this->taskHandler->expects(self::never())->method('launch');
        $this->controller()->bulkRenameDialogPost($this->postWith([
            'file_ids' => ['7'], 'preserve_subtitle_tags' => '1',
        ]));
        $rules = $this->renderedData()['rules'];
        self::assertIsArray($rules);
        self::assertTrue($rules['preserve_subtitle_tags']);
        $this->controller()->bulkRenameDialogPost($this->postWith(['file_ids' => ['7']]));
        $rules = $this->renderedData()['rules'];
        self::assertIsArray($rules);
        self::assertFalse($rules['preserve_subtitle_tags']);
    }

    public function testPostLaunchesTemplateModeWithTheTemplateString(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->repoReturns($this->file(7, $this->fileA));

        $captured = null;
        $this->taskHandler->expects(self::once())->method('launch')
            ->willReturnCallback(function (array $input) use (&$captured): Result {
                $captured = $input;
                return Result::successWithInt(1);
            });

        $this->controller()->bulkRenameDialogPost(new Request(
            'POST',
            '/partials/ctx-dialog/bulk-rename',
            [],
            [],
            [
                'file_ids' => ['7'],
                'mode' => 'template',
                'template' => '{Series Title}',
            ],
        ));

        self::assertIsArray($captured);
        $plan = $captured['plan'];
        self::assertIsArray($plan);
        self::assertSame('template', $plan['mode']);
        self::assertSame('{Series Title}', $plan['template']);
    }

    /** The worked example: 15 characters off the start, then 9 off the end. */
    private const string BLACK_CLOVER_EDITS = '{"items":[{"anchor":"start","offset":0,"remove":15,"insert":""},'
        . '{"anchor":"end","offset":0,"remove":9,"insert":""}],"include_extension":false}';

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function editedModes(): array
    {
        return [
            'rules'    => [['mode' => 'current_name', 'prefix' => 'Black '], 'rules'],
            'list'     => [['mode' => 'name_list', 'ordered_file_ids' => ['7'], 'name_list' => "Black Clover - 003 - Patreon reaction.mkv\n"], 'explicit'],
            'template' => [['mode' => 'template', 'template' => '{Series Title}'], 'template'],
        ];
    }

    /**
     * Rules, List and Template ignore the edits field and preview only their own names.
     *
     * @param array<string, mixed> $fields
     */
    #[DataProvider('editedModes')]
    public function testOtherModesIgnorePostedEdits(array $fields, string $planMode): void
    {
        $path = $this->dir . DIRECTORY_SEPARATOR . 'Clover - 003 - Patreon reaction.mkv';
        file_put_contents($path, 'video');
        $this->repoReturns($this->file(7, $path));

        $response = $this->controller()->bulkRenameDialogPost($this->postWith([
            ...$fields, 'file_ids' => ['7'], 'edits' => self::BLACK_CLOVER_EDITS,
        ]));

        $plan = $this->launchedPlan();
        self::assertSame($planMode, $plan['mode']);
        self::assertArrayNotHasKey('edits', $plan);
        if ($planMode === 'template') {
            // The in-memory loader has no rows, so the template has no optimistic names.
            self::assertSame([], $this->renamedFromTrigger($response));
            return;
        }
        if ($planMode === 'explicit') {
            $entries = $plan['entries'];
            self::assertIsArray($entries);
            self::assertIsArray($entries[0]);
            self::assertSame('Black Clover - 003 - Patreon reaction.mkv', $entries[0]['new_name'] ?? null, 'the worker uses the List name');
        }
        self::assertSame([['fileId' => 7, 'newFilename' => 'Black Clover - 003 - Patreon reaction.mkv']], $this->renamedFromTrigger($response));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function leadingDotModes(): array
    {
        return ['edit' => [['mode' => 'edit']]];
    }

    /**
     * A name the edits leave starting with a dot is skipped by the worker, so it is no optimistic rename.
     *
     * @param array<string, mixed> $fields
     */
    #[DataProvider('leadingDotModes')]
    public function testANameLeftStartingWithADotIsNoOptimisticRename(array $fields): void
    {
        $path = $this->dir . DIRECTORY_SEPARATOR . 'Film.Name.mkv';
        file_put_contents($path, 'video');
        $this->repoReturns($this->file(7, $path));
        $contexts = new class implements TemplateContextSource {
            #[\Override]
            public function load(array $mediaFileIds, ?array $fieldKeys = null): Result
            {
                return Result::successWithArray([7 => TemplateContext::fromArray(['seriestitle' => 'Film'])], 'Fixed contexts.');
            }
        };

        $response = $this->controller(contexts: $contexts)->bulkRenameDialogPost($this->postWith([
            ...$fields, 'file_ids' => ['7'],
            'edits' => '{"items":[{"anchor":"start","offset":0,"remove":4,"insert":""}]}',
        ]));

        $entries = $this->launchedPlan()['entries'] ?? null;
        self::assertIsArray($entries);
        self::assertCount(1, $entries, 'the worker reports the skip');
        self::assertSame([], $this->renamedFromTrigger($response));
    }

    /**
     * Edits that empty the editable part make the worker skip the file, so it is no optimistic rename.
     *
     * @param array<string, mixed> $fields
     */
    #[DataProvider('leadingDotModes')]
    public function testEditsThatEmptyTheNameAreNoOptimisticRename(array $fields): void
    {
        $path = $this->dir . DIRECTORY_SEPARATOR . 'Film.Name.mkv';
        file_put_contents($path, 'video');
        $this->repoReturns($this->file(7, $path));
        $contexts = new class implements TemplateContextSource {
            #[\Override]
            public function load(array $mediaFileIds, ?array $fieldKeys = null): Result
            {
                return Result::successWithArray([7 => TemplateContext::fromArray(['seriestitle' => 'Film'])], 'Fixed contexts.');
            }
        };

        $response = $this->controller(contexts: $contexts)->bulkRenameDialogPost($this->postWith([
            ...$fields, 'file_ids' => ['7'],
            'edits' => '{"items":[{"anchor":"start","offset":0,"remove":9,"insert":""}]}',
        ]));

        $entries = $this->launchedPlan()['entries'] ?? null;
        self::assertIsArray($entries);
        self::assertCount(1, $entries, 'the worker reports the skip');
        self::assertSame([], $this->renamedFromTrigger($response));
    }

    /** A Template post ignores edits when computing its optimistic names. */
    public function testTemplateIgnoresEditsInOptimisticNames(): void
    {
        $path = $this->dir . DIRECTORY_SEPARATOR . 'Film.Name.mkv';
        file_put_contents($path, 'video');
        $this->repoReturns($this->file(7, $path));
        $contexts = new class implements TemplateContextSource {
            #[\Override]
            public function load(array $mediaFileIds, ?array $fieldKeys = null): Result
            {
                return Result::successWithArray([7 => TemplateContext::fromArray(['seriestitle' => 'Film'])], 'Fixed contexts.');
            }
        };

        $response = $this->controller(contexts: $contexts)->bulkRenameDialogPost($this->postWith([
            'mode' => 'template', 'template' => '{Series Title}.Name', 'file_ids' => ['7'],
            'edits' => '{"items":[{"anchor":"start","offset":0,"remove":4,"insert":"Show"}]}',
        ]));

        self::assertSame([], $this->renamedFromTrigger($response));
    }

    public function testRulesModeWithOnlyEditsHasNothingToDo(): void
    {
        $this->repoReturns($this->file(7, $this->fileA));

        $response = $this->controller()->bulkRenameDialogPost($this->postWith([
            'file_ids' => ['7'],
            'edits' => '{"items":[{"anchor":"start","offset":0,"remove":0,"insert":"New "}]}',
        ]));

        self::assertNull($this->launchedPayload);
        self::assertSame('No rename rules are set, so there is nothing to do.', $this->renderedError());
    }

    public function testACaseEditReachesThePlanAndTheOptimisticName(): void
    {
        $this->repoReturns($this->file(7, $this->fileA));
        $edits = '{"items":[{"anchor":"start","offset":0,"remove":0,"insert":"New "},{"anchor":"end","offset":0,"remove":5,"insert":"","case":"upper"}],"include_extension":false}';

        $response = $this->controller()->bulkRenameDialogPost($this->postWith(['mode' => 'edit', 'file_ids' => ['7'], 'edits' => $edits]));

        self::assertSame(json_decode($edits, true), $this->launchedPlan()['edits']);
        self::assertSame([['fileId' => 7, 'newFilename' => 'New ALPHA.mkv']], $this->renamedFromTrigger($response));
    }

    public function testAListLineEqualToTheCurrentNameStaysUnchanged(): void
    {
        $this->repoReturns($this->file(7, $this->fileA), $this->file(8, $this->fileB));
        $edits = '{"items":[{"anchor":"end","offset":0,"remove":0,"insert":"-x"}]}';

        $response = $this->controller()->bulkRenameDialogPost($this->postWith([
            'file_ids' => ['7', '8'],
            'ordered_file_ids' => ['7', '8'],
            'mode' => 'name_list',
            'name_list' => "alpha.mkv\nbeta-x.mkv\n",
            'edits' => $edits,
        ]));

        // Line 1 keeps its current name, and line 2 takes its List name.
        self::assertSame(
            [['fileId' => 8, 'newFilename' => 'beta-x.mkv']],
            $this->renamedFromTrigger($response),
        );
    }

    public function testAListLineIsRenamedWithoutApplyingEdits(): void
    {
        $this->repoReturns($this->file(7, $this->fileA));

        $this->controller()->bulkRenameDialogPost($this->postWith([
            'file_ids' => ['7'],
            'ordered_file_ids' => ['7'],
            'mode' => 'name_list',
            'name_list' => "alpha-x.mkv\n",
            'edits' => '{"items":[{"anchor":"end","offset":0,"remove":2,"insert":""}]}',
        ]));

        self::assertArrayNotHasKey('edits', $this->launchedPlan());
    }

    public function testInvalidEditsAreRefusedWithTheirMessage(): void
    {
        $this->repoReturns($this->file(7, $this->fileA));

        $this->controller()->bulkRenameDialogPost($this->postWith([
            'file_ids' => ['7'],
            'mode' => 'edit',
            'edits' => '{"items":[{"anchor":"start","offset":0,"remove":0,"insert":"a/b"}]}',
        ]));

        self::assertNull($this->launchedPayload);
        self::assertSame('Edit 1 must contain a filename without a path.', $this->renderedError());
        self::assertSame('', $this->renderedData()['edits']);
    }

    public function testEditsSurviveAnInlineError(): void
    {
        $this->repoReturns($this->file(7, $this->fileA));

        $this->taskHandler->method('launch')->willReturn(Result::invalidArgumentFailure('Launch refused.'));
        $this->controller()->bulkRenameDialogPost($this->postWith([
            'file_ids' => ['7'], 'mode' => 'edit', 'edits' => self::BLACK_CLOVER_EDITS,
        ]));

        self::assertSame('Launch refused.', $this->renderedError());
        self::assertSame('edit', $this->renderedData()['lastMode']);
        self::assertSame(self::BLACK_CLOVER_EDITS, $this->renderedData()['edits']);
    }

    /** A refused Rules launch shows the dialog again with the List lines and the Edit list kept. */
    public function testARefusedRulesLaunchKeepsTheOtherModesInput(): void
    {
        $this->repoReturns($this->file(7, $this->fileA));

        $this->controller()->bulkRenameDialogPost($this->postWith([
            'file_ids' => ['7'], 'mode' => 'current_name', 'name_list' => "New.mkv\n", 'edits' => self::BLACK_CLOVER_EDITS,
        ]));

        self::assertSame('No rename rules are set, so there is nothing to do.', $this->renderedError());
        self::assertSame("New.mkv\n", $this->renderedData()['nameList']);
        self::assertSame(self::BLACK_CLOVER_EDITS, $this->renderedData()['edits']);
    }

    public function testEditModeUsesCurrentNamesAndIgnoresRulesAndTemplate(): void
    {
        $path = $this->dir . DIRECTORY_SEPARATOR . 'Black Clover - 003 - Patreon reaction.mkv';
        file_put_contents($path, 'video');
        $this->repoReturns($this->file(7, $path));
        $response = $this->controller()->bulkRenameDialogPost($this->postWith([
            'mode' => 'edit', 'file_ids' => ['7'], 'edits' => self::BLACK_CLOVER_EDITS,
            'prefix' => 'Wrong ', 'template' => 'Wrong',
        ]));
        $plan = $this->launchedPlan();
        self::assertSame('edit', $plan['mode']);
        self::assertSame(json_decode(self::BLACK_CLOVER_EDITS, true), $plan['edits']);
        self::assertArrayNotHasKey('rules', $plan);
        self::assertArrayNotHasKey('template', $plan);
        self::assertSame([['fileId' => 7, 'newFilename' => '003 - Patreon.mkv']], $this->renamedFromTrigger($response));
    }

    public function testEditIsAcceptedAsTheLastMode(): void
    {
        $this->config->method('settingString')->willReturn('edit');
        $this->repoReturns($this->file(7, $this->fileA));
        $this->controller()->bulkRenameDialogPartial(new Request('GET', '/', ['file_ids' => ['7']]));
        self::assertSame('edit', $this->renderedData()['lastMode']);
    }

    public function testUnknownModeIsRefused(): void
    {
        $response = $this->controller()->bulkRenameDialogPost($this->postWith(['mode' => 'unknown']));
        self::assertSame(400, $response->getStatusCode());
        self::assertNull($this->launchedPayload);
    }

    public function testNameListKeepsDisplayedPositionsWhenAFileIsExcluded(): void
    {
        $this->repoReturns($this->file(8, $this->fileB));
        $captured = null;
        $this->taskHandler->method('launch')->willReturnCallback(function (array $input) use (&$captured): Result {
            $captured = $input;
            return Result::successWithInt(1);
        });

        $response = $this->controller()->bulkRenameDialogPost($this->postWith([
            'file_ids' => ['8'],
            'ordered_file_ids' => ['7', '8'],
            'mode' => 'name_list',
            'name_list' => "first.mkv\r\nsecond.mkv\r\nextra.mkv\r\n",
            'prefix' => 'ignored-',
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($captured);
        $plan = $captured['plan'] ?? null;
        self::assertIsArray($plan);
        self::assertSame('explicit', $plan['mode']);
        self::assertSame(false, $plan['number_conflicts']);
        self::assertSame([['media_file_id' => 8, 'path' => $this->fileB, 'new_name' => 'second.mkv']], $plan['entries']);
        self::assertSame([['fileId' => 8, 'newFilename' => 'second.mkv']], $this->renamedFromTrigger($response));
        self::assertArrayNotHasKey('rules', $plan);
    }

    public function testNameListCanRequestNumberedConflictsWithoutAnOptimisticName(): void
    {
        $this->repoReturns($this->file(7, $this->fileA));
        $captured = null;
        $this->taskHandler->method('launch')->willReturnCallback(function (array $input) use (&$captured): Result {
            $captured = $input;
            return Result::successWithInt(1);
        });

        $response = $this->controller()->bulkRenameDialogPost($this->postWith([
            'file_ids' => ['7'],
            'ordered_file_ids' => ['7'],
            'mode' => 'name_list',
            'name_list' => 'taken.mkv',
            'number_conflicts' => '1',
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($captured);
        $plan = $captured['plan'] ?? null;
        self::assertIsArray($plan);
        self::assertSame(true, $plan['number_conflicts']);
        self::assertSame([], $this->renamedFromTrigger($response));
    }

    public function testNameListAllowsMissingNamesAndLeavesThoseFilesAlone(): void
    {
        $this->repoReturns($this->file(7, $this->fileA), $this->file(8, $this->fileB));
        $captured = null;
        $this->taskHandler->method('launch')->willReturnCallback(function (array $input) use (&$captured): Result {
            $captured = $input;
            return Result::successWithInt(1);
        });

        $response = $this->controller()->bulkRenameDialogPost($this->postWith([
            'file_ids' => ['7', '8'],
            'ordered_file_ids' => ['7', '8'],
            'mode' => 'name_list',
            'name_list' => "new-alpha.mkv\n",
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($captured);
        $plan = $captured['plan'] ?? null;
        self::assertIsArray($plan);
        self::assertSame([['media_file_id' => 7, 'path' => $this->fileA, 'new_name' => 'new-alpha.mkv']], $plan['entries']);
    }

    public function testNameListKeepsOriginalExtensionsWhenSelected(): void
    {
        $this->repoReturns($this->file(7, $this->fileA), $this->file(8, $this->fileB));
        $captured = null;
        $this->taskHandler->method('launch')->willReturnCallback(function (array $input) use (&$captured): Result {
            $captured = $input;
            return Result::successWithInt(1);
        });

        $response = $this->controller()->bulkRenameDialogPost($this->postWith([
            'file_ids' => ['7', '8'],
            'ordered_file_ids' => ['7', '8'],
            'mode' => 'name_list',
            'name_list' => "first.mp4\nMr. Robot",
            'keep_original_extension' => '1',
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($captured);
        $plan = $captured['plan'] ?? null;
        self::assertIsArray($plan);
        self::assertSame([
            ['media_file_id' => 7, 'path' => $this->fileA, 'new_name' => 'first.mkv'],
            ['media_file_id' => 8, 'path' => $this->fileB, 'new_name' => 'Mr. Robot.mkv'],
        ], $plan['entries']);
        self::assertSame([
            ['fileId' => 7, 'newFilename' => 'first.mkv'],
            ['fileId' => 8, 'newFilename' => 'Mr. Robot.mkv'],
        ], $this->renamedFromTrigger($response));
    }

    public function testNameListUsesPastedExtensionWhenOptionIsOff(): void
    {
        $this->repoReturns($this->file(7, $this->fileA));
        $captured = null;
        $this->taskHandler->method('launch')->willReturnCallback(function (array $input) use (&$captured): Result {
            $captured = $input;
            return Result::successWithInt(1);
        });

        $this->controller()->bulkRenameDialogPost($this->postWith([
            'file_ids' => ['7'],
            'ordered_file_ids' => ['7'],
            'mode' => 'name_list',
            'name_list' => 'first.mp4',
        ]));

        self::assertIsArray($captured);
        $plan = $captured['plan'] ?? null;
        self::assertIsArray($plan);
        self::assertSame([['media_file_id' => 7, 'path' => $this->fileA, 'new_name' => 'first.mp4']], $plan['entries']);
    }

    public function testNameListRejectsAPathAndKeepsTheListInTheDialog(): void
    {
        $this->repoReturns($this->file(7, $this->fileA), $this->file(8, $this->fileB));
        $this->taskHandler->expects(self::never())->method('launch');

        $this->controller()->bulkRenameDialogPost($this->postWith([
            'file_ids' => ['8'],
            'ordered_file_ids' => ['7', '8'],
            'mode' => 'name_list',
            'name_list' => "first.mkv\nfolder/beta.mkv",
            'keep_original_extension' => '1',
            'number_conflicts' => '1',
        ]));

        self::assertSame('Line 2 must contain a filename without a path.', $this->renderedError());
        self::assertSame('name_list', $this->rendered['data']['lastMode'] ?? null);
        self::assertSame("first.mkv\nfolder/beta.mkv", $this->rendered['data']['nameList'] ?? null);
        self::assertSame([8], $this->rendered['data']['selectedFileIds'] ?? null);
        self::assertSame(true, $this->rendered['data']['keepOriginalExtension'] ?? null);
        self::assertSame(true, $this->rendered['data']['numberConflicts'] ?? null);
        $files = $this->rendered['data']['files'] ?? null;
        self::assertIsArray($files);
        self::assertSame([7, 8], array_column($files, 'id'));
    }

    public function testPostRejectsAnEmptyTemplate(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(null));
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->taskHandler->expects(self::never())->method('launch');

        $this->controller()->bulkRenameDialogPost(new Request(
            'POST',
            '/partials/ctx-dialog/bulk-rename',
            [],
            [],
            ['file_ids' => ['7'], 'mode' => 'template', 'template' => '  '],
        ));

        self::assertStringContainsString('No template is set', $this->renderedError());
    }

    public function testPostOmitsOptimisticNamesThatWouldContainAPathSeparator(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->repoReturns($this->file(7, $this->fileA));
        $this->taskHandler->method('launch')->willReturn(Result::successWithInt(1));

        // A prefix carrying a separator computes a name with '/', which must NOT be
        // spliced into the visible rows (it would corrupt the on-screen path).
        $response = $this->controller()->bulkRenameDialogPost(new Request(
            'POST',
            '/partials/ctx-dialog/bulk-rename',
            [],
            [],
            ['file_ids' => ['7'], 'prefix' => 'sub/'],
        ));

        self::assertSame([], $this->renamedFromTrigger($response));
    }

    public function testPostSurfacesALaunchFailureInTheDialog(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->repoReturns($this->file(7, $this->fileA));
        $this->taskHandler->method('launch')->willReturn(Result::databaseFailure('queue is down'));

        $this->controller()->bulkRenameDialogPost(new Request(
            'POST',
            '/partials/ctx-dialog/bulk-rename',
            [],
            [],
            ['file_ids' => ['7'], 'prefix' => 'New-'],
        ));

        self::assertStringContainsString(ReaderMessage::DATABASE_ERROR, $this->renderedError());
    }

    // folder_path GET resolution

    public function testDialogResolvesAFolderPathToItsFiles(): void
    {
        // A folder_path fans out to every file beneath it (recursive, tree-safe).
        $this->mediaFileScopeRepository->method('findLiveFileIdsByFolderPath')
            ->willReturn(Result::successWithArray([7, 8]));
        $this->repoReturns($this->file(7, $this->fileA), $this->file(8, $this->fileB));

        $this->controller()->bulkRenameDialogPartial(
            new Request('GET', '/partials/ctx-dialog/bulk-rename', [
                'folder_path' => '/lib/Title',
                'selection_hash' => hash('sha256', '7,8'),
            ]),
        );

        self::assertSame('partials/ctx-dialog-bulk-rename.php', $this->rendered['template'] ?? null);
        $files = $this->renderedData()['files'];
        self::assertIsArray($files);
        self::assertCount(2, $files);
    }

    public function testDialogRefusesAFolderThatChangedAfterPreflight(): void
    {
        $this->mediaFileScopeRepository->method('findLiveFileIdsByFolderPath')->willReturn(Result::successWithArray([7, 8]));
        $this->mediaFileRepository->expects(self::never())->method('findFileById');

        $response = $this->controller()->bulkRenameDialogPartial(
            new Request('GET', '/partials/ctx-dialog/bulk-rename', [
                'folder_path' => '/lib/Title',
                'selection_hash' => hash('sha256', '7'),
            ]),
        );

        self::assertStringContainsString('Open <span class="option-name">Bulk Rename</span> again because the folder changed', $response->getBody());
        self::assertNull($this->rendered);
    }

    public function testDialogFallsBackToFileIdsWhenNoFolderPathIsGiven(): void
    {
        // No folder_path to the explicit file_ids[] list is honored, and the
        // folder resolver is never consulted.
        $this->mediaFileScopeRepository->expects(self::never())->method('findLiveFileIdsByFolderPath');
        $this->repoReturns($this->file(7, $this->fileA));

        $this->controller()->bulkRenameDialogPartial(
            new Request('GET', '/partials/ctx-dialog/bulk-rename', ['file_ids' => ['7']]),
        );

        self::assertSame('partials/ctx-dialog-bulk-rename.php', $this->rendered['template'] ?? null);
    }

    /** Folder preflight queries indexed paths without expanding filesystem traversal or unindexed directories. */
    #[DataProvider('folderPathInputs')]
    public function testFolderPreflightScopesUntrustedPaths(string $path, int $count): void
    {
        $db = new SqliteConnection(':memory:');
        try {
            $db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT, deleted_at TEXT)');
            $db->exec('CREATE INDEX idx_media_files_path_range ON media_files(file_path)');
            $db->exec("INSERT INTO media_files VALUES (7, '/library/alpha.mkv', NULL), (8, '//nas/media/alpha.mkv', NULL)");
            $main = self::createStub(MainDatabase::class);
            $main->method('getDb')->willReturn($db);
            $scope = new MediaFileScopeRepository($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
            $response = $this->controller($scope)->folderFileCount(new Request('GET', '/x', [
                'folder_path' => $path,
            ]));
            $payload = $this->decodeBody($response);

            self::assertSame([200, true, $count, hash('sha256', $count === 1 ? '8' : ''), false], [
                $response->getStatusCode(), $payload['ok'], $payload['count'], $payload['selection_hash'], $payload['confirm'],
            ]);
        } finally {
            $db->close();
        }
    }

    /** @return array<string, array{string, int}> */
    public static function folderPathInputs(): array
    {
        return [
            'traversal' => ['/library/../outside', 0],
            'missing directory' => ['/library/missing', 0],
            'UNC path' => ['\\\\nas\media', 1],
            'outside every library' => ['/outside', 0],
        ];
    }

    /** A folder request cannot fall back to supplied file IDs when its indexed files are unavailable. */
    public function testAMissingFolderDoesNotAdmitTheExplicitFallbackSelection(): void
    {
        $missing = $this->dir . DIRECTORY_SEPARATOR . 'missing' . DIRECTORY_SEPARATOR . 'alpha.mkv';
        $this->mediaFileScopeRepository->expects(self::once())->method('findLiveFileIdsByFolderPath')
            ->with(dirname($missing))->willReturn(Result::successWithArray([9]));
        $this->repoReturns($this->file(9, $missing), $this->file(7, $this->fileA));
        $response = $this->controller()->bulkRenameDialogPartial(new Request('GET', '/x', [
            'folder_path' => dirname($missing), 'file_ids' => [7],
        ]));

        self::assertSame([true, null], [str_contains($response->getBody(), 'None of the selected files is in the library.'), $this->rendered]);
    }

    /**
     * A folder read that fails is not an empty folder. Bulk Rename says the database did not
     * answer and opens nothing, where it once said there was nothing to rename.
     */
    public function testAFailedFolderReadSaysTheDatabaseDidNotAnswer(): void
    {
        $this->mediaFileScopeRepository->method('findLiveFileIdsByFolderPath')
            ->willReturn(Result::databaseFailure('database is locked'));

        $count = $this->controller()->folderFileCount(new Request('GET', '/x', ['folder_path' => '/lib/Title']));
        $payload = $this->decodeBody($count);
        $dialog = $this->controller()->bulkRenameDialogPartial(new Request('GET', '/x', [
            'folder_path' => '/lib/Title',
            'selection_hash' => hash('sha256', ''),
        ]));

        self::assertSame([503, false, PathActionPlanBuilder::DATABASE_SILENT], [$count->getStatusCode(), $payload['ok'], $payload['error'] ?? null]);
        self::assertArrayNotHasKey('count', $payload);
        self::assertStringContainsString(PathActionPlanBuilder::DATABASE_SILENT, $dialog->getBody());
        self::assertNull($this->rendered);
    }

    // folderFileCount (preflight)

    public function testFolderFileCountRejectsMissingFolderPath(): void
    {
        $this->mediaFileScopeRepository->expects(self::never())->method('findLiveFileIdsByFolderPath');

        $response = $this->controller()->folderFileCount(
            new Request('GET', '/partials/ctx-dialog/bulk-rename/folder-count'),
        );

        self::assertSame(400, $response->getStatusCode());
        $payload = $this->decodeBody($response);
        self::assertFalse($payload['ok']);
    }

    public function testFolderFileCountReportsZeroForAnEmptyFolder(): void
    {
        $this->mediaFileScopeRepository->method('findLiveFileIdsByFolderPath')->willReturn(Result::successWithArray([]));

        $response = $this->controller()->folderFileCount(
            new Request('GET', '/x', ['folder_path' => '/lib/Empty']),
        );

        $payload = $this->decodeBody($response);
        self::assertTrue($payload['ok']);
        self::assertSame(0, $payload['count']);
        self::assertSame(hash('sha256', ''), $payload['selection_hash']);
        self::assertArrayNotHasKey('file_ids', $payload);
        self::assertFalse($payload['confirm']);
    }

    public function testFolderFileCountDoesNotConfirmUnderTheThreshold(): void
    {
        $this->mediaFileScopeRepository->method('findLiveFileIdsByFolderPath')
            ->willReturn(Result::successWithArray([3, 5]));

        $response = $this->controller()->folderFileCount(
            new Request('GET', '/x', ['folder_path' => '/lib/Title']),
        );

        $payload = $this->decodeBody($response);
        self::assertTrue($payload['ok']);
        self::assertSame(hash('sha256', '3,5'), $payload['selection_hash']);
        self::assertArrayNotHasKey('file_ids', $payload);
        self::assertSame(2, $payload['count']);
        self::assertFalse($payload['confirm']);
    }

    public function testFolderFileCountConfirmsOverTheThreshold(): void
    {
        $this->config->method('settingInt')->willReturn(100);
        $rows = array_map(static fn(int $i): int => $i + 1, range(0, 150));
        $this->mediaFileScopeRepository->method('findLiveFileIdsByFolderPath')->willReturn(Result::successWithArray($rows));

        $response = $this->controller()->folderFileCount(
            new Request('GET', '/x', ['folder_path' => '/lib/Big']),
        );

        $payload = $this->decodeBody($response);
        self::assertTrue($payload['ok']);
        self::assertSame(151, $payload['count']);
        self::assertTrue($payload['confirm']);
        self::assertSame(100, $payload['threshold']);
    }

    /**
     * A folder past the dialog's ceiling is not offered to load, because the dialog then says
     * why it does not open, so asking whether to load it would ask about nothing.
     */
    public function testFolderFileCountDoesNotConfirmPastTheDialogsCeiling(): void
    {
        $this->config->method('settingInt')->willReturn(100);
        $rows = range(1, SettingsRegistry::BULK_RENAME_MAX_FILES + 1);
        $this->mediaFileScopeRepository->method('findLiveFileIdsByFolderPath')->willReturn(Result::successWithArray($rows));

        $payload = $this->decodeBody($this->controller()->folderFileCount(new Request('GET', '/x', ['folder_path' => '/lib/Huge'])));

        self::assertSame([true, SettingsRegistry::BULK_RENAME_MAX_FILES + 1, false], [$payload['ok'], $payload['count'], $payload['confirm']]);
    }

    /**
     * Decode a JSON response body into a typed array (the assertions below key
     * into it), failing the test if it is not a JSON object.
     *
     * @return array<string, mixed>
     */
    private function decodeBody(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
    // The bulk-rename rule payload

    /**
     * Twenty-nine rename rules are read off the request one field at a time and handed
     * to the worker verbatim as the plan's `rules`. Every one of those reads escaped a
     * mutation baseline. Each key could be dropped, each `=>` turned into a comparison,
     * each numeric default shifted by one. And nothing asserted a single field.
     *
     * There is no recovery from getting this wrong. The worker recomputes each name from
     * these rules and renames REAL FILES with the answer, so a field read from the wrong
     * input, or lost on the way, is a batch of files renamed to something the user did not
     * ask for and did not see.
     *
     * Every value below is distinct from every other, so a field reading its neighbor's
     * input cannot coincide with the right answer.
     */
    public function testEveryRenameRuleReachesThePlanFromItsOwnRequestField(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->repoReturns($this->file(1, $this->fileA));

        $submitted = [
            'find'                            => 'find-me',
            'replace_with'                    => 'replace-with-me',
            'case_sensitive'                  => '1',
            'match_mode'                      => 'regex',
            'occurrence'                      => 'last',
            'remove_position'                 => '11',
            'remove_count'                    => '12',
            'remove_from'                     => 'end',
            'prefix'                          => 'the-prefix',
            'suffix'                          => 'the-suffix',
            'insert_text'                     => 'the-insert',
            'insert_pos'                      => '13',
            'insert_from'                     => 'end',
            'cleanup_problematic_chars'       => '1',
            'cleanup_problematic_replacement' => '~',
            'cleanup_empty_brackets'          => '1',
            'cleanup_collapse_spaces'         => '1',
            'cleanup_trim'                    => '1',
            'normalize_diacritics'            => '1',
            'replace_symbols'                 => '1',
            'symbol_replacement'              => '+',
            'case_transform'                  => 'upper',
            'number_enabled'                  => '1',
            'number_start'                    => '14',
            'number_increment'                => '15',
            'number_padding'                  => '16',
            'number_separator'                => '__',
            'number_placement'                => 'prefix',
            'number_pos'                      => '17',
            'number_pos_from'                 => 'end',
            'number_restart_per_folder'       => '1',
            'number_order'                    => 'modified',
            'pad_numbers'                     => '1',
            'pad_numbers_width'               => '18',
            'include_extension'               => '1',
            'ext_transform'                   => 'lower',
            'ext_replace'                     => 'mp4',
        ];

        $this->controller()->bulkRenameDialogPost($this->postWith($submitted + ['file_ids' => [1]]));

        self::assertSame([
            'find'                            => 'find-me',
            'replace_with'                    => 'replace-with-me',
            'case_sensitive'                  => true,
            'match_mode'                      => 'regex',
            'occurrence'                      => 'last',
            'remove_position'                 => 11,
            'remove_count'                    => 12,
            'remove_from'                     => 'end',
            'prefix'                          => 'the-prefix',
            'suffix'                          => 'the-suffix',
            'insert_text'                     => 'the-insert',
            'insert_pos'                      => 13,
            'insert_from'                     => 'end',
            'cleanup_problematic_chars'       => true,
            'cleanup_problematic_replacement' => '~',
            'cleanup_empty_brackets'          => true,
            'cleanup_collapse_spaces'         => true,
            'cleanup_trim'                    => true,
            'normalize_diacritics'            => true,
            'replace_symbols'                 => true,
            'symbol_replacement'              => '+',
            'case_transform'                  => 'upper',
            'number_enabled'                  => true,
            'number_start'                    => 14,
            'number_increment'                => 15,
            'number_padding'                  => 16,
            'number_separator'                => '__',
            'number_placement'                => 'prefix',
            'number_pos'                      => 17,
            'number_pos_from'                 => 'end',
            'number_restart_per_folder'       => true,
            'number_order'                    => 'modified',
            'pad_numbers'                     => true,
            'pad_numbers_width'               => 18,
            'include_extension'               => true,
            'ext_transform'                   => 'lower',
            'ext_replace'                     => 'mp4',
        ], $this->launchedRules());
    }

    /**
     * A request that names none of them lands on each field's OWN documented default,
     * not on a neighbor's. Three of these are deliberately not the empty value.
     * `-` for both replacement characters, `keep` for the two case transforms, `suffix`
     * for the numbering placement, and 1 for the three numbering figures. And each is a
     * different rename if it slips.
     */
    public function testAnEmptyRenameFormLandsOnEveryFieldsOwnDefault(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->repoReturns($this->file(1, $this->fileA));

        // `prefix` alone, so the rule set is not a no-op and the launch goes through.
        $this->controller()->bulkRenameDialogPost($this->postWith(['file_ids' => [1], 'prefix' => 'x']));

        self::assertSame([
            'find'                            => '',
            'replace_with'                    => '',
            'case_sensitive'                  => false,
            'match_mode'                      => 'literal',
            'occurrence'                      => 'all',
            'remove_position'                 => 0,
            'remove_count'                    => 0,
            'remove_from'                     => 'start',
            'prefix'                          => 'x',
            'suffix'                          => '',
            'insert_text'                     => '',
            'insert_pos'                      => 0,
            'insert_from'                     => 'start',
            'cleanup_problematic_chars'       => false,
            'cleanup_problematic_replacement' => '-',
            'cleanup_empty_brackets'          => false,
            'cleanup_collapse_spaces'         => false,
            'cleanup_trim'                    => false,
            'normalize_diacritics'            => false,
            'replace_symbols'                 => false,
            'symbol_replacement'              => '-',
            'case_transform'                  => 'keep',
            'number_enabled'                  => false,
            'number_start'                    => 1,
            'number_increment'                => 1,
            'number_padding'                  => 1,
            'number_separator'                => '',
            'number_placement'                => 'suffix',
            'number_pos'                      => 0,
            'number_pos_from'                 => 'start',
            'number_restart_per_folder'       => false,
            'number_order'                    => 'selection',
            'pad_numbers'                     => false,
            'pad_numbers_width'               => 2,
            'include_extension'               => false,
            'ext_transform'                   => 'keep',
            'ext_replace'                     => '',
        ], $this->launchedRules());
    }

    /** Asking connections is off on the POST unless the box was checked. */
    #[DataProvider('askSubmissions')]
    public function testTheAskChoiceTravelsAndDefaultsOff(string $posted, bool $expected): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->repoReturns($this->file(1, $this->fileA));
        $body = $posted === '' ? [] : ['ask_connections_to_rescan' => $posted];

        $this->controller()->bulkRenameDialogPost($this->postWith($body + ['file_ids' => [1], 'prefix' => 'x']));

        self::assertSame($expected, $this->launchedPlan()['ask_connections_to_rescan']);
    }

    /** @return array<string, array{string, bool}> */
    public static function askSubmissions(): array
    {
        return ['unchecked' => ['', false], 'checked' => ['1', true]];
    }

    /** The plan says what it is: version 1, rules mode, one entry per valid file. */
    public function testTheLaunchedPlanNamesItsVersionAndMode(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->repoReturns($this->file(1, $this->fileA), $this->file(2, $this->fileB));

        $this->controller()->bulkRenameDialogPost($this->postWith(['file_ids' => [1, 2], 'prefix' => 'x']));

        $plan = $this->launchedPlan();
        self::assertSame(1, $plan['version']);
        self::assertSame('rules', $plan['mode']);
        self::assertSame(
            [
                ['media_file_id' => 1, 'path' => $this->fileA, 'number_index' => 0],
                ['media_file_id' => 2, 'path' => $this->fileB, 'number_index' => 1],
            ],
            $plan['entries'],
            'entries keep the submitted order and carry the number index each file takes',
        );
    }

    /**
     * A rename POST whose launch succeeds and records what it was handed.
     *
     * The capture is registered here rather than in setUp, because a default stub there
     * wins over the per-test `willReturn()` the launch-failure case configures. Which is
     * exactly the "with() on a bare method()" family of surprises, one level up.
     *
     * @param array<string, mixed> $body
     */
    private function postWith(array $body): Request
    {
        $this->taskHandler->method('launch')->willReturnCallback(
            function (array $payload): Result {
                /** @var array<string, mixed> $payload */
                $this->launchedPayload = $payload;

                return Result::successWithArray(['job_id' => 1], 'launched');
            },
        );

        return new Request('POST', '/partials/ctx-dialog/bulk-rename', body: $body);
    }

    /**
     * The `rules` block of the plan the task handler was launched with.
     *
     * @return array<string, mixed>
     */
    private function launchedRules(): array
    {
        $rules = $this->launchedPlan()['rules'] ?? null;
        self::assertIsArray($rules);

        /** @var array<string, mixed> $rules */
        return $rules;
    }

    /**
     * Four files in two folders, selected in the order the ids are listed.
     *
     * @return list<int>
     */
    private function twoFoldersOfFiles(): array
    {
        $sep = DIRECTORY_SEPARATOR;
        $one = $this->dir . $sep . 'one';
        $two = $this->dir . $sep . 'two';
        mkdir($one);
        mkdir($two);
        $files = [
            11 => [$one . $sep . 'Ep 10.mkv', 400],
            12 => [$two . $sep . 'Ep 3.mkv', 300],
            13 => [$one . $sep . 'Ep 9.mkv', 200],
            14 => [$two . $sep . 'Ep 1.mkv', 100],
        ];
        $models = [];
        foreach ($files as $id => [$path, $modified]) {
            file_put_contents($path, 'x');
            $models[] = $this->file($id, $path, modified: $modified);
        }
        $this->repoReturns(...$models);

        return array_keys($files);
    }

    /** @return list<int> */
    private function launchedNumberIndexes(): array
    {
        $entries = $this->launchedPlan()['entries'] ?? null;
        self::assertIsArray($entries);

        return array_values(array_map(static function (mixed $entry): int {
            self::assertIsArray($entry);
            self::assertIsInt($entry['number_index'] ?? null);
            return $entry['number_index'];
        }, $entries));
    }

    /** @return array<string, array{array<string, string>, list<int>, list<string>}> */
    public static function numberingChoices(): array
    {
        return [
            'selection'        => [[], [0, 1, 2, 3], ['Ep 10 1.mkv', 'Ep 3 2.mkv', 'Ep 9 3.mkv', 'Ep 1 4.mkv']],
            'name'             => [['number_order' => 'name'], [3, 1, 2, 0], ['Ep 10 4.mkv', 'Ep 3 2.mkv', 'Ep 9 3.mkv', 'Ep 1 1.mkv']],
            'modified'         => [['number_order' => 'modified'], [3, 2, 1, 0], ['Ep 10 4.mkv', 'Ep 3 3.mkv', 'Ep 9 2.mkv', 'Ep 1 1.mkv']],
            'restart'          => [['number_restart_per_folder' => '1'], [0, 0, 1, 1], ['Ep 10 1.mkv', 'Ep 3 1.mkv', 'Ep 9 2.mkv', 'Ep 1 2.mkv']],
            'name and restart' => [['number_order' => 'name', 'number_restart_per_folder' => '1'], [1, 1, 0, 0], ['Ep 10 2.mkv', 'Ep 3 2.mkv', 'Ep 9 1.mkv', 'Ep 1 1.mkv']],
        ];
    }

    /**
     * The plan keeps the selection order and carries each file's number index, which the
     * worker numbers from, and the optimistic names follow the same index.
     *
     * @param array<string, string> $choice
     * @param list<int> $indexes
     * @param list<string> $names
     */
    #[DataProvider('numberingChoices')]
    public function testThePlanCarriesEachEntrysNumberIndex(array $choice, array $indexes, array $names): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $ids = $this->twoFoldersOfFiles();

        $response = $this->controller()->bulkRenameDialogPost($this->postWith([
            'file_ids'         => $ids,
            'number_enabled'   => '1',
            'number_separator' => ' ',
        ] + $choice));

        self::assertSame($indexes, $this->launchedNumberIndexes());
        $entries = $this->launchedPlan()['entries'];
        self::assertIsArray($entries);
        self::assertSame($ids, array_column($entries, 'media_file_id'));
        self::assertSame($names, array_column($this->renamedFromTrigger($response), 'newFilename'));
    }

    public function testEpisodeOrderNumbersFromTheEpisodeNumbersAndPutsTheRestLast(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $ids = $this->twoFoldersOfFiles();
        $this->episodes = [11 => ['season' => 1, 'episode' => 10], 13 => ['season' => 1, 'episode' => 9], 14 => ['season' => 2, 'episode' => 1]];

        $this->controller()->bulkRenameDialogPost($this->postWith([
            'file_ids'       => $ids,
            'number_enabled' => '1',
            'number_order'   => 'season_episode',
        ]));

        self::assertSame([1, 3, 0, 2], $this->launchedNumberIndexes());
    }

    public function testEpisodeOrderRefusesToLaunchWhenTheEpisodeNumbersCannotBeRead(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $ids = $this->twoFoldersOfFiles();
        $this->episodes = null;

        $this->controller()->bulkRenameDialogPost($this->postWith([
            'file_ids'       => $ids,
            'number_enabled' => '1',
            'number_order'   => 'season_episode',
        ]));

        self::assertNull($this->launchedPayload);
        self::assertSame('The episode numbers could not be read, so the files cannot be numbered in episode order.', $this->renderedError());
    }

    public function testATemplatePlanCarriesNoNumberIndex(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->repoReturns($this->file(1, $this->fileA));

        $this->controller()->bulkRenameDialogPost($this->postWith([
            'file_ids' => [1],
            'mode'     => 'template',
            'template' => '{title}',
        ]));

        $entries = $this->launchedPlan()['entries'];
        self::assertIsArray($entries);
        self::assertIsArray($entries[0]);
        self::assertArrayNotHasKey('number_index', $entries[0]);
    }

    /** @return array<string, mixed> */
    private function launchedPlan(): array
    {
        self::assertNotNull($this->launchedPayload, 'no task was launched');
        $plan = $this->launchedPayload['plan'] ?? null;
        self::assertIsArray($plan);

        /** @var array<string, mixed> $plan */
        return $plan;
    }
}

/** A context source that records what it is asked for and answers fixed values. */
final class RecordingTemplateContextSource implements TemplateContextSource
{
    /** @var list<array{list<int>, list<string>|null}> */
    public array $asked = [];

    #[\Override]
    public function load(array $mediaFileIds, ?array $fieldKeys = null): Result
    {
        $this->asked[] = [$mediaFileIds, $fieldKeys];
        $contexts = [];
        foreach ($mediaFileIds as $id) {
            $contexts[$id] = TemplateContext::fromArray(match (true) {
                $fieldKeys === null => ['music.album' => 'Every field'],
                $fieldKeys === [] => ['seriestitle' => 'Core'],
                default => ['seriestitle' => 'Core', 'music.album' => $id === 7 ? 'Discovery' : null],
            });
        }

        return Result::successWithArray($contexts, 'Recorded contexts.');
    }
}
