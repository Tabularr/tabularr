<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ImportLimit;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Models\MediaFile;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaTable\Presets\PresetLimits;
use App\MediaTable\Presets\TemplateRecord;
use App\Tasks\Execution\Models\TaskPreset;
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
use App\Tasks\User\Convert\EditTracks;
use App\Web\Controllers\TrackPresetController;
use App\Web\Http\Request;
use App\Web\Http\RequestBody;
use App\Web\Http\Response;
use App\Web\Models\GeneralSearchResult;
use App\Web\Repositories\GeneralSearchRepository;
use App\Web\Repositories\PresetTemplateRepository;
use App\Web\Repositories\TrackPresetSampleFileRepository;
use App\Web\Repositories\TrackValueCountRepository;
use App\Web\Security\CsrfService;
use App\Web\Services\TrackEditor\TrackPresetResultPresenter;
use App\Web\Services\TrackEditor\TrackPresetResultService;
use App\Web\Services\TrackEditor\TrackPresetSampleFiles;
use App\Web\Services\TrackEditor\TrackPresetSuggestions;
use App\Web\Services\TrackEditor\TrackPresetTemplates;
use App\Web\Services\TrackEditor\TrackTemplateCopyFollow;
use App\Web\Services\TrackEditor\TrackTemplateLanguage;
use App\Web\Templating\ViewRenderer;
use App\Web\ValueCatalogs\LanguageCatalog;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileLookup;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\CheckedViewRenderer;
use Tests\Support\Web\ComboHosts;

/**
 * The Tracks Preset Builder's endpoints. A preset id that belongs to another task type is a
 * 404, so these endpoints cannot read or overwrite a foreign preset. Saves read the builder's
 * posted form and validate it through the real mapper, codec and parser, and the form
 * endpoint renders through the real views.
 */
#[AllowMockObjectsWithoutExpectations]
final class TrackPresetControllerTest extends TestCase
{
    private const string RULE_ID = '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b';

    private TaskPresetRepository&MockObject $repo;
    private CsrfService&Stub $csrf;
    private ViewRenderer $viewRenderer;
    private MediaFileRepository&Stub $mediaFiles;
    private MediaInfoRepository&Stub $mediainfo;
    private TrackPresetSampleFileRepository&Stub $sampleFileRepository;
    private GeneralSearchRepository&Stub $generalSearch;
    private AppSettingsRepository&MockObject $appSettings;
    private Config&Stub $config;
    private TrackValueCountRepository&Stub $trackValues;

    /** @var array<int, string> The live paths the Edit Tracks sample list reads, by id. */
    private array $samplePaths = [];

    protected function setUp(): void
    {
        $this->repo = $this->createMock(TaskPresetRepository::class);
        $this->csrf = self::createStub(CsrfService::class);
        $this->mediaFiles = self::createStub(MediaFileRepository::class);
        $this->mediaFiles->method('findLiveFilePathsByIds')->willReturnCallback(fn(): Result => Result::successWithArray($this->samplePaths));
        $this->mediainfo = self::createStub(MediaInfoRepository::class);
        $this->sampleFileRepository = self::createStub(TrackPresetSampleFileRepository::class);
        $this->generalSearch = self::createStub(GeneralSearchRepository::class);
        $this->appSettings = $this->createMock(AppSettingsRepository::class);
        $this->config = self::createStub(Config::class);
        $this->config->method('getAppDir')->willReturn(dirname(__DIR__, 4));
        $this->trackValues = self::createStub(TrackValueCountRepository::class);
        $this->trackValues->method('languages')->willReturn(Result::successWithArray(['EN', 'JA']));
        $this->trackValues->method('formats')->willReturn(Result::successWithArray(['MLP FBA', 'AAC']));
        $viewRenderer = self::createStub(ViewRenderer::class);
        $viewRenderer->method('render')->willReturn('RENDERED');
        $this->viewRenderer = $viewRenderer;
    }

    private function controller(): TrackPresetController
    {
        $normalizer = new TrackLanguageNormalizer(new LanguageUtils());
        $parser = new TrackRecipeV2Parser($normalizer, new TrackCustomRuleParser());
        $resultHandler = self::createStub(ResultHandler::class);

        return new TrackPresetController(
            $this->repo,
            $parser,
            new TrackPresetSuggestions($this->trackValues, new LanguageCatalog(new LanguageUtils()), self::createStub(ResultHandler::class)),
            $this->csrf,
            $resultHandler,
            $this->viewRenderer,
            self::createStub(LoggerInterface::class),
            new TrackPresetResultService(
                $this->mediaFiles,
                $this->mediainfo,
                new TrackSnapshotService($normalizer),
                $parser,
                new TrackRecipeV2Compiler(
                    $normalizer,
                    new TrackRoleDetector(),
                    new TrackConditionEvaluator($normalizer),
                    new TrackKeepSelector(),
                    new TrackSortRuleSorter(),
                    new TrackSafetyValidator(),
                    new TrackTitleTransformer(),
                ),
                new TrackPresetResultPresenter($normalizer, new TrackRoleDetector(), new TrackTitleTransformer(), \Tests\Support\TrackIssueTestFactory::evaluator()),
                new LanguageUtils(),
                $resultHandler,
            ),
            new TrackPresetSampleFiles(
                $this->sampleFileRepository,
                $this->generalSearch,
                $this->mediaFiles,
                $this->appSettings,
                $this->config,
                $resultHandler,
            ),
            new TaskRegistry(),
            new TrackPresetTemplates(
                new PresetTemplateRepository($this->config, self::createStub(LoggerInterface::class)),
                $this->repo,
                new TaskRegistry(),
                $parser,
                new LanguageCatalog(new LanguageUtils()),
                new TrackTemplateCopyFollow(
                    $this->repo,
                    new TaskRegistry(),
                    new PresetTemplateRepository($this->config, self::createStub(LoggerInterface::class)),
                    $parser,
                    new LanguageCatalog(new LanguageUtils()),
                    self::createStub(MediaWriteTransaction::class),
                    $resultHandler,
                    self::createStub(LoggerInterface::class),
                ),
                $resultHandler,
            ),
        );
    }

    /** File 11, an MKV with an English stereo and an English 5.1 track. */
    private function sampleFile(): void
    {
        $this->mediaFiles->method('findFileById')->willReturn(
            FileLookup::found(new MediaFile(11, 10, 1, '/m/Show/a.mkv', 'a.mkv', 'mkv', 1, null, 1, null, null, '2026-01-01 00:00:00', 'en')),
        );
        $this->mediainfo->method('findRecordByMediaFileId')->willReturn(Result::successWithObject(new MediaInfoRecord(audioTracks: [
            new MediaInfoAudio(streamOrder: 0, streamKindOrder: 0, uniqueId: 'a', format: 'AAC', title: 'English Stereo', language: 'en', channels: 2),
            new MediaInfoAudio(streamOrder: 1, streamKindOrder: 1, uniqueId: 'b', format: 'E-AC-3', title: 'English 5.1', language: 'en', channels: 6),
        ])));
    }

    private function renderingController(): TrackPresetController
    {
        $this->viewRenderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        return $this->controller();
    }

    /** @param array<string, mixed> $options */
    private function preset(?string $taskKey = null, int $id = 5, string $name = 'My Preset', array $options = [], string $description = ''): TaskPreset
    {
        $taskKey ??= TaskKeys::of(EditTracks::class);
        return new TaskPreset(
            id: $id,
            presetName: $name,
            taskKey: $taskKey,
            description: $description,
            options: $options,
            createdAt: '',
            updatedAt: '',
            lastRunStatus: null,
            lastRunAt: null,
        );
    }

    /** @param array<string, mixed> $body */
    private function post(array $body, ?int $routeId = null): Request
    {
        $routeParams = $routeId === null ? [] : ['id' => $routeId];
        return new Request('POST', '/presets/track', [], [], $body, $routeParams);
    }

    /** @return array<string, mixed> */
    private function body(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * The options of the list host with this id, as its `data-tpb-tokens` holds them.
     *
     * @return array<string, mixed>
     */
    private function listOptions(string $html, string $id): array
    {
        self::assertSame(1, preg_match('/id="' . preg_quote($id, '/') . '"[^>]*data-tpb-tokens="([^"]*)"/', $html, $match), "No list host $id.");
        $options = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true);
        self::assertIsArray($options);
        /** @var array<string, mixed> $options */
        return $options;
    }

    /**
     * The value a list posting `$name` starts on, with its label.
     *
     * @return array{mixed, ?string}
     */
    private static function picked(string $html, string $name): array
    {
        $host = ComboHosts::named($html, $name);

        return [$host['value'] ?? null, ComboHosts::pickedLabel($host)];
    }

    private function assertError(Response $response, int $status): void
    {
        self::assertSame($status, $response->getStatusCode());
        self::assertFalse($this->body($response)['ok']);
    }

    // builder

    public function testBuilderRendersWhenNoPresetIdSupplied(): void
    {
        $this->csrf->method('ensureSessionToken')->willReturn('tok');
        $this->repo->method('listAll')->willReturn(Result::successWithArray([]));

        $response = $this->controller()->builder(new Request('GET', '/presets/track/builder'));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testBuilderReturnsNotFoundWhenPresetLookupFails(): void
    {
        $this->repo->method('getById')->willReturn(Result::databaseFailure('nope'));

        $response = $this->controller()->builder(new Request('GET', '/presets/track/builder', ['preset_id' => '5']));

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('Preset not found', $response->getBody());
    }

    public function testBuilderRejectsAPresetThatIsNotEditTracks(): void
    {
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset(taskKey: 'convert')));

        $response = $this->controller()->builder(new Request('GET', '/presets/track/builder', ['preset_id' => '5']));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('not an <span class="option-name">Edit Tracks</span> preset', $response->getBody());
    }

    public function testBuilderRendersEverySectionOfAStoredPreset(): void
    {
        $this->csrf->method('ensureSessionToken')->willReturn('tok');
        $this->repo->method('listAll')->willReturn(Result::successWithArray([$this->preset(), $this->preset(taskKey: 'convert', id: 6, name: 'Other task')]));
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset(options: [
            'track_recipe' => ['version' => 2, 'text' => ['default' => ['mode' => 'position', 'position' => 1]]],
        ])));

        $html = $this->renderingController()->builder(new Request('GET', '/b', ['preset_id' => '5']))->getBody();

        foreach (['audio', 'text', 'video', 'custom'] as $kind) {
            self::assertStringContainsString('id="tpb-section-' . $kind . '"', $html);
        }
        self::assertStringContainsString('name="text[default][mode]" value="position" checked', $html);
        self::assertStringContainsString('name="text[default][position]" value="1"', $html);
        self::assertStringContainsString('Track Number', $html);
        self::assertStringNotContainsString('name="text[default][mode]" value="forced"', $html);
        self::assertStringContainsString('value="My Preset"', $html);
        self::assertStringContainsString('My Preset', $html);
        self::assertStringNotContainsString('Other task', $html);
        self::assertStringContainsString('track-preset-builder-modal', $html);
    }

    /** The menu lists Video, Audio and Subtitles with Audio open, and After sits right of Before. */
    public function testBuilderOrdersTheMenuAndTheResultSwitch(): void
    {
        $this->repo->method('listAll')->willReturn(Result::successWithArray([]));

        $html = $this->renderingController()->builder(new Request('GET', '/b', []))->getBody();

        self::assertGreaterThan(0, preg_match_all('/name="tpb_section" value="(\w+)"/', $html, $sections));
        self::assertSame(['video', 'audio', 'text', 'custom'], $sections[1]);
        self::assertStringContainsString('name="tpb_section" value="audio" checked', $html);
        self::assertGreaterThan(0, preg_match_all('/name="tpb_result_view" value="(\w+)"/', $html, $views));
        self::assertSame(['before', 'after'], $views[1]);
        self::assertStringContainsString('name="tpb_result_view" value="after" checked', $html);
    }

    /** CSS reads `data-checked` rather than the radios, so each holder renders its checked radio's value. */
    public function testEachRadioHolderRendersTheValueOfItsCheckedRadio(): void
    {
        $this->repo->method('listAll')->willReturn(Result::successWithArray([]));
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset(options: [
            'track_recipe' => ['version' => 2, 'text' => [
                'keep' => ['mode' => 'only', 'languages' => ['en'], 'if_none_match' => 'skip_file'],
                'default' => ['mode' => 'position', 'position' => 1],
            ]],
        ])));

        $html = $this->renderingController()->builder(new Request('GET', '/b', ['preset_id' => '5']))->getBody();
        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);

        $held = [];
        foreach ($document->querySelectorAll('.tpb-nav-radio, .tpb-mode-radio, .tpb-choice-radio, .tpb-result-view-radio') as $radio) {
            $holder = $radio->closest('[data-checked]');
            self::assertNotNull($holder, 'No data-checked holder for ' . $radio->getAttribute('name'));
            if ($radio->hasAttribute('checked')) {
                $key = ($holder->closest('[id]')?->getAttribute('id') ?? '') . ' ' . $holder->getAttribute('class') . ' ' . $holder->getAttribute('data-setting');
                self::assertSame((string) $radio->getAttribute('value'), $holder->getAttribute('data-checked'), $key);
                $held[trim($key)] = $holder->getAttribute('data-checked');
            }
        }

        self::assertSame(count($held), $document->querySelectorAll('[data-checked]')->length, 'A holder whose group has no checked radio.');
        self::assertSame('audio', $held['track-preset-builder tpb-body'] ?? null);
        self::assertSame('after', $held['tpb-result tpb-result'] ?? null);
        self::assertSame('only', $held['tpb-section-text modal-form-row tpb-setting keep'] ?? null);
        self::assertSame('skip_file', $held['tpb-section-text tpb-subrow'] ?? null);
        self::assertSame('position', $held['tpb-section-text modal-form-row tpb-setting default'] ?? null);
    }

    public function testBuilderOpensAsItsOwnDialogWhenStandalone(): void
    {
        $this->repo->method('listAll')->willReturn(Result::successWithArray([]));

        $html = $this->renderingController()->builder(new Request('GET', '/b', ['standalone' => '1']))->getBody();

        self::assertStringStartsWith('<div id="track-preset-builder-modal" class="modal-backdrop"', $html);
        self::assertStringContainsString('data-track-preset-close', $html);
        self::assertStringNotContainsString('data-track-preset-back>', $html);
        self::assertStringNotContainsString('data-track-preset-apply', $html);
    }

    public function testBuilderInsideEditTracksListsItsFilesAndShowsTheResultOnTheFirst(): void
    {
        $this->repo->method('listAll')->willReturn(Result::successWithArray([]));
        $this->samplePaths = [11 => '/m/Show/a.mkv', 12 => '/m/Show/b.mkv'];
        $this->sampleFile();

        $html = $this->renderingController()->builder(new Request('GET', '/b', ['file_ids' => '11,12,x,11']))->getBody();

        $files = ComboHosts::withId($html, 'tpb-sample-file');
        self::assertSame('_sample_file_id', $files['name'] ?? null);
        self::assertSame('track-preset-form', $files['form'] ?? null, 'The list posts with the form it stands outside.');
        self::assertSame(['11' => 'a.mkv', '12' => 'b.mkv'], ComboHosts::labels($files));
        self::assertSame('11', $files['value'] ?? null);
        self::assertStringNotContainsString('<select', $html);
        self::assertStringContainsString('2 files in Edit Tracks', $html);
        self::assertStringContainsString('Nothing changes yet. The&nbsp;tracks below stay as they are.', $html);
        self::assertStringContainsString('English 5.1', $html);
        self::assertStringContainsString('data-track-preset-apply', $html);
        self::assertStringContainsString('hx-trigger="change, tpb-input-pause"', $html);
    }

    public function testBuilderFromEditTracksIsADialogThatGoesBackToTheTracks(): void
    {
        $this->repo->method('listAll')->willReturn(Result::successWithArray([]));

        $html = $this->renderingController()->builder(new Request('GET', '/b', []))->getBody();

        self::assertStringStartsWith('<div id="track-preset-builder-modal" class="modal-backdrop"', $html);
        self::assertMatchesRegularExpression('/aria-label="Back to tracks"[^>]*data-track-preset-close|data-track-preset-close[^>]*aria-label="Back to tracks"/', $html);
        self::assertStringContainsString('data-track-preset-back>', $html);
    }

    public function testReopenDrawsThePostedFormAsItStoodAndSavesNothing(): void
    {
        $this->repo->expects(self::never())->method('createPreset');
        $this->repo->expects(self::never())->method('updatePreset');
        $this->repo->method('listAll')->willReturn(Result::successWithArray([]));
        $this->samplePaths = [11 => '/m/Show/a.mkv'];
        $this->sampleFile();

        $response = $this->renderingController()->reopen($this->post([
            '_name' => 'Half done',
            '_preset_id' => '0',
            '_file_ids' => '11',
            'text' => ['keep' => ['mode' => 'only', 'languages' => []], 'names' => ['mode' => 'template', 'template' => '']],
            'custom_rules' => [['id' => self::RULE_ID, 'enabled' => '1', 'conditions' => [], 'actions' => [['type' => 'remove']]]],
        ]));

        self::assertSame(200, $response->getStatusCode());
        $html = $response->getBody();
        self::assertStringContainsString('data-preset-id="0"', $html);
        self::assertStringContainsString('value="Half done"', $html);
        self::assertStringContainsString('name="text[keep][mode]" value="only" checked', $html, 'A setting the parser would refuse comes back as it stood.');
        self::assertStringContainsString('name="text[names][mode]" value="template" checked', $html);
        self::assertStringContainsString(self::RULE_ID, $html, 'A rule keeps its id, because it is the same preset.');
        self::assertSame('11', ComboHosts::withId($html, 'tpb-sample-file')['value'] ?? null);
    }

    public function testReopenOfADeletedPresetOpensItAsANewOne(): void
    {
        $this->repo->method('listAll')->willReturn(Result::successWithArray([]));
        $this->repo->method('getById')->willReturn(Result::fileNotFoundFailure('Preset 5 not found.'));

        $html = $this->renderingController()->reopen($this->post(['_name' => 'Mine', '_preset_id' => '5']))->getBody();

        self::assertStringContainsString('data-preset-id="0"', $html);
        self::assertStringContainsString('value="Mine"', $html);
    }

    public function testBuilderFromTaskPresetsShowsTheRememberedSampleFile(): void
    {
        $this->repo->method('listAll')->willReturn(Result::successWithArray([]));
        $this->config->method('settingString')->willReturn('/m/Show/a.mkv');
        $this->sampleFileRepository->method('fileAtPath')->willReturn(['id' => 11, 'path' => '/m/Show/a.mkv']);
        $this->sampleFile();

        $html = $this->renderingController()->builder(new Request('GET', '/b', ['standalone' => '1']))->getBody();

        self::assertStringContainsString('id="tpb-sample-search"', $html);
        self::assertStringContainsString('name="_sample_file_id" form="track-preset-form" value="11"', $html);
        self::assertStringContainsString('<bdi>a.mkv</bdi> is the sample file.', $html);
        self::assertStringContainsString('English Stereo', $html);
        self::assertDoesNotMatchRegularExpression('/id="tpb-sample-search"[^>]*autofocus/', $html, 'Opening the builder leaves focus where the builder puts it.');
    }

    // form

    public function testFormAnswersAChangeWithTheMenuBadgesAlone(): void
    {
        $response = $this->renderingController()->form($this->post([
            'audio' => ['keep' => ['mode' => 'only'], 'default' => ['mode' => 'position', 'position' => 1]],
            'text' => ['forced' => ['mode' => 'clear']],
        ]));

        $html = $response->getBody();
        self::assertStringNotContainsString('tpb-section-audio', $html);
        self::assertMatchesRegularExpression('/<span[^>]*id="tpb-count-audio"[^>]*hx-swap-oob="true"[^>]*>2</', $html);
        self::assertMatchesRegularExpression('/<span[^>]*id="tpb-count-text"[^>]*hx-swap-oob="true"[^>]*>1</', $html);
        self::assertStringContainsString('<span id="tpb-count-video" hx-swap-oob="true" hidden></span>', $html);
    }

    /** A change to one setting fills or empties the warnings under another. */
    public function testFormAnswersAChangeWithTheWarningsOfEveryOtherSection(): void
    {
        $html = $this->renderingController()->form($this->post(['text' => ['forced' => ['mode' => 'clear'], 'keep' => ['mode' => 'only', 'keep_forced' => '1']]]))->getBody();

        self::assertMatchesRegularExpression('/<div id="tpb-warnings-text-forced"[^>]*hx-swap-oob="true">\s*<[^>]*callout--warning/', $html);
        self::assertMatchesRegularExpression('/<div id="tpb-warnings-audio-names"[^>]*hx-swap-oob="true" hidden>/', $html);
    }

    /** A section that comes back carries its own warnings once. */
    public function testFormAnswersASectionWithItsWarningsInside(): void
    {
        $html = $this->renderingController()->form($this->post(['_section' => 'text', 'text' => ['names' => ['mode' => 'clear']]]))->getBody();

        self::assertSame(1, substr_count($html, 'id="tpb-warnings-text-names"'));
        self::assertMatchesRegularExpression('/<div id="tpb-warnings-text-names" class="tpb-warnings" role="status">/', $html);
    }

    public function testFormReadsAListPostedCommaJoinedAndTakesNoEditOnIt(): void
    {
        $response = $this->renderingController()->form($this->post([
            'audio' => ['keep' => ['mode' => 'only', 'languages' => 'en, ja,,en']],
            '_section' => 'audio',
            '_edit' => 'add',
            '_target' => 'audio.keep.languages',
            '_add' => ['audio.keep.languages' => 'ko'],
        ]));

        $html = $response->getBody();
        self::assertStringContainsString('<section class="tpb-section" id="tpb-section-audio"', $html);
        $options = $this->listOptions($html, 'tpb-audio-keep-languages');
        self::assertSame(['en', 'ja'], $options['values'] ?? null);
        self::assertSame('audio[keep][languages]', $options['name'] ?? null);
        self::assertStringNotContainsString('_add[', $html);
    }

    public function testFormRedrawsASortRuleWhoseCriterionChanged(): void
    {
        $response = $this->renderingController()->form($this->post([
            'text' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'sdh', 'direction' => 'descending']]]],
            '_section' => 'text',
        ]));

        $html = $response->getBody();
        self::assertStringContainsString('name="text[order][rules][0][direction]" value="first" checked', $html);
        self::assertStringContainsString('name="text[order][rules][0][direction]" value="last">', $html);
    }

    public function testBuilderCarriesTheBaseLanguagesAndTheLibrarysLanguagesAndFormats(): void
    {
        $this->repo->method('listAll')->willReturn(Result::successWithArray([]));

        $html = $this->renderingController()->builder(new Request('GET', '/b'))->getBody();

        self::assertSame(1, preg_match('/data-tpb-suggestions="([^"]*)"/', $html, $match));
        $data = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true);
        self::assertIsArray($data);
        $entries = $data['entries'] ?? null;
        $languages = $data['languages'] ?? null;
        $formats = $data['formats'] ?? null;
        self::assertIsArray($entries);
        self::assertIsArray($languages);
        self::assertIsArray($formats);
        $english = array_values(array_filter($entries, static fn(mixed $entry): bool => is_array($entry) && ($entry['value'] ?? null) === 'en'));
        self::assertSame('English', $english[0]['label'] ?? null);
        $aliases = $english[0]['aliases'] ?? null;
        self::assertIsArray($aliases);
        self::assertContains('eng', $aliases);
        self::assertSame(['en', 'ja'], $languages['audio'] ?? null);
        self::assertSame([['value' => 'MLP FBA', 'label' => 'TrueHD'], ['value' => 'AAC', 'label' => 'AAC']], $formats['audio'] ?? null);
    }

    public function testFormRendersARankedListAsAnOrderedTokenFieldAndAKeptListAsAPlainOne(): void
    {
        $html = $this->renderingController()->form($this->post([
            'audio' => [
                'keep' => ['mode' => 'only', 'languages' => ['ja']],
                'order' => ['mode' => 'sort', 'rules' => [['by' => 'language', 'values' => ['tl', 'original']], ['by' => 'format', 'values' => ['MLP FBA']]]],
            ],
            '_section' => 'audio',
        ]))->getBody();

        $kept = $this->listOptions($html, 'tpb-audio-keep-languages');
        self::assertSame(['type' => 'language', 'kind' => 'audio', 'name' => 'audio[keep][languages]', 'values' => ['ja']], array_intersect_key($kept, array_flip(['type', 'kind', 'name', 'values'])));
        self::assertTrue($kept['allowOriginal'] ?? null);
        self::assertFalse($kept['allowNoLanguage'] ?? null, 'Also Remove Tracks with No Language decides those tracks.');
        self::assertFalse($kept['ranked'] ?? null);
        self::assertSame(100, $kept['maxValues'] ?? null);
        self::assertSame('Add a language to languages to keep', $kept['label'] ?? null);

        $ranked = $this->listOptions($html, 'tpb-audio-order-rules-0-values');
        self::assertSame(['tl', 'original'], $ranked['values'] ?? null);
        self::assertSame('audio[order][rules][0][values]', $ranked['name'] ?? null);
        self::assertTrue($ranked['ranked'] ?? null);
        self::assertTrue($ranked['allowNoLanguage'] ?? null);

        $formats = $this->listOptions($html, 'tpb-audio-order-rules-1-values');
        self::assertSame('format', $formats['type'] ?? null);
        self::assertFalse($formats['allowOriginal'] ?? null);
        self::assertFalse($formats['allowNoLanguage'] ?? null);
        self::assertSame(['MLP FBA' => 'TrueHD'], $formats['labels'] ?? null);
        self::assertStringContainsString('id="tpb-audio-rule-format-handle" draggable="true"', $html);
        self::assertStringNotContainsString('_add[', $html);
        self::assertMatchesRegularExpression('/id="tpb-audio-order-copy"[^>]*>Copy Kept Languages</', $html);
    }

    public function testFormMovesASortRuleAndReturnsFocusToItsHandle(): void
    {
        $html = $this->renderingController()->form($this->post([
            'audio' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'language', 'values' => ['tl']], ['by' => 'channels', 'direction' => 'ascending']]]],
            '_section' => 'audio',
            '_edit' => 'move',
            '_target' => 'audio.order.rules',
            '_index' => '1',
            '_to' => '0',
            '_focus' => 'tpb-audio-rule-channels-handle',
        ]))->getBody();

        self::assertStringContainsString('name="audio[order][rules][0][direction]" value="ascending" checked', $html);
        self::assertSame(['tl'], $this->listOptions($html, 'tpb-audio-order-rules-1-values')['values'] ?? null);
        self::assertMatchesRegularExpression('/id="tpb-audio-rule-channels-handle"[^>]*autofocus/', $html);
    }

    /** A custom rule moves as a sort rule does, and focus follows its handle. */
    public function testFormMovesACustomRuleAndReturnsFocusToItsHandle(): void
    {
        $first = '11111111-1111-4111-8111-111111111111';
        $second = '22222222-2222-4222-8222-222222222222';
        $rule = static fn(string $id, string $language): array => [
            'id' => $id,
            'enabled' => '1',
            'conditions' => [['source' => 'audio', 'field' => 'language', 'operator' => 'equals', 'value' => $language]],
            'actions' => [['type' => 'remove']],
        ];
        $html = $this->renderingController()->form($this->post([
            'custom_rules' => [$rule($first, 'en'), $rule($second, 'ja')],
            '_section' => 'custom',
            '_edit' => 'move',
            '_target' => 'custom_rules',
            '_index' => '1',
            '_to' => '0',
            '_focus' => "tpb-rule-$second-handle",
        ]))->getBody();

        self::assertStringContainsString('name="custom_rules[0][id]" value="' . $second . '"', $html);
        self::assertStringContainsString('name="custom_rules[1][id]" value="' . $first . '"', $html);
        self::assertStringContainsString('data-tpb-rank-list>', $html);
        self::assertMatchesRegularExpression('/id="tpb-rule-' . $second . '-handle" draggable="true"[^>]*autofocus/', $html);
        self::assertMatchesRegularExpression('/id="tpb-rule-' . $first . '-handle" draggable="true"[^>]*hx-trigger="tpb-move"[^>]*&quot;_edit&quot;:&quot;move&quot;,&quot;_target&quot;:&quot;custom_rules&quot;,&quot;_index&quot;:&quot;1&quot;/', $html);
    }

    public function testFormCopiesTheKeptLanguagesIntoTheLanguageRule(): void
    {
        $html = $this->renderingController()->form($this->post([
            'text' => [
                'keep' => ['mode' => 'only', 'languages' => ['tl', 'en']],
                'order' => ['mode' => 'sort', 'rules' => [['by' => 'forced', 'direction' => 'first']]],
            ],
            '_section' => 'text',
            '_edit' => 'copy',
            '_target' => 'text.order.rules',
        ]))->getBody();

        ComboHosts::named($html, 'text[order][rules][1][by]');
        self::assertSame(['tl', 'en'], $this->listOptions($html, 'tpb-text-order-rules-1-values')['values'] ?? null);
    }

    public function testTrackNamesOfferTheTemplateInputWithTheTokensOfItsType(): void
    {
        $html = $this->renderingController()->form($this->post([
            'video' => ['names' => ['mode' => 'template', 'template' => '{resolution} {hdr}']],
            '_section' => 'video',
        ]))->getBody();

        self::assertStringContainsString('<input type="hidden" id="tpb-video-names-template" name="video[names][template]"', $html);
        self::assertStringContainsString('value="{resolution} {hdr}" data-tpb-template-value>', $html);
        self::assertStringContainsString('data-on-mount="track-preset.mount-template"', $html);
        self::assertSame(1, preg_match('/data-catalog="([^"]*)"/', $html, $match));
        $catalog = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true);
        self::assertIsArray($catalog);
        $ids = array_column($catalog, 'id');
        self::assertContains('resolution', $ids);
        self::assertNotContains('channels', $ids);
        self::assertMatchesRegularExpression('/data-token="resolution"\s+data-action="track-preset.insert-token" data-action-mousedown="track-preset.keep-caret">Resolution</', $html);
    }

    /** The menu offers Export and Import, and each has a view and a footer of its own. */
    public function testBuilderOffersExportAndImportAndTheSdhFlag(): void
    {
        $this->repo->method('listAll')->willReturn(Result::successWithArray([]));

        $html = $this->renderingController()->builder(new Request('GET', '/b', []))->getBody();

        self::assertStringContainsString('<section class="tpb" id="track-preset-builder" data-toast-host data-view="default"', $html);
        self::assertStringContainsString('data-track-preset-action="export">', $html);
        self::assertStringContainsString('data-track-preset-action="import">', $html);
        foreach (['default' => 3, 'templates' => 3, 'export' => 2, 'import' => 2] as $view => $regions) {
            self::assertSame($regions, substr_count($html, 'data-tpb-view="' . $view . '"'), "The regions of the $view view and its footer.");
        }
        self::assertStringContainsString('id="track-builder-export-textarea"', $html);
        self::assertStringContainsString('<input type="file" id="track-builder-import-file" accept="application/json,.json" data-most-bytes="' . ImportLimit::MOST_BYTES . '" hidden>', $html);
        self::assertStringContainsString('<span class="modal-form-label" id="tpb-text-sdh-label">SDH Flag</span>', $html);
        self::assertStringContainsString('name="text[sdh][mode]" value="leave" checked', $html);
        self::assertStringContainsString('has the word SDH, CC, or HoH gets the flag.', $html);
        self::assertStringNotContainsString('name="audio[sdh][mode]"', $html);
    }

    public function testImportOpensTheExportAsANewPresetThatIsNotSaved(): void
    {
        $this->repo->expects(self::never())->method('createPreset');
        $this->repo->expects(self::never())->method('updatePreset');
        $this->repo->method('listAll')->willReturn(Result::successWithArray([]));

        $response = $this->renderingController()->import($this->post([
            'name' => 'Shared preset',
            'recipe' => ['version' => 2, 'text' => ['sdh' => ['mode' => 'from_title']], 'custom_rules' => [[
                'id' => self::RULE_ID,
                'enabled' => true,
                'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => []],
                'edits' => ['disposition' => 'remove'],
            ]]],
            'standalone' => true,
        ]));

        self::assertSame(200, $response->getStatusCode());
        $html = $response->getBody();
        self::assertStringStartsWith('<div id="track-preset-builder-modal" class="modal-backdrop"', $html);
        self::assertStringContainsString('data-preset-id="0"', $html);
        self::assertStringContainsString('value="Shared preset"', $html);
        self::assertStringContainsString('name="text[sdh][mode]" value="from_title" checked', $html);
        self::assertStringContainsString('name="custom_rules[0][id]"', $html);
        self::assertStringNotContainsString(self::RULE_ID, $html, 'An imported rule gets a new id, as a duplicate does.');
    }

    /** A shared file keeps the limits every preset has, and its name loses what does not show. */
    public function testImportHoldsAPresetToTheLimits(): void
    {
        $this->repo->method('listAll')->willReturn(Result::successWithArray([]));
        $controller = $this->renderingController();

        $this->assertError($controller->import($this->post(['name' => str_repeat('a', 101), 'recipe' => ['version' => 2]])), 400);
        $shown = $controller->import($this->post(['name' => "Sha\u{202E}red", 'recipe' => ['version' => 2]]))->getBody();
        self::assertStringContainsString('value="Shared"', $shown);
    }

    /**
     * A body past the limit of a whole request is refused by its size before it is decoded, so its
     * preset is never read.
     */
    public function testImportRefusesABodyPastTheRequestLimitByItsSize(): void
    {
        $json = (string) json_encode(['name' => 'Big', 'recipe' => ['version' => 2], 'standalone' => true]);
        $request = new Request('POST', '/presets/track', [], ['Content-Type' => 'application/json'], RequestBody::undecoded($json . str_repeat(' ', 4 * 1024 * 1024 - strlen($json)), 'application/json'));
        $request->acceptBody();

        $response = $this->renderingController()->import($request);

        $this->assertError($response, 413);
        self::assertSame('The tracks preset is 4.00 MB, and a tracks preset takes at most 2.00 MB.', $this->body($response)['error']);
    }

    /**
     * The limit is the preset's, as the dialog measured the file, so the ids of the files Edit Tracks
     * has open do not count against it, and a body larger than 2 MB with a small preset is opened.
     */
    public function testImportCountsThePresetAndNotTheFilesOfEditTracks(): void
    {
        $this->repo->method('listAll')->willReturn(Result::successWithArray([]));
        $fileIds = implode(',', range(1_000_000, 1_300_000));
        self::assertGreaterThan(ImportLimit::MOST_BYTES, strlen($fileIds));
        $json = (string) json_encode(['name' => 'Shared', 'recipe' => ['version' => 2], 'standalone' => false, 'file_ids' => $fileIds]);
        $request = new Request('POST', '/presets/track', [], ['Content-Type' => 'application/json'], RequestBody::undecoded($json, 'application/json'));
        $request->acceptBody();

        $response = $this->renderingController()->import($request);

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
    }

    /** A preset past the limit is refused by its own size, though the body holds little else. */
    public function testImportRefusesAPresetPastTheLimitByItsOwnSize(): void
    {
        $json = (string) json_encode(['name' => 'Big', 'description' => str_repeat('a', ImportLimit::MOST_BYTES), 'recipe' => ['version' => 2], 'standalone' => true]);
        $request = new Request('POST', '/presets/track', [], ['Content-Type' => 'application/json'], RequestBody::undecoded($json, 'application/json'));
        $request->acceptBody();

        $response = $this->renderingController()->import($request);

        $this->assertError($response, 413);
        self::assertSame('The tracks preset is 2.00 MB, and a tracks preset takes at most 2.00 MB.', $this->body($response)['error']);
    }

    /** A recipe the parser takes can still be larger than a preset may be. */
    public function testASaveHoldsAPresetToTheLimits(): void
    {
        $this->repo->expects(self::never())->method('createPreset');
        $controller = $this->controller();

        $this->assertError($controller->create($this->post(['preset_name' => str_repeat('a', 101)])), 400);
        $this->assertError($controller->create($this->post(['preset_name' => "\u{200B}"])), 400);
        $rule = static fn(int $index): array => [
            'id' => sprintf('6f1c2a3b-4d5e-4f60-8a7b-%012d', $index),
            'enabled' => '1',
            'timing' => 'before',
            'conditions' => array_fill(0, 12, ['join' => 'and', 'source' => 'any', 'field' => 'title', 'operator' => 'contains', 'value' => str_repeat('a', 1000)]),
            'actions' => [['type' => 'keep']],
        ];
        $response = $controller->create($this->post(['preset_name' => 'Large', 'custom_rules' => array_map($rule, range(1, 50))]));
        $this->assertError($response, 400);
        self::assertStringContainsString('512 KB', Cast::toString($this->body($response)['error']));
    }

    // templates

    public function testTemplatesAreListedForTheLanguageAsked(): void
    {
        $english = $this->listedTemplates(new Request('GET', '/t'));
        $german = $this->listedTemplates(new Request('GET', '/t', ['language' => 'DE']));

        self::assertCount(16, $english);
        self::assertSame($english, $this->listedTemplates(new Request('GET', '/t', ['language' => 'xx'])));
        self::assertSame('Anime German Dub', $german['anime-english-dub']['name']);
        self::assertSame($english['original-language-first'], $german['original-language-first']);
        self::assertSame([true, false], [$english['english-subtitles-only']['removes_tracks'], $english['english-first']['removes_tracks']]);
        self::assertContains('de', TrackTemplateLanguage::languages(Cast::toStringKeyedArray($german['english-subtitles-only']['recipe'])));
    }

    /** @return array<string, array<string, mixed>> the listed templates by id */
    private function listedTemplates(Request $request): array
    {
        $data = Cast::toStringKeyedArray($this->body($this->controller()->templates($request))['data']);
        $byId = [];
        foreach (Cast::toList($data['templates'] ?? null) as $template) {
            $template = Cast::toStringKeyedArray($template);
            $byId[Cast::toString($template['id'])] = $template;
        }

        return $byId;
    }

    public function testImportTemplateSavesAPresetUnderAFreeNameWithItsDescription(): void
    {
        $this->repo->method('freeName')->willReturn(Result::successWithString('German First (2)'));
        $this->repo->expects(self::once())->method('createPreset')
            ->with(
                'German First (2)',
                TaskKeys::of(EditTracks::class),
                self::stringContains('German'),
                self::callback(static fn(array $options): bool => in_array('de', TrackTemplateLanguage::languages(Cast::toStringKeyedArray($options['track_recipe'] ?? null)), true)),
            )
            ->willReturn(Result::successWithInt(77));
        $this->repo->method('storedCopy')->willReturn(Result::successWithArray(['template_json' => '', 'name' => 'German First (2)', 'description' => 'German.', 'options' => []]));
        // The preset keeps a record of the template, written for German, so it follows the template.
        $this->repo->expects(self::once())->method('noteTemplateRecord')
            ->with(77, self::callback(static fn(string $json): bool => TemplateRecord::fromJson($json)?->template === 'english-first' && TemplateRecord::fromJson($json)->language === 'de'))
            ->willReturn(Result::success());

        $response = $this->controller()->importTemplate($this->post(['template' => 'english-first', 'language' => 'de']));

        self::assertSame(201, $response->getStatusCode());
        $data = Cast::toStringKeyedArray($this->body($response)['data']);
        self::assertStringContainsString('German', Cast::toString($data['description']));
        self::assertSame(['preset_id' => 77, 'preset_name' => 'German First (2)', 'removes_tracks' => false], array_diff_key($data, ['description' => '']));
    }

    public function testImportTemplateRefusesOneThatIsNotShipped(): void
    {
        $this->repo->expects(self::never())->method('createPreset');

        $this->assertError($this->controller()->importTemplate($this->post(['template' => '../style/hdr-colors'])), 404);
    }

    /** While a template is chosen, the panel compiles it and the form keeps its own badges. */
    public function testFormShowsTheChosenTemplatesSettingsAndResult(): void
    {
        $this->sampleFile();
        $html = $this->renderingController()->form($this->post(['_template' => 'english-subtitles-only', '_template_language' => 'fr', '_sample_file_id' => 11]))->getBody();

        self::assertMatchesRegularExpression('/<div id="tracks-builder-templates-rows"[^>]*hx-swap-oob="true">/', $html);
        self::assertStringContainsString('Only These Languages: French', $html);
        self::assertStringContainsString('<span id="tpb-removal" hx-swap-oob="true" hidden></span>', $html, 'The badge is the one of the form.');
        self::assertStringContainsString('<span id="tpb-count-text" hx-swap-oob="true" hidden></span>', $html);
        self::assertStringNotContainsString('tracks-builder-templates-rows', $this->renderingController()->form($this->post(['_template' => '']))->getBody());
    }

    public function testFormSaysWhetherThePresetRemovesTracks(): void
    {
        $html = $this->renderingController()->form($this->post(['text' => ['keep' => ['mode' => 'none']]]))->getBody();

        self::assertMatchesRegularExpression('/<span[^>]*id="tpb-removal"[^>]*hx-swap-oob="true"[^>]*>Removes Tracks</', $html);
    }

    public function testTheBuilderOffersTemplatesAndMarksAPresetThatRemovesTracks(): void
    {
        $removing = $this->preset(name: 'Keeps English', options: ['track_recipe' => ['version' => 2, 'text' => ['keep' => ['mode' => 'only', 'languages' => ['en'], 'if_none_match' => 'keep_all']]]]);
        $this->repo->method('getById')->willReturn(Result::successWithObject($removing));
        $this->repo->method('listAll')->willReturn(Result::successWithArray([$removing]));

        $html = $this->renderingController()->builder(new Request('GET', '/b', ['preset_id' => '5']))->getBody();

        self::assertStringContainsString('data-track-preset-action="templates"', $html);
        self::assertStringContainsString('id="tracks-builder-templates-language"', $html);
        self::assertMatchesRegularExpression('/<span[^>]*id="tpb-removal"[^>]*>Removes Tracks</', $html);
        self::assertStringContainsString('&quot;badge&quot;:&quot;Removes Tracks&quot;', $html);
        self::assertStringContainsString('maxlength="100"', $html);
    }

    /** A preset applied unsaved opens as an edit of itself, so its rules keep their ids. */
    public function testImportOpensAnUnsavedVersionOfASavedPreset(): void
    {
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset()));
        $this->repo->method('listAll')->willReturn(Result::successWithArray([]));

        $html = $this->renderingController()->import($this->post([
            'preset_id' => 5,
            'recipe' => ['version' => 2, 'custom_rules' => [[
                'id' => self::RULE_ID,
                'enabled' => true,
                'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => []],
                'edits' => ['disposition' => 'remove'],
            ]]],
            'standalone' => true,
        ]))->getBody();

        self::assertStringContainsString('data-preset-id="5"', $html);
        self::assertStringContainsString('value="My Preset"', $html);
        self::assertStringContainsString(self::RULE_ID, $html);
    }

    public function testImportRefusesAPresetOfAnotherTask(): void
    {
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset(taskKey: 'convert')));

        $this->assertError($this->controller()->import($this->post(['preset_id' => 5, 'recipe' => ['version' => 2]])), 404);
    }

    public function testImportRefusesARecipeTheParserRefuses(): void
    {
        $response = $this->controller()->import($this->post(['name' => 'Old', 'recipe' => ['version' => 1]]));

        $this->assertError($response, 400);
        self::assertSame(NameMark::fromStars('This preset was made for another version of Tabularr. Import it again, or make it again in the *Tracks Preset Builder*.'), $this->body($response)['error']);
    }

    public function testImportRefusesABodyWithNoRecipe(): void
    {
        $response = $this->controller()->import($this->post(['name' => 'Nothing']));

        $this->assertError($response, 400);
        self::assertSame('This file holds no tracks preset.', $this->body($response)['error']);
    }

    public function testBuilderShowsAStoredCustomRuleAsRows(): void
    {
        $this->repo->method('listAll')->willReturn(Result::successWithArray([]));
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset(options: ['track_recipe' => ['version' => 2, 'custom_rules' => [[
            'id' => self::RULE_ID,
            'enabled' => false,
            'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [
                ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [
                    ['kind' => 'condition', 'field' => 'stream_kind', 'operator' => 'equals', 'value' => 'audio'],
                    ['kind' => 'condition', 'field' => 'format', 'operator' => 'equals', 'value' => 'TrueHD'],
                ]],
            ]],
            'edits' => ['disposition' => 'remove'],
        ]]]])));

        $html = $this->renderingController()->builder(new Request('GET', '/b', ['preset_id' => '5']))->getBody();

        self::assertStringContainsString('name="custom_rules[0][id]" value="' . self::RULE_ID . '"', $html);
        self::assertMatchesRegularExpression('/id="tpb-rule-0-enabled" class="shared-builder-enabled-check" name="custom_rules\[0\]\[enabled\]" value="1" aria-label="Rule 1 is on" hx-trigger/', $html);
        self::assertSame(['audio', 'Audio'], self::picked($html, 'custom_rules[0][conditions][0][source]'));
        self::assertSame(['format', 'Format'], self::picked($html, 'custom_rules[0][conditions][0][field]'));
        self::assertStringContainsString('name="custom_rules[0][conditions][0][value]"', $html);
        self::assertStringContainsString('value="TrueHD"', $html);
        self::assertSame(['remove', 'Remove the Track'], self::picked($html, 'custom_rules[0][actions][0][type]'));
        self::assertStringContainsString('shared-builder-row tpb-crule-row is-disabled', $html);
        self::assertStringNotContainsString('No custom rules.', $html);
    }

    public function testFormAddsACustomRuleAndRedrawsTheSection(): void
    {
        $response = $this->renderingController()->form($this->post([
            '_section' => 'custom',
            '_edit' => 'add',
            '_target' => 'custom_rules',
            '_focus' => 'tpb-rule-0-cond-0-source',
        ]));

        $html = $response->getBody();
        self::assertStringStartsWith('<section class="tpb-section" id="tpb-section-custom"', $html);
        self::assertMatchesRegularExpression('/id="tpb-rule-0-cond-0-source"[^>]*hx-post="\/partials\/ctx-dialog\/edit-tracks\/preset-builder\/form" hx-target="#tpb-section-custom" hx-swap="outerHTML" hx-sync="#track-preset-form:queue all"[^>]*autofocus/', $html);
        self::assertStringContainsString('<span class="tpb-crule-lead">IF</span>', $html);
        self::assertStringContainsString('<span class="tpb-crule-lead">THEN</span>', $html);
        self::assertMatchesRegularExpression('/<span[^>]*id="tpb-count-custom"[^>]*hx-swap-oob="true"[^>]*>1</', $html);
    }

    public function testFormRedrawsAConditionWhoseFieldChanged(): void
    {
        $html = $this->renderingController()->form($this->post([
            '_section' => 'custom',
            'custom_rules' => [[
                'id' => self::RULE_ID,
                'enabled' => '1',
                'conditions' => [['source' => 'file', 'field' => 'title', 'operator' => 'contains', 'value' => 'ja']],
                'actions' => [['type' => 'flag', 'flag' => 'forced', 'state' => 'off']],
            ]],
        ]))->getBody();

        self::assertSame(['file_original_language', 'Original Language'], self::picked($html, 'custom_rules[0][conditions][0][field]'));
        self::assertSame(['equals', '='], self::picked($html, 'custom_rules[0][conditions][0][operator]'));
        self::assertArrayNotHasKey('contains', ComboHosts::labels(ComboHosts::named($html, 'custom_rules[0][conditions][0][operator]')));
        self::assertSame(['ja', 'Japanese'], self::picked($html, 'custom_rules[0][conditions][0][value]'));
        self::assertSame(['forced', 'Forced'], self::picked($html, 'custom_rules[0][actions][0][flag]'));
        self::assertSame(['off', 'Off'], self::picked($html, 'custom_rules[0][actions][0][state]'));
    }

    public function testFormKeepsARuleTheRowsCannotShow(): void
    {
        $rule = ['id' => self::RULE_ID, 'enabled' => true, 'match' => ['kind' => 'group', 'combinator' => 'any', 'negated' => true, 'children' => [
            ['kind' => 'condition', 'field' => 'stream_order', 'operator' => 'equals', 'value' => 1],
        ]], 'edits' => ['disposition' => 'remove']];

        $html = $this->renderingController()->form($this->post(['_section' => 'custom', 'custom_rules' => [$rule]]))->getBody();

        self::assertStringContainsString('name="custom_rules[0][kept]" value="' . htmlspecialchars((string) json_encode($rule, JSON_UNESCAPED_SLASHES), ENT_QUOTES) . '"', $html);
        self::assertStringContainsString('This rule uses conditions the builder cannot show, so saving keeps it as it is.', $html);
    }

    public function testCreateStoresAPostedCustomRule(): void
    {
        $this->repo->expects($this->once())->method('createPreset')
            ->with('Rules', TaskKeys::of(EditTracks::class), '', self::callback(static function (array $options): bool {
                $rules = self::dig($options, 'track_recipe', 'custom_rules');

                return is_array($rules) && count($rules) === 1 && self::dig($rules, 0, 'id') === self::RULE_ID
                    && self::dig($rules, 0, 'edits', 'disposition') === 'remove'
                    && self::dig($rules, 0, 'match', 'children', 0, 'children', 1) === ['kind' => 'condition', 'field' => 'channels', 'operator' => 'greater_or_equal', 'value' => 8];
            }))
            ->willReturn(Result::successWithInt(9));

        $response = $this->controller()->create($this->post([
            'preset_name' => 'Rules',
            'custom_rules' => [[
                'id' => self::RULE_ID,
                'enabled' => '1',
                'conditions' => [['source' => 'audio', 'field' => 'channels', 'operator' => 'greater_or_equal', 'value' => '8']],
                'actions' => [['type' => 'remove']],
            ]],
        ]));

        self::assertSame(201, $response->getStatusCode());
    }

    public function testFormIgnoresASectionThatIsNotATrackType(): void
    {
        $html = $this->renderingController()->form($this->post(['_section' => '../layout']))->getBody();

        self::assertStringNotContainsString('<section', $html);
        self::assertStringContainsString('id="tpb-count-custom"', $html);
    }

    public function testFormRedrawsTheResultOnTheChosenFile(): void
    {
        $this->sampleFile();

        $html = $this->renderingController()->form($this->post([
            'audio' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'channels', 'direction' => 'descending']]]],
            '_sample_file_id' => '11',
        ]))->getBody();

        self::assertMatchesRegularExpression('/English 5\.1.*English Stereo/s', $html);
        self::assertStringContainsString('data-tooltip="Changed by Order."', $html);
        self::assertMatchesRegularExpression('/id="tpb-result-body" hx-swap-oob="true" data-tpb-example="\{&quot;audio&quot;:\{/', $html);
        self::assertStringNotContainsString('id="tpb-result-file"', $html);
    }

    public function testFormShowsTheHandEditsOfEditTracksInTheResult(): void
    {
        $this->sampleFile();

        $html = $this->renderingController()->form($this->post([
            'audio' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'channels', 'direction' => 'descending']]]],
            '_sample_file_id' => '11',
            '_hand_edits' => (string) json_encode(['11' => ['1' => ['keep' => false]], '12' => ['0' => ['keep' => false]]]),
        ]))->getBody();

        self::assertStringContainsString('data-tooltip="Removed by a hand edit in Edit Tracks."', $html);
        self::assertStringContainsString('1 kept, 1 removed', $html);
    }

    public function testBuilderInsideEditTracksShowsAndPostsTheHandEdits(): void
    {
        $this->repo->method('listAll')->willReturn(Result::successWithArray([]));
        $this->samplePaths = [11 => '/m/Show/a.mkv'];
        $this->sampleFile();
        $handEdits = (string) json_encode(['11' => ['1' => ['keep' => false]]]);

        $html = $this->renderingController()->builder(new Request('GET', '/b', ['file_ids' => '11', 'hand_edits' => $handEdits]))->getBody();

        self::assertStringContainsString('name="_hand_edits" value="' . htmlspecialchars($handEdits, ENT_QUOTES) . '"', $html);
        self::assertStringContainsString('data-tooltip="Removed by a hand edit in Edit Tracks."', $html);
        // BLANK-PRESET-NOTE-WITH-HAND-EDITS: the preset is blank, but the tracks below show the hand edits Apply writes.
        self::assertStringContainsString('This preset changes nothing yet. The&nbsp;tracks below show your edits in Edit Tracks.', $html);
        self::assertStringNotContainsString('The&nbsp;tracks below stay as they are.', $html);
    }

    /** Edit Tracks posts its files and hand edits, because those of a few hundred files outgrow an address. */
    public function testBuilderPostedByEditTracksShowsTheHandEditsOfItsBody(): void
    {
        $this->repo->method('listAll')->willReturn(Result::successWithArray([]));
        $this->samplePaths = [11 => '/m/Show/a.mkv'];
        $this->sampleFile();
        $handEdits = (string) json_encode(['11' => ['1' => ['keep' => false]]]);

        $html = $this->renderingController()->builder(new Request('POST', '/b', body: ['file_ids' => '11', 'hand_edits' => $handEdits]))->getBody();

        self::assertStringContainsString('name="_hand_edits" value="' . htmlspecialchars($handEdits, ENT_QUOTES) . '"', $html);
        self::assertStringContainsString('data-tooltip="Removed by a hand edit in Edit Tracks."', $html);
    }

    public function testFormWithNoFileSaysSo(): void
    {
        self::assertStringContainsString('No file is chosen yet.', $this->renderingController()->form($this->post([]))->getBody());
    }

    public function testFormShowsWhyThePresetCannotRunYet(): void
    {
        $this->sampleFile();

        $html = $this->renderingController()->form($this->post([
            'audio' => ['names' => ['mode' => 'template', 'template' => '{nope}']],
            '_sample_file_id' => '11',
        ]))->getBody();

        self::assertStringContainsString('This preset cannot run yet.', $html);
    }

    public function testFormRemembersAPickedSampleFileAndRedrawsThePicker(): void
    {
        $this->sampleFile();
        $this->sampleFileRepository->method('fileAtPath')->willReturn(['id' => 11, 'path' => '/m/Show/a.mkv']);
        $this->appSettings->expects(self::once())->method('upsertRaw')
            ->with(TrackPresetSampleFiles::SETTING_KEY, '/m/Show/a.mkv')
            ->willReturn(Result::successWithBool(true));

        $html = $this->renderingController()->form($this->post(['_pick_sample' => '11', '_sample_file_id' => '0']))->getBody();

        self::assertMatchesRegularExpression('/id="tpb-sample-search"[^>]*autofocus/', $html, 'The redraw takes away the focused hit, so focus returns to the search.');
        self::assertStringContainsString('<div class="tpb-result-file" id="tpb-result-file" hx-swap-oob="true">', $html);
        self::assertStringContainsString('name="_sample_file_id" form="track-preset-form" value="11"', $html);
        self::assertStringContainsString('<bdi>a.mkv</bdi> is the sample file.', $html);
        self::assertStringContainsString('English Stereo', $html);
    }

    // sample files and the recipe

    public function testSampleFilesRendersEachHitWithItsFile(): void
    {
        $this->generalSearch->method('search')->willReturn(Result::successWithArray(['items' => [
            new GeneralSearchResult('series', 7, 70, 'Black Cat', '', '', '', 2005, null, null, null, null, null),
        ], 'has_more' => false, 'stopped' => false, 'close_search' => false]));
        $this->sampleFileRepository->method('firstFileOfTitle')->willReturn(['id' => 11, 'path' => '/m/Black Cat - S01E01.mkv']);

        $html = $this->renderingController()->sampleFiles(new Request('GET', '/s', ['q' => 'black cat']))->getBody();

        self::assertStringContainsString('Black Cat (2005)', $html);
        self::assertStringContainsString('Black Cat - S01E01.mkv', $html);
        self::assertStringContainsString('hx-vals="{&quot;_pick_sample&quot;:11}"', $html);
    }

    public function testSampleFilesSaysWhenNothingMatches(): void
    {
        $this->generalSearch->method('search')->willReturn(Result::successWithArray(['items' => [], 'has_more' => false, 'stopped' => false, 'close_search' => false]));

        $html = $this->renderingController()->sampleFiles(new Request('GET', '/s', ['q' => 'zz']))->getBody();

        self::assertStringContainsString('No title or episode with track information matches.', $html);
        self::assertSame('', trim($this->renderingController()->sampleFiles(new Request('GET', '/s', ['q' => ' ']))->getBody()));
    }

    public function testRecipeAnswersWithTheValidatedRecipeAndSavesNothing(): void
    {
        $this->repo->expects(self::never())->method('updatePreset');
        $this->repo->expects(self::never())->method('createPreset');

        $response = $this->controller()->recipe($this->post(['audio' => ['default' => ['mode' => 'position', 'position' => 1]]]));

        self::assertSame(200, $response->getStatusCode());
        $data = $this->body($response)['data'];
        self::assertIsArray($data);
        $recipe = $data['recipe'];
        self::assertIsArray($recipe);
        self::assertSame(2, $recipe['version']);
        $audio = $recipe['audio'];
        self::assertIsArray($audio);
        self::assertSame(['mode' => 'position', 'position' => 1], $audio['default']);
        self::assertFalse($data['removes_tracks']);
    }

    /** A form that equals the saved preset is no unsaved version of it, whatever its modes hide. */
    public function testRecipeSaysWhetherTheFormMatchesTheSavedPreset(): void
    {
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset(options: ['track_recipe' => ['version' => 2, 'audio' => ['names' => ['mode' => 'clear']]]])));

        self::assertTrue($this->matchesSaved(['_preset_id' => '5', 'audio' => ['names' => ['mode' => 'clear', 'template' => 'hidden']]]));
        self::assertFalse($this->matchesSaved(['_preset_id' => '5', 'audio' => ['names' => ['mode' => 'language_name']]]));
        self::assertFalse($this->matchesSaved(['audio' => ['names' => ['mode' => 'clear']]]), 'A preset that was never saved matches none.');
    }

    /** @param array<string, mixed> $form */
    private function matchesSaved(array $form): mixed
    {
        $data = $this->body($this->controller()->recipe($this->post($form)))['data'];
        self::assertIsArray($data);

        return $data['matches_saved'];
    }

    public function testRecipeRefusesAFormTheParserRefuses(): void
    {
        $this->assertError($this->controller()->recipe($this->post(['audio' => ['names' => ['mode' => 'template', 'template' => '{nope}']]])), 400);
    }

    // create

    public function testCreateRejectsBlankName(): void
    {
        $this->repo->expects(self::never())->method('createPreset');

        $this->assertError($this->controller()->create($this->post(['preset_name' => '   '])), 400);
    }

    public function testCreatePersistsAndReturnsTheNewId(): void
    {
        $this->repo->expects(self::once())->method('createPreset')
            ->with('New Preset', TaskKeys::of(EditTracks::class), '', self::anything())
            ->willReturn(Result::successWithInt(42));

        $response = $this->controller()->create($this->post(['preset_name' => 'New Preset']));

        self::assertSame(201, $response->getStatusCode());
        $data = $this->body($response)['data'];
        self::assertIsArray($data);
        self::assertSame(42, $data['preset_id']);
    }

    public function testCreateStoresThePostedFormAsACanonicalRecipe(): void
    {
        $stored = null;
        $this->repo->expects(self::once())->method('createPreset')
            ->willReturnCallback(static function (string $name, string $taskKey, string $description, array $options) use (&$stored): Result {
                $stored = $options;

                return Result::successWithInt(42);
            });

        $response = $this->controller()->create($this->post([
            'preset_name' => 'Tagalog first',
            'audio' => [
                'keep' => ['mode' => 'only', 'languages' => ['tl', 'en'], 'remove_commentary' => '1', 'if_none_match' => 'skip_file'],
                'default' => ['mode' => 'position', 'position' => 1, 'language' => ''],
                'names' => ['mode' => 'leave', 'template' => '{language_name}'],
            ],
            'custom_rules' => '[]',
        ]));

        self::assertSame(201, $response->getStatusCode());
        self::assertIsArray($stored);
        $recipe = $stored['track_recipe'] ?? null;
        self::assertIsArray($recipe);
        self::assertSame(2, $recipe['version']);
        $audio = $recipe['audio'] ?? null;
        self::assertIsArray($audio);
        self::assertSame([
            'mode' => 'only',
            'languages' => ['tl', 'en'],
            'remove_commentary' => true,
            'remove_no_language' => false,
            'one_per_language' => false,
            'if_none_match' => 'skip_file',
        ], $audio['keep']);
        self::assertSame(['mode' => 'position', 'position' => 1], $audio['default']);
        self::assertSame(['mode' => 'leave'], $audio['names']);
    }

    public function testCreateRefusesAFormTheParserRefuses(): void
    {
        $this->repo->expects(self::never())->method('createPreset');

        $response = $this->controller()->create($this->post([
            'preset_name' => 'Unfinished',
            'audio' => ['default' => ['mode' => 'language', 'language' => '']],
        ]));

        $this->assertError($response, 400);
        self::assertSame('Default Track under Audio needs a language. Choose one, or choose another mode.', $this->body($response)['error']);
    }

    public function testCreateSurfacesRepositoryFailureAsFiveHundred(): void
    {
        $this->repo->method('createPreset')->willReturn(Result::databaseFailure('disk full'));

        $this->assertError($this->controller()->create($this->post(['preset_name' => 'New Preset'])), 500);
    }

    // update

    public function testUpdateRejectsMissingId(): void
    {
        $this->assertError($this->controller()->update($this->post(['preset_name' => 'X'])), 400);
    }

    public function testUpdateReturnsNotFoundForAForeignTaskType(): void
    {
        // The id exists but belongs to another task type, so it must not be editable here.
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset(taskKey: 'convert')));
        $this->repo->expects(self::never())->method('updatePreset');

        $this->assertError($this->controller()->update($this->post(['preset_name' => 'X'], routeId: 5)), 404);
    }

    public function testUpdateRejectsBlankNameAfterTheGuardsPass(): void
    {
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset()));
        $this->repo->expects(self::never())->method('updatePreset');

        $this->assertError($this->controller()->update($this->post(['preset_name' => '  '], routeId: 5)), 400);
    }

    public function testUpdatePersistsAndEchoesTheId(): void
    {
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset()));
        $this->repo->expects(self::once())->method('updatePreset')->willReturn(Result::success());

        $response = $this->controller()->update($this->post(['preset_name' => 'Renamed'], routeId: 5));

        self::assertSame(200, $response->getStatusCode());
        $data = $this->body($response)['data'];
        self::assertIsArray($data);
        self::assertSame(5, $data['preset_id']);
    }

    /**
     * A schedule and a trigger take their options from their presets, so a preset saves the
     * conversion to MKV.
     *
     * @param array<string, string> $posted
     */
    #[\PHPUnit\Framework\Attributes\TestWith([['convert_to_mkv' => '1'], true])]
    #[\PHPUnit\Framework\Attributes\TestWith([['convert_to_mkv' => '0'], false])]
    #[\PHPUnit\Framework\Attributes\TestWith([[], true], 'a form without the field keeps what is saved')]
    public function testAPresetSavesTheConversionToMkv(array $posted, bool $converts): void
    {
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset(options: ['convert_to_mkv' => true, 'track_recipe' => ['version' => 2]])));
        $saved = [];
        $this->repo->expects(self::once())->method('updatePreset')
            ->willReturnCallback(static function (int $id, array $payload) use (&$saved): Result {
                $saved = $payload['options'] ?? null;

                return Result::success();
            });

        self::assertSame(200, $this->controller()->update($this->post(['preset_name' => 'Kept'] + $posted, routeId: 5))->getStatusCode());

        self::assertIsArray($saved);
        self::assertSame($converts, $saved['convert_to_mkv'] ?? false);
    }

    /**
     * The conversion to MKV is for the whole preset, so it stands below the settings of every track
     * type rather than inside one, and a track type that is drawn again never draws it.
     */
    public function testTheConversionToMkvStandsOutsideEveryTrackType(): void
    {
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset(options: ['convert_to_mkv' => true, 'track_recipe' => ['version' => 2]])));
        $this->repo->method('listAll')->willReturn(Result::successWithArray([]));
        $controller = $this->renderingController();

        $html = $controller->builder(new Request('GET', '/', ['preset_id' => '5']))->getBody();

        self::assertSame(1, substr_count($html, 'id="tpb-convert-to-mkv"'));
        self::assertMatchesRegularExpression('/<input[^>]*id="tpb-convert-to-mkv"[^>]*checked/', $html);
        self::assertDoesNotMatchRegularExpression('/id="tpb-convert-to-mkv"(?:(?!<\/form>).)*<\/section>/s', $html, 'no section closes after it');
        self::assertStringNotContainsString('tpb-convert-to-mkv', $controller->form($this->post(['_section' => 'video']))->getBody());
    }

    public function testUpdateKeepsTheOptionsTheBuilderDoesNotShow(): void
    {
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset(options: [
            'skip_processed' => true,
            'track_recipe' => ['version' => 2],
        ])));
        $saved = null;
        $this->repo->expects(self::once())->method('updatePreset')
            ->willReturnCallback(static function (int $id, array $payload) use (&$saved): Result {
                $saved = $payload;

                return Result::success();
            });

        $this->controller()->update($this->post([
            'preset_name' => 'Renamed',
            'video' => ['default' => ['mode' => 'position', 'position' => 1]],
        ], routeId: 5));

        self::assertIsArray($saved);
        self::assertSame('Renamed', $saved['preset_name']);
        $options = $saved['options'] ?? null;
        self::assertIsArray($options);
        self::assertTrue($options['skip_processed']);
        $recipe = $options['track_recipe'] ?? null;
        self::assertIsArray($recipe);
        $video = $recipe['video'] ?? null;
        self::assertIsArray($video);
        self::assertSame(['mode' => 'position', 'position' => 1], $video['default']);
    }

    // description

    /** The builder's Description field is stored with the preset, cleaned as a name is, and answered back. */
    public function testCreateStoresThePostedDescription(): void
    {
        $this->repo->expects(self::once())->method('createPreset')
            ->with('New Preset', TaskKeys::of(EditTracks::class), 'Forced subtitles come first.', self::anything())
            ->willReturn(Result::successWithInt(42));

        $response = $this->controller()->create($this->post(['preset_name' => 'New Preset', 'preset_description' => "  Forced subtitles\u{200B} come first.\n "]));

        self::assertSame(201, $response->getStatusCode());
        $data = $this->body($response)['data'];
        self::assertIsArray($data);
        self::assertSame('Forced subtitles come first.', $data['description']);
    }

    /** A save writes the posted description over the stored one, and an empty field clears it. */
    public function testUpdateStoresThePostedDescription(): void
    {
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset(description: 'The old words.')));
        $saved = [];
        $this->repo->expects(self::exactly(2))->method('updatePreset')
            ->willReturnCallback(static function (int $id, array $payload) use (&$saved): Result {
                $saved[] = $payload['description'] ?? null;

                return Result::success();
            });

        $first = $this->controller()->update($this->post(['preset_name' => 'Mine', 'preset_description' => 'The new words.'], routeId: 5));
        $this->controller()->update($this->post(['preset_name' => 'Mine', 'preset_description' => ''], routeId: 5));

        self::assertSame(['The new words.', ''], $saved);
        $data = $this->body($first)['data'];
        self::assertIsArray($data);
        self::assertSame('The new words.', $data['description']);
    }

    /** A save that posts no Description field, and a rename, keep the stored description. */
    public function testASaveWithNoDescriptionFieldAndARenameKeepTheStoredOne(): void
    {
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset(description: 'Kept words.')));
        $saved = [];
        $this->repo->expects(self::exactly(2))->method('updatePreset')
            ->willReturnCallback(static function (int $id, array $payload) use (&$saved): Result {
                $saved[] = $payload['description'] ?? null;

                return Result::success();
            });

        $this->controller()->update($this->post(['preset_name' => 'Mine'], routeId: 5));
        $this->controller()->rename($this->post(['preset_name' => 'Yours'], routeId: 5));

        self::assertSame(['Kept words.', 'Kept words.'], $saved);
    }

    /** A description past the limit every preset menu has room for is refused, and nothing is saved. */
    public function testASaveRefusesADescriptionPastTheLimit(): void
    {
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset()));
        $this->repo->expects(self::never())->method('createPreset');
        $this->repo->expects(self::never())->method('updatePreset');
        $long = str_repeat('é', PresetLimits::DESCRIPTION_LENGTH + 1);

        $created = $this->controller()->create($this->post(['preset_name' => 'Mine', 'preset_description' => $long]));
        $updated = $this->controller()->update($this->post(['preset_name' => 'Mine', 'preset_description' => $long], routeId: 5));

        foreach ([$created, $updated] as $response) {
            self::assertSame(400, $response->getStatusCode());
            self::assertSame('A preset description takes at most ' . PresetLimits::DESCRIPTION_LENGTH . ' characters.', $this->body($response)['error']);
        }
    }

    /** The builder shows the stored description in its Description field, with the limit. */
    public function testBuilderShowsTheStoredDescription(): void
    {
        $this->repo->method('listAll')->willReturn(Result::successWithArray([]));
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset(description: 'Signs & Songs first')));

        $html = $this->renderingController()->builder(new Request('GET', '/b', ['preset_id' => '5']))->getBody();

        self::assertMatchesRegularExpression('/<label[^>]*for="track-preset-description"[^>]*>Description<\/label>/', $html);
        self::assertMatchesRegularExpression('/<input id="track-preset-description"[^>]*maxlength="' . PresetLimits::DESCRIPTION_LENGTH . '"[^>]*value="Signs &amp; Songs first"/s', $html);
    }

    /**
     * A shared file opens with its description, an unsaved version of a saved preset opens with the
     * stored one, and a reload brings back the description as it stood.
     */
    public function testImportAndReopenCarryTheDescription(): void
    {
        $this->repo->method('listAll')->willReturn(Result::successWithArray([]));
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset(description: 'The stored words')));
        $recipe = ['version' => 2, 'text' => ['sdh' => ['mode' => 'from_title']]];

        $shared = $this->renderingController()->import($this->post(['name' => 'Shared', 'description' => 'The shared words', 'recipe' => $recipe, 'standalone' => true]))->getBody();
        $applied = $this->renderingController()->import($this->post(['preset_id' => '5', 'recipe' => $recipe]))->getBody();
        $reopened = $this->renderingController()->reopen($this->post(['_name' => 'Half done', '_description' => 'Half written', '_preset_id' => '0']))->getBody();

        self::assertStringContainsString('value="The shared words"', $shared);
        self::assertStringContainsString('value="The stored words"', $applied);
        self::assertStringContainsString('value="Half written"', $reopened);
    }

    /**
     * Customize opens every shipped template with its own description, because the Templates view
     * posts the template's name, description, and recipe to the import, which holds it to the limit.
     */
    public function testCustomizeOpensEveryShippedTemplateWithItsDescription(): void
    {
        $this->repo->method('listAll')->willReturn(Result::successWithArray([]));
        $files = glob(__DIR__ . '/../../../../web/assets/templates/tracks/*.json') ?: [];
        self::assertNotSame([], $files);

        $refused = [];
        foreach ($files as $file) {
            $template = Cast::toStringKeyedArray(json_decode((string) file_get_contents($file), true));
            $description = Cast::toString($template['description'] ?? '');
            $response = $this->renderingController()->import($this->post([
                'name' => Cast::toString($template['name'] ?? ''),
                'description' => $description,
                'recipe' => $template['recipe'] ?? $template['config'] ?? null,
                'standalone' => true,
            ]));
            if ($response->getStatusCode() !== 200 || !str_contains($response->getBody(), htmlspecialchars($description, ENT_QUOTES))) {
                $refused[] = basename($file) . ' (' . $response->getStatusCode() . ')';
            }
        }

        self::assertSame([], $refused, 'Customize refused these templates.');
    }

    /** A shared file whose description is past the limit is refused with the reason. */
    public function testImportRefusesADescriptionPastTheLimit(): void
    {
        $response = $this->controller()->import($this->post([
            'name' => 'Shared',
            'description' => str_repeat('a', PresetLimits::DESCRIPTION_LENGTH + 1),
            'recipe' => ['version' => 2],
        ]));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('A preset description takes at most ' . PresetLimits::DESCRIPTION_LENGTH . ' characters.', $this->body($response)['error']);
    }

    // rename

    public function testRenameChangesTheNameAndLeavesTheStoredOptions(): void
    {
        $options = ['track_recipe' => ['version' => 2, 'audio' => ['default' => ['mode' => 'position', 'position' => 1]]]];
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset(options: $options)));
        $this->repo->expects(self::once())->method('updatePreset')
            ->with(5, ['preset_name' => 'New name', 'task_key' => TaskKeys::of(EditTracks::class), 'description' => '', 'options' => $options])
            ->willReturn(Result::success());

        $response = $this->controller()->rename($this->post(['preset_name' => ' New name '], routeId: 5));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testRenameRefusesABlankName(): void
    {
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset()));
        $this->repo->expects(self::never())->method('updatePreset');

        $this->assertError($this->controller()->rename($this->post(['preset_name' => ''], routeId: 5)), 400);
    }

    public function testRenameReturnsNotFoundForAForeignTaskType(): void
    {
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset(taskKey: 'convert')));
        $this->repo->expects(self::never())->method('updatePreset');

        $this->assertError($this->controller()->rename($this->post(['preset_name' => 'X'], routeId: 5)), 404);
    }

    // delete

    public function testDeleteReturnsNotFoundForAForeignTaskType(): void
    {
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset(taskKey: 'convert')));
        $this->repo->expects(self::never())->method('deletePreset');

        $this->assertError($this->controller()->delete($this->post([], routeId: 5)), 404);
    }

    public function testDeleteRemovesAnEditTracksPreset(): void
    {
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset()));
        $this->repo->expects(self::once())->method('deletePreset')->with(5)->willReturn(Result::success());

        $response = $this->controller()->delete($this->post([], routeId: 5));

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($this->body($response)['ok']);
    }

    public function testDeleteSurfacesANoOpDeletionAsAFourHundred(): void
    {
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset()));
        $this->repo->method('deletePreset')->willReturn(Result::databaseFailure('gone'));

        $this->assertError($this->controller()->delete($this->post([], routeId: 5)), 400);
    }

    // duplicate

    public function testDuplicateReturnsNotFoundForAForeignTaskType(): void
    {
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset(taskKey: 'convert')));
        $this->repo->expects(self::never())->method('createPreset');

        $this->assertError($this->controller()->duplicate($this->post([], routeId: 5)), 404);
    }

    public function testDuplicateGivesEveryCustomRuleOfTheCopyANewId(): void
    {
        $ruleId = '11111111-1111-4111-8111-111111111111';
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset(name: 'Original', options: [
            'track_recipe' => ['version' => 2, 'custom_rules' => [[
                'id' => $ruleId,
                'enabled' => true,
                'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => []],
                'edits' => ['disposition' => 'remove'],
            ]]],
        ])));
        $this->repo->method('copyName')->willReturn(Result::successWithString('Original (Copy)'));
        $stored = null;
        $this->repo->expects(self::once())->method('createPreset')
            ->willReturnCallback(static function (string $name, string $taskKey, string $description, array $options) use (&$stored): Result {
                $stored = $options;

                return Result::successWithInt(99);
            });

        self::assertSame(201, $this->controller()->duplicate($this->post([], routeId: 5))->getStatusCode());

        self::assertIsArray($stored);
        $recipe = $stored['track_recipe'] ?? null;
        self::assertIsArray($recipe);
        $rules = $recipe['custom_rules'] ?? null;
        self::assertIsArray($rules);
        self::assertCount(1, $rules);
        $rule = $rules[0] ?? null;
        self::assertIsArray($rule);
        self::assertNotSame($ruleId, $rule['id']);
        $edits = $rule['edits'] ?? null;
        self::assertIsArray($edits);
        self::assertSame('remove', $edits['disposition']);
    }

    public function testDuplicateCreatesACopyOfTheSourcePreset(): void
    {
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->preset(name: 'Original')));
        $this->repo->expects(self::once())->method('copyName')->with('Original')->willReturn(Result::successWithString('Original (Copy 2)'));
        $this->repo->expects(self::once())->method('createPreset')
            ->with('Original (Copy 2)', TaskKeys::of(EditTracks::class), '', self::anything())
            ->willReturn(Result::successWithInt(99));

        $response = $this->controller()->duplicate($this->post([], routeId: 5));

        self::assertSame(201, $response->getStatusCode());
        $data = $this->body($response)['data'];
        self::assertIsArray($data);
        self::assertSame(99, $data['preset_id']);
    }

    /** The value at a path of keys, asserting that every step is an array holding the key. */
    private static function dig(mixed $value, string|int ...$keys): mixed
    {
        foreach ($keys as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }
}
