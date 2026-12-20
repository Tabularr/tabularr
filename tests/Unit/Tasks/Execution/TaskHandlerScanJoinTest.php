<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\SameFileOnDisk;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Files\MediaFileRepository;
use App\Library\Services\WorkFolderService;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\History\JobListedFileRepository;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\QueuedJobGate;
use App\Tasks\Execution\Support\StoppedRunEvent;
use App\Tasks\Execution\Support\TaskEndNotifier;
use App\Tasks\Execution\TaskConnectionPreflight;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskToolPreflight;
use App\Tasks\Execution\TaskWorkerLauncher;
use App\Tasks\Jobs\ScanFoldersOwedRepository;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\StoppedRunLogs;
use Tests\Support\Tasks\StoredRuns;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\ToolAvailabilityFactory;

/**
 * Every source of a Library Scan adds its folders to a waiting scan of the same kind, over real
 * `jobs` rows, so a burst of launches behind a running scan leaves one waiting scan.
 *
 * Each source launches the way its caller does: the trigger hooks, the watcher, Sync Recent
 * Changes, the scan buttons, Save and Scan, the search bar, the API, backup restore, Keep as One
 * Title, Ask Connections to Rescan, and Check Files on Disk.
 */
#[AllowMockObjectsWithoutExpectations]
final class TaskHandlerScanJoinTest extends TestCase
{
    use AssertsResults;

    private const int RUNNING = 1;

    private SqliteConnection $db;
    private TaskHandler $handler;
    private MainDatabase $main;

    /** @var list<array{int, string}> Each run's event the open pages were sent, as its id and status. */
    private array $published = [];

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->main = $main;
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        (new RuntimeSchema())->ensure($this->db);
        $factory = new SqliteRunnerFactory();
        $results = new ResultHandler($logger);
        $registry = new TaskRegistry();
        $queue = new TaskQueueRepository($main, $factory, $logger, $registry, $results, sameFile: new SameFileOnDisk(null));
        $lifecycle = new TaskJobLifecycleRepository(new SystemMonotonicClock(), $main, $factory, $logger, $queue, new JobListedFileRepository($main, $factory, $logger), self::createStub(TaskEndNotifier::class), StoppedRunLogs::inDirectory(), self::createStub(StoppedRunEvent::class), self::createStub(\App\Tasks\Execution\Support\ClosingRunUpdate::class), self::createStub(\App\Tasks\Jobs\UnfinishedFirstScans::class));
        $gate = self::createStub(QueuedJobGate::class);
        $gate->method('claimNextEligible')->willReturn(null);
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(4);
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishJobQueued')->willReturnCallback(function (int $jobId, string $taskKey, string $status): Result {
            $this->published[] = [$jobId, $status];

            return Result::success();
        });
        $publisher->method('publishJobStartMoved')->willReturnCallback(function (int $jobId): Result {
            $this->published[] = [$jobId, 'start moved'];

            return Result::success();
        });

        $this->handler = new TaskHandler(
            $registry,
            new TaskJobRepository(new SystemMonotonicClock(), $main, $factory, $logger, $results, $registry),
            $lifecycle,
            $queue,
            self::createStub(TaskPresetRepository::class),
            self::createStub(TaskWorkerLauncher::class),
            self::createStub(MediaFileRepository::class),
            $results,
            $logger,
            $publisher,
            $config,
            $gate,
            new TaskToolPreflight(ToolAvailabilityFactory::configured()),
            new TaskConnectionPreflight(StubConnectionRegistry::allScanProviders()->providers()),
            TaskFirstScanGateFactory::none(),
            LibraryPathGuardFactory::withRoots(['/media/Movies', '/media/Series'], ['/work/Downloads']),
            FixedWritePolicy::readAndWrite(),
            new LaunchOptionSanitizer($logger),
            self::createStub(WorkFolderService::class),
            new ScanFoldersOwedRepository($main, $factory, $logger, $registry, $results, new SameFileOnDisk(null)),
        );

        // The first scan after a purge, running for hours with this process as its worker.
        StoredRuns::open($this->db);
        self::assertTrue($this->db->exec(sprintf(
            "INSERT INTO stored_runs (id, task_key, status, target_paths_json, trigger_source, origin, options_json, worker_pid, started_at)
             VALUES (%d, '%s', 'running', '[\"/media/Movies\",\"/media/Series\"]', 'scan-all', 'scan-all', '{\"scan_gates\":\"scan\"}', %d, CURRENT_TIMESTAMP)",
            self::RUNNING,
            TaskKeys::scan('scan'),
            getmypid(),
        )));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * The launch each source makes, by the name of its caller.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function automaticSources(): array
    {
        $plain = self::plain(...);

        return [
            'a Sonarr import hook'      => $plain('sonarr', ['writer_handover' => true, 'options' => []]),
            'a Radarr import hook'      => $plain('radarr', ['writer_handover' => true, 'options' => []]),
            'a Lidarr import hook'      => $plain('lidarr', ['writer_handover' => true, 'options' => []]),
            'a Bazarr hook on the file' => $plain('bazarr', ['writer_handover' => true, 'options' => []]),
            'a script trigger'          => $plain('script', ['origin' => 'script', 'writer_handover' => true, 'options' => []]),
            'the folder watcher'        => $plain('watch', ['scan_gates' => 'scan']),
            'Get Recent Changes from Managers and Servers'       => $plain('recent-changes', ['scan_gates' => 'scan']),
            'the API'                   => $plain('external', ['origin' => 'external', 'writer_handover' => true]),
            'a backup restore'          => $plain('auto'),
        ];
    }

    /**
     * Fifty events of one source behind the running scan leave one waiting scan, which holds every
     * folder, and each launch answers with that job.
     *
     * @param array<string, mixed> $input
     */
    #[DataProvider('automaticSources')]
    public function testABurstFromOneSourceLeavesOneWaitingScan(array $input): void
    {
        $jobIds = [];
        for ($episode = 1; $episode <= 50; $episode++) {
            $jobIds[] = $this->launch($input + ['target_paths' => [sprintf('/media/Series/Show %02d', $episode)]]);
        }

        self::assertCount(1, array_unique($jobIds));
        self::assertSame(1, $this->waitingScans());
        self::assertCount(50, $this->pathsOf($jobIds[0]));
    }

    /** A burst mixing every automatic source still leaves one waiting scan, which names each source. */
    public function testEveryAutomaticSourceJoinsTheSameWaitingScan(): void
    {
        $jobIds = [];
        $sources = self::automaticSources();
        foreach (array_values($sources) as $index => [$input]) {
            $jobIds[] = $this->launch($input + ['target_paths' => ['/media/Series/Show ' . $index]]);
            $jobIds[] = $this->launch($input + ['target_paths' => ['/media/Movies/Film ' . $index]]);
        }

        self::assertCount(1, array_unique($jobIds));
        self::assertSame(1, $this->waitingScans());
        self::assertCount(2 * count($sources), $this->pathsOf($jobIds[0]));
        $joins = $this->joinsOf($jobIds[0]);
        self::assertSame(1, $joins['sonarr'], 'The job counts the launch that created it apart from the joins.');
        self::assertSame(2, $joins['watch']);
    }

    /** The scan buttons, Save and Scan, and the search bar are a person's, and line up in one waiting scan of their own. */
    public function testAPersonsScansJoinEachOtherAndNoAutomaticScan(): void
    {
        $automatic = $this->launch(['task_key' => TaskKeys::scan('scan'), 'trigger_source' => 'sonarr', 'writer_handover' => true, 'target_paths' => ['/media/Series/A']]);

        $button = $this->launch(['task_key' => TaskKeys::scan('scan'), 'trigger_source' => 'manual', 'target_paths' => ['/media/Movies']]);
        $pathSave = $this->launch(['task_key' => TaskKeys::scan('scan'), 'trigger_source' => 'manual', 'target_paths' => ['/media/Series']]);
        $searchBar = $this->launch(['task_key' => TaskKeys::scan('scan'), 'trigger_source' => 'search-bar', 'scan_gates' => 'scan', 'target_paths' => ['/media/Series/B']]);

        self::assertNotSame($automatic, $button);
        self::assertSame($button, $pathSave);
        self::assertSame($button, $searchBar);
        self::assertSame(['/media/Movies', '/media/Series'], $this->pathsOf($button));
        self::assertSame(['/media/Series/A'], $this->pathsOf($automatic));
    }

    /** A targeted scan arriving while a scan of its library waits adds nothing, and its answer says so. */
    public function testAFolderAWaitingScanCoversAddsNothing(): void
    {
        $library = $this->launch(['task_key' => TaskKeys::scan('scan'), 'trigger_source' => 'auto', 'target_paths' => ['/media/Series']]);

        $answer = self::assertSucceeded($this->handler->launch(['task_key' => TaskKeys::scan('scan'), 'trigger_source' => 'sonarr', 'writer_handover' => true, 'target_paths' => ['/media/Series/Show/Season 01/E01.mkv']]));

        self::assertIsArray($answer);
        self::assertSame($library, Cast::toInt($answer['job_id'] ?? 0));
        self::assertTrue($answer['deduplicated'] ?? false);
        self::assertSame(['/media/Series'], $this->pathsOf($library));
    }

    /** A scan of every library covers every folder, so a burst arriving behind it adds nothing. */
    public function testAScanOfEveryLibraryCoversEveryFolder(): void
    {
        $everything = self::jobIdOf($this->handler->launch(['task_key' => TaskKeys::scan('scan'), 'trigger_source' => 'external', 'origin' => 'external', 'run_all' => true]));

        self::assertSame($everything, $this->launch(['task_key' => TaskKeys::scan('scan'), 'trigger_source' => 'watch', 'scan_gates' => 'scan', 'target_paths' => ['/media/Movies/One']]));
        self::assertSame([], $this->pathsOf($everything));
        self::assertSame(1, $this->waitingScans());
    }

    /** A scan of every library walks no work folder, so a folder in one waits as a scan of its own. */
    public function testAScanOfEveryLibraryDoesNotCoverAWorkFolder(): void
    {
        $everything = self::jobIdOf($this->handler->launch(['task_key' => TaskKeys::scan('scan'), 'trigger_source' => 'external', 'origin' => 'external', 'run_all' => true]));

        $workFolder = $this->launch(['task_key' => TaskKeys::scan('scan'), 'trigger_source' => 'external', 'origin' => 'external', 'target_paths' => ['/work/Downloads/New']]);

        self::assertNotSame($everything, $workFolder);
        self::assertSame(['/work/Downloads/New'], $this->pathsOf($workFolder));
        self::assertSame(2, $this->waitingScans());
    }

    /** A scan never grows into another kind: Scan & Update, Keep as One Title's, waits apart from a plain scan. */
    public function testAnotherKindOfScanWaitsApart(): void
    {
        $plain = $this->launch(['task_key' => TaskKeys::scan('scan'), 'trigger_source' => 'auto', 'target_paths' => ['/media/Movies/One']]);
        $update = $this->launch(['task_key' => TaskKeys::scan('scan-and-update'), 'trigger_source' => 'auto', 'scan_gates' => 'scan-and-update', 'target_paths' => ['/media/Movies/Two']]);
        $reread = $this->launch(['task_key' => TaskKeys::scan('scan'), 'trigger_source' => 'auto', 'scan_gates' => 'force-mediainfo', 'target_paths' => ['/media/Movies/Three']]);

        self::assertNotSame($plain, $update);
        self::assertNotSame($plain, $reread);
        self::assertSame($update, $this->launch(['task_key' => TaskKeys::scan('scan-and-update'), 'trigger_source' => 'auto', 'scan_gates' => 'scan-and-update', 'target_paths' => ['/media/Movies/Four']]));
        self::assertSame(['/media/Movies/Two', '/media/Movies/Four'], $this->pathsOf($update));
    }

    /** Ask Connections to Rescan's follow-up scans line up in one waiting scan of their kind. */
    public function testAskConnectionsToRescansScansJoinEachOther(): void
    {
        $input = ['task_key' => TaskKeys::scan('force-populate-servarr'), 'trigger_source' => 'auto', 'scan_gates' => 'force-populate-servarr'];
        $first = $this->launch($input + ['target_paths' => ['/media/Series/A']]);

        self::assertSame($first, $this->launch($input + ['target_paths' => ['/media/Series/B']]));
        self::assertSame(['/media/Series/A', '/media/Series/B'], $this->pathsOf($first));
    }

    /** Check Files on Disk finds its scans by their source, so it joins only its own. */
    public function testCheckFilesOnDiskJoinsOnlyItsOwnScan(): void
    {
        $input = ['task_key' => TaskKeys::scan('scan-and-update'), 'scan_gates' => 'scan-and-update'];
        $other = $this->launch($input + ['trigger_source' => 'auto', 'target_paths' => ['/media/Series/A']]);

        $own = $this->launch($input + ['trigger_source' => 'auto-missing', TaskHandler::JOINS_OWN_SOURCE_INPUT => true, 'target_paths' => ['/media/Series/B']]);

        self::assertNotSame($other, $own);
        self::assertSame($own, $this->launch($input + ['trigger_source' => 'auto-missing', TaskHandler::JOINS_OWN_SOURCE_INPUT => true, 'target_paths' => ['/media/Series/C']]));
        self::assertSame(['/media/Series/A'], $this->pathsOf($other));
    }

    /** A schedule's run keeps its own job, and a folder its waiting job covers adds nothing to it. */
    public function testAScheduleKeepsItsOwnRun(): void
    {
        $watch = $this->launch(['task_key' => TaskKeys::scan('scan'), 'trigger_source' => 'watch', 'scan_gates' => 'scan', 'target_paths' => ['/media/Movies/One']]);
        $schedule = $this->launch(['task_key' => TaskKeys::scan('scan'), 'trigger_source' => 'schedule', 'schedule_id' => 4, 'target_paths' => ['/media/Movies']]);

        self::assertNotSame($watch, $schedule);
        self::assertSame(['/media/Movies'], $this->pathsOf($schedule));
    }

    /** A launch that vouches for nothing joining a job that vouches for its files leaves the job vouching for none. */
    public function testAJoinNeverSpreadsAHandover(): void
    {
        $hook = $this->launch(['task_key' => TaskKeys::scan('scan'), 'trigger_source' => 'sonarr', 'writer_handover' => true, 'target_paths' => ['/media/Series/A/E01.mkv']]);
        self::assertSame(1, $this->db->querySingle('SELECT writer_handover FROM jobs WHERE id = ' . $hook));

        self::assertSame($hook, $this->launch(['task_key' => TaskKeys::scan('scan'), 'trigger_source' => 'watch', 'scan_gates' => 'scan', 'target_paths' => ['/media/Series/B']]));

        self::assertSame(0, $this->db->querySingle('SELECT writer_handover FROM jobs WHERE id = ' . $hook));
    }

    /** A delayed launch joins only a scan that waits as long, and moves its start out. */
    public function testADelayedLaunchJoinsAScanThatWaits(): void
    {
        $input = ['task_key' => TaskKeys::scan('scan'), 'trigger_source' => 'bazarr', 'writer_handover' => false, 'options' => []];
        $now = $this->launch($input + ['target_paths' => ['/media/Movies/One']]);
        $first = self::jobIdOf($this->handler->launchDelayed($input + ['target_paths' => ['/media/Movies/Two']], SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_SECONDS));

        self::assertNotSame($now, $first);
        self::assertSame($first, self::jobIdOf($this->handler->launchDelayed($input + ['target_paths' => ['/media/Movies/Three']], SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_SECONDS)));
        self::assertSame(['/media/Movies/Two', '/media/Movies/Three'], $this->pathsOf($first));
    }

    /**
     * 690 1: a delayed launch that joins a scan whose start has come, waiting behind the running
     * scan, moves that start later, so the open pages are told and drop the scan's card at once.
     */
    public function testADelayedLaunchThatMovesTheStartOfADueScanTellsTheOpenPages(): void
    {
        $input = ['task_key' => TaskKeys::scan('scan'), 'trigger_source' => 'bazarr', 'writer_handover' => false, 'options' => []];
        $first = self::jobIdOf($this->handler->launchDelayed($input + ['target_paths' => ['/media/Movies/Two']], SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_SECONDS));
        self::assertTrue($this->db->exec(sprintf("UPDATE jobs SET not_before = '%s' WHERE id = %d", DbClock::fromTimestamp(time() - 5), $first)));
        $this->published = [];

        self::assertSame($first, self::jobIdOf($this->handler->launchDelayed($input + ['target_paths' => ['/media/Movies/Three']], SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_SECONDS)));

        self::assertSame([[$first, 'start moved']], $this->published, 'The open pages were not told the scan waits again.');
    }

    /** A launch with no wait of its own leaves the start of the scan it joins, so nothing is sent. */
    public function testALaunchWithoutAWaitThatJoinsAScanTellsNothing(): void
    {
        $this->launch(self::plain('sonarr', ['target_paths' => ['/media/Series/A']])[0]);
        $this->published = [];

        $this->launch(self::plain('sonarr', ['target_paths' => ['/media/Series/B']])[0]);

        self::assertSame([], $this->published);
    }

    /** With no scan running or waiting, a launch starts its own scan as before. */
    public function testWithNothingWaitingALaunchQueuesItsOwnScan(): void
    {
        self::assertTrue($this->db->exec("UPDATE jobs SET status = 'completed', finished_at = CURRENT_TIMESTAMP WHERE id = " . self::RUNNING));

        $first = $this->launch(['task_key' => TaskKeys::scan('scan'), 'trigger_source' => 'sonarr', 'writer_handover' => true, 'target_paths' => ['/media/Series/A']]);

        self::assertGreaterThan(self::RUNNING, $first);
        self::assertSame(['/media/Series/A'], $this->pathsOf($first));
    }

    /**
     * @param array<string, mixed> $extra
     * @return array{array<string, mixed>}
     */
    private static function plain(string $source, array $extra = []): array
    {
        return [['task_key' => TaskKeys::scan('scan'), 'trigger_source' => $source, ...$extra]];
    }

    /** @param array<string, mixed> $input */
    private function launch(array $input): int
    {
        return self::jobIdOf($this->handler->launch($input));
    }

    /** @param Result<mixed> $launched */
    private static function jobIdOf(Result $launched): int
    {
        return Cast::toInt(Cast::toStringKeyedArray(self::assertSucceeded($launched))['job_id'] ?? 0);
    }

    private function waitingScans(): int
    {
        return Cast::toInt($this->db->querySingle("SELECT COUNT(*) FROM jobs WHERE status = 'queued'"));
    }

    /** @return list<string> */
    private function pathsOf(int $jobId): array
    {
        return Cast::toStringList(json_decode(Cast::toString($this->db->querySingle('SELECT ' . TaskJobRepository::TARGET_PATHS_COLUMN . ' FROM jobs WHERE id = ' . $jobId)), true));
    }

    /** @return array<string, int> */
    private function joinsOf(int $jobId): array
    {
        return self::assertSucceeded((new TaskJobRepository(new SystemMonotonicClock(), $this->main, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class), new ResultHandler(self::createStub(LoggerInterface::class)), new TaskRegistry()))->getById($jobId))->scanRequests();
    }
}
