<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Compiler;

use App\Config\Config;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Models\MediaFile;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\FileSearch;
use App\Library\Services\LiveFileRegistrar;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaTable\Presets\UiPresetRepository;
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
use App\Tasks\TrackEdit\TrackEditLaunchPlanner;
use App\Tasks\TrackEdit\TrackEditRepeatGuard;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackPresetChain;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Tasks\User\Convert\EditTracks;
use App\Web\Services\FileIconService;
use App\Web\Services\TrackEditor\TrackEditorPresenter;
use App\Web\Services\TrackEditor\TrackEditPreviewService;
use App\Web\Services\TrackEditor\TrackPresetResultPresenter;
use App\Web\Services\TrackEditor\TrackPresetResultService;
use App\Web\ValueCatalogs\LanguageCatalog;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileLookup;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\StoredDetailedReads;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Tasks\TrackEditConversionFactory;
use Tests\Support\Tasks\TrackEditLeftStatesFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The launch, Edit tracks' preview and the builder's result panel compile one preset on one
 * file to the same tracks, so what a person sees before a run is what the run writes.
 *
 * The file holds an English stereo and an English 5.1 track, where ordering and removal
 * disagree first, beside Japanese, a commentary track named only in its title, and three
 * English subtitles of which one is forced and one is SDH.
 *
 * @phpstan-type PlanEntry array{media_file_id: int, tracks: list<array{source_stream_order: int, title_edit: array{value: string|null}}>}
 */
final class TrackRecipeV2CompilerAgreementTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int FILE_ID = 5;

    /** The mockup's Tagalog dub first preset, with English in place of Tagalog. */
    private const array DUB_FIRST = [
        'version' => 2,
        'audio' => [
            'keep' => ['mode' => 'only', 'languages' => ['en', 'ja'], 'remove_commentary' => true, 'if_none_match' => 'keep_all'],
            'order' => ['mode' => 'sort', 'rules' => [['by' => 'language', 'values' => ['en', 'ja']], ['by' => 'channels', 'direction' => 'descending']]],
            'default' => ['mode' => 'position', 'position' => 1],
            'names' => ['mode' => 'template', 'template' => '{language_name} {channels}'],
        ],
        'text' => [
            'keep' => ['mode' => 'only', 'languages' => ['en'], 'keep_forced' => true, 'remove_sdh' => true, 'if_none_match' => 'remove'],
            'order' => ['mode' => 'sort', 'rules' => [['by' => 'forced', 'direction' => 'first']]],
            'default' => ['mode' => 'position', 'position' => 1],
        ],
    ];

    private string $path;

    protected function setUp(): void
    {
        $this->path = $this->createTemporaryDirectory('track-agreement') . '/Show S01E01.mkv';
        touch($this->path);
    }

    public function testTheLaunchThePreviewAndTheResultPanelAgree(): void
    {
        $plan = $this->launchPlan(self::DUB_FIRST);
        $preview = $this->previewPlan(self::DUB_FIRST);
        $result = $this->resultPanel(self::DUB_FIRST);

        self::assertSame($plan['entries'], $preview['entries'], 'Edit tracks previews the plan the launch stores.');
        $entry = $plan['entries'][0];
        self::assertSame([0, 2, 1, 3, 7, 5], array_column($entry['tracks'], 'source_stream_order'));
        self::assertSame(['English 5.1', 'English 2.0', 'Japanese 2.0'], array_map(
            static fn(array $track): mixed => $track['title_edit']['value'],
            array_slice($entry['tracks'], 1, 3),
        ));

        $after = [];
        foreach ($result['groups'] as $group) {
            foreach ($group['after'] as $row) {
                if (!$row['removed']) {
                    $after[] = $row['name'];
                }
            }
        }
        self::assertSame(['HEVC 1080p', 'English 5.1', 'English 2.0', 'Japanese 2.0', 'Signs', 'English'], $after, 'The result panel lists the kept tracks in the order the plan writes them.');
    }

    public function testASkippedFileIsLeftOutOfEveryPlanAndTheResultPanelSaysSo(): void
    {
        $skip = ['version' => 2, 'audio' => ['keep' => ['mode' => 'only', 'languages' => ['de'], 'if_none_match' => 'skip_file']]];

        $launch = $this->planner()->compile([$this->preset($skip)], [self::FILE_ID]);
        $preview = $this->previewService()->compile([self::FILE_ID], TrackPresetChain::fromRequest([['recipe' => $skip]]));
        $result = $this->resultPanel($skip);

        self::assertTrue($launch->isFailure(), 'A launch that every file skips is refused.');
        self::assertStringContainsString(NameMark::fromStars('No audio track matches *Tracks to Keep*, so the file is skipped.'), $launch->getMessage());
        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        self::assertSame([], $preview->getValue()['plan']['entries']);
        self::assertTrue($result['skipped']);
    }

    /**
     * @param array<string, mixed> $recipe
     * @return array{version: int, entries: list<PlanEntry>}
     */
    private function launchPlan(array $recipe): array
    {
        $compiled = $this->planner()->compile([$this->preset($recipe)], [self::FILE_ID]);
        self::assertTrue($compiled->isSuccess(), $compiled->getMessage());
        $plan = $compiled->getValue()->plan;
        // Only a plan that runs lists the file's tracks, for the worker to compare.
        foreach ($plan['entries'] as $index => $entry) {
            self::assertCount(8, Cast::toList($entry['source'] ?? []));
            unset($plan['entries'][$index]['source']);
        }
        /** @var array{version: int, entries: list<PlanEntry>} $plan */
        return $plan;
    }

    /**
     * @param array<string, mixed> $recipe
     * @return array{version: int, entries: list<array<string, mixed>>}
     */
    private function previewPlan(array $recipe): array
    {
        $compiled = $this->previewService()->compile([self::FILE_ID], TrackPresetChain::fromRequest([['recipe' => $recipe]]));
        self::assertTrue($compiled->isSuccess(), $compiled->getMessage());

        return $compiled->getValue()['plan'];
    }

    /**
     * @param array<string, mixed> $recipe
     * @return array{skipped: bool, groups: list<array{after: list<array{name: string, removed: bool}>}>}
     */
    private function resultPanel(array $recipe): array
    {
        $normalizer = new TrackLanguageNormalizer(new LanguageUtils());
        $service = new TrackPresetResultService(
            $this->mediaFiles(),
            $this->mediainfo(),
            new TrackSnapshotService($normalizer),
            $this->parser(),
            $this->compiler(),
            new TrackPresetResultPresenter($normalizer, new TrackRoleDetector(), new TrackTitleTransformer(), \Tests\Support\TrackIssueTestFactory::evaluator()),
            new LanguageUtils(),
            self::createStub(ResultHandler::class),
        );
        $result = $service->result($recipe, self::FILE_ID);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    private function planner(): TrackEditLaunchPlanner
    {
        $logger = new SpyLogger();
        $resultHandler = new ResultHandler($logger);

        return new TrackEditLaunchPlanner(
            $this->mediaFiles(),
            self::createStub(MediaFileScopeRepository::class),
            StoredDetailedReads::on($this->mediainfo()),
            self::upToDate(),
            self::createStub(LiveFileRegistrar::class),
            self::createStub(TitlePathResolver::class),
            self::createStub(FileSearch::class),
            new TrackSnapshotService(new TrackLanguageNormalizer(new LanguageUtils())),
            $this->parser(),
            $this->compiler(),
            new LanguageUtils(),
            new TrackEditRepeatGuard($this->compiler(), new LanguageUtils(), new TrackEditLeftStatesFactory()->repository, new TrackSnapshotService(new TrackLanguageNormalizer(new LanguageUtils())), $resultHandler),
            $logger,
            $resultHandler,
            TrackEditConversionFactory::create(),
        );
    }

    private function previewService(): TrackEditPreviewService
    {
        $resultHandler = self::createStub(ResultHandler::class);
        $snapshotService = new TrackSnapshotService(new TrackLanguageNormalizer(new LanguageUtils()));
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn(true);
        $presets = self::createStub(TaskPresetRepository::class);
        $presenter = new TrackEditorPresenter(
            $this->mediaFiles(),
            $this->mediainfo(),
            $presets,
            $snapshotService,
            new LanguageUtils(),
            $resultHandler,
            self::createStub(UiPresetRepository::class),
            $config,
            new FileIconService(),
            new LanguageCatalog(new LanguageUtils()),
            \Tests\Support\TrackIssueTestFactory::checks(),
            new TaskRegistry(),
        );

        return new TrackEditPreviewService(
            $this->mediaFiles(),
            $this->mediainfo(),
            $presets,
            $snapshotService,
            $this->parser(),
            $this->compiler(),
            $presenter,
            new LanguageUtils(),
            $resultHandler,
            new TaskRegistry(),
        );
    }

    private function parser(): TrackRecipeV2Parser
    {
        return new TrackRecipeV2Parser(new TrackLanguageNormalizer(new LanguageUtils()), new TrackCustomRuleParser());
    }

    private function compiler(): TrackRecipeV2Compiler
    {
        $normalizer = new TrackLanguageNormalizer(new LanguageUtils());

        return new TrackRecipeV2Compiler(
            $normalizer,
            new TrackRoleDetector(),
            new TrackConditionEvaluator($normalizer),
            new TrackKeepSelector(),
            new TrackSortRuleSorter(),
            new TrackSafetyValidator(),
            new TrackTitleTransformer(),
        );
    }

    private function mediaFiles(): MediaFileRepository
    {
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturn(
            FileLookup::found(new MediaFile(self::FILE_ID, 10, 1, $this->path, basename($this->path), 'mkv', 1, null, 1, null, null, '2026-01-01 00:00:00', 'en')),
        );

        return $mediaFiles;
    }

    private function mediainfo(): MediaInfoRepository
    {
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')->willReturn(Result::successWithObject(new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: 0, streamKindOrder: 0, uniqueId: 'v', format: 'HEVC', height: 1080, default: true)],
            audioTracks: [
                new MediaInfoAudio(streamOrder: 1, streamKindOrder: 0, uniqueId: 'a1', format: 'AAC', channels: 2, title: 'Stereo', language: 'en', default: true),
                new MediaInfoAudio(streamOrder: 2, streamKindOrder: 1, uniqueId: 'a2', format: 'E-AC-3', channels: 6, title: 'Surround', language: 'en'),
                new MediaInfoAudio(streamOrder: 3, streamKindOrder: 2, uniqueId: 'a3', format: 'AAC', channels: 2, title: 'Japanese', language: 'jpn'),
                new MediaInfoAudio(streamOrder: 4, streamKindOrder: 3, uniqueId: 'a4', format: 'AAC', channels: 2, title: 'Commentary with the director', language: 'en'),
            ],
            textTracks: [
                new MediaInfoText(streamOrder: 5, streamKindOrder: 0, uniqueId: 't1', format: 'UTF-8', title: 'English', language: 'en', default: true),
                new MediaInfoText(streamOrder: 6, streamKindOrder: 1, uniqueId: 't2', format: 'UTF-8', title: 'English SDH', language: 'en'),
                new MediaInfoText(streamOrder: 7, streamKindOrder: 2, uniqueId: 't3', format: 'ASS', title: 'Signs', language: 'en', forced: true),
            ],
        )));

        return $mediainfo;
    }

    /** @param array<string, mixed> $recipe */
    private function preset(array $recipe): TaskPreset
    {
        return new TaskPreset(9, 'Dub first', TaskKeys::of(EditTracks::class), null, ['track_recipe' => $recipe], '2026-01-01 00:00:00', '2026-01-01 00:00:00', null, null);
    }

    /** A refresh of the stored MediaInfo that finds every row up to date. */
    private static function upToDate(): MediaInfoService
    {
        $service = self::createStub(MediaInfoService::class);
        $service->method('bringStoredUpToDate')->willReturn(Result::successWithBool(false));

        return $service;
    }
}
