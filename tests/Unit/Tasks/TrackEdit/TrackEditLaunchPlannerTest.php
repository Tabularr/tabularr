<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Config\SettingsRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Models\MediaFile;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\FileSearch;
use App\Library\Services\LiveFileRegistrar;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Plans\TrackEditPlan;
use App\Tasks\TrackEdit\Compiler\TrackConditionEvaluator;
use App\Tasks\TrackEdit\Compiler\TrackKeepSelector;
use App\Tasks\TrackEdit\Compiler\TrackRecipeV2Compiler;
use App\Tasks\TrackEdit\Compiler\TrackSafetyValidator;
use App\Tasks\TrackEdit\Compiler\TrackSortRuleSorter;
use App\Tasks\TrackEdit\Compiler\TrackTitleTransformer;
use App\Tasks\TrackEdit\Recipe\V2\TrackCustomRuleParser;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\TrackEdit\TrackEditConversion;
use App\Tasks\TrackEdit\TrackEditLaunchCompilation;
use App\Tasks\TrackEdit\TrackEditLaunchPlanner;
use App\Tasks\TrackEdit\TrackEditLeftStateRepository;
use App\Tasks\TrackEdit\TrackEditPlanAtStart;
use App\Tasks\TrackEdit\TrackEditRepeatGuard;
use App\Tasks\TrackEdit\TrackEditStartPlanner;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Tasks\User\Convert\EditTracks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\UnreadableMediaFiles;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\StoredDetailedReads;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Tasks\TrackEditConversionFactory;
use Tests\Support\Tasks\TrackEditLeftStatesFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class TrackEditLaunchPlannerTest extends TestCase
{
    use UnreadableMediaFiles;
    use CreatesTemporaryDirectories;

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    public function testSkipsBadFilesAndUsesLanguageNamesFromInteractiveCompilerAuthority(): void
    {
        $logger = new SpyLogger();
        $resultHandler = new ResultHandler($logger);
        $livePath = $this->temporaryMediaPath('mkv');
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturnCallback(FileLookup::answering(static fn(int $id): ?MediaFile => $id === 2
            ? new MediaFile(2, 10, 1, $livePath, basename($livePath), 'mkv', 1, null, 1, null, null, '2026-01-01 00:00:00', 'en')
            : null));
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')->willReturn(Result::successWithObject(
            new MediaInfoRecord(audioTracks: [
                new MediaInfoAudio(streamOrder: 0, streamKindOrder: 0, uniqueId: 'audio', format: 'AAC', language: 'en'),
            ]),
        ));
        $planner = $this->planner($mediaFiles, $mediainfo, $logger, $resultHandler);

        $result = $planner->compile([$this->languageNamePreset()], [1, 2]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $payload = $result->getValue()->plan;
        $entries = $payload['entries'];
        self::assertIsArray($entries);
        self::assertCount(1, $entries);
        $entry = $entries[0] ?? null;
        self::assertIsArray($entry);
        $tracks = $entry['tracks'] ?? null;
        self::assertIsArray($tracks);
        $track = $tracks[0] ?? null;
        self::assertIsArray($track);
        $titleEdit = $track['title_edit'] ?? null;
        self::assertIsArray($titleEdit);
        self::assertSame('English', $titleEdit['value'] ?? null);
        self::assertNotEmpty(array_filter(
            $logger->messagesAt(LogLevel::Warning),
            static fn(string $message): bool => str_contains($message, 'Media file 1 is no longer live'),
        ));
    }

    /** A file the database did not answer about stops the launch rather than reading as no longer live. */
    public function testAFileReadThatFailsStopsTheLaunch(): void
    {
        $logger = new SpyLogger();
        $mediainfo = self::createStub(MediaInfoRepository::class);

        $result = $this->planner($this->unreadableMediaFiles($this->createTemporaryDirectory('unreadable')), $mediainfo, $logger, new ResultHandler($logger))
            ->compile([$this->languageNamePreset()], [1, 2]);

        self::assertTrue($result->isDatabaseFailure(), $result->getMessage());
    }

    public function testMissingSourceIsSkippedWithoutAbortingRemainingFiles(): void
    {
        $logger = new SpyLogger();
        $resultHandler = new ResultHandler($logger);
        $livePath = $this->temporaryMediaPath('mkv');
        $missingPath = $this->createTemporaryDirectory('missing-track-launch') . '/missing-track-launch.mkv';
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturnCallback(FileLookup::answering(
            static fn(int $id): ?MediaFile => match ($id) {
                1 => new MediaFile(1, 10, 1, $missingPath, basename($missingPath), 'mkv', 1, null, 1, null, null, '2026-01-01 00:00:00', 'en'),
                2 => new MediaFile(2, 10, 1, $livePath, basename($livePath), 'mkv', 1, null, 1, null, null, '2026-01-01 00:00:00', 'en'),
                default => null,
            },
        ));
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')->willReturn(Result::successWithObject(
            new MediaInfoRecord(audioTracks: [
                new MediaInfoAudio(streamOrder: 0, streamKindOrder: 0, uniqueId: 'audio', format: 'AAC', language: 'en'),
            ]),
        ));

        $result = $this->planner($mediaFiles, $mediainfo, $logger, $resultHandler)
            ->compile([$this->languageNamePreset()], [1, 2]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertCount(1, $result->getValue()->plan['entries']);
        self::assertNotEmpty(array_filter(
            $logger->messagesAt(LogLevel::Warning),
            static fn(string $message): bool => str_contains($message, 'File is not accessible'),
        ));
    }


    /**
     * A file a preset skips stays in the plan with the reason, so the run lists it as skipped, and
     * the launch returns it with the reason too.
     */
    public function testAFileThePresetSkipsIsInThePlanWithItsReason(): void
    {
        $logger = new SpyLogger();
        $resultHandler = new ResultHandler($logger);
        $japanesePath = $this->temporaryMediaPath('mkv');
        $englishPath = $this->temporaryMediaPath('mkv');
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturnCallback(FileLookup::answering(static fn(int $id): MediaFile => new MediaFile(
            $id,
            10,
            1,
            $id === 1 ? $japanesePath : $englishPath,
            'track.mkv',
            'mkv',
            1,
            null,
            1,
            null,
            null,
            '2026-01-01 00:00:00',
            'ja',
        )));
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')->willReturnCallback(static fn(int $id): Result => Result::successWithObject(
            new MediaInfoRecord(audioTracks: [
                new MediaInfoAudio(streamOrder: 0, streamKindOrder: 0, uniqueId: 'audio', format: 'AAC', language: $id === 1 ? 'ja' : 'en'),
            ]),
        ));

        $result = $this->planner($mediaFiles, $mediainfo, $logger, $resultHandler)->compile([$this->skipPreset()], [1, 2]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $compilation = $result->getValue();
        self::assertSame([1, 2], array_map(static fn(array $entry): mixed => $entry['media_file_id'] ?? null, $compilation->plan['entries']));
        self::assertArrayNotHasKey('preset_skip', $compilation->plan['entries'][0], 'the Japanese file is edited');
        self::assertSame(['code' => 'file_skipped', 'kind' => 'audio'], $compilation->plan['entries'][1]['preset_skip'] ?? null);
        self::assertSame([0], array_column(Cast::toList($compilation->plan['entries'][1]['tracks'] ?? []), 'source_stream_order'), 'the skipped file keeps every track');
        self::assertTrue(TrackEditPlan::fromArray($compilation->plan)->isSuccess(), 'the plan with the skip is one the run accepts');
        self::assertSame([[
            'media_file_id' => 2,
            'path' => $englishPath,
            'reason' => NameMark::fromStars('No audio track matches *Tracks to Keep*, so the file is skipped.'),
        ]], $compilation->skipped);
        self::assertNotEmpty(array_filter(
            $logger->messagesAt(LogLevel::Info),
            static fn(string $message): bool => str_contains($message, 'Skipped file ' . PathNormalizer::forDisplay($englishPath)),
        ));
    }

    /** The file is still edited by the other settings, so it stays in the plan. */
    /** The launch says how many tracks its plan leaves out, because nobody is asked when it runs unattended. */
    public function testALaunchSaysHowManyTracksItsPresetsRemove(): void
    {
        $logger = new SpyLogger();
        $path = $this->temporaryMediaPath('mkv');
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturnCallback(FileLookup::answering(static fn(int $id): MediaFile => new MediaFile($id, 10, 1, $path, basename($path), 'mkv', 1, null, 1, null, null, '2026-01-01 00:00:00', 'ja')));
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')->willReturn(Result::successWithObject(new MediaInfoRecord(audioTracks: [
            new MediaInfoAudio(streamOrder: 0, streamKindOrder: 0, uniqueId: 'a', format: 'AAC', language: 'ja'),
            new MediaInfoAudio(streamOrder: 1, streamKindOrder: 1, uniqueId: 'b', format: 'AAC', language: 'en'),
            new MediaInfoAudio(streamOrder: 2, streamKindOrder: 2, uniqueId: 'c', format: 'AAC', language: 'es'),
        ])));
        $preset = $this->skipPreset();
        $with = static fn(array $recipe): TaskPreset => new TaskPreset($preset->id, $preset->presetName, $preset->taskKey, null, ['track_recipe' => $recipe], '', '', null, null);
        $planner = $this->planner($mediaFiles, $mediainfo, $logger, new ResultHandler($logger));

        $removing = $planner->compile([$with(['version' => 2, 'audio' => ['keep' => ['mode' => 'only', 'languages' => ['original']]]])], [1, 2])->getValue();
        self::assertSame([4, 2], [$removing->removedTracks, $removing->filesLosingTracks]);
        self::assertSame('The presets remove 4 tracks of 2 files.', $removing->summary());
        $ordering = $planner->compile([$with(['version' => 2, 'audio' => ['default' => ['mode' => 'none']]])], [1, 2])->getValue();
        self::assertSame([0, 0, ''], [$ordering->removedTracks, $ordering->filesLosingTracks, $ordering->summary()]);
    }

    public function testAFileTracksToKeepLeavesIsInThePlanAndReturnedWithItsReason(): void
    {
        $logger = new SpyLogger();
        $path = $this->temporaryMediaPath('mkv');
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturn(
            FileLookup::found(new MediaFile(2, 10, 1, $path, basename($path), 'mkv', 1, null, 1, null, null, '2026-01-01 00:00:00', null)),
        );
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')->willReturn(Result::successWithObject(
            new MediaInfoRecord(audioTracks: [
                new MediaInfoAudio(streamOrder: 0, streamKindOrder: 0, uniqueId: 'a', format: 'AAC', language: 'ja'),
                new MediaInfoAudio(streamOrder: 1, streamKindOrder: 1, uniqueId: 'b', format: 'AAC', language: 'en'),
            ]),
        ));
        $preset = $this->skipPreset();
        $options = ['track_recipe' => ['version' => 2, 'audio' => ['keep' => ['mode' => 'only', 'languages' => ['original', 'en']]]]];
        $preset = new TaskPreset($preset->id, $preset->presetName, $preset->taskKey, $preset->description, $options, $preset->createdAt, $preset->updatedAt, null, null);

        $result = $this->planner($mediaFiles, $mediainfo, $logger, new ResultHandler($logger))->compile([$preset], [2]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([0, 1], array_column(Cast::toList($result->getValue()->plan['entries'][0]['tracks'] ?? []), 'source_stream_order'));
        self::assertSame([[
            'media_file_id' => 2,
            'path' => $path,
            'reason' => NameMark::fromStars('The title has no original language on record, so *Tracks to Keep* leaves every audio track as it is.'),
        ]], $result->getValue()->left);
    }

    /** A stored recipe that no longer parses may stop a schedule, so its refusal keeps its Events row. */
    public function testAStoredRecipeThatDoesNotParseIsRefusedAtWarning(): void
    {
        $logger = new SpyLogger();
        $broken = new TaskPreset(8, 'Broken', TaskKeys::of(EditTracks::class), null, ['track_recipe' => ['version' => 2, 'nonsense' => true]], '2026-01-01 00:00:00', '2026-01-01 00:00:00', null, null);

        $result = $this->planner(self::createStub(MediaFileRepository::class), self::createStub(MediaInfoRepository::class), $logger, new ResultHandler($logger))->compile([$broken], [2]);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame(LogLevel::Warning, $result->getLogLevel());
        self::assertFalse($result->isHandled(), 'The caller logs it, at notice where a person reads the answer.');
    }

    public function testALaunchWhosePresetSkipsEveryFileIsRefusedWithTheReason(): void
    {
        $logger = new SpyLogger();
        $resultHandler = new ResultHandler($logger);
        $path = $this->temporaryMediaPath('mkv');
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturn(
            FileLookup::found(new MediaFile(2, 10, 1, $path, basename($path), 'mkv', 1, null, 1, null, null, '2026-01-01 00:00:00', 'en')),
        );
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')->willReturn(Result::successWithObject(
            new MediaInfoRecord(audioTracks: [
                new MediaInfoAudio(streamOrder: 0, streamKindOrder: 0, uniqueId: 'audio', format: 'AAC', language: 'en'),
            ]),
        ));

        $result = $this->planner($mediaFiles, $mediainfo, $logger, $resultHandler)->compile([$this->skipPreset()], [2]);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame(
            NameMark::fromStars('Every selected file is skipped. No audio track matches *Tracks to Keep*, so the file is skipped.'),
            $result->getMessage(),
        );
    }

    /**
     * A schedule's or a trigger's launch whose preset skips every file it names, as Sonarr's call for
     * the one episode it imported often is, runs, so the task monitor lists the file as skipped with
     * its reason, and the trigger is not answered as if it failed.
     */
    public function testALaunchThatRepeatsWhosePresetSkipsEveryFileRunsAndListsTheSkip(): void
    {
        $logger = new SpyLogger();
        $path = $this->temporaryMediaPath('mkv');
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturn(
            FileLookup::found(new MediaFile(2, 10, 1, $path, basename($path), 'mkv', 1, null, 1, null, null, '2026-01-01 00:00:00', 'en')),
        );
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')->willReturn(Result::successWithObject(
            new MediaInfoRecord(audioTracks: [
                new MediaInfoAudio(streamOrder: 0, streamKindOrder: 0, uniqueId: 'audio', format: 'AAC', language: 'en'),
            ]),
        ));

        $result = $this->planner($mediaFiles, $mediainfo, $logger, new ResultHandler($logger))->compile([$this->skipPreset()], [2], repeats: true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $compilation = $result->getValue();
        self::assertInstanceOf(TrackEditLaunchCompilation::class, $compilation);
        self::assertSame([['code' => 'file_skipped', 'kind' => 'audio']], array_column($compilation->plan['entries'], 'preset_skip'));
        self::assertSame([NameMark::fromStars('No audio track matches *Tracks to Keep*, so the file is skipped.')], array_column($compilation->skipped, 'reason'));
    }

    /**
 * The whole point of the ceiling is that it is checked BEFORE the expansion.
 * The expansion is the cost. A version that expanded first and counted after
 * would still OOM, so the assertion that getLiveMediaFiles() is never reached
 * is the load-bearing one, not the returned failure.
 */
    public function testRefusesADirectoryLaunchThatWouldExpandPastTheCeiling(): void
    {
        $logger = new SpyLogger();
        $resultHandler = new ResultHandler($logger);
        $directory = $this->temporaryMediaDirectory();

        $mediaFileScope = self::createStub(MediaFileScopeRepository::class);
        $mediaFileScope->method('countLiveFilesByPathPrefix')->willReturn(
            Result::successWithInt(SettingsRegistry::TRACK_EDIT_LAUNCH_MAX_FILES + 1),
        );
        $mediainfo = $this->createMock(MediaInfoRepository::class);
        $mediainfo->expects(self::never())->method('getLiveMediaFiles');

        $result = $this->planner(self::createStub(MediaFileRepository::class), $mediainfo, $logger, $resultHandler, $mediaFileScope)
            ->compile([$this->languageNamePreset()], [], [$directory]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('more than ' . SettingsRegistry::TRACK_EDIT_LAUNCH_MAX_FILES, $result->getMessage());
    }

    /**
 * The count sums across targets because the expansion does. Two folders that each
 * pass on their own must not combine into a launch neither would have been allowed.
 */
    public function testSumsTheScopeAcrossDirectoryTargets(): void
    {
        $logger = new SpyLogger();
        $resultHandler = new ResultHandler($logger);
        $first = $this->temporaryMediaDirectory();
        $second = $this->temporaryMediaDirectory();
        $each = (int) (SettingsRegistry::TRACK_EDIT_LAUNCH_MAX_FILES * 0.6);

        $mediaFileScope = self::createStub(MediaFileScopeRepository::class);
        $mediaFileScope->method('countLiveFilesByPathPrefix')->willReturn(Result::successWithInt($each));
        $mediainfo = $this->createMock(MediaInfoRepository::class);
        $mediainfo->expects(self::never())->method('getLiveMediaFiles');

        $result = $this->planner(self::createStub(MediaFileRepository::class), $mediainfo, $logger, $resultHandler, $mediaFileScope)
            ->compile([$this->languageNamePreset()], [], [$first, $second]);

        self::assertTrue($result->isFailure(), 'two 60%-of-ceiling folders must not add up to an allowed launch');
    }

    /** A scope inside the ceiling is expanded exactly as before. */
    public function testExpandsADirectoryLaunchWithinTheCeiling(): void
    {
        $logger = new SpyLogger();
        $resultHandler = new ResultHandler($logger);
        $directory = $this->temporaryMediaDirectory();

        $mediaFileScope = self::createStub(MediaFileScopeRepository::class);
        $mediaFileScope->method('countLiveFilesByPathPrefix')->willReturn(Result::successWithInt(12));
        $mediainfo = $this->createMock(MediaInfoRepository::class);
        $mediainfo->expects(self::once())->method('getLiveMediaFiles')->willReturn([]);

        $result = $this->planner(self::createStub(MediaFileRepository::class), $mediainfo, $logger, $resultHandler, $mediaFileScope)
            ->compile([$this->languageNamePreset()], [], [$directory]);

        // The scope was expanded (the mock expectation above), and the empty result it
        // returned is what ends the launch. NOT the ceiling. Asserting the message
        // distinguishes "the guard let this through" from "the guard rejected it for
        // some other reason", which a bare isFailure() would conflate.
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('no file targets', $result->getMessage());
    }

    /**
 * An uncounted scope is precisely the case the guard exists for, so it refuses
 * rather than falling through to the unbounded expansion.
 */
    public function testRefusesWhenTheDirectoryScopeCannotBeCounted(): void
    {
        $logger = new SpyLogger();
        $resultHandler = new ResultHandler($logger);
        $directory = $this->temporaryMediaDirectory();

        $mediaFileScope = self::createStub(MediaFileScopeRepository::class);
        $mediaFileScope->method('countLiveFilesByPathPrefix')->willReturn(
            Result::databaseFailure('prepare() failed.')->withCategory('MediaFileScopeRepository'),
        );
        $mediainfo = $this->createMock(MediaInfoRepository::class);
        $mediainfo->expects(self::never())->method('getLiveMediaFiles');

        $result = $this->planner(self::createStub(MediaFileRepository::class), $mediainfo, $logger, $resultHandler, $mediaFileScope)
            ->compile([$this->languageNamePreset()], [], [$directory]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Could not size the folder scope', $result->getMessage());
    }

    /**
     * A launch of a schedule or a trigger compiles each file twice. A preset whose second run would
     * change the file again changes it once and remembers the tracks it left, and a later launch skips
     * a file with those tracks by putting the preset's name on its entry. A launch a person starts
     * changes the file as before, and a file with other tracks, such as one an upgrade brought, is
     * changed once more.
     */
    public function testALaunchThatRepeatsChangesAFileOnceWhenItsPresetNeverSettles(): void
    {
        $logger = new SpyLogger();
        $resultHandler = new ResultHandler($logger);
        $path = $this->temporaryMediaPath('mkv');
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturnCallback(FileLookup::answering(static fn(int $id): MediaFile => new MediaFile($id, 10, 1, $path, 'track.mkv', 'mkv', 1, null, 1, null, null, '2026-01-01 00:00:00', 'en')));
        // The file each launch reads: as it came, as the first run left it twice, and as it came twice.
        $record = static fn(int $default): Result => Result::successWithObject(new MediaInfoRecord(audioTracks: [
            new MediaInfoAudio(streamOrder: 0, streamKindOrder: 0, uniqueId: 'a1', format: 'AAC', title: 'Audio eng', language: 'en', default: $default === 0),
            new MediaInfoAudio(streamOrder: 1, streamKindOrder: 1, uniqueId: 'a2', format: 'AAC', title: 'Audio spa', language: 'es', default: $default === 1),
        ]));
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')->willReturnOnConsecutiveCalls($record(0), $record(1), $record(1), $record(0), $record(0));
        $leftStates = new TrackEditLeftStatesFactory();
        $planner = $this->planner($mediaFiles, $mediainfo, $logger, $resultHandler, leftStates: $leftStates->repository);
        $unsettled = static function (Result $result): mixed {
            self::assertTrue($result->isSuccess(), $result->getMessage());
            $compilation = $result->getValue();
            self::assertInstanceOf(TrackEditLaunchCompilation::class, $compilation);
            self::assertCount(1, $compilation->plan['entries']);

            return $compilation->plan['entries'][0]['unsettled_presets'] ?? [];
        };

        $first = $planner->compile([$this->flipDefaultPreset()], [1], repeats: true);
        self::assertSame([], $unsettled($first), 'the first run changes the file');
        self::assertSame(1, $leftStates->count(), 'and remembers the tracks it leaves');
        $check = $first->getValue()->plan['entries'][0]['repeat_check'] ?? null;
        self::assertIsArray($check, 'and asks the worker to look again before it edits the file');
        self::assertSame([['Flip default'], 'en'], [$check['presets'], $check['original_language']]);

        self::assertSame(['Flip default'], $unsettled($planner->compile([$this->flipDefaultPreset()], [1], repeats: true)), 'the next run skips the file as the preset left it');
        self::assertSame([], $unsettled($planner->compile([$this->flipDefaultPreset()], [1])), 'a run a person starts changes it');

        self::assertSame([], $unsettled($planner->compile([$this->flipDefaultPreset()], [1], repeats: true)), 'a file with other tracks is changed once more');
        $settles = $planner->compile([$this->languageNamePreset()], [1], repeats: true);
        self::assertSame([], $unsettled($settles), 'a preset that settles is never skipped');
        self::assertArrayNotHasKey('repeat_check', $settles->getValue()->plan['entries'][0], 'nor looked at again');
        self::assertSame(1, $leftStates->count(), 'and leaves nothing to remember');
    }

    /**
     * Two schedules, or a schedule and a trigger, whose presets hold the same recipe change a file
     * once between them, because the tracks a run left are remembered by the recipe and not by the
     * preset's record or name. A preset that is edited is another recipe, so it changes the file once
     * more and is then skipped too.
     */
    public function testLaunchesOfTheSameRecipeChangeAFileOnceAndAnEditedPresetOnceMore(): void
    {
        $logger = new SpyLogger();
        $path = $this->temporaryMediaPath('mkv');
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturnCallback(FileLookup::answering(static fn(int $id): MediaFile => new MediaFile($id, 10, 1, $path, 'track.mkv', 'mkv', 1, null, 1, null, null, '2026-01-01 00:00:00', 'en')));
        // The file the launches read: as it came, then as the first run left it at every later launch.
        $record = static fn(int $default): Result => Result::successWithObject(new MediaInfoRecord(audioTracks: [
            new MediaInfoAudio(streamOrder: 0, streamKindOrder: 0, uniqueId: 'a1', format: 'AAC', title: 'Audio eng', language: 'en', default: $default === 0),
            new MediaInfoAudio(streamOrder: 1, streamKindOrder: 1, uniqueId: 'a2', format: 'AAC', title: 'Audio spa', language: 'es', default: $default === 1),
        ]));
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')->willReturnOnConsecutiveCalls($record(0), $record(1), $record(1), $record(1), $record(1));
        $planner = $this->planner($mediaFiles, $mediainfo, $logger, new ResultHandler($logger));
        $schedule = $this->flipDefaultPreset();
        $trigger = new TaskPreset(31, 'Flip default (trigger)', $schedule->taskKey, null, $schedule->options, '', '', null, null);
        $recipe = Cast::toStringKeyedArray($schedule->options['track_recipe']);
        $recipe['audio'] = ['default' => ['mode' => 'none'], 'names' => ['mode' => 'language_name']];
        $edited = new TaskPreset($schedule->id, $schedule->presetName, $schedule->taskKey, null, ['track_recipe' => $recipe], '', '', null, null);
        $skipped = static function (Result $result): bool {
            self::assertTrue($result->isSuccess(), $result->getMessage());
            $compilation = $result->getValue();
            self::assertInstanceOf(TrackEditLaunchCompilation::class, $compilation);

            return isset($compilation->plan['entries'][0]['unsettled_presets']);
        };

        self::assertFalse($skipped($planner->compile([$schedule], [1], repeats: true)), 'the schedule changes the file');
        self::assertTrue($skipped($planner->compile([$trigger], [1], repeats: true)), 'a trigger of the same recipe skips it');
        self::assertTrue($skipped($planner->compile([$schedule], [1], repeats: true)), 'the schedule skips it after');
        self::assertFalse($skipped($planner->compile([$edited], [1], repeats: true)), 'the edited preset changes it once more');
    }

    /**
     * A launch reads a file's MediaInfo again before it plans the file, which leaves a row that is
     * up to date as it is and reads a file whose size or modification time differs from its row,
     * as Sonarr's upgrade leaves it, so the plan is made from the tracks the file has now.
     */
    public function testALaunchBringsTheStoredMediaInfoUpToDateBeforeItPlansAFile(): void
    {
        $logger = new SpyLogger();
        $path = $this->temporaryMediaPath('mkv');
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturnCallback(FileLookup::answering(static fn(int $id): MediaFile => new MediaFile($id, 10, 1, $path, 'track.mkv', 'mkv', 1, null, 1, null, null, '2026-01-01 00:00:00', 'en')));
        $calls = [];
        $refresh = self::createStub(MediaInfoService::class);
        $refresh->method('bringStoredUpToDate')->willReturnCallback(static function (int $id, string $file) use (&$calls, $path): Result {
            $calls[] = 'refresh ' . $id . ($file === $path ? '' : ' of another path');

            return Result::successWithBool(true);
        });
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')->willReturnCallback(static function (int $id) use (&$calls): Result {
            $calls[] = 'read ' . $id;

            return Result::successWithObject(new MediaInfoRecord(audioTracks: [new MediaInfoAudio(streamOrder: 0, streamKindOrder: 0, uniqueId: 'a', format: 'AAC', language: 'en')]));
        });

        $result = $this->planner($mediaFiles, $mediainfo, $logger, new ResultHandler($logger), mediainfoService: $refresh)->compile([$this->languageNamePreset()], [3], repeats: true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['refresh 3', 'read 3'], $calls);
    }

    /**
     * A delayed launch keeps its presets on the job, and its run plans the files when it starts,
     * from the file as it is then, with the repeat guard of a run that repeats. A run whose launch
     * planned its files is told so with a no-op, and a run whose named file is gone stops with the
     * planner's reason, which its task log and the Tasks page show.
     */
    public function testADelayedLaunchPlansItsFilesWhenTheRunStarts(): void
    {
        $logger = new SpyLogger();
        $path = $this->temporaryMediaPath('mkv');
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturnCallback(FileLookup::answering(static fn(int $id): MediaFile => new MediaFile($id, 10, 1, $path, 'track.mkv', 'mkv', 1, null, 1, null, null, '2026-01-01 00:00:00', 'en')));
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')->willReturn(Result::successWithObject(new MediaInfoRecord(audioTracks: [new MediaInfoAudio(streamOrder: 0, streamKindOrder: 0, uniqueId: 'a', format: 'AAC', language: 'en')])));
        $startPlanner = new TrackEditStartPlanner($this->planner($mediaFiles, $mediainfo, $logger, new ResultHandler($logger)), $logger, new ResultHandler($logger));
        $option = (new TrackEditPlanAtStart([$this->languageNamePreset()], [3], false))->toOption();
        $error = null;
        $options = [TrackEditPlanAtStart::OPTION => Json::decodeValue(Json::encodeValue($option) ?? '', $error)];

        $planned = $startPlanner->plan($options, [], true);

        self::assertTrue($planned->isSuccess(), $planned->getMessage());
        $plan = $planned->getValue();
        self::assertIsArray($plan);
        self::assertIsArray($plan['entries']);
        self::assertSame([3], array_column($plan['entries'], 'media_file_id'));
        self::assertTrue($startPlanner->plan(['file_source' => 'auto'], [$path], true)->isNoOp(), 'A launch that planned its files leaves the run as it is.');
        $gone = $startPlanner->plan([TrackEditPlanAtStart::OPTION => (new TrackEditPlanAtStart([$this->languageNamePreset()], [], false))->toOption()], [dirname($path) . '/gone.mkv'], true);
        self::assertTrue($gone->isFailure());
        self::assertStringContainsString('no file targets', $gone->getMessage());
    }

    /**
     * A refresh that fails leaves the plan to the stored row, so the worker fails a file whose
     * tracks changed, as it did before the launch read files again.
     */
    public function testALaunchPlansFromTheStoredRowWhenTheRefreshFails(): void
    {
        $logger = new SpyLogger();
        $path = $this->temporaryMediaPath('mkv');
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturnCallback(FileLookup::answering(static fn(int $id): MediaFile => new MediaFile($id, 10, 1, $path, 'track.mkv', 'mkv', 1, null, 1, null, null, '2026-01-01 00:00:00', 'en')));
        $refresh = self::createStub(MediaInfoService::class);
        $refresh->method('bringStoredUpToDate')->willReturn(Result::fileSystemFailure('MediaInfo cannot read the file.'));
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')->willReturn(Result::successWithObject(new MediaInfoRecord(audioTracks: [new MediaInfoAudio(streamOrder: 0, streamKindOrder: 0, uniqueId: 'a', format: 'AAC', language: 'en')])));

        $result = $this->planner($mediaFiles, $mediainfo, $logger, new ResultHandler($logger), mediainfoService: $refresh)->compile([$this->languageNamePreset()], [3]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertCount(1, $result->getValue()->plan['entries']);
        self::assertNotEmpty(array_filter(array_merge(...array_map($logger->messagesAt(...), LogLevel::cases())), static fn(string $message): bool => str_contains($message, 'MediaInfo cannot read the file.')), 'the failed refresh is logged');
    }

    /**
     * A preset that never settles and also writes a flag MediaInfo cannot report is skipped at the
     * second run, because the tracks the first run left are found again as MediaInfo reads them:
     * the SDH flag of a Matroska file read by MediaInfo 25.04 as unknown, and the Enabled flag of
     * every track as on.
     *
     * @return iterable<string, array{array<string, string>}>
     */
    public static function unreportedFlags(): iterable
    {
        yield 'the SDH flag before MediaInfo 26.05' => [['hearing_impaired' => 'on']];
        yield 'the Commentary flag before MediaInfo 26.05' => [['commentary' => 'on']];
        yield 'the Enabled flag' => [['enabled' => 'off']];
    }

    /** @param array<string, string> $flags */
    #[DataProvider('unreportedFlags')]
    public function testAPresetThatNeverSettlesIsSkippedWhenItWritesAFlagMediaInfoCannotReport(array $flags): void
    {
        $logger = new SpyLogger();
        $path = $this->temporaryMediaPath('mkv');
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturnCallback(FileLookup::answering(static fn(int $id): MediaFile => new MediaFile($id, 10, 1, $path, 'track.mkv', 'mkv', 1, null, 1, null, null, '2026-01-01 00:00:00', 'en')));
        // The file as MediaInfo 25.04 reads it before the first run and after it: the first run
        // moves the Default mark and writes the flag, which this MediaInfo reads as it read it before.
        $record = static fn(int $default): Result => Result::successWithObject(new MediaInfoRecord(
            general: new MediaInfoGeneral(mediainfoVersion: '25.04'),
            audioTracks: [
                new MediaInfoAudio(streamOrder: 0, streamKindOrder: 0, uniqueId: 'a1', format: 'AAC', title: 'Audio eng', language: 'en', default: $default === 0),
                new MediaInfoAudio(streamOrder: 1, streamKindOrder: 1, uniqueId: 'a2', format: 'AAC', title: 'Audio spa', language: 'es', default: $default === 1),
            ],
        ));
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')->willReturnOnConsecutiveCalls($record(0), $record(1));
        $leftStates = new TrackEditLeftStatesFactory();
        $planner = $this->planner($mediaFiles, $mediainfo, $logger, new ResultHandler($logger), leftStates: $leftStates->repository);
        $preset = $this->flipDefaultPreset();
        $recipe = Cast::toStringKeyedArray($preset->options['track_recipe']);
        $rules = Cast::toList($recipe['custom_rules']);
        $rule = Cast::toStringKeyedArray($rules[0]);
        $edits = Cast::toStringKeyedArray($rule['edits']);
        $edits['flags'] = ['default' => 'on'] + $flags;
        $rule['edits'] = $edits;
        $recipe['custom_rules'] = [$rule];
        $preset = new TaskPreset($preset->id, $preset->presetName, $preset->taskKey, null, ['track_recipe' => $recipe], '', '', null, null);

        $first = $planner->compile([$preset], [1], repeats: true);
        $second = $planner->compile([$preset], [1], repeats: true);

        self::assertTrue($first->isSuccess() && $second->isSuccess(), $first->getMessage() . ' ' . $second->getMessage());
        self::assertArrayNotHasKey('unsettled_presets', $first->getValue()->plan['entries'][0], 'the first run changes the file');
        self::assertSame(['Flip default'], $second->getValue()->plan['entries'][0]['unsettled_presets'] ?? null, 'the second run finds the tracks the first one left');
    }

    /**
     * A file Sonarr names the moment it imports it is often at a path no scan has found yet, as at an
     * upgrade that changes the quality in the file's name, so the launch adds it to the index under
     * its title folder and plans it from the MediaInfo it then reads.
     */
    public function testANamedFileNoScanHasFoundIsAddedToTheIndexAndPlanned(): void
    {
        $logger = new SpyLogger();
        $path = $this->temporaryMediaPath('mkv');
        $registered = [];
        $registrar = self::createStub(LiveFileRegistrar::class);
        $registrar->method('register')->willReturnCallback(static function (string $file, string $titlePath) use (&$registered): array {
            $registered[] = [$file, $titlePath];

            return ['media_file_id' => 4];
        });
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findLiveMediaFileByPath')->willReturnCallback(static function (string $file) use (&$registered): ?array {
            return $registered === [] ? null : ['id' => 4, 'file_path' => $file, 'file_size' => 0, 'file_mtime' => 0, 'original_language' => 'en'];
        });
        $mediainfo->method('findRecordByMediaFileId')->willReturn(Result::successWithObject(new MediaInfoRecord(audioTracks: [new MediaInfoAudio(streamOrder: 0, streamKindOrder: 0, uniqueId: 'a', format: 'AAC', language: 'en')])));

        $result = $this->planner(self::createStub(MediaFileRepository::class), $mediainfo, $logger, new ResultHandler($logger), registrar: $registrar)
            ->compile([$this->languageNamePreset()], [], [$path], repeats: true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([[$path, dirname($path)]], $registered);
        self::assertSame(4, $result->getValue()->plan['entries'][0]['media_file_id'] ?? null);
    }

    /** A named path that is no file is not added to the index, and the launch skips it as before. */
    public function testANamedPathThatIsNoFileIsNotAddedToTheIndex(): void
    {
        $logger = new SpyLogger();
        $registrar = self::createStub(LiveFileRegistrar::class);
        $registrar->method('register')->willThrowException(new \LogicException('A path that is no file was added to the index.'));
        $missing = $this->createTemporaryDirectory('track-launch-gone') . '/gone.mkv';

        $result = $this->planner(self::createStub(MediaFileRepository::class), self::createStub(MediaInfoRepository::class), $logger, new ResultHandler($logger), registrar: $registrar)
            ->compile([$this->languageNamePreset()], [], [$missing]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('no file targets', $result->getMessage());
    }

    /**
     * A file or folder name may end in a space, so a launch drops only the line break a script
     * leaves after a path and the space before it, and looks the file up with the space at the end
     * of its folder's name.
     */
    public function testANamedPathKeepsASpaceAtTheEndOfAName(): void
    {
        $logger = new SpyLogger();
        $asked = [];
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findLiveMediaFileByPath')->willReturnCallback(static function (string $path) use (&$asked): ?array {
            $asked[] = $path;

            return null;
        });

        $compiled = $this->planner(self::createStub(MediaFileRepository::class), $mediainfo, $logger, new ResultHandler($logger))
            ->compile([$this->languageNamePreset()], [], ["  /media/Show \r\n", '/media/Film /film.mkv ']);

        self::assertTrue($compiled->isFailure(), 'Neither path is in the library.');
        self::assertSame(['/media/Show ', '/media/Film /film.mkv '], $asked);
    }

    private function temporaryMediaDirectory(): string
    {
        $dir = $this->createTemporaryDirectory('track-launch-dir');
        return $dir;
    }

    /**
     * The plan of one file a launch makes with the given options, and what the launch says of it.
     *
     * @param array<string, mixed> $options
     * @param array<string, mixed> $recipe
     * @return array{array<string, mixed>, string}
     */
    private function planned(string $extension, MediaInfoRecord $record, array $recipe, array $options): array
    {
        $logger = new SpyLogger();
        $path = $this->temporaryMediaPath($extension);
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturnCallback(FileLookup::answering(static fn(int $id): MediaFile => new MediaFile($id, 10, 1, $path, basename($path), $extension, 1, null, 1, null, null, '2026-01-01 00:00:00', 'en')));
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')->willReturn(Result::successWithObject($record));
        $preset = new TaskPreset(7, 'Edit', TaskKeys::of(EditTracks::class), null, ['track_recipe' => ['version' => 2] + $recipe], '', '', null, null);

        $result = $this->planner($mediaFiles, $mediainfo, $logger, new ResultHandler($logger))->compile([$preset], [1], repeats: true, runOptions: $options);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue(TrackEditPlan::fromArray($result->getValue()->plan)->isSuccess(), 'the run accepts the plan');

        return [$result->getValue()->plan['entries'][0], $result->getValue()->summary()];
    }

    /** An AVI as MediaInfo reads one, which states no Default or Forced flag. */
    private static function aviRecord(string $language = ''): MediaInfoRecord
    {
        return new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: 0, trackId: 0, format: 'MPEG-4 Visual')],
            audioTracks: [new MediaInfoAudio(streamOrder: 1, trackId: 1, format: 'MPEG Audio', language: $language)],
        );
    }

    /** Only a video the presets change is planned as a conversion, and only while the option is on. */
    public function testAnUnsupportedVideoIsConvertedOnlyWhenItsPresetChangesIt(): void
    {
        $on = [TrackEditConversion::OPTION => true];
        $names = ['audio' => ['missing_language' => ['mode' => 'language', 'language' => 'en']]];

        [$entry, $summary] = $this->planned('avi', self::aviRecord(), $names, $on);
        self::assertTrue($entry['converts'] ?? false);
        self::assertSame('1 video is converted to MKV with its edits.', $summary);

        [$entry, $summary] = $this->planned('avi', self::aviRecord('en'), $names, $on);
        self::assertArrayNotHasKey('converts', $entry, 'the language is there already');
        self::assertSame('', $summary);

        [$entry] = $this->planned('avi', self::aviRecord(), $names, []);
        self::assertArrayNotHasKey('converts', $entry, 'the option is off');
    }

    /** A Default flag an AVI cannot hold is what its MKV gets anyway, so it converts no video by itself. */
    public function testAFlagTheMkvGetsAnywayConvertsNoVideo(): void
    {
        $on = [TrackEditConversion::OPTION => true];

        [$entry] = $this->planned('avi', self::aviRecord('en'), ['audio' => ['default' => ['mode' => 'position', 'position' => 1]]], $on);
        self::assertArrayNotHasKey('converts', $entry);

        [$entry] = $this->planned('avi', self::aviRecord('en'), ['audio' => ['default' => ['mode' => 'none']]], $on);
        self::assertTrue($entry['converts'] ?? false, 'taking the flag away is an edit');
    }

    /** An MP4 that cannot hold the edit is planned as the MKV it becomes, and is skipped with the option off. */
    public function testAnMp4IsConvertedOnlyForAnEditItCannotHold(): void
    {
        $record = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: 0, trackId: 1, default: true)],
            audioTracks: [new MediaInfoAudio(streamOrder: 1, trackId: 2, format: 'AAC', language: 'en', default: true)],
        );
        $on = [TrackEditConversion::OPTION => true];
        $noDefault = ['audio' => ['default' => ['mode' => 'none']]];

        [$entry] = $this->planned('mp4', $record, $noDefault, $on);
        self::assertTrue($entry['converts'] ?? false);
        self::assertArrayNotHasKey('preset_skip', $entry);

        [$entry] = $this->planned('mp4', $record, $noDefault, []);
        self::assertSame(['code' => 'mp4_without_default', 'kind' => 'audio'], $entry['preset_skip'] ?? null);

        [$entry] = $this->planned('mp4', $record, ['audio' => ['names' => ['mode' => 'clear']]], $on);
        self::assertArrayNotHasKey('converts', $entry, 'an MP4 holds every other edit itself');
    }

    private function planner(
        MediaFileRepository $mediaFiles,
        MediaInfoRepository $mediainfo,
        SpyLogger $logger,
        ResultHandler $resultHandler,
        ?MediaFileScopeRepository $mediaFileScope = null,
        ?TrackEditLeftStateRepository $leftStates = null,
        ?MediaInfoService $mediainfoService = null,
        ?LiveFileRegistrar $registrar = null,
        ?FileSearch $fileSearch = null,
    ): TrackEditLaunchPlanner {
        $normalizer = new TrackLanguageNormalizer(new LanguageUtils());
        $snapshotService = new TrackSnapshotService($normalizer);
        $compiler = new TrackRecipeV2Compiler(
            $normalizer,
            new TrackRoleDetector(),
            new TrackConditionEvaluator(new TrackLanguageNormalizer(new LanguageUtils())),
            new TrackKeepSelector(),
            new TrackSortRuleSorter(),
            new TrackSafetyValidator(),
            new TrackTitleTransformer(),
        );
        $titlePaths = self::createStub(TitlePathResolver::class);
        $titlePaths->method('getTitlePath')->willReturnCallback(static fn(string $path): string => dirname($path));
        if ($mediainfoService === null) {
            $mediainfoService = self::createStub(MediaInfoService::class);
            $mediainfoService->method('bringStoredUpToDate')->willReturn(Result::successWithBool(false));
        }
        return new TrackEditLaunchPlanner(
            $mediaFiles,
            $mediaFileScope ?? self::createStub(MediaFileScopeRepository::class),
            StoredDetailedReads::on($mediainfo),
            $mediainfoService,
            $registrar ?? self::createStub(LiveFileRegistrar::class),
            $titlePaths,
            $fileSearch ?? self::createStub(FileSearch::class),
            $snapshotService,
            new TrackRecipeV2Parser($normalizer, new TrackCustomRuleParser()),
            $compiler,
            new LanguageUtils(),
            new TrackEditRepeatGuard($compiler, new LanguageUtils(), $leftStates ?? new TrackEditLeftStatesFactory()->repository, $snapshotService, $resultHandler),
            $logger,
            $resultHandler,
            TrackEditConversionFactory::create(),
        );
    }

    /** Default Track set to None beside a rule that marks each audio track without the Default mark as the default, which never settles. */
    private function flipDefaultPreset(): TaskPreset
    {
        return new TaskPreset(
            9,
            'Flip default',
            TaskKeys::of(EditTracks::class),
            null,
            ['track_recipe' => ['version' => 2, 'audio' => ['default' => ['mode' => 'none']], 'custom_rules' => [[
                'id' => '0badc0de-0000-4000-8000-000000000002', 'enabled' => true, 'timing' => 'before',
                'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [
                    ['kind' => 'condition', 'field' => 'stream_kind', 'operator' => 'equals', 'value' => 'audio'],
                    ['kind' => 'condition', 'field' => 'default', 'operator' => 'is_false'],
                ]],
                'edits' => ['disposition' => 'leave', 'language' => ['operation' => 'leave'], 'base_title' => ['operation' => 'leave'], 'title_transforms' => [], 'flags' => ['default' => 'on']],
            ]]]],
            '2026-01-01 00:00:00',
            '2026-01-01 00:00:00',
            null,
            null,
        );
    }

    private function languageNamePreset(): TaskPreset
    {
        return new TaskPreset(
            7,
            'Language titles',
            TaskKeys::of(EditTracks::class),
            null,
            ['track_recipe' => ['version' => 2, 'audio' => ['names' => ['mode' => 'language_name']]]],
            '2026-01-01 00:00:00',
            '2026-01-01 00:00:00',
            null,
            null,
        );
    }

    /** Keeps Japanese audio alone and skips a file with none. */
    private function skipPreset(): TaskPreset
    {
        return new TaskPreset(
            8,
            'Japanese only',
            TaskKeys::of(EditTracks::class),
            null,
            ['track_recipe' => ['version' => 2, 'audio' => ['keep' => ['mode' => 'only', 'languages' => ['ja'], 'if_none_match' => 'skip_file']]]],
            '2026-01-01 00:00:00',
            '2026-01-01 00:00:00',
            null,
            null,
        );
    }

    private function temporaryMediaPath(string $extension): string
    {
        $path = $this->createTemporaryDirectory('track-launch') . '/track.' . $extension;
        touch($path);
        return $path;
    }
}
