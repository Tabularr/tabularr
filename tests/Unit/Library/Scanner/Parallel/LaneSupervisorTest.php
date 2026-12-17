<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner\Parallel;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Diagnostics\ProcessRole;
use App\Core\Logging\ConsoleOutput;
use App\Core\Models\LogLevel;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Scanner\Parallel\EnrichmentLane;
use App\Library\Scanner\Parallel\LaneInbox;
use App\Library\Scanner\Parallel\LaneScope;
use App\Library\Scanner\Parallel\LaneSupervisor;
use App\Library\Scanner\Parallel\ProviderLaneStateRepository;
use App\Library\ValueObjects\ScanPhase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Clock\UnbrokenTimes;
use Tests\Support\Files\WindowsReadDeny;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Scanner\ScanPhases;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Process lifecycle for the enrichment lanes: spawn, drain, join, degrade, terminate.
 *
 * Why this one spawns real processes
 *
 * Every other class in `Parallel/` is a value object or a pure decision and is tested as
 * one. This class is the opposite. It exists ONLY to own `proc_open`, the poll loop and
 * the termination escalation, so a test that mocks the process away would assert nothing
 * that has ever gone wrong here. What has gone wrong here is a parent that never reached
 * `join()` and left lanes running for five hours, and lanes whose closing summary was lost
 * to a race between the final write and the exit. Both are process facts.
 *
 * So the child is a real PHP process running a fake worker script written into a temporary
 * "app dir": {@see LaneSupervisor} resolves `bin/scan-enrich.php` under
 * `Config::getAppDir()`, which makes the worker substitutable without a seam in production
 * code. The fakes write the same NDJSON the real worker does and nothing else. No
 * database, no network. So these stay unit-speed.
 *
 * The stall watchdog inside `join()` is measured in minutes by design, so no test waits
 * for it. Its escalation is reached directly through {@see LaneSupervisor::terminateAll()},
 * and the one test of the watchdog itself crosses it on a {@see SettableMonotonicClock}.
 */
#[Group('process')]
final class LaneSupervisorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $appDir = '';
    private string $ipcDir = '';
    private SpyLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logger = new SpyLogger();
        $base = $this->createTemporaryDirectory('lane_supervisor') . '/lane_supervisor';
        $this->appDir = $base . '/app';
        $this->ipcDir = $base . '/ipc';
        mkdir($this->appDir . '/bin', 0777, true);
        mkdir($this->ipcDir, 0777, true);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    /**
     * The happy path end to end: the child is started, its scope reaches it on disk, its
     * events are forwarded, and its exit is reaped as a success.
     */
    public function testASpawnedLaneRunsToCompletionAndItsEventsReachTheParent(): void
    {
        $this->writeWorker(<<<'PHP'
            $scope = json_decode(file_get_contents(getenv('SCRIPTS_SCAN_ENRICH_SCOPE')), true);
            $out = $scope['progressFile'];
            file_put_contents($out, json_encode(['type' => 'progress', 'phase' => 'radarr', 'done' => 1, 'total' => 2, 'note' => 'half']) . "\n", FILE_APPEND);
            file_put_contents($out, json_encode(['type' => 'progress', 'phase' => 'radarr', 'done' => 2, 'total' => 2, 'note' => 'all']) . "\n", FILE_APPEND);
            exit(0);
            PHP);

        $supervisor = $this->makeSupervisor();
        $spawned = $supervisor->spawn([$this->scope()], $this->ipcDir);

        self::assertTrue($spawned->isSuccess(), $spawned->getMessage());
        self::assertSame(1, $spawned->getValue());

        $events = [];
        $supervisor->join($this->collector($events));

        self::assertSame(
            [[ScanPhases::of('radarr'), 'progress', 1, 2, 'half'], [ScanPhases::of('radarr'), 'progress', 2, 2, 'all']],
            $events,
        );

        $outcomes = $supervisor->outcomes();
        self::assertCount(1, $outcomes);
        self::assertTrue($outcomes[0]['ok']);
        self::assertSame(0, $outcomes[0]['exitCode']);

        $supervisor->shutdown();
    }

    /**
     * The child's command line names its lane after the script, which is what the memory
     * widget reads to show the row as a scan lane with its connection type rather than as
     * an unnamed CLI process. The child reports the argv it actually received.
     */
    public function testALaneChildsCommandLineNamesItsLane(): void
    {
        $this->writeWorker(<<<'PHP'
            $scope = json_decode(file_get_contents(getenv('SCRIPTS_SCAN_ENRICH_SCOPE')), true);
            file_put_contents(
                $scope['progressFile'],
                json_encode(['type' => 'progress', 'phase' => 'radarr', 'done' => 1, 'total' => 1, 'note' => json_encode($argv)]) . "\n",
                FILE_APPEND,
            );
            exit(0);
            PHP);

        $supervisor = $this->makeSupervisor();
        self::assertTrue($supervisor->spawn([$this->scope()], $this->ipcDir)->isSuccess());
        $events = [];
        $supervisor->join($this->collector($events));
        $supervisor->shutdown();

        self::assertCount(1, $events);
        /** @var list<string> $argv */
        $argv = json_decode((string) $events[0][4], true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(2, $argv);
        self::assertSame(ProcessRole::ScanLane, ProcessRole::fromScript(basename($argv[0])));
        self::assertSame('radarr', $argv[1]);
    }

    /**
     *  The child runs under its parent's memory ceiling, not the CLI php.ini's.
     *
     * A lane child is a fresh process, so it starts on the php.ini default, while the
     * ceiling the task worker runs under was applied with `ini_set()` and cannot be
     * inherited. Measured 2026-08-17: the Servarr lane died with
     * `Allowed memory size of 134217728 bytes exhausted` streaming a 38,000-item Radarr
     * catalog, on a worker holding 2048M; the parent then finished the same work inline
     * at a 309.9 MB peak. Every scan lost its parallel Servarr pass to a limit no
     * configuration had asked for.
     *
     * The child reports what it ACTUALLY got rather than what it was told, which is the
     * only version of this that can fail when the env var stops being applied.
     */
    public function testALaneChildInheritsTheParentsMemoryLimit(): void
    {
        $this->writeWorker(<<<'PHP'
            $scope = json_decode(file_get_contents(getenv('SCRIPTS_SCAN_ENRICH_SCOPE')), true);
            $limit = getenv('SCRIPTS_SCAN_ENRICH_MEMORY_LIMIT');
            if (is_string($limit) && $limit !== '') {
                ini_set('memory_limit', $limit);
            }
            file_put_contents(
                $scope['progressFile'],
                json_encode(['type' => 'progress', 'phase' => 'radarr', 'done' => 1, 'total' => 1, 'note' => (string)ini_get('memory_limit')]) . "\n",
                FILE_APPEND,
            );
            exit(0);
            PHP);

        $previous = (string) ini_get('memory_limit');
        $limit = ((int) ceil(memory_get_usage(true) / 1_048_576) + 321) . 'M';
        try {
            self::assertNotFalse(ini_set('memory_limit', $limit), 'The parent must apply its memory limit before spawning the lane.');
            $supervisor = $this->makeSupervisor();
            self::assertTrue($supervisor->spawn([$this->scope()], $this->ipcDir)->isSuccess());

            $events = [];
            $supervisor->join($this->collector($events));
            $supervisor->shutdown();
        } finally {
            ini_set('memory_limit', $previous);
        }

        self::assertCount(1, $events);
        self::assertSame(
            $limit,
            $events[0][4],
            'The lane child reported a different memory_limit than the parent it was spawned from.',
        );
    }

    /**
     * A lane child's database cache is the smaller of the lane's own ceiling and this
     * process's, so a small machine's Automatic cache reaches its lanes too, and a large
     * configured one does not.
     *
     * @return iterable<string, array{int, int}>
     */
    public static function parentCaches(): iterable
    {
        yield 'a 2 GB machine' => [30, 30];
        yield 'a large configured cache' => [400, SettingsRegistry::SCAN_LANE_CHILD_CACHE_MB];
    }

    #[DataProvider('parentCaches')]
    public function testALaneChildCachesNoMoreThanItsParentOrTheLaneCeiling(int $parentMb, int $expectedMb): void
    {
        $this->writeWorker(<<<'PHP'
            $scope = json_decode(file_get_contents(getenv('SCRIPTS_SCAN_ENRICH_SCOPE')), true);
            file_put_contents(
                $scope['progressFile'],
                json_encode(['type' => 'progress', 'phase' => 'radarr', 'done' => 1, 'total' => 1, 'note' => (string) getenv('SCRIPTS_LIBRARY_CACHE_MB')]) . "\n",
                FILE_APPEND,
            );
            exit(0);
            PHP);

        $supervisor = $this->makeSupervisor(libraryCacheMb: $parentMb);
        self::assertTrue($supervisor->spawn([$this->scope()], $this->ipcDir)->isSuccess());

        $events = [];
        $supervisor->join($this->collector($events));
        $supervisor->shutdown();

        self::assertCount(1, $events);
        self::assertSame((string) $expectedMb, $events[0][4]);
    }

    /**
     * A lane boots with its console silenced even when this process writes to its own,
     * because its stdout is the null device. The child reports what the app's own switch
     * decides, not what the variable says.
     */
    public function testALaneChildBootsSilencedWhenItsParentWritesToTheConsole(): void
    {
        $autoload = var_export(dirname(__DIR__, 5) . '/vendor/autoload.php', true);
        $this->writeWorker('require ' . $autoload . ";\n" . <<<'PHP'
            $scope = json_decode(file_get_contents(getenv('SCRIPTS_SCAN_ENRICH_SCOPE')), true);
            $verdict = App\Core\Logging\ConsoleOutput::isSilenced() ? 'silenced' : 'console';
            file_put_contents($scope['progressFile'], json_encode(['type' => 'progress', 'phase' => 'radarr', 'done' => 1, 'total' => 1, 'note' => $verdict]) . "\n", FILE_APPEND);
            exit(0);
            PHP);

        $previous = getenv(ConsoleOutput::ENV_VAR);
        putenv(ConsoleOutput::ENV_VAR . '=0');
        try {
            $supervisor = $this->makeSupervisor();
            self::assertTrue($supervisor->spawn([$this->scope()], $this->ipcDir)->isSuccess());
            $events = [];
            $supervisor->join($this->collector($events));
            $supervisor->shutdown();
        } finally {
            putenv($previous === false ? ConsoleOutput::ENV_VAR : ConsoleOutput::ENV_VAR . '=' . $previous);
        }

        self::assertCount(1, $events);
        self::assertSame('silenced', $events[0][4]);
    }

    /**
     * ...and the REAL worker applies it, which the test above cannot show.
     *
     * The fake worker written by this test applies the variable itself, so it proves the
     * value is delivered correctly and nothing more. The production entry point is a
     * separate file, and a delivered setting nobody reads is exactly the state this whole
     * fix started from. So the one line that reads it is asserted here.
     *
     * Before `cli_boot()`, because the boot allocates.
     */
    public function testTheRealLaneWorkerAppliesTheInheritedMemoryLimitBeforeBooting(): void
    {
        $worker = (string) file_get_contents(dirname(__DIR__, 5) . '/bin/scan-enrich.php');

        self::assertStringContainsString(
            'LaneSupervisor::memoryLimitEnvName()',
            $worker,
            'bin/scan-enrich.php no longer reads the inherited memory limit, so a lane child is '
            . 'back on the CLI php.ini default however much the worker was given.',
        );
        self::assertLessThan(
            (int) strpos($worker, 'cli_boot('),
            (int) strpos($worker, "ini_set('memory_limit'"),
            'The inherited limit must be applied BEFORE cli_boot(), which allocates.',
        );
    }

    /**
     *  The closing summary must survive the exit.
     *
     * A child writes its summary and exits immediately afterwards, so the poll that
     * notices the process is gone can easily be the same poll that has not yet read the
     * last bytes. `join()` answers that with one final drain AFTER the loop; without it
     * the counts a lane reports would vanish exactly when the lane finished fastest.
     */
    public function testALanesClosingSummaryIsReadEvenThoughItExitsImmediatelyAfterWritingIt(): void
    {
        $this->writeWorker(<<<'PHP'
            $scope = json_decode(file_get_contents(getenv('SCRIPTS_SCAN_ENRICH_SCOPE')), true);
            file_put_contents(
                $scope['progressFile'],
                json_encode(['type' => 'summary', 'phase' => 'radarr', 'counts' => ['matched' => 7], 'merge' => [5, 6], 'changed' => ['titles' => [5], 'volumes' => [6], 'entries' => [7], 'files' => [50]], 'servers' => ['jf' => ['read' => ['/media/tv'], 'pagesFailed' => 0, 'failedFolders' => []]]]) . "\n",
                FILE_APPEND,
            );
            exit(0);
            PHP);

        $supervisor = $this->makeSupervisor();
        self::assertTrue($supervisor->spawn([$this->scope()], $this->ipcDir)->isSuccess());

        $events = [];
        $supervisor->join($this->collector($events));

        self::assertSame(['matched' => 7], $supervisor->outcomes()[0]['counts']);
        self::assertSame([5, 6], $supervisor->outcomes()[0]['mergeTitleIds'], 'the titles the lane left for the final merge');
        self::assertSame(['titles' => [5], 'volumes' => [6], 'entries' => [7], 'files' => [50]], $supervisor->outcomes()[0]['changedRows']->toArray());
        self::assertSame(['jf' => ['read' => ['/media/tv'], 'pagesFailed' => 0, 'failedFolders' => []]], $supervisor->outcomes()[0]['serverReads']->toArray(), 'what a media server lane read, for the settle');
        self::assertGreaterThan(0.0, $supervisor->outcomes()[0]['seconds'], 'the job log names the lane that finished last');
        $supervisor->shutdown();
    }

    /**
     * A media server lane's summary reaches the parent as a `read` event with the titles and files
     * it read, so its finished row says so when the lane ends rather than when every lane joins.
     * Another lane's summary gives none.
     */
    public function testAMediaServerLanesSummaryReachesTheParentAsWhatItRead(): void
    {
        $this->writeWorker(<<<'PHP'
            $scope = json_decode(file_get_contents(getenv('SCRIPTS_SCAN_ENRICH_SCOPE')), true);
            $phase = str_contains($scope['progressFile'], 'jellyfin') ? 'jellyfin' : 'radarr';
            file_put_contents($scope['progressFile'], json_encode(['type' => 'end', 'phase' => $phase, 'note' => '']) . "\n" . json_encode(['type' => 'summary', 'phase' => $phase, 'counts' => ['titles' => 4, 'files' => 12], 'merge' => [], 'changed' => []]) . "\n", FILE_APPEND);
            exit(0);
            PHP);

        $supervisor = $this->makeSupervisor();
        self::assertTrue($supervisor->spawn([$this->scope('jellyfin'), $this->scope('radarr')], $this->ipcDir)->isSuccess());

        $events = [];
        $supervisor->join($this->collector($events));

        $reads = array_values(array_filter($events, static fn(array $event): bool => $event[1] === 'read'));
        self::assertSame([[ScanPhases::of('jellyfin'), 'read', 4, 12, '']], $reads);
        $supervisor->shutdown();
    }

    /**
     * The connections a lane could not read ride on its summary into the scan's run watch, so the
     * scan's closing line names them though the lane ran in a process of its own.
     */
    public function testTheConnectionsALaneCouldNotReadReachTheScansWatch(): void
    {
        $this->writeWorker(<<<'PHP'
            $scope = json_decode(file_get_contents(getenv('SCRIPTS_SCAN_ENRICH_SCOPE')), true);
            file_put_contents(
                $scope['progressFile'],
                json_encode(['type' => 'summary', 'phase' => 'radarr', 'counts' => [], 'merge' => [], 'changed' => [], 'notRead' => [
                    'failed' => ['Lab Radarr' => ['address' => '192.168.1.201:7878', 'failure' => 'refused', 'credential' => 'API key']],
                    'leftOut' => ['Lab Jellyfin' => ['since' => '2026-12-10 16:46:39', 'failure' => 'Lab Jellyfin did not answer at 192.168.1.201:8096; nothing is accepting connections there.']],
                ]]) . "\n",
                FILE_APPEND,
            );
            exit(0);
            PHP);

        $watch = new \App\Connections\Registry\ConnectionRunWatch(
            \Tests\Support\Connections\ConnectionReaches::with(self::createStub(\App\Connections\Registry\ConnectionHealthLedger::class), self::createStub(Config::class), []),
            self::createStub(\App\Connections\Registry\ConnectionRegistry::class),
        );
        $watch->begin();
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn($this->appDir);
        $config->method('getLibraryCacheSizeMb')->willReturn(64);
        $supervisor = new LaneSupervisor(new SystemMonotonicClock(), $config, $this->logger, null, null, $watch);
        self::assertTrue($supervisor->spawn([$this->scope()], $this->ipcDir)->isSuccess());
        $events = [];
        $supervisor->join($this->collector($events));
        $supervisor->shutdown();

        self::assertSame(
            'Lab Radarr and Lab Jellyfin could not be read, so nothing was read from them. Nothing is accepting connections at 192.168.1.201:7878. '
            . UnbrokenTimes::in('Lab Jellyfin was left out because it has been unavailable since 2026-12-10 16:46:39. Lab Jellyfin did not answer at 192.168.1.201:8096; nothing is accepting connections there.'),
            $watch->sentences('nothing was read from it', 'nothing was read from them'),
        );
    }

    /**
     * A drain that lands while the child holds its write lock reads nothing and loses nothing.
     *
     * `LaneProgressWriter` appends under `LOCK_EX`, which Windows enforces as a byte range
     * lock, so a plain read during an append fails with errno 13. The CLI bootstrap turns that
     * warning into a fatal error, which stopped a 7,263-file Scan & Update and left its lane
     * children running. The handler below mirrors that bootstrap, so any warning fails here.
     */
    public function testADrainDuringTheChildsWriteLockWaitsForTheNextPoll(): void
    {
        $this->writeWorker(<<<'PHP'
            $scope = json_decode(file_get_contents(getenv('SCRIPTS_SCAN_ENRICH_SCOPE')), true);
            $out = $scope['progressFile'];
            file_put_contents($out, json_encode(['type' => 'progress', 'phase' => 'radarr', 'done' => 1, 'total' => 2, 'note' => 'before']) . "\n", FILE_APPEND | LOCK_EX);
            $handle = fopen($out, 'ab');
            flock($handle, LOCK_EX);
            file_put_contents($out . '.locked', '');
            $deadline = microtime(true) + 20;
            while (!is_file($out . '.release') && microtime(true) < $deadline) {
                usleep(10000);
            }
            fwrite($handle, json_encode(['type' => 'progress', 'phase' => 'radarr', 'done' => 2, 'total' => 2, 'note' => 'after']) . "\n");
            fflush($handle);
            flock($handle, LOCK_UN);
            fclose($handle);
            exit(0);
            PHP);

        $supervisor = $this->makeSupervisor();
        self::assertTrue($supervisor->spawn([$this->scope()], $this->ipcDir)->isSuccess());
        $progressFile = $this->ipcDir . '/lane_radarr_progress.ndjson';
        try {
            $this->assertALockedDrainWaits($supervisor, $progressFile);
        } finally {
            if (is_dir($this->ipcDir)) {
                file_put_contents($progressFile . '.release', '');
            }
            $supervisor->shutdown();
        }
    }

    private function assertALockedDrainWaits(LaneSupervisor $supervisor, string $progressFile): void
    {
        $deadline = microtime(true) + 20;
        while (!is_file($progressFile . '.locked') && microtime(true) < $deadline) {
            usleep(10000);
        }
        self::assertFileExists($progressFile . '.locked', 'the child never took its write lock');

        $events = [];
        $warnings = [];
        // The CLI runs at E_ALL, and PHP 8.5 raises the failed read as a notice.
        $reporting = error_reporting(E_ALL);
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            if (error_reporting() & $severity) {
                $warnings[] = $message;
            }
            return true;
        });
        try {
            $supervisor->drain($this->collector($events));
        } finally {
            restore_error_handler();
            error_reporting($reporting);
        }

        self::assertSame([], $warnings, 'a locked progress file is not an error');
        self::assertSame([], $events, 'the drain reads nothing while the lock is held');

        file_put_contents($progressFile . '.release', '');
        $supervisor->join($this->collector($events));

        self::assertSame(
            [[ScanPhases::of('radarr'), 'progress', 1, 2, 'before'], [ScanPhases::of('radarr'), 'progress', 2, 2, 'after']],
            $events,
            'every line arrives exactly once after the lock is released',
        );
        self::assertTrue($supervisor->outcomes()[0]['ok']);
    }

    /**
     * A lane that dies is not a scan that dies. The exit code and the stderr tail are
     * captured for the summary log, `ok` goes false, and `join()` returns normally. What
     * the lane missed is picked up by the next scan's gap-fill predicate.
     */
    public function testALaneThatExitsNonZeroDegradesInsteadOfFailingTheScan(): void
    {
        $this->writeWorker(<<<'PHP'
            fwrite(STDERR, 'lidarr refused the connection');
            exit(3);
            PHP);

        $supervisor = $this->makeSupervisor();
        self::assertTrue($supervisor->spawn([$this->scope()], $this->ipcDir)->isSuccess());

        $events = [];
        $supervisor->join($this->collector($events));

        $outcome = $supervisor->outcomes()[0];
        self::assertFalse($outcome['ok']);
        self::assertSame(3, $outcome['exitCode']);
        self::assertStringContainsString('lidarr refused the connection', $outcome['message']);
        self::assertStringContainsString(
            'The scan continues without it',
            implode("\n", $this->logger->messagesAt(LogLevel::Warning)),
            'A degraded lane must say so at warning level.',
        );

        $supervisor->shutdown();
    }

    /**
     *  The zombie-lane guard. A child that ignores its work and sleeps must not outlive
     * the scan: a survivor holds a SQLite connection against the database the next scan
     * wants to write, which is how a lane once kept a scan "running" for five hours.
     *
     * Asserted on the process itself rather than on a flag, because a flag would pass
     * against a supervisor that merely stopped looking.
     */
    public function testAHungLaneIsTerminatedRatherThanLeftHoldingTheDatabase(): void
    {
        $this->writeWorker(<<<'PHP'
            sleep(600);
            PHP);

        $supervisor = $this->makeSupervisor();
        self::assertTrue($supervisor->spawn([$this->scope()], $this->ipcDir)->isSuccess());

        $supervisor->terminateAll();

        $outcome = $supervisor->outcomes()[0];
        self::assertFalse($outcome['ok'], 'A terminated lane never reports success.');
        self::assertSame('terminated', $outcome['message']);
        self::assertStringContainsString(
            'Terminating the',
            implode("\n", $this->logger->messagesAt(LogLevel::Warning)),
            'Killing a lane is not something to do quietly.',
        );

        // And it really is gone. TerminateAll() must not simply stop tracking it.
        self::assertFalse($this->anyChildStillRunning($supervisor));

        $supervisor->shutdown();
    }

    /**
     * `shutdown()` runs from the scan's `finally`, including when the parent's own phase
     * threw, so it has to clear this run's IPC files rather than leave a scope file per
     * scan behind for ever.
     */
    public function testShutdownRemovesTheRunsIpcDirectory(): void
    {
        $this->writeWorker('exit(0);');

        $supervisor = $this->makeSupervisor();
        self::assertTrue($supervisor->spawn([$this->scope()], $this->ipcDir)->isSuccess());
        self::assertFileExists($this->ipcDir . '/lane_radarr_scope.json');

        $events = [];
        $supervisor->join($this->collector($events));
        $supervisor->shutdown();

        self::assertDirectoryDoesNotExist($this->ipcDir);
    }

    /**
     * A missing worker script is reported as a failure rather than a started lane, so the
     * coordinator can fall back to the sequential path instead of waiting on a child that
     * was never there.
     */
    public function testAMissingWorkerScriptIsReportedRatherThanSpawned(): void
    {
        $supervisor = $this->makeSupervisor();

        $spawned = $supervisor->spawn([$this->scope()], $this->ipcDir);

        self::assertTrue($spawned->isFailure());
        self::assertStringContainsString('scan-enrich.php', $spawned->getMessage());
    }

    /**
     * The memory limit's whole contract: never more than the limit at once, and every lane
     * still runs in this scan. Asserted on the children's own clocks, because the
     * supervisor's bookkeeping could agree with itself while the processes overlapped.
     */
    public function testAtMostTheLimitRunAtOnceAndEveryLaneStillRuns(): void
    {
        $this->writeTimedWorker(0.3);

        $supervisor = $this->makeSupervisor();
        $spawned = $supervisor->spawn(
            [$this->scope('radarr'), $this->scope('sonarr'), $this->scope('plex')],
            $this->ipcDir,
            1,
            'held for the test',
        );

        self::assertTrue($spawned->isSuccess(), $spawned->getMessage());
        self::assertSame(3, $spawned->getValue(), 'A queued lane is accepted, not dropped.');
        self::assertSame(1, $supervisor->runningCount());
        self::assertSame(2, $supervisor->queuedCount());

        $events = [];
        $supervisor->join($this->collector($events));

        $outcomes = $supervisor->outcomes();
        self::assertSame(['radarr', 'sonarr', 'plex'], array_map(static fn(array $o): string => $o['lane']->value, $outcomes));
        foreach ($outcomes as $outcome) {
            self::assertTrue($outcome['ok'], $outcome['lane']->value . ' did not complete.');
        }

        [, $radarrEnd] = $this->laneTimes('radarr');
        [$sonarrStart, $sonarrEnd] = $this->laneTimes('sonarr');
        [$plexStart] = $this->laneTimes('plex');
        self::assertGreaterThanOrEqual($radarrEnd, $sonarrStart, 'Sonarr started while Radarr still ran.');
        self::assertGreaterThanOrEqual($sonarrEnd, $plexStart, 'Plex started while Sonarr still ran.');

        $supervisor->shutdown();
    }

    /**
     * A lane that writes more to stderr than a pipe holds still runs to its end, because the
     * supervisor reads its stderr as it goes. A Windows pipe holds about 4 KB, and a lane booting
     * on an install whose library paths are missing writes a warning for each one before it works.
     */
    public function testALaneThatWritesMuchToStderrStillFinishes(): void
    {
        $this->writeWorker(<<<'PHP'
            $scope = json_decode(file_get_contents(getenv('SCRIPTS_SCAN_ENRICH_SCOPE')), true);
            fwrite(STDERR, str_repeat('Library path does not exist: /media/missing. The folder does not exist.' . PHP_EOL, 1000));
            file_put_contents($scope['progressFile'], json_encode(['type' => 'summary', 'phase' => 'radarr', 'counts' => ['updated' => 1], 'merge' => [], 'changed' => []]) . PHP_EOL, FILE_APPEND);
            exit(0);
            PHP);

        $clock = new SettableMonotonicClock();
        $supervisor = $this->makeSupervisor($clock);
        self::assertTrue($supervisor->spawn([$this->scope('radarr')], $this->ipcDir)->isSuccess());
        $events = [];
        $ticks = 0;
        $supervisor->join($this->collector($events), static function () use ($clock, &$ticks): void {
            // Twenty seconds of waiting, then the watchdog's window, so a blocked lane ends the join.
            if (++$ticks > 80) {
                $clock->advance(SettingsRegistry::SCAN_LANE_STALL_TIMEOUT_SECONDS);
            }
        });

        $outcome = $supervisor->outcomes()[0];
        self::assertTrue($outcome['ok'], 'The lane was stopped: ' . $outcome['message']);
        self::assertSame(['updated' => 1], $outcome['counts']);
        $supervisor->shutdown();
    }

    /**
     * A metadata provider's lane starts at once whatever the limit, a join can wait for the
     * other lanes while it runs on, and what the parent posts reaches its inbox.
     */
    public function testAProviderLaneStartsBesideTheLimitAndRunsOnPastAJoinOfTheOthers(): void
    {
        $this->writeWorker(sprintf(<<<'PHP'
            $ipc = %s;
            if ($argv[1] === 'thetvdb') {
                $deadline = microtime(true) + 20;
                while (!str_contains((string) @file_get_contents($ipc . '/lane_thetvdb_inbox.ndjson'), '"done"') && microtime(true) < $deadline) {
                    usleep(20000);
                }
                file_put_contents($ipc . '/thetvdb.inbox', (string) file_get_contents($ipc . '/lane_thetvdb_inbox.ndjson'));
            } else {
                usleep(200000);
            }
            exit(0);
            PHP, var_export($this->ipcDir, true)));

        $supervisor = $this->makeSupervisor();
        $provider = new LaneScope(
            lane: ScanPhases::lane('thetvdb'),
            titlePaths: [],
            scanDirectories: [],
            cancelJobId: 0,
            parentPid: getmypid() === false ? 0 : getmypid(),
            progressFile: $this->ipcDir . '/lane_thetvdb_progress.ndjson',
            providerPass: 'changed',
            inboxFile: $this->ipcDir . '/lane_thetvdb_inbox.ndjson',
        );
        self::assertTrue($supervisor->spawn([$this->scope('radarr'), $this->scope('sonarr'), $provider], $this->ipcDir, 1)->isSuccess());
        self::assertSame(2, $supervisor->runningCount(), 'The provider lane is not held by the limit.');
        self::assertSame(1, $supervisor->queuedCount());

        $events = [];
        $sources = static fn(EnrichmentLane $lane): bool => !$lane->isMetadataProvider();
        $supervisor->join($this->collector($events), null, $sources);
        self::assertFalse($supervisor->hasRunningChildren($sources));
        self::assertTrue($supervisor->hasRunningChildren(), 'The join of the other lanes left the provider lane running.');

        $supervisor->post(LaneInbox::TITLES, ['/media/Series/New Show']);
        $supervisor->post(LaneInbox::DONE);
        $supervisor->join($this->collector($events));

        self::assertCount(3, array_filter($supervisor->outcomes(), static fn(array $o): bool => $o['ok']));
        self::assertSame(
            ['{"type":"titles","paths":["/media/Series/New Show"]}', '{"type":"done"}'],
            array_values(array_filter(explode("\n", (string) file_get_contents($this->ipcDir . '/thetvdb.inbox')))),
        );
        self::assertSame('1 of the 2 lanes run at once and the rest start as those finish ().', $supervisor->limitNote(), 'The note counts the lanes the limit holds.');

        $supervisor->shutdown();
    }

    /**
     * A provider lane the parent could not tell something is not complete, even when it exits
     * cleanly, because the titles it missed are never fetched. The miss outlives a drain.
     */
    public function testAProviderLaneThatMissedAPostIsNotComplete(): void
    {
        $this->writeWorker(sprintf(<<<'PHP'
            $ipc = %s;
            $deadline = microtime(true) + 20;
            while (!is_file($ipc . '/go') && microtime(true) < $deadline) {
                usleep(20000);
            }
            file_put_contents($ipc . '/lane_thetvdb_progress.ndjson', json_encode(['type' => 'summary', 'phase' => 'thetvdb', 'counts' => ['fetched' => 1], 'merge' => [], 'changed' => []]) . PHP_EOL, FILE_APPEND);
            exit(0);
            PHP, var_export($this->ipcDir, true)));
        $supervisor = $this->makeSupervisor();
        $provider = new LaneScope(
            lane: ScanPhases::lane('thetvdb'),
            titlePaths: [],
            scanDirectories: [],
            cancelJobId: 0,
            parentPid: getmypid() === false ? 0 : getmypid(),
            progressFile: $this->ipcDir . '/lane_thetvdb_progress.ndjson',
            providerPass: 'changed',
            inboxFile: $this->ipcDir . '/lane_thetvdb_inbox.ndjson',
        );
        self::assertTrue($supervisor->spawn([$provider], $this->ipcDir)->isSuccess());
        // The inbox can no longer be written, as on a full disk.
        unlink($this->ipcDir . '/lane_thetvdb_inbox.ndjson');
        mkdir($this->ipcDir . '/lane_thetvdb_inbox.ndjson');

        $supervisor->post(LaneInbox::TITLES, ['/media/Series/New Show']);
        touch($this->ipcDir . '/go');
        $events = [];
        $supervisor->join($this->collector($events));

        $outcome = $supervisor->outcomes()[0];
        self::assertSame(0, $outcome['exitCode']);
        self::assertFalse($outcome['ok']);
        self::assertStringContainsString('Could not write to the provider lane inbox', $outcome['message']);
        rmdir($this->ipcDir . '/lane_thetvdb_inbox.ndjson');
        $supervisor->shutdown();
    }

    /**
     * A queued lane starts from the drain the parent calls inside its own mediainfo loop, so
     * it does not wait for the join after mediainfo ends, which on a first scan is hours.
     */
    public function testAQueuedLaneStartsFromTheDrainWithoutWaitingForTheJoin(): void
    {
        $this->writeTimedWorker(0.0);

        $supervisor = $this->makeSupervisor();
        self::assertTrue($supervisor->spawn([$this->scope('radarr'), $this->scope('sonarr')], $this->ipcDir, 1)->isSuccess());
        self::assertSame(1, $supervisor->queuedCount());

        $events = [];
        $deadline = microtime(true) + 10.0;
        while ($supervisor->queuedCount() > 0 && microtime(true) < $deadline) {
            $supervisor->drain($this->collector($events));
            usleep(20000);
        }

        self::assertSame(0, $supervisor->queuedCount(), 'The drain never started the queued lane.');
        $supervisor->join($this->collector($events));
        self::assertCount(2, array_filter($supervisor->outcomes(), static fn(array $o): bool => $o['ok']));

        $supervisor->shutdown();
    }

    /**
     * Stopping the lanes drops the queue, and a lane that never ran is reported as not
     * completed rather than vanishing, so the scan records it and the next scan recovers it.
     */
    public function testTerminatingDropsTheQueueAndReportsTheLaneThatNeverRan(): void
    {
        $this->writeWorker('sleep(600);');

        $supervisor = $this->makeSupervisor();
        self::assertTrue($supervisor->spawn([$this->scope('radarr'), $this->scope('sonarr')], $this->ipcDir, 1)->isSuccess());

        $supervisor->terminateAll();

        self::assertFalse($supervisor->hasRunningChildren());
        $outcomes = $supervisor->outcomes();
        self::assertCount(2, $outcomes);
        self::assertSame('sonarr', $outcomes[1]['lane']->value);
        self::assertFalse($outcomes[1]['ok']);
        self::assertSame(-1, $outcomes[1]['exitCode']);
        self::assertStringContainsString('not started', $outcomes[1]['message']);

        $supervisor->shutdown();
    }

    /**
     * The watchdog stops a stalled lane and the lanes queued behind it still run in this
     * scan. Stopping the queue with it would leave a healthy lane that never had its turn
     * for the next scan, and its new titles with it.
     */
    public function testAStalledLaneIsStoppedAndTheLanesQueuedBehindItStillRun(): void
    {
        $this->writeWorker(<<<'PHP'
            if ($argv[1] === 'radarr') {
                sleep(600);
            }
            exit(0);
            PHP);

        $clock = new SettableMonotonicClock();
        $supervisor = $this->makeSupervisor($clock);
        self::assertTrue($supervisor->spawn([$this->scope('radarr'), $this->scope('sonarr')], $this->ipcDir, 1)->isSuccess());

        // The clock moves only while Sonarr waits, so the stall is Radarr's alone.
        $events = [];
        $supervisor->join($this->collector($events), static function () use ($clock, $supervisor): void {
            if ($supervisor->queuedCount() > 0) {
                $clock->advance(SettingsRegistry::SCAN_LANE_STALL_TIMEOUT_SECONDS);
            }
        });

        $outcomes = [];
        foreach ($supervisor->outcomes() as $outcome) {
            $outcomes[$outcome['lane']->value] = $outcome;
        }
        self::assertFalse($outcomes['radarr']['ok'], 'The stalled lane is reported as not completed.');
        self::assertArrayHasKey('sonarr', $outcomes, 'The queued lane vanished.');
        self::assertTrue($outcomes['sonarr']['ok'], 'The queued lane never ran: ' . $outcomes['sonarr']['message']);
        self::assertFalse($this->anyChildStillRunning($supervisor));
        self::assertStringContainsString('No lane progress', implode("\n", $this->logger->messagesAt(LogLevel::Warning)));

        $supervisor->shutdown();
    }

    /**
     * A drain started from inside a drain's own event callback, as the progress reporter's
     * publish heartbeat does, neither forwards an event twice nor brings back a lane that has
     * exited. The order under test: the outer drain forwards a lane's `end`, the nested drain
     * could reap the exited lane, and the outer drain then saves its own copy of that lane.
     * When that copy counted as running, the next `proc_get_status()` threw and failed the scan.
     */
    public function testADrainStartedByItsOwnEventCallbackRepeatsNothingAndLeavesAFinishedLaneFinished(): void
    {
        $this->writeWorker(<<<'PHP'
            $scope = json_decode(file_get_contents(getenv('SCRIPTS_SCAN_ENRICH_SCOPE')), true);
            $out = $scope['progressFile'];
            file_put_contents($out, json_encode(['type' => 'advance', 'phase' => 'radarr', 'done' => 1, 'total' => 1, 'note' => '']) . "\n"
                . json_encode(['type' => 'end', 'phase' => 'radarr', 'done' => 0, 'total' => 0, 'note' => '']) . "\n"
                . json_encode(['type' => 'summary', 'phase' => 'radarr', 'counts' => ['titles' => 1]]) . "\n", FILE_APPEND | LOCK_EX);
            exit(0);
            PHP);

        $supervisor = $this->makeSupervisor();
        self::assertTrue($supervisor->spawn([$this->scope()], $this->ipcDir)->isSuccess());

        $events = [];
        $nested = [];
        $record = $this->collector($events);
        $nestedRecord = $this->collector($nested);
        $onEvent = function (
            EnrichmentLane $lane,
            ScanPhase $phase,
            string $type,
            int $done,
            int $total,
            string $note,
            float $unitFraction,
        ) use ($record, $nestedRecord, $supervisor): void {
            $record($lane, $phase, $type, $done, $total, $note, $unitFraction);
            if ($type !== 'end') {
                return;
            }
            // The child has written everything, so it exits on its own. Waiting for that
            // makes the nested drain the one that could reap it.
            $deadline = microtime(true) + 10.0;
            while ($this->anyChildStillRunning($supervisor) && microtime(true) < $deadline) {
                usleep(10000);
            }
            self::assertFalse($this->anyChildStillRunning($supervisor), 'The lane child never exited.');
            $supervisor->drain($nestedRecord);
        };

        $supervisor->join($onEvent);

        self::assertSame(
            [[ScanPhases::of('radarr'), 'advance', 1, 1, ''], [ScanPhases::of('radarr'), 'end', 0, 0, '']],
            $events,
        );
        self::assertSame([], $nested, 'The nested drain forwarded events the outer drain had already forwarded.');
        self::assertFalse($supervisor->hasRunningChildren());

        $outcomes = $supervisor->outcomes();
        self::assertTrue($outcomes[0]['ok'], $outcomes[0]['message']);
        self::assertSame(['titles' => 1], $outcomes[0]['counts']);

        $supervisor->shutdown();
        self::assertSame(
            [],
            array_values(array_filter(
                $this->logger->messagesAt(LogLevel::Warning),
                static fn(string $message): bool => str_contains($message, 'Terminating'),
            )),
            'A lane that had already completed was terminated again.',
        );
    }

    /**
     * A lane counts as running only while its process handle is open, so a copy of the lane
     * taken before it was reaped still reads as finished. Shutdown then terminates nothing and
     * throws nothing, which keeps the cleanup in a `finally` from replacing the scan's own error.
     */
    public function testACopyOfALaneTakenBeforeItWasReapedStillReadsAsFinished(): void
    {
        $this->writeWorker('exit(0);');

        $supervisor = $this->makeSupervisor();
        self::assertTrue($supervisor->spawn([$this->scope()], $this->ipcDir)->isSuccess());

        $property = (new \ReflectionClass($supervisor))->getProperty('children');
        $beforeReap = $property->getValue($supervisor);

        $events = [];
        $supervisor->join($this->collector($events));
        self::assertTrue($supervisor->outcomes()[0]['ok']);

        $property->setValue($supervisor, $beforeReap);

        self::assertFalse($supervisor->hasRunningChildren());
        self::assertSame(0, $supervisor->runningCount());
        $supervisor->shutdown();
        self::assertSame(
            [],
            array_values(array_filter(
                $this->logger->messagesAt(LogLevel::Warning),
                static fn(string $message): bool => str_contains($message, 'Terminating'),
            )),
            'A lane that had already completed was terminated again.',
        );
    }

    /** The scan's record says when the limit held lanes back and why, and nothing when it did not. */
    public function testTheLimitNoteNamesTheLimitOnlyWhenItHeldLanesBack(): void
    {
        $this->writeWorker('exit(0);');
        $events = [];

        $limited = $this->makeSupervisor();
        self::assertTrue($limited->spawn([$this->scope('radarr'), $this->scope('sonarr'), $this->scope('plex')], $this->ipcDir, 2, 'Automatic: 1,100 MB available')->isSuccess());
        self::assertSame(
            '2 of the 3 lanes run at once and the rest start as those finish (Automatic: 1,100 MB available).',
            $limited->limitNote(),
        );
        $limited->join($this->collector($events));
        $limited->shutdown();

        mkdir($this->ipcDir, 0777, true);
        $unlimited = $this->makeSupervisor();
        self::assertTrue($unlimited->spawn([$this->scope('radarr'), $this->scope('sonarr')], $this->ipcDir, 6, 'Automatic')->isSuccess());
        self::assertSame('', $unlimited->limitNote());
        $unlimited->join($this->collector($events));
        $unlimited->shutdown();
    }

    // helpers

    /**
     * A provider lane that ends its process to wait holds no process, and runs again as its next
     * pass when the scan has something to tell it. The pass hears what was posted, and its
     * summary is the lane's, so the scan's record gets the counts one long lane gives.
     */
    public function testAnEndedProviderLaneHoldsNoProcessAndRunsAgainWhenThePostHasSomethingToTellIt(): void
    {
        $this->writeProviderWorker(<<<'PHP'
            if ($pass === 1) {
                $write(['type' => 'advance', 'done' => 5, 'total' => 5]);
                $write(['type' => 'ended', 'inbox' => (int) filesize($inbox)]);
                exit(0);
            }
            $deadline = microtime(true) + 20;
            while (!str_contains((string) file_get_contents($inbox), '"done"') && microtime(true) < $deadline) {
                usleep(20000);
            }
            file_put_contents($ipc . '/seen', (string) file_get_contents($inbox));
            $write(['type' => 'summary', 'counts' => ['fetched' => 7], 'merge' => [4], 'changed' => []]);
            exit(0);
            PHP);
        $supervisor = $this->makeSupervisor();
        self::assertTrue($supervisor->spawn([$this->providerScope()], $this->ipcDir)->isSuccess());
        $events = [];
        $this->drainUntilIdle($supervisor, $events);
        self::assertSame(0, $supervisor->runningCount(), 'The ended lane holds no process.');
        self::assertFalse($supervisor->hasRunningChildren());
        self::assertContains('ended', array_column($events, 1), 'The parent hears that the lane ended.');
        self::assertSame('', (string) file_get_contents($this->ipcDir . '/lane_thetvdb_inbox.ndjson'));

        $supervisor->post(LaneInbox::TITLES, ['/media/Series/New Show']);
        self::assertSame(1, $supervisor->runningCount(), 'The post starts the lane again at once.');
        $supervisor->post(LaneInbox::DONE);
        $supervisor->join($this->collector($events));

        $outcome = $supervisor->outcomes()[0];
        self::assertTrue($outcome['ok'], $outcome['message']);
        self::assertSame(['fetched' => 7], $outcome['counts']);
        self::assertSame([4], $outcome['mergeTitleIds']);
        self::assertSame("1\n2\n", (string) file_get_contents($this->ipcDir . '/passes'));
        self::assertSame(
            ['{"type":"titles","paths":["/media/Series/New Show"]}', '{"type":"done"}'],
            array_values(array_filter(explode("\n", (string) file_get_contents($this->ipcDir . '/seen')))),
        );
        $supervisor->shutdown();
    }

    /**
     * The parent posts while the lane is ending, after the lane last read its inbox and before its
     * exit is reaped. The line lies past what the lane read, so the lane runs again and hears it.
     */
    public function testALinePostedWhileTheLaneWasEndingStartsItAgain(): void
    {
        $this->writeProviderWorker(<<<'PHP'
            if ($pass === 1) {
                $deadline = microtime(true) + 20;
                while (!is_file($ipc . '/go') && microtime(true) < $deadline) {
                    usleep(20000);
                }
                // It read nothing of the inbox before it decided to end.
                $write(['type' => 'ended', 'inbox' => 0]);
                exit(0);
            }
            file_put_contents($ipc . '/seen', (string) file_get_contents($inbox));
            $write(['type' => 'summary', 'counts' => ['fetched' => 1], 'merge' => [], 'changed' => []]);
            exit(0);
            PHP);
        $supervisor = $this->makeSupervisor();
        self::assertTrue($supervisor->spawn([$this->providerScope()], $this->ipcDir)->isSuccess());
        $supervisor->post(LaneInbox::TITLES, ['/media/Series/New Show']);
        touch($this->ipcDir . '/go');
        $events = [];
        $this->drainUntil($supervisor, $events, fn(): bool => is_file($this->ipcDir . '/seen'));
        $supervisor->join($this->collector($events));

        self::assertSame("1\n2\n", (string) file_get_contents($this->ipcDir . '/passes'));
        self::assertStringContainsString('New Show', (string) file_get_contents($this->ipcDir . '/seen'));
        self::assertTrue($supervisor->outcomes()[0]['ok']);
        $supervisor->shutdown();
    }

    /**
     * An ended lane is started again every sweep interval while a source works, which is the
     * sweep it ran in its process before, and rests while only media info runs, which writes
     * nothing a provider reads. That rest is the five hours of memory this frees on a first scan.
     */
    public function testAnEndedLaneSweepsWhileASourceWorksAndRestsWhileOnlyMediaInfoRuns(): void
    {
        $this->writeProviderWorker(<<<'PHP'
            $write(['type' => 'ended', 'inbox' => (int) filesize($inbox)]);
            exit(0);
            PHP);
        $clock = new SettableMonotonicClock();
        $supervisor = $this->makeSupervisor($clock);
        self::assertTrue($supervisor->spawn([$this->providerScope()], $this->ipcDir)->isSuccess());
        $events = [];
        $this->drainUntilIdle($supervisor, $events);

        $clock->advance(SettingsRegistry::SCAN_PROVIDER_LANE_SWEEP_SECONDS + 1);
        $supervisor->drain($this->collector($events));
        self::assertSame(0, $supervisor->runningCount(), 'Nothing a provider reads moved, so the lane rests.');

        $supervisor->sourcesWorking(true);
        $supervisor->drain($this->collector($events));
        self::assertSame(1, $supervisor->runningCount(), 'A source works and the interval passed, so the lane sweeps.');
        $this->drainUntilIdle($supervisor, $events);
        $supervisor->drain($this->collector($events));
        self::assertSame(0, $supervisor->runningCount(), 'The next sweep waits for its own interval.');
        self::assertSame("1\n2\n", (string) file_get_contents($this->ipcDir . '/passes'));
        $supervisor->sourcesWorking(false);
        $supervisor->shutdown();
    }

    /**
     * An ended lane that the scan never starts again closed none of its passes, so its outcome is
     * not complete and the scan owes its titles. The stall watchdog never counts it, because it
     * runs no process.
     */
    public function testAnEndedLaneTheScanNeverStartedAgainIsNotCompleteAndNeverStalls(): void
    {
        $this->writeProviderWorker(<<<'PHP'
            $write(['type' => 'ended', 'inbox' => 0]);
            exit(0);
            PHP);
        $clock = new SettableMonotonicClock();
        $supervisor = $this->makeSupervisor($clock);
        self::assertTrue($supervisor->spawn([$this->providerScope()], $this->ipcDir)->isSuccess());
        $events = [];
        $this->drainUntilIdle($supervisor, $events);
        $clock->advance(SettingsRegistry::SCAN_LANE_STALL_TIMEOUT_SECONDS * 2);
        $supervisor->join($this->collector($events));

        $outcome = $supervisor->outcomes()[0];
        self::assertFalse($outcome['ok']);
        self::assertSame(0, $outcome['exitCode']);
        self::assertStringContainsString('not started again', $outcome['message']);
        self::assertStringNotContainsString('Terminating', implode("\n", $this->logger->messagesAt(LogLevel::Warning)));
        $supervisor->shutdown();
    }

    /**
     * A lane that dies in its second pass is not complete and is never started again, whatever it
     * wrote before it died, so the scan owes its titles as it does for a lane that dies in its
     * first pass.
     */
    public function testALaneThatDiesInItsSecondPassIsNotCompleteAndStaysDown(): void
    {
        $this->writeProviderWorker(<<<'PHP'
            $write(['type' => 'ended', 'inbox' => (int) filesize($inbox)]);
            exit($pass === 1 ? 0 : 137);
            PHP);
        $supervisor = $this->makeSupervisor();
        self::assertTrue($supervisor->spawn([$this->providerScope()], $this->ipcDir)->isSuccess());
        $events = [];
        $this->drainUntilIdle($supervisor, $events);
        $supervisor->post(LaneInbox::SOURCES);
        $this->drainUntilIdle($supervisor, $events);
        $supervisor->post(LaneInbox::DONE);
        $supervisor->join($this->collector($events));

        $outcome = $supervisor->outcomes()[0];
        self::assertFalse($outcome['ok']);
        self::assertSame(137, $outcome['exitCode']);
        self::assertSame("1\n2\n", (string) file_get_contents($this->ipcDir . '/passes'), 'A lane that died is not started again.');
        $supervisor->shutdown();
    }

    /**
     * The scan deletes its lanes' states when it ends, and its start deletes those of scans whose
     * process is gone, which is the one way a state outlives its scan.
     */
    public function testTheScanDeletesItsLaneStatesWhenItEndsAndThoseOfEndedScansWhenItStarts(): void
    {
        $this->writeTimedWorker(0.0);
        $states = $this->createMock(ProviderLaneStateRepository::class);
        $states->expects(self::once())->method('forgetRunsOfEndedScans')->with('run-1')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $states->expects(self::once())->method('forgetRun')->with('run-1')->willReturn(\App\Core\Models\Result::successWithInt(1));
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn($this->appDir);
        $config->method('getLibraryCacheSizeMb')->willReturn(64);
        $supervisor = new LaneSupervisor(new SystemMonotonicClock(), $config, $this->logger, $states, new \App\Core\Utils\ResultHandler($this->logger));

        self::assertTrue($supervisor->spawn([$this->providerScope(), $this->scope('radarr')], $this->ipcDir)->isSuccess());
        $events = [];
        $supervisor->join($this->collector($events));
        $supervisor->shutdown();
    }

    /**
     * A fake provider worker. The body sees `$ipc`, `$pass` from the environment, `$inbox`, and
     * `$write`, which appends one progress event, and every pass records its number in `passes`.
     */
    private function writeProviderWorker(string $body): void
    {
        $this->writeWorker(sprintf(
            <<<'PHP'
                $ipc = %s;
                $pass = (int) getenv(%s);
                $inbox = $ipc . '/lane_thetvdb_inbox.ndjson';
                clearstatcache();
                $write = static function (array $event) use ($ipc): void {
                    file_put_contents($ipc . '/lane_thetvdb_progress.ndjson', json_encode($event + ['phase' => 'thetvdb']) . PHP_EOL, FILE_APPEND | LOCK_EX);
                };
                file_put_contents($ipc . '/passes', $pass . "\n", FILE_APPEND);
                %s
                PHP,
            var_export($this->ipcDir, true),
            var_export(LaneSupervisor::passEnvName(), true),
            $body,
        ));
    }

    private function providerScope(): LaneScope
    {
        return new LaneScope(
            lane: ScanPhases::lane('thetvdb'),
            titlePaths: [],
            scanDirectories: [],
            cancelJobId: 0,
            parentPid: getmypid() === false ? 0 : getmypid(),
            progressFile: $this->ipcDir . '/lane_thetvdb_progress.ndjson',
            providerPass: 'changed',
            inboxFile: $this->ipcDir . '/lane_thetvdb_inbox.ndjson',
            stateKey: 'run-1',
        );
    }

    /**
     * Drains until no lane process runs, for at most 20 seconds. The count is read in a method of
     * its own, so an assertion on the count just before does not decide the condition for the
     * static analysis.
     *
     * @param list<array{0: ScanPhase, 1: string, 2: int, 3: int, 4: string}> $events
     */
    private function drainUntilIdle(LaneSupervisor $supervisor, array &$events): void
    {
        $this->drainUntil($supervisor, $events, static fn(): bool => $supervisor->runningCount() === 0);
    }

    /**
     * Drains until the condition holds, for at most 20 seconds.
     *
     * @param list<array{0: ScanPhase, 1: string, 2: int, 3: int, 4: string}> $events
     */
    private function drainUntil(LaneSupervisor $supervisor, array &$events, \Closure $done): void
    {
        $deadline = microtime(true) + 20;
        do {
            usleep(20000);
            $supervisor->drain($this->collector($events));
        } while (!$done() && microtime(true) < $deadline);
        self::assertTrue($done(), 'The lane did not get there in 20 seconds.');
    }

    private function makeSupervisor(?MonotonicClock $clock = null, int $libraryCacheMb = 64): LaneSupervisor
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn($this->appDir);
        $config->method('getLibraryCacheSizeMb')->willReturn($libraryCacheMb);

        return new LaneSupervisor($clock ?? new SystemMonotonicClock(), $config, $this->logger);
    }

    /** Write the fake `bin/scan-enrich.php` this run's child will execute. */
    private function writeWorker(string $body): void
    {
        file_put_contents($this->appDir . '/bin/scan-enrich.php', "<?php\n" . $body . "\n");
    }

    private function scope(string $lane = 'radarr'): LaneScope
    {
        return new LaneScope(
            lane: ScanPhases::lane($lane),
            titlePaths: ['/media/Movies/Film (2020)'],
            scanDirectories: ['/media/Movies'],
            cancelJobId: 0,
            parentPid: getmypid() === false ? 0 : getmypid(),
            progressFile: $this->ipcDir . '/lane_' . $lane . '_progress.ndjson',
        );
    }

    /**
     * A fake worker that records when it started and ended, in nanoseconds, beside the IPC
     * files, then sleeps `$seconds` and exits cleanly.
     */
    private function writeTimedWorker(float $seconds): void
    {
        $this->writeWorker(sprintf(
            '$times = %s . "/" . $argv[1] . ".times"; file_put_contents($times, (string) hrtime(true)); usleep(%d); file_put_contents($times, " " . hrtime(true), FILE_APPEND); exit(0);',
            var_export($this->ipcDir, true),
            (int) ($seconds * 1000000),
        ));
    }

    /** @return array{int, int} When a timed worker started and ended, in nanoseconds. */
    private function laneTimes(string $lane): array
    {
        $raw = (string) file_get_contents($this->ipcDir . '/' . $lane . '.times');
        $parts = array_map('intval', explode(' ', $raw));

        return [$parts[0], $parts[1] ?? 0];
    }

    /**
     * @param list<array{0: ScanPhase, 1: string, 2: int, 3: int, 4: string}> $events
     * @return callable(EnrichmentLane, ScanPhase, string, int, int, string, float): void
     */
    private function collector(array &$events): callable
    {
        return static function (
            EnrichmentLane $lane,
            ScanPhase $phase,
            string $type,
            int $done,
            int $total,
            string $note,
            float $unitFraction,
        ) use (&$events): void {
            unset($lane, $unitFraction);
            $events[] = [$phase, $type, $done, $total, $note];
        };
    }

    /** Ask the OS, not the supervisor's own bookkeeping. */
    private function anyChildStillRunning(LaneSupervisor $supervisor): bool
    {
        $property = (new \ReflectionClass($supervisor))->getProperty('children');
        /** @var list<array{process: mixed}> $children */
        $children = $property->getValue($supervisor);

        foreach ($children as $child) {
            if (is_resource($child['process'])) {
                $status = proc_get_status($child['process']);
                if ($status['running'] === true) {
                    return true;
                }
            }
        }

        return false;
    }

    /** A temp folder that is gone fails the start with the reason, and the scan enriches without lanes. */
    public function testAScopeFileThatCannotBeWrittenIsAFailureWithTheReason(): void
    {
        $this->writeWorker('exit(0);');

        $spawned = $this->makeSupervisor()->spawn([$this->scope()], $this->ipcDir . '/gone');

        self::assertTrue($spawned->isFailure());
        self::assertStringStartsWith('Failed to write lane scope file: ', $spawned->getMessage());
        self::assertStringEndsWith('No such file or directory', $spawned->getMessage());
    }

    /** A temp folder that cannot be listed stays, and the scan goes on. */
    public function testATempFolderThatCannotBeListedStays(): void
    {
        $this->writeWorker('exit(0);');
        $supervisor = $this->makeSupervisor();
        self::assertTrue($supervisor->spawn([$this->scope()], $this->ipcDir)->isSuccess());
        $events = [];
        $supervisor->join($this->collector($events));
        $denial = PHP_OS_FAMILY === 'Windows' ? WindowsReadDeny::deny($this->ipcDir, 'RD') : null;
        if ($denial === null) {
            chmod($this->ipcDir, 0300);
        }
        try {
            if (@scandir($this->ipcDir) !== false) {
                self::markTestSkipped('This account lists a folder it may not list.');
            }
            $supervisor->shutdown();
        } finally {
            $denial instanceof WindowsReadDeny ? $denial->lift() : chmod($this->ipcDir, 0777);
        }

        self::assertDirectoryExists($this->ipcDir);
        self::assertNotSame([], glob($this->ipcDir . '/*'));
    }
}
