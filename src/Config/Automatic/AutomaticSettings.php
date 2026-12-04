<?php

declare(strict_types=1);

namespace App\Config\Automatic;

use App\Config\SettingsRegistry;
use App\Core\Diagnostics\HostResources;
use App\Core\Files\LongNameMode;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\CountFormatter;

/**
 * The single owner of every Automatic formula, and the one place
 * {@see SettingsRegistry::AUTO} becomes a number.
 *
 * The runtime and the UI resolve through this same object, and that is the point rather
 * than a convenience. The settings page promises a value with its reasoning, such as
 * Automatic currently being 8 from 32 CPU cores halved and capped at 8. A page that
 * computed that itself would make the promise and the behavior two implementations of one
 * rule, free to drift, with the drift invisible because the page is the only place anyone
 * checks. Everything asks here.
 *
 * The formulas are clamps over a machine fact, and their coefficients and bounds live on
 * {@see SettingsRegistry} with the measurements that produced them. Two properties are
 * deliberate across all of them.
 *
 * Each is bounded at both ends. An automatic setting that can run away is worse than a
 * fixed one, because nobody chose the value it ran away to.
 *
 * Each resolves the common case to the historical default. An 8-core machine still gets 4
 * mediainfo workers. Automatic is meant to help the machines the old fixed default was
 * wrong for, the 2-core NAS and the large server, rather than to churn everyone else's
 * install.
 *
 * It is stateless and free of side effects, with no clock, no filesystem write and no
 * logging. Every method is a pure function of its inputs and the host probes, which is what
 * lets a test state a CPU count and a row count and assert an exact number.
 */
final class AutomaticSettings
{
    private readonly HostPlatform $platform;

    /**
     * Every dependency defaults to a real instance, deliberately rather than as lazy
     * wiring. They are stateless probes over `/proc`, `/sys` and ICU with no collaborators
     * of their own, and the main caller, {@see \App\Config\Config}, is built by the
     * composition root before the container exists, so it cannot be handed one. Zero
     * required parameters keeps `new AutomaticSettings()` legitimate there while the
     * container still binds a shared instance for everyone else.
     *
     * A test passes fakes positionally to state a CPU count, a host zone or a platform outright.
     */
    public function __construct(
        private readonly HostResources $host = new HostResources(),
        private readonly HostTimezone $hostTimezone = new HostTimezone(),
        ?HostPlatform $platform = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    /**
     * `mediainfo_workers` is the most MediaInfo reads at once a run may use, and the run itself
     * measures how many of them read the files fastest; see
     * {@see \App\MediaInfo\Worker\MediaInfoReadPace}. The most is the smaller of the CPU clamp and what the memory ceiling
     * holds. The CPU clamp is the core count halved and held between the registry's minimum
     * and maximum.
     *
     * See {@see SettingsRegistry::MEDIAINFO_WORKERS_AUTO_CPU_DIVISOR} for why the CPU curve
     * is shallow and capped. The pool is bound by the media array rather than by CPU, so
     * the CPU count is a machine-size proxy rather than a parallelism model.
     *
     * The second cap is the memory one, and it is not redundant with the first. Cgroups cap
     * allocation and not visibility, so a container held to 128 MiB on an 8-core NAS still
     * reads 8 cores here, asks for 4 workers and gets killed. The two caps answer different
     * questions and the smaller wins. See
     * {@see SettingsRegistry::MEDIAINFO_WORKERS_AUTO_MEMORY_PER_WORKER_MB}.
     *
     * An unknown CPU count resolves to the floor rather than to the historical 4. Not being
     * able to tell how big the machine is and the machine being small are the same
     * situation for the one decision being made, and the floor is the answer that cannot
     * oversubscribe a machine that also has to serve the UI. An unknown memory ceiling does
     * not cap at all, because there is nothing to state.
     */
    public function mediaInfoWorkers(): AutomaticValue
    {
        $cpus = $this->host->effectiveCpuCount();
        if ($cpus === null) {
            return new AutomaticValue(
                (string) SettingsRegistry::MEDIAINFO_WORKERS_AUTO_MIN,
                'the most at once, which is the minimum, because the number of processor cores is unknown'
                    . $this->measuringNote(SettingsRegistry::MEDIAINFO_WORKERS_AUTO_MIN),
            );
        }

        $raw = intdiv($cpus, SettingsRegistry::MEDIAINFO_WORKERS_AUTO_CPU_DIVISOR);
        $workers = $this->clamp(
            $raw,
            SettingsRegistry::MEDIAINFO_WORKERS_AUTO_MIN,
            SettingsRegistry::MEDIAINFO_WORKERS_AUTO_MAX,
        );

        $note = sprintf(
            'the most at once, from %s ÷ %d%s',
            CountFormatter::withNoun($cpus, 'CPU core', 'CPU cores'),
            SettingsRegistry::MEDIAINFO_WORKERS_AUTO_CPU_DIVISOR,
            $this->clampNote($raw, $workers, ''),
        );

        $byMemory = $this->workersMemoryAllows();
        if ($byMemory !== null && $byMemory < $workers) {
            $note .= sprintf(
                ', held to %d by a %d MB memory ceiling',
                $byMemory,
                $this->effectiveMemoryMb() ?? 0,
            );
            $workers = $byMemory;
        }

        return new AutomaticValue((string) $workers, $note . $this->measuringNote($workers));
    }

    /**
     * The sentence that says a run measures, which follows the sentence about the most reads
     * at once. The number above is only a ceiling, because {@see \App\MediaInfo\Worker\MediaInfoReadPace}
     * finds during each run how many reads at once read the files fastest. It begins with the
     * full stop that ends the sentence before it, and the page adds the one that ends it.
     */
    private function measuringNote(int $ceiling): string
    {
        $start = min(SettingsRegistry::MEDIAINFO_READS_AUTO_START, $ceiling);

        return match (true) {
            $ceiling <= 1 => '',
            $ceiling <= $start => sprintf('. A scan starts with %d, measures how fast it reads the files, and goes down to 1 when that is clearly faster', $start),
            default => sprintf('. A scan starts with %d and measures how fast it reads the files: it tries one more read at once, and two more when one more is not clearly faster, keeps a number only when it reads the files clearly faster, and goes back down when it does not', $start),
        };
    }

    /**
     * How many mediainfo workers the effective memory ceiling has room for, or null when
     * the ceiling is unknown, which covers Windows and an unreadable `/proc`.
     */
    private function workersMemoryAllows(): ?int
    {
        $ceilingMb = $this->effectiveMemoryMb();
        if ($ceilingMb === null) {
            return null;
        }

        return max(
            SettingsRegistry::MEDIAINFO_WORKERS_AUTO_MEMORY_MIN,
            intdiv($ceilingMb, SettingsRegistry::MEDIAINFO_WORKERS_AUTO_MEMORY_PER_WORKER_MB),
        );
    }

    /** The effective memory ceiling in whole MB, rounded down. */
    private function effectiveMemoryMb(): ?int
    {
        $bytes = $this->host->effectiveMemoryBytes();

        return $bytes === null ? null : intdiv($bytes, 1048576);
    }

    /**
     * `scan.parallel_enrichment_processes` is how many scan lanes the memory available now
     * holds: what is left after the memory kept for the scan and one
     * {@see SettingsRegistry::SCAN_LANES_AUTO_MEMORY_PER_LANE_MB} share for each metadata
     * provider lane, divided by that same share, held between the bounds.
     *
     * The memory kept for the scan is {@see SettingsRegistry::SCAN_LANES_AUTO_RESERVE_MB} and
     * {@see SettingsRegistry::SCAN_LANES_AUTO_RESERVE_MB_PER_100K_FILES} for each 100,000 files
     * the scan walked, because the scanning process grows with the size of the scan after its
     * lanes start.
     *
     * A metadata provider's lane starts at once whatever the limit is, because it waits on
     * the other lanes' answers, so the limit counts only the other lanes and the memory the
     * provider lanes hold is planned before them.
     *
     * It reads the memory available at the moment of the call rather than the machine's
     * total, because the scan asks when its lanes start and everything else already running
     * has taken its share by then. When the available memory cannot be read, as under PHP's
     * built-in server on Windows, whose FFI is refused outside the command line, the lanes are
     * planned with {@see SettingsRegistry::SCAN_LANES_AUTO_UNKNOWN_AVAILABLE_MB}, what a machine
     * with 2 GB had available, because every lane at once is the plan a small machine cannot
     * hold, and the derivation says the figure was assumed.
     *
     * @param int $providerLanes How many metadata provider lanes start beside the counted ones.
     * @param int $scanFiles How many files the scan walked, or 0 when that is not known.
     */
    public function scanLanes(int $providerLanes = 0, int $scanFiles = 0): AutomaticValue
    {
        $bytes = $this->host->effectiveAvailableMemoryBytes();
        $assumed = $bytes === null;
        $bytes ??= SettingsRegistry::SCAN_LANES_AUTO_UNKNOWN_AVAILABLE_MB * 1048576;

        $providerLanes = max(0, $providerLanes);
        $scanFiles = max(0, $scanFiles);
        $providerMb = $providerLanes * SettingsRegistry::SCAN_LANES_AUTO_MEMORY_PER_LANE_MB;
        // Rounded up, so a scan of a single file keeps a whole MB for it.
        $reserveMb = SettingsRegistry::SCAN_LANES_AUTO_RESERVE_MB
            + intdiv($scanFiles * SettingsRegistry::SCAN_LANES_AUTO_RESERVE_MB_PER_100K_FILES + 99999, 100000);
        $availableMb = intdiv($bytes, 1048576);
        $raw = intdiv(
            max(0, $availableMb - $reserveMb - $providerMb),
            SettingsRegistry::SCAN_LANES_AUTO_MEMORY_PER_LANE_MB,
        );
        $lanes = $this->clamp($raw, SettingsRegistry::SCAN_LANES_AUTO_MIN, SettingsRegistry::SCAN_LANES_AUTO_MAX);

        return new AutomaticValue((string) $lanes, sprintf(
            '%s%s MB available, less %s MB kept for %s%s, ÷ %d MB per process%s',
            $assumed ? 'planned as for a machine with 2 GB of memory, because Tabularr cannot read how much memory is available on this machine: ' : '',
            CountFormatter::format($availableMb),
            CountFormatter::format($reserveMb),
            $scanFiles === 0 ? 'the scan' : 'a scan of ' . CountFormatter::withNoun($scanFiles, 'file', 'files'),
            match ($providerLanes) {
                0 => '',
                1 => sprintf(' and %s MB for the metadata provider lane', CountFormatter::format($providerMb)),
                default => sprintf(' and %s MB for the %d metadata provider lanes', CountFormatter::format($providerMb), $providerLanes),
            },
            SettingsRegistry::SCAN_LANES_AUTO_MEMORY_PER_LANE_MB,
            $this->clampNote($raw, $lanes, ''),
        ));
    }

    /**
     * `library_cache_size_mb` is the machine's memory divided by
     * {@see SettingsRegistry::LIBRARY_CACHE_AUTO_MEMORY_DIVISOR}, held between
     * {@see SettingsRegistry::LIBRARY_CACHE_AUTO_MIN_MB} and
     * {@see SettingsRegistry::LIBRARY_CACHE_AUTO_MB}. A machine with 4 GB or more gets the
     * maximum, which holds the folder view's 55.8 MB working set whole.
     *
     * The ceiling scales with memory and not with the library, because no ceiling between
     * 16 MB and 400 MB moves the folder view's timing on a large library while
     * resident memory follows it. Unknown memory resolves to the maximum, as before.
     */
    public function libraryCacheSizeMb(): AutomaticValue
    {
        $memoryMb = $this->effectiveMemoryMb();
        if ($memoryMb === null) {
            return new AutomaticValue(
                (string) SettingsRegistry::LIBRARY_CACHE_AUTO_MB,
                'the maximum, because the available memory is unknown, and it holds all 55.8 MB of database pages that the folder view was measured to read',
            );
        }

        $raw = intdiv($memoryMb, SettingsRegistry::LIBRARY_CACHE_AUTO_MEMORY_DIVISOR);
        $cacheMb = $this->clamp($raw, SettingsRegistry::LIBRARY_CACHE_AUTO_MIN_MB, SettingsRegistry::LIBRARY_CACHE_AUTO_MB);

        return new AutomaticValue((string) $cacheMb, sprintf(
            '%s MB of memory ÷ %d%s',
            CountFormatter::format($memoryMb),
            SettingsRegistry::LIBRARY_CACHE_AUTO_MEMORY_DIVISOR,
            $this->clampNote($raw, $cacheMb, ' MB'),
        ));
    }

    /**
     * `tasks.max_parallel_workers` is the smaller of the CPU clamp and what the memory
     * holds. The CPU clamp is one task per core, held between
     * {@see SettingsRegistry::TASK_WORKERS_AUTO_MIN} and
     * {@see SettingsRegistry::TASK_WORKERS_AUTO_MAX}, so a 2-core machine runs two at once
     * and one with 4 cores or more runs the four every install ran before.
     *
     * The memory cap is the machine's memory, cgroup ceiling included, less
     * {@see SettingsRegistry::TASK_WORKERS_AUTO_RESERVE_MB}, divided by
     * {@see SettingsRegistry::TASK_WORKERS_AUTO_MEMORY_PER_WORKER_MB}. It reads the total
     * rather than what is free now, because the cap stands for the whole time a queue
     * drains, and a task already running holds memory the next one does not need again.
     *
     * An unknown CPU count resolves to the minimum, for the reason
     * {@see mediaInfoWorkers()} gives, and unknown memory caps nothing.
     */
    public function taskWorkers(): AutomaticValue
    {
        $cpus = $this->host->effectiveCpuCount();
        if ($cpus === null) {
            $workers = SettingsRegistry::TASK_WORKERS_AUTO_MIN;
            $note = 'the minimum, because the number of processor cores is unknown';
        } else {
            $workers = $this->clamp($cpus, SettingsRegistry::TASK_WORKERS_AUTO_MIN, SettingsRegistry::TASK_WORKERS_AUTO_MAX);
            $note = sprintf(
                '%s, one task each%s',
                CountFormatter::withNoun($cpus, 'CPU core', 'CPU cores'),
                $this->clampNote($cpus, $workers, ''),
            );
        }

        $memoryMb = $this->effectiveMemoryMb();
        if ($memoryMb !== null) {
            $byMemory = max(
                SettingsRegistry::TASK_WORKERS_AUTO_MEMORY_MIN,
                intdiv(max(0, $memoryMb - SettingsRegistry::TASK_WORKERS_AUTO_RESERVE_MB), SettingsRegistry::TASK_WORKERS_AUTO_MEMORY_PER_WORKER_MB),
            );
            if ($byMemory < $workers) {
                $note .= sprintf(', held to %d by %s MB of memory', $byMemory, CountFormatter::format($memoryMb));
                $workers = $byMemory;
            }
        }

        return new AutomaticValue((string) $workers, $note);
    }

    /**
     * `general.timezone`, which is the host machine's own zone.
     *
     * It is server-side by definition and never the browser's. This single value stamps log
     * lines, task history and every rendered date, so a per-viewer answer would make one
     * log line mean different times to different readers. See {@see HostTimezone} for why
     * `date_default_timezone_get()` is not the source.
     */
    public function timezone(): AutomaticValue
    {
        $zone = $this->hostTimezone->identifier();

        return new AutomaticValue($zone, sprintf('this server’s timezone (%s)', $zone));
    }

    /**
     * `library.long_names`, which fits Windows paths on a Windows host and file names on every
     * other host. The Windows Path Limit is a Windows problem, so no other host assumes a
     * Windows client.
     */
    public function longNames(): AutomaticValue
    {
        return $this->platform->isWindows()
            ? new AutomaticValue(LongNameMode::FitWindowsPaths->value, 'Fit Windows Paths, because Tabularr runs on Windows')
            : new AutomaticValue(LongNameMode::FitFileNames->value, sprintf('Fit File Names, because Tabularr runs on %s', $this->platform === HostPlatform::MacOs ? 'macOS' : $this->platform->familyName()));
    }

    /**
     * The resolved value for any auto-capable key, for a caller that holds a key rather
     * than a call site, such as the settings page rendering a row or a test sweeping every
     * auto key.
     */
    public function forKey(string $key): ?AutomaticValue
    {
        return match ($key) {
            'mediainfo_workers'     => $this->mediaInfoWorkers(),
            'library_cache_size_mb' => $this->libraryCacheSizeMb(),
            'general.timezone'      => $this->timezone(),
            'library.long_names'    => $this->longNames(),
            'scan.parallel_enrichment_processes' => $this->scanLanes(),
            'tasks.max_parallel_workers' => $this->taskWorkers(),
            // This is not a null standing in for zero. An auto-capable key with no arm here
            // is a wiring mistake, and the settings page would otherwise render Automatic
            // over a blank value with nothing to say why.
            default                 => null,
        };
    }

    private function clamp(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }

    /** The trailing clamp note, such as capped at N or raised to N, empty when untouched. */
    private function clampNote(int $raw, int $clamped, string $unit): string
    {
        if ($clamped < $raw) {
            return sprintf(', capped at %d%s', $clamped, $unit);
        }
        if ($clamped > $raw) {
            return sprintf(', raised to the minimum %d%s', $clamped, $unit);
        }

        return '';
    }
}
