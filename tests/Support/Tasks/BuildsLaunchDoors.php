<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Config\Config;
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
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\ToolAvailabilityFactory;

/**
 * A real {@see TaskHandler} over the real task registry, whose queue is a stand-in that remembers each
 * job a launch would create. Every door that starts a task, Run Task, a schedule, a trigger, the API, and
 * a retry, reaches {@see TaskHandler::launch()} with its own input, which {@see launchInputs()} lists.
 *
 * @phpstan-require-extends \PHPUnit\Framework\TestCase
 */
trait BuildsLaunchDoors
{
    /** @var list<array<string, mixed>> The payload of each job a launch created. */
    private array $createdJobs = [];

    /**
     * The input each door hands the launch, as the code of that door builds it.
     *
     * @param list<string> $paths
     * @return array<string, array<string, mixed>>
     */
    private static function launchInputs(string $taskKey, array $paths): array
    {
        return [
            'Run Task' => ['task_key' => $taskKey, 'target_paths' => $paths, 'trigger_source' => 'manual'],
            'a schedule' => ['task_key' => $taskKey, 'target_paths' => $paths, 'trigger_source' => 'schedule', 'schedule_id' => 7, 'options' => []],
            'a trigger' => ['task_key' => $taskKey, 'target_paths' => $paths, 'trigger_source' => 'sonarr', 'writer_handover' => true, 'options' => []],
            'the API' => ['task_key' => $taskKey, 'target_paths' => $paths, 'trigger_source' => 'api', 'origin' => 'api', 'run_all' => false, 'options' => []],
            'a retry' => ['task_key' => $taskKey, 'target_paths' => $paths, 'trigger_source' => 'manual', 'origin' => 'manual', 'retry_of_job_id' => 3, 'options' => []],
            'a dry run' => ['task_key' => $taskKey, 'target_paths' => $paths, 'trigger_source' => 'manual', 'options' => ['dry_run' => true]],
        ];
    }

    /** @param list<string> $libraryRoots */
    private function launchHandler(Config $config, array $libraryRoots, ?SpyLogger $logger = null): TaskHandler
    {
        $logger ??= new SpyLogger();
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('reconcileOrphanedActiveJobs')->willReturn(Result::successWithInt(0));
        $lifecycle->method('createJob')->willReturnCallback(function (array $payload): Result {
            /** @var array<string, mixed> $payload */
            $this->createdJobs[] = $payload;

            return Result::successWithInt(900);
        });
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $jobs->method('getById')->willReturnCallback(static fn(): Result => Result::successWithObject(TaskJob::fromRow(['id' => 900, 'task_key' => 'x', 'status' => 'queued', 'target_paths_json' => '[]'])->getValue()));
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        $queue->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $queue->method('hasActiveJobForPath')->willReturn(Result::successWithBool(false));
        $queue->method('hasActiveJobForAnyPath')->willReturn(Result::successWithBool(false));
        $queue->method('findQueuedDuplicateJob')->willReturn(Result::successWithInt(0));
        $gate = self::createStub(QueuedJobGate::class);
        $gate->method('claimNextEligible')->willReturn(null);
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishJobQueued')->willReturn(Result::success());

        return new TaskHandler(
            new TaskRegistry(),
            $jobs,
            $lifecycle,
            $queue,
            self::createStub(TaskPresetRepository::class),
            self::createStub(TaskWorkerLauncher::class),
            self::createStub(MediaFileRepository::class),
            new ResultHandler($logger),
            $logger,
            $publisher,
            $config,
            $gate,
            new TaskToolPreflight(ToolAvailabilityFactory::configured()),
            new TaskConnectionPreflight(StubConnectionRegistry::allScanProviders()->providers()),
            TaskFirstScanGateFactory::none(),
            LibraryPathGuardFactory::withRoots($libraryRoots),
            FixedWritePolicy::readAndWrite(),
            new LaunchOptionSanitizer($logger),
            self::createStub(WorkFolderService::class),
            new NoWaitingScans(),
        );
    }
}
