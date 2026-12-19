<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Services\WorkFolderService;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\QueuedJobGate;
use App\Tasks\Execution\TaskConnectionPreflight;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskToolPreflight;
use App\Tasks\Execution\TaskWorkerLauncher;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\System\UpdateLibraryStatisticsSystemTask;
use App\Tasks\User\Convert\CleanTrackTitles;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\NoWaitingScans;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\ToolAvailabilityFactory;

/**
 * A launch's `run_all`, which an API call or a script trigger sends as runAll, reaches the
 * job only for a task that reads its scope from it, and names the run's scope.
 */
#[AllowMockObjectsWithoutExpectations]
final class TaskHandlerRunAllTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    /** @var array<string, mixed>|null the payload the job row was created from */
    private ?array $createdJob = null;

    /** @return array<string, array{string, bool, bool}> */
    public static function launches(): array
    {
        return [
            'a batch task with runAll' => [TaskKeys::of(CleanTrackTitles::class), true, true],
            'a batch task without it' => [TaskKeys::of(CleanTrackTitles::class), false, false],
            'the scan family, which declares run_all' => [TaskKeys::scan('scan'), true, true],
            'a report, which finds its own work' => [TaskKeys::of(UpdateLibraryStatisticsSystemTask::class), true, false],
        ];
    }

    #[DataProvider('launches')]
    public function testRunAllLandsOnTheJobOfATaskThatReadsItsScopeFromIt(string $taskKey, bool $runAll, bool $recorded): void
    {
        $result = $this->handler()->launch(['task_key' => $taskKey, 'run_all' => $runAll, 'trigger_source' => 'script']);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertIsArray($this->createdJob);
        $options = (array) ($this->createdJob['options'] ?? []);
        self::assertSame($recorded, ($options['run_all'] ?? false) === true);
        self::assertSame([], $this->createdJob['target_paths'] ?? null);
        self::assertSame($recorded ? 'All libraries' : '', $this->createdJob['target_summary'] ?? null);
        self::assertFalse($this->createdJob['writer_handover'] ?? null);
    }

    /** A Run Again's launch lands on the job as Run Again, which a file retry and a launch of its own never do. */
    public function testARunAgainLandsOnTheJobOfARetryOnly(): void
    {
        foreach ([[['retry_of_job_id' => 7, 'run_again' => true], true], [['retry_of_job_id' => 7], false], [['run_again' => true], false]] as [$input, $ranAgain]) {
            $this->createdJob = null;
            $result = $this->handler()->launch(['task_key' => TaskKeys::of(CleanTrackTitles::class), 'run_all' => true, 'trigger_source' => 'manual'] + $input);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertIsArray($this->createdJob);
            $options = (array) ($this->createdJob['options'] ?? []);
            self::assertSame($ranAgain, ($options[TaskJob::RUN_AGAIN_OPTION] ?? false) === true, json_encode($input, JSON_THROW_ON_ERROR));
        }
    }

    /** @return array<string, array{string}> */
    public static function tasksThatTakeFilesOut(): array
    {
        return [
            'Move to Trash' => [TaskKeys::of(\App\Tasks\User\Manage\MoveToTrash::class)],
            'Delete Title' => [TaskKeys::of(\App\Tasks\User\Manage\DeleteTitle::class)],
        ];
    }

    /**
     * A task that takes files out of the library refuses a library folder, because it holds
     * every title of a library, so it refuses a run over every library too.
     */
    #[DataProvider('tasksThatTakeFilesOut')]
    public function testATaskThatTakesFilesOutRefusesARunOverEveryLibrary(string $taskKey): void
    {
        $result = $this->handler()->launch(['task_key' => $taskKey, 'run_all' => true, 'trigger_source' => 'external']);

        self::assertTrue($result->isInvalidArgumentFailure(), $result->getMessage());
        self::assertStringContainsString('every library', $result->getMessage());
        self::assertNull($this->createdJob);
    }

    /**
     * Remove Release Leftover Files takes out only the leftovers it finds among the files it is
     * given, so a run over every library and a run on a library's folder are what it is for.
     */
    public function testATaskThatRemovesOnlyWhatItFindsRunsOverEveryLibraryAndOnALibraryFolder(): void
    {
        $taskKey = TaskKeys::of(\App\Tasks\User\Manage\RemoveReleaseLeftoverFiles::class);

        $everyLibrary = $this->handler()->launch(['task_key' => $taskKey, 'run_all' => true, 'trigger_source' => 'external']);
        self::assertTrue($everyLibrary->isSuccess(), $everyLibrary->getMessage());

        $registry = new TaskRegistry();
        self::assertFalse($registry->get($taskKey)?->refusesWholeLibraries());
        self::assertTrue($registry->get($taskKey)->removesFiles(), 'The Block Move to Trash safety policy still refuses it.');
        self::assertTrue($registry->get(TaskKeys::of(\App\Tasks\User\Manage\MoveToTrash::class))?->refusesWholeLibraries());
    }

    private function handler(): TaskHandler
    {
        $registry = new TaskRegistry();
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $jobs->method('getById')->willReturn(Result::successWithObject(self::assertSucceeded(TaskJob::fromRow([
            'id' => 900, 'task_key' => TaskKeys::of(CleanTrackTitles::class), 'status' => 'queued', 'target_paths_json' => '[]',
        ]))));
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('reconcileOrphanedActiveJobs')->willReturn(Result::successWithInt(0));
        $lifecycle->method('createJob')->willReturnCallback(function (array $payload): Result {
            /** @var array<string, mixed> $payload */
            $this->createdJob = $payload;

            return Result::successWithInt(900);
        });
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        $queue->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $gate = self::createStub(QueuedJobGate::class);
        $gate->method('claimNextEligible')->willReturn(null);
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(4);
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishJobQueued')->willReturn(Result::success());

        return new TaskHandler(
            $registry,
            $jobs,
            $lifecycle,
            $queue,
            self::createStub(TaskPresetRepository::class),
            self::createStub(TaskWorkerLauncher::class),
            self::createStub(MediaFileRepository::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            $publisher,
            $config,
            $gate,
            new TaskToolPreflight(ToolAvailabilityFactory::configured()),
            new TaskConnectionPreflight(StubConnectionRegistry::allScanProviders()->providers()),
            TaskFirstScanGateFactory::none(),
            LibraryPathGuardFactory::withRoots(['/media']),
            FixedWritePolicy::readAndWrite(),
            new LaunchOptionSanitizer(self::createStub(LoggerInterface::class)),
            self::createStub(WorkFolderService::class),
            new NoWaitingScans(),
        );
    }
}
