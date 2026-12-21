<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;

/**
 * Builds an {@see AppMemorySnapshot} of what every process of this app is using right now.
 *
 * Two readings combine. This process is always one: under FrankenPHP the four configured
 * workers are threads of a single OS process, so its RSS already covers all of them plus
 * opcache, the SQLite page cache and the Go runtime, none of which appear in
 * `memory_get_usage()` and all of which count against the box. The other is every process
 * running out of the app's bin/, discovered from the process table rather than from recorded
 * PIDs by {@see ProcessMemoryReader::discoverAppProcesses()} on Linux, and by the
 * {@see SpawnedProcessTable} a host without `/proc` has: {@see WindowsProcessTable} on Windows
 * and {@see MacOsProcessTable} on macOS.
 *
 * The result is memoized for {@see SettingsRegistry::APP_MEMORY_SNAPSHOT_TTL_SECONDS}, as a
 * rate limiter rather than cached state. The widget re-reads on every page render, every
 * panel open and the after-request Mercure check, and a process-table scan on each costs more
 * than the diagnostic is worth. The window is time-bounded rather than per-request so it stays
 * correct on a long-lived FrankenPHP worker, because nothing here is request-scoped. A spawned
 * table holds a reading for {@see SpawnedProcessTable::readingSeconds()}, which is longer,
 * because there the scan is a command rather than a handful of `/proc` reads: a 300 ms
 * PowerShell call on Windows and a 23 ms `ps` call on macOS.
 *
 * The window has two tiers, because one SAPI throws the object away. The instance memo is the
 * first and the only one that costs nothing. Behind it the spawned branch reads and writes
 * {@see AppProcessTableCache}, the same window expressed as a file under the data root,
 * because PHP's built-in server builds a fresh container per request and never warms an
 * instance property. Without it every dynamic request on `php -S` paid the full PowerShell
 * call, at 1.1 s of a 1.9 s `/api/health` on the development host on 2026-08-31, on a route
 * that renders no memory widget.
 *
 * Both tiers honor the same TTL, so the production path is unchanged and a FrankenPHP worker
 * answers from the instance memo and touches the file at most once per window. The `/proc`
 * branch has no second tier and needs none, because the reading it rate-limits is a handful of
 * free file reads that a disk write would cost more than. {@see spawnedTable()} enforces that
 * by asking whether the host can be enumerated at all before it opens the file.
 *
 * On a spawned table the second tier buys something production-only that the first cannot.
 * FrankenPHP workers are threads of one process with one pid, but each carries its own PHP
 * context and therefore its own instance memo, so every worker used to pay its own PowerShell
 * call per window. They now share the file, because they share the pid and the bin/ directory
 * the entry is stamped with, and the app pays one call per window instead of one per worker.
 */
final class AppMemoryProbe
{
    private ?AppMemorySnapshot $memo = null;

    private float $memoTakenAt = 0.0;

    public function __construct(
        private readonly ProcessMemoryReader $processMemoryReader,
        private readonly Config              $config,
        private readonly MonotonicClock      $clock,
        private readonly SpawnedProcessTable $processTable,
        private readonly HostResources       $hostResources,
        private readonly AppProcessTableCache $tableCache,
        private readonly ResultHandler $resultHandler,
        private readonly TaskWorkerRuns $taskWorkerRuns,
    ) {}

    public function snapshot(): AppMemorySnapshot
    {
        $now = $this->clock->now();
        if ($this->memo !== null && ($now - $this->memoTakenAt) < $this->memoSeconds()) {
            return $this->memo;
        }

        $this->memo = $this->build();
        $this->memoTakenAt = $now;

        return $this->memo;
    }

    /**
     * The reading already inside the window, or null when taking one would cost a probe.
     *
     * For a caller that wants the number only if it is free. {@see snapshot()} rate-limits
     * how often the scan runs and not what it costs when it does, so on Windows the request
     * that finds the window closed pays the whole `Get-CimInstance` call on its own critical
     * path. That is correct for the memory widget, which was asked for the figure. It is
     * wrong after the response, where nothing asked: measured on the installed Windows app,
     * `/api/health` spent 1539 ms at the median across 30 samples, entirely inside
     * `WebKernel::afterRequest()`, on a route that renders no widget. The desktop shell
     * probes that route with a 400 ms timeout, so every cold-window probe read as an app
     * that was not answering and the shell showed its starting countdown against an app that
     * was already up.
     *
     * Null is the honest answer rather than a stale or degraded reading, because the one
     * caller publishes a change and has nothing to say when it cannot see one. Skipping a
     * publish costs a widget update it is about to make anyway: the panel re-reads every five
     * seconds through {@see snapshot()}, and that render is what reopens the window, so an
     * app somebody is watching behaves exactly as before and an app nobody is watching stops
     * paying to measure itself.
     *
     * The `/proc` branch always answers. Its reading is a handful of file reads, so there is
     * nothing to defer, and deciding not to take it would cost more than taking it.
     */
    public function cachedSnapshot(): ?AppMemorySnapshot
    {
        $now = $this->clock->now();
        if ($this->memo !== null && ($now - $this->memoTakenAt) < $this->memoSeconds()) {
            return $this->memo;
        }

        // Neither branch spawns anything: `/proc` reads files, and a host that cannot be
        // enumerated at all falls back to this process's own arena.
        if ($this->processMemoryReader->isSupported() || !$this->processTable->isSupported()) {
            return $this->snapshot();
        }

        // Wall clock, for the reason spawnedTable() gives: this window is shared between
        // processes. A hit here means snapshot() below builds without spawning the table.
        $open = $this->tableCache->read($this->binDir(), $this->selfPid(), $this->memoSeconds(), time(), $problem);
        Result::success($problem ?? '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);

        return $open === null ? null : $this->snapshot();
    }

    /** How long one reading may stand in for the next, given what it costs to take. */
    private function memoSeconds(): int
    {
        return $this->processMemoryReader->isSupported()
            ? SettingsRegistry::APP_MEMORY_SNAPSHOT_TTL_SECONDS
            : $this->processTable->readingSeconds();
    }

    /** The measuring process, or 0 where PHP will not say. */
    private function selfPid(): int
    {
        $pid = getmypid();

        return $pid === false ? 0 : $pid;
    }

    /** The directory whose scripts mark a process as one of this app's. */
    private function binDir(): string
    {
        return rtrim($this->config->getAppDir(), '/\\') . '/bin';
    }

    private function build(): AppMemorySnapshot
    {
        $selfPid = $this->selfPid();
        $binDir = $this->binDir();

        if (!$this->processMemoryReader->isSupported()) {
            return $this->spawnedSnapshot($selfPid, $binDir);
        }

        $processes = [$this->selfProcess($selfPid)];

        foreach ($this->processMemoryReader->discoverAppProcesses($binDir, $selfPid) as $pid => $cmdline) {
            $reading = $this->processMemoryReader->read($pid);
            if ($reading === null) {
                // The process exited between the listing and the read, or is unreadable.
                // Omitting it understates the total by one process, which beats inventing
                // a figure.
                continue;
            }

            $processes[] = $this->process($pid, $cmdline, $binDir, $reading['bytes'], $reading['metric']);
        }

        return $this->assemble($processes);
    }

    /**
     * The same snapshot from the spawned process table, Win32's or `ps`'s.
     *
     * The measuring process is in that table too, so its row carries the process's real
     * working set instead of the PHP arena, which is the figure that made the Windows widget
     * understate the web tier by an order of magnitude. The arena is reported alongside it,
     * because that is what `memory_limit` governs.
     *
     * On macOS the table, which is `ps`'s, only says which processes there are, and each one's
     * figure is its physical footprint, because the resident size `ps` gives counts shared pages in
     * full. A process whose footprint cannot be read, such as one that ended since, keeps the
     * resident size, which drops the snapshot's metric to Rss.
     *
     * A table that could not be read is not an app with no processes, so it falls back to the
     * arena-only snapshot whose metric says so. A table that does not contain this process,
     * because it exited the instant after it asked or PHP reported no pid, keeps the arena row
     * instead, which drops the snapshot's metric to PhpArena and is the claim that reading
     * deserves.
     */
    private function spawnedSnapshot(int $selfPid, string $binDir): AppMemorySnapshot
    {
        $table = $this->spawnedTable($selfPid, $binDir);
        if ($table === []) {
            return $this->phpArenaOnlySnapshot($selfPid);
        }

        $processes = [];
        foreach ($table as $pid => $row) {
            $reading = $this->processMemoryReader->read($pid) ?? ['bytes' => $row['bytes'], 'metric' => MemoryMetric::Rss];
            if ($pid === $selfPid) {
                $processes[] = new ProcessMemory(
                    $pid,
                    ProcessRole::Web,
                    '',
                    $reading['bytes'],
                    $reading['metric'],
                    $this->phpMemoryLimitBytes(),
                    memory_get_usage(true),
                    memory_get_peak_usage(true),
                );
                continue;
            }

            $processes[] = $this->process($pid, $row['cmdline'], $binDir, $reading['bytes'], $reading['metric']);
        }

        if (!array_key_exists($selfPid, $table)) {
            $processes[] = $this->selfProcess($selfPid);
        }

        return $this->assemble($processes);
    }

    /**
     * The spawned process table, from the shared file window when one is still open and from
     * the host otherwise.
     *
     * The file tier is gated on the host being one that can be asked, and that gate is what
     * makes the `/proc` branch never write this file. Reaching this method does not mean the
     * host is Windows: the branch is chosen by {@see ProcessMemoryReader::isSupported()}, so a
     * Linux box whose `/proc` is unreadable, such as a hardened container or a fixture root
     * pointed at nothing, arrives here too. There the table is an unconditional empty array
     * costing nothing, and paying a disk write to memoize it is the bug this class exists to
     * fix, inverted.
     *
     * An empty table from a host that was asked is different, and is stored like any other
     * reading. It is not an error but a failed enumeration, which the caller renders as a
     * degraded snapshot, and it is the most expensive answer to keep re-asking for because a
     * probe that fails still pays the whole spawn. The instance memo has always held it for a
     * full window, and the file tier makes that true for a process that starts after it.
     *
     * @return array<int, array{cmdline: string, bytes: int}>
     */
    private function spawnedTable(int $selfPid, string $binDir): array
    {
        if (!$this->processTable->isSupported()) {
            return $this->processTable->appProcesses($binDir, $selfPid);
        }

        // Wall clock rather than the injected monotonic one: this window is compared across
        // processes, and a monotonic reading is only meaningful against another taken inside
        // the same process.
        $now = time();

        $cached = $this->tableCache->read($binDir, $selfPid, $this->memoSeconds(), $now, $problem);
        Result::success($problem ?? '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
        if ($cached !== null) {
            return $cached;
        }

        $table = $this->processTable->appProcesses($binDir, $selfPid);
        // The write is best-effort. One that fails costs the next request one probe and
        // nothing else, and there is no logger here to tell about it.
        $this->tableCache->write($binDir, $selfPid, $table, $now)->log($this->resultHandler, __METHOD__);

        return $table;
    }

    /** One discovered process, named and classified by the script it is running. */
    private function process(int $pid, string $cmdline, string $binDir, int $bytes, MemoryMetric $metric): ProcessMemory
    {
        $script = AppProcessCommandLine::script($cmdline, $binDir);

        return new ProcessMemory(
            $pid,
            ProcessRole::fromScript($script),
            $this->detailFor($script, $cmdline, $binDir),
            $bytes,
            $metric,
        );
    }

    /** The measuring process, the only one whose memory_limit is knowable from here. */
    private function selfProcess(int $selfPid): ProcessMemory
    {
        $reading = $this->processMemoryReader->readSelf();

        return new ProcessMemory(
            $selfPid,
            ProcessRole::Web,
            '',
            $reading['bytes'] ?? memory_get_usage(true),
            $reading['metric'] ?? MemoryMetric::PhpArena,
            $this->phpMemoryLimitBytes(),
            memory_get_usage(true),
            memory_get_peak_usage(true),
        );
    }

    /**
     * The last resort, when neither `/proc` nor a spawned process table could be read. It
     * reports this PHP process's arena and says so through the metric, so the widget states
     * that it is showing one process instead of presenting it as the app's total.
     */
    private function phpArenaOnlySnapshot(int $selfPid): AppMemorySnapshot
    {
        $bytes = memory_get_usage(true);

        return new AppMemorySnapshot(
            $bytes,
            [new ProcessMemory(
                $selfPid,
                ProcessRole::Web,
                '',
                $bytes,
                MemoryMetric::PhpArena,
                $this->phpMemoryLimitBytes(),
                $bytes,
                memory_get_peak_usage(true),
            )],
            MemoryMetric::PhpArena,
            $this->hostResources->effectiveMemoryBytes(),
        );
    }

    /**
     * Totals the rows and reports the weakest metric among them. A total that mixes one PSS
     * reading with one RSS reading is an RSS-grade number, and claiming otherwise overstates
     * its precision.
     *
     * @param list<ProcessMemory> $processes
     */
    private function assemble(array $processes): AppMemorySnapshot
    {
        $processes = $this->withWorkerRuns($processes);
        $total = 0;
        $metric = MemoryMetric::Pss;
        foreach ($processes as $process) {
            $total += $process->bytes;
            if ($process->metric->rank() < $metric->rank()) {
                $metric = $process->metric;
            }
        }

        // Web tier first, because it owns the limit bar, then the heaviest of the rest. The
        // reason to open the panel is to find what is growing.
        usort($processes, static function (ProcessMemory $a, ProcessMemory $b): int {
            if (($a->role === ProcessRole::Web) !== ($b->role === ProcessRole::Web)) {
                return $a->role === ProcessRole::Web ? -1 : 1;
            }

            return $b->bytes <=> $a->bytes;
        });

        return new AppMemorySnapshot($total, $processes, $metric, $this->hostResources->effectiveMemoryBytes());
    }

    /**
     * The rows with each task worker's detail naming the run it holds now, which the run rows
     * say, because a worker that drains the queue has long left the run its command line names.
     * That run, which {@see detailFor()} leaves as the worker's detail, names a worker whose row
     * no run names yet, as on Windows while the worker starts.
     *
     * @param list<ProcessMemory> $processes
     * @return list<ProcessMemory>
     */
    private function withWorkerRuns(array $processes): array
    {
        $workers = [];
        foreach ($processes as $process) {
            if ($process->role === ProcessRole::TaskWorker) {
                $workers[$process->pid] = ctype_digit($process->detail) ? (int) $process->detail : 0;
            }
        }
        if ($workers === []) {
            return $processes;
        }
        $runs = $this->taskWorkerRuns->describe($workers);

        return array_map(
            static fn(ProcessMemory $process): ProcessMemory => $process->role === ProcessRole::TaskWorker
                ? $process->withDetail($runs[$process->pid] ?? '')
                : $process,
            $processes,
        );
    }

    /**
     * Labels a scan lane with its connection type's name and other processes with their
     * argument. A task worker's detail is the number of the run its command line names, which
     * {@see withWorkerRuns()} reads and replaces with the run the worker holds.
     */
    private function detailFor(string $script, string $cmdline, string $binDir): string
    {
        $argument = AppProcessCommandLine::firstArgument($cmdline, $binDir);
        if ($argument === '') {
            return '';
        }

        return match (ProcessRole::fromScript($script)) {
            ProcessRole::TaskWorker => ctype_digit($argument) ? $argument : '',
            ProcessRole::ScanLane => ConnectionTypes::find($argument)?->laneName() ?? $argument,
            default => $argument,
        };
    }

    /** This process's `memory_limit` in bytes, or null when it is unlimited (-1) or unparseable. */
    public function phpMemoryLimitBytes(): ?int
    {
        return self::parseMemoryLimit((string) ini_get('memory_limit'));
    }

    /**
     * An ini shorthand byte value in bytes, or null for unlimited (`-1`) and for anything that
     * is not one. The suffix is optional, because a limit written in plain bytes such as
     * "268435456" is as valid an ini value as "256M".
     *
     * It is static and pure, taking the raw string instead of reading the ini itself.
     * `ini_set('memory_limit', …)` refuses any value below what the process has already
     * allocated: measured at 408 MB allocated, `ini_set('256M')` returns false, warns, and
     * leaves the limit reading `1G`. A test that drove this parse through the live ini
     * therefore passed or failed according to how much memory the tests scheduled before it
     * happened to use, and the test failure said nothing about that, because it compared 256M
     * against phpunit.xml.dist's 1G. That moved the whole suite's failure count between runs,
     * which a merge baseline cannot survive. Parsing a string needs no global state, so this
     * touches none.
     */
    public static function parseMemoryLimit(string $raw): ?int
    {
        $raw = trim($raw);
        if ($raw === '' || $raw === '-1') {
            return null;
        }

        if (preg_match('/^(\d+)\s*([kmg]?)$/i', $raw, $matches) !== 1) {
            return null;
        }

        $bytes = (int) $matches[1];

        return match (strtolower($matches[2])) {
            'k'     => $bytes * 1024,
            'm'     => $bytes * 1048576,
            'g'     => $bytes * 1073741824,
            default => $bytes,
        };
    }
}
