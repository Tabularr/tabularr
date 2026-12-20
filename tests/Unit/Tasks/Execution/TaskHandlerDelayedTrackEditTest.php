<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Services\WorkFolderService;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\QueuedJobGate;
use App\Tasks\Execution\TaskConnectionPreflight;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskToolPreflight;
use App\Tasks\Execution\TaskWorkerLauncher;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Plans\TrackEditPlan;
use App\Tasks\TrackEdit\TrackEditLaunchPlanner;
use App\Tasks\TrackEdit\TrackEditPlanAtStart;
use App\Tasks\User\Convert\EditTracks;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\BuildsTrackEditLaunchPlanners;
use Tests\Support\Tasks\NoWaitingScans;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolAvailabilityFactory;

/**
 * A delayed Edit Tracks launch, such as a Bazarr trigger's, which waits for its files to settle,
 * plans its files when its run starts rather than at the call, so a video that lands in a named
 * folder during the wait is in the run. The call is answered with the checks that need no plan,
 * and the job keeps the presets as they were at the call. A launch that is not delayed plans at
 * the call as before.
 */
final class TaskHandlerDelayedTrackEditTest extends TestCase
{
    use BuildsTrackEditLaunchPlanners;
    use CreatesTemporaryDirectories;

    /** @var array<mixed>|null */
    private ?array $created = null;

    public function testADelayedLaunchKeepsItsPresetsOnTheJobAndPlansNoFileAtTheCall(): void
    {
        $result = $this->handler(self::presets([self::preset(['version' => 2, 'audio' => ['names' => ['mode' => 'language_name']]])]))
            ->launchDelayed(['preset_ids' => [7], 'target_paths' => ['D:/Media/Show/Season 1'], 'trigger_source' => 'bazarr', 'origin' => 'bazarr'], 135);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertIsArray($this->created);
        self::assertSame([], $this->created['plan'], 'No plan is made at the call.');
        self::assertSame(['D:/Media/Show/Season 1'], $this->created['target_paths'], 'The run reads the folder it names.');
        $options = $this->created['options'];
        self::assertIsArray($options);
        $kept = TrackEditPlanAtStart::fromOptions(Cast::toStringKeyedArray($options));
        self::assertNotNull($kept, 'The job keeps what the run plans with.');
        self::assertSame([7], array_map(static fn(TaskPreset $preset): int => $preset->id, $kept->presets));
        self::assertTrue($kept->walksFolders, 'A trigger reads its named folders from the disk.');
        $answer = $result->getValue();
        self::assertIsArray($answer);
        self::assertArrayNotHasKey('skipped_files', $answer);
    }

    /** A preset whose recipe does not parse needs no plan to refuse, so the call is still refused for it. */
    public function testADelayedLaunchWithAPresetThatDoesNotParseIsRefusedAtTheCall(): void
    {
        $result = $this->handler(self::presets([self::preset(['version' => 2, 'audio' => ['keep' => 'everything']])]))
            ->launchDelayed(['preset_ids' => [7], 'target_paths' => ['D:/Media/Show/Season 1'], 'trigger_source' => 'bazarr', 'origin' => 'bazarr'], 135);

        self::assertTrue($result->isInvalidArgumentFailure(), $result->getMessage());
        self::assertNull($this->created);
    }

    /**
     * A launch nobody started by hand, such as Sonarr's at an import, runs a waiting file's
     * Detailed MediaInfo read itself, so the launch reads it first and plans the file from it. A
     * person's launch leaves the read to the run's check, and its plan of a fast-read file is
     * marked, so the run never applies it.
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['sonarr', true])]
    #[\PHPUnit\Framework\Attributes\TestWith(['manual', false])]
    public function testALaunchThatReadsTheDetailItselfPlansFromIt(string $origin, bool $reads): void
    {
        $root = $this->createTemporaryDirectory('fast-plan');
        $path = $root . '/movie.mkv';
        file_put_contents($path, 'video');
        $state = new class {
            public bool $fast = true;
            public int $readsDone = 0;
        };
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findLiveMediaFileByPath')->willReturn(['id' => 1, 'file_path' => $path, 'original_language' => 'en']);
        $mediainfo->method('findRecordByMediaFileId')->willReturnCallback(static function () use ($state): Result {
            return Result::successWithObject(new MediaInfoRecord(
                videoTracks: [new MediaInfoVideo(streamOrder: 0, trackId: 0, uniqueId: '1000', format: 'AVC', default: true)],
                audioTracks: [new MediaInfoAudio(streamOrder: 1, streamKindOrder: 0, trackId: 1, uniqueId: '1001', format: 'DTS', formatCommercialIfAny: $state->fast ? null : 'DTS-HD Master Audio', language: 'en', default: true, forced: false, channels: 8)],
            ));
        });
        $mediainfo->method('fastReadTracks')->willReturnCallback(static function () use ($state): Result {
            return $state->fast
                ? Result::successWithArray(['audio' => [['format' => 'DTS', 'format_commercial_if_any' => '', 'channel_layout' => '', 'service_kind' => '']], 'video' => [], 'unreadable' => false])
                : Result::success('The file holds no fast read.');
        });
        $service = self::createStub(MediaInfoService::class);
        $service->method('bringStoredUpToDate')->willReturn(Result::successWithBool(false));
        $service->method('readDetailed')->willReturnCallback(static function () use ($state): Result {
            $state->fast = false;
            $state->readsDone++;

            return Result::successWithBool(true);
        });
        $logger = new SpyLogger();
        $planner = $this->trackEditLaunchPlanner(self::createStub(MediaFileRepository::class), $logger, $mediainfo, $service);

        $result = $this->handler(self::presets([self::preset(['version' => 2, 'audio' => ['names' => ['mode' => 'language_name']]])]), $planner, $root)
            ->launch(['preset_ids' => [7], 'target_paths' => [$path], 'trigger_source' => $origin, 'origin' => $origin]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($reads ? 1 : 0, $state->readsDone);
        self::assertIsArray($this->created);
        $plan = $this->created['plan'];
        self::assertIsArray($plan);
        $entries = $plan['entries'] ?? null;
        self::assertIsArray($entries);
        $entry = $entries[0] ?? null;
        self::assertIsArray($entry);
        self::assertSame(!$reads, $entry['fast_read'] ?? false, 'Only a plan made from the fast read is marked.');
    }

    private function handler(TaskPresetRepository $presets, ?TrackEditLaunchPlanner $planner = null, string $root = 'D:/Media'): TaskHandler
    {
        $logger = new SpyLogger();
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturn(new TaskDefinition(
            key: TaskKeys::of(EditTracks::class),
            className: EditTracks::class,
            label: 'Edit Tracks',
            description: '',
            canRunParallel: true,
            allowDuplicateWhileRunning: true,
            parallelLimit: 2,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema: [],
            defaultOptions: [],
            planClass: TrackEditPlan::class,
        ));
        $repo = self::createStub(TaskJobRepository::class);
        $repo->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $repo->method('getById')->willReturn(Result::fileNotFoundFailure('The job is not read back here.'));
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('reconcileOrphanedActiveJobs')->willReturn(Result::successWithInt(0));
        $lifecycle->method('createJob')->willReturnCallback(function (array $payload): Result {
            $this->created = $payload;

            return Result::successWithInt(41);
        });
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('hasActiveJobForPath')->willReturn(Result::successWithBool(false));
        $queue->method('hasActiveJobForAnyPath')->willReturn(Result::successWithBool(false));
        $queue->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        $queue->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $queue->method('findQueuedDuplicateJob')->willReturn(Result::successWithInt(0));
        $config = self::createStub(Config::class);
        $config->method('getIntSetting')->willReturn(4);
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishJobQueued')->willReturn(Result::success());
        $mediaFiles = $this->createMock(MediaFileRepository::class);
        $mediaFiles->expects(self::never())->method('findFileById');

        return new TaskHandler(
            $registry,
            $repo,
            $lifecycle,
            $queue,
            $presets,
            self::createStub(TaskWorkerLauncher::class),
            $mediaFiles,
            new ResultHandler($logger),
            $logger,
            $publisher,
            $config,
            self::createStub(QueuedJobGate::class),
            new TaskToolPreflight(ToolAvailabilityFactory::configured()),
            new TaskConnectionPreflight(StubConnectionRegistry::allScanProviders()->providers()),
            TaskFirstScanGateFactory::none(),
            LibraryPathGuardFactory::withRoots([$root]),
            FixedWritePolicy::readAndWrite(),
            new LaunchOptionSanitizer($logger),
            self::createStub(WorkFolderService::class),
            new NoWaitingScans(),
            $planner ?? $this->trackEditLaunchPlanner(self::createStub(MediaFileRepository::class), $logger),
        );
    }

    /** @param list<TaskPreset> $presets */
    private static function presets(array $presets): TaskPresetRepository
    {
        $repository = self::createStub(TaskPresetRepository::class);
        $repository->method('getByIdsOrdered')->willReturn(Result::successWithArray($presets));

        return $repository;
    }

    /** @param array<string, mixed> $recipe */
    private static function preset(array $recipe): TaskPreset
    {
        return new TaskPreset(7, 'Language titles', TaskKeys::of(EditTracks::class), null, ['track_recipe' => $recipe], '2026-01-01 00:00:00', '2026-01-01 00:00:00', null, null);
    }
}
