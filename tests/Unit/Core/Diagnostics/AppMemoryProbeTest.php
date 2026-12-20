<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Diagnostics\AppMemoryProbe;
use App\Core\Diagnostics\AppProcessTableCache;
use App\Core\Diagnostics\CommandOutputReader;
use App\Core\Diagnostics\HostResources;
use App\Core\Diagnostics\MacOsProcessTable;
use App\Core\Diagnostics\MemoryMetric;
use App\Core\Diagnostics\ProcessMemoryReader;
use App\Core\Diagnostics\ProcessRole;
use App\Core\Diagnostics\SpawnedProcessTable;
use App\Core\Diagnostics\TaskWorkerRuns;
use App\Core\Diagnostics\WindowsProcessTable;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Utils\MonotonicClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Process\NoNativeWindowsProcesses;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The composition the widget depends on: this process plus every other process
 * running out of the app's bin/, totaled, with the honest metric attached.
 *
 * Driven through a fixture /proc tree rather than mocks of the reader, so the
 * assertions cover the real parse → discover → total path.
 */
final class AppMemoryProbeTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;
    public function testAnUnreadableProcessDoesNotHideTheFollowingReadableProcess(): void
    {
        $this->makeProcess('self', 10, null);
        $this->makeProcess('900', null, null, 'php /srv/app/bin/run.php');
        $this->makeProcess('901', 20, null, 'php /srv/app/bin/run.php');

        $snapshot = $this->probe()->snapshot();

        self::assertSame(30 * 1024, $snapshot->totalBytes);
        self::assertSame(901, $snapshot->processes[1]->pid);
    }

    /**
     * A worker drains the queue, so its row names the run the run rows say it holds, never the
     * run its command line names, and a worker the rows could not be read for names no run.
     */
    public function testATaskWorkersDetailIsTheRunItHoldsRatherThanItsArgument(): void
    {
        $this->makeProcess('self', 10, null);
        $this->makeProcess('900', 20, null, 'php /srv/app/bin/task-worker.php 17');
        $this->makeProcess('901', 30, null, 'php /srv/app/bin/library-scan.php 42');
        $this->makeProcess('902', 20, null, 'php /srv/app/bin/task-worker.php 18');
        $this->workerRuns = [900 => 'Library Scan (run #45934)'];

        $byPid = [];
        foreach ($this->probe()->snapshot()->processes as $process) {
            $byPid[$process->pid] = $process->detail;
        }

        self::assertSame('Library Scan (run #45934)', $byPid[900]);
        self::assertSame('42', $byPid[901]);
        self::assertSame('', $byPid[902]);
        self::assertSame([[900 => 17, 902 => 18]], $this->askedWorkers, 'one read for every worker of the snapshot, with the run each command line names');
    }

    private string $procRoot = '';

    /** @var array<int, string> What the fake run rows say each worker holds, by process ID. */
    private array $workerRuns = [];

    /** @var list<array<int, int>> The workers each read of the run rows was asked about, with the run each one's command line names. */
    private array $askedWorkers = [];

    private const string APP_DIR = '/srv/app';

    /** A root that resolves to nothing, so HostResources reports no host figures. */
    private const string ABSENT_ROOT = '/srv/app/no-such-root';

    protected function setUp(): void
    {
        $this->procRoot = $this->createTemporaryDirectory('probe-fixture') . '/probe-fixture';
        mkdir($this->procRoot . '/self', 0777, true);
    }

    private function makeProcess(string $name, ?int $pssKb, ?int $rssKb, string $cmdline = ''): void
    {
        $dir = $this->procRoot . '/' . $name;
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        if ($pssKb !== null) {
            file_put_contents($dir . '/smaps_rollup', "Rss:  1 kB\nPss:  " . $pssKb . " kB\n");
        }
        if ($rssKb !== null) {
            file_put_contents($dir . '/status', "Name:\tphp\nVmRSS:\t" . $rssKb . " kB\n");
        }
        if ($cmdline !== '') {
            file_put_contents($dir . '/cmdline', str_replace(' ', "\0", $cmdline) . "\0");
        }
    }

    private function probe(
        ?string $procRoot = null,
        ?MonotonicClock $clock = null,
        ?SpawnedProcessTable $table = null,
        ?string $appDir = null,
        ?AppProcessTableCache $tableCache = null,
        ?\Closure $footprint = null,
    ): AppMemoryProbe {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn($appDir ?? self::APP_DIR);

        return new AppMemoryProbe(
            new ProcessMemoryReader($procRoot ?? $this->procRoot, $footprint),
            $config,
            $clock ?? new FrozenMonotonicClock(),
            // Not Windows unless a test says so: every /proc case below must reach the
            // /proc branch, and the arena-only fallback must stay reachable.
            $table ?? new WindowsProcessTable(new CommandOutputReader(), HostPlatform::Linux),
            // Absent /proc and /sys roots: these cases assert totals and metrics, and a
            // real host figure would make the snapshot's ceiling vary by machine.
            new HostResources(self::ABSENT_ROOT, self::ABSENT_ROOT),
            // Inside this test's own fixture directory, never the real data root. The
            // Windows cases below all run as THIS pid against the same bin/ directory, so
            // one shared file would let the first of them answer the rest. And every
            // assertion about what the table returned would be an assertion about
            // whichever test happened to run first.
            $tableCache ?? new AppProcessTableCache($this->procRoot . '/process-table.json'),
            new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class)),
            $this->fakeWorkerRuns(),
        );
    }

    /** Run rows that answer {@see $workerRuns} and record what they were asked in {@see $askedWorkers}. */
    private function fakeWorkerRuns(): TaskWorkerRuns
    {
        return new class ($this->workerRuns, function (array $workers): void {
            $this->askedWorkers[] = $workers;
        }) implements TaskWorkerRuns {
            /**
             * @param array<int, string> $runs
             * @param \Closure(array<int, int>): void $asked
             */
            public function __construct(private readonly array $runs, private readonly \Closure $asked) {}

            #[\Override]
            public function describe(array $workers): array
            {
                ($this->asked)($workers);

                return array_intersect_key($this->runs, $workers);
            }
        };
    }

    /**
     * A Windows process table that answers with `$rows`, without spawning anything.
     *
     * @param list<array{ProcessId: int, Name: string, WorkingSetSize: int, CommandLine: string}> $rows
     */
    private function windowsTable(array $rows): WindowsProcessTable
    {
        $json = (string) json_encode($rows);
        $reader = new class ($json) extends CommandOutputReader {
            public function __construct(private readonly string $json) {}

            public function read(CommandLine $command, array $emptyExitCodes = [], ?float $limitSeconds = null): Result
            {
                return Result::successWithString($this->json);
            }
        };

        return new WindowsProcessTable($reader, HostPlatform::Windows, new NoNativeWindowsProcesses());
    }

    /**
     * @return array{ProcessId: int, Name: string, WorkingSetSize: int, CommandLine: string}
     */
    private function windowsRow(int $pid, int $bytes, string $cmdline, string $name = 'php.exe'): array
    {
        return ['ProcessId' => $pid, 'Name' => $name, 'WorkingSetSize' => $bytes, 'CommandLine' => $cmdline];
    }

    /**
     * The headline claim: the total spans every app process, not just the one doing
     * the measuring. A task worker at 800 MB was previously invisible here.
     */
    public function testTotalSpansEveryAppProcessNotJustThisOne(): void
    {
        $this->makeProcess('self', pssKb: 100 * 1024, rssKb: null);
        $this->makeProcess('900', pssKb: 800 * 1024, rssKb: null, cmdline: 'php -f /srv/app/bin/task-worker.php 42');
        $this->makeProcess('901', pssKb: 20 * 1024, rssKb: null, cmdline: 'php -f /srv/app/bin/background-runner.php');

        $snapshot = $this->probe()->snapshot();

        self::assertSame(3, $snapshot->processCount());
        self::assertSame((100 + 800 + 20) * 1024 * 1024, $snapshot->totalBytes);
    }

    /** Roles and their qualifiers come from the command line, with no PID bookkeeping. */
    public function testProcessesAreLabeledFromTheirEntryPoint(): void
    {
        $this->workerRuns = [910 => 'Library Scan (run #1234)'];
        $this->makeProcess('self', pssKb: 10 * 1024, rssKb: null);
        $this->makeProcess('910', pssKb: 50 * 1024, rssKb: null, cmdline: 'php -f /srv/app/bin/task-worker.php 1234');
        $this->makeProcess('911', pssKb: 40 * 1024, rssKb: null, cmdline: 'php -f /srv/app/bin/background-runner.php');

        $byPid = [];
        foreach ($this->probe()->snapshot()->processes as $process) {
            $byPid[$process->pid] = $process;
        }

        self::assertSame(ProcessRole::TaskWorker, $byPid[910]->role);
        self::assertSame('Library Scan (run #1234)', $byPid[910]->detail);
        self::assertSame(ProcessRole::Background, $byPid[911]->role);
        self::assertSame('', $byPid[911]->detail);
    }

    /**
     * Each scan lane is a `scan-enrich.php` child named by its connection type, and the row
     * shows that type's name. A type the catalog does not know shows as it was passed.
     */
    public function testAScanLaneIsLabeledWithItsConnectionType(): void
    {
        $this->makeProcess('self', pssKb: 10 * 1024, rssKb: null);
        $this->makeProcess('960', pssKb: 400 * 1024, rssKb: null, cmdline: 'php -f /srv/app/bin/scan-enrich.php radarr');
        $this->makeProcess('961', pssKb: 100 * 1024, rssKb: null, cmdline: 'php -f /srv/app/bin/scan-enrich.php jellyfin');
        $this->makeProcess('962', pssKb: 50 * 1024, rssKb: null, cmdline: 'php -f /srv/app/bin/scan-enrich.php someday');
        $this->makeProcess('963', pssKb: 40 * 1024, rssKb: null, cmdline: 'php -f /srv/app/bin/scan-enrich.php');
        $this->makeProcess('964', pssKb: 30 * 1024, rssKb: null, cmdline: 'php -f /srv/app/bin/scan-enrich.php thetvdb');
        $this->makeProcess('965', pssKb: 20 * 1024, rssKb: null, cmdline: 'php -f /srv/app/bin/scan-enrich.php themoviedb');

        $byPid = [];
        foreach ($this->probe()->snapshot()->processes as $process) {
            $byPid[$process->pid] = $process;
        }

        // A lane goes by its short name, so TheTVDB's reads TVDB beside TMDB.
        self::assertSame('TVDB', $byPid[964]->detail);
        self::assertSame('TMDB', $byPid[965]->detail);
        foreach ([960, 961, 962, 963] as $pid) {
            self::assertSame(ProcessRole::ScanLane, $byPid[$pid]->role);
        }
        self::assertSame('Scan lane', ProcessRole::ScanLane->label());
        self::assertSame('Radarr', $byPid[960]->detail);
        self::assertSame('Jellyfin', $byPid[961]->detail);
        self::assertSame('someday', $byPid[962]->detail);
        self::assertSame('', $byPid[963]->detail);
    }

    /** The web tier leads the list; the rest are ordered by size, heaviest first. */
    public function testWebTierLeadsAndTheRestAreSortedBySize(): void
    {
        $this->makeProcess('self', pssKb: 10 * 1024, rssKb: null);
        $this->makeProcess('920', pssKb: 30 * 1024, rssKb: null, cmdline: 'php -f /srv/app/bin/run.php');
        $this->makeProcess('921', pssKb: 90 * 1024, rssKb: null, cmdline: 'php -f /srv/app/bin/library-scan.php');

        $snapshot = $this->probe()->snapshot();
        $roles = array_map(static fn($p): int => $p->pid, $snapshot->processes);

        self::assertSame(ProcessRole::Web, $snapshot->processes[0]->role);
        self::assertSame([$snapshot->processes[0]->pid, 921, 920], $roles);
    }

    /**
     * A total that mixes one PSS reading with one RSS reading is only RSS-grade.
     * Reporting it as PSS would claim a precision the numbers do not have.
     */
    public function testSnapshotReportsTheWeakestMetricThatWentIntoTheTotal(): void
    {
        $this->makeProcess('self', pssKb: 10 * 1024, rssKb: null);
        // No smaps_rollup: another user's process, readable only through VmRSS.
        $this->makeProcess('930', pssKb: null, rssKb: 60 * 1024, cmdline: 'php -f /srv/app/bin/task-worker.php 9');

        $snapshot = $this->probe()->snapshot();

        self::assertSame(MemoryMetric::Rss, $snapshot->metric);
        self::assertNotSame('', $snapshot->metric->caveat(), 'an RSS-grade total must carry its caveat');
    }

    public function testAllPssReadingsReportPssWithNoCaveat(): void
    {
        $this->makeProcess('self', pssKb: 10 * 1024, rssKb: null);
        $this->makeProcess('940', pssKb: 60 * 1024, rssKb: null, cmdline: 'php -f /srv/app/bin/task-worker.php 9');

        $snapshot = $this->probe()->snapshot();

        self::assertSame(MemoryMetric::Pss, $snapshot->metric);
        self::assertSame('', $snapshot->metric->caveat());
    }

    /**
     * With neither /proc nor a Win32 process table the probe still answers, but says
     * it is showing one process. The widget must never present that as an app-wide
     * total.
     */
    public function testWithNoProcessTableAtAllTheSnapshotIsSelfOnlyAndSaysSo(): void
    {
        $snapshot = $this->probe($this->procRoot . '/absent')->snapshot();

        self::assertSame(MemoryMetric::PhpArena, $snapshot->metric);
        self::assertSame(1, $snapshot->processCount());
        self::assertStringContainsString('could not be read', $snapshot->metric->caveat());
    }

    //
    // Windows
    //

    /**
     *  The regression this branch exists for. On Windows the probe used to stop at
     * `isSupported()` and report the PHP arena of one thread, so the scheduler. Which
     * the Schedules page was simultaneously reporting alive, with a pid was simply
     * not in the widget.
     */
    public function testOnWindowsTheAppsOtherProcessesAreListed(): void
    {
        $selfPid = getmypid();
        self::assertNotFalse($selfPid, 'fixture assumption: this process has a pid');

        $this->workerRuns = [1300 => 'between runs'];

        $snapshot = $this->probe(
            procRoot: $this->procRoot . '/absent',
            table: $this->windowsTable([
                $this->windowsRow($selfPid, 300 * 1024 * 1024, 'frankenphp.exe run', 'frankenphp.exe'),
                $this->windowsRow(1224, 36 * 1024 * 1024, 'php.exe /srv/app/bin/background-runner.php'),
                $this->windowsRow(1300, 64 * 1024 * 1024, 'php.exe /srv/app/bin/task-worker.php 4471'),
            ]),
        )->snapshot();

        $byPid = [];
        foreach ($snapshot->processes as $process) {
            $byPid[$process->pid] = $process;
        }

        self::assertSame(3, $snapshot->processCount());
        self::assertSame(ProcessRole::Background, $byPid[1224]->role);
        self::assertSame(ProcessRole::TaskWorker, $byPid[1300]->role);
        self::assertSame('between runs', $byPid[1300]->detail);
        self::assertSame((300 + 36 + 64) * 1024 * 1024, $snapshot->totalBytes);
    }

    /**
     * On macOS the probe used to report the PHP arena of one thread, 16 MB for a server whose
     * FrankenPHP process held 146 MB, because the host has no `/proc` and no Win32 table.
     * The rows below are `ps -ax -o pid=,rss=,command=` from the Mac, with a spaced install
     * path as the window's server copy has, and RSS in KiB.
     */
    public function testOnMacOsTheAppsProcessesComeFromPs(): void
    {
        $selfPid = getmypid();
        self::assertNotFalse($selfPid, 'fixture assumption: this process has a pid');
        $bin = '/Users/me/Library/Application Support/Tabularr Server/server/bin';
        $table = implode("\n", [
            sprintf('%5d 146128 /srv/frankenphp run --config /Users/me/Caddyfile', $selfPid),
            '65759   2272 bash /srv/deploy/run-app.sh /srv/frankenphp run',
            '65801 101152 /srv/frankenphp php-cli ' . $bin . '/background-runner.php',
            '65900  51200 /srv/frankenphp php-cli ' . $bin . '/task-worker.php 4471',
            '65809   5984 fswatch -r /Users/Shared/Movies',
            '',
        ]);

        $this->workerRuns = [65900 => 'run #4471'];

        $snapshot = $this->probe(
            procRoot: $this->procRoot . '/absent',
            table: new MacOsProcessTable(new CountingCommandOutputReader($table), HostPlatform::MacOs),
            appDir: dirname($bin),
        )->snapshot();

        $byPid = [];
        foreach ($snapshot->processes as $process) {
            $byPid[$process->pid] = $process;
        }

        self::assertSame(3, $snapshot->processCount());
        self::assertSame(MemoryMetric::Rss, $snapshot->metric);
        self::assertSame(ProcessRole::Web, $byPid[$selfPid]->role);
        self::assertSame(146128 * 1024, $byPid[$selfPid]->bytes);
        self::assertSame(ProcessRole::Background, $byPid[65801]->role);
        self::assertSame('run #4471', $byPid[65900]->detail);
        self::assertSame((146128 + 101152 + 51200) * 1024, $snapshot->totalBytes);
    }

    /**
     * On a Mac `ps` says which processes there are, and each one's figure is its physical
     * footprint, the one Activity Monitor shows, so the total carries no caveat. One whose
     * footprint cannot be read keeps the resident size `ps` gave, and the caveat with it.
     */
    public function testOnMacOsEachProcessIsMeasuredByItsFootprint(): void
    {
        $selfPid = (int) getmypid();
        $bin = '/Applications/Tabularr.app/Contents/Resources/server/bin';
        $table = implode("\n", [
            sprintf('%5d 146128 /srv/frankenphp run --config /Users/me/Caddyfile', $selfPid),
            '65801 101152 /srv/frankenphp php-cli ' . $bin . '/background-runner.php',
            '',
        ]);
        $footprints = [$selfPid => 171 * 1048576, 65801 => 98 * 1048576];
        $snapshotOf = fn(\Closure $footprint, string $cache): \App\Core\Diagnostics\AppMemorySnapshot => $this->probe(
            procRoot: $this->procRoot . '/absent',
            table: new MacOsProcessTable(new CountingCommandOutputReader($table), HostPlatform::MacOs),
            appDir: dirname($bin),
            tableCache: new AppProcessTableCache($this->procRoot . '/' . $cache . '.json'),
            footprint: $footprint,
        )->snapshot();

        $snapshot = $snapshotOf(self::footprintsOf($footprints), 'both');
        self::assertSame(MemoryMetric::Footprint, $snapshot->metric);
        self::assertSame('', $snapshot->metric->caveat());
        self::assertStringContainsString('Activity Monitor', $snapshot->metric->label());
        self::assertSame([171 * 1048576, 98 * 1048576], array_map(static fn($process): int => $process->bytes, $snapshot->processes));
        self::assertSame(269 * 1048576, $snapshot->totalBytes);

        unset($footprints[65801]);
        $snapshot = $snapshotOf(self::footprintsOf($footprints), 'one');
        self::assertSame(MemoryMetric::Rss, $snapshot->metric);
        self::assertSame(171 * 1048576 + 101152 * 1024, $snapshot->totalBytes);
    }

    /**
     * A reader that knows the footprints of these processes and refuses every other.
     *
     * @param array<int, int> $footprints
     * @return \Closure(int): ?int
     */
    private static function footprintsOf(array $footprints): \Closure
    {
        return static fn(int $pid): ?int => $footprints[$pid] ?? null;
    }

    /**
     *  The same processes on the machine shape the installer actually produces:
     * `C:\Program Files\Tabularr`, whose space forces the spawn to quote the
     * script path. Captured from a production install on 2026-08-17, where this rendered
     * as `Web server` / `CLI 3` / `CLI`. Every row present and correctly sized, with
     * the two that identify what the app is doing reduced to the fallback label.
     *
     * Asserted here rather than only on the string helper because the label and the
     * qualifier are what the panel prints, and that is where the loss was visible.
     */
    public function testASpacedInstallPathStillNamesEveryRole(): void
    {
        $selfPid = getmypid();
        self::assertNotFalse($selfPid, 'fixture assumption: this process has a pid');

        $appDir = 'C:\\Program Files\\Tabularr';
        $exe = '"' . $appDir . '\\runtime\\frankenphp\\frankenphp.exe"';

        $this->workerRuns = [25692 => 'Export Library List (run #3)'];

        $snapshot = $this->probe(
            procRoot: $this->procRoot . '/absent',
            table: $this->windowsTable([
                $this->windowsRow(
                    $selfPid,
                    113 * 1024 * 1024,
                    $exe . ' run --config "' . $appDir . '\\Caddyfile" ',
                    'frankenphp.exe',
                ),
                $this->windowsRow(
                    23516,
                    66 * 1024 * 1024,
                    $exe . ' php-cli "' . $appDir . '/bin/background-runner.php"',
                    'frankenphp.exe',
                ),
                $this->windowsRow(
                    25692,
                    103 * 1024 * 1024,
                    $exe . ' php-cli "' . $appDir . '/bin/task-worker.php" 3',
                    'frankenphp.exe',
                ),
            ]),
            appDir: $appDir,
        )->snapshot();

        $byPid = [];
        foreach ($snapshot->processes as $process) {
            $byPid[$process->pid] = $process;
        }

        self::assertSame(3, $snapshot->processCount());
        self::assertSame(ProcessRole::Web, $byPid[$selfPid]->role);
        self::assertSame(ProcessRole::Background, $byPid[23516]->role);
        self::assertSame('', $byPid[23516]->detail, 'a quote is not an argument');
        self::assertSame(ProcessRole::TaskWorker, $byPid[25692]->role);
        self::assertSame('Export Library List (run #3)', $byPid[25692]->detail);
    }

    /**
     * The working set is an RSS-grade figure and the snapshot has to say so. Nothing
     * on Windows reports a proportional set size, so the total genuinely double-counts
     * whatever the processes share.
     */
    public function testAWindowsSnapshotIsReportedAsRssWithItsCaveat(): void
    {
        $selfPid = getmypid();
        self::assertNotFalse($selfPid, 'fixture assumption: this process has a pid');

        $snapshot = $this->probe(
            procRoot: $this->procRoot . '/absent',
            table: $this->windowsTable([
                $this->windowsRow($selfPid, 100 * 1024 * 1024, 'frankenphp.exe run', 'frankenphp.exe'),
                $this->windowsRow(1224, 36 * 1024 * 1024, 'php.exe /srv/app/bin/background-runner.php'),
            ]),
        )->snapshot();

        self::assertSame(MemoryMetric::Rss, $snapshot->metric);
        self::assertNotSame('', $snapshot->metric->caveat());
    }

    /**
     * The measuring process's row carries the process's real working set, not the PHP
     * arena. While still reporting the arena, which is the only half `memory_limit`
     * governs.
     */
    public function testTheWindowsWebRowReportsTheProcessNotTheArena(): void
    {
        $selfPid = getmypid();
        self::assertNotFalse($selfPid, 'fixture assumption: this process has a pid');

        $web = $this->probe(
            procRoot: $this->procRoot . '/absent',
            table: $this->windowsTable([
                $this->windowsRow($selfPid, 900 * 1024 * 1024, 'frankenphp.exe run', 'frankenphp.exe'),
            ]),
        )->snapshot()->web();

        self::assertNotNull($web);
        self::assertSame(900 * 1024 * 1024, $web->bytes);
        self::assertNotNull($web->arenaBytes);
        self::assertLessThan($web->bytes, $web->arenaBytes);
        self::assertNotNull($web->limitBytes);
    }

    /**
     * A table that lists the app's other processes but not this one still accounts for
     * this one. From the arena, which drops the whole snapshot to PhpArena. The web
     * row is what the panel's limit bar hangs off; losing it silently would empty a
     * section rather than explain it.
     */
    public function testAWindowsTableMissingTheMeasuringProcessStillAccountsForIt(): void
    {
        $snapshot = $this->probe(
            procRoot: $this->procRoot . '/absent',
            table: $this->windowsTable([$this->windowsRow(1224, 36 * 1024 * 1024, 'php.exe /srv/app/bin/background-runner.php')]),
        )->snapshot();

        self::assertSame(2, $snapshot->processCount());
        self::assertNotNull($snapshot->web());
        self::assertSame(MemoryMetric::PhpArena, $snapshot->metric);
    }

    /**
     * A process table that could not be read is not an app with no processes: it falls
     * back to the arena-only snapshot, whose metric admits what it is.
     */
    public function testAnUnreadableWindowsTableFallsBackToTheArenaOnlySnapshot(): void
    {
        $snapshot = $this->probe(
            procRoot: $this->procRoot . '/absent',
            table: $this->windowsTable([]),
        )->snapshot();

        self::assertSame(MemoryMetric::PhpArena, $snapshot->metric);
        self::assertSame(1, $snapshot->processCount());
    }

    /**
     * A ~300ms PowerShell call cannot ride the two-second window the free /proc read
     * gets. At that rate it would land on most page renders.
     */
    public function testTheWindowsReadingIsHeldForMuchLongerThanTheProcOne(): void
    {
        $clock = new FrozenMonotonicClock();
        $probe = $this->probe(
            procRoot: $this->procRoot . '/absent',
            clock: $clock,
            table: $this->windowsTable([$this->windowsRow(1224, 36 * 1024 * 1024, 'php.exe /srv/app/bin/background-runner.php')]),
        );

        $first = $probe->snapshot();
        $clock->advance(SettingsRegistry::APP_MEMORY_SNAPSHOT_TTL_SECONDS + 0.1);

        self::assertSame($first, $probe->snapshot(), 'still inside the Windows window');

        $clock->advance(SettingsRegistry::APP_MEMORY_SNAPSHOT_TTL_SECONDS_WINDOWS);

        self::assertNotSame($first, $probe->snapshot(), 'the Windows window must still expire');
    }

    /** Only the measuring process's ceiling is knowable; the others must not be guessed. */
    public function testOnlyTheWebRowCarriesAMemoryLimit(): void
    {
        $this->makeProcess('self', pssKb: 10 * 1024, rssKb: null);
        $this->makeProcess('950', pssKb: 60 * 1024, rssKb: null, cmdline: 'php -f /srv/app/bin/task-worker.php 9');

        $snapshot = $this->probe()->snapshot();

        self::assertSame(ProcessRole::Web, $snapshot->processes[0]->role);
        self::assertNotNull($snapshot->web());
        self::assertNull($snapshot->processes[1]->limitBytes, 'a child process ceiling is not observable from here');
        self::assertNull($snapshot->processes[1]->arenaBytes, 'nor is its arena — that is readable only from inside it');
        self::assertNull($snapshot->processes[1]->arenaPeakPercentOfLimit());
    }

    /**
     * The limit belongs to the ARENA, not to the resident set.
     *
     * The widget divided the OS reading by `memory_limit` and reported a healthy
     * install as "230% of limit". The resident set includes OPcache's shared memory,
     * SQLite's page cache, the Go runtime and the mapped binary, none of which that
     * limit governs. The web row therefore has to carry the arena alongside the OS
     * figure, or the panel has nothing correct to divide.
     */
    public function testTheWebRowCarriesTheArenaSeparatelyFromTheResidentSet(): void
    {
        // The resident set is at least 900 MB and four times what this process already holds, so it
        // stays far above the arena however much an earlier test left allocated.
        $residentKb = max(900 * 1024, intdiv(4 * memory_get_peak_usage(true), 1024) + 64 * 1024);
        $this->makeProcess('self', pssKb: $residentKb, rssKb: null);

        // The probe reads the peak while it runs, so its reading lies between one taken just before
        // and one taken just after. A reading compared with one taken later fails whenever the
        // process allocates a new chunk in between, which depends on what it held before.
        $peakBefore = memory_get_peak_usage(true);
        $web = $this->probe()->snapshot()->web();
        $peakAfter = memory_get_peak_usage(true);

        self::assertNotNull($web);
        self::assertSame($residentKb * 1024, $web->bytes);
        self::assertNotNull($web->arenaBytes);
        self::assertLessThan($web->bytes, $web->arenaBytes, 'the arena is a fraction of what is resident');
        self::assertNotNull($web->arenaPeakBytes);
        self::assertGreaterThanOrEqual($peakBefore, $web->arenaPeakBytes, 'the peak is read while the probe runs');
        self::assertLessThanOrEqual($peakAfter, $web->arenaPeakBytes, 'the peak is read while the probe runs');

        // phpunit.xml.dist pins memory_limit to 1G, so the limit is always readable here.
        self::assertNotNull($web->limitBytes);

        $percent = $web->arenaPeakPercentOfLimit();
        $residentBasedPercent = $web->bytes / $web->limitBytes * 100;
        self::assertNotNull($percent);
        self::assertLessThan(
            $residentBasedPercent / 2,
            $percent,
            'the percentage must come from the arena, not from the resident set',
        );
    }

    /**
     * A process that exits between the directory listing and the memory read is
     * dropped rather than counted as zero or guessed at.
     */
    public function testAProcessThatCannotBeReadIsOmittedRatherThanCountedAsZero(): void
    {
        $this->makeProcess('self', pssKb: 10 * 1024, rssKb: null);
        // cmdline only. The process vanished before its memory could be read.
        $dir = $this->procRoot . '/960';
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/cmdline', str_replace(' ', "\0", 'php -f /srv/app/bin/run.php') . "\0");

        $snapshot = $this->probe()->snapshot();

        self::assertSame(1, $snapshot->processCount());
        self::assertSame(10 * 1024 * 1024, $snapshot->totalBytes);
    }

    //
    // TTL memo
    //

    /**
     * The widget asks on every page render, every panel open and the after-request
     * Mercure check, so the process-table scan is rate-limited. Within the window
     * the same reading is reused.
     */
    public function testSnapshotIsReusedWithinTheTtlWindow(): void
    {
        $this->makeProcess('self', pssKb: 10 * 1024, rssKb: null);
        $clock = new FrozenMonotonicClock();
        $probe = $this->probe(clock: $clock);

        $first = $probe->snapshot();

        // A new process appears, but the memo has not expired.
        $this->makeProcess('970', pssKb: 500 * 1024, rssKb: null, cmdline: 'php -f /srv/app/bin/task-worker.php 1');
        $clock->advance(SettingsRegistry::APP_MEMORY_SNAPSHOT_TTL_SECONDS - 0.1);

        self::assertSame($first->totalBytes, $probe->snapshot()->totalBytes);
    }

    /**
     * ...and it must actually expire. A memo that never released would freeze the
     * widget on a long-lived FrankenPHP worker. The exact failure mode a
     * per-request cache avoids and a permanent one reintroduces.
     */
    public function testSnapshotIsRebuiltOnceTheTtlWindowPasses(): void
    {
        $this->makeProcess('self', pssKb: 10 * 1024, rssKb: null);
        $clock = new FrozenMonotonicClock();
        $probe = $this->probe(clock: $clock);

        $first = $probe->snapshot();

        $this->makeProcess('980', pssKb: 500 * 1024, rssKb: null, cmdline: 'php -f /srv/app/bin/task-worker.php 1');
        $clock->advance(SettingsRegistry::APP_MEMORY_SNAPSHOT_TTL_SECONDS + 0.1);

        $second = $probe->snapshot();

        self::assertGreaterThan($first->totalBytes, $second->totalBytes);
        self::assertSame(2, $second->processCount());
    }

    //
    // memory_limit parsing
    //

    /**
     *  Driven against the pure parser, NOT through `ini_set()`.
     *
     * This test used to set each value on the live ini and read it back. That works only
     * while the process has allocated less than the value being set: above it PHP refuses
     * the change and leaves the previous limit in place, so the assertion compared the
     * expected value against phpunit.xml.dist's 1G and failed. Measured at 408 MB
     * allocated, `ini_set('memory_limit', '256M')` returns false and the ini still reads
     * `1G`, which cases failed therefore depended on the allocation the tests scheduled
     * earlier had reached: the suite's failure count moved between runs while nothing in
     * the code had changed, and every merge baseline built on those numbers was
     * untrustworthy. The same test passed in isolation, at 14 MB.
     *
     * The fix is not a bigger value or a skip. It is to stop involving global state in a
     * question about parsing a string. {@see testTheReportedLimitFollowsTheLiveIniSetting}
     * keeps the ini read itself covered.
     */
    #[DataProvider('memoryLimitProvider')]
    public function testMemoryLimitIsParsedFromEveryShorthandForm(string $iniValue, ?int $expected): void
    {
        self::assertSame($expected, AppMemoryProbe::parseMemoryLimit($iniValue));
    }

    /** @return array<string, array{string, int|null}> */
    public static function memoryLimitProvider(): array
    {
        return [
            'megabytes'       => ['256M', 268435456],
            'gigabytes'       => ['1G', 1073741824],
            'kilobytes'       => ['524288K', 536870912],
            // The suffix is optional. A limit in plain bytes is equally valid ini.
            'bare bytes'      => ['268435456', 268435456],
            'lowercase m'     => ['512m', 536870912],
            // -1 is unlimited: null means "no ceiling to show a percentage against",
            // which is why the panel must not render a bar for it.
            'unlimited'       => ['-1', null],
            // Cases the old ini-driven shape could not reach at all: `ini_set()` would
            // have rejected them before the parser ever saw them, leaving the fallback
            // path. The one that decides whether the panel draws a bar. Untested.
            'surrounded by whitespace' => ['  256M  ', 268435456],
            'no limit configured'      => ['', null],
            'not a byte value'         => ['banana', null],
            'terabytes are not ini shorthand' => ['1T', null],
        ];
    }

    /**
     * ...and the probe genuinely reads the live ini, so extracting the parser did not
     * quietly disconnect it from the setting it reports.
     *
     * The limit is RAISED, never lowered: PHP always permits a raise, and refuses a
     * lowering below current usage without saying so. The exact trap the parser test
     * above now sidesteps, reproduced here in the one place that must still touch the ini.
     */
    public function testTheReportedLimitFollowsTheLiveIniSetting(): void
    {
        $previous = (string) ini_get('memory_limit');
        self::assertNotSame('3G', $previous, 'fixture assumption: the raised value differs from the configured one');
        self::assertNotFalse(ini_set('memory_limit', '3G'), 'raising memory_limit is always permitted');

        try {
            self::assertSame(3 * 1073741824, $this->probe()->phpMemoryLimitBytes());
        } finally {
            ini_set('memory_limit', $previous);
        }
    }
    /**
     *  The dev-server regression. `php -S` builds a fresh container for every request,
     * so the instance memo starts empty every time and the ~1s PowerShell call was paid
     * on every dynamic request. Measured at ~1.1s of a ~1.9s `/api/health` on the development
     * host, 2026-08-31. Two probes here stand for two requests in one process: the second
     * must answer from the file the first wrote, without asking the host again.
     */
    public function testASecondProbeInTheSameProcessDoesNotAskTheHostAgain(): void
    {
        $selfPid = getmypid();
        self::assertNotFalse($selfPid, 'fixture assumption: this process has a pid');

        $rows = [
            $this->windowsRow($selfPid, 300 * 1024 * 1024, 'frankenphp.exe run', 'frankenphp.exe'),
            $this->windowsRow(1224, 36 * 1024 * 1024, 'php.exe /srv/app/bin/background-runner.php'),
        ];

        $reader = new CountingCommandOutputReader((string) json_encode($rows));
        $table = new WindowsProcessTable($reader, HostPlatform::Windows, new NoNativeWindowsProcesses());

        $firstSnapshot = $this->probe(procRoot: $this->procRoot . '/absent', table: $table)->snapshot();
        $secondSnapshot = $this->probe(procRoot: $this->procRoot . '/absent', table: $table)->snapshot();

        self::assertSame(1, $reader->calls, 'the second container must read the file, not spawn PowerShell');
        self::assertSame($firstSnapshot->totalBytes, $secondSnapshot->totalBytes);
        self::assertSame($firstSnapshot->processCount(), $secondSnapshot->processCount());
    }

    /** Past the window the file stops answering, exactly like the instance memo. */
    public function testAStaleFileSendsTheProbeBackToTheHost(): void
    {
        $selfPid = getmypid();
        self::assertNotFalse($selfPid, 'fixture assumption: this process has a pid');

        $cache = new AppProcessTableCache($this->procRoot . '/process-table.json');
        self::assertSucceeded($cache->write(
            self::APP_DIR . '/bin',
            $selfPid,
            [1224 => ['cmdline' => 'php.exe /srv/app/bin/background-runner.php', 'bytes' => 1]],
            time() - (SettingsRegistry::APP_MEMORY_SNAPSHOT_TTL_SECONDS_WINDOWS + 60),
        ));

        $reader = new CountingCommandOutputReader((string) json_encode(
            [$this->windowsRow(1224, 36 * 1024 * 1024, 'php.exe /srv/app/bin/background-runner.php')],
        ));

        $snapshot = $this->probe(
            procRoot: $this->procRoot . '/absent',
            table: new WindowsProcessTable($reader, HostPlatform::Windows, new NoNativeWindowsProcesses()),
            tableCache: $cache,
        )->snapshot();

        self::assertSame(1, $reader->calls);
        // The fresh reading, not the 1-byte placeholder the stale file carried.
        self::assertSame(36 * 1024 * 1024, $snapshot->processes[1]->bytes);
    }

    /**
     * The `/proc` branch keeps its single tier: the reading it rate-limits is free, and
     * a disk write to save a handful of file reads would cost more than it saved.
     */
    public function testTheProcBranchWritesNoFile(): void
    {
        $this->makeProcess('self', pssKb: 100 * 1024, rssKb: null);

        $this->probe()->snapshot();

        self::assertFileDoesNotExist($this->procRoot . '/process-table.json');
    }

    /**
     *  Reaching the Windows branch does not mean the host is Windows. It is chosen by
     * `ProcessMemoryReader::isSupported()`, so a Linux box whose `/proc` cannot be read.
     * a hardened container, or a fixture root pointing at nothing. Lands here too. There
     * the table is an unconditional empty array costing nothing, and memoizing it to disk
     * would be this class's own bug inverted: a write paid to save a call nobody makes.
     */
    public function testAHostThatCannotBeEnumeratedAtAllWritesNoFile(): void
    {
        $snapshot = $this->probe(
            procRoot: $this->procRoot . '/absent',
            table: new WindowsProcessTable(new CommandOutputReader(), HostPlatform::Linux),
        )->snapshot();

        self::assertFileDoesNotExist($this->procRoot . '/process-table.json');
        // Still an honest reading: one row, and a metric that says so.
        self::assertSame(MemoryMetric::PhpArena, $snapshot->metric);
    }

    // cachedSnapshot(): the reading a caller takes only when it is free

    /**
     * The defect this exists for. A closed window used to cost the asking request a whole
     * `Get-CimInstance` call, and the after-request publish asked on every request, so
     * `/api/health` carried 1.5 s of process-table scan on a route that renders no widget
     * and the desktop shell's 400 ms probe read the app as down.
     */
    public function testACachedReadOnWindowsNeverSpawnsWhenTheWindowIsClosed(): void
    {
        $reader = new CountingCommandOutputReader((string) json_encode(
            [$this->windowsRow(1224, 36 * 1024 * 1024, 'php.exe /srv/app/bin/background-runner.php')],
        ));

        $snapshot = $this->probe(
            procRoot: $this->procRoot . '/absent',
            table: new WindowsProcessTable($reader, HostPlatform::Windows, new NoNativeWindowsProcesses()),
        )->cachedSnapshot();

        self::assertNull($snapshot, 'a closed window answers with nothing rather than a fresh scan');
        self::assertSame(0, $reader->calls, 'nothing may be spawned for a caller that asked for free');
    }

    /** An open window is the whole point: the caller gets the reading it did not pay for. */
    public function testACachedReadAnswersFromAnOpenWindow(): void
    {
        $selfPid = getmypid();
        self::assertNotFalse($selfPid, 'fixture assumption: this process has a pid');

        $cache = new AppProcessTableCache($this->procRoot . '/process-table.json');
        self::assertSucceeded($cache->write(
            self::APP_DIR . '/bin',
            $selfPid,
            [1224 => ['cmdline' => 'php.exe /srv/app/bin/background-runner.php', 'bytes' => 36 * 1024 * 1024]],
            time(),
        ));

        $reader = new CountingCommandOutputReader('[]');
        $snapshot = $this->probe(
            procRoot: $this->procRoot . '/absent',
            table: new WindowsProcessTable($reader, HostPlatform::Windows, new NoNativeWindowsProcesses()),
            tableCache: $cache,
        )->cachedSnapshot();

        self::assertNotNull($snapshot);
        self::assertSame(0, $reader->calls, 'the open file window is what answers');
        self::assertSame(36 * 1024 * 1024, $snapshot->processes[1]->bytes);
    }

    /**
     * The `/proc` branch has nothing to defer. Its reading is a handful of file reads, so
     * deciding not to take one would cost more than taking it, and a caller there is never
     * handed null for a host that can answer.
     */
    public function testACachedReadOnTheProcBranchAlwaysAnswers(): void
    {
        $this->makeProcess('self', pssKb: 100 * 1024, rssKb: null);

        $snapshot = $this->probe()->cachedSnapshot();

        self::assertNotNull($snapshot);
        self::assertSame($this->probe()->snapshot()->totalBytes, $snapshot->totalBytes);
    }

    /** A host nothing can enumerate costs nothing to ask, so it answers rather than defers. */
    public function testACachedReadStillAnswersForAHostThatCannotBeEnumerated(): void
    {
        $snapshot = $this->probe(
            procRoot: $this->procRoot . '/absent',
            table: new WindowsProcessTable(new CommandOutputReader(), HostPlatform::Linux),
        )->cachedSnapshot();

        self::assertNotNull($snapshot);
        self::assertSame(MemoryMetric::PhpArena, $snapshot->metric);
    }
}

/** A reader that answers with a captured table and counts how often it was asked. */
final class CountingCommandOutputReader extends CommandOutputReader
{
    public int $calls = 0;

    public function __construct(private readonly string $json) {}

    public function read(CommandLine $command, array $emptyExitCodes = [], ?float $limitSeconds = null): Result
    {
        $this->calls++;

        return Result::successWithString($this->json);
    }
}

/** Test clock: advances only when told to, so TTL expiry needs no sleep. */
final class FrozenMonotonicClock implements MonotonicClock
{
    private float $now = 1000.0;

    public function now(): float
    {
        return $this->now;
    }

    public function advance(float $seconds): void
    {
        $this->now += $seconds;
    }
}
