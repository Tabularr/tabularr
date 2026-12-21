<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling;

use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Scheduling\Models\Schedule;
use App\Scheduling\ScheduledTaskLauncher;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Find\FindTracksLongerThanVideo;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\InMemoryMountPointRecord;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Fences {@see ScheduledTaskLauncher}, the single translation point between a
 * `schedules` row and {@see TaskHandler::launch()}.
 *
 * Everything here fails silently when it breaks, which is why it is worth pinning. A
 * schedule fires unattended: nobody is watching the launch, and the job it produces
 * reports success either way. The three shapes that matter:
 *
 * - `scan_gates` travels as a TOP-LEVEL launch key, not as an option. Lose the
 * promotion and a scheduled "Scan & Update" quietly runs as a plain scan. It still
 * succeeds, still reports correct results, it just stops doing the update work.
 * Leave it in `options` as well and TaskHandler warns about a non-overridable option
 * on every single tick.
 * - Target-path scope. An absent `target_paths` means "whole library", so both
 * directions hurt: dropping an explicit scope turns a one-folder schedule into a
 * full-library walk, and launching a scan with no resolvable paths walks everything
 * instead of reporting the misconfiguration.
 * - A no-op launch is an overlap skip (job id 0), not a failure. SchedulerRunner keys
 * its bookkeeping off that distinction.
 */
#[AllowMockObjectsWithoutExpectations]
final class ScheduledTaskLauncherTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAScheduledScanCoversALibraryAddedAfterTheScheduleWasSaved(): void
    {
        $series = $this->createTemporaryDirectory('schedule-series');
        $schedule = $this->schedule(taskKey: TaskKeys::scan('scan-and-update'));
        $movies = $this->createTemporaryDirectory('schedule-new-movies');
        $this->libraryRepository->expects(self::once())->method('listActivePaths')->with(null)
            ->willReturn(Result::successWithArray([$series, $movies]));
        $libraries = FixedLibraryRegistry::of([
            new \App\Config\Model\Library('series', 'Series', '', [new \App\Config\Model\LibraryPath($series, 'series', 1, null, false)]),
            new \App\Config\Model\Library('movies', 'Movies', '', [new \App\Config\Model\LibraryPath($movies, 'movie', 1, null, false)]),
        ]);
        $input = $this->captureLaunchInput($schedule);
        self::assertSame('schedule', $input['trigger_source']);
        self::assertSame([$series, $movies], $input['target_paths']);
        $runOptions = RunOptionsFactory::with(['directories' => $input['target_paths']]);
        self::assertFalse($runOptions->isRunAll());
        $scopeRepository = self::createStub(\App\Library\Files\MediaFileScopeRepository::class);
        $scopeRepository->method('hasLiveFilesUnderPath')->willReturn(Result::successWithBool(false));
        $scopeRepository->method('isStoredFile')->willReturn(Result::successWithBool(false));
        $scope = (new \App\Library\Scanner\ScanScopeResolver($runOptions, $libraries, new SpyLogger(), $scopeRepository, InMemoryMountPointRecord::noShares($scopeRepository)))->resolve();

        self::assertTrue($scope->coversEveryLibrary);
    }

    /**
     * Run Now and a schedule that came due both reach the launcher, so it refuses a person's
     * schedule of a task that can no longer run on one before the task engine sees it.
     */
    public function testAPersonsScheduleOfATaskThatCannotRunOnOneNeverReachesTheTaskEngine(): void
    {
        $this->capturedInput = [];

        $result = $this->launcher->launch($this->schedule(taskKey: TaskKeys::of(\App\Tasks\User\Convert\Remux::class), targetPaths: ['/media/series']), ScheduledTaskLauncher::TRIGGER_MANUAL);

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith('Remux can no longer run on a schedule, because it does the same work on every file at each run', ReaderMessage::of($result));
        self::assertSame([], $this->capturedInput);
    }

    /** A System Schedules row is not a person's schedule, so its task runs whatever it answers. */
    /**
     * A run that waits for the end of the startup wait is queued now with its start that much
     * later, and one with no wait starts as every schedule's run does.
     */
    public function testARunGivenAStartDelayIsQueuedToStartThatMuchLater(): void
    {
        $delays = [];
        $this->taskHandler->method('launchDelayed')->willReturnCallback(function (array $input, int $delay) use (&$delays): Result {
            $this->capturedInput = $input;
            $delays[] = $delay;

            return $this->launchOutcome;
        });
        $schedule = $this->schedule(taskKey: TaskKeys::scan('scan'), targetPaths: ['/media/series']);

        self::assertSame(1, $this->launcher->launch($schedule, ScheduledTaskLauncher::TRIGGER_SCHEDULE, 280)->getValue());
        self::assertSame([280], $delays);
        self::assertSame(['/media/series'], $this->capturedInput['target_paths']);

        self::assertSame(1, $this->launcher->launch($schedule)->getValue());
        self::assertSame([280], $delays, 'A run with no wait starts at once.');
    }

    public function testASystemScheduleOfSuchATaskStillLaunches(): void
    {
        $user = $this->schedule(taskKey: TaskKeys::of(\App\Tasks\System\InstallUpdateSystemTask::class));
        $system = new Schedule(
            id: $user->id,
            scheduleName: 'Install Update',
            kind: Schedule::KIND_SYSTEM,
            systemKey: 'made-up-system-row',
            taskKey: $user->taskKey,
            presetIds: [],
            options: [],
            targetPaths: [],
            intervalValue: 1,
            intervalUnit: 'days',
            anchorTime: null,
            enabled: true,
            nextDueAt: '2026-08-06 00:00:00',
            lastRunAt: null,
            lastJobId: null,
            createdAt: '2026-08-01 00:00:00',
            updatedAt: '2026-08-01 00:00:00',
        );

        self::assertSame($user->taskKey, $this->captureLaunchInput($system)['task_key']);
    }

    private TaskHandler&MockObject $taskHandler;
    private LibraryRepository&MockObject $libraryRepository;
    private ScheduledTaskLauncher $launcher;
    private SpyLogger $logger;

    /**
 * What the task engine reports back. Set by the outcome tests; everything else
 * takes the default of a clean launch.
 *
 * @var Result<mixed>
 */
    private Result $launchOutcome;

    /**
 * The input the task engine was last handed. Recorded on every launch rather than
 * per-test, so a single stub serves both the capture tests and the outcome tests.
 * Two competing `method('launch')` stubs would silently resolve to whichever was
 * registered first.
 *
 * @var array<mixed>
 */
    private array $capturedInput = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->taskHandler = $this->createMock(TaskHandler::class);
        $this->libraryRepository = $this->createMock(LibraryRepository::class);
        $this->launchOutcome = Result::successWithArray(['job_id' => 1]);
        $this->taskHandler->method('launch')->willReturnCallback(
            function (array $input): Result {
                $this->capturedInput = $input;

                return $this->launchOutcome;
            },
        );

        $logger = new SpyLogger();
        $this->logger = $logger;
        $this->launcher = new ScheduledTaskLauncher(
            $this->taskHandler,
            $this->libraryRepository,
            new ResultHandler($logger),
            $logger,
            new TaskRegistry(),
            new \App\Scheduling\UnschedulableTaskSchedules(new TaskRegistry(), self::createStub(\App\Tasks\Execution\TaskPresetRepository::class), new ResultHandler($logger), \Tests\Support\StubConnectionRegistry::allScanProviders()->providers()),
        );
    }

    // scan_gates promotion

    /**
 * The gates reach the launch input as a top-level key. TaskHandler forwards only
 * top-level `scan_gates` to the scan subprocess via env; an option by that name is
 * dropped instead, so a schedule configured to force a Servarr refresh would run a
 * plain discovery scan and report success.
 */
    public function testScanGatesIsPromotedToATopLevelLaunchKey(): void
    {
        // Scoped explicitly so this test turns only on the gates, not on path resolution.
        $input = $this->captureLaunchInput($this->schedule(
            taskKey     : TaskKeys::scan('scan-and-update'),
            options    : ['scan_gates' => 'scan,servarr'],
            targetPaths: ['/media/Movies'],
        ));

        self::assertSame('scan,servarr', $input['scan_gates'] ?? null);
    }

    /**
 * ...and is removed from `options` at the same time. Sending it in both places is
 * not harmless: TaskHandler rejects non-overridable per-run options with a warning,
 * so every scheduled scan would log one forever.
 */
    public function testScanGatesIsStrippedFromTheOptionsItWasPromotedOutOf(): void
    {
        $input = $this->captureLaunchInput($this->schedule(
            taskKey     : TaskKeys::scan('scan-and-update'),
            options    : ['scan_gates' => 'scan,servarr', 'dry_run' => true],
            targetPaths: ['/media/Movies'],
        ));

        self::assertSame(['dry_run' => true], $input['options'] ?? null);
    }

    /** A schedule with no gates set must not invent an empty `scan_gates` key. */
    public function testAScheduleWithoutGatesCarriesNoScanGatesKey(): void
    {
        $input = $this->captureLaunchInput($this->schedule(options: ['dry_run' => true]));

        self::assertArrayNotHasKey('scan_gates', $input);
    }

    /**
 * An empty or non-string value is neither promoted nor left behind. It is simply
 * dropped, which is the right reading of "no gates chosen": the task falls back to
 * its own defaults rather than being handed a gate string it cannot parse.
 */
    public function testABlankOrNonStringGateValueIsDroppedEntirely(): void
    {
        foreach (['', 0, null, ['scan']] as $bogus) {
            $input = $this->captureLaunchInput($this->schedule(
                taskKey     : TaskKeys::scan('scan'),
                options    : ['scan_gates' => $bogus],
                targetPaths: ['/media/Movies'],
            ));

            self::assertArrayNotHasKey('scan_gates', $input, 'Promoted a gate value that is not a gate string.');
            self::assertSame([], $input['options'] ?? null, 'Left the unusable gate value in options.');
        }
    }

    // Target-path scope

    /**
 * An explicit scope is used verbatim AND the library repository is never consulted.
 * The `never()` is the assertion that matters: resolving all active paths for a
 * schedule that named two folders turns a one-minute scan into a full-library walk
 * that still finishes successfully, so nothing but the runtime would give it away.
 */
    public function testAnExplicitScopeIsPassedThroughAndTheLibraryIsNeverConsulted(): void
    {
        $this->libraryRepository->expects($this->never())->method('listActivePaths');

        $input = $this->captureLaunchInput($this->schedule(
            taskKey     : TaskKeys::scan('scan'),
            targetPaths: ['/media/Movies', '/media/TV'],
        ));

        self::assertSame(['/media/Movies', '/media/TV'], $input['target_paths'] ?? null);
    }

    /**
 * A scan-family schedule with no explicit scope resolves all active library paths
 * at launch time, so the scope stays current as libraries are added or removed
 * rather than freezing whatever was active when the schedule was created.
 */
    public function testAnUnscopedScanScheduleResolvesTheActiveLibraryPathsAtLaunchTime(): void
    {
        $this->libraryRepository->method('listActivePaths')
            ->willReturn(Result::successWithArray(['/media/Movies', '/media/Music']));

        $input = $this->captureLaunchInput($this->schedule(taskKey: TaskKeys::scan('force-populate-plex')));

        self::assertSame(['/media/Movies', '/media/Music'], $input['target_paths'] ?? null);
    }

    /** Every member of the scan family gets that treatment, not just the base scan id. */
    public function testTheImplicitScopeAppliesToTheWholeScanFamily(): void
    {
        $this->libraryRepository->method('listActivePaths')
            ->willReturn(Result::successWithArray(['/media/Movies']));

        foreach ([
            TaskKeys::scan('scan'),
            TaskKeys::scan('scan-and-update'),
            TaskKeys::scan('force-populate-servarr'),
            TaskKeys::scan('force-populate-plex'),
            TaskKeys::scan('force-populate-jellyfin'),
            TaskKeys::scan('force-populate-emby'),
        ] as $taskKey) {
            $input = $this->captureLaunchInput($this->schedule(taskKey: $taskKey));

            self::assertSame(['/media/Movies'], $input['target_paths'] ?? null, $taskKey . ' lost its implicit scope.');
        }
    }

    /**
 * A non-scan task with no scope carries NO `target_paths` key at all. An empty
 * array is not the same thing: several tasks read an empty scope as "the whole
 * library", so materialising the key would silently widen the job.
 */
    public function testANonScanScheduleWithoutAScopeOmitsTheKeyRatherThanSendingAnEmptyList(): void
    {
        $this->libraryRepository->expects($this->never())->method('listActivePaths');

        $input = $this->captureLaunchInput($this->schedule(taskKey: TaskKeys::of(FindTracksLongerThanVideo::class)));

        self::assertArrayNotHasKey('target_paths', $input);
    }

    /** The scan-family gate governs only the implicit fallback. Explicit scope always wins. */
    public function testANonScanScheduleStillPassesAnExplicitScopeThrough(): void
    {
        $input = $this->captureLaunchInput($this->schedule(
            taskKey     : TaskKeys::of(FindTracksLongerThanVideo::class),
            targetPaths: ['/media/Movies'],
        ));

        self::assertSame(['/media/Movies'], $input['target_paths'] ?? null);
    }

    /**
 * A scan schedule that resolves to zero active paths must FAIL rather than launch.
 * Launching it unscoped is the damaging outcome: no `target_paths` means the whole
 * library, so a misconfigured or fully-disabled library set would trigger a full
 * walk on every tick instead of surfacing the misconfiguration.
 */
    public function testAScanScheduleWithNoActiveLibraryPathsFailsInsteadOfLaunchingUnscoped(): void
    {
        $this->libraryRepository->method('listActivePaths')
            ->willReturn(Result::successWithArray([]));
        $this->libraryRepository->method('listLibraries')
            ->willReturn(Result::successWithArray([['id' => 1, 'config_key' => 'tv', 'name' => 'TV', 'description' => '', 'kind' => 'library']]));
        $this->taskHandler->expects($this->never())->method('launch');

        // The scheduler logs the refusal it gets back, so the count includes that line.
        $result = $this->launcher->launch($this->schedule(taskKey: TaskKeys::scan('scan')));
        (new ResultHandler($this->logger))->log($result, __METHOD__);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('No active library paths', $result->getMessage());
        self::assertSame(['No active library paths for scan schedule "Test Schedule".'], $this->logger->messagesAt(LogLevel::Warning), 'A library whose every folder is gone is a fault, so it warns once, with the schedule\'s name.');
        self::assertSame([], $this->logger->messagesAt(LogLevel::Error));
    }

    /** A new install with no library is not at fault, so its scan schedules pass at debug and leave no Events row. */
    public function testAScanScheduleBeforeAnyLibraryExistsPassesQuietly(): void
    {
        $this->libraryRepository->method('listActivePaths')
            ->willReturn(Result::successWithArray([]));
        $this->libraryRepository->method('listLibraries')
            ->willReturn(Result::successWithArray([]));
        $this->taskHandler->expects($this->never())->method('launch');

        $result = $this->launcher->launch($this->schedule(taskKey: TaskKeys::scan('scan')));
        (new ResultHandler($this->logger))->log($result, __METHOD__);

        self::assertTrue($result->isFailure());
        self::assertSame(LogLevel::Debug, $result->getLogLevel());
        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning));
        self::assertSame([], $this->logger->messagesAt(LogLevel::Error));
    }

    /** A repository failure propagates too, rather than degrading into an unscoped launch. */
    public function testAFailedPathLookupPropagatesInsteadOfLaunchingUnscoped(): void
    {
        $this->libraryRepository->method('listActivePaths')
            ->willReturn(Result::databaseFailure('library_paths query failed'));
        $this->taskHandler->expects($this->never())->method('launch');

        $result = $this->launcher->launch($this->schedule(taskKey: TaskKeys::scan('scan')));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('library_paths query failed', $result->getMessage());
    }

    // The rest of the launch input

    /** The identifying keys, without which the job cannot be traced back to its schedule. */
    public function testTheLaunchInputIdentifiesTheTaskAndTheSchedule(): void
    {
        $input = $this->captureLaunchInput($this->schedule(id: 42, taskKey: TaskKeys::of(FindTracksLongerThanVideo::class)));

        self::assertSame(TaskKeys::of(FindTracksLongerThanVideo::class), $input['task_key'] ?? null);
        self::assertSame(42, $input['schedule_id'] ?? null);
    }

    /** Presets ride along in order when the schedule has them. */
    public function testPresetIdsArePassedThroughInOrder(): void
    {
        $input = $this->captureLaunchInput($this->schedule(presetIds: [7, 3, 9]));

        self::assertSame([7, 3, 9], $input['preset_ids'] ?? null);
    }

    /**
 * With no presets the key is omitted, not sent empty. An empty list reads as
 * "run zero presets", where the absent key means "use the task's own defaults".
 */
    public function testNoPresetsMeansNoPresetIdsKey(): void
    {
        $input = $this->captureLaunchInput($this->schedule(presetIds: []));

        self::assertArrayNotHasKey('preset_ids', $input);
    }

    /** An automatic tick is labeled 'schedule'. */
    public function testAnAutomaticTickIsTaggedAsAScheduleTrigger(): void
    {
        $input = $this->captureLaunchInput($this->schedule());

        self::assertSame('schedule', $input['trigger_source'] ?? null);
    }

    /**
 * "Run now" is tagged distinctly but takes the identical path. Same task id, same
 * options, same scope. Only the label differs, so the run history can tell an
 * unattended tick from a deliberate one.
 */
    public function testRunNowIsTaggedDistinctlyButOtherwiseTakesTheIdenticalPath(): void
    {
        $schedule = $this->schedule(taskKey: TaskKeys::of(FindTracksLongerThanVideo::class), options: ['dry_run' => true]);

        $auto = $this->captureLaunchInput($schedule);
        $manual = $this->captureLaunchInput($schedule, 'schedule-manual');

        self::assertSame('schedule-manual', $manual['trigger_source'] ?? null);
        unset($auto['trigger_source'], $manual['trigger_source']);
        self::assertSame($auto, $manual, 'Only the trigger label may differ between a tick and Run now.');
    }

    // Outcome mapping

    /**
 * The launched job id is read out of the payload. If that key drifted, this would
 * quietly return 0. Which the scheduler reads as an overlap skip, so the run would
 * look skipped and the schedule's last_job_id link (its whole run history) breaks.
 */
    public function testTheLaunchedJobIdIsReadOutOfThePayload(): void
    {
        $this->launchOutcome = Result::successWithArray(['job_id' => 1234]);

        $result = $this->launcher->launch($this->schedule());

        self::assertTrue($result->isSuccess());
        self::assertSame(1234, $result->getValue());
    }

    /** A payload that is not the expected shape degrades to 0 rather than throwing. */
    public function testAnUnexpectedPayloadShapeYieldsJobIdZeroRatherThanAnError(): void
    {
        $this->launchOutcome = Result::success('launched');

        $result = $this->launcher->launch($this->schedule());

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
    }

    /**
 * A no-op launch. The task engine reporting the work is already active. Is a
 * SUCCESS carrying job id 0, not a failure. The scheduler treats it as an overlap
 * skip; mapped to a failure instead, a schedule whose task simply runs long would
 * report an error on every tick.
 */
    public function testANoOpLaunchIsAnOverlapSkipNotAFailure(): void
    {
        $this->launchOutcome = Result::noOp('already active');

        $result = $this->launcher->launch($this->schedule());

        self::assertTrue($result->isSuccess(), 'A no-op launch must not surface as a failure.');
        self::assertSame(0, $result->getValue());
    }

    /**
 * A real failure stays a failure and names the schedule. Without the name the log
 * says only that "a" launch failed, which is useless when a dozen schedules tick
 * unattended against the same log file.
 */
    public function testAFailedLaunchIsReportedAgainstTheNamedSchedule(): void
    {
        $this->launchOutcome = Result::runtimeFailure('jobs insert failed');

        $result = $this->launcher->launch($this->schedule(scheduleName: 'Nightly Scan'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Nightly Scan', $result->getMessage());
        self::assertStringContainsString('jobs insert failed', $result->getMessage());
    }

    /**
 * The three outcome sentences, in full. Each is the only record a scheduled
 * run leaves of what happened, and each was asserted only by a fragment.
 * So the schedule name could lose its quotes, the job number could vanish,
 * and "already active" could stop saying which schedule it was about.
 */
    public function testTheOutcomeSentencesAreExact(): void
    {
        $this->launchOutcome = Result::successWithArray(['job_id' => 1234]);
        self::assertSame(
            'Schedule "Nightly Scan" launched job #1234.',
            $this->launcher->launch($this->schedule(scheduleName: 'Nightly Scan'))->getMessage(),
        );

        $this->launchOutcome = Result::noOp('already active');
        self::assertSame(
            'Launch was a no-op for schedule "Nightly Scan" (work already active).',
            $this->launcher->launch($this->schedule(scheduleName: 'Nightly Scan'))->getMessage(),
        );

        $this->launchOutcome = Result::runtimeFailure('jobs insert failed');
        self::assertSame(
            'Launch failed for schedule "Nightly Scan": jobs insert failed',
            $this->launcher->launch($this->schedule(scheduleName: 'Nightly Scan'))->getMessage(),
        );
    }

    /**
     * A refused launch is one Events row, the refusal itself. The scheduler logs the failure
     * this answers as well, so its restatement naming the schedule stays at debug.
     */
    public function testARefusedLaunchIsLoggedOnceAsTheRefusal(): void
    {
        $this->launchOutcome = Result::invalidArgumentFailure('Find Sample Files is a script task that is switched off. Switch it on in Settings → Script Tasks.', LogLevel::Warning);

        $result = $this->launcher->launch($this->schedule(scheduleName: 'Nightly Scan'));
        (new ResultHandler($this->logger))->log($result, __METHOD__);

        self::assertTrue($result->isFailure());
        self::assertSame(['Find Sample Files is a script task that is switched off. Switch it on in Settings → Script Tasks.'], $this->logger->messagesAt(LogLevel::Warning));
        self::assertSame([], $this->logger->messagesAt(LogLevel::Error));
    }

    /**
     * A schedule a settings file brought in may hold options of its own, which the launch reads
     * over its preset, so an option its task refuses on a schedule stops the launch there too.
     */
    public function testAScheduleWhoseOwnOptionsRepeatTheChangeNeverReachesTheTaskEngine(): void
    {
        $this->taskHandler->expects(self::never())->method('launch');

        $result = $this->launcher->launch($this->schedule(
            scheduleName: 'Nightly extract',
            taskKey: TaskKeys::of(\App\Tasks\User\Subtitles\ExtractSubtitles::class),
            options: ['overwrite_existing' => true],
        ));

        self::assertTrue($result->isFailure());
        self::assertSame(NameMark::fromStars('*Extract Subtitles* cannot run on a schedule with *Replace Existing Output Files* on, because each run extracts every subtitle again and moves the last copy to the trash.'), $result->getMessage());
    }

    /** Run Now shows the refusal to whoever pressed it, so that one is a notice. */
    public function testARefusedRunNowIsANotice(): void
    {
        $this->launchOutcome = Result::invalidArgumentFailure('No Radarr is connected.', LogLevel::Warning);

        self::assertTrue($this->launcher->launch($this->schedule(scheduleName: 'Nightly Scan'), ScheduledTaskLauncher::TRIGGER_MANUAL)->isFailure());
        self::assertContains('No Radarr is connected.', $this->logger->messagesAt(LogLevel::Notice));
        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning));
    }

    /**
 * A payload with no `job_id` yields 0, which the scheduler reads as an
 * overlap skip. Any other default would link the schedule's run history to
 * whatever job happened to have that id.
 */
    public function testAPayloadWithoutAJobIdYieldsZero(): void
    {
        $this->launchOutcome = Result::successWithArray(['queued' => true]);

        $result = $this->launcher->launch($this->schedule());

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
    }

    /**
 * The resolved scope reaches the launch input as a LIST. The repository
 * returns rows keyed however its query left them, and a gap in the keys
 * makes `target_paths` a JSON object instead of an array. Which every
 * consumer of the launch input reads as no scope at all.
 */
    public function testTheResolvedScopeIsReindexedIntoAList(): void
    {
        $this->libraryRepository->method('listActivePaths')
            ->willReturn(Result::successWithArray([3 => '/media/Movies', 7 => '/media/Music']));

        $input = $this->captureLaunchInput($this->schedule(taskKey: TaskKeys::scan('scan')));

        self::assertSame(['/media/Movies', '/media/Music'], $input['target_paths'] ?? null);
        self::assertIsArray($input['target_paths']);
        self::assertSame([0, 1], array_keys($input['target_paths']));
    }

    // Helpers

    /**
 * Runs a launch and returns the input the task engine was handed.
 *
 * @return array<mixed>
 */
    private function captureLaunchInput(Schedule $schedule, string $triggerSource = 'schedule'): array
    {
        $this->capturedInput = [];

        $result = $this->launcher->launch($schedule, $triggerSource);
        self::assertTrue($result->isSuccess(), 'Expected the launch to reach the task engine.');
        self::assertNotSame([], $this->capturedInput, 'The task engine was never handed an input.');

        return $this->capturedInput;
    }

    /**
 * @param list<int> $presetIds
 * @param array<string, mixed> $options
 * @param list<string> $targetPaths
 */
    private function schedule(
        int $id = 1,
        string $scheduleName = 'Test Schedule',
        ?string $taskKey = null,
        array $presetIds = [],
        array $options = [],
        array $targetPaths = [],
    ): Schedule {
        $taskKey ??= TaskKeys::of(FindTracksLongerThanVideo::class);
        return new Schedule(
            id           : $id,
            scheduleName : $scheduleName,
            kind         : Schedule::KIND_USER,
            systemKey    : null,
            taskKey       : $taskKey,
            presetIds    : $presetIds,
            options      : $options,
            targetPaths  : $targetPaths,
            intervalValue: 1,
            intervalUnit : 'days',
            anchorTime   : null,
            enabled      : true,
            nextDueAt    : '2026-08-06 00:00:00',
            lastRunAt    : null,
            lastJobId    : null,
            createdAt    : '2026-08-01 00:00:00',
            updatedAt    : '2026-08-01 00:00:00',
        );
    }
}
