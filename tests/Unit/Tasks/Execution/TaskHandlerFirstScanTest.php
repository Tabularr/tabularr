<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Services\WorkFolderService;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\QueuedJobGate;
use App\Tasks\Execution\TaskConnectionPreflight;
use App\Tasks\Execution\TaskFirstScanGate;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskToolPreflight;
use App\Tasks\Execution\TaskWorkerLauncher;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\InMemoryLibraryFirstScans;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\NoWaitingScans;
use Tests\Support\ToolAvailabilityFactory;

/**
 * A launch on a library whose first scan has not finished: the browser gets a notice with
 * Run Anyway, the API runs with a warning, a schedule run is skipped with a warning, and Run
 * Now runs. A task whose connection is missing is refused before any of it.
 */
#[AllowMockObjectsWithoutExpectations]
final class TaskHandlerFirstScanTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private const string TASK_KEY = '0c0ffee1';

    /** @var array<string, mixed>|null The job row the launch created, or null when it created none. */
    private ?array $createdJob = null;

    private InMemoryLibraryFirstScans $firstScans;

    private StubConnectionRegistry $connections;

    /** Whether the launched task is a scan rather than a finder. */
    private bool $scan = false;

    protected function setUp(): void
    {
        $this->createdJob = null;
        $this->firstScans = InMemoryLibraryFirstScans::pending([['id' => 3, 'name' => 'Movies', 'path' => '/media/Movies']]);
        $this->connections = StubConnectionRegistry::allScanProviders();
    }

    public function testABrowserLaunchAnswersWithTheNoticeAndCreatesNoJob(): void
    {
        $value = self::assertSucceeded($this->launch([TaskFirstScanGate::NOTICE_INPUT => true]));

        self::assertSame(0, $value['job_id']);
        $notice = $value['first_scan_notice'] ?? null;
        self::assertIsArray($notice);
        self::assertSame(
            'The first scan of Movies has not finished. This task reads each file first, so it runs slower, and it finds no Sonarr, Radarr, Lidarr, or media server IDs.',
            $notice['message'] ?? null,
        );
        self::assertSame([['id' => 3, 'name' => 'Movies']], $notice['libraries'] ?? null);
        self::assertNull($this->createdJob);
    }

    public function testRunAnywayCreatesTheJobAndQueuesNothingExtra(): void
    {
        $value = self::assertSucceeded($this->launch([
            TaskFirstScanGate::NOTICE_INPUT => true,
            TaskFirstScanGate::ACKNOWLEDGED_INPUT => true,
        ]));

        self::assertSame(900, $value['job_id']);
        self::assertNull($this->createdJob['queue_message'] ?? null);
    }

    public function testAnApiLaunchRunsWithTheWarningInItsAnswer(): void
    {
        $value = self::assertSucceeded($this->launch());

        self::assertSame(900, $value['job_id']);
        self::assertIsString($value['first_scan_warning'] ?? null);
        self::assertStringStartsWith('The first scan of Movies has not finished.', $value['first_scan_warning']);
        self::assertNull($this->createdJob['queue_message'] ?? null);
    }

    #[DataProvider('scheduleTriggers')]
    public function testAScheduledRunIsSkippedWithAWarningNamingTheLibrary(string $triggerSource): void
    {
        $launched = $this->launch(['trigger_source' => $triggerSource]);

        self::assertTrue($launched->isFailure());
        self::assertSame(LogLevel::Warning, $launched->getLogLevel());
        self::assertSame(
            'Skipped a scheduled run of Find Things: the first scan of Movies has not finished. The next scheduled run tries again.',
            $launched->getMessage(),
        );
        self::assertNull($this->createdJob);
    }

    /** @return iterable<string, array{string}> */
    public static function scheduleTriggers(): iterable
    {
        yield 'a due run' => ['schedule'];
        yield 'a missed run made up' => ['schedule-catchup'];
    }

    public function testAScheduledRunGoesAheadOnceTheFirstScanFinished(): void
    {
        $this->firstScans = InMemoryLibraryFirstScans::none();

        $value = self::assertSucceeded($this->launch(['trigger_source' => 'schedule']));

        self::assertSame(900, $value['job_id']);
        self::assertArrayNotHasKey('first_scan_warning', $value);
    }

    public function testRunNowOnTheSchedulesPageRunsWithTheWarning(): void
    {
        $value = self::assertSucceeded($this->launch(['trigger_source' => 'schedule-manual']));

        self::assertSame(900, $value['job_id']);
        self::assertNull($this->createdJob['queue_message'] ?? null);
        self::assertStringStartsWith('The first scan of Movies has not finished.', Cast::toString($value['first_scan_warning'] ?? ''));
    }

    public function testALaunchOutsideThePendingLibraryHearsNothing(): void
    {
        $value = self::assertSucceeded($this->launch([TaskFirstScanGate::NOTICE_INPUT => true, 'target_paths' => ['/media/Series/a.mkv']]));

        self::assertSame(900, $value['job_id']);
        self::assertArrayNotHasKey('first_scan_warning', $value);
    }

    public function testATaskWhoseConnectionIsMissingIsRefusedFirst(): void
    {
        $this->connections = StubConnectionRegistry::withTypes('lidarr');

        $launched = $this->launch([TaskFirstScanGate::NOTICE_INPUT => true]);

        self::assertTrue($launched->isFailure());
        self::assertSame(
            'Find Things cannot run: no Radarr or Sonarr is connected. ' . TaskConnectionPreflight::FIX_HINT,
            $launched->getMessage(),
        );
        self::assertSame(LogLevel::Warning, $launched->getLogLevel());
        self::assertNull($this->createdJob);
    }

    /**
     * A scan a connection's trigger, the folder watcher, or Get Recent Changes from Managers and Servers queued leaves
     * out a library whose first scan has not started, and queues nothing when that is all.
     */
    #[DataProvider('heldSources')]
    public function testAScanNobodyAskedForSkipsALibraryWhoseFirstScanHasNotStarted(string $triggerSource): void
    {
        $this->firstScans = InMemoryLibraryFirstScans::notStarted([['library_id' => 3, 'name' => 'Movies', 'path' => '/media/Movies']]);
        $this->scan = true;

        $held = $this->launch(['trigger_source' => $triggerSource]);
        self::assertSame(ResultStatus::NoOp, $held->getStatus());
        self::assertSame(
            NameMark::fromStars('No scan was queued, because the first scan of Movies has not started. Start it on the *Media Table* or on the *Libraries* page in *Settings*.'),
            $held->getMessage(),
        );
        self::assertNull($this->createdJob);

        self::assertSame(900, self::assertSucceeded($this->launch(['trigger_source' => $triggerSource, 'target_paths' => ['/media/Movies/a.mkv', '/media/Series/b.mkv']]))['job_id']);
        self::assertSame(['/media/Series/b.mkv'], $this->createdJobValue('target_paths'));
    }

    /** @return iterable<string, array{string}> */
    public static function heldSources(): iterable
    {
        yield 'a Sonarr trigger' => ['sonarr'];
        yield 'a Bazarr trigger' => ['bazarr'];
        yield 'the folder watcher' => ['watch'];
        yield 'Get Recent Changes from Managers and Servers' => ['recent-changes'];
    }

    /**
     * A schedule's scan of only libraries whose first scan has not started starts no run, and
     * its warning, the one Events row, names the library and the button that starts the scan.
     */
    #[DataProvider('scheduleTriggers')]
    public function testAScheduledScanOfOnlyUnstartedLibrariesIsSkippedWithAWarning(string $triggerSource): void
    {
        $this->firstScans = InMemoryLibraryFirstScans::notStarted([['library_id' => 3, 'name' => 'Movies', 'path' => '/media/Movies']]);
        $this->scan = true;

        $held = $this->launch(['trigger_source' => $triggerSource, 'target_paths' => ['/media/Movies']]);

        self::assertTrue($held->isFailure());
        self::assertSame(LogLevel::Warning, $held->getLogLevel());
        self::assertSame(
            NameMark::fromStars('Skipped a scheduled run of Library Scan, because the first scan of Movies has not started. A scheduled scan waits until you press *Start First Scan* on the *Media Table* or on the *Libraries* page in *Settings*.'),
            $held->getMessage(),
        );
        self::assertNull($this->createdJob);
    }

    /** A schedule's scan reads the other libraries, and its job names each library it left out. */
    #[DataProvider('scheduleTriggers')]
    public function testAScheduledScanLeavesOutAnUnstartedLibraryAndItsJobNamesIt(string $triggerSource): void
    {
        $this->firstScans = InMemoryLibraryFirstScans::notStarted([['library_id' => 3, 'name' => 'Movies', 'path' => '/media/Movies']]);
        $this->scan = true;

        $value = self::assertSucceeded($this->launch(['trigger_source' => $triggerSource, 'target_paths' => ['/media/Movies', '/media/Series']]));

        self::assertSame(900, $value['job_id']);
        self::assertSame(['/media/Series'], $this->createdJobValue('target_paths'));
        $options = $this->createdJobValue('options');
        self::assertIsArray($options);
        self::assertSame(['Movies'], $options[TaskJob::LEFT_OUT_LIBRARIES_OPTION] ?? null);
    }

    /** A scheduled scan that leaves nothing out, and a watch scan that drops a folder, name no library. */
    public function testOnlyAScheduledScanThatLeftALibraryOutNamesOne(): void
    {
        $this->scan = true;
        $this->firstScans = InMemoryLibraryFirstScans::none();
        self::assertSucceeded($this->launch(['trigger_source' => 'schedule', 'target_paths' => ['/media/Movies', '/media/Series']]));
        $options = $this->createdJobValue('options');
        self::assertIsArray($options);
        self::assertArrayNotHasKey(TaskJob::LEFT_OUT_LIBRARIES_OPTION, $options);

        $this->firstScans = InMemoryLibraryFirstScans::notStarted([['library_id' => 3, 'name' => 'Movies', 'path' => '/media/Movies']]);
        self::assertSucceeded($this->launch(['trigger_source' => 'watch', 'target_paths' => ['/media/Movies/a', '/media/Series/b']]));
        $options = $this->createdJobValue('options');
        self::assertIsArray($options);
        self::assertArrayNotHasKey(TaskJob::LEFT_OUT_LIBRARIES_OPTION, $options);
    }

    /** A person's scan, a script's, and Run Now on a schedule go ahead, and so does any task that is not a scan. */
    public function testAPersonsScanAndATaskThatIsNotAScanGoAhead(): void
    {
        $this->firstScans = InMemoryLibraryFirstScans::notStarted([['library_id' => 3, 'name' => 'Movies', 'path' => '/media/Movies']]);
        $this->scan = true;
        foreach (['manual', 'script', 'schedule-manual'] as $source) {
            self::assertSame(900, self::assertSucceeded($this->launch(['trigger_source' => $source]))['job_id'], $source);
        }

        $this->scan = false;
        self::assertSame(900, self::assertSucceeded($this->launch(['trigger_source' => 'sonarr']))['job_id']);
    }

    /**
     * @param array<string, mixed> $input
     * @return Result<array<string, mixed>>
     */
    private function launch(array $input = []): Result
    {
        /** @var Result<array<string, mixed>> $launched */
        $launched = $this->handler()->launch([
            'task_key' => self::TASK_KEY,
            'target_paths' => ['/media/Movies/a.mkv'],
            'trigger_source' => 'manual',
            ...$input,
        ]);

        return $launched;
    }

    private function handler(): TaskHandler
    {
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturn($this->scan ? self::scanDefinition() : self::definition());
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
        $queue->method('findQueuedDuplicateJob')->willReturn(Result::successWithInt(0));
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $jobs->method('getById')->willReturn(Result::successWithObject(self::assertSucceeded(TaskJob::fromRow([
            'id' => 900, 'task_key' => self::TASK_KEY, 'status' => 'queued', 'target_paths_json' => '[]',
        ]))));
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
            new TaskConnectionPreflight($this->connections->providers()),
            TaskFirstScanGateFactory::over($this->firstScans),
            LibraryPathGuardFactory::withRoots(['/media']),
            FixedWritePolicy::readAndWrite(),
            new LaunchOptionSanitizer(self::createStub(LoggerInterface::class)),
            self::createStub(WorkFolderService::class),
            new NoWaitingScans(),
        );
    }

    /** One field of the job row the last launch created, or null when it created none. */
    private function createdJobValue(string $key): mixed
    {
        return $this->createdJob[$key] ?? null;
    }

    /** A Library Scan, a system task that runs the scan preset. */
    private static function scanDefinition(): TaskDefinition
    {
        return new TaskDefinition(self::TASK_KEY, 'App\Tasks\System\LibraryScan', 'Library Scan', 'desc', true, true, 1, TaskDefinition::SCOPE_SYSTEM, [], [], scanPreset: 'scan');
    }

    /** A finder that reads Sonarr or Radarr, writes nothing and runs alongside itself. */
    private static function definition(): TaskDefinition
    {
        return new TaskDefinition(
            self::TASK_KEY,
            'App\\Tasks\\User\\Find\\FindThings',
            'Find Things',
            'desc',
            true,
            true,
            4,
            TaskDefinition::SCOPE_USER,
            [],
            [],
            mutatesFiles: false,
            writesFiles: false,
            requiredConnections: [ConnectionRole::MediaManager],
            connectionKinds: [MediaKind::Series, MediaKind::Movie],
        );
    }
}
