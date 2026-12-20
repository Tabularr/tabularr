<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Statistics;

use App\Config\Config;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Services\WorkFolderService;
use App\Library\Statistics\LibraryStatisticsService;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\QueuedJobGate;
use App\Tasks\Execution\Support\TaskProgressReporter;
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
use App\Tasks\System\UpdateLibraryStatisticsTaskLauncher;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\NoWaitingScans;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\ToolAvailabilityFactory;

/**
 * A scan that warms a library's statistics must produce a run the engine accepts.
 *
 * The launch used to carry the library id as the pseudo-path
 * `__library_stats_library_id:1`, and the launch guard refuses any target outside every
 * library root. A library id is not a path, so it was outside all of them, and every scoped
 * statistics launch was refused. The scan reported success, the guard's refusal was one
 * WARNING line in the task log, and the statistics were simply never recomputed.
 *
 * So the assertion is on acceptance rather than on the call. Mocking
 * {@see TaskHandler::launch()} and asserting it was reached is exactly the test that passed
 * throughout, because the launch was made and then refused. These wire the real
 * {@see TaskRegistry}, the real {@see \App\Library\Access\LibraryPathGuard} and the real
 * {@see TaskHandler} so the refusal, if it comes back, comes back here.
 */
#[AllowMockObjectsWithoutExpectations]
final class LibraryStatsLaunchAcceptedTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    /** @var list<string> */
    private const array LIBRARY_ROOTS = ['/media/Series'];

    /** The library the scan found no statistics payload for. */
    private const int LIBRARY_ID = 1;

    /** @var array<string, mixed>|null the payload a job row would have been created from */
    private ?array $createdJob = null;

    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->createdJob = null;
        $this->logger = new SpyLogger();
    }

    /**
     * The launch a scan makes for the one library it warmed is accepted and becomes a job.
     */
    public function testAScanScopedStatisticsLaunchIsAccepted(): void
    {
        $launched = $this->launcher()->launchIfNotActive(self::LIBRARY_ID, bypassCooldown: true);

        self::assertTrue($launched, 'The launcher deduplicated a launch it should have made.');
        self::assertNotNull($this->createdJob, 'The launch was refused before a job existed: ' . $this->refusals());
    }

    /**
     * The whole-library launch, which a scan makes when several libraries are cold, is
     * accepted on the same terms.
     */
    public function testAnUnscopedStatisticsLaunchIsAccepted(): void
    {
        $launched = $this->launcher()->launchIfNotActive(null, bypassCooldown: true);

        self::assertTrue($launched);
        self::assertNotNull($this->createdJob, 'The launch was refused before a job existed: ' . $this->refusals());
    }

    /**
     * The guard never sees a path, because the launch names none.
     *
     * This is the fix rather than a second opinion on it: the library id travels as the
     * task's declared `library_id` option, so there is no pseudo-path for the guard to
     * judge and no exemption for the guard to carry.
     */
    public function testTheLaunchNamesNoTargetPathAndCarriesTheLibraryAsAnOption(): void
    {
        $this->launcher()->launchIfNotActive(self::LIBRARY_ID, bypassCooldown: true);

        self::assertNotNull($this->createdJob);
        self::assertSame([], $this->createdJob['target_paths'], 'A library id is not a path.');

        $options = $this->createdJob['options'];
        self::assertIsArray($options);
        self::assertSame(
            self::LIBRARY_ID,
            $options[UpdateLibraryStatisticsSystemTask::LIBRARY_ID_OPTION] ?? null,
        );
    }

    /**
     * The refusal this covers is silent by design: it fails the launch and logs, while the
     * scan that asked for it goes on to report success. Nothing downstream turns red, so
     * the warning is the only trace and it is worth asserting on directly.
     */
    public function testNoLaunchIsRefusedAsOutsideTheLibrary(): void
    {
        $this->launcher()->launchIfNotActive(self::LIBRARY_ID, bypassCooldown: true);

        self::assertSame('', $this->refusals());
    }

    /**
     * The accepted job still knows its library.
     *
     * A launch that is accepted but has lost the id would compute every library instead of
     * the one the scan warmed, which is the failure a looser fix invites: dropping the
     * scoping to get past the guard costs a full recompute on every first scan.
     */
    public function testTheAcceptedJobStillScopesTheRunToThatLibrary(): void
    {
        $this->launcher()->launchIfNotActive(self::LIBRARY_ID, bypassCooldown: true);
        self::assertNotNull($this->createdJob);

        $result = $this->statsTask()->execute($this->workerContext(), self::createStub(TaskProgressReporter::class));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertStringContainsString('library #' . self::LIBRARY_ID, $outcome->terminalMessage());
    }

    /**
     * The context the worker builds for the job that was just created: the task's declared
     * defaults, overridden by the job's own options.
     *
     * {@see \App\Tasks\Execution\TaskWorkerService::executeJob()} is the original, and the
     * merge is the part that matters here, because the task's `library_id` default is
     * {@see UpdateLibraryStatisticsSystemTask::ALL_LIBRARIES} and the job has to beat it.
     */
    private function workerContext(): TaskExecutionContext
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of(UpdateLibraryStatisticsSystemTask::class));
        self::assertNotNull($definition);

        /** @var array<string, mixed> $jobOptions */
        $jobOptions = $this->createdJob['options'] ?? [];
        /** @var array<string, mixed> $options */
        $options = array_merge($definition->getDefaultOptions(), $jobOptions);

        return new TaskExecutionContext(900, TaskKeys::of(UpdateLibraryStatisticsSystemTask::class), $options, [], null);
    }

    /** The real task, over a computation that answers without a database. */
    private function statsTask(): UpdateLibraryStatisticsSystemTask
    {
        $service = self::createStub(LibraryStatisticsService::class);
        $service->method('computeAndSave')->willReturn(['title_count' => 4, 'file_count' => 18]);

        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturn(Result::success('', LogLevel::Debug));

        return new UpdateLibraryStatisticsSystemTask(
            $service,
            $this->logger,
            $publisher,
            self::createStub(LibraryRepository::class),
            deadline: new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
        );
    }

    /** Every "outside every library root" refusal the launch logged, or an empty string. */
    private function refusals(): string
    {
        $refusals = [];
        foreach ($this->logger->entries as $entry) {
            $message = is_string($entry['message']) ? $entry['message'] : implode(' ', $entry['message']);
            if (str_contains($message, 'outside every library root')) {
                $refusals[] = $message;
            }
        }

        return implode("\n", $refusals);
    }

    private function launcher(): UpdateLibraryStatisticsTaskLauncher
    {
        return new UpdateLibraryStatisticsTaskLauncher(
            $this->idleJobRepository(),
            $this->handler(),
            new ResultHandler($this->logger),
            new TaskRegistry(),
        );
    }

    /** Nothing running and nothing finished recently, so the launcher makes the launch. */
    private function idleJobRepository(): TaskJobRepository
    {
        $repository = self::createStub(TaskJobRepository::class);
        $repository->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $repository->method('countFinishedWithinSeconds')->willReturn(Result::successWithInt(0));
        $repository->method('getById')->willReturn(Result::successWithObject(self::assertSucceeded(TaskJob::fromRow([
            'id'                => 900,
            'task_key'           => TaskKeys::of(UpdateLibraryStatisticsSystemTask::class),
            'status'            => 'queued',
            'target_paths_json' => '[]',
        ]))));

        return $repository;
    }

    /**
     * A real handler over a real registry and a real path guard.
     *
     * The registry is real because the task's declared option schema is what decides
     * whether `library_id` survives {@see TaskHandler::launch()} or is dropped as a key the
     * task never declared. The guard is real for the reason
     * {@see LibraryPathGuardFactory} gives.
     */
    private function handler(): TaskHandler
    {
        $lifecycleRepository = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycleRepository->method('reconcileOrphanedActiveJobs')->willReturn(Result::successWithInt(0));
        $lifecycleRepository->method('createJob')->willReturnCallback(function (array $payload): Result {
            /** @var array<string, mixed> $payload */
            $this->createdJob = $payload;

            return Result::successWithInt(900);
        });

        $queueRepository = self::createStub(TaskQueueRepository::class);
        $queueRepository->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        $queueRepository->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $queueRepository->method('hasActiveJobForPath')->willReturn(Result::successWithBool(false));
        $queueRepository->method('hasActiveJobForAnyPath')->willReturn(Result::successWithBool(false));
        $queueRepository->method('findQueuedDuplicateJob')->willReturn(Result::successWithInt(0));

        $gate = self::createStub(QueuedJobGate::class);
        $gate->method('allTaskKeys')->willReturn([TaskKeys::of(UpdateLibraryStatisticsSystemTask::class)]);
        $gate->method('claimNextEligible')->willReturn(null);

        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(0);

        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishJobQueued')->willReturn(Result::success());

        return new TaskHandler(
            new TaskRegistry(),
            $this->idleJobRepository(),
            $lifecycleRepository,
            $queueRepository,
            self::createStub(TaskPresetRepository::class),
            self::createStub(TaskWorkerLauncher::class),
            self::createStub(MediaFileRepository::class),
            new ResultHandler($this->logger),
            $this->logger,
            $publisher,
            $config,
            $gate,
            new TaskToolPreflight(ToolAvailabilityFactory::configured()),
            new TaskConnectionPreflight(StubConnectionRegistry::allScanProviders()->providers()),
            TaskFirstScanGateFactory::none(),
            LibraryPathGuardFactory::withRoots(self::LIBRARY_ROOTS),
            FixedWritePolicy::readAndWrite(),
            new LaunchOptionSanitizer($this->logger),
            self::createStub(WorkFolderService::class),
            new NoWaitingScans(),
        );
    }
}
