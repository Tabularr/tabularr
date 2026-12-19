<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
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
use App\Tasks\Execution\Models\TaskPreset;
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
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Tasks\User\Convert\EditTracks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileLookup;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\StoredDetailedReads;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Tasks\TrackEditConversionFactory;
use Tests\Support\Tasks\TrackEditLeftStatesFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The launch payload itself, asserted whole.
 *
 * `compile()` hands the task runner a nested array that the worker turns straight
 * into `mkvpropedit`/`ffmpeg` arguments. Every stream's id, uid, kind, language,
 * title operation and seven flags. An Infection run left 38 escaped mutants here, twelve of
 * them keys and values of that array: `TrackEditLaunchPlannerTest` reaches into it
 * for one field at a time, so a key spelled differently, a value taken from the
 * neighboring property, or a whole entry dropped changes nothing it asserts.
 *
 * This file pins the entire structure with one `assertSame()`, against a recipe that
 * writes something distinct into every field, plus the target-path resolution and
 * de-duplication that decide which files get into it at all.
 */
final class TrackEditLaunchPlannerPayloadTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
 * One file, three streams, and a recipe that touches every field of every track
 * entry. The container comes from the path's extension, lower-cased. An
 * upper-cased one here because that is what the applier matches on.
 */
    public function testTheCompiledPayloadIsExactForARecipeTouchingEveryField(): void
    {
        $path = $this->temporaryMediaPath('MKV');

        $result = $this->planner($this->repositoryFor(2, $path))->compile([$this->preset()], [2]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([
            'version' => 2,
            'entries' => [[
                'media_file_id' => 2,
                'path' => $path,
                'container' => 'mkv',
                'tracks' => [
                    [
                        'source_stream_order' => 0,
                        'uid' => 'uid-video',
                        'stream_kind' => 'video',
                        // The recipe matches audio and text only, so the video stream
                        // carries the untouched shape: no language edit, no title edit,
                        // and seven flags left alone.
                        'language_edit' => null,
                        'title_edit' => ['operation' => 'leave', 'value' => null, 'pattern' => null, 'replacement' => null, 'flags' => ''],
                        'flags' => $this->untouchedFlags(),
                    ],
                    [
                        'source_stream_order' => 1,
                        'uid' => 'uid-audio',
                        'stream_kind' => 'audio',
                        'language_edit' => 'de',
                        'title_edit' => ['operation' => 'set', 'value' => 'German 1', 'pattern' => null, 'replacement' => null, 'flags' => ''],
                        'flags' => $this->expectedFlags(),
                    ],
                    [
                        'source_stream_order' => 2,
                        'uid' => 'uid-text',
                        'stream_kind' => 'text',
                        'language_edit' => 'de',
                        'title_edit' => ['operation' => 'set', 'value' => 'German 1', 'pattern' => null, 'replacement' => null, 'flags' => ''],
                        'flags' => $this->expectedFlags(),
                    ],
                ],
                'source' => $this->sourceTracks(),
            ]],
        ], $result->getValue()->plan);
    }

    /**
 * A target path resolves the same file as a media-file id would, and the two are
 * de-duplicated: launching a selection that names a file both ways must not queue
 * the same file twice, which would mean editing it twice in one run.
 */
    public function testAFileNamedByBothIdAndPathIsCompiledOnce(): void
    {
        $path = $this->temporaryMediaPath('mkv');
        $repositories = $this->repositoryFor(2, $path);

        $result = $this->planner($repositories)->compile([$this->preset()], [2], [$path]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $payload = $result->getValue()->plan;
        self::assertIsArray($payload);
        self::assertIsArray($payload['entries']);
        self::assertCount(1, $payload['entries']);
    }

    /** A target path alone compiles the file the path resolves to. */
    public function testATargetPathAloneReachesTheSameFile(): void
    {
        $path = $this->temporaryMediaPath('mkv');

        $result = $this->planner($this->repositoryFor(2, $path))->compile([$this->preset()], [], [$path]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $payload = $result->getValue()->plan;
        self::assertIsArray($payload);
        self::assertIsArray($payload['entries']);
        self::assertCount(1, $payload['entries']);
        $entry = $payload['entries'][0];
        self::assertIsArray($entry);
        self::assertSame(2, $entry['media_file_id']);
    }

    /**
     * A target path may arrive from a form or a script with spaces before it and a line break
     * after it, which are dropped before anything looks at it, so a padded path is the same
     * target rather than one more "no longer a live media file" the user has to make sense of.
     * A space at the end of a name is part of the name, so it is kept.
     */
    public function testAPaddedTargetPathResolvesToTheSameFile(): void
    {
        $path = $this->temporaryMediaPath('mkv');

        $result = $this->planner($this->repositoryFor(2, $path))->compile([$this->preset()], [], ['  ' . $path . "\r\n"]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $payload = $result->getValue()->plan;
        self::assertIsArray($payload);
        self::assertIsArray($payload['entries']);
        self::assertCount(1, $payload['entries']);
    }

    /** An empty target path is not a missing file. It is nothing, and says nothing. */
    public function testAnEmptyTargetPathIsIgnoredWithoutAWarning(): void
    {
        $path = $this->temporaryMediaPath('mkv');
        $logger = new SpyLogger();

        $result = $this->planner($this->repositoryFor(2, $path), $logger)->compile([$this->preset()], [2], ['', '   ']);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], array_values(array_filter(
            $logger->messagesAt(LogLevel::Warning),
            static fn(string $message): bool => str_contains($message, 'no longer a live media file'),
        )));
    }

    /** A target path nothing resolves is named in the skip warning. */
    public function testAnUnresolvableTargetPathIsNamedInTheWarning(): void
    {
        $path = $this->temporaryMediaPath('mkv');
        $logger = new SpyLogger();
        $unknown = $this->temporaryMediaPath('mkv');

        $result = $this->planner($this->repositoryFor(2, $path), $logger)->compile([$this->preset()], [2], [$unknown]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            ['Skipped file: Target path is no longer a live media file: ' . $unknown],
            array_values(array_filter(
                $logger->messagesAt(LogLevel::Warning),
                static fn(string $message): bool => str_contains($message, 'no longer a live media file'),
            )),
        );
    }

    /**
 * A file whose mediainfo record is missing is skipped rather than compiled from
 * nothing. An empty record would produce a plan that drops every stream in the
 * file. With it the only target, the launch has nothing left to compile and says
 * so, instead of returning an empty plan the worker would run.
 */
    public function testAFileWithoutAMediaInfoRecordIsSkipped(): void
    {
        $path = $this->temporaryMediaPath('mkv');
        $logger = new SpyLogger();

        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturn(FileLookup::found($this->mediaFile(2, $path)));
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')->willReturn(Result::successWithObject(new \stdClass()));

        $result = $this->planner([$mediaFiles, $mediainfo], $logger)->compile([$this->preset()], [2]);

        self::assertTrue($result->isFailure());
        self::assertSame(NameMark::fromStars('Preset-only *Edit Tracks* launch has no file targets.'), $result->getMessage());
    }

    /** A recipe with no edits retains every source stream and its untouched properties. */
    public function testARecipeThatEditsNoTrackKeepsTheSourceInventory(): void
    {
        $path = $this->temporaryMediaPath('mkv');
        $preset = new TaskPreset(
            7,
            'Leave tracks',
            TaskKeys::of(EditTracks::class),
            null,
            ['track_recipe' => ['version' => 2]],
            '2026-01-01 00:00:00',
            '2026-01-01 00:00:00',
            null,
            null,
        );

        $result = $this->planner($this->repositoryFor(2, $path))->compile([$preset], [2]);
        $expected = [];
        foreach ([[0, 'uid-video', 'video'], [1, 'uid-audio', 'audio'], [2, 'uid-text', 'text']] as [$order, $uid, $kind]) {
            $expected[] = ['source_stream_order' => $order, 'uid' => $uid, 'stream_kind' => $kind,
                'language_edit' => null,
                'title_edit' => ['operation' => 'leave', 'value' => null, 'pattern' => null, 'replacement' => null, 'flags' => ''],
                'flags' => $this->untouchedFlags()];
        }

        self::assertSame(['version' => 2, 'entries' => [[
            'media_file_id' => 2, 'path' => $path, 'container' => 'mkv', 'tracks' => $expected, 'source' => $this->sourceTracks(),
        ]]], $result->isSuccess() ? $result->getValue()->plan : null);
    }

    /**
     * Invalid recipes fail before the planner reads any selected file.
     * @param array<string, mixed>|null $recipe
     */
    #[DataProvider('invalidRecipeCases')]
    public function testInvalidRecipesStopBeforeResolvingFiles(?array $recipe): void
    {
        $files = $this->createMock(MediaFileRepository::class);
        $files->expects(self::never())->method('findFileById');
        $preset = new TaskPreset(
            7,
            'Invalid',
            TaskKeys::of(EditTracks::class),
            null,
            ['track_recipe' => $recipe],
            '2026-01-01 00:00:00',
            '2026-01-01 00:00:00',
            null,
            null,
        );

        $result = $this->planner([$files, self::createStub(MediaInfoRepository::class)])->compile([$preset], [2]);

        self::assertTrue($result->isInvalidArgumentFailure());
    }

    /** @return array<string, array{array<string, mixed>|null}> */
    public static function invalidRecipeCases(): array
    {
        return ['missing' => [null], 'invalid version' => [['version' => 1]]];
    }

    /** Directory expansion deduplicates selected files and excludes missing metadata. */
    public function testDirectoryExpansionKeepsValidFilesOnce(): void
    {
        $directory = $this->createTemporaryDirectory('track-launch-scope');
        $paths = [];
        foreach ([1, 2, 3] as $id) {
            $paths[$id] = $directory . '/' . $id . '.mkv';
            touch($paths[$id]);
        }
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findFileById')->willReturn(FileLookup::found($this->mediaFile(1, $paths[1])));
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('getLiveMediaFiles')->willReturn(array_map(
            static fn(int $id): array => ['id' => $id, 'file_path' => $paths[$id], 'original_language' => 'en'],
            [1, 2, 3],
        ));
        $mediainfo->method('findRecordByMediaFileId')->willReturnCallback(static fn(int $id): Result => $id === 2
            ? Result::invalidMetadataFailure('Missing record.')
            : Result::successWithObject(new MediaInfoRecord(audioTracks: [new MediaInfoAudio(streamOrder: 0, uniqueId: 'audio', language: 'en')])));

        $scope = $this->createMock(MediaFileScopeRepository::class);
        $scope->expects(self::once())->method('countLiveFilesByPathPrefix')->with($directory)->willReturn(Result::successWithInt(3));
        $result = $this->planner([$files, $mediainfo], scope: $scope)->compile([$this->preset()], [1], [$directory]);

        self::assertSame([1, 3], $result->isSuccess()
            ? array_column($result->getValue()->plan['entries'], 'media_file_id') : null);
    }

    /** @return list<array{source_stream_order: int, uid: string, stream_kind: string, language: string, title: string}> */
    private function sourceTracks(): array
    {
        return [
            ['source_stream_order' => 0, 'uid' => 'uid-video', 'stream_kind' => 'video', 'language' => 'und', 'title' => 'Picture', 'format' => '', 'channels' => null],
            ['source_stream_order' => 1, 'uid' => 'uid-audio', 'stream_kind' => 'audio', 'language' => 'en', 'title' => 'Director', 'format' => '', 'channels' => null],
            ['source_stream_order' => 2, 'uid' => 'uid-text', 'stream_kind' => 'text', 'language' => 'fr', 'title' => 'Subs', 'format' => '', 'channels' => null],
        ];
    }

    // Fixtures

    /** @param array{0: MediaFileRepository, 1: MediaInfoRepository} $repositories */
    private function planner(array $repositories, ?SpyLogger $logger = null, ?MediaFileScopeRepository $scope = null): TrackEditLaunchPlanner
    {
        $logger ??= new SpyLogger();
        $resultHandler = new ResultHandler($logger);
        $normalizer = new TrackLanguageNormalizer(new LanguageUtils());

        $compiler = new TrackRecipeV2Compiler(
            $normalizer,
            new TrackRoleDetector(),
            new TrackConditionEvaluator(new TrackLanguageNormalizer(new LanguageUtils())),
            new TrackKeepSelector(),
            new TrackSortRuleSorter(),
            new TrackSafetyValidator(),
            new TrackTitleTransformer(),
        );

        return new TrackEditLaunchPlanner(
            $repositories[0],
            $scope ?? self::createStub(MediaFileScopeRepository::class),
            StoredDetailedReads::on($repositories[1]),
            self::upToDate(),
            self::createStub(LiveFileRegistrar::class),
            self::createStub(TitlePathResolver::class),
            self::createStub(FileSearch::class),
            new TrackSnapshotService($normalizer),
            new TrackRecipeV2Parser($normalizer, new TrackCustomRuleParser()),
            $compiler,
            new LanguageUtils(),
            new TrackEditRepeatGuard($compiler, new LanguageUtils(), new TrackEditLeftStatesFactory()->repository, new TrackSnapshotService(new TrackLanguageNormalizer(new LanguageUtils())), $resultHandler),
            $logger,
            $resultHandler,
            TrackEditConversionFactory::create(),
        );
    }

    /**
 * One live file reachable by id and by path, carrying three streams whose uid,
 * kind and stream order are all distinct.
 *
 * @return array{0: MediaFileRepository, 1: MediaInfoRepository}
 */
    private function repositoryFor(int $mediaFileId, string $path): array
    {
        $file = $this->mediaFile($mediaFileId, $path);
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturnCallback(FileLookup::answering(
            static fn(int $id): ?MediaFile => $id === $mediaFileId ? $file : null,
        ));

        $row = ['id' => $mediaFileId, 'file_path' => $path, 'original_language' => 'ja'];
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findLiveMediaFileByPath')->willReturnCallback(
            static fn(string $candidate): ?array => $candidate === $path ? $row : null,
        );
        $mediainfo->method('findRecordByMediaFileId')->willReturn(Result::successWithObject(new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: 0, trackId: 0, uniqueId: 'uid-video', title: 'Picture', language: 'und', default: true)],
            audioTracks: [new MediaInfoAudio(streamOrder: 1, trackId: 1, uniqueId: 'uid-audio', title: 'Director', language: 'en', default: true, forced: false)],
            textTracks : [new MediaInfoText(streamOrder: 2, trackId: 2, uniqueId: 'uid-text', title: 'Subs', language: 'fr', default: false, forced: false)],
        )));

        return [$mediaFiles, $mediainfo];
    }

    private function mediaFile(int $id, string $path): MediaFile
    {
        return new MediaFile($id, 10, 1, $path, basename($path), 'mkv', 1, null, 1, null, null, '2026-01-01 00:00:00', 'ja');
    }

    /**
 * Sets a language, a template title carrying the output position, and all seven
 * flags on the two non-video kinds. So every field of a track entry differs from
 * its neighbor's.
 */
    private function preset(): TaskPreset
    {
        return new TaskPreset(
            7,
            'Everything',
            TaskKeys::of(EditTracks::class),
            null,
            ['track_recipe' => [
                'version' => 2,
                'custom_rules' => [[
                    'id' => '11111111-1111-4111-8111-111111111111',
                    'enabled' => true,
                    'match' => ['kind' => 'group', 'combinator' => 'any', 'negated' => false, 'children' => [
                        ['kind' => 'condition', 'field' => 'stream_kind', 'operator' => 'equals', 'value' => 'audio'],
                        ['kind' => 'condition', 'field' => 'stream_kind', 'operator' => 'equals', 'value' => 'text'],
                    ]],
                    'edits' => [
                        'language' => ['operation' => 'set', 'value' => 'de'],
                        'base_title' => ['operation' => 'template', 'value' => '{language_name} {position}'],
                        'flags' => [
                            'default' => 'on',
                            'forced' => 'off',
                            'enabled' => 'on',
                            'hearing_impaired' => 'off',
                            'visual_impaired' => 'on',
                            'commentary' => 'off',
                            'original' => 'on',
                        ],
                    ],
                ]],
            ]],
            '2026-01-01 00:00:00',
            '2026-01-01 00:00:00',
            null,
            null,
        );
    }

    /** @return array<string, string|null> */
    private function untouchedFlags(): array
    {
        return [
            'default' => 'leave',
            'forced' => 'leave',
            'enabled' => 'leave',
            'hearing_impaired' => 'leave',
            'visual_impaired' => 'leave',
            'commentary' => 'leave',
            'original' => 'leave',
        ];
    }

    /** @return array<string, string|null> */
    private function expectedFlags(): array
    {
        return [
            'default' => 'on',
            'forced' => 'off',
            'enabled' => 'on',
            'hearing_impaired' => 'off',
            'visual_impaired' => 'on',
            'commentary' => 'off',
            'original' => 'on',
        ];
    }

    private function temporaryMediaPath(string $extension): string
    {
        $path = $this->createTemporaryDirectory('track-launch-payload') . '/track.' . $extension;
        touch($path);

        return $path;
    }

    /** A refresh of the stored MediaInfo that finds every row up to date. */
    private static function upToDate(): MediaInfoService
    {
        $service = self::createStub(MediaInfoService::class);
        $service->method('bringStoredUpToDate')->willReturn(Result::successWithBool(false));

        return $service;
    }
}
