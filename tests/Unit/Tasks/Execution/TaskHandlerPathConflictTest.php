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
use App\Tasks\Execution\Models\TaskDefinition;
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
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Manage\AddReleaseGroupTags;
use App\Tasks\User\Subtitles\RemoveNonEnglishSubtitles;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\NoWaitingScans;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Unit\Tasks\Plans\Fixtures\StubPlan;

/**
 * The per-path exclusivity gate on a launch, and the webhook-storm collapse it drives.
 *
 * `$activePathConflict` is set in one place (the per-path loop over `hasActiveJobForPath`)
 * and read in two, and only one of those reads changes behavior: a *single-file* request
 * that would queue behind the same task already holding that file collapses into the job
 * already waiting, rather than stacking a second identical run. Sonarr re-firing an import
 * hook is the case it exists for.
 *
 * Both directions of the flag are held here, and so is the single-path condition beside it.
 * All three fail silently: the request is never dropped either way. It either becomes one
 * queued job or two. So nothing in the UI, the logs or the result payload distinguishes a
 * broken gate from a working one until the queue is full of duplicates.
 *
 * The sibling {@see TaskHandlerScanQueueingTest} deliberately uses `mutatesFiles = false`
 * to keep this query out of its scenarios; this file is the other half.
 */
#[AllowMockObjectsWithoutExpectations]
final class TaskHandlerPathConflictTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    /**
     * The library this test's paths are in. TaskHandler refuses a launch naming a target
     * outside every configured root, so a fixture path has to be inside one.
     *
     * @var list<string>
     */
    private const array LIBRARY_ROOTS = ['/media'];

    private const string PATH = '/media/Movies/Dune (2021)/Dune.mkv';

    /** @var TaskRegistry&Stub */
    private TaskRegistry $registry;
    /** @var TaskJobRepository&Stub */
    private TaskJobRepository $repo;
    /** @var TaskJobLifecycleRepository&Stub */
    private TaskJobLifecycleRepository $lifecycleRepo;
    /** @var TaskQueueRepository&MockObject */
    private TaskQueueRepository $queueRepo;
    /** @var QueuedJobGate&Stub */
    private QueuedJobGate $gate;

    /** @var array<string, mixed>|null the payload a job row would have been created from */
    private ?array $createdJob = null;

    protected function setUp(): void
    {
        $this->registry = self::createStub(TaskRegistry::class);
        $this->repo = self::createStub(TaskJobRepository::class);
        $this->lifecycleRepo = self::createStub(TaskJobLifecycleRepository::class);
        $this->queueRepo = $this->createMock(TaskQueueRepository::class);
        $this->gate = self::createStub(QueuedJobGate::class);
        $this->createdJob = null;

        $this->registry->method('get')->willReturn($this->mutatingDefinition());
        $this->registry->method('mutatingTaskKeys')->willReturn([TaskKeys::of(ConvertToMkv::class), TaskKeys::of(RemoveNonEnglishSubtitles::class)]);

        $this->lifecycleRepo->method('reconcileOrphanedActiveJobs')->willReturn(Result::successWithInt(0));
        $this->lifecycleRepo->method('createJob')->willReturnCallback(function (array $payload): Result {
            /** @var array<string, mixed> $payload */
            $this->createdJob = $payload;

            return Result::successWithInt(900);
        });

        $this->repo->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $this->queueRepo->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        $this->queueRepo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $this->queueRepo->method('findQueuedDuplicateJob')->willReturn(Result::successWithInt(0));
        $this->repo->method('getById')->willReturn(Result::successWithObject(self::assertSucceeded(TaskJob::fromRow([
            'id'                => 900,
            'task_key'           => TaskKeys::of(ConvertToMkv::class),
            'status'            => 'queued',
            'target_paths_json' => json_encode([self::PATH]),
        ]))));
        $this->gate->method('allTaskKeys')->willReturn([TaskKeys::of(ConvertToMkv::class)]);
        $this->gate->method('claimNextEligible')->willReturn(null);
    }

    /**
 * The exclusivity query is asked about the EXACT file, against the OTHER mutating
 * tasks, and about queued jobs as well as running ones. Each of those four arguments
 * widens or narrows what counts as a conflict, so the call is asserted whole:
 * `$runningOnly = false` (a queued job holds the file too) and
 * `$exactPathMatch = true` (a directory-scoped batch must not block a file under it).
 */
    public function testASingleFileRequestBehindTheSameTaskCollapsesIntoTheQueuedJob(): void
    {
        $this->queueRepo->expects($this->once())
            ->method('hasActiveJobForPath')
            ->with(self::PATH, [TaskKeys::of(ConvertToMkv::class), TaskKeys::of(RemoveNonEnglishSubtitles::class)], null, false, true)
            ->willReturn(Result::successWithBool(true));

        $this->queueRepo->expects($this->once())
            ->method('findQueuedJobForPath')
            ->with(self::PATH, [TaskKeys::of(ConvertToMkv::class)], [])
            ->willReturn(Result::successWithInt(707));

        $result = $this->handler()->launch([
            'task_key'      => TaskKeys::of(ConvertToMkv::class),
            'target_paths' => [self::PATH],
        ]);

        $this->assertTrue($result->isSuccess());
        /** @var array<string, mixed> $value */
        $value = $result->getValue();
        $this->assertSame(707, $value['job_id'], 'The caller is pointed at the job already waiting for this file.');
        $this->assertTrue($value['deduplicated']);
        $this->assertNull($this->createdJob, 'A collapsed storm must not add a second run of the same file.');
    }

    /**
 * A conflict with nothing already queued still enqueues: the request is deferred, never
 * dropped. This is what separates "collapse into the existing job" from "swallow".
 */
    public function testAConflictWithNothingQueuedYetStillEnqueuesTheRequest(): void
    {
        $this->queueRepo->method('hasActiveJobForPath')->willReturn(Result::successWithBool(true));
        $this->queueRepo->expects($this->once())
            ->method('findQueuedJobForPath')
            ->willReturn(Result::successWithInt(0));

        $result = $this->handler()->launch([
            'task_key'      => TaskKeys::of(ConvertToMkv::class),
            'target_paths' => [self::PATH],
        ]);

        $this->assertTrue($result->isSuccess());
        /** @var array<string, mixed> $value */
        $value = $result->getValue();
        $this->assertSame(900, $value['job_id']);
        $this->assertArrayNotHasKey('deduplicated', $value);
        $this->assertIsArray($this->createdJob, 'The work is still guaranteed — it waits in the queue.');
    }

    /**
 * No conflict: the queue must not be consulted for a duplicate at all. A launch that
 * can start now is not a repeat of anything, and treating it as one would silently
 * hand the caller some *other* queued job in place of the run they asked for.
 */
    public function testALaunchWithNoPathConflictNeverLooksForAQueuedDuplicate(): void
    {
        $this->queueRepo->method('hasActiveJobForPath')->willReturn(Result::successWithBool(false));
        $this->queueRepo->method('hasActiveJobForAnyPath')->willReturn(Result::successWithBool(false));
        $this->queueRepo->expects($this->never())->method('findQueuedJobForPath');

        $result = $this->handler()->launch([
            'task_key'      => TaskKeys::of(ConvertToMkv::class),
            'target_paths' => [self::PATH],
        ]);

        $this->assertTrue($result->isSuccess());
        $this->assertIsArray($this->createdJob);
        $this->assertArrayNotHasKey('deduplicated', (array) $result->getValue());
    }

    /**
 * Multi-path batches are never collapsed, even when one of their files is held: the
 * overlap between two batches is partial by nature, so "the same request" cannot be
 * decided from one path. The conflict still queues the batch. It just enqueues it.
 */
    public function testAMultiPathBatchIsNeverCollapsedEvenWithAConflict(): void
    {
        // The batch asks once for all of its files, because a move of 50,000 files that asked once
        // for each took over two minutes to start.
        $this->queueRepo->expects($this->never())->method('hasActiveJobForPath');
        $this->queueRepo->expects($this->once())->method('hasActiveJobForAnyPath')
            ->with([self::PATH, '/media/Movies/Arrival (2016)/Arrival.mkv'], self::callback(static fn(array $keys): bool => in_array(TaskKeys::of(ConvertToMkv::class), $keys, true)))
            ->willReturn(Result::successWithBool(true));
        $this->queueRepo->expects($this->never())->method('findQueuedJobForPath');

        $result = $this->handler()->launch([
            'task_key'      => TaskKeys::of(ConvertToMkv::class),
            'target_paths' => [self::PATH, '/media/Movies/Arrival (2016)/Arrival.mkv'],
        ]);

        $this->assertTrue($result->isSuccess());
        $this->assertIsArray($this->createdJob);
        $this->assertSame(
            [self::PATH, '/media/Movies/Arrival (2016)/Arrival.mkv'],
            $this->createdJob['target_paths'] ?? null,
            'Both files are enqueued as one batch.',
        );
    }

    /**
 * A launch that queues for some OTHER reason. This task already has one active run.
 * Is not a webhook storm and must not be collapsed into whatever is queued for that
 * file. Only the path conflict opens that door, and the flag starts closed.
 *
 * This is the case the "no conflict" test above cannot reach: there, nothing queues at
 * all, so the collapse block is skipped whatever the flag says.
 */
    public function testAQueuedLaunchWithNoPathConflictIsStillNeverCollapsed(): void
    {
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturn($this->definition(mutatesFiles: true, allowDuplicate: false));
        $registry->method('mutatingTaskKeys')->willReturn([TaskKeys::of(ConvertToMkv::class)]);
        $this->registry = $registry;

        // One run of this task is already active, so the launch queues. But the file
        // itself is free.
        $repo = self::createStub(TaskJobRepository::class);
        $repo->method('countActiveByTaskKey')->willReturn(Result::successWithInt(1));
        $repo->method('getById')->willReturn(Result::successWithObject(self::assertSucceeded(TaskJob::fromRow([
            'id'                => 900,
            'task_key'           => TaskKeys::of(ConvertToMkv::class),
            'status'            => 'queued',
            'target_paths_json' => json_encode([self::PATH]),
        ]))));
        $this->repo = $repo;

        $this->queueRepo->method('hasActiveJobForPath')->willReturn(Result::successWithBool(false));
        $this->queueRepo->method('hasActiveJobForAnyPath')->willReturn(Result::successWithBool(false));
        $this->queueRepo->expects($this->never())->method('findQueuedJobForPath');

        $result = $this->handler()->launch([
            'task_key'      => TaskKeys::of(ConvertToMkv::class),
            'target_paths' => [self::PATH],
        ]);

        $this->assertTrue($result->isSuccess());
        $this->assertIsArray($this->createdJob, 'the launch is queued on its own, not folded into another job');
        $this->assertArrayNotHasKey('deduplicated', (array) $result->getValue());
    }

    /**
 * The exclusivity check is scoped to tasks that MUTATE files: a read-only task and a
 * mutating one on the same file are meant to run together (add-release-group-tags alongside
 * convert-vtt on one import). A file-safe definition must not even ask.
 */
    public function testAFileSafeTaskNeverAsksAboutPathExclusivity(): void
    {
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturn($this->definition(mutatesFiles: false));
        $registry->method('mutatingTaskKeys')->willReturn([TaskKeys::of(ConvertToMkv::class)]);
        $this->registry = $registry;

        $this->queueRepo->expects($this->never())->method('hasActiveJobForPath');
        $this->queueRepo->expects($this->never())->method('findQueuedJobForPath');

        $result = $this->handler()->launch([
            'task_key'      => TaskKeys::of(AddReleaseGroupTags::class),
            'target_paths' => [self::PATH],
        ]);

        $this->assertTrue($result->isSuccess());
        $this->assertIsArray($this->createdJob);
    }

    /**
     * A launch carrying its own plan is never folded into a queued job. A move of this file
     * to folder A waits behind a conversion, and a second move of the same file to folder B
     * arrives. The storm collapse matches on the path alone, so it would hand back the
     * first job's id and the move to B would exist nowhere.
     */
    public function testALaunchCarryingAPlanIsNeverFoldedIntoAQueuedJob(): void
    {
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturn($this->definition(mutatesFiles: true, planClass: StubPlan::class));
        $registry->method('mutatingTaskKeys')->willReturn([TaskKeys::of(ConvertToMkv::class)]);
        $this->registry = $registry;

        $this->queueRepo->method('hasActiveJobForPath')->willReturn(Result::successWithBool(true));
        $this->queueRepo->expects($this->never())->method('findQueuedJobForPath');

        $plan = ['version' => 1, 'entries' => [['media_file_id' => 7, 'path' => self::PATH]]];
        $result = $this->handler()->launch([
            'task_key' => TaskKeys::of(ConvertToMkv::class),
            'plan'    => $plan,
        ]);

        $this->assertTrue($result->isSuccess());
        /** @var array<string, mixed> $value */
        $value = $result->getValue();
        $this->assertSame(900, $value['job_id'], 'The plan launch gets a job of its own.');
        $this->assertArrayNotHasKey('deduplicated', $value);
        $this->assertIsArray($this->createdJob);
        $this->assertSame($plan, $this->createdJob['plan'] ?? null, 'The plan is recorded on the new job.');
        $this->assertSame([self::PATH], $this->createdJob['target_paths'] ?? null);
    }

    /** A run Tabularr starts by itself without memory for it makes no row, because what started it asks again. */
    public function testALaunchThatWaitsForMemoryByItselfMakesNoRun(): void
    {
        $this->gate->method('waitsForMemory')->willReturn(true);
        $this->gate->method('startsByItself')->willReturn(true);

        $result = $this->handler()->launch(['task_key' => TaskKeys::of(ConvertToMkv::class), 'trigger_source' => 'auto']);

        $this->assertNoOp($result);
        $this->assertNull($this->createdJob);
    }

    /** A run a person starts waits in the queue as any run that finds no free place does. */
    public function testALaunchOfAPersonWithoutAPlaceWaitsInTheQueue(): void
    {
        $this->gate->method('waitsForMemory')->willReturn(true);

        $result = $this->handler()->launch(['task_key' => TaskKeys::of(ConvertToMkv::class)]);

        $this->assertTrue($result->isSuccess());
        $this->assertSame('queued', $this->createdJob['status'] ?? null);
    }

    private function mutatingDefinition(): TaskDefinition
    {
        return $this->definition(mutatesFiles: true);
    }

    /** @param class-string|null $planClass */
    private function definition(bool $mutatesFiles, bool $allowDuplicate = true, ?string $planClass = null): TaskDefinition
    {
        return new TaskDefinition(
            TaskKeys::of(ConvertToMkv::class),
            'App\\Tasks\\User\\Convert\\ConvertToMkv',
            'Convert to MKV',
            'desc',
            true,            // canRunParallel
            $allowDuplicate, // allowDuplicateWhileRunning. True so only the path gate queues
            4,      // parallelLimit
            TaskDefinition::SCOPE_USER,
            [],
            [],
            'fa-bolt',
            'conversion',
            true,   // supportsMultiSelect
            false,  // offersUndo
            [],     // resultColumns
            $mutatesFiles,
            $planClass !== null, // requiresPlan
            $planClass,
        );
    }

    private function handler(): TaskHandler
    {
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(4);
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishJobQueued')->willReturn(Result::success());

        return new TaskHandler(
            $this->registry,
            $this->repo,
            $this->lifecycleRepo,
            $this->queueRepo,
            self::createStub(TaskPresetRepository::class),
            self::createStub(TaskWorkerLauncher::class),
            self::createStub(MediaFileRepository::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            $publisher,
            $config,
            $this->gate,
            new TaskToolPreflight(ToolAvailabilityFactory::configured()),
            new TaskConnectionPreflight(StubConnectionRegistry::allScanProviders()->providers()),
            TaskFirstScanGateFactory::none(),
            LibraryPathGuardFactory::withRoots(self::LIBRARY_ROOTS),
            FixedWritePolicy::readAndWrite(),
            new LaunchOptionSanitizer(self::createStub(LoggerInterface::class)),
            self::createStub(WorkFolderService::class),
            new NoWaitingScans(),
        );
    }
}
