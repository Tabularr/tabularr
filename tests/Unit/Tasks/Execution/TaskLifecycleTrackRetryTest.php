<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\SessionMembers;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Services\WorkFolderService;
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
use App\Tasks\TrackEdit\TrackSourceMatcher;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Manage\AcceptStagedOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\BuildsStoppedRunLogs;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\ToolAvailabilityFactory;

/** Exercises saved track-edit plans through the real launch validator and job creation. */
final class TaskLifecycleTrackRetryTest extends TestCase
{
    use BuildsStoppedRunLogs;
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
        self::assertSame($job->plan, $this->queued['plan']);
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
        $entries = $job->plan['entries'];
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
        self::assertSame($job->plan, $this->queued['plan']);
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
    private function service(TaskJob $job, array $failedPaths = [], array $selectedIds = [], bool $deferred = false, string $planClass = TrackEditPlan::class, ?string $pathsMethod = null): TaskLifecycleService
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
            LibraryPathGuardFactory::withRoots(['D:/Media']),
            FixedWritePolicy::readAndWrite(),
            new LaunchOptionSanitizer($this->logger),
            self::createStub(WorkFolderService::class),
        );
        $history = self::createStub(TaskFileHistoryRepository::class);
        $history->method($pathsMethod ?? ($deferred ? 'getDeferredFilePathsForJob' : 'getFailedFilePathsForJob'))->willReturnCallback(
            static function (int $id, array $ids) use ($failedPaths, $selectedIds): Result {
                self::assertSame(29757, $id);
                self::assertSame($selectedIds, $ids);
                return Result::successWithArray($failedPaths);
            },
        );
        return new TaskLifecycleService($taskHandler, $repo, $lifecycle, $publisher, $handler, $this->logger, $history, new SessionMembers(), new TaskRegistry(), self::stoppedRunLog(), self::createStub(StoppedRunEvent::class), self::noProviderLaneStates());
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
        $entries = $job->plan['entries'];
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
        self::assertSame('Task #29757 has no files that wait for their Detailed MediaInfo.', $result->getMessage());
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
        $plan = $this->job()->plan;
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
}
