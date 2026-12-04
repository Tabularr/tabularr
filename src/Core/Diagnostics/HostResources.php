<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Config\SettingsRegistry;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\ProcessEnvironment;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\SystemMonotonicClock;

/**
 * What the machine underneath this process has to offer: total RAM, currently available RAM,
 * and how many CPUs the kernel exposes.
 *
 * It reads `/proc` directly rather than going through an extension, for the reason
 * {@see ProcessMemoryReader} does. No PHP API reports host memory, and shelling out to `free`
 * or `nproc` at boot is both slower and unavailable in a minimal image. The `/proc` root is a
 * constructor parameter so a test can point at a fixture tree.
 *
 * Every reader returns null rather than a guess when the figure cannot be obtained.
 *
 * Windows has no `/proc` either, and asks kernel32's `GlobalMemoryStatusEx` through
 * {@see Kernel32MemoryStatus}, which costs microseconds. Without FFI, or where PHP refuses it,
 * as its built-in web server does when `ffi.enable` is `preload`, it asks CIM through
 * PowerShell instead, and only when that fails too are the memory figures absent, so the
 * startup banner prints that they are unavailable instead of a made-up number.
 *
 * macOS has no `/proc` either, and asks the kernel through `sysctl` and `vm_stat`, the only
 * readers there. Measured on an M2 under macOS 27 from an ad-hoc signed FrankenPHP: 4.5 ms for
 * `sysctl` and 3.9 ms for `vm_stat`. Total memory and the CPU count never change while the
 * process lives, so each is asked once per instance.
 *
 * {@see totalMemoryBytes()}, {@see availableMemoryBytes()} and {@see cpuCount()} are host
 * figures, for an operator reading a boot line, and never an input to a sizing decision.
 * Inside a memory-limited container `MemTotal` still reports the host's RAM rather than the
 * cgroup's ceiling, and `/proc/cpuinfo` still lists every core on the machine rather than the
 * fraction this container may use.
 *
 * {@see effectiveCpuCount()}, {@see effectiveMemoryBytes()} and
 * {@see effectiveAvailableMemoryBytes()} are the ones to size against. They apply the
 * cgroup's CPU quota, memory ceiling and memory headroom, so they answer how much of this
 * machine this process may actually use.
 */
final class HostResources
{
    private const string DEFAULT_PROC_ROOT = '/proc';
    private const string DEFAULT_CGROUP_ROOT = '/sys/fs/cgroup';

    /** `/proc/meminfo` reports every figure in kilobytes, always with a ' kB' suffix. */
    private const int KB = 1024;

    /** @var array<string, int|null> The `sysctl` answers already read, by name. */
    private array $sysctlAnswers = [];

    /** When CIM was last asked for the Windows memory figures, in the clock's seconds, or null before. */
    private ?float $cimAskedAt = null;

    /** What CIM last answered, or null while it has never answered. */
    private ?PhysicalMemory $cimMemory = null;

    private readonly HostPlatform $platform;

    /**
     * The platform and the reader are parameters so a test can drive the macOS branch on any
     * host, for the reason {@see WindowsProcessTable} takes its platform, and the clock is one
     * so a test can move past the few seconds a CIM answer stands.
     */
    public function __construct(
        private readonly string $procRoot = self::DEFAULT_PROC_ROOT,
        private readonly string $cgroupRoot = self::DEFAULT_CGROUP_ROOT,
        ?HostPlatform $platform = null,
        private readonly CommandOutputReader $reader = new CommandOutputReader(),
        private readonly PhysicalMemoryReader $windowsMemory = new Kernel32MemoryStatus(),
        private readonly MonotonicClock $clock = new SystemMonotonicClock(),
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    /** Total physical RAM in bytes, or null when the host will not say. */
    public function totalMemoryBytes(): ?int
    {
        return $this->meminfoBytes('MemTotal') ?? $this->sysctlInt('hw.memsize') ?? $this->windowsMemory()?->totalBytes;
    }

    /**
     * RAM available for a new allocation without swapping, in bytes.
     *
     * The figure is `MemAvailable`, the kernel's own estimate, which already accounts for the
     * reclaimable part of the page cache. It is not `MemFree`, which on a box that has been up
     * a while reads near zero and means nothing.
     *
     * On macOS it is free plus inactive pages from `vm_stat`, which is how psutil and Activity
     * Monitor's pressure read it. Inactive pages are what macOS reclaims first. On Windows it
     * is `ullAvailPhys`, which counts the standby list as free.
     */
    public function availableMemoryBytes(): ?int
    {
        return $this->meminfoBytes('MemAvailable') ?? $this->vmStatAvailableBytes() ?? $this->windowsMemory()?->availableBytes;
    }

    /**
     * What Windows reports, or null on any other host. Kernel32 is read fresh each time,
     * because it costs microseconds. When it cannot answer, CIM answers, which costs a
     * PowerShell start of 0.3 to 0.8 seconds on an idle machine, so its answer, or its
     * failure, stands for {@see SettingsRegistry::WINDOWS_MEMORY_CIM_SECONDS}, and the figures
     * one page or one scan plan reads together come from one query.
     *
     * The query is stopped after {@see SettingsRegistry::WINDOWS_MEMORY_CIM_LIMIT_SECONDS},
     * because PHP's built-in web server asks it for every page, and on a busy machine a page
     * that waited for it passed PHP's 30 seconds and was a blank error page. A query that
     * fails or is stopped keeps the figures the last one gave, so a busy moment never makes a
     * machine whose memory was known read as one whose memory is not. Only a process whose
     * query has never answered reads the memory as unknown, and each Automatic setting then
     * says what it assumed.
     */
    private function windowsMemory(): ?PhysicalMemory
    {
        if (!$this->platform->isWindows()) {
            return null;
        }
        $memory = $this->windowsMemory->read();
        if ($memory !== null) {
            return $memory;
        }

        $now = $this->clock->now();
        if ($this->cimAskedAt === null || $now - $this->cimAskedAt >= SettingsRegistry::WINDOWS_MEMORY_CIM_SECONDS) {
            $output = $this->reader->read(self::windowsMemoryCommand(), [], SettingsRegistry::WINDOWS_MEMORY_CIM_LIMIT_SECONDS);
            // The window starts when the query ends, so a query that took its whole limit is
            // not asked again at once.
            $this->cimAskedAt = $this->clock->now();
            $this->cimMemory = ($output->isSuccess() ? self::parseCimMemory($output->getValue()) : null) ?? $this->cimMemory;
        }

        return $this->cimMemory;
    }

    /**
     * The figures {@see windowsMemoryCommand()} printed, or null when its output is not two
     * whole numbers of KB with the free figure no larger than the total. It is public and pure
     * so a captured output can be tested on any host.
     */
    public static function parseCimMemory(string $output): ?PhysicalMemory
    {
        if (preg_match('/^\s*(\d+) (\d+)\s*$/', $output, $m) !== 1) {
            return null;
        }
        $total = (int) $m[1] * self::KB;
        $free = (int) $m[2] * self::KB;

        return $total > 0 && $free <= $total ? new PhysicalMemory($total, $free) : null;
    }

    /**
     * The PowerShell command that asks CIM for the total and the free physical memory, which
     * it prints as two numbers of KB on one line. The query gives up after
     * {@see SettingsRegistry::WINDOWS_MEMORY_CIM_TIMEOUT_SECONDS}, because the reader waits for
     * PowerShell to exit and has no time limit of its own.
     */
    public static function windowsMemoryCommand(): CommandLine
    {
        return CommandLine::create('powershell.exe')->with(
            '-NoProfile',
            '-NonInteractive',
            '-NoLogo',
            '-Command',
            sprintf(
                "\$o = Get-CimInstance Win32_OperatingSystem -Property TotalVisibleMemorySize,FreePhysicalMemory -OperationTimeoutSec %d; '{0} {1}' -f \$o.TotalVisibleMemorySize, \$o.FreePhysicalMemory",
                SettingsRegistry::WINDOWS_MEMORY_CIM_TIMEOUT_SECONDS,
            ),
        );
    }

    /**
     * How much more memory this process may take right now without swapping or a kill, in
     * bytes, or null when it cannot be read. It is the size to plan concurrent children
     * against, as {@see effectiveMemoryBytes()} is the size to plan one process against.
     *
     * It is {@see availableMemoryBytes()} narrowed by the headroom left under every cgroup
     * ceiling that applies. Headroom is the limit minus the group's usage, plus its inactive
     * file cache, which the kernel reclaims before it kills anything. That matches how
     * `MemAvailable` counts reclaimable cache on the host side. A systemd `MemoryMax=384M`
     * unit on a 16 GB host therefore reads near 384 MB less what the unit already holds,
     * rather than the host's free gigabytes.
     */
    public function effectiveAvailableMemoryBytes(): ?int
    {
        $available = $this->availableMemoryBytes();

        foreach ($this->controlDirectories('memory') as [$directory, $unified]) {
            $limit = $this->constrainingLimitIn($directory, $unified);
            if ($limit === null) {
                continue;
            }
            $usage = $this->cgroupInt($directory . '/' . ($unified ? 'memory.current' : 'memory.usage_in_bytes'));
            if ($usage === null) {
                continue;
            }
            $inactiveFile = $this->cgroupStat($directory . '/memory.stat', $unified ? 'inactive_file' : 'total_inactive_file') ?? 0;
            $headroom = max(0, $limit - $usage + min($inactiveFile, $usage));
            $available = $available === null ? $headroom : min($available, $headroom);
        }

        return $available;
    }

    /**
     * How much memory this process may actually use, in bytes. It is {@see totalMemoryBytes()}
     * narrowed by the cgroup memory ceiling when one is set, and null when neither is known.
     *
     * Every sizing decision and every announced ceiling goes through this reader, because the
     * alternative is a measured lie. Under a 128 MiB container cap the task engine announced
     * `limit=2048M`, its PHP `memory_limit`, which is what it had been asked, and the worker
     * was killed at 225 rows into an index. Every number the app printed was internally
     * consistent and none of them was the number that ended the run. `MemTotal` cannot help,
     * because cgroups cap allocation rather than visibility: a 128 MiB container on a 128 GiB
     * host reads 128 GiB from `/proc/meminfo`.
     *
     * {@see cgroupMemoryLimitBytes()} says what counts as a ceiling being set.
     */
    public function effectiveMemoryBytes(): ?int
    {
        $total = $this->totalMemoryBytes();
        $ceiling = $this->cgroupMemoryLimitBytes();

        if ($ceiling === null) {
            return $total;
        }

        return $total === null ? $ceiling : min($total, $ceiling);
    }

    /**
     * The cgroup memory ceiling in bytes, or null when this process is not constrained by one
     * or the figure cannot be read.
     *
     * Both cgroup generations are read because both are in the field. v2 has the unified
     * `memory.max`, an integer or the literal `max` when unlimited. v1 has
     * `memory/memory.limit_in_bytes`, which expresses unlimited as a huge sentinel rather than
     * a word: `PAGE_SIZE`-aligned `LONG_MAX`, usually 9223372036854771712.
     *
     * It consults every file that applies to this process rather than the root alone. See
     * {@see controlDirectories()}, which exists because a systemd `MemoryMax=` sits on the unit's
     * own cgroup and the root file is not present on such a host.
     *
     * A ceiling at or above the host's own RAM is reported as no ceiling, and that one rule
     * handles both the v1 sentinel and an operator setting a cap larger than the machine.
     * Without it {@see effectiveMemoryBytes()} announces a limit of 8 EiB on every
     * unconstrained Linux box, which is worse than saying nothing. When the host figure is
     * unreadable the sentinel is still recognized on its own size.
     *
     * It is tolerant, for the reason {@see cgroupCpuQuota()} is. A runtime that reports its
     * limits in a shape this does not recognize leaves every consumer on the behavior that
     * existed before this method rather than on a guess.
     */
    public function cgroupMemoryLimitBytes(): ?int
    {
        $tightest = null;
        foreach ($this->controlDirectories('memory') as [$directory, $unified]) {
            $ceiling = $this->constrainingLimitIn($directory, $unified);
            if ($ceiling !== null && ($tightest === null || $ceiling < $tightest)) {
                $tightest = $ceiling;
            }
        }

        return $tightest;
    }

    /**
     * Every cgroup directory whose `$controller` files apply to this process, innermost
     * first: its own cgroup, then each ancestor up to the root. Each entry says whether it is
     * the v2 unified hierarchy, which holds every controller's files in one directory, or v1,
     * which nests each controller under a directory of its own name.
     *
     * The walk is the point. A container process sits at the root of its own cgroup namespace,
     * so `<root>/memory.max` is its limit and reading only that file worked everywhere the app
     * had been measured. Under systemd that file is not present, because a `MemoryMax=` on the
     * unit lives at `/sys/fs/cgroup/system.slice/tabularr.service/memory.max`, and the app
     * sized itself against the host's whole RAM while the kernel stood ready to reclaim at a
     * fraction of it. Measured on Debian 13 with `MemoryMax=384M`: banner "Total Memory: 3.83
     * GB", cgroup file 402653184. See OS_TESTING_MATRIX.md row M19. A `CPUQuota=` on the unit
     * writes `cpu.max` in that same directory.
     *
     * The tightest of them wins rather than the innermost, because a limit on a parent slice
     * constrains this process as much as one on its own leaf, and a leaf that says `max` under
     * a capped slice would otherwise report unconstrained.
     *
     * `/proc/self/cgroup` is the only thing that knows the path, and it is optional. A kernel
     * that does not expose it, or a `procRoot` fixture without it, leaves the root files as the
     * only candidates, which is the behavior that existed before this walk.
     *
     * @param string $controller The v1 controller, `memory` or `cpu`.
     * @return list<array{string, bool}> Each directory and whether it is v2.
     */
    private function controlDirectories(string $controller): array
    {
        $directories = [];
        foreach ($this->cgroupPathsForThisProcess($controller) as $hierarchy => $path) {
            // v2's unified hierarchy has no controller directory, and v1 nests under one.
            $base = $hierarchy === '' ? $this->cgroupRoot : $this->cgroupRoot . '/' . $hierarchy;
            $segments = array_values(array_filter(explode('/', $path), static fn(string $s): bool => $s !== ''));

            while (true) {
                $directories[] = [rtrim($base . '/' . implode('/', $segments), '/'), $hierarchy === ''];
                if ($segments === []) {
                    break;
                }
                array_pop($segments);
            }
        }

        // The root directories are always included. They are the container case, and the
        // fallback for a host whose /proc/self/cgroup could not be read.
        $directories[] = [$this->cgroupRoot, true];
        $directories[] = [$this->cgroupRoot . '/' . $controller, false];

        $unique = [];
        foreach ($directories as $entry) {
            $unique[$entry[0] . '|' . ($entry[1] ? '2' : '1')] = $entry;
        }

        return array_values($unique);
    }

    /** The limit set in one cgroup directory, or null when it does not constrain this process. */
    private function constrainingLimitIn(string $directory, bool $unified): ?int
    {
        $limit = $this->cgroupInt($directory . '/' . ($unified ? 'memory.max' : 'memory.limit_in_bytes'));

        return $limit === null ? null : $this->ceilingIfConstraining($limit);
    }

    /** A cgroup file holding one whole number, or null when it is absent or says something else. */
    private function cgroupInt(string $file): ?int
    {
        $raw = @file_get_contents($file);
        if (!is_string($raw) || preg_match('/^\s*(\d+)\s*$/', $raw, $m) !== 1) {
            return null;
        }

        return (int) $m[1];
    }

    /** One `name value` line of a cgroup `memory.stat` file, or null when it is absent. */
    private function cgroupStat(string $file, string $name): ?int
    {
        $raw = @file_get_contents($file);
        if (!is_string($raw) || preg_match('/^' . preg_quote($name, '/') . '\s+(\d+)\s*$/m', $raw, $m) !== 1) {
            return null;
        }

        return (int) $m[1];
    }

    /**
     * This process's cgroup path per hierarchy, keyed by `''` for v2 and by `$controller`
     * for v1.
     *
     * `/proc/self/cgroup` holds `hierarchy:controllers:path` per line. v2 writes the single
     * line `0::/some/path`, whose controller field is empty. v1 writes one line per
     * controller group, such as `4:cpu,cpuacct:/path`, and only the one naming `$controller`
     * holds its limit. Anything else is ignored rather than guessed at.
     *
     * @return array<string, string>
     */
    private function cgroupPathsForThisProcess(string $controller): array
    {
        $raw = @file_get_contents($this->procRoot . '/self/cgroup');
        if (!is_string($raw)) {
            return [];
        }

        $paths = [];
        foreach (preg_split('/\R/', $raw) ?: [] as $line) {
            $parts = explode(':', trim($line), 3);
            if (count($parts) !== 3 || $parts[2] === '') {
                continue;
            }
            [, $controllers, $path] = $parts;
            if ($controllers === '') {
                $paths[''] = $path;
                continue;
            }
            if (in_array($controller, explode(',', $controllers), true)) {
                $paths[$controller] = $path;
            }
        }

        return $paths;
    }

    /** A raw cgroup figure, or null when it does not actually constrain this process. */
    private function ceilingIfConstraining(int $bytes): ?int
    {
        if ($bytes <= 0) {
            return null;
        }

        $total = $this->totalMemoryBytes();
        if ($total !== null) {
            return $bytes >= $total ? null : $bytes;
        }

        // There is no host figure to compare against, so only the v1 unlimited sentinel is
        // still recognizable, by being far larger than any real machine. Halving PHP_INT_MAX
        // keeps that test true for every sentinel the kernel has used, without naming a
        // number this file would then have to maintain.
        return $bytes >= (PHP_INT_MAX >> 1) ? null : $bytes;
    }

    /**
     * How many logical CPUs the kernel exposes, or null when it cannot be determined.
     *
     * Without `/proc` it asks `sysctl hw.logicalcpu` on macOS and reads `NUMBER_OF_PROCESSORS`
     * on Windows, which is what makes the figure appear on the Windows development box rather
     * than reading as unavailable on the one platform where a developer is looking at it.
     */
    public function cpuCount(): ?int
    {
        $cpuinfo = @file_get_contents($this->procRoot . '/cpuinfo');
        if (is_string($cpuinfo) && $cpuinfo !== '') {
            $count = preg_match_all('/^processor\s*:/mi', $cpuinfo);
            if (is_int($count) && $count > 0) {
                return $count;
            }
        }

        $logical = $this->sysctlInt('hw.logicalcpu');
        if ($logical !== null) {
            return $logical;
        }

        if (!$this->platform->isWindows()) {
            return null;
        }

        // The read goes through ProcessEnvironment because Windows chose this name rather
        // than this project, so its spelling in the block is not ours to assume.
        $env = ProcessEnvironment::get('NUMBER_OF_PROCESSORS');
        if ($env !== null && ctype_digit(trim($env)) && (int) trim($env) > 0) {
            return (int) trim($env);
        }

        return null;
    }

    /**
     * How many CPUs this process may actually use. It is {@see cpuCount()} narrowed by the
     * CPUs this process may be scheduled on and by the cgroup CPU quota, and null when none
     * of them can be determined.
     *
     * A worker pool is sized against this reader. A container pinned to 2 CPUs on a 48-core
     * host reports 48 in `/proc/cpuinfo`, because cgroups cap scheduling rather than
     * visibility, so sizing off the raw count puts 8 mediainfo workers on a 2-CPU container.
     * That oversubscribes by 4x where headroom is tightest, and this app ships a Docker image,
     * so it is a supported deployment rather than a hypothetical.
     *
     * Both cgroup generations are read because both are in the field. v2 has the unified
     * `cpu.max`, holding quota and period in microseconds, or `max` and a period
     * when unlimited. v1 has separate `cpu.cfs_quota_us` and `cpu.cfs_period_us`, whose quota is -1
     * when unlimited. A fractional quota rounds up to 1, so a 0.5-CPU container gets one
     * worker rather than none.
     *
     * The CPUs this process may run on are a second narrowing, because `docker run
     * --cpuset-cpus=0,1`, `taskset` and a systemd `AllowedCPUs=` pin the process without
     * any quota. The kernel reports them as `Cpus_allowed_list` in `/proc/self/status`.
     */
    public function effectiveCpuCount(): ?int
    {
        $known = array_filter(
            [$this->cpuCount(), $this->allowedCpuCount(), $this->cgroupCpuQuota()],
            static fn(?int $count): bool => $count !== null,
        );

        return $known === [] ? null : min($known);
    }

    /**
     * How many CPUs this process may be scheduled on, from `Cpus_allowed_list` in
     * `/proc/self/status`, such as `0-3,8-11`, or null when it cannot be read.
     */
    private function allowedCpuCount(): ?int
    {
        $status = @file_get_contents($this->procRoot . '/self/status');
        if (!is_string($status) || preg_match('/^Cpus_allowed_list:\s*([0-9,\-]+)\s*$/m', $status, $m) !== 1) {
            return null;
        }

        $count = 0;
        foreach (explode(',', $m[1]) as $range) {
            if (preg_match('/^(\d+)(?:-(\d+))?$/', $range, $bounds) !== 1) {
                return null;
            }
            $last = isset($bounds[2]) ? (int) $bounds[2] : (int) $bounds[1];
            $count += max(0, $last - (int) $bounds[1] + 1);
        }

        return $count > 0 ? $count : null;
    }

    /**
     * The tightest cgroup CPU quota that applies to this process, as a whole number of CPUs,
     * or null when every one is unlimited or unreadable. {@see controlDirectories()} names the
     * directories, the container's root and a systemd unit's own among them.
     *
     * It is tolerant. An unparseable or absent file means there is no quota to apply rather
     * than a failure. A container runtime that reports its limits in a shape this does not
     * recognize leaves the pool sized off the visible CPUs, which is the behavior that existed
     * before this method.
     */
    private function cgroupCpuQuota(): ?int
    {
        $tightest = null;
        foreach ($this->controlDirectories('cpu') as [$directory, $unified]) {
            $cpus = $unified ? $this->unifiedCpuQuota($directory) : $this->v1CpuQuota($directory);
            if ($cpus !== null && ($tightest === null || $cpus < $tightest)) {
                $tightest = $cpus;
            }
        }

        return $tightest;
    }

    /** cgroup v2's `cpu.max`, "<quota> <period>", or "max <period>" when unlimited. */
    private function unifiedCpuQuota(string $directory): ?int
    {
        $raw = @file_get_contents($directory . '/cpu.max');
        if (!is_string($raw) || preg_match('/^\s*(\d+)\s+(\d+)/', $raw, $m) !== 1) {
            return null;
        }

        return $this->quotaToCpus((int) $m[1], (int) $m[2]);
    }

    /** cgroup v1's two files, whose quota is -1 when unlimited. */
    private function v1CpuQuota(string $directory): ?int
    {
        $quota = @file_get_contents($directory . '/cpu.cfs_quota_us');
        $period = @file_get_contents($directory . '/cpu.cfs_period_us');
        if (!is_string($quota) || !is_string($period)) {
            return null;
        }

        return $this->quotaToCpus((int) trim($quota), (int) trim($period));
    }

    /** Quota over period as whole CPUs, rounded up, never below 1. */
    private function quotaToCpus(int $quotaUs, int $periodUs): ?int
    {
        if ($quotaUs <= 0 || $periodUs <= 0) {
            return null;
        }

        return max(1, (int) ceil($quotaUs / $periodUs));
    }

    /**
     * One `/proc/meminfo` field in bytes.
     *
     * @param string $field The field name as it appears in the file.
     */
    private function meminfoBytes(string $field): ?int
    {
        $contents = @file_get_contents($this->procRoot . '/meminfo');
        if (!is_string($contents) || $contents === '') {
            return null;
        }

        $pattern = '/^' . preg_quote($field, '/') . ':\s+(\d+)\s*kB$/mi';
        if (preg_match($pattern, $contents, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1] * self::KB;
    }

    /**
     * One positive whole-number `sysctl` value, asked once per instance, or null off macOS or
     * when the name gives no number.
     */
    private function sysctlInt(string $name): ?int
    {
        if ($this->platform !== HostPlatform::MacOs) {
            return null;
        }
        if (array_key_exists($name, $this->sysctlAnswers)) {
            return $this->sysctlAnswers[$name];
        }

        $output = $this->reader->read(CommandLine::create('sysctl')->with('-n', $name));
        $raw = $output->isSuccess() ? trim($output->getValue()) : '';
        $value = ctype_digit($raw) && (int) $raw > 0 ? (int) $raw : null;

        return $this->sysctlAnswers[$name] = $value;
    }

    /**
     * Free plus inactive memory from `vm_stat`, in bytes, or null off macOS or when its output
     * lacks either line or the page size.
     *
     * The page size is read from the header rather than assumed, because Apple silicon pages
     * are 16 KiB and Intel pages 4 KiB. `Pages free` already leaves out speculative pages.
     */
    private function vmStatAvailableBytes(): ?int
    {
        if ($this->platform !== HostPlatform::MacOs) {
            return null;
        }

        $output = $this->reader->read(CommandLine::create('vm_stat'));
        if ($output->isFailure()) {
            return null;
        }

        return self::parseVmStatAvailable($output->getValue());
    }

    /**
     * The available bytes a `vm_stat` output describes, as {@see vmStatAvailableBytes()} reads
     * it. It is public and pure so a captured output can be tested on any host.
     */
    public static function parseVmStatAvailable(string $vmStat): ?int
    {
        if (preg_match('/page size of (\d+) bytes/', $vmStat, $size) !== 1
            || preg_match('/^Pages free:\s+(\d+)\./m', $vmStat, $free) !== 1
            || preg_match('/^Pages inactive:\s+(\d+)\./m', $vmStat, $inactive) !== 1) {
            return null;
        }

        return ((int) $free[1] + (int) $inactive[1]) * (int) $size[1];
    }
}
