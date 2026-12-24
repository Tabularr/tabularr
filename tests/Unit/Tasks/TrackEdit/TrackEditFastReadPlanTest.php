<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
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
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\Tasks\Batch\DetailedMediaInfoCheck;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\History\TaskRunHistory;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Plans\TrackEditEntry;
use App\Tasks\Plans\TrackEditPlan;
use App\Tasks\Staging\StagingSkips;
use App\Tasks\TrackEdit\TrackEditApplier;
use App\Tasks\TrackEdit\TrackEditConverter;
use App\Tasks\TrackEdit\TrackEditLaunchPlanner;
use App\Tasks\TrackEdit\TrackEditRepeatGuard;
use App\Tasks\TrackEdit\TrackEditStartPlanner;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackPropertyRecorder;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Tasks\TrackEdit\TrackSourceMatcher;
use App\Tasks\User\Convert\EditTracks;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileLookup;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Tasks\TrackEditConversionFactory;
use Tests\Support\Tasks\TrackEditLeftStatesFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TrackRecipes;

/**
 * Edit Tracks plans each file at the launch from the MediaInfo stored then, and the worker applies
 * that plan. A plan made from a fast read can name the wrong track, as a preset that keeps only the
 * DTS-HD Master Audio track removes the very track a fast read stored as plain DTS, so a plan made
 * from such a read is never applied, and a launch whose run reads the Detailed MediaInfo anyway
 * reads it before it plans.
 */
final class TrackEditFastReadPlanTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** A run that reads the Detailed MediaInfo after the launch planned from the fast read does not apply that plan. */
    public function testAPlanMadeFromAFastReadIsNotApplied(): void
    {
        $path = $this->mediaPath();
        $plan = $this->planner($this->mediainfoRepository(fast: true), $this->mediainfoService(detailedRead: false))
            ->compile([$this->keepOnlyLosslessPreset()], [1]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());

        $outcome = $this->processedWith($plan->getValue()->plan, $path, $this->detailedRecord());

        self::assertTrue($outcome->isSkipped(), 'A plan made from a fast read must not reach the applier.');
        self::assertSame(DetailedMediaInfoCheck::PLANNED_FROM_FAST_READ, $outcome->report?->summary);
    }

    /** A launch whose run reads the Detailed MediaInfo first reads it before it plans, so its plan keeps the lossless track. */
    public function testALaunchThatReadsTheDetailFirstPlansFromIt(): void
    {
        $repository = $this->mediainfoRepository(fast: true);
        $service = $this->mediainfoService(detailedRead: true);
        $plan = $this->planner($repository, $service)->compile([$this->keepOnlyLosslessPreset()], [1], readsDetailedFirst: true);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());

        $entries = $plan->getValue()->plan['entries'];
        self::assertIsArray($entries);
        $entry = $entries[0] ?? null;
        self::assertIsArray($entry);
        self::assertArrayNotHasKey('fast_read', $entry);
        $tracks = $entry['tracks'] ?? null;
        self::assertIsArray($tracks);
        $kept = [];
        foreach ($tracks as $track) {
            self::assertIsArray($track);
            $kept[] = Cast::toInt($track['source_stream_order'] ?? null);
        }
        self::assertContains(1, $kept, 'The DTS-HD Master Audio track is kept once the plan is made from the detailed read.');
        self::assertNotContains(2, $kept);
    }

    /** A launch planned from a detailed read, or from a fast read that can hide nothing the presets read, is applied as before. */
    public function testAPlanMadeFromADetailedReadIsApplied(): void
    {
        $path = $this->mediaPath();
        $plan = $this->planner($this->mediainfoRepository(fast: false), $this->mediainfoService(detailedRead: false))
            ->compile([$this->keepOnlyLosslessPreset()], [1]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());

        $outcome = $this->processedWith($plan->getValue()->plan, $path, $this->detailedRecord());

        self::assertTrue($outcome->wouldChange);
    }

    /**
     * A plan a person made by hand names each track by its place in the file and its UID, which a detailed
     * read does not change, so once the read has replaced the fast row the run changes the track the person
     * chose, here the AC-3 track they removed, and keeps the one the page called DTS.
     */
    public function testAPlanMadeByHandFromAFastReadChangesTheTrackThePersonChose(): void
    {
        $path = $this->mediaPath();
        $kept = static fn(int $order, string $uid, string $kind): array => ['source_stream_order' => $order, 'uid' => $uid, 'stream_kind' => $kind, 'language_edit' => null, 'title_edit' => ['operation' => 'leave'], 'flags' => []];
        $plan = ['version' => 2, 'entries' => [[
            'media_file_id' => 1, 'path' => $path, 'container' => 'mkv',
            'tracks' => [$kept(0, '1000', 'video'), $kept(1, '1001', 'audio')],
            'source' => [
                ['source_stream_order' => 0, 'uid' => '1000', 'stream_kind' => 'video', 'language' => '', 'title' => '', 'format' => 'AVC', 'channels' => null],
                ['source_stream_order' => 1, 'uid' => '1001', 'stream_kind' => 'audio', 'language' => 'en', 'title' => '', 'format' => 'DTS', 'channels' => 6],
                ['source_stream_order' => 2, 'uid' => '1002', 'stream_kind' => 'audio', 'language' => 'ja', 'title' => '', 'format' => 'AC-3', 'channels' => 6],
            ],
        ]]];

        $detailed = $this->detailedRecord();
        $record = new MediaInfoRecord(videoTracks: $detailed->videoTracks, audioTracks: [
            $detailed->audioTracks[0],
            new MediaInfoAudio(streamOrder: 2, streamKindOrder: 1, trackId: 2, uniqueId: '1002', format: 'AC-3', formatCommercialIfAny: 'Dolby Digital', language: 'ja', default: false, forced: false, channels: 6),
        ]);

        $outcome = $this->processedWith($plan, $path, $record);

        self::assertTrue($outcome->wouldChange, $outcome->report->summary ?? '');
        $said = json_encode($outcome->report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        self::assertStringContainsString('Would remove 1 track', $said);
        self::assertStringContainsString('Audio, ja', $said, 'the removed track is the one the person chose');
        self::assertStringNotContainsString('Audio, en', $said);
    }

    /**
     * @param array<string, mixed> $plan
     */
    private function processedWith(array $plan, string $path, MediaInfoRecord $record): ProcessOutcome
    {
        $parsed = TrackEditPlan::fromArray($plan);
        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());
        $entries = [];
        foreach ($parsed->getValue()->entries() as $entry) {
            self::assertInstanceOf(TrackEditEntry::class, $entry);
            $entries[$entry->path] = $entry;
        }
        $registry = new TaskPlanRegistry();
        $registry->initialize(new \stdClass(), $entries);
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isDryRun')->willReturn(true);
        $config->method('runOptions')->willReturn($runOptions);
        $mediainfo = self::createStub(MediaInfoService::class);
        $mediainfo->method('getMediaInfo')->willReturn(Result::successWithObject($record));
        $normalizer = new TrackLanguageNormalizer((new TrackRecipes())->languages());
        $merge = self::createStub(MkvMergeProcessor::class);
        $merge->method('remux')->willReturn(Result::success());
        $recorder = self::createStub(TrackPropertyRecorder::class);
        $recorder->method('read')->willReturn(Result::successWithArray([]));
        $applier = new TrackEditApplier(self::createStub(MkvPropEditProcessor::class), $merge, self::createStub(FfmpegProcessor::class), self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class), $recorder, $normalizer, new TrackSourceMatcher($normalizer));
        $task = new EditTracks($config, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class), $registry, $applier, $mediainfo, new TrackEditLeftStatesFactory()->guard(new TrackRecipes()), self::createStub(TrackEditStartPlanner::class), self::createStub(TrackEditConverter::class), TrackEditConversionFactory::create(), new TaskRunOptions(), self::createStub(StagingSkips::class), self::createStub(TaskRunHistory::class));

        $result = $task->processItem(new TaskRunFile($path));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return $outcome;
    }

    private function planner(MediaInfoRepository $repository, MediaInfoService $service): TrackEditLaunchPlanner
    {
        $logger = new SpyLogger();
        $resultHandler = new ResultHandler($logger);
        $recipes = new TrackRecipes();
        $snapshots = new TrackSnapshotService(new TrackLanguageNormalizer($recipes->languages()));
        $path = $this->mediaPath();
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturnCallback(FileLookup::answering(static fn(int $id): ?MediaFile => $id === 1
            ? new MediaFile(1, 10, 1, $path, basename($path), 'mkv', 1, null, 1, null, null, '2026-01-01 00:00:00', 'en')
            : null));
        $titlePaths = self::createStub(TitlePathResolver::class);
        $titlePaths->method('getTitlePath')->willReturnCallback(static fn(string $file): string => dirname($file));

        return new TrackEditLaunchPlanner(
            $mediaFiles,
            self::createStub(MediaFileScopeRepository::class),
            $repository,
            $service,
            self::createStub(LiveFileRegistrar::class),
            $titlePaths,
            self::createStub(FileSearch::class),
            $snapshots,
            $recipes->parser(),
            $recipes->compiler(),
            $recipes->languages(),
            new TrackEditRepeatGuard($recipes->compiler(), $recipes->languages(), new TrackEditLeftStatesFactory()->repository, $snapshots, $resultHandler),
            $logger,
            $resultHandler,
            TrackEditConversionFactory::create(),
        );
    }

    /**
     * The stored MediaInfo: a fast read stores the DTS-HD Master Audio track as plain DTS, and
     * once the detailed read is stored it carries its commercial name. A detailed read that the
     * service stores turns the row from the one into the other.
     */
    private function mediainfoRepository(bool $fast): MediaInfoRepository
    {
        $this->fastStored = $fast;
        $repository = self::createStub(MediaInfoRepository::class);
        $repository->method('findRecordByMediaFileId')->willReturnCallback(
            fn(): Result => Result::successWithObject($this->fastStored ? $this->fastRecord() : $this->detailedRecord()),
        );
        $repository->method('fastReadTracks')->willReturnCallback(fn(): Result => $this->fastStored
            ? Result::successWithArray([
                'audio' => [
                    ['format' => 'DTS', 'format_commercial_if_any' => '', 'channel_layout' => '', 'service_kind' => ''],
                    ['format' => 'AC-3', 'format_commercial_if_any' => 'Dolby Digital', 'channel_layout' => 'L R C LFE Ls Rs', 'service_kind' => 'CM'],
                ],
                'video' => [['format' => 'AVC', 'hdr_format' => '', 'frame_count' => '1000']],
                'unreadable' => false,
            ])
            : Result::success('The file holds no fast read.'));

        return $repository;
    }

    /** Whether the stored row is a fast read, which a detailed read the service stores changes. */
    private bool $fastStored = false;

    private function mediainfoService(bool $detailedRead): MediaInfoService
    {
        $service = self::createStub(MediaInfoService::class);
        $service->method('bringStoredUpToDate')->willReturn(Result::successWithBool(false));
        $service->method('readDetailed')->willReturnCallback(function () use ($detailedRead): Result {
            if ($detailedRead) {
                $this->fastStored = false;
            }

            return Result::successWithBool($detailedRead);
        });

        return $service;
    }

    private function fastRecord(): MediaInfoRecord
    {
        return new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: 0, trackId: 0, uniqueId: '1000', format: 'AVC', default: true)],
            audioTracks: [
                new MediaInfoAudio(streamOrder: 1, streamKindOrder: 0, trackId: 1, uniqueId: '1001', format: 'DTS', language: 'en', default: true, forced: false, channels: 8),
                new MediaInfoAudio(streamOrder: 2, streamKindOrder: 1, trackId: 2, uniqueId: '1002', format: 'AC-3', formatCommercialIfAny: 'Dolby Digital', language: 'en', default: false, forced: false, channels: 6),
            ],
        );
    }

    private function detailedRecord(): MediaInfoRecord
    {
        return new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: 0, trackId: 0, uniqueId: '1000', format: 'AVC', default: true)],
            audioTracks: [
                new MediaInfoAudio(streamOrder: 1, streamKindOrder: 0, trackId: 1, uniqueId: '1001', format: 'DTS', formatCommercialIfAny: 'DTS-HD Master Audio', language: 'en', default: true, forced: false, channels: 8),
                new MediaInfoAudio(streamOrder: 2, streamKindOrder: 1, trackId: 2, uniqueId: '1002', format: 'AC-3', formatCommercialIfAny: 'Dolby Digital', language: 'en', default: false, forced: false, channels: 6),
            ],
        );
    }

    /** Removes every audio track that is not DTS-HD Master Audio, a preset that keeps only the lossless track. */
    private function keepOnlyLosslessPreset(): TaskPreset
    {
        return new TaskPreset(
            11,
            'Lossless only',
            TaskKeys::of(EditTracks::class),
            null,
            ['track_recipe' => ['version' => 2, 'custom_rules' => [[
                'id' => '0badc0de-0000-4000-8000-000000000011', 'enabled' => true, 'timing' => 'before',
                'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [
                    ['kind' => 'condition', 'field' => 'stream_kind', 'operator' => 'equals', 'value' => 'audio'],
                    ['kind' => 'condition', 'field' => 'format', 'operator' => 'not_contains', 'value' => 'DTS-HD'],
                ]],
                'edits' => ['disposition' => 'remove', 'language' => ['operation' => 'leave'], 'base_title' => ['operation' => 'leave'], 'title_transforms' => [], 'flags' => []],
            ]]]],
            '2026-01-01 00:00:00',
            '2026-01-01 00:00:00',
            null,
            null,
        );
    }

    private ?string $mediaPath = null;

    private function mediaPath(): string
    {
        if ($this->mediaPath === null) {
            $this->mediaPath = $this->createTemporaryDirectory('track-fast-read') . '/movie.mkv';
            touch($this->mediaPath);
        }

        return $this->mediaPath;
    }
}
