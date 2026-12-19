<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\TrackEditor;

use App\Config\Config;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Models\MediaFile;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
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
use App\Tasks\TrackEdit\Recipe\TrackRecipeCodec;
use App\Tasks\TrackEdit\Recipe\V2\TrackCustomRuleParser;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackPresetChain;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Tasks\User\Convert\EditTracks;
use App\Web\Services\FileIconService;
use App\Web\Services\TrackEditor\TrackEditorPresenter;
use App\Web\Services\TrackEditor\TrackEditPreviewService;
use App\Web\ValueCatalogs\LanguageCatalog;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\UnreadableMediaFiles;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class TrackEditPreviewServiceTest extends TestCase
{
    use UnreadableMediaFiles;
    use CreatesTemporaryDirectories;
    /** @var Stub&MediaFileRepository */
    private MediaFileRepository $mediaFileRepository;
    /** @var Stub&MediaInfoRepository */
    private MediaInfoRepository $mediainfoRepository;
    /** @var Stub&TaskPresetRepository */
    private TaskPresetRepository $taskPresetRepository;
    /** @var Stub&LanguageUtils */
    private LanguageUtils $languageUtils;
    /** @var Stub&ResultHandler */
    private ResultHandler $resultHandler;
    private TrackEditPreviewService $service;

    protected function setUp(): void
    {
        $this->mediaFileRepository = self::createStub(MediaFileRepository::class);
        $this->mediainfoRepository = self::createStub(MediaInfoRepository::class);
        $this->taskPresetRepository = self::createStub(TaskPresetRepository::class);
        $this->languageUtils = self::createStub(LanguageUtils::class);
        $this->resultHandler = self::createStub(ResultHandler::class);

        // TrackSnapshotService, the compiler and TrackEditorPresenter are final, so the
        // test builds real ones.
        $normalizer = new TrackLanguageNormalizer(new LanguageUtils());
        $snapshotService = new TrackSnapshotService($normalizer);
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn(true);
        $presenter = new TrackEditorPresenter(
            $this->mediaFileRepository,
            $this->mediainfoRepository,
            $this->taskPresetRepository,
            $snapshotService,
            $this->languageUtils,
            $this->resultHandler,
            self::createStub(UiPresetRepository::class),
            $config,
            new FileIconService(),
            new LanguageCatalog(new LanguageUtils()),
            \Tests\Support\TrackIssueTestFactory::checks(),
            new TaskRegistry(),
        );
        $this->service = new TrackEditPreviewService(
            $this->mediaFileRepository,
            $this->mediainfoRepository,
            $this->taskPresetRepository,
            $snapshotService,
            new TrackRecipeV2Parser($normalizer, new TrackCustomRuleParser()),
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
            $this->languageUtils,
            $this->resultHandler,
            new TaskRegistry(),
        );
    }

    public function testFailsWhenNoPresetIsApplied(): void
    {
        $result = $this->service->compile([], TrackPresetChain::fromRequest([]));

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('Choose at least one preset.', $result->getMessage());
    }

    /** A file the database did not answer about stops the preview rather than reading as no longer in the library. */
    public function testAFileReadThatFailsStopsThePreview(): void
    {
        $unreadable = $this->unreadableMediaFiles($this->createTemporaryDirectory('unreadable'));
        $this->mediaFileRepository->method('findFileById')->willReturnCallback(static fn(int $id): mixed => $unreadable->findFileById($id));

        $result = $this->service->compile([1], TrackPresetChain::fromRequest([['recipe' => TrackRecipeCodec::emptyRecipe()]]));

        self::assertTrue($result->isDatabaseFailure(), $result->getMessage());
    }

    public function testDraftRecipeWithNoFilesProducesEmptyPlanShape(): void
    {
        // No preset ids, a valid draft recipe, and no files: the recipe resolves
        // but the file loop produces no entries.
        $result = $this->service->compile([], TrackPresetChain::fromRequest([['recipe' => TrackRecipeCodec::emptyRecipe()]]));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $value = $result->getValue();
        self::assertSame(2, $value['plan']['version']);
        self::assertSame([], $value['plan']['entries']);
        self::assertSame([], $value['issues']);
        self::assertSame([], $value['skipped']);
    }

    public function testInvalidDraftRecipePropagatesParserFailure(): void
    {
        $result = $this->service->compile([], TrackPresetChain::fromRequest([['recipe' => ['version' => 99]]]));
        self::assertTrue($result->isFailure());
        self::assertSame(NameMark::fromStars('This preset was made for another version of Tabularr. Import it again, or make it again in the *Tracks Preset Builder*.'), $result->getMessage());
    }

    public function testAVersionOneDraftIsRefused(): void
    {
        $result = $this->service->compile([], TrackPresetChain::fromRequest([['recipe' => ['version' => 1, 'change_steps' => []]]]));
        self::assertTrue($result->isFailure());
    }

    public function testAFileThePresetSkipsIsLeftOutOfThePlanWithItsReasonAsAWarning(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(
            FileLookup::found(new MediaFile(5, 10, 1, 'D:/media/a.mkv', 'a.mkv', 'mkv', 1, null, 1, null, null, '2026-01-01 00:00:00', 'en')),
        );
        $this->mediainfoRepository->method('findRecordByMediaFileId')->willReturn(Result::successWithObject(
            new MediaInfoRecord(audioTracks: [new MediaInfoAudio(streamOrder: 0, streamKindOrder: 0, uniqueId: 'a', format: 'AAC', language: 'en')]),
        ));
        $reason = NameMark::fromStars('No audio track matches *Tracks to Keep*, so the file is skipped.');

        $result = $this->service->compile([5], TrackPresetChain::fromRequest([['recipe' => [
            'version' => 2,
            'audio' => ['keep' => ['mode' => 'only', 'languages' => ['ja'], 'if_none_match' => 'skip_file']],
        ]]]));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $value = $result->getValue();
        self::assertSame([], $value['plan']['entries']);
        self::assertSame([['media_file_id' => 5, 'reason' => $reason]], $value['skipped']);
        self::assertSame(['preset_file_skipped', 'preset_all_skipped'], array_column($value['issues'], 'code'));
        self::assertSame($reason, $value['issues'][0]['message']);
    }

    public function testPresetWithoutTrackRecipeIsRejected(): void
    {
        $preset = $this->preset(1, []); // options carry no track_recipe
        $this->taskPresetRepository->method('getByIdsOrdered')
            ->willReturn(Result::successWithArray([$preset]));

        $result = $this->service->compile([], TrackPresetChain::fromRequest([['id' => 1]]));

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('no valid track recipe', $result->getMessage());
    }

    public function testPresetRepositoryFailureShortCircuits(): void
    {
        $this->taskPresetRepository->method('getByIdsOrdered')
            ->willReturn(Result::invalidArgumentFailure('boom'));

        $result = $this->service->compile([], TrackPresetChain::fromRequest([['id' => 1]]));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('boom', $result->getMessage());
    }

    public function testMissingFileIsSkippedWithReason(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(null));

        // Valid recipe via draft, one file id that resolves to nothing.
        $result = $this->service->compile([42], TrackPresetChain::fromRequest([['recipe' => TrackRecipeCodec::emptyRecipe()]]));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $value = $result->getValue();
        self::assertSame([['media_file_id' => 42, 'reason' => 'The file is no longer in the library.']], $value['skipped']);
        self::assertSame([], $value['plan']['entries']);
    }

    /** A failed MediaInfo lookup leaves the file out of the preview. */
    public function testUnavailableMediaInfoSkipsTheFile(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->availableFile()));
        $this->mediainfoRepository->method('findRecordByMediaFileId')
            ->willReturn(Result::databaseFailure('MediaInfo lookup failed.'));

        $result = $this->service->compile([5], TrackPresetChain::fromRequest([['recipe' => TrackRecipeCodec::emptyRecipe()]]));

        self::assertTrue($result->isSuccess());
        self::assertSame([['media_file_id' => 5, 'reason' => NameMark::fromStars('The tracks of this file have not been read. Scan it, then open *Edit Tracks* again.')]], $result->getValue()['skipped']);
    }

    /** An empty MediaInfo record reports the snapshot failure as the skip reason. */
    public function testARecordWithoutStreamsReportsTheSnapshotFailure(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->availableFile()));
        $this->mediainfoRepository->method('findRecordByMediaFileId')
            ->willReturn(Result::successWithObject(new MediaInfoRecord()));

        $result = $this->service->compile([5], TrackPresetChain::fromRequest([['recipe' => TrackRecipeCodec::emptyRecipe()]]));

        self::assertTrue($result->isSuccess());
        self::assertSame([['media_file_id' => 5, 'reason' => 'MediaInfo contains no streams.']], $result->getValue()['skipped']);
    }

    /** An invalid selected recipe returns the parser failure. */
    public function testAnInvalidRecipeInASelectedPresetPropagatesTheParserFailure(): void
    {
        $this->taskPresetRepository->method('getByIdsOrdered')->willReturn(Result::successWithArray([
            $this->preset(3, ['track_recipe' => ['version' => 99]]),
        ]));

        $result = $this->service->compile([], TrackPresetChain::fromRequest([['id' => 3]]));

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame(NameMark::fromStars('This preset was made for another version of Tabularr. Import it again, or make it again in the *Tracks Preset Builder*.'), $result->getMessage());
    }

    private function availableFile(): MediaFile
    {
        return new MediaFile(5, 10, 1, 'D:/media/a.mkv', 'a.mkv', 'mkv', 1, null, 1, null, null, '2026-01-01 00:00:00', 'en');
    }

    /**
     * @param array<string, mixed> $options
     */
    private function preset(int $id, array $options): TaskPreset
    {
        return new TaskPreset($id, 'p', TaskKeys::of(EditTracks::class), null, $options, '', '', null, null);
    }
}
