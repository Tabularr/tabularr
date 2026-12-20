<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\SessionMembers;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Models\MediaFile;
use App\Library\Services\WorkFolderService;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\QueuedJobGate;
use App\Tasks\Execution\Support\StoppedRunEvent;
use App\Tasks\Execution\TaskConnectionPreflight;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskLifecycleService;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskToolPreflight;
use App\Tasks\Execution\TaskWorkerLauncher;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Plans\AcceptStagedOutputPlan;
use App\Tasks\Plans\TrackEditPlan;
use App\Tasks\TrackEdit\TrackEditLaunchPlanner;
use App\Tasks\TrackEdit\TrackSourceMatcher;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Manage\AcceptStagedOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\BuildsStoppedRunLogs;
use Tests\Support\Tasks\BuildsTrackEditLaunchPlanners;
use Tests\Support\Tasks\NoWaitingScans;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolAvailabilityFactory;

/** Exercises saved track-edit plans through the real launch validator and job creation. */
final class TaskLifecycleTrackRetryTest extends TestCase
{
    use BuildsStoppedRunLogs;
    use BuildsTrackEditLaunchPlanners;
    use CreatesTemporaryDirectories;
    use \Tests\Support\AssertsResults;

    /** @var array<string, mixed> */
    private array $queued = [];
    private SpyLogger $logger;

    /** @return array<string, array{bool}> */
    public static function relaunchModes(): array
    {
        return ['retry' => [true], 'run for real' => [false]];
    }

    #[DataProvider('relaunchModes')]
    public function testRelaunchRestoresTheSavedPlanWithoutRereadingPresets(bool $retry): void
    {
        $job = $this->job();
        $service = $this->service($job);
        $result = $retry ? $service->retry(29757) : $service->runForReal(29757);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($job->plan(), $this->queued['plan']);
        self::assertSame($job->targetPaths, $this->queued['target_paths']);
        self::assertIsArray($this->queued['options']);
        self::assertSame($retry, $this->queued['options']['dry_run']);
        self::assertSame(false, $this->queued['options']['update_version_tag']);
        self::assertSame([], $this->queued['preset_snapshots']);
        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning));
    }

    public function testFailedRetryKeepsOnlyFailedEntriesAndTheirTrackEdits(): void
    {
        $job = $this->job();
        $result = $this->service($job, ['D:/Media/b.mkv'])->retryFailedFiles(29757);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['D:/Media/b.mkv'], $this->queued['target_paths']);
        $entries = $job->plan()['entries'];
        self::assertIsArray($entries);
        self::assertSame(['version' => 2, 'entries' => [$entries[1]]], $this->queued['plan']);
        $payload = $result->getValue();
        self::assertIsArray($payload);
        self::assertSame(1, $payload['retried_files']);
        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning));
    }

    public function testSelectedRetryPreservesPlanOrderAndAcceptsEquivalentPathSeparators(): void
    {
        $job = $this->job();
        $result = $this->service($job, ['D:\\Media\\b.mkv', 'D:/Media/a.mkv'], [102, 101])
            ->retryFailedFiles(29757, [102, 101]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($job->plan(), $this->queued['plan']);
        $payload = $result->getValue();
        self::assertIsArray($payload);
        self::assertSame(2, $payload['retried_files']);
    }

    public function testFailedPathOutsideTheSavedPlanDoesNotQueueAPartialRetry(): void
    {
        $result = $this->service($this->job(), ['D:/Media/b.mkv', 'D:/Media/other.mkv'])
            ->retryFailedFiles(29757);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame([], $this->queued);
    }

    public function testNoFailedFilesReturnsNoOpWithoutCreatingAJob(): void
    {
        $result = $this->service($this->job())->retryFailedFiles(29757);

        self::assertTrue($result->isNoOp());
        self::assertFalse($result->isDryRunNoOp());
        self::assertSame([], $this->queued);
    }

    public function testMalformedSavedPlanDoesNotCreateAJob(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 29757,
            'task_key' => TaskKeys::of(EditTracks::class),
            'plan_json' => '{"version":2,"entries":["invalid"]}',
        ]));
        $result = $this->service($job, ['D:/Media/b.mkv'])->retryFailedFiles(29757);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame([], $this->queued);
    }

    private function job(): TaskJob
    {
        $entries = [];
        foreach (['a', 'b'] as $index => $name) {
            $entries[] = [
                'media_file_id' => 101 + $index,
                'path' => 'D:/Media/' . $name . '.mkv',
                'container' => 'mkv',
                'tracks' => [[
                    'source_stream_order' => 0,
                    'uid' => '123',
                    'stream_kind' => 'video',
                    'language_edit' => null,
                    'title_edit' => ['operation' => 'set', 'value' => $name],
                    'flags' => ['forced' => $index === 0 ? 'off' : 'on'],
                ]],
                'source' => [['source_stream_order' => 0, 'uid' => '123', 'stream_kind' => 'video', 'language' => '', 'title' => '']],
            ];
        }
        return self::assertSucceeded(TaskJob::fromRow([
            'id' => 29757,
            'task_key' => TaskKeys::of(EditTracks::class),
            'status' => 'completed_with_errors',
            'target_paths_json' => json_encode(['D:/Media/a.mkv', 'D:/Media/b.mkv']),
            'options_json' => json_encode(['dry_run' => true, 'update_version_tag' => false, 'track_recipes' => [['version' => 2]]]),
            'plan_json' => json_encode(['version' => 2, 'entries' => $entries]),
        ]));
    }

    /**
     * @param list<string> $failedPaths
     * @param list<int> $selectedIds
     * @param class-string $planClass
     */
    private function service(TaskJob $job, array $failedPaths = [], array $selectedIds = [], bool $deferred = false, string $planClass = TrackEditPlan::class, ?string $pathsMethod = null, ?TrackEditLaunchPlanner $planner = null, string $root = 'D:/Media'): TaskLifecycleService
    {
        $this->logger = new SpyLogger();
        $handler = new ResultHandler($this->logger);
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturn(new TaskDefinition(
            key: TaskKeys::of(EditTracks::class),
            className: 'App\\Tasks\\User\\Convert\\EditTracks',
            label: 'Edit Tracks',
            description: '',
            canRunParallel: true,
            allowDuplicateWhileRunning: true,
            parallelLimit: 2,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema: [],
            defaultOptions: [],
            planClass: $planClass,
        ));
        $repo = self::createStub(TaskJobRepository::class);
        $repo->method('getById')->willReturn(Result::successWithObject($job));
        $repo->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $repo->method('setReviewed')->willReturn(Result::successWithInt(0));
        $repo->method('realRunIdsOf')->willReturn(Result::successWithArray([]));
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('reconcileOrphanedActiveJobs')->willReturn(Result::successWithInt(0));
        $lifecycle->method('createJob')->willReturnCallback($this->recordQueuedJob(...));
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('hasActiveJobForPath')->willReturn(Result::successWithBool(false));
        $queue->method('hasActiveJobForAnyPath')->willReturn(Result::successWithBool(false));
        $queue->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        $queue->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $gate = self::createStub(QueuedJobGate::class);
        $gate->method('allTaskKeys')->willReturn([TaskKeys::of(EditTracks::class)]);
        $gate->method('claimNextEligible')->willReturn(null);
        $config = self::createStub(Config::class);
        $config->method('getIntSetting')->willReturn(4);
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishJobQueued')->willReturn(Result::success());
        $presets = $this->createMock(TaskPresetRepository::class);
        $presets->expects($this->never())->method('getByIdsOrdered');
        $taskHandler = new TaskHandler(
            $registry,
            $repo,
            $lifecycle,
            $queue,
            $presets,
            self::createStub(TaskWorkerLauncher::class),
            self::createStub(MediaFileRepository::class),
            $handler,
            $this->logger,
            $publisher,
            $config,
            $gate,
            new TaskToolPreflight(ToolAvailabilityFactory::configured()),
            new TaskConnectionPreflight(StubConnectionRegistry::allScanProviders()->providers()),
            TaskFirstScanGateFactory::none(),
            LibraryPathGuardFactory::withRoots([$root]),
            FixedWritePolicy::readAndWrite(),
            new LaunchOptionSanitizer($this->logger),
            self::createStub(WorkFolderService::class),
            new NoWaitingScans(),
        );
        $history = self::createStub(TaskFileHistoryRepository::class);
        $history->method($pathsMethod ?? ($deferred ? 'getDeferredFilePathsForJob' : 'getFailedFilePathsForJob'))->willReturnCallback(
            static function (int $id, array $ids) use ($failedPaths, $selectedIds): Result {
                self::assertSame(29757, $id);
                self::assertSame($selectedIds, $ids);
                return Result::successWithArray($failedPaths);
            },
        );
        return new TaskLifecycleService($taskHandler, $repo, $lifecycle, $publisher, $handler, $this->logger, $history, new SessionMembers(), new TaskRegistry(), self::stoppedRunLog(), self::createStub(StoppedRunEvent::class), self::noProviderLaneStates(), $planner);
    }

    /**
     * Records the new job without spawning a worker.
     * @param array<string, mixed> $payload
     * @return Result<int>
     */
    private function recordQueuedJob(array $payload): Result
    {
        $this->queued = $payload;
        return Result::successWithInt(30000);
    }

    public function testDeferredRetrySubsetsTheSavedTrackPlanAndKeepsItsOrigin(): void
    {
        $job = $this->job();
        $result = $this->service($job, ['D:/Media/b.mkv'], deferred: true)->retryDeferredFiles(29757);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['D:/Media/b.mkv'], $this->queued['target_paths']);
        self::assertSame(29757, $this->queued['retry_of_job_id']);
        $entries = $job->plan()['entries'];
        self::assertIsArray($entries);
        self::assertSame(['version' => 2, 'entries' => [$entries[1]]], $this->queued['plan']);
        $payload = $result->getValue();
        self::assertIsArray($payload);
        self::assertSame(1, $payload['retried_files']);
    }

    /**
     * Read Detailed MediaInfo and Run Again runs the task again on the files that wait for their
     * Detailed MediaInfo, as a person's run whose origin says it reads that MediaInfo first.
     */
    public function testReadDetailedMediaInfoAndRunAgainRunsTheWaitingFilesAsARunThatReadsThemFirst(): void
    {
        $job = $this->job();
        $result = $this->service($job, ['D:/Media/b.mkv'], pathsMethod: 'getDetailedMediaInfoWaitPathsForJob')->readDetailedMediaInfoAndRetry(29757);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['D:/Media/b.mkv'], $this->queued['target_paths']);
        self::assertSame(29757, $this->queued['retry_of_job_id']);
        self::assertSame(TaskLifecycleService::READ_DETAILED_AND_RETRY, $this->queued['origin']);
        self::assertSame(TaskLifecycleService::READ_DETAILED_AND_RETRY, $this->queued['trigger_source']);
        $payload = $result->getValue();
        self::assertIsArray($payload);
        self::assertSame(1, $payload['retried_files']);
        self::assertTrue($payload['reads_detailed_mediainfo']);
    }

    public function testNoFileThatWaitsForDetailedMediaInfoCreatesNoRun(): void
    {
        $result = $this->service($this->job(), pathsMethod: 'getDetailedMediaInfoWaitPathsForJob')->readDetailedMediaInfoAndRetry(29757);

        self::assertTrue($result->isNoOp());
        self::assertSame(NameMark::fromStars('Task #29757 has no files that wait for their *Detailed MediaInfo*.'), $result->getMessage());
        self::assertSame([], $this->queued);
    }

    /** A file Accept deferred, as one part of a join that was playing, is retried with its own staged row. */
    public function testADeferredAcceptKeepsItsPlanEntry(): void
    {
        $entries = [
            ['media_file_id' => 101, 'path' => 'D:/Media/a.mkv', 'staged_id' => 3],
            ['media_file_id' => 102, 'path' => 'D:/Media/b.mkv', 'staged_id' => 4],
        ];
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 29757,
            'task_key' => TaskKeys::of(AcceptStagedOutput::class),
            'plan_json' => json_encode(['version' => 1, 'staging_job_id' => 12, 'entries' => $entries]),
        ]));

        $result = $this->service($job, ['D:/Media/b.mkv'], deferred: true, planClass: AcceptStagedOutputPlan::class)->retryDeferredFiles(29757);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['version' => 1, 'staging_job_id' => 12, 'entries' => [$entries[1]]], $this->queued['plan']);
        self::assertSame(['D:/Media/b.mkv'], $this->queued['target_paths']);
    }

    /** The staged row names the original by its path, so a renamed original is refused. */
    public function testAFileRenamedSinceThePlanIsNotRetried(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 29757,
            'task_key' => TaskKeys::of(AcceptStagedOutput::class),
            'plan_json' => json_encode(['version' => 1, 'staging_job_id' => 12, 'entries' => [['media_file_id' => 101, 'path' => 'D:/Media/a.mkv', 'staged_id' => 3]]]),
        ]));

        $result = $this->service($job, ['D:/Media/renamed.mkv'], planClass: AcceptStagedOutputPlan::class)->retryFailedFiles(29757);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame('The files no longer match the plan of task #29757, so they cannot be retried.', $result->getMessage());
        self::assertSame([], $this->queued);
    }

    public function testNoDeferredFilesCreatesNoRetry(): void
    {
        $result = $this->service($this->job(), deferred: true)->retryDeferredFiles(29757);
        self::assertTrue($result->isNoOp());
        self::assertFalse($result->isDryRunNoOp());
        self::assertSame([], $this->queued);
    }

    /** A run of before the source tracks is repeated by no way, because nothing says which track its file gained. */
    #[DataProvider('relaunchModes')]
    public function testAPlanWithoutItsSourceTracksIsNotRunAgain(bool $retry): void
    {
        $plan = $this->job()->plan();
        $entries = [];
        foreach (is_array($plan['entries']) ? $plan['entries'] : [] as $entry) {
            self::assertIsArray($entry);
            unset($entry['source']);
            $entries[] = $entry;
        }
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 29757,
            'task_key' => TaskKeys::of(EditTracks::class),
            'status' => 'completed_with_errors',
            'target_paths_json' => json_encode(['D:/Media/a.mkv', 'D:/Media/b.mkv']),
            'options_json' => json_encode(['dry_run' => true]),
            'plan_json' => json_encode(['version' => 2, 'entries' => $entries]),
        ]));

        $result = $retry ? $this->service($job)->retry(29757) : $this->service($job)->runForReal(29757);
        $failed = $this->service($job, ['D:/Media/b.mkv'])->retryFailedFiles(29757);
        $deferred = $this->service($job, ['D:/Media/b.mkv'], deferred: true)->retryDeferredFiles(29757);

        self::assertTrue($result->isFailure());
        self::assertTrue($failed->isFailure());
        self::assertTrue($deferred->isFailure());
        self::assertSame(array_fill(0, 3, TrackSourceMatcher::NO_SOURCE), [$result->getMessage(), $failed->getMessage(), $deferred->getMessage()]);
        self::assertSame([], $this->queued);
    }

    /**
     * A saved entry the launch planned from a fast MediaInfo read is never applied, because it can
     * name the wrong track, so Read Detailed MediaInfo and Run Again plans the file again from the
     * job's recipes once it has read the file's Detailed MediaInfo, and the new plan keeps the
     * DTS-HD Master Audio track a fast read stored as plain DTS.
     */
    public function testReadDetailedMediaInfoAndRunAgainPlansAFastReadEntryAgainFromTheDetailedRead(): void
    {
        $root = $this->createTemporaryDirectory('retry-fast-read');
        $path = $root . '/movie.mkv';
        touch($path);
        $recipe = ['version' => 2, 'custom_rules' => [[
            'id' => '0badc0de-0000-4000-8000-000000000012', 'enabled' => true, 'timing' => 'before',
            'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [
                ['kind' => 'condition', 'field' => 'stream_kind', 'operator' => 'equals', 'value' => 'audio'],
                ['kind' => 'condition', 'field' => 'format', 'operator' => 'not_contains', 'value' => 'DTS-HD'],
            ]],
            'edits' => ['disposition' => 'remove', 'language' => ['operation' => 'leave'], 'base_title' => ['operation' => 'leave'], 'title_transforms' => [], 'flags' => []],
        ]]];
        $entry = [
            'media_file_id' => 101,
            'path' => $path,
            'container' => 'mkv',
            'tracks' => [
                ['source_stream_order' => 0, 'uid' => '1000', 'stream_kind' => 'video', 'language_edit' => null, 'title_edit' => ['operation' => 'leave'], 'flags' => []],
                ['source_stream_order' => 2, 'uid' => '1002', 'stream_kind' => 'audio', 'language_edit' => null, 'title_edit' => ['operation' => 'leave'], 'flags' => []],
            ],
            'source' => [
                ['source_stream_order' => 0, 'uid' => '1000', 'stream_kind' => 'video', 'language' => '', 'title' => ''],
                ['source_stream_order' => 1, 'uid' => '1001', 'stream_kind' => 'audio', 'language' => 'en', 'title' => ''],
                ['source_stream_order' => 2, 'uid' => '1002', 'stream_kind' => 'audio', 'language' => 'en', 'title' => ''],
            ],
            'fast_read' => true,
        ];
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 29757,
            'task_key' => TaskKeys::of(EditTracks::class),
            'status' => 'completed',
            'target_paths_json' => json_encode([$path]),
            'options_json' => json_encode(['track_recipes' => [$recipe]]),
            'plan_json' => json_encode(['version' => 2, 'entries' => [$entry]]),
        ]));
        $state = new class {
            public bool $fastStored = true;
        };
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')->willReturnCallback(static function () use ($state): Result {
            return Result::successWithObject(new MediaInfoRecord(
                videoTracks: [new MediaInfoVideo(streamOrder: 0, trackId: 0, uniqueId: '1000', format: 'AVC', default: true)],
                audioTracks: [
                    new MediaInfoAudio(streamOrder: 1, streamKindOrder: 0, trackId: 1, uniqueId: '1001', format: 'DTS', formatCommercialIfAny: $state->fastStored ? null : 'DTS-HD Master Audio', language: 'en', default: true, forced: false, channels: 8),
                    new MediaInfoAudio(streamOrder: 2, streamKindOrder: 1, trackId: 2, uniqueId: '1002', format: 'AC-3', formatCommercialIfAny: 'Dolby Digital', language: 'en', default: false, forced: false, channels: 6),
                ],
            ));
        });
        $mediainfo->method('fastReadTracks')->willReturnCallback(static function () use ($state): Result {
            return $state->fastStored
                ? Result::successWithArray(['audio' => [['format' => 'DTS', 'format_commercial_if_any' => '', 'channel_layout' => '', 'service_kind' => '']], 'video' => [], 'unreadable' => false])
                : Result::success('The file holds no fast read.');
        });
        $service = self::createStub(MediaInfoService::class);
        $service->method('bringStoredUpToDate')->willReturn(Result::successWithBool(false));
        $service->method('readDetailed')->willReturnCallback(static function () use ($state): Result {
            $state->fastStored = false;

            return Result::successWithBool(true);
        });
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturnCallback(FileLookup::answering(static fn(int $id): ?MediaFile => $id === 101
            ? new MediaFile(101, 10, 1, $path, 'movie.mkv', 'mkv', 1, null, 1, null, null, '2026-01-01 00:00:00', 'en')
            : null));
        $planner = $this->trackEditLaunchPlanner($mediaFiles, new SpyLogger(), $mediainfo, $service);

        $result = $this->service($job, [$path], pathsMethod: 'getDetailedMediaInfoWaitPathsForJob', planner: $planner, root: $root)->readDetailedMediaInfoAndRetry(29757);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $plan = $this->queued['plan'];
        self::assertIsArray($plan);
        $entries = $plan['entries'] ?? null;
        self::assertIsArray($entries);
        $planned = $entries[0] ?? null;
        self::assertIsArray($planned);
        self::assertArrayNotHasKey('fast_read', $planned);
        self::assertSame([0, 1], self::sourceStreamOrders($planned));
    }

    /**
     * The source stream order of each track a plan entry keeps.
     *
     * @param array<array-key, mixed> $entry
     * @return list<int>
     */
    private static function sourceStreamOrders(array $entry): array
    {
        $tracks = $entry['tracks'] ?? null;
        self::assertIsArray($tracks);
        $orders = [];
        foreach ($tracks as $track) {
            self::assertIsArray($track);
            $orders[] = Cast::toInt($track['source_stream_order'] ?? null);
        }

        return $orders;
    }
}
