<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Core\Background\WorkPause;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\QueuedJobGate;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\PathHolds;
use App\Tasks\Jobs\RunReach;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Jobs\WholeLibraryFolders;
use App\Tasks\System\DatabaseOptimizeSystemTask;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\ExtractSubtitles;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Background\HeldWorkPause;
use Tests\Support\Process\NoSuchProcess;
use Tests\Support\Tasks\FixedBackgroundRoom;
use Tests\Support\Tasks\TaskKeys;

/**
 * Eligibility + atomic-claim rules for the queue drain. These are the invariants
 * both drain paths (TaskWorkerService in-process, TaskHandler subprocess) rely on.
 */
final class QueuedJobGateTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use \Tests\Support\Temp\CreatesTemporaryDirectories;

    public function testADisabledGlobalCapDoesNotReadTheWorkerTotal(): void
    {
        $this->config = self::createStub(Config::class);
        $this->config->method('maxParallelTasks')->willReturn(0);
        $this->registry->method('get')->willReturn($this->safeUserDefinition());
        $this->repo->method('listQueuedJobsByTaskKeys')->willReturn(Result::successWithArray([$this->queuedJob()]));
        $this->repo->expects(self::never())->method('countTotalRunningWorkers');
        $this->repo->expects(self::once())->method('claimQueuedJob')->willReturn(Result::successWithBool(true));
        self::assertSame(10, $this->gate()->claimNextEligible([TaskKeys::of(CleanSubtitleFiles::class)], NoSuchProcess::PID)?->id);
    }

    /**
     * A task that runs beside every other task starts under a full worker cap, the count of
     * workers leaves its own runs out, and every other task still waits for a place.
     */
    public function testATaskBesideEveryTaskStartsUnderAFullCapAndTheOthersWait(): void
    {
        $beside = TaskKeys::of(\App\Tasks\System\ReadDetailedMediaInfoSystemTask::class);
        $this->registry->method('keysBesideEveryTask')->willReturn([$beside]);
        $this->registry->method('get')->willReturn($this->safeUserDefinition());
        $waiting = $this->queuedJob(10);
        $besideJob = self::assertSucceeded(TaskJob::fromRow(['id' => 11, 'task_key' => $beside, 'status' => 'queued', 'target_paths_json' => '[]']));
        $this->repo->method('listQueuedJobsByTaskKeys')->willReturnCallback(
            static fn(array $keys): Result => Result::successWithArray(in_array(TaskKeys::of(CleanSubtitleFiles::class), $keys, true) ? [$waiting, $besideJob] : [$besideJob]),
        );
        $this->repo->expects(self::once())->method('countTotalRunningWorkers')->with([$beside])->willReturn(Result::successWithInt(4));
        $this->repo->expects(self::once())->method('claimQueuedJob')->with(11, self::anything())->willReturn(Result::successWithBool(true));

        self::assertSame(11, $this->gate()->claimNextEligible([TaskKeys::of(CleanSubtitleFiles::class), $beside], NoSuchProcess::PID)?->id);
    }

    /** No run starts while a package replaces the program or a database is compacted, and the next sweep afterwards starts it. */
    public function testNoRunStartsWhileTabularrStartsNoWork(): void
    {
        $this->registry->method('get')->willReturn($this->safeUserDefinition());
        $this->repo->method('listQueuedJobsByTaskKeys')->willReturn(Result::successWithArray([$this->queuedJob()]));
        $this->repo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $this->repo->expects(self::once())->method('claimQueuedJob')->willReturn(Result::successWithBool(true));
        $keys = [TaskKeys::of(CleanSubtitleFiles::class)];
        $this->workPause = HeldWorkPause::replacing($this->createTemporaryDirectory('gate-pause'));
        self::assertNull($this->gate()->claimNextEligible($keys, NoSuchProcess::PID));
        [$this->workPause, $holder] = HeldWorkPause::compacting($this->createTemporaryDirectory('gate-pause'));
        self::assertNull($this->gate()->claimNextEligible($keys, NoSuchProcess::PID));

        $holder->end();
        self::assertNotNull($this->gate()->claimNextEligible($keys, NoSuchProcess::PID));
    }

    public function testAFirstNonduplicateRunCanClaimItsFile(): void
    {
        $this->registry->method('get')->willReturn($this->userDefinition(allowDuplicate: false));
        $this->repo->method('listQueuedJobsByTaskKeys')->willReturn(Result::successWithArray([$this->queuedJob()]));
        $this->repo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $this->repo->method('runningPathHolds')->willReturn(Result::successWithObject(new PathHolds()));
        $this->repo->expects(self::once())->method('claimQueuedJobWithPathLocks')->willReturn(Result::successWithBool(true));
        self::assertSame(10, $this->gate()->claimNextEligible([TaskKeys::of(CleanSubtitleFiles::class)], NoSuchProcess::PID)?->id);
    }

    public function testFailedGlobalCountClaimsNothing(): void
    {
        $this->registry->method('get')->willReturn($this->safeUserDefinition());
        $this->repo->method('listQueuedJobsByTaskKeys')->willReturn(Result::successWithArray([$this->queuedJob()]));
        $this->repo->method('countTotalRunningWorkers')->willReturn(Result::databaseFailure('Count unavailable.'));
        $this->repo->expects(self::never())->method('claimQueuedJob');
        self::assertNull($this->gate()->claimNextEligible([TaskKeys::of(CleanSubtitleFiles::class)], NoSuchProcess::PID));
    }

    /** @var TaskQueueRepository&MockObject */
    private TaskQueueRepository $repo;
    /** @var TaskRegistry&Stub */
    private TaskRegistry $registry;
    /** @var Config&Stub */
    private Config $config;
    /** @var array<string, int> Running-counts map returned by summarizeRunningByTaskKey. */
    private array $runningByTaskKey = [];
    /** @var Result<array<string, int>>|null Overrides the summarize stub with a fixed Result (e.g. a failure) when set. */
    private ?Result $summarizeResult = null;
    /** How many times claimNextEligible fetched the grouped map this test. */
    private int $summarizeCalls = 0;

    private FixedBackgroundRoom $room;
    private ?WorkPause $workPause = null;

    protected function setUp(): void
    {
        $this->room = new FixedBackgroundRoom();
        $this->repo = $this->createMock(TaskQueueRepository::class);
        $this->registry = self::createStub(TaskRegistry::class);
        $this->config = self::createStub(Config::class);
        $this->runningByTaskKey = [];
        $this->summarizeResult = null;
        $this->summarizeCalls = 0;
        // QueuedJobGate reads tasks.max_parallel_workers through Config::maxParallelTasks(),
        // which resolves Automatic.
        $this->config->method('maxParallelTasks')->willReturn(4);
        // The mutating-task set scopes per-file exclusivity.
        $this->registry->method('mutatingTaskKeys')->willReturn([TaskKeys::of(CleanSubtitleFiles::class)]);
        // claimNextEligible reads a grouped running-counts map once
        // instead of countRunningByTaskKey per job. The map is per-test state so a
        // test can seed non-zero counts (or a failure) without re-stubbing the
        // method. PHPUnit stubs registered twice for one method are fragile.
        $that = $this;
        $this->repo->method('summarizeRunningByTaskKey')->willReturnCallback(
            static function () use ($that): Result {
                $that->summarizeCalls++;
                return $that->summarizeResult ?? Result::successWithArray($that->runningByTaskKey);
            },
        );
    }

    private function gate(): QueuedJobGate
    {
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray(['/media']));

        return new QueuedJobGate(
            $this->repo,
            $this->registry,
            $this->config,
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            $libraries,
            $this->room,
            workPause: $this->workPause,
        );
    }

    private function userDefinition(bool $allowDuplicate = true, int $parallelLimit = 2): TaskDefinition
    {
        return new TaskDefinition(
            TaskKeys::of(CleanSubtitleFiles::class),
            'App\\Tasks\\User\\Subtitles\\CleanSubtitleFiles',
            'Clean Subtitle Files',
            'desc',
            true,            // canRunParallel
            $allowDuplicate, // allowDuplicateWhileRunning
            $parallelLimit,
            TaskDefinition::SCOPE_USER,
            [],
            [],
        );
    }

    /** A file-safe user task (produces new files / read-only). MutatesFiles = false. */
    private function safeUserDefinition(): TaskDefinition
    {
        return new TaskDefinition(
            TaskKeys::of(ExtractSubtitles::class),
            'App\\Tasks\\User\\Subtitles\\ExtractSubtitles',
            'Extract Subtitles',
            'desc',
            true,   // canRunParallel
            true,   // allowDuplicateWhileRunning
            2,      // parallelLimit
            TaskDefinition::SCOPE_USER,
            [],
            [],
            'fa-bolt',
            'general',
            true,   // supportsMultiSelect
            false,  // offersUndo
            [],     // resultColumns
            false,  // mutatesFiles to file-safe
        );
    }

    private function heldBy(int $jobId, string $path): PathHolds
    {
        $holds = new PathHolds();
        $holds->hold($jobId, [$path], RunReach::ofEverything());

        return $holds;
    }

    private function queuedJob(int $id = 10, string $path = '/media/a.mkv'): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow([
            'id'                => $id,
            'task_key'           => TaskKeys::of(CleanSubtitleFiles::class),
            'status'            => 'queued',
            'target_paths_json' => json_encode([$path]),
        ]));
    }

    /** A run the memory has no room for stays in the queue, and is asked about once in a sweep. */
    public function testRunsWithoutMemoryStayInTheQueue(): void
    {
        $this->registry->method('get')->willReturn($this->safeUserDefinition());
        $this->registry->method('keysBesideEveryTask')->willReturn([TaskKeys::of(CleanSubtitleFiles::class)]);
        $this->repo->method('listQueuedJobsByTaskKeys')->willReturn(Result::successWithArray([$this->queuedJob(), $this->queuedJob(11, '/media/b.mkv')]));
        $this->repo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $this->repo->expects($this->never())->method('claimQueuedJob');
        $this->room->hasRoom = false;

        self::assertNull($this->gate()->claimNextEligible([TaskKeys::of(CleanSubtitleFiles::class)], NoSuchProcess::PID));
        self::assertSame([[TaskKeys::of(CleanSubtitleFiles::class), false]], $this->room->asked);
    }

    /** Without memory for it, a run about to start is moved, and only one that showed a card is announced. */
    public function testRunsAboutToStartWithoutMemoryAreMoved(): void
    {
        $this->room->withoutRoom = [40 => ['posters', true], 41 => ['posters', false]];
        $this->repo->expects($this->exactly(2))->method('postponeStart')->willReturn(Result::successWithInt(1));

        self::assertSame([40 => 'posters'], $this->gate()->postponeRunsWithoutMemory());
    }

    public function testClaimsEligibleJob(): void
    {
        $job = $this->queuedJob(10);
        $this->registry->method('get')->willReturn($this->userDefinition());
        $this->repo->method('listQueuedJobsByTaskKeys')->willReturn(Result::successWithArray([$job]));
        $this->repo->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        $this->repo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $this->repo->method('runningPathHolds')->willReturn(Result::successWithObject(new PathHolds()));

        // Mutating task to claims the job AND its per-file lock atomically.
        $this->repo->expects($this->once())
            ->method('claimQueuedJobWithPathLocks')
            ->with(10, NoSuchProcess::PID, ['/media/a.mkv'])
            ->willReturn(Result::successWithBool(true));

        $claimed = $this->gate()->claimNextEligible([TaskKeys::of(CleanSubtitleFiles::class)], NoSuchProcess::PID);
        $this->assertInstanceOf(TaskJob::class, $claimed);
        $this->assertSame(10, $claimed->id);
    }

    public function testConflictingRunningTaskBlocksTheQueue(): void
    {
        $this->registry->method('get')->willReturn($this->safeUserDefinition());
        $this->registry->method('conflictingTaskKeys')->willReturn([TaskKeys::of(DatabaseOptimizeSystemTask::class)]);
        $this->runningByTaskKey = [TaskKeys::of(DatabaseOptimizeSystemTask::class) => 1];
        $this->repo->method('listQueuedJobsByTaskKeys')->willReturn(Result::successWithArray([$this->queuedJob()]));
        $this->repo->expects($this->never())->method('claimQueuedJob');

        self::assertNull($this->gate()->claimNextEligible([TaskKeys::of(CleanSubtitleFiles::class)], NoSuchProcess::PID));
    }

    public function testConflictsAreResolvedOncePerTaskInASweep(): void
    {
        $registry = $this->createMock(TaskRegistry::class);
        $registry->method('get')->willReturn($this->safeUserDefinition());
        $registry->method('mutatingTaskKeys')->willReturn([TaskKeys::of(CleanSubtitleFiles::class)]);
        $registry->expects($this->once())->method('conflictingTaskKeys')->willReturn([TaskKeys::of(DatabaseOptimizeSystemTask::class)]);
        $this->registry = $registry;
        $this->repo->method('listQueuedJobsByTaskKeys')->willReturn(Result::successWithArray([$this->queuedJob(10), $this->queuedJob(11, '/media/b.mkv')]));
        $this->repo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $this->repo->expects($this->exactly(2))->method('claimQueuedJob')->willReturnOnConsecutiveCalls(Result::successWithBool(false), Result::successWithBool(true));

        self::assertSame(11, $this->gate()->claimNextEligible([TaskKeys::of(CleanSubtitleFiles::class)], NoSuchProcess::PID)?->id);
    }

    public function testConflictingQueuedTaskDoesNotBlockTheQueue(): void
    {
        $this->registry->method('get')->willReturn($this->safeUserDefinition());
        $this->registry->method('conflictingTaskKeys')->willReturn([TaskKeys::of(DatabaseOptimizeSystemTask::class)]);
        $this->repo->method('listQueuedJobsByTaskKeys')->willReturn(Result::successWithArray([$this->queuedJob()]));
        $this->repo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $this->repo->expects($this->once())->method('claimQueuedJob')->willReturn(Result::successWithBool(true));

        self::assertSame(10, $this->gate()->claimNextEligible([TaskKeys::of(CleanSubtitleFiles::class)], NoSuchProcess::PID)?->id);
    }

    public function testSkipsWhenSamePathIsBusy(): void
    {
        $this->registry->method('get')->willReturn($this->userDefinition());
        $this->repo->method('listQueuedJobsByTaskKeys')->willReturn(Result::successWithArray([$this->queuedJob()]));
        $this->repo->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        $this->repo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        // Another job is already active on this path to conflict.
        $this->repo->method('runningPathHolds')->willReturn(Result::successWithObject($this->heldBy(5, '/media/a.mkv')));

        $this->repo->expects($this->never())->method('claimQueuedJob');

        $this->assertNull($this->gate()->claimNextEligible([TaskKeys::of(CleanSubtitleFiles::class)], NoSuchProcess::PID));
    }

    /**
     * Two file-mutating tasks on one file never run at once: each trashes the original and
     * installs its own copy, so the last writer would win and the other's work would be lost.
     * The held paths are read once for the sweep, and only those of mutating tasks.
     */
    public function testMutatingTaskChecksItsPathsAgainstTheRunningMutatingJobs(): void
    {
        $job = $this->queuedJob(10, '/media/a.mkv');
        $this->registry->method('get')->willReturn($this->userDefinition());
        $this->repo->method('listQueuedJobsByTaskKeys')->willReturn(Result::successWithArray([$job]));
        $this->repo->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        $this->repo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));

        // The second read takes only the runs that have been at work for long.
        $reads = [];
        $this->repo->expects($this->exactly(2))
            ->method('runningPathHolds')
            ->willReturnCallback(function (array $tasks, WholeLibraryFolders $libraries, ?string $startedBy = null) use (&$reads): Result {
                $reads[] = [$tasks, $startedBy !== null];

                return Result::successWithObject($this->heldBy(5, '/media/a.mkv'));
            });

        $this->repo->expects($this->never())->method('claimQueuedJob');

        $this->assertNull($this->gate()->claimNextEligible([TaskKeys::of(CleanSubtitleFiles::class)], NoSuchProcess::PID));
        self::assertSame([[[TaskKeys::of(CleanSubtitleFiles::class)], false], [[TaskKeys::of(CleanSubtitleFiles::class)], true]], $reads);
    }

    public function testClaimsWhenNoMutatingJobHoldsTheExactFile(): void
    {
        $job = $this->queuedJob(10, '/media/a.mkv');
        $this->registry->method('get')->willReturn($this->userDefinition());
        $this->repo->method('listQueuedJobsByTaskKeys')->willReturn(Result::successWithArray([$job]));
        $this->repo->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        $this->repo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));

        $this->repo->method('runningPathHolds')->willReturn(Result::successWithObject($this->heldBy(5, '/media/b.mkv')));

        // Mutating task to atomic claim-with-lock is the real arbiter.
        $this->repo->expects($this->once())
            ->method('claimQueuedJobWithPathLocks')
            ->with(10, NoSuchProcess::PID, ['/media/a.mkv'])
            ->willReturn(Result::successWithBool(true));

        $claimed = $this->gate()->claimNextEligible([TaskKeys::of(CleanSubtitleFiles::class)], NoSuchProcess::PID);
        $this->assertInstanceOf(TaskJob::class, $claimed);
        $this->assertSame(10, $claimed->id);
    }

    /** Held paths that cannot be read start nothing, so a moment's error never starts a second run on a file. */
    public function testHeldPathsThatCannotBeReadClaimNothing(): void
    {
        $this->registry->method('get')->willReturn($this->userDefinition());
        $this->repo->method('listQueuedJobsByTaskKeys')->willReturn(Result::successWithArray([$this->queuedJob()]));
        $this->repo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $this->repo->method('runningPathHolds')->willReturn(Result::databaseFailure('busy'));
        $this->repo->expects($this->never())->method('claimQueuedJobWithPathLocks');

        $this->assertNull($this->gate()->claimNextEligible([TaskKeys::of(CleanSubtitleFiles::class)], NoSuchProcess::PID));
    }

    public function testFileSafeTaskSkipsPerFileExclusivityEntirely(): void
    {
        // A read-only / produce-new task never touches the exclusivity query. No
        // DB cost. And is claimed even if something else is on the same file.
        $job = $this->queuedJob(10, '/media/a.mkv');
        $this->registry->method('get')->willReturn($this->safeUserDefinition());
        $this->repo->method('listQueuedJobsByTaskKeys')->willReturn(Result::successWithArray([$job]));
        $this->repo->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        $this->repo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));

        $this->repo->expects($this->never())->method('runningPathHolds');
        $this->repo->expects($this->once())
            ->method('claimQueuedJob')
            ->with(10, NoSuchProcess::PID)
            ->willReturn(Result::successWithBool(true));

        $claimed = $this->gate()->claimNextEligible([TaskKeys::of(ExtractSubtitles::class)], NoSuchProcess::PID);
        $this->assertInstanceOf(TaskJob::class, $claimed);
    }

    /**
     * A task that allows one run at a time, such as Purge Scanned Data, names itself among the
     * tasks the atomic claim checks, so two launches that both read no run of it a moment before
     * cannot both start one. A task that allows more runs at once names only its conflicts.
     */
    public function testATaskOfOneRunAtATimeIsInItsOwnClaimCheck(): void
    {
        $key = TaskKeys::of(ExtractSubtitles::class);
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 10, 'task_key' => $key, 'status' => 'queued', 'target_paths_json' => json_encode(['/media/a.mkv'])]));
        $this->repo->method('listQueuedJobsByTaskKeys')->willReturn(Result::successWithArray([$job]));
        $this->repo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $claimed = [];
        $this->repo->expects(self::exactly(2))->method('claimQueuedJob')->willReturnCallback(static function (int $id, int $pid, array $conflicts) use (&$claimed): Result {
            $claimed[] = $conflicts;
            return Result::successWithBool(true);
        });
        $single = new TaskDefinition($key, 'App\Tasks\User\Subtitles\ExtractSubtitles', 'Extract Subtitles', 'desc', false, false, 1, TaskDefinition::SCOPE_USER, [], [], 'fa-bolt', 'general', true, false, [], false);
        $several = new TaskDefinition($key, 'App\Tasks\User\Subtitles\ExtractSubtitles', 'Extract Subtitles', 'desc', true, true, 2, TaskDefinition::SCOPE_USER, [], [], 'fa-bolt', 'general', true, false, [], false);
        $this->registry->method('get')->willReturnOnConsecutiveCalls($single, $several);

        $this->gate()->claimNextEligible([$key], NoSuchProcess::PID);
        $this->gate()->claimNextEligible([$key], NoSuchProcess::PID);

        self::assertCount(2, $claimed);
        self::assertContains($key, $claimed[0], 'A task of one run at a time is checked against its own runs in the claim.');
        self::assertNotContains($key, $claimed[1], 'A task of several runs at once is not.');
    }

    public function testSkipsWhenParallelLimitReached(): void
    {
        $this->registry->method('get')->willReturn($this->userDefinition(true, 2));
        $this->repo->method('listQueuedJobsByTaskKeys')->willReturn(Result::successWithArray([$this->queuedJob()]));
        // 2 already running, limit is 2, so no capacity (grouped map).
        $this->runningByTaskKey = [TaskKeys::of(CleanSubtitleFiles::class) => 2];
        $this->repo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(2));
        $this->repo->method('runningPathHolds')->willReturn(Result::successWithObject(new PathHolds()));

        $this->repo->expects($this->never())->method('claimQueuedJob');

        $this->assertNull($this->gate()->claimNextEligible([TaskKeys::of(CleanSubtitleFiles::class)], NoSuchProcess::PID));
    }

    public function testSkipsWhenDuplicatesDisabledAndAlreadyRunning(): void
    {
        $this->registry->method('get')->willReturn($this->userDefinition(false, 2));
        $this->repo->method('listQueuedJobsByTaskKeys')->willReturn(Result::successWithArray([$this->queuedJob()]));
        $this->runningByTaskKey = [TaskKeys::of(CleanSubtitleFiles::class) => 1];
        $this->repo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(1));
        $this->repo->method('runningPathHolds')->willReturn(Result::successWithObject(new PathHolds()));

        $this->repo->expects($this->never())->method('claimQueuedJob');

        $this->assertNull($this->gate()->claimNextEligible([TaskKeys::of(CleanSubtitleFiles::class)], NoSuchProcess::PID));
    }

    public function testSkipsWhenGlobalWorkerCapReached(): void
    {
        $this->registry->method('get')->willReturn($this->userDefinition());
        $this->repo->method('listQueuedJobsByTaskKeys')->willReturn(Result::successWithArray([$this->queuedJob()]));
        $this->repo->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        // Global cap is 4 (see setUp); 4 workers already running everywhere.
        $this->repo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(4));
        $this->repo->method('runningPathHolds')->willReturn(Result::successWithObject(new PathHolds()));

        $this->repo->expects($this->never())->method('claimQueuedJob');

        $this->assertNull($this->gate()->claimNextEligible([TaskKeys::of(CleanSubtitleFiles::class)], NoSuchProcess::PID));
    }

    /**
 * The grouped running-counts map is fetched ONCE per sweep, not
 * once per queued job (the N+1 this replaces). Five queued jobs across two
 * task ids still trigger exactly one summarizeRunningByTaskKey call and zero
 * countRunningByTaskKey calls during the eligibility sweep.
 */
    public function testGroupedRunningCountsFetchedOnceNotOncePerQueuedJob(): void
    {
        $subJob = $this->queuedJob(10, '/media/a.mkv');
        $subJobTwo = $this->queuedJob(11, '/media/b.mkv');
        $extractJob = self::assertSucceeded(TaskJob::fromRow([
            'id' => 12, 'task_key' => TaskKeys::of(ExtractSubtitles::class), 'status' => 'queued',
            'target_paths_json' => json_encode(['/media/c.mkv']),
        ]));

        $this->registry->method('get')->willReturn($this->safeUserDefinition());
        $this->repo->method('listQueuedJobsByTaskKeys')->willReturn(Result::successWithArray([$subJob, $subJobTwo, $extractJob]));
        $this->repo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));

        // The per-job countRunningByTaskKey is never called (the N+1 is gone).
        $this->repo->expects($this->never())->method('countRunningByTaskKey');

        // Every claim loses the race, so the sweep visits all three jobs, which proves one
        // grouped fetch covers the whole loop rather than just the first job.
        $this->repo->method('claimQueuedJob')->willReturn(Result::successWithBool(false));

        $this->gate()->claimNextEligible([TaskKeys::of(CleanSubtitleFiles::class), TaskKeys::of(ExtractSubtitles::class)], NoSuchProcess::PID);

        // The grouped map was fetched exactly once across the whole sweep.
        self::assertSame(1, $this->summarizeCalls);
    }

    /**
 * A failed grouped-counts query must make the whole sweep a no-op. The same
 * fail-safe the per-job countRunningByTaskKey had (failure ⇒ not eligible).
 * Degrading a failure to "zero running everywhere" could launch a duplicate
 * of a task that forbids duplicates.
 */
    public function testSummarizeFailureClaimsNothing(): void
    {
        $this->registry->method('get')->willReturn($this->safeUserDefinition());
        $this->repo->method('listQueuedJobsByTaskKeys')->willReturn(Result::successWithArray([$this->queuedJob()]));
        $this->repo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $this->summarizeResult = Result::databaseFailure('boom');

        // No claim may even be attempted when the running counts are unknown.
        $this->repo->expects($this->never())->method('claimQueuedJob');
        $this->repo->expects($this->never())->method('claimQueuedJobWithPathLocks');

        self::assertNull($this->gate()->claimNextEligible([TaskKeys::of(CleanSubtitleFiles::class)], NoSuchProcess::PID));
    }
}
