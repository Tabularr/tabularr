<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Background\WorkPause;
use App\Core\Background\WorkPauseReason;
use App\Core\Database\CompactedDatabase;
use App\Core\Database\DatabaseCompaction;
use App\Core\Events\EventRepository;
use App\Core\Events\EventType;
use App\Core\Files\EndedOutputTemps;
use App\Core\Files\RemovedOutputs;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\SessionMembers;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Scanner\Parallel\ProviderLaneStateRepository;
use App\Realtime\Mercure\Events\TaskJobsMutatedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\History\JobSettingsRepository;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\Models\RunSettingSource;
use App\Tasks\Execution\RepeatedRunOptions;
use App\Tasks\Execution\Support\StoppedRunEvent;
use App\Tasks\Execution\Support\TaskRunEventRecorder;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskLifecycleService;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\ReviewSource;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Logging\StoppedRunLog;
use App\Tasks\User\Check\CheckVideoIntegrity;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Convert\ConvertToMp4;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Background\HeldWorkPause;
use Tests\Support\Tasks\BuildsStoppedRunLogs;
use Tests\Support\Tasks\RecordingTaskLogRepository;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Unit tests for the single launch/cancel/retry authority both the web UI and the
 * external API delegate to. Repos are mocked; the focus is the state transitions the
 * service drives (requestCancel / forceCancelFinalize / mercure publish) and the Result
 * subtype each branch returns.
 *
 * The cancel branch whose worker is still alive calls terminateProcess(), which signals a
 * live process, so a test of it names a process the test started itself and no other. Every
 * other test keeps workerPid at 0, so no signal is sent.
 */
#[AllowMockObjectsWithoutExpectations]
final class TaskLifecycleServiceTest extends TestCase
{
    use AssertsResults;
    use BuildsStoppedRunLogs;
    use CreatesTemporaryDirectories;

    /** Above every Linux pid_max, so no process has it. */
    private const int DEAD_PID = 4194304;
    public function testZeroJobIdIsRejectedAtEveryLifecycleDoor(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::fileNotFoundFailure('Absent.'));
        $service = $this->service();
        self::assertTrue($service->retry(0)->isInvalidArgumentFailure());
        self::assertTrue($service->runForReal(0)->isInvalidArgumentFailure());
        self::assertTrue($service->cancel(0)->isInvalidArgumentFailure());
    }

    public function testRetryPreservesTheSavedPlanAndRunForRealOnlyClearsDryRun(): void
    {
        $plan = ['entries' => [['path' => '/library/A', 'edit' => 'saved']]];
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->job(
            status: 'completed',
            options: ['dry_run' => true, 'update_version_tag' => false],
            plan: $plan,
        )));
        $launches = [];
        $this->taskHandler->method('launch')->willReturnCallback(static function (array $input) use (&$launches): Result {
            $launches[] = $input;
            return Result::successWithArray(['job_id' => 8]);
        });
        self::assertTrue($this->service()->retry(7)->isSuccess());
        self::assertTrue($this->service()->runForReal(7)->isSuccess());
        $expected = [
            'preset_ids' => [], 'task_key' => TaskKeys::of(ConvertToMkv::class), 'target_paths' => ['/library/A'], 'run_all' => false, 'scan_gates' => null,
            'trigger_source' => 'manual', 'origin' => 'manual', 'options' => ['dry_run' => true, 'update_version_tag' => false], 'plan' => $plan,
        ];
        self::assertSame($expected + ['retry_of_job_id' => 7, 'run_again' => true], $launches[0]);
        $expected['options']['dry_run'] = false;
        self::assertSame($expected + ['real_run_of_job_id' => 7], $launches[1]);
    }

    /**
     * A retry of a scan runs the same kind of scan, because its kind is a launch key the
     * sanitizer never sees, and its options leave it out.
     */
    public function testARetryOfAScanRepeatsItsKindAsALaunchKey(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->job(
            status: 'failed',
            options: ['scan_gates' => 'force-populate-mediainfo', 'run_all' => true, 'library_ids' => [2]],
        )));
        $launches = [];
        $this->taskHandler->method('launch')->willReturnCallback(static function (array $input) use (&$launches): Result {
            $launches[] = $input;
            return Result::successWithArray(['job_id' => 8]);
        });

        self::assertTrue($this->service()->retry(7)->isSuccess());

        self::assertSame(
            ['force-populate-mediainfo', true, ['library_ids' => [2]]],
            [$launches[0]['scan_gates'] ?? null, $launches[0]['run_all'] ?? null, $launches[0]['options'] ?? null],
        );
    }

    /** A retry follows the setting where the run held its task's default Finished Output, and keeps a value a person chose. */
    #[\PHPUnit\Framework\Attributes\TestWith(['install', null])]
    #[\PHPUnit\Framework\Attributes\TestWith(['always-wait', 'install'])]
    public function testARetryRepeatsOnlyAChosenFinishedOutput(string $defaultThen, ?string $repeated): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->job(status: 'failed', options: ['finished_output' => 'install'])));
        $launches = [];
        $this->taskHandler->method('launch')->willReturnCallback(static function (array $input) use (&$launches): Result {
            $launches[] = $input['options'] ?? null;
            return Result::successWithArray(['job_id' => 8]);
        });
        $settings = self::createStub(JobSettingsRepository::class);
        $settings->method('forJob')->willReturn(Result::successWithArray(['finished_output' => ['value' => $defaultThen, 'source' => RunSettingSource::Settings]]));
        $repeatedOptions = new RepeatedRunOptions(new TaskRegistry(), $settings, self::createStub(ResultHandler::class));

        self::assertTrue($this->service(repeatedOptions: $repeatedOptions)->retry(7)->isSuccess());

        self::assertSame([$repeated === null ? [] : ['finished_output' => $repeated]], $launches);
    }

    private TaskHandler&Stub $taskHandler;
    private TaskJobRepository&Stub $jobRepo;
    /** @var list<int> The real runs the job repository names for the dry run. */
    private array $realRunIds = [];
    private TaskJobLifecycleRepository&MockObject $lifecycleRepo;
    private MercurePublisher&MockObject $mercure;

    protected function setUp(): void
    {
        $this->taskHandler = self::createStub(TaskHandler::class);
        $this->jobRepo = self::createStub(TaskJobRepository::class);
        $this->jobRepo->method('setReviewed')->willReturn(Result::successWithInt(0));
        $this->jobRepo->method('realRunIdsOf')->willReturnCallback(fn(): Result => Result::successWithArray($this->realRunIds));
        $this->lifecycleRepo = $this->createMock(TaskJobLifecycleRepository::class);
        $this->mercure = $this->createMock(MercurePublisher::class);
        $this->mercure->method('publishJobQueued')->willReturn(Result::success());
    }

    private function service(
        ?TaskFileHistoryRepository $history = null,
        ?StoppedRunLog $stopped = null,
        ?TaskRunEventRecorder $runEvents = null,
        ?EventRepository $events = null,
        ?ProviderLaneStateRepository $laneStates = null,
        ?EndedOutputTemps $endedOutputs = null,
        ?LoggerInterface $logger = null,
        ?WorkPause $pause = null,
        ?RepeatedRunOptions $repeatedOptions = null,
    ): TaskLifecycleService {
        return new TaskLifecycleService(
            $this->taskHandler,
            $this->jobRepo,
            $this->lifecycleRepo,
            $this->mercure,
            self::createStub(ResultHandler::class),
            $logger ?? self::createStub(LoggerInterface::class),
            $history ?? self::createStub(TaskFileHistoryRepository::class),
            new SessionMembers(),
            new TaskRegistry(),
            $stopped ?? self::stoppedRunLog(),
            new StoppedRunEvent(
                $this->jobRepo,
                new TaskRegistry(),
                $runEvents ?? self::createStub(TaskRunEventRecorder::class),
                $events ?? self::noStoredEvents(),
                self::createStub(ResultHandler::class),
            ),
            $laneStates ?? self::noProviderLaneStates(),
            endedOutputs: $endedOutputs,
            pause: $pause ?? new WorkPause(new DatabaseCompaction(__FILE__ . '/none.lock')),
            repeatedOptions: $repeatedOptions,
        );
    }

    /** An event repository that holds no row for any run. */
    private static function noStoredEvents(): EventRepository
    {
        $events = self::createStub(EventRepository::class);
        $events->method('hasJobEvent')->willReturn(Result::successWithBool(false));

        return $events;
    }

    /** Launch preserves the input and the handler result. */
    public function testLaunchForwardsTheInputAndReturnsTheHandlersResult(): void
    {
        $input = ['task_key' => TaskKeys::of(ConvertToMkv::class), 'target_paths' => ['/library/A']];
        $expected = Result::commandFailure('Launch refused.');
        $this->taskHandler = $this->createMock(TaskHandler::class);
        $this->taskHandler->expects(self::once())->method('launch')->with($input)->willReturn($expected);

        self::assertSame($expected, $this->service()->launch($input));
    }

    /** Delayed launch preserves the input, delay and handler result. */
    public function testDelayedLaunchPreservesTheDelayAndHandlersResult(): void
    {
        $input = ['task_key' => TaskKeys::of(ConvertToMkv::class), 'target_paths' => ['/library/A']];
        $expected = Result::successWithArray(['job_id' => 42]);
        $this->taskHandler = $this->createMock(TaskHandler::class);
        $this->taskHandler->expects(self::once())->method('launchDelayed')->with($input, 37)->willReturn($expected);

        self::assertSame($expected, $this->service()->launchDelayed($input, 37));
    }

    /**
 * @param list<string> $targetPaths
 * @param array<string, mixed> $options
 * @param array<string, mixed> $plan
 */
    private function job(
        int $id = 7,
        ?string $taskKey = null,
        string $status = 'running',
        int $percent = 0,
        array $targetPaths = ['/library/A'],
        string $triggerSource = 'manual',
        ?string $latestLogLine = null,
        ?string $errorMessage = null,
        int $resultTotal = 0,
        int $resultEvaluated = 0,
        int $resultFailed = 0,
        int $resultSkipped = 0,
        int $resultChanged = 0,
        array $options = ['update_version_tag' => 0],
        array $plan = [],
        ?int $workerPid = 0,
        ?string $cancelRequestedAt = null,
        ?string $canceledAt = null,
        string $queuedAt = 'now',
        ?string $startedAt = null,
        ?string $finishedAt = null,
        string $createdAt = 'now',
        string $updatedAt = 'now',
        string $workerStart = '',
    ): TaskJob {
        $taskKey ??= TaskKeys::of(ConvertToMkv::class);
        return new TaskJob(
            $id,
            $taskKey,
            $status,
            $percent,
            $targetPaths,
            $triggerSource,
            $latestLogLine,
            $errorMessage,
            $resultTotal,
            $resultEvaluated,
            $resultFailed,
            $resultSkipped,
            $resultChanged,
            $options,
            $plan,
            $workerPid,
            $cancelRequestedAt,
            $canceledAt,
            $queuedAt,
            $startedAt,
            $finishedAt,
            $createdAt,
            $updatedAt,
            workerStartMark: $workerStart,
        );
    }

    /** A run with item errors is already terminal when cancellation is requested. */
    public function testCancelPreservesCompletedWithErrors(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject(
            $this->job(status: 'completed_with_errors'),
        ));
        $this->lifecycleRepo->expects(self::never())->method('requestCancel');
        $this->lifecycleRepo->expects(self::never())->method('forceCancelFinalize');
        $this->mercure->expects(self::never())->method('publishJobQueued');

        $result = $this->service()->cancel(7);

        self::assertTrue($result->isSuccess());
        self::assertSame('completed_with_errors', $result->getValue()['status']);
        self::assertTrue($result->getValue()['already_terminal']);
    }

    /** Nothing can store the cancel while the database is compacted, and the run goes on, so the answer says so at once. */
    #[DataProvider('databasesThatAreHeld')]
    public function testACancelDuringACompactionSaysWhyItCannotBeMade(string $database): void
    {
        [$pause, $holder] = HeldWorkPause::compacting($this->createTemporaryDirectory('cancel-while-compacting'), sinceSeconds: 60, database: $database, pid: 99);
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->job(status: 'running', workerPid: self::DEAD_PID)));
        $this->lifecycleRepo->expects(self::never())->method('requestCancel');
        $this->lifecycleRepo->expects(self::never())->method('forceCancelFinalize');

        $result = $this->service(pause: $pause)->cancel(7);
        $holder->end();

        self::assertTrue($result->isFailure());
        self::assertSame(WorkPauseReason::DatabaseCompaction, $result->getFailureReason());
        self::assertSame(NameMark::fromStars('Tabularr is compacting its database, so it cannot cancel this task until that has finished. The task goes on. Press *Cancel Task* again in a few minutes.'), $result->getMessage());
    }

    /** @return iterable<string, array{string}> */
    public static function databasesThatAreHeld(): iterable
    {
        yield 'the main database, which holds the run' => ['main'];
        yield 'runtime.db, which holds the line on the Events page' => ['runtime'];
    }

    /** Between two steps of the compaction neither database is held, so the cancel is made then. */
    public function testACancelIsMadeBetweenTwoStepsOfTheCompaction(): void
    {
        [$pause, $holder] = HeldWorkPause::compacting($this->createTemporaryDirectory('cancel-while-compacting'), sinceSeconds: 60, database: '', pid: 99);
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->job(status: 'queued')));
        $this->lifecycleRepo->expects(self::once())->method('requestCancel')->willReturn(Result::successWithInt(1));
        $this->lifecycleRepo->method('forceCancelFinalize')->willReturn(Result::successWithInt(0));

        self::assertTrue($this->service(pause: $pause)->cancel(7)->isSuccess());
        $holder->end();
    }

    /** SQLite takes a compaction back when its process ends, so the run of Optimize Databases is ended before its cancel is stored. */
    public function testACancelOfTheCompactionEndsItBeforeTheCancelIsStored(): void
    {
        $folder = $this->createTemporaryDirectory('cancel-the-compaction');
        $compaction = new DatabaseCompaction($folder . '/compaction.lock');
        file_put_contents($folder . '/compact.php', '<?php require $argv[1] . "/vendor/autoload.php";
            $compaction = new App\Core\Database\DatabaseCompaction($argv[2]);
            $compaction->run(fn() => $compaction->locking(App\Core\Database\CompactedDatabase::Main, static function (): void { echo "held\n"; sleep(60); }));');
        $process = proc_open([PHP_BINARY, $folder . '/compact.php', dirname(__DIR__, 4), $folder . '/compaction.lock'], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        self::assertSame("held\n", fgets($pipes[1]));
        touch($folder . '/compaction.lock', time() - 60);
        $worker = ProcessIdentity::of(proc_get_status($process)['pid']);
        self::assertSame(CompactedDatabase::Main, $compaction->lockedDatabase());
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->job(status: 'running', workerPid: $worker->pid, workerStart: $worker->startMark)));
        $this->lifecycleRepo->expects(self::once())->method('requestCancel')->willReturnCallback(static function () use ($compaction): Result {
            self::assertFalse($compaction->isUnderWay(), 'The cancel would wait for the compaction it is to stop.');

            return Result::successWithInt(1);
        });
        $this->lifecycleRepo->method('forceCancelFinalize')->willReturn(Result::successWithInt(1));

        $result = $this->service(pause: new WorkPause($compaction, sapi: 'frankenphp'))->cancel(7);
        proc_close($process);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('canceled', $result->getValue()['status']);
    }

    // retry

    public function testRetryRejectsInvalidJobId(): void
    {
        $result = $this->service()->retry(0);
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Invalid task run ID', $result->getMessage());
    }

    public function testRetryOnMissingJobIsFileNotFound(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::commandFailure('no row'));

        $result = $this->service()->retry(7);

        self::assertTrue($result->isFileNotFoundFailure());
        self::assertStringContainsString('Task not found: #7', $result->getMessage());
    }

    /** A retry re-launches the same task/paths/options through TaskHandler. */
    /** Whoever retries a task reads why it is refused, so the refusal is a notice before it is logged. */
    public function testARefusedRetryIsANotice(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject(
            $this->job(taskKey: TaskKeys::of(ConvertToMp4::class), targetPaths: ['/library/X'], options: []),
        ));
        $this->taskHandler->method('launch')->willReturn(Result::invalidArgumentFailure('No Radarr is connected.', LogLevel::Warning));

        self::assertSame(LogLevel::Notice, $this->service()->retry(7)->getLogLevel());
    }

    public function testRetryRelaunchesWithTheJobsTaskPathsAndOptions(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject(
            $this->job(taskKey: TaskKeys::of(ConvertToMp4::class), targetPaths: ['/library/X'], options: ['update_version_tag' => 0]),
        ));

        $captured = null;
        $this->taskHandler->method('launch')->willReturnCallback(function (array $input) use (&$captured): Result {
            $captured = $input;
            return Result::successWithArray(['job_id' => 99, 'status' => 'queued']);
        });

        $result = $this->service()->retry(7);

        self::assertTrue($result->isSuccess());
        self::assertNotNull($captured);
        self::assertSame(TaskKeys::of(ConvertToMp4::class), $captured['task_key']);
        self::assertSame(['/library/X'], $captured['target_paths']);
        self::assertSame(['update_version_tag' => 0], $captured['options']);
        self::assertSame('manual', $captured['trigger_source']);
        self::assertSame([], $captured['preset_ids']);
    }

    /**
     * A whole-scope run's retry and its real run ask for the whole scope again, as the launch
     * key the launch writes back onto the job, and the option sanitizer never sees it.
     */
    public function testAWholeScopeRunIsRetriedAndRunForRealOverItsWholeScope(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject(
            $this->job(status: 'completed', taskKey: TaskKeys::of(ConvertToMp4::class), targetPaths: [], options: ['dry_run' => true, 'run_all' => true]),
        ));
        $launched = [];
        $this->taskHandler->method('launch')->willReturnCallback(static function (array $input) use (&$launched): Result {
            $launched[] = [$input['target_paths'], $input['run_all'], $input['options']];
            return Result::successWithArray(['job_id' => 99]);
        });

        self::assertTrue($this->service()->retry(7)->isSuccess());
        self::assertTrue($this->service()->runForReal(7)->isSuccess());

        self::assertSame([
            [[], true, ['dry_run' => true]],
            [[], true, ['dry_run' => false]],
        ], $launched);
    }

    /**
     * A finder's whole-run retry checks every file again, because a finder writes nothing and
     * a skipped file would drop out of the new run's findings. Other tasks keep the option.
     */
    public function testAFindersWholeRunRetryChecksEveryFileAgain(): void
    {
        $this->jobRepo->method('getById')->willReturnCallback(fn(int $id): Result => Result::successWithObject(
            $this->job(taskKey: $id === 7 ? TaskKeys::of(CheckVideoIntegrity::class) : TaskKeys::of(ConvertToMp4::class), options: ['skip_processed' => true]),
        ));
        $launched = [];
        $this->taskHandler->method('launch')->willReturnCallback(static function (array $input) use (&$launched): Result {
            $launched[] = $input['options'];
            return Result::successWithArray(['job_id' => 99]);
        });

        self::assertTrue($this->service()->retry(7)->isSuccess());
        self::assertTrue($this->service()->retry(8)->isSuccess());

        self::assertSame([['skip_processed' => false], ['skip_processed' => true]], $launched);
    }

    /** A launched retry reviews the run it retries, with the source `retry`, and says so live. */
    public function testALaunchedRetryReviewsTheRunItRetries(): void
    {
        $this->jobRepo = $this->createMock(TaskJobRepository::class);
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->job(status: 'failed')));
        $this->jobRepo->expects(self::once())->method('setReviewed')
            ->with([7], true, ReviewSource::Retry)
            ->willReturn(Result::successWithInt(1));
        $this->taskHandler->method('launch')->willReturn(Result::successWithArray(['job_id' => 99, 'status' => 'queued']));
        $this->mercure->expects(self::once())->method('publishJobsMutated')
            ->with(self::callback(static fn(TaskJobsMutatedEvent $event): bool => $event->toArray()['job_count'] === 1
                && $event->toArray()['reviewed'] === true))
            ->willReturn(Result::success());
        $this->lifecycleRepo->expects(self::never())->method('recordRetryOrigin');

        self::assertTrue($this->service()->retry(7)->isSuccess());
    }

    /** A run reviewed earlier changes nothing, so nothing is published. */
    public function testARetryOfAReviewedRunPublishesNothing(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->job(status: 'failed')));
        $this->taskHandler->method('launch')->willReturn(Result::successWithArray(['job_id' => 99]));
        $this->mercure->expects(self::never())->method('publishJobsMutated');

        self::assertTrue($this->service()->retry(7)->isSuccess());
    }

    /** A refused launch reviews nothing, because the user still has an unanswered error. */
    public function testARefusedRetryReviewsNothing(): void
    {
        $this->jobRepo = $this->createMock(TaskJobRepository::class);
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->job(status: 'failed')));
        $this->jobRepo->expects(self::never())->method('setReviewed');
        $this->taskHandler->method('launch')->willReturn(Result::invalidArgumentFailure('Library access is read only.'));

        self::assertTrue($this->service()->retry(7)->isInvalidArgumentFailure());
    }

    /** A retry folded into a queued job names its origin on that job. */
    public function testARetryFoldedIntoAQueuedJobNamesItsOriginThere(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->job(status: 'failed')));
        $this->taskHandler->method('launch')->willReturn(Result::successWithArray(['job_id' => 55, 'deduplicated' => true]));
        $this->lifecycleRepo->expects(self::once())->method('recordRetryOrigin')->with(55, 7)
            ->willReturn(Result::successWithInt(1));

        self::assertTrue($this->service()->retry(7)->isSuccess());
    }

    /** Retrying the failed files carries the origin and reviews the run, as a whole retry does. */
    public function testRetryingFailedFilesCarriesTheOriginAndReviewsTheRun(): void
    {
        $this->jobRepo = $this->createMock(TaskJobRepository::class);
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->job(status: 'completed_with_errors')));
        $this->jobRepo->expects(self::once())->method('setReviewed')
            ->with([7], true, ReviewSource::Retry)
            ->willReturn(Result::successWithInt(1));
        $this->mercure->method('publishJobsMutated')->willReturn(Result::success());
        $history = self::createStub(TaskFileHistoryRepository::class);
        $history->method('getFailedFilePathsForJob')->willReturn(Result::successWithArray(['/library/A/1.mkv']));
        $captured = [];
        $this->taskHandler->method('launch')->willReturnCallback(static function (array $input) use (&$captured): Result {
            $captured = $input;
            return Result::successWithArray(['job_id' => 99]);
        });

        $result = $this->service($history)->retryFailedFiles(7);

        self::assertTrue($result->isSuccess());
        self::assertSame(7, $captured['retry_of_job_id'] ?? null);
    }

    // cancel

    public function testRealRunKeepsScopeOptionsAndPlanAndDisablesDryRun(): void
    {
        $job = $this->job(
            status: 'completed_with_errors',
            targetPaths: ['/library/Movies'],
            options: ['dry_run' => true, 'update_version_tag' => 0, 'run_all' => false],
            plan: ['files' => [101]],
        );
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($job));
        $captured = [];
        $this->taskHandler->method('launch')->willReturnCallback(function (array $input) use (&$captured): Result {
            $captured = $input;
            return Result::successWithArray(['job_id' => 99]);
        });

        $result = $this->service()->runForReal(7);

        self::assertTrue($result->isSuccess());
        self::assertSame($job->taskKey, $captured['task_key']);
        self::assertSame($job->targetPaths, $captured['target_paths']);
        self::assertSame(['dry_run' => false, 'update_version_tag' => 0], $captured['options']);
        self::assertFalse($captured['run_all']);
        self::assertSame($job->plan(), $captured['plan']);
    }

    /** A Run for Real folded into a queued job names its dry run there, as a folded retry names its origin. */
    public function testARealRunFoldedIntoAQueuedJobNamesItsDryRunThere(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->job(status: 'completed', options: ['dry_run' => true])));
        $this->taskHandler->method('launch')->willReturn(Result::successWithArray(['job_id' => 55, 'deduplicated' => true]));
        $this->lifecycleRepo->expects(self::once())->method('recordRealRunOrigin')->with(55, 7)
            ->willReturn(Result::successWithInt(1));
        $this->lifecycleRepo->expects(self::never())->method('recordRetryOrigin');

        self::assertSame(['job_id' => 55, 'deduplicated' => true], $this->service()->runForReal(7)->getValue());
    }

    /** A Run for Real that queued its own job already names its dry run, so nothing is written after. */
    public function testARealRunWithItsOwnJobWritesNoLinkAfterTheLaunch(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->job(status: 'completed', options: ['dry_run' => true])));
        $this->taskHandler->method('launch')->willReturn(Result::successWithArray(['job_id' => 99, 'status' => 'queued']));
        $this->lifecycleRepo->expects(self::never())->method('recordRealRunOrigin');

        self::assertTrue($this->service()->runForReal(7)->isSuccess());
    }

    /**
     * A run that is no dry run, a dry run that failed or was canceled, and a dry run already
     * asked to stop run nothing for real.
     */
    public function testRealRunRejectsEndedOrStoppingOrNonDryJobsWithoutLaunching(): void
    {
        $this->jobRepo->method('getById')->willReturnOnConsecutiveCalls(
            Result::successWithObject($this->job(status: 'completed', options: ['dry_run' => false])),
            Result::successWithObject($this->job(status: 'running', options: ['dry_run' => false])),
            Result::successWithObject($this->job(status: 'failed', options: ['dry_run' => true])),
            Result::successWithObject($this->job(status: 'canceled', options: ['dry_run' => true])),
            Result::successWithObject($this->job(status: 'running', options: ['dry_run' => true], cancelRequestedAt: '2026-12-07T00:00:00Z')),
        );
        $this->taskHandler->method('launch')->willReturnCallback(static function (): Result {
            self::fail('An ineligible job must not launch.');
        });
        $this->lifecycleRepo->expects(self::never())->method('requestCancel');

        for ($i = 0; $i < 5; $i++) {
            self::assertTrue($this->service()->runForReal(7)->isInvalidArgumentFailure());
        }
    }

    /**
     * Run for Real on a dry run that still works launches the real run over the dry run's whole
     * scope and plan, the files it has not reached included, and then stops the dry run as
     * Cancel Task does. The launch comes first, so a refused launch leaves the dry run running.
     */
    public function testRealRunOfAWorkingDryRunTakesItsWholeScopeAndThenStopsIt(): void
    {
        $plan = ['entries' => [['path' => '/library/Show/Season 01/E01.mkv'], ['path' => '/library/Show/Season 01/E02.mkv'], ['path' => '/library/Show/Season 01/E03.mkv']]];
        $job = $this->job(
            status: 'running',
            percent: 33,
            targetPaths: ['/library/Show/Season 01'],
            resultTotal: 3,
            resultEvaluated: 1,
            options: ['dry_run' => true, 'update_version_tag' => 0],
            plan: $plan,
        );
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($job));
        $steps = [];
        $captured = [];
        $this->taskHandler->method('launch')->willReturnCallback(static function (array $input) use (&$captured, &$steps): Result {
            $captured = $input;
            $steps[] = 'launch';
            return Result::successWithArray(['job_id' => 99, 'status' => 'queued']);
        });
        $this->lifecycleRepo->expects(self::once())->method('requestCancel')->with(7)
            ->willReturnCallback(static function () use (&$steps): Result {
                $steps[] = 'stop';
                return Result::successWithInt(1);
            });
        $this->lifecycleRepo->method('forceCancelFinalize')->willReturn(Result::successWithInt(1));

        $result = $this->service()->runForReal(7);

        self::assertTrue($result->isSuccess());
        self::assertSame(['launch', 'stop'], $steps, 'The real run launches before the dry run stops.');
        self::assertSame(['/library/Show/Season 01'], $captured['target_paths']);
        self::assertSame($plan, $captured['plan'], 'The real run takes every file of the plan, not only the one the dry run reached.');
        self::assertSame(['dry_run' => false, 'update_version_tag' => 0], $captured['options']);
        self::assertSame(7, $captured['real_run_of_job_id']);
        $answer = $result->getValue();
        self::assertIsArray($answer);
        self::assertSame(99, $answer['job_id'] ?? null);
        self::assertTrue($answer['stopped_dry_run'] ?? null, 'The answer says the dry run was stopped.');
    }

    /**
     * Run for Real queues the real run behind the dry run, whose path it shares, and the stop
     * then ends the dry run's worker. A worker that is ended never chains into the next run,
     * so the stop starts the runs that wait itself, and the real run does not wait for the
     * background runner's next sweep. The worker here is a process this test starts, so the
     * one process the stop ends is its own.
     */
    public function testRunForRealStartsTheRealRunOnceTheStopHasEndedTheDryRunsWorker(): void
    {
        $child = proc_open([PHP_BINARY, '-r', 'sleep(60);'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        self::assertIsResource($child);
        try {
            $pid = proc_get_status($child)['pid'];
            $mark = '';
            for ($attempt = 0; $attempt < 50 && $mark === ''; $attempt++) {
                usleep(100_000);
                $mark = \App\Core\Process\ProcessIdentity::of($pid)->startMark;
            }
            $working = TaskJob::fromRow([
                'id' => 7, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'running',
                'options_json' => json_encode(['dry_run' => true]),
                'worker_pid' => $pid, 'worker_start_mark' => $mark,
            ])->getValue();
            self::assertInstanceOf(TaskJob::class, $working);
            self::assertTrue($working->isDryRun());
            self::assertSame(\App\Core\Process\ProcessPresence::Running, $working->worker()->presenceBySpawning());
            $this->jobRepo->method('getById')->willReturn(Result::successWithObject($working));
            $steps = [];
            $this->taskHandler = $this->createMock(TaskHandler::class);
            $this->taskHandler->method('launch')->willReturnCallback(static function () use (&$steps): Result {
                $steps[] = 'launch';
                return Result::successWithArray(['job_id' => 99, 'status' => 'queued']);
            });
            $this->taskHandler->expects(self::once())->method('startWaitingRuns')
                ->willReturnCallback(static function () use (&$steps): void {
                    $steps[] = 'start the runs that wait';
                });
            $this->lifecycleRepo->method('requestCancel')->willReturnCallback(static function () use (&$steps): Result {
                $steps[] = 'stop';
                return Result::successWithInt(1);
            });
            $this->lifecycleRepo->method('forceCancelFinalize')->willReturn(Result::successWithInt(1));

            $result = $this->service()->runForReal(7);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame(['launch', 'stop', 'start the runs that wait'], $steps);
            self::assertFalse(proc_get_status($child)['running'], 'The stop ended the dry run\'s worker.');
        } finally {
            proc_terminate($child);
            array_map(fclose(...), $pipes);
            proc_close($child);
        }
    }

    /**
     * Cancel asks a task worker on Windows to write the results its run holds before it ends the
     * worker, as SIGUSR1 does on Linux, with a Ctrl+Break of the hidden console the worker runs in.
     * The worker here starts as Tabularr starts one, through the same spawn, and holds a group of
     * results that it writes in its handler of the stop. Without the Ctrl+Break the worker was
     * ended at once and the group was lost.
     */
    #[\PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily('Windows')]
    public function testCancelLetsAWindowsWorkerWriteWhatItHoldsBeforeItEnds(): void
    {
        $directory = $this->createTemporaryDirectory('windows-worker-stop');
        $worker = $directory . '/worker.php';
        file_put_contents($worker, <<<'PHP'
            <?php
            [, $root, $records] = $argv;
            require $root . '/vendor/autoload.php';
            $probe = new class('holdsAGroup') extends \PHPUnit\Framework\TestCase {
                public function holdsAGroup(string $records): void
                {
                    $writes = new \App\Tasks\Batch\Progress\RunStopWrites(new \Tests\Support\Logging\SpyLogger(), self::createStub(\App\Core\Database\MainConnection::class));
                    (new \App\Tasks\Execution\RunStopSignal($writes, new \Tests\Support\Logging\SpyLogger()))->install();
                    $writes->hold(static function () use ($records): void {
                        file_put_contents($records . '/held.txt', 'written');
                    });
                    file_put_contents($records . '/worker.pid', (string) getmypid());
                    for ($i = 0; $i < 600; $i++) {
                        usleep(100_000);
                    }
                }
            };
            $probe->holdsAGroup($records);
            PHP);
        $root = dirname(__DIR__, 4);
        $command = '"' . PHP_BINARY . '" "' . $worker . '" "' . $root . '" "' . $directory . '"';
        // The spawn writes its script under the data root's runtime folder.
        putenv(\App\Config\AppDataRoot::ENV_VAR . '=' . $directory . '/data');
        \App\Config\AppDataRoot::resetForTests();
        try {
            $spawned = \App\Tasks\Execution\TaskWorkerLauncher::spawnOnWindows($command, $directory . '/worker.log', []);
        } finally {
            putenv(\App\Config\AppDataRoot::ENV_VAR);
            \App\Config\AppDataRoot::resetForTests();
        }
        self::assertTrue($spawned->isSuccess(), $spawned->getMessage());
        $pid = 0;
        for ($attempt = 0; $attempt < 300 && $pid === 0; $attempt++) {
            usleep(100_000);
            $pid = (int) @file_get_contents($directory . '/worker.pid');
        }
        self::assertGreaterThan(0, $pid, 'The worker did not start: ' . @file_get_contents($directory . '/worker.log'));
        try {
            $identity = \App\Core\Process\ProcessIdentity::of($pid);

            self::assertTrue($this->service()->terminateProcess($identity));

            self::assertSame('written', @file_get_contents($directory . '/held.txt'), 'The worker was ended before it wrote the results it held.');
            self::assertSame(\App\Core\Process\ProcessPresence::Gone, $identity->presence());
        } finally {
            \App\Core\Process\WindowsProcessTree::terminate($pid);
        }
    }

    /**
     * Cancel of a run a person started with bin/run.php in a console on Windows sends no
     * Ctrl+Break, because the person's other programs in that console would take it, so it waits
     * as long as it waits for a worker it asked to stop while the run reads the cancel between two
     * groups, writes what it holds, and ends itself. The process here ends itself 300 ms after it
     * finds the cancel. Without the wait it was ended at once and wrote nothing.
     */
    #[\PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily('Windows')]
    public function testCancelOfAConsoleRunOnWindowsWaitsForTheRunToEndItself(): void
    {
        $directory = $this->createTemporaryDirectory('windows-console-run-stop');
        $code = '[, $dir] = $argv; file_put_contents($dir . "/run.pid", (string) getmypid());'
            . 'for ($i = 0; $i < 600 && !is_file($dir . "/cancel.txt"); $i++) { usleep(50_000); }'
            . 'usleep(300_000); file_put_contents($dir . "/held.txt", "written");';
        $child = proc_open([PHP_BINARY, '-r', $code, '--', $directory], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        self::assertIsResource($child);
        try {
            $pid = 0;
            for ($attempt = 0; $attempt < 100 && $pid === 0; $attempt++) {
                usleep(50_000);
                $pid = (int) @file_get_contents($directory . '/run.pid');
            }
            self::assertGreaterThan(0, $pid);
            $identity = \App\Core\Process\ProcessIdentity::of($pid);
            file_put_contents($directory . '/cancel.txt', 'asked');

            self::assertTrue($this->service()->terminateProcess($identity, onTheCommandLine: true));

            self::assertSame('written', @file_get_contents($directory . '/held.txt'), 'The run was ended before it wrote the results it held.');
            self::assertSame(\App\Core\Process\ProcessPresence::Gone, $identity->presence());
        } finally {
            proc_terminate($child);
            array_map(fclose(...), $pipes);
            proc_close($child);
        }
    }

    /**
     * A run that writes into a person's own MKV holds the lock of {@see \App\Core\Process\InPlaceEdit}
     * until the file is as it was again. Ended after the usual two seconds, it would leave the file damaged.
     */
    #[\PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily('Windows')]
    public function testARunThatPutsAPersonsFileBackIsNotEndedBeforeItHas(): void
    {
        $directory = $this->createTemporaryDirectory('in-place-edit-stop');
        mkdir($directory . '/data/runtime', 0777, true);
        $code = '[, $dir] = $argv; $lock = fopen($dir . "/data/runtime/in-place-edit.lock", "c"); flock($lock, LOCK_SH); file_put_contents($dir . "/run.pid", (string) getmypid());'
            . 'for ($i = 0; $i < 600 && !is_file($dir . "/cancel.txt"); $i++) { usleep(50_000); }'
            . 'usleep(5_000_000); file_put_contents($dir . "/file.txt", "as it was");';
        $child = proc_open([PHP_BINARY, '-r', $code, '--', $directory], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        self::assertIsResource($child);
        putenv(\App\Config\AppDataRoot::ENV_VAR . '=' . $directory . '/data');
        \App\Config\AppDataRoot::resetForTests();
        try {
            $pid = 0;
            for ($attempt = 0; $attempt < 100 && $pid === 0; $attempt++) {
                usleep(50_000);
                $pid = (int) @file_get_contents($directory . '/run.pid');
            }
            self::assertGreaterThan(0, $pid);
            file_put_contents($directory . '/cancel.txt', 'asked');

            self::assertTrue($this->service()->terminateProcess(\App\Core\Process\ProcessIdentity::of($pid), onTheCommandLine: true));

            self::assertSame('as it was', @file_get_contents($directory . '/file.txt'), 'The run was ended while it put the file back.');
        } finally {
            putenv(\App\Config\AppDataRoot::ENV_VAR);
            \App\Config\AppDataRoot::resetForTests();
            proc_terminate($child);
            array_map(fclose(...), $pipes);
            proc_close($child);
        }
    }

    /**
     * A stop of a run whose worker is already gone frees the worker's place as well, so it
     * starts the runs that wait. A queued run held no place, so its cancel starts nothing.
     */
    public function testOnlyAStopOfAStartedRunStartsTheRunsThatWait(): void
    {
        foreach (['running' => 1, 'starting' => 1, 'queued' => 0] as $status => $starts) {
            $this->jobRepo = self::createStub(TaskJobRepository::class);
            $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->job(status: $status, workerPid: 0)));
            $this->lifecycleRepo = $this->createMock(TaskJobLifecycleRepository::class);
            $this->lifecycleRepo->method('requestCancel')->willReturn(Result::successWithInt(1));
            $this->lifecycleRepo->method('forceCancelFinalize')->willReturn(Result::successWithInt(1));
            $this->taskHandler = $this->createMock(TaskHandler::class);
            $this->taskHandler->expects(self::exactly($starts))->method('startWaitingRuns');

            self::assertTrue($this->service()->cancel(7)->isSuccess(), $status);
        }
    }

    /**
     * A second stop of a run whose worker went unheeded and is now gone ends the run, so it
     * starts the runs that wait too. A second stop that lost the race to a sweep ended nothing.
     */
    public function testASecondStopThatEndsTheRunStartsTheRunsThatWait(): void
    {
        foreach ([1 => 1, 0 => 0] as $ended => $starts) {
            $this->jobRepo = self::createStub(TaskJobRepository::class);
            $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->job(status: 'running', workerPid: 0, cancelRequestedAt: '2026-12-07 17:14:13')));
            $this->lifecycleRepo = $this->createMock(TaskJobLifecycleRepository::class);
            $this->lifecycleRepo->method('forceCancelFinalize')->willReturn(Result::successWithInt($ended));
            $this->taskHandler = $this->createMock(TaskHandler::class);
            $this->taskHandler->expects(self::exactly($starts))->method('startWaitingRuns');

            self::assertTrue($this->service()->cancel(7)->isSuccess(), (string) $ended);
        }
    }

    /** A dry run that waits in the queue is canceled before it starts, as Cancel Task cancels it. */
    public function testRealRunOfAWaitingDryRunCancelsItBeforeItStarts(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->job(status: 'queued', options: ['dry_run' => true])));
        $this->taskHandler->method('launch')->willReturn(Result::successWithArray(['job_id' => 99]));
        $this->lifecycleRepo->expects(self::once())->method('requestCancel')->with(7)->willReturn(Result::successWithInt(1));
        $this->lifecycleRepo->expects(self::once())->method('forceCancelFinalize')
            ->with(7, self::stringContains('before execution'))
            ->willReturn(Result::successWithInt(1));

        self::assertTrue($this->service()->runForReal(7)->isSuccess());
    }

    /**
     * A launch the real run is refused, such as one while Library Access is read only, answers
     * with the launch's own sentence and leaves the dry run running.
     */
    public function testARefusedRealRunLeavesTheWorkingDryRunRunning(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->job(status: 'running', options: ['dry_run' => true])));
        $refusal = Result::invalidArgumentFailure('Convert to MKV cannot run: Library Access is read only.', LogLevel::Warning);
        $this->taskHandler->method('launch')->willReturn($refusal);
        $this->lifecycleRepo->expects(self::never())->method('requestCancel');
        $this->lifecycleRepo->expects(self::never())->method('forceCancelFinalize');

        $result = $this->service()->runForReal(7);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame('Convert to MKV cannot run: Library Access is read only.', $result->getMessage());
    }

    /** A finished dry run is not stopped, so its Run for Real asks nothing of Cancel Task. */
    public function testRealRunOfAFinishedDryRunStopsNothing(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->job(status: 'completed', options: ['dry_run' => true])));
        $this->taskHandler->method('launch')->willReturn(Result::successWithArray(['job_id' => 99]));
        $this->lifecycleRepo->expects(self::never())->method('requestCancel');

        $result = $this->service()->runForReal(7);

        self::assertTrue($result->isSuccess());
        self::assertSame(['job_id' => 99], $result->getValue());
    }

    /**
     * A dry run that already has its real run answers a second Run for Real with that run's
     * number and launches nothing, whether it finished or was stopped by the first press, so a
     * second press or a second tab never runs its files twice.
     */
    public function testASecondRunForRealOfOneDryRunLaunchesNothing(): void
    {
        $this->jobRepo->method('getById')->willReturnOnConsecutiveCalls(
            Result::successWithObject($this->job(status: 'completed', options: ['dry_run' => true])),
            Result::successWithObject($this->job(status: 'running', options: ['dry_run' => true])),
        );
        $this->realRunIds = [12];
        $this->taskHandler->method('launch')->willReturnCallback(static function (): Result {
            self::fail('A dry run that has its real run must not launch another.');
        });
        $this->lifecycleRepo->expects(self::never())->method('requestCancel');

        foreach ([1, 2] as $press) {
            $result = $this->service()->runForReal(7);
            self::assertTrue($result->isInvalidArgumentFailure(), 'Press ' . $press);
            self::assertSame('Task #12 already runs dry run #7 for real.', $result->getMessage());
        }
    }

    /**
     * Two presses at once both find no real run before the launch, and the insert refuses the
     * second inside its write transaction. That answer stops nothing either.
     */
    public function testARealRunRefusedAtTheInsertStopsNothing(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->job(status: 'running', options: ['dry_run' => true])));
        $this->taskHandler->method('launch')->willReturn(Result::noOp('Task #12 already runs dry run #7 for real.'));
        $this->lifecycleRepo->expects(self::never())->method('requestCancel');

        $result = $this->service()->runForReal(7);

        self::assertTrue($result->isNoOp());
        self::assertSame('Task #12 already runs dry run #7 for real.', $result->getMessage());
    }

    public function testRealRunPropagatesLookupFailure(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::databaseFailure('Database unavailable.'));

        self::assertTrue($this->service()->runForReal(7)->isDatabaseFailure());
        self::assertTrue($this->service()->runForReal(0)->isInvalidArgumentFailure());
    }

    public function testCancelRejectsInvalidJobId(): void
    {
        $result = $this->service()->cancel(0);
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Invalid task run ID', $result->getMessage());
    }

    public function testCancelOnMissingJobIsFileNotFound(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::commandFailure('no row'));

        $result = $this->service()->cancel(7);

        self::assertTrue($result->isFileNotFoundFailure());
    }

    /** An already-terminal job is reported as such and never touches the lifecycle repo. */
    public function testCancelOnTerminalJobIsANoOpSuccess(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->job(status: 'completed')));
        $this->lifecycleRepo->expects($this->never())->method('requestCancel');
        $this->lifecycleRepo->expects($this->never())->method('forceCancelFinalize');

        $result = $this->service()->cancel(7);

        self::assertTrue($result->isSuccess());
        $data = $result->getValue();
        self::assertTrue($data['already_terminal']);
        self::assertSame('completed', $data['status']);
    }

    /** A prior unheeded cancel force-finalizes immediately, without a fresh requestCancel. */
    public function testCancelWithPriorRequestForceFinalizes(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject(
            $this->job(status: 'running', cancelRequestedAt: '2026-07-17T00:00:00Z'),
        ));
        $this->lifecycleRepo->expects($this->never())->method('requestCancel');
        $this->lifecycleRepo->expects($this->once())->method('forceCancelFinalize')
            ->with(7, $this->stringContains('unheeded'))
            ->willReturn(Result::success());
        $this->mercure->expects($this->once())->method('publishJobQueued')->with(7, TaskKeys::of(ConvertToMkv::class), 'canceled')
            ->willReturn(Result::success());

        $result = $this->service()->cancel(7);

        self::assertTrue($result->isSuccess());
        self::assertSame('canceled', $result->getValue()['status']);
    }

    /** A queued job cannot self-cancel, so it is force-finalized to 'canceled'. */
    public function testCancelOnQueuedJobForceFinalizesToCanceled(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->job(status: 'queued')));
        $this->lifecycleRepo->expects($this->once())->method('requestCancel')->with(7)->willReturn(Result::success());
        $this->lifecycleRepo->expects($this->once())->method('forceCancelFinalize')
            ->with(7, $this->stringContains('before execution'))
            ->willReturn(Result::success());

        $result = $this->service()->cancel(7);

        self::assertTrue($result->isSuccess());
        self::assertSame('canceled', $result->getValue()['status']);
    }

    /** A 'running' job whose worker is already dead (pid 0) is a ghost. Force-finalized. */
    public function testCancelOnGhostRunningJobForceFinalizesToCanceled(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject(
            $this->job(status: 'running', workerPid: 0),
        ));
        $this->lifecycleRepo->method('requestCancel')->willReturn(Result::success());
        $this->lifecycleRepo->expects($this->once())->method('forceCancelFinalize')
            ->with(7, $this->stringContains('worker process terminated'))
            ->willReturn(Result::success());

        $result = $this->service()->cancel(7);

        self::assertTrue($result->isSuccess());
        self::assertSame('canceled', $result->getValue()['status']);
    }

    /**
     * A run whose worker is gone when Cancel ends it never removed the output it was writing, as
     * large as the file it was to replace, so Cancel removes the outputs that worker was handed.
     */
    public function testCancelRemovesTheUnfinishedOutputsOfTheWorkerItFindsGone(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject(
            $this->job(status: 'running', workerPid: self::DEAD_PID),
        ));
        $this->lifecycleRepo->method('requestCancel')->willReturn(Result::successWithInt(1));
        $this->lifecycleRepo->method('forceCancelFinalize')->willReturn(Result::successWithInt(1));
        $outputs = $this->createMock(EndedOutputTemps::class);
        $outputs->expects($this->once())->method('removeOutputsOf')->with(self::DEAD_PID)->willReturn(new RemovedOutputs(files: 1));

        $result = $this->service(endedOutputs: $outputs)->cancel(7);

        self::assertSame('canceled', self::assertSucceeded($result)['status']);
    }

    /**
     * Stop of a run that read picture subtitles removed the track copy and the folder of pictures
     * Tesseract reads, which the log called "2 output files", so it names each by what it is.
     */
    public function testCancelNamesTheFilesAndTheFoldersOfPicturesItRemoved(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject(
            $this->job(status: 'running', workerPid: self::DEAD_PID),
        ));
        $this->lifecycleRepo->method('requestCancel')->willReturn(Result::successWithInt(1));
        $this->lifecycleRepo->method('forceCancelFinalize')->willReturn(Result::successWithInt(1));
        $outputs = self::createStub(EndedOutputTemps::class);
        $outputs->method('removeOutputsOf')->willReturn(new RemovedOutputs(files: 1, pictureFolders: 1));
        $lines = [];
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        self::assertSucceeded($this->service(endedOutputs: $outputs, logger: $logger)->cancel(7));

        self::assertContains('Removed 1 output file and 1 folder of pictures the canceled task run #7 left unfinished.', $lines);
    }

    /** A second Cancel that force-finalizes a run whose worker is gone removes its outputs too. */
    public function testAForcedCancelRemovesTheUnfinishedOutputsOfTheGoneWorker(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject(
            $this->job(status: 'running', cancelRequestedAt: '2026-07-17T00:00:00Z', workerPid: self::DEAD_PID),
        ));
        $this->lifecycleRepo->method('forceCancelFinalize')->willReturn(Result::successWithInt(1));
        $outputs = $this->createMock(EndedOutputTemps::class);
        $outputs->expects($this->once())->method('removeOutputsOf')->with(self::DEAD_PID)->willReturn(new RemovedOutputs());

        self::assertSucceeded($this->service(endedOutputs: $outputs)->cancel(7));
    }

    /** A run that never started has no worker and no output to remove. */
    public function testCancelingAQueuedRunRemovesNoOutput(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->job(status: 'queued', workerPid: self::DEAD_PID)));
        $this->lifecycleRepo->method('requestCancel')->willReturn(Result::successWithInt(1));
        $this->lifecycleRepo->method('forceCancelFinalize')->willReturn(Result::successWithInt(1));
        $outputs = $this->createMock(EndedOutputTemps::class);
        $outputs->expects($this->never())->method('removeOutputsOf');

        self::assertSucceeded($this->service(endedOutputs: $outputs)->cancel(7));
    }

    /**
     * A run Cancel Task ends says how far it got, so its event carries the last line the run
     * wrote, such as the files a purge removed, and the Task Monitor keeps showing it.
     */
    public function testACanceledRunsEventCarriesTheLastLineItWrote(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject(
            $this->job(status: 'running', latestLogLine: 'Removed 190,000 of 193,044 files.', workerPid: 0),
        ));
        $this->lifecycleRepo->method('requestCancel')->willReturn(Result::success());
        $this->lifecycleRepo->method('forceCancelFinalize')->willReturn(Result::success());
        $this->mercure->expects($this->once())->method('publishJobQueued')
            ->with(7, TaskKeys::of(ConvertToMkv::class), 'canceled', self::anything(), 'Removed 190,000 of 193,044 files.')
            ->willReturn(Result::success());

        self::assertTrue($this->service()->cancel(7)->isSuccess());
    }

    /**
     * A scan whose worker is gone ran no cleanup of its own, so the stop deletes the saved
     * rounds of every scan whose process is gone, which runtime.db would otherwise keep until
     * the next scan starts.
     */
    public function testStoppingARunWhoseWorkerIsGoneForgetsTheLaneStatesOfEndedScans(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject(
            $this->job(status: 'running', workerPid: 0),
        ));
        $this->lifecycleRepo->method('requestCancel')->willReturn(Result::success());
        $this->lifecycleRepo->method('forceCancelFinalize')->willReturn(Result::success());
        $laneStates = $this->createMock(ProviderLaneStateRepository::class);
        $laneStates->expects($this->once())->method('forgetRunsOfEndedScans')->with('')->willReturn(Result::successWithInt(2));

        self::assertTrue($this->service(laneStates: $laneStates)->cancel(7)->isSuccess());
    }

    /** A queued run started no scan, so its cancel reads no lane state. */
    public function testCancelingAQueuedRunForgetsNoLaneState(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->job(status: 'queued')));
        $this->lifecycleRepo->method('requestCancel')->willReturn(Result::success());
        $this->lifecycleRepo->method('forceCancelFinalize')->willReturn(Result::success());
        $laneStates = $this->createMock(ProviderLaneStateRepository::class);
        $laneStates->expects($this->never())->method('forgetRunsOfEndedScans');

        self::assertTrue($this->service(laneStates: $laneStates)->cancel(7)->isSuccess());
    }

    /**
     * Stop ends the worker before it can close the run, so the closing line says how far the
     * run got, read after the worker is gone, and the live log every process of the run
     * wrote becomes its saved log.
     */
    public function testAStoppedRunSaysHowFarItGotAndKeepsItsLiveLog(): void
    {
        $this->jobRepo->method('getById')->willReturn(
            Result::successWithObject($this->job(status: 'running', percent: 30, workerPid: 0)),
            Result::successWithObject($this->job(status: 'running', percent: 42, latestLogLine: 'Checked 56,000 of 133,482 files.', workerPid: 0)),
            Result::successWithObject($this->job(status: 'canceled', percent: 42, workerPid: 0)),
        );
        $this->lifecycleRepo->method('requestCancel')->willReturn(Result::success());
        $this->lifecycleRepo->expects($this->once())->method('forceCancelFinalize')
            ->with(7, 'Canceled (worker process terminated) at 42%. Last progress: Checked 56,000 of 133,482 files.')
            ->willReturn(Result::successWithInt(1));
        $directory = $this->createTemporaryDirectory('stopped-run');
        file_put_contents($directory . '/job-7.log.1', "[INFO] 2026-11-12 05:44:22.100 +00:00: first\n");
        file_put_contents($directory . '/job-7.log', "[INFO] 2026-11-12 05:44:32.100 +00:00: Checked 56,000 of 133,482 files.\n");
        file_put_contents($directory . '/job-7.children.log', json_encode([1.0, 'kept in the live log already']) . "\n");
        $repository = new RecordingTaskLogRepository();

        $result = $this->service(stopped: self::stoppedRunLog($directory, $repository))->cancel(7);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('canceled', $result->getValue()['status']);
        self::assertSame([[7, "[INFO] 2026-11-12 05:44:22.100 +00:00: first\n[INFO] 2026-11-12 05:44:32.100 +00:00: Checked 56,000 of 133,482 files."]], $repository->appended);
        self::assertSame([], glob($directory . '/job-7*') ?: [], 'the live log and the file of the children are removed');
    }

    /**
     * A stop whose closing write changed no row lost to a sweep that ended the run first, and
     * that sweep kept the log, so this stop keeps nothing and the log is not saved twice. The
     * event carries the percent the row holds.
     */
    public function testAStopThatLostTheRaceKeepsNoSecondCopy(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->job(status: 'running', percent: 42, workerPid: 0)));
        $this->lifecycleRepo->method('requestCancel')->willReturn(Result::success());
        $this->lifecycleRepo->method('forceCancelFinalize')->willReturn(Result::successWithInt(0));
        $this->lifecycleRepo->method('storedPercent')->willReturn(42);
        $published = [];
        $this->mercure->method('publishJobQueued')->willReturnCallback(function (int $jobId, string $taskKey, string $status, int $percent = 0) use (&$published): Result {
            $published[] = [$status, $percent];
            return Result::success();
        });
        $directory = $this->createTemporaryDirectory('stopped-run');
        file_put_contents($directory . '/job-7.log', "[INFO] 2026-11-12 05:44:32.100 +00:00: Checked 56,000 of 133,482 files.\n");
        $repository = new RecordingTaskLogRepository();

        $result = $this->service(stopped: self::stoppedRunLog($directory, $repository))->cancel(7);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $repository->appended);
        self::assertSame([['canceled', 42]], $published);
    }

    /**
     * A scan the user started whose worker the stop killed records its cancel row once,
     * with the sentence the worker writes for a cancel it handles itself.
     */
    public function testAStoppedRunWhoseWorkerDiedRecordsItsCancelRow(): void
    {
        $scan = TaskKeys::scan('scan');
        $this->jobRepo->method('getById')->willReturn(
            Result::successWithObject($this->job(taskKey: $scan, status: 'running', triggerSource: 'scan-all', workerPid: 0)),
            Result::successWithObject($this->job(taskKey: $scan, status: 'running', triggerSource: 'scan-all', workerPid: 0)),
            Result::successWithObject($this->job(taskKey: $scan, status: 'canceled', triggerSource: 'scan-all', workerPid: 0)),
        );
        $this->lifecycleRepo->method('requestCancel')->willReturn(Result::success());
        $this->lifecycleRepo->method('forceCancelFinalize')->willReturn(Result::successWithInt(1));
        $events = $this->createMock(EventRepository::class);
        $events->expects($this->once())->method('hasJobEvent')->with(7, EventType::TaskCanceled)->willReturn(Result::successWithBool(false));
        $label = (new TaskRegistry())->get($scan)?->getLabel();
        $runEvents = $this->createMock(TaskRunEventRecorder::class);
        $runEvents->expects($this->once())->method('finished')
            ->with(7, 'scan-all', self::anything(), 'canceled', sprintf("Canceled '%s'.", $label), null);

        $result = $this->service(runEvents: $runEvents, events: $events)->cancel(7);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('canceled', $result->getValue()['status']);
    }

    /** A worker that saw the request and ended the run itself stored the row already. */
    public function testAStoppedRunTheWorkerRecordedGetsNoSecondCancelRow(): void
    {
        $this->jobRepo->method('getById')->willReturn(
            Result::successWithObject($this->job(status: 'running', workerPid: 0)),
            Result::successWithObject($this->job(status: 'running', workerPid: 0)),
            Result::successWithObject($this->job(status: 'canceled', workerPid: 0)),
        );
        $this->lifecycleRepo->method('requestCancel')->willReturn(Result::success());
        $this->lifecycleRepo->method('forceCancelFinalize')->willReturn(Result::successWithInt(0));
        $events = self::createStub(EventRepository::class);
        $events->method('hasJobEvent')->willReturn(Result::successWithBool(true));
        $runEvents = $this->createMock(TaskRunEventRecorder::class);
        $runEvents->expects($this->never())->method('finished');

        self::assertTrue($this->service(runEvents: $runEvents, events: $events)->cancel(7)->isSuccess());
    }

    /** A queued run canceled before it started records a cancel row and no start row. */
    public function testACanceledQueuedRunRecordsACancelRowAndNoStartRow(): void
    {
        $scan = TaskKeys::scan('scan');
        $this->jobRepo->method('getById')->willReturn(
            Result::successWithObject($this->job(taskKey: $scan, status: 'queued', triggerSource: 'manual')),
            Result::successWithObject($this->job(taskKey: $scan, status: 'canceled', triggerSource: 'manual')),
        );
        // requestCancel() ends a waiting run itself, so the finalize after it changes no row.
        $this->lifecycleRepo->method('requestCancel')->willReturn(Result::successWithInt(1));
        $this->lifecycleRepo->method('forceCancelFinalize')->willReturn(Result::successWithInt(0));
        $events = self::createStub(EventRepository::class);
        $events->method('hasJobEvent')->willReturn(Result::successWithBool(false));
        $label = (new TaskRegistry())->get($scan)?->getLabel();
        $runEvents = $this->createMock(TaskRunEventRecorder::class);
        $runEvents->expects($this->never())->method('started');
        $runEvents->expects($this->once())->method('finished')
            ->with(7, 'manual', self::anything(), 'canceled', sprintf("Canceled '%s' before it started.", $label), null);

        $result = $this->service(runEvents: $runEvents, events: $events)->cancel(7);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('canceled', $result->getValue()['status']);
    }

    /** A queued run a worker started first is that worker's to record, so this cancel records nothing. */
    public function testAQueuedCancelThatLostTheRaceRecordsNoRow(): void
    {
        $this->jobRepo->method('getById')->willReturn(
            Result::successWithObject($this->job(status: 'queued')),
            Result::successWithObject($this->job(status: 'canceled', startedAt: '2026-11-17 23:30:05')),
        );
        $this->lifecycleRepo->method('requestCancel')->willReturn(Result::successWithInt(1));
        $this->lifecycleRepo->method('forceCancelFinalize')->willReturn(Result::successWithInt(1));
        $runEvents = $this->createMock(TaskRunEventRecorder::class);
        $runEvents->expects($this->never())->method('finished');

        self::assertTrue($this->service(runEvents: $runEvents)->cancel(7)->isSuccess());
    }

    /**
     * A run that ended between the page's read and the stop request leaves its worker alone,
     * because that worker may already be running the next run in the queue. The worker here
     * is a process this test starts, so the one process a wrong stop would end is its own.
     */
    public function testAStopThatArrivesAfterTheRunEndedSignalsNoWorker(): void
    {
        $child = proc_open([PHP_BINARY, '-r', 'sleep(60);'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        self::assertIsResource($child);
        try {
            $pid = proc_get_status($child)['pid'];
            $mark = '';
            for ($attempt = 0; $attempt < 50 && $mark === ''; $attempt++) {
                usleep(100_000);
                $mark = \App\Core\Process\ProcessIdentity::of($pid)->startMark;
            }
            $running = TaskJob::fromRow([
                'id' => 7, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'running',
                'worker_pid' => $pid, 'worker_start_mark' => $mark,
            ])->getValue();
            self::assertInstanceOf(TaskJob::class, $running);
            self::assertSame(\App\Core\Process\ProcessPresence::Running, $running->worker()->presenceBySpawning());
            $this->jobRepo->method('getById')->willReturn(
                Result::successWithObject($running),
                Result::successWithObject($this->job(status: 'completed', workerPid: $pid)),
            );
            $this->lifecycleRepo->expects($this->once())->method('requestCancel')->willReturn(Result::successWithInt(0));
            $this->lifecycleRepo->expects($this->never())->method('forceCancelFinalize');

            $result = $this->service()->cancel(7);

            self::assertTrue($result->isSuccess());
            self::assertTrue($result->getValue()['already_terminal'] ?? false);
            self::assertSame('completed', $result->getValue()['status']);
            self::assertTrue(proc_get_status($child)['running']);
        } finally {
            proc_terminate($child);
            array_map(fclose(...), $pipes);
            proc_close($child);
        }
    }

    /** A failing requestCancel is surfaced, not swallowed. */
    public function testCancelForwardsARequestCancelFailure(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->job(status: 'queued')));
        $this->lifecycleRepo->method('requestCancel')->willReturn(Result::commandFailure('db locked'));
        $this->lifecycleRepo->expects($this->never())->method('forceCancelFinalize');

        $result = $this->service()->cancel(7);

        self::assertTrue($result->isFailure());
        self::assertSame('db locked', $result->getMessage());
    }
}
