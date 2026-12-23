<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Batch\Processors;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\WritePolicy;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\FileUse\FileUseInspector;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\FilmDiscTrees;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Services\LiveFileRegistrar;
use App\MediaInfo\Services\FilterEvaluator;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Processors\BatchItemProcessorFactory;
use App\Tasks\Batch\Processors\GroupCompletionTracker;
use App\Tasks\Batch\Processors\OutputFileReconciler;
use App\Tasks\Batch\Progress\DeferredResolutionBuffer;
use App\Tasks\Batch\Progress\NullBatchProgressListener;
use App\Tasks\Batch\Progress\TaskRowMutationDispatcher;
use App\Tasks\Execution\History\TaskRunHistory;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskPacing;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Logging\BatchLogPresenter;
use App\Tasks\Logging\TaskLogRepository;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\Staging\StagedOutputHolder;
use App\Tasks\Staging\StagingSkips;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Manage\MoveFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;
use Tests\Support\TitleTagPolicyFixture;

/** Pins task identity, shared dependencies and per-job sinks built by the item factory. */
final class BatchItemProcessorFactoryTest extends TestCase
{
    use CreatesMigratedJobDatabase;

    private BatchItemProcessorFactory $factory;
    private SettableMonotonicClock $clock;

    protected function setUp(): void
    {
        $this->createJobDatabase();
        $runners = new SqliteRunnerFactory();
        $queue = new TaskQueueRepository($this->library, $runners, $this->logger, new TaskRegistry(), resultHandler: new \App\Core\Utils\ResultHandler($this->logger), sameFile: new \App\Core\Files\SameFileOnDisk(null));
        $lifecycle = new TaskJobLifecycleRepository(new \App\Core\Utils\SystemMonotonicClock(), $this->library, $runners, $this->logger, $queue, new \App\Tasks\Execution\History\JobListedFileRepository($this->library, $runners, $this->logger), self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class), \Tests\Support\Tasks\StoppedRunLogs::inDirectory(), self::createStub(\App\Tasks\Execution\Support\StoppedRunEvent::class), self::createStub(\App\Tasks\Execution\Support\ClosingRunUpdate::class), self::createStub(\App\Tasks\Jobs\UnfinishedFirstScans::class));
        $options = RunOptionsFactory::with();
        $logger = new Logger(LogThreshold::Silent, LogThreshold::Silent, new LogClock(self::createStub(Config::class)), 'test', 0, new ConsoleSink($options, false));
        $handler = new ResultHandler($logger);
        $state = new ProcessState();
        $this->clock = new SettableMonotonicClock();
        $this->factory = new BatchItemProcessorFactory(
            $this->clock,
            $options,
            $logger,
            self::createStub(TaskRunFileFactory::class),
            self::createStub(TaskRunHistory::class),
            self::createStub(TitlePathResolver::class),
            self::createStub(FilterEvaluator::class),
            new FileUseInspector([]),
            self::createStub(LiveFileRegistrar::class),
            self::createStub(MediaFileScopeRepository::class),
            self::createStub(TaskLogRepository::class),
            $lifecycle,
            $queue,
            $state,
            self::createStub(OutputFileReconciler::class),
            new TaskRowMutationDispatcher(self::createStub(MercurePublisher::class), $handler),
            self::createStub(\App\Tasks\Batch\Progress\TaskFileChangeNotifier::class),
            $handler,
            new TaskResultRepository($this->library, $runners, $logger, new \App\Tasks\Execution\History\JobListedFileRepository($this->library, $runners, $logger)),
            new BatchLogPresenter($logger, $state),
            new TaskLogCapture(),
            self::createStub(WritePolicy::class),
            self::createStub(StagedOutputHolder::class),
            self::createStub(StagingSkips::class),
            new FilmDiscTrees(self::createStub(MediaTypeClassifier::class), new FilmFileRoleParser()),
            TitleTagPolicyFixture::unprotected(),
            new TaskDeadline(new SettableMonotonicClock()),
            self::createStub(TaskPacing::class),
            self::createStub(\App\Tasks\SubtitleChecks\TaskSubtitleCheckFollower::class),
            self::createStub(\App\Tasks\SubtitleChecks\TaskTrackCheckFollower::class),
            self::createStub(\App\Tasks\Batch\DetailedMediaInfoCheck::class),
            new \App\Tasks\Execution\Support\StaleTargetResolver(self::createStub(\App\Library\Files\MediaFileRepository::class), self::createStub(\App\Library\Files\MediaFileEventRepository::class), $queue, self::createStub(\App\Library\TitleHistory\TitleHistoryRepository::class), $logger, $handler),
            self::createStub(\App\Config\Registry\LibraryRegistry::class),
            self::createStub(\App\Library\Exclusions\ScanExclusionPolicyFactory::class),
            new \App\Tasks\Plans\TaskPlanRegistry(),
            self::createStub(\App\Library\Files\TrashedWithMoves::class),
            new \App\Tasks\Batch\Progress\RunStopWrites(self::createStub(\App\Core\Logging\LoggerInterface::class), self::createStub(\App\Core\Database\MainConnection::class)),
            new \App\MediaProcessing\Pipeline\Services\LostDolbyVisionRecords(),
        );
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    /** @return iterable<string, array{class-string<ProcessorInterface>}> */
    public static function userTasks(): iterable
    {
        foreach ((new TaskRegistry())->all() as $definition) {
            if (is_a($definition->getClassName(), ProcessorInterface::class, true)) {
                yield $definition->handle() => [$definition->getClassName()];
            }
        }
    }

    /** @param class-string<ProcessorInterface> $taskClass */
    #[DataProvider('userTasks')]
    public function testEveryBatchTaskKeepsItsSuppliedProcessorAndRunDependencies(string $taskClass): void
    {
        // The factory carries task identity without invoking the task or its dependencies.
        $task = (new \ReflectionClass($taskClass))->newInstanceWithoutConstructor();
        $groups = self::createStub(GroupCompletionTracker::class);
        $listener = new NullBatchProgressListener();
        $first = $this->factory->create($task, $groups, $listener, 1);
        $second = $this->factory->create($task, $groups, $listener, 1);
        $expected = ['processorInterface' => $task, 'groupTracker' => $groups, 'progressListener' => $listener, 'jobId' => 1];
        foreach (['runOptions', 'logger', 'taskRunFileFactory', 'taskRunHistory', 'titlePathResolver', 'filterEvaluator', 'fileUseInspector', 'liveFileRegistrar', 'mediaFileScopeRepository', 'taskLogRepository', 'taskJobLifecycleRepository', 'processState', 'outputFileReconciler', 'rowMutationDispatcher', 'fileChangeNotifier', 'resultHandler', 'presenter', 'taskLogCapture', 'writePolicy', 'stagedOutputHolder', 'stagingSkips', 'filmDiscTrees', 'deadline', 'pacing'] as $name) {
            $expected[$name] = $this->property($this->factory, $name);
        }
        $actual = [];
        foreach (array_keys($expected) as $name) {
            $actual[$name] = $this->property($first, $name);
        }
        $buffer = $this->property($first, 'deferredResolutionBuffer');
        if (!$buffer instanceof DeferredResolutionBuffer) {
            self::fail('Each run has a deferred resolution buffer.');
        }
        $clock = $this->property($buffer, 'clock');
        if (!$clock instanceof \Closure) {
            self::fail('The deferred buffer has a clock.');
        }
        $now = $this->clock->now();
        $clockValue = $clock();
        self::assertSame([$expected, true, true, true, true, SettingsRegistry::TASK_DEFERRED_FLUSH_MAX_ITEMS, SettingsRegistry::TASK_DEFERRED_FLUSH_MAX_AGE_SECONDS, true], [
            $actual, $first !== $second,
            $this->property($first, 'fileMutationClaim') !== $this->property($second, 'fileMutationClaim'),
            $this->property($first, 'resultRecorder') !== $this->property($second, 'resultRecorder'),
            $buffer !== $this->property($second, 'deferredResolutionBuffer'),
            $this->property($buffer, 'maxItems'), $this->property($buffer, 'maxAgeSeconds'), $clockValue >= $now && $clockValue <= $this->clock->now(),
        ]);
    }

    public function testEachRunReadsWhetherItsTaskLeavesDiscTreesWhole(): void
    {
        $groups = self::createStub(GroupCompletionTracker::class);
        $listener = new NullBatchProgressListener();
        $runs = [];
        foreach ([ConvertToMkv::class, MoveFiles::class] as $taskClass) {
            $task = (new \ReflectionClass($taskClass))->newInstanceWithoutConstructor();
            $runs[] = $this->property($this->factory->create($task, $groups, $listener, 1), 'leavesDiscTreesWhole');
        }
        $runs[] = $this->property($this->factory->create(self::createStub(ProcessorInterface::class), $groups, $listener, 1), 'leavesDiscTreesWhole');

        self::assertSame([true, false, false], $runs);
    }

    /** @return iterable<string, array{int}> */
    public static function joblessRuns(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
    }

    #[DataProvider('joblessRuns')]
    public function testJoblessRunsHaveNoClaimOrResultSink(int $jobId): void
    {
        $item = $this->factory->create(self::createStub(ProcessorInterface::class), self::createStub(GroupCompletionTracker::class), new NullBatchProgressListener(), $jobId);
        $this->db->exec("INSERT INTO runtime.job_data_groups (job_id, group_key, data_json) VALUES (1, 'keep', '{}')");
        $item->clearPriorResults();
        self::assertSame([null, null, null, 1, true], [
            $this->factory->fileMutationClaim($jobId), $this->property($item, 'fileMutationClaim'), $this->property($item, 'resultRecorder'),
            $this->db->querySingle('SELECT COUNT(*) FROM runtime.job_data_groups'), is_object($this->property($item, 'deferredResolutionBuffer')),
        ]);
    }

    public function testClaimsAndResultClearingUseTheRunJobOnly(): void
    {
        $this->db->exec('INSERT INTO runtime.job_listed_files (job_id, seq, media_file_id) VALUES (1, 1, 10), (2, 1, 10)');
        $this->db->exec("INSERT INTO runtime.job_data_groups (job_id, group_key, data_json) VALUES (1, 'clear', '{}'), (2, 'keep', '{}')");
        $item = $this->factory->create(self::createStub(ProcessorInterface::class), self::createStub(GroupCompletionTracker::class), new NullBatchProgressListener(), 1);
        $item->clearPriorResults();
        $claim = $this->factory->fileMutationClaim(1);
        $result = $claim?->acquire(10, null, 0);
        $claimed = $this->db->querySingle('SELECT state FROM runtime.job_listed_files WHERE job_id = 1');
        $claim?->release(10, null);
        // A claim marks the file processing in this run alone, and its release queues it again.
        self::assertSame([true, 1, 0, 0, 2], [
            $result?->isSuccess(), $claimed,
            $this->db->querySingle('SELECT state FROM runtime.job_listed_files WHERE job_id = 1'),
            $this->db->querySingle('SELECT state FROM runtime.job_listed_files WHERE job_id = 2'),
            $this->db->querySingle('SELECT job_id FROM runtime.job_data_groups'),
        ]);
    }

    /** Reads the constructor wiring that defines the factory's returned processor. */
    private function property(object $object, string $name): mixed
    {
        return (new ReflectionProperty($object, $name))->getValue($object);
    }
}
