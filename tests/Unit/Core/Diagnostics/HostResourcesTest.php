<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Config\SettingsRegistry;
use App\Core\Diagnostics\CommandOutputReader;
use App\Core\Diagnostics\HostResources;
use App\Core\Diagnostics\PhysicalMemory;
use App\Core\Diagnostics\PhysicalMemoryReader;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Utils\MonotonicClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Exercises the `/proc` parsing against a fixture tree.
 *
 * Same reasoning as {@see ProcessMemoryReaderTest}: production reads a real Linux
 * `/proc` that no test on Windows can touch, and a misparse here does not fail
 * loudly. It puts a plausible wrong number on the boot banner. The fixtures
 * reproduce the kernel's exact shapes: aligned columns, the ' kB' unit, and a
 * cpuinfo block per logical CPU.
 */
final class HostResourcesTest extends TestCase
{
    use CreatesTemporaryDirectories;
    public function testCgroupPathsIgnoreSurroundingWhitespace(): void
    {
        mkdir($this->procRoot . '/self');
        file_put_contents($this->procRoot . '/self/cgroup', "  0::/slice/service  \n");
        mkdir($this->cgroupRoot . '/slice/service', 0777, true);
        file_put_contents($this->cgroupRoot . '/slice/service/memory.max', "4096\n");

        self::assertSame(4096, (new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux))->effectiveMemoryBytes());
    }

    private string $procRoot = '';

    private string $cgroupRoot = '';

    protected function setUp(): void
    {
        $this->procRoot = $this->createTemporaryDirectory('host-fixture');
        $this->cgroupRoot = $this->procRoot . '-cgroup';
        mkdir($this->cgroupRoot, 0777, true);
    }

    private function writeMeminfo(string $contents): void
    {
        file_put_contents($this->procRoot . '/meminfo', $contents);
    }

    public function testReadsTotalAndAvailableMemoryInBytes(): void
    {
        $this->writeMeminfo(implode("\n", [
            'MemTotal:       131850000 kB',
            'MemFree:          1200000 kB',
            'MemAvailable:    38000000 kB',
            'Buffers:          3000000 kB',
        ]) . "\n");

        $resources = new HostResources($this->procRoot, '/nonexistent-cgroup', HostPlatform::Linux);

        self::assertSame(131850000 * 1024, $resources->totalMemoryBytes());
        self::assertSame(38000000 * 1024, $resources->availableMemoryBytes());
    }

    /**
     * MemFree must never be mistaken for MemAvailable. On a box that has been up a
     * while MemFree reads near zero and would report a healthy host as out of memory.
     */
    public function testAvailableIsNotSatisfiedByMemFree(): void
    {
        $this->writeMeminfo("MemTotal:       131850000 kB\nMemFree:          1200000 kB\n");

        self::assertNull((new HostResources($this->procRoot, '/nonexistent-cgroup', HostPlatform::Linux))->availableMemoryBytes());
    }

    public function testReturnsNullWhenMeminfoIsAbsent(): void
    {
        $resources = new HostResources($this->procRoot . '/does-not-exist', '/nonexistent-cgroup', HostPlatform::Linux);

        self::assertNull($resources->totalMemoryBytes());
        self::assertNull($resources->availableMemoryBytes());
    }

    public function testReturnsNullWhenMeminfoIsMalformed(): void
    {
        $this->writeMeminfo("MemTotal: not-a-number\n");

        self::assertNull((new HostResources($this->procRoot, '/nonexistent-cgroup', HostPlatform::Linux))->totalMemoryBytes());
    }

    public function testCountsOneCpuPerProcessorBlock(): void
    {
        file_put_contents($this->procRoot . '/cpuinfo', implode("\n", [
            'processor	: 0',
            'model name	: AMD Ryzen Threadripper 3960X 24-Core Processor',
            'cpu MHz		: 3800.000',
            '',
            'processor	: 1',
            'model name	: AMD Ryzen Threadripper 3960X 24-Core Processor',
            '',
            'processor	: 2',
            'model name	: AMD Ryzen Threadripper 3960X 24-Core Processor',
            '',
        ]) . "\n");

        self::assertSame(3, (new HostResources($this->procRoot, '/nonexistent-cgroup', HostPlatform::Linux))->cpuCount());
    }

    /** `/proc` is the authority wherever it exists; the fallback must not pre-empt it. */
    public function testProcWinsOverTheEnvironmentFallback(): void
    {
        file_put_contents($this->procRoot . '/cpuinfo', "processor\t: 0\n\nprocessor\t: 1\n");

        self::assertSame(2, (new HostResources($this->procRoot, '/nonexistent-cgroup', HostPlatform::Linux))->cpuCount());
    }

    /**
     * The Windows fallback, exercised on Windows. NUMBER_OF_PROCESSORS cannot be
     * faked from PHP here. Putenv() does not override a variable the real process
     * environment already carries. So the assertion is against the host's own value.
     */
    public function testFallsBackToTheEnvironmentWhenProcIsAbsent(): void
    {
        $env = getenv('NUMBER_OF_PROCESSORS');
        if (!is_string($env) || !ctype_digit(trim($env))) {
            self::markTestSkipped('NUMBER_OF_PROCESSORS is not set on this host.');
        }

        self::assertSame((int) trim($env), (new HostResources($this->procRoot, '/nonexistent-cgroup', HostPlatform::Windows))->cpuCount());
    }

    /** `NUMBER_OF_PROCESSORS` is a Windows name, so another host without `/proc` has no count. */
    public function testCpuCountIsNullWhenNeitherSourceAnswers(): void
    {
        self::assertNull((new HostResources($this->procRoot, '/nonexistent-cgroup', HostPlatform::Linux))->cpuCount());
    }
    //  The memory ceiling

    /** cgroup v2: an integer of bytes in `memory.max`, and it undercuts the host. */
    public function testReadsACgroupV2MemoryCeiling(): void
    {
        $this->writeMeminfo("MemTotal:       131850000 kB\n");
        file_put_contents($this->cgroupRoot . '/memory.max', "134217728\n");

        $resources = new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux);

        self::assertSame(134217728, $resources->cgroupMemoryLimitBytes());
        self::assertSame(134217728, $resources->effectiveMemoryBytes());
        self::assertSame(
            131850000 * 1024,
            $resources->totalMemoryBytes(),
            'MemTotal still reports the HOST: cgroups cap allocation, not visibility, and that is '
            . 'precisely why sizing off it was wrong',
        );
    }

    /**
     *  The systemd case, and the hole this walk was added for. A `MemoryMax=` on a unit
     * lives on the SERVICE's own cgroup; the root has no `memory.max` file at all, so the
     * app sized itself against the host's whole RAM while the kernel stood ready to
     * reclaim at a fraction of it. Measured on Debian 13. OS_TESTING_MATRIX M19.
     */
    public function testReadsACeilingSetOnThisProcessOwnCgroupRatherThanTheRoot(): void
    {
        $this->writeMeminfo("MemTotal:       4014000 kB\n");
        // No memory.max at the root, exactly as on a systemd host.
        mkdir($this->procRoot . '/self', 0777, true);
        file_put_contents($this->procRoot . '/self/cgroup', "0::/system.slice/tabularr.service\n");
        mkdir($this->cgroupRoot . '/system.slice/tabularr.service', 0777, true);
        file_put_contents(
            $this->cgroupRoot . '/system.slice/tabularr.service/memory.max',
            "402653184\n",
        );

        $resources = new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux);

        self::assertSame(402653184, $resources->cgroupMemoryLimitBytes());
        self::assertSame(402653184, $resources->effectiveMemoryBytes());
    }

    /**
     * A cap on a PARENT slice constrains this process every bit as much as one on its own
     * leaf, so the tightest wins. A leaf reading `max` under a capped slice must not
     * report "unconstrained".
     */
    public function testTheTightestCeilingInTheChainWins(): void
    {
        $this->writeMeminfo("MemTotal:       4014000 kB\n");
        mkdir($this->procRoot . '/self', 0777, true);
        file_put_contents($this->procRoot . '/self/cgroup', "0::/system.slice/tabularr.service\n");
        mkdir($this->cgroupRoot . '/system.slice/tabularr.service', 0777, true);
        file_put_contents($this->cgroupRoot . '/system.slice/tabularr.service/memory.max', "max\n");
        file_put_contents($this->cgroupRoot . '/system.slice/memory.max', "268435456\n");

        self::assertSame(
            268435456,
            (new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux))->cgroupMemoryLimitBytes(),
        );
    }

    /**
     * The container case is unchanged: a cgroup namespace puts the process at `/`, so the
     * root file IS its limit and the walk finds it there. This is the behavior that
     * already worked, pinned so the walk cannot regress it.
     */
    public function testAContainerAtTheCgroupRootStillReadsTheRootFile(): void
    {
        $this->writeMeminfo("MemTotal:       4014000 kB\n");
        mkdir($this->procRoot . '/self', 0777, true);
        file_put_contents($this->procRoot . '/self/cgroup', "0::/\n");
        file_put_contents($this->cgroupRoot . '/memory.max', "134217728\n");

        self::assertSame(
            134217728,
            (new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux))->cgroupMemoryLimitBytes(),
        );
    }

    /** No `/proc/self/cgroup` at all leaves the root file as the single candidate. */
    public function testAnUnreadableProcSelfCgroupFallsBackToTheRootFile(): void
    {
        $this->writeMeminfo("MemTotal:       4014000 kB\n");
        file_put_contents($this->cgroupRoot . '/memory.max', "134217728\n");

        self::assertSame(
            134217728,
            (new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux))->cgroupMemoryLimitBytes(),
        );
    }

    /** cgroup v1 keeps the same figure in a different file, and both are in the field. */
    public function testReadsACgroupV1MemoryCeiling(): void
    {
        $this->writeMeminfo("MemTotal:       131850000 kB\n");
        mkdir($this->cgroupRoot . '/memory', 0777, true);
        file_put_contents($this->cgroupRoot . '/memory/memory.limit_in_bytes', "268435456\n");

        self::assertSame(268435456, (new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux))->cgroupMemoryLimitBytes());
    }

    /** @return array<string, array{0: string}> */
    public static function unconstrainingCeilings(): array
    {
        return [
            // v2's word for it.
            'max'                => ['max'],
            // v1's: PAGE_SIZE-aligned LONG_MAX, which is not a number to hard-code but is
            // recognizable by being astronomically larger than any real machine.
            'v1 sentinel'        => ['9223372036854771712'],
            // An operator capping a container above the RAM it could ever get.
            'larger than MemTotal' => ['274877906944'],
            'zero'               => ['0'],
        ];
    }

    /**
     *  None of these constrain anything, and reporting them as a "limit" would put an
     * 8 EiB ceiling on the memory panel of every unconstrained Linux box.
     */
    #[DataProvider('unconstrainingCeilings')]
    public function testAnUnconstrainingCeilingReadsAsNoCeiling(string $written): void
    {
        // 128 GiB host.
        $this->writeMeminfo("MemTotal:       134217728 kB\n");
        file_put_contents($this->cgroupRoot . '/memory.max', $written . "\n");

        $resources = new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux);

        self::assertNull($resources->cgroupMemoryLimitBytes());
        self::assertSame(134217728 * 1024, $resources->effectiveMemoryBytes());
    }

    /** No cgroup at all: the effective ceiling is the machine's own RAM. */
    public function testTheEffectiveCeilingFallsBackToHostMemory(): void
    {
        $this->writeMeminfo("MemTotal:       2097152 kB\n");

        $resources = new HostResources($this->procRoot, $this->procRoot . '/absent', HostPlatform::Linux);

        self::assertNull($resources->cgroupMemoryLimitBytes());
        self::assertSame(2097152 * 1024, $resources->effectiveMemoryBytes());
    }

    /** Windows, or an unreadable /proc: no figure rather than a fabricated one. */
    public function testTheEffectiveCeilingIsNullWhenNothingCanBeRead(): void
    {
        $resources = new HostResources($this->procRoot . '/absent', $this->cgroupRoot . '/absent', HostPlatform::Linux);

        self::assertNull($resources->effectiveMemoryBytes());
    }

    //  Which ceiling wins, and where it is looked for

    /**
     * The TIGHTEST numeric ceiling in the chain wins, not the last one seen.
     *
     * The existing sibling case has one numeric candidate and one `max`, so it cannot
     * tell "tightest" from "any". Here both ends carry a real figure and the inner one
     * is smaller, which is the shape systemd produces, a service slice capped under a
     * looser parent slice. Taking the parent's would let the engine size a task worker
     * for 256 MiB inside a 128 MiB cage, and the kill arrives as an OOM the container
     * runtime reports as no kill at all.
     */
    public function testTheSmallestCeilingWinsWhenSeveralAreNumeric(): void
    {
        $this->writeMeminfo("MemTotal:       134217728 kB\n");
        mkdir($this->procRoot . '/self', 0777, true);
        file_put_contents($this->procRoot . '/self/cgroup', "0::/system.slice/tabularr.service\n");
        mkdir($this->cgroupRoot . '/system.slice/tabularr.service', 0777, true);
        file_put_contents($this->cgroupRoot . '/system.slice/tabularr.service/memory.max', "134217728\n");
        file_put_contents($this->cgroupRoot . '/system.slice/memory.max', "268435456\n");

        self::assertSame(
            134217728,
            (new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux))->cgroupMemoryLimitBytes(),
        );
    }

    /**
     * An unconstraining ancestor does not erase a real ceiling already found below it.
     *
     * This is the same chain the other way up: the service is capped and the slice above
     * it says `max`. The walk visits the tightest file first, so the `max` arrives after
     * the answer. And must be skipped, not merged with it.
     */
    public function testAnUnlimitedAncestorDoesNotUndoATighterCeilingBelowIt(): void
    {
        $this->writeMeminfo("MemTotal:       134217728 kB\n");
        mkdir($this->procRoot . '/self', 0777, true);
        file_put_contents($this->procRoot . '/self/cgroup', "0::/system.slice/tabularr.service\n");
        mkdir($this->cgroupRoot . '/system.slice/tabularr.service', 0777, true);
        file_put_contents($this->cgroupRoot . '/system.slice/tabularr.service/memory.max', "134217728\n");
        file_put_contents($this->cgroupRoot . '/system.slice/memory.max', "max\n");

        self::assertSame(
            134217728,
            (new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux))->cgroupMemoryLimitBytes(),
        );
    }

    /**
     * A ceiling equal to the host's own RAM constrains nothing, and the boundary is on
     * the refusing side.
     *
     * `docker run -m` against a machine's full memory is the ordinary way to get this,
     * and reporting it as a limit puts a red "at its ceiling" reading on a box that is
     * simply using its RAM.
     */
    public function testACeilingExactlyEqualToHostMemoryConstrainsNothing(): void
    {
        $this->writeMeminfo("MemTotal:       134217728 kB\n");
        file_put_contents($this->cgroupRoot . '/memory.max', (string) (134217728 * 1024) . "\n");

        self::assertNull((new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux))->cgroupMemoryLimitBytes());
    }

    /** One byte under it does constrain, so the comparison is a boundary and not a mood. */
    public function testACeilingOneByteUnderHostMemoryDoesConstrain(): void
    {
        $this->writeMeminfo("MemTotal:       134217728 kB\n");
        file_put_contents($this->cgroupRoot . '/memory.max', (string) (134217728 * 1024 - 1) . "\n");

        self::assertSame(
            134217728 * 1024 - 1,
            (new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux))->cgroupMemoryLimitBytes(),
        );
    }

    /**
     * A cgroup v1 ceiling is looked for UNDER the controller directory.
     *
     * The root files are always consulted as a fallback, which hides this: every
     * existing v1 case puts the limit at `<root>/memory/memory.limit_in_bytes`, where
     * the fallback finds it whether or not the controller was prefixed. A Docker v1 host
     * puts it at `<root>/memory/docker/<id>/…`, and only the prefixed walk reaches that.
     */
    public function testACgroupV1CeilingIsReadFromUnderTheControllerDirectory(): void
    {
        $this->writeMeminfo("MemTotal:       134217728 kB\n");
        mkdir($this->procRoot . '/self', 0777, true);
        file_put_contents($this->procRoot . '/self/cgroup', "4:memory:/docker/abc123\n");
        mkdir($this->cgroupRoot . '/memory/docker/abc123', 0777, true);
        file_put_contents($this->cgroupRoot . '/memory/docker/abc123/memory.limit_in_bytes', "268435456\n");

        self::assertSame(
            268435456,
            (new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux))->cgroupMemoryLimitBytes(),
        );
    }

    /**
     * A hybrid `/proc/self/cgroup`. A v2 line, a v1 memory line, and a line this class
     * has no use for is read to the end, and every hierarchy it names is consulted.
     *
     * All three of the hazards here are real on a hybrid host: the junk line comes
     * first (a `cpu,cpuacct` entry, or anything with the wrong field count), the v2
     * line names a path with no ceiling under it, and the answer is only reachable
     * through the v1 line that comes last. A scan that stopped at the first line it
     * could not use, or kept only the first hierarchy it understood, reports this
     * container as unconstrained.
     */
    public function testAHybridCgroupFileIsReadPastEveryLineThatDoesNotAnswer(): void
    {
        $this->writeMeminfo("MemTotal:       134217728 kB\n");
        mkdir($this->procRoot . '/self', 0777, true);
        file_put_contents($this->procRoot . '/self/cgroup', implode("\n", [
            'malformed-line-with-no-fields',
            '0::/system.slice/tabularr.service',
            '4:memory:/docker/abc123',
        ]) . "\n");
        mkdir($this->cgroupRoot . '/memory/docker/abc123', 0777, true);
        file_put_contents($this->cgroupRoot . '/memory/docker/abc123/memory.limit_in_bytes', "268435456\n");

        self::assertSame(
            268435456,
            (new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux))->cgroupMemoryLimitBytes(),
        );
    }

    /**
     * With a ceiling but no readable host total, the ceiling IS the effective figure.
     *
     * That combination is the container case in the raw: `/proc/meminfo` inside a
     * restricted runtime can be masked or absent while `memory.max` is set. Falling back
     * to "nothing is known" there is the failure this whole method exists to prevent.
     * the engine then sizes itself for a machine, inside a cage.
     */
    public function testACeilingWithNoReadableHostTotalIsTheEffectiveMemory(): void
    {
        file_put_contents($this->cgroupRoot . '/memory.max', "134217728\n");

        $resources = new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux);

        self::assertNull($resources->totalMemoryBytes(), 'the fixture must have no meminfo');
        self::assertSame(134217728, $resources->effectiveMemoryBytes());
    }

    /**
     * With no host total to compare against, "unlimited" is recognized by size alone,
     * and the bar is half of PHP_INT_MAX.
     *
     * v1 spells unlimited as a PAGE_SIZE-aligned LONG_MAX, and the kernel has used more
     * than one such number. Half of PHP_INT_MAX is under every one of them and above
     * any machine that will ever exist, which is what makes the test true without this
     * file having to track the sentinels. A bar at PHP_INT_MAX itself lets the aligned
     * value through and puts an 8 EiB ceiling on the panel; a bar at a quarter starts
     * refusing figures a real machine could carry.
     */
    public function testWithNoHostTotalTheUnlimitedSentinelIsRecognizedBySizeAlone(): void
    {
        $atTheBar = PHP_INT_MAX >> 1;
        file_put_contents($this->cgroupRoot . '/memory.max', (string) $atTheBar . "\n");

        $resources = new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux);
        self::assertNull($resources->totalMemoryBytes(), 'the fixture must have no meminfo');
        self::assertNull($resources->cgroupMemoryLimitBytes(), 'the bar itself is not a ceiling');

        file_put_contents($this->cgroupRoot . '/memory.max', (string) ($atTheBar - 1) . "\n");

        self::assertSame(
            $atTheBar - 1,
            (new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux))->cgroupMemoryLimitBytes(),
        );
    }

    public function testWithNoCgroupCeilingTheEffectiveAvailableIsTheHostFigure(): void
    {
        $this->writeMeminfo("MemTotal:        2000000 kB\nMemAvailable:    1200000 kB\n");

        self::assertSame(
            1200000 * 1024,
            (new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux))->effectiveAvailableMemoryBytes(),
        );
    }

    /**
     * A systemd `MemoryMax=` on a big host. The host has 12 GB free, but the unit may take
     * only its limit minus what it holds, plus the file cache the kernel reclaims first.
     */
    public function testACgroupV2CeilingNarrowsTheAvailableFigureToItsHeadroom(): void
    {
        $this->writeMeminfo("MemTotal:       16000000 kB\nMemAvailable:   12000000 kB\n");
        mkdir($this->procRoot . '/self', 0777, true);
        file_put_contents($this->procRoot . '/self/cgroup', "0::/system.slice/tabularr.service\n");
        $unit = $this->cgroupRoot . '/system.slice/tabularr.service';
        mkdir($unit, 0777, true);
        file_put_contents($unit . '/memory.max', "1000000000\n");
        file_put_contents($unit . '/memory.current', "600000000\n");
        file_put_contents($unit . '/memory.stat', "anon 450000000\nfile 150000000\ninactive_file 100000000\nactive_file 50000000\n");

        self::assertSame(
            1000000000 - 600000000 + 100000000,
            (new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux))->effectiveAvailableMemoryBytes(),
        );
    }

    public function testACgroupV1CeilingNarrowsTheAvailableFigureWithItsOwnFileNames(): void
    {
        $this->writeMeminfo("MemTotal:       16000000 kB\nMemAvailable:   12000000 kB\n");
        mkdir($this->procRoot . '/self', 0777, true);
        file_put_contents($this->procRoot . '/self/cgroup', "4:memory:/docker/abc123\n");
        $group = $this->cgroupRoot . '/memory/docker/abc123';
        mkdir($group, 0777, true);
        file_put_contents($group . '/memory.limit_in_bytes', "1000000000\n");
        file_put_contents($group . '/memory.usage_in_bytes', "700000000\n");
        file_put_contents($group . '/memory.stat', "cache 200000000\ninactive_file 1\ntotal_inactive_file 50000000\n");

        self::assertSame(
            1000000000 - 700000000 + 50000000,
            (new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux))->effectiveAvailableMemoryBytes(),
        );
    }

    /** The host figure wins when it is the smaller, because the cgroup cannot create RAM. */
    public function testTheHostFigureWinsWhenItIsTighterThanTheCgroupHeadroom(): void
    {
        $this->writeMeminfo("MemTotal:        4000000 kB\nMemAvailable:     200000 kB\n");
        file_put_contents($this->cgroupRoot . '/memory.max', "3000000000\n");
        file_put_contents($this->cgroupRoot . '/memory.current', "100000000\n");

        self::assertSame(
            200000 * 1024,
            (new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux))->effectiveAvailableMemoryBytes(),
        );
    }

    /** A group over its limit has no headroom, and that reads as zero rather than negative. */
    public function testAGroupAtItsCeilingHasNoHeadroom(): void
    {
        $this->writeMeminfo("MemTotal:       16000000 kB\nMemAvailable:   12000000 kB\n");
        file_put_contents($this->cgroupRoot . '/memory.max', "500000000\n");
        file_put_contents($this->cgroupRoot . '/memory.current', "520000000\n");

        self::assertSame(0, (new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux))->effectiveAvailableMemoryBytes());
    }

    /** A ceiling whose usage cannot be read narrows nothing, rather than reading as full. */
    public function testACeilingWithoutAUsageFileLeavesTheHostFigure(): void
    {
        $this->writeMeminfo("MemTotal:       16000000 kB\nMemAvailable:   12000000 kB\n");
        file_put_contents($this->cgroupRoot . '/memory.max', "500000000\n");

        self::assertSame(
            12000000 * 1024,
            (new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux))->effectiveAvailableMemoryBytes(),
        );
    }

    public function testTheEffectiveAvailableIsNullWhenNothingCanBeRead(): void
    {
        self::assertNull((new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux))->effectiveAvailableMemoryBytes());
    }

    /**
     * A `/proc/cpuinfo` that exists but names no processor is not a machine with zero
     * CPUs. It is a reading that failed, and the fallback has to run.
     */
    public function testACpuinfoWithNoProcessorBlocksIsNotACountOfZero(): void
    {
        file_put_contents($this->procRoot . '/cpuinfo', "vendor_id\t: GenuineIntel\nflags\t\t: fpu vme\n");

        self::assertNotSame(0, (new HostResources($this->procRoot, '/nonexistent-cgroup', HostPlatform::Linux))->cpuCount());
    }
    /**
     * `vm_stat` as the Mac printed it on 2026-11-10, an M2 with 16 KiB pages. Free plus
     * inactive is 27,178 + 436,531 pages.
     */
    private const string VM_STAT = <<<'TXT'
        Mach Virtual Memory Statistics: (page size of 16384 bytes)
        Pages free:                                    27178.
        Pages active:                                 445853.
        Pages inactive:                               436531.
        Pages speculative:                              8688.
        Pages throttled:                                   0.
        Pages wired down:                              82768.
        TXT;

    /**
     * The macOS answers, each from the command the Mac runs, with no `/proc`. Without them the
     * startup banner read Processor, Total Memory and Available Memory as unavailable.
     */
    public function testOnMacOsTheHostFiguresComeFromSysctlAndVmStat(): void
    {
        $reader = new MacCommandReader([
            'sysctl -n hw.memsize' => "17179869184\n",
            'sysctl -n hw.logicalcpu' => "8\n",
            'vm_stat' => self::VM_STAT . "\n",
        ]);
        $resources = new HostResources($this->procRoot . '/absent', $this->cgroupRoot, HostPlatform::MacOs, $reader);

        self::assertSame(17179869184, $resources->totalMemoryBytes());
        self::assertSame((27178 + 436531) * 16384, $resources->availableMemoryBytes());
        self::assertSame(8, $resources->cpuCount());
        self::assertSame(8, $resources->effectiveCpuCount());
        self::assertSame(17179869184, $resources->effectiveMemoryBytes());
    }

    /** Total memory and the CPU count cannot change, so the sizing readers ask once. */
    public function testOnMacOsEachSysctlNameIsAskedOnce(): void
    {
        $reader = new MacCommandReader(['sysctl -n hw.memsize' => "17179869184\n", 'sysctl -n hw.logicalcpu' => "8\n"]);
        $resources = new HostResources($this->procRoot . '/absent', $this->cgroupRoot, HostPlatform::MacOs, $reader);

        for ($i = 0; $i < 3; $i++) {
            $resources->effectiveMemoryBytes();
            $resources->effectiveCpuCount();
        }

        self::assertSame(['sysctl -n hw.memsize' => 1, 'sysctl -n hw.logicalcpu' => 1], $reader->calls);
    }

    /** A command that fails or prints no number is unavailable, never a zero. */
    public function testOnMacOsAnUnansweredCommandIsUnavailable(): void
    {
        $resources = new HostResources($this->procRoot . '/absent', $this->cgroupRoot, HostPlatform::MacOs, new MacCommandReader([
            'sysctl -n hw.memsize' => "unknown oid\n",
        ]));

        self::assertNull($resources->totalMemoryBytes());
        self::assertNull($resources->availableMemoryBytes());
        self::assertNull(HostResources::parseVmStatAvailable("Pages free: 12.\n"));
    }

    /** Linux and Windows never run the macOS commands, whatever their `/proc` holds. */
    public function testOffMacOsNoCommandRuns(): void
    {
        $reader = new MacCommandReader([]);
        $resources = new HostResources($this->procRoot . '/absent', $this->cgroupRoot, HostPlatform::Linux, $reader);

        self::assertNull($resources->totalMemoryBytes());
        self::assertNull($resources->availableMemoryBytes());
        self::assertSame([], $reader->calls);
    }

    //  Windows

    /** Windows has no `/proc`, so both figures come from kernel32 through the reader. */
    public function testOnWindowsTheMemoryFiguresComeFromKernel32(): void
    {
        $reader = new StatedPhysicalMemory(new PhysicalMemory(4294967296, 1610612736));
        $resources = new HostResources($this->procRoot . '/absent', $this->cgroupRoot . '/absent', HostPlatform::Windows, new MacCommandReader([]), $reader);

        self::assertSame(4294967296, $resources->totalMemoryBytes());
        self::assertSame(4294967296, $resources->effectiveMemoryBytes());
        self::assertSame(1610612736, $resources->availableMemoryBytes());
        self::assertSame(1610612736, $resources->effectiveAvailableMemoryBytes());
    }

    /** The available figure changes while the process lives, so every read asks again. */
    public function testOnWindowsTheAvailableFigureIsReadAgainEachTime(): void
    {
        $reader = new StatedPhysicalMemory(new PhysicalMemory(4294967296, 1610612736));
        $resources = new HostResources($this->procRoot . '/absent', $this->cgroupRoot . '/absent', HostPlatform::Windows, new MacCommandReader([]), $reader);

        $resources->availableMemoryBytes();
        $reader->memory = new PhysicalMemory(4294967296, 536870912);

        self::assertSame(536870912, $resources->availableMemoryBytes());
    }

    /**
     * Kernel32 unreachable, because FFI is missing or refused as PHP's built-in server refuses
     * it outside the command line, leaves CIM to answer, which reports both figures in KB.
     */
    public function testOnWindowsWithoutFfiTheMemoryFiguresComeFromCim(): void
    {
        $command = implode(' ', HostResources::windowsMemoryCommand()->argv());
        $reader = new MacCommandReader([$command => "4194304 1572864
"]);
        $resources = new HostResources($this->procRoot . '/absent', $this->cgroupRoot . '/absent', HostPlatform::Windows, $reader, new StatedPhysicalMemory(null));

        self::assertSame(4294967296, $resources->totalMemoryBytes());
        self::assertSame(1610612736, $resources->availableMemoryBytes());
        self::assertSame(1610612736, $resources->effectiveAvailableMemoryBytes());
        self::assertSame(1, $reader->calls[$command], 'the figures of one moment come from one CIM query');
    }

    /** CIM is asked only when kernel32 cannot answer, because it costs a PowerShell start. */
    public function testOnWindowsWithFfiCimIsNeverAsked(): void
    {
        $reader = new MacCommandReader([]);
        $resources = new HostResources($this->procRoot . '/absent', $this->cgroupRoot . '/absent', HostPlatform::Windows, $reader, new StatedPhysicalMemory(new PhysicalMemory(4294967296, 1610612736)));

        self::assertSame(1610612736, $resources->availableMemoryBytes());
        self::assertSame([], $reader->calls);
    }

    /**
     * The CIM query carries its own time limit, because the reader waits for PowerShell to
     * exit and a Windows management service that never answers would otherwise hold the
     * Scanning page and the scan plan with it.
     */
    public function testTheCimQueryGivesUpAfterItsTimeLimit(): void
    {
        $command = implode(' ', HostResources::windowsMemoryCommand()->argv());

        self::assertStringContainsString('-OperationTimeoutSec ' . SettingsRegistry::WINDOWS_MEMORY_CIM_TIMEOUT_SECONDS . ';', $command);
    }

    /**
     * The CIM query runs under a time limit that counts PowerShell's own start, because on a
     * loaded machine that start alone took 5 to 16 seconds, the page that waited on it passed
     * PHP's 30 seconds, and its answer was a blank error page.
     */
    public function testTheCimQueryIsStoppedAtItsTimeLimitPowerShellsStartIncluded(): void
    {
        $command = implode(' ', HostResources::windowsMemoryCommand()->argv());
        $reader = new MacCommandReader([$command => "4194304 1572864\n"]);
        $resources = new HostResources($this->procRoot . '/absent', $this->cgroupRoot . '/absent', HostPlatform::Windows, $reader, new StatedPhysicalMemory(null));

        $resources->totalMemoryBytes();

        self::assertSame((float) SettingsRegistry::WINDOWS_MEMORY_CIM_LIMIT_SECONDS, $reader->limits[$command] ?? null);
        self::assertGreaterThan(SettingsRegistry::WINDOWS_MEMORY_CIM_TIMEOUT_SECONDS, SettingsRegistry::WINDOWS_MEMORY_CIM_LIMIT_SECONDS, 'the whole command has room for the query it waits on');
    }

    /**
     * A later CIM query that fails or runs out of time keeps the figures the last one gave, so
     * a busy moment never turns a machine whose memory was known into one whose memory is not.
     * A failure still stands for its few seconds, so a machine that cannot answer is not asked
     * again on every read.
     */
    public function testACimQueryThatFailsKeepsTheLastAnswer(): void
    {
        $command = implode(' ', HostResources::windowsMemoryCommand()->argv());
        $reader = new MacCommandReader([$command => "4194304 1572864\n"]);
        $clock = new HandMovedClock();
        $resources = new HostResources($this->procRoot . '/absent', $this->cgroupRoot . '/absent', HostPlatform::Windows, $reader, new StatedPhysicalMemory(null), $clock);

        self::assertSame(1610612736, $resources->availableMemoryBytes());
        $reader->answers = [];
        $clock->seconds += SettingsRegistry::WINDOWS_MEMORY_CIM_SECONDS + 1;

        self::assertSame(4294967296, $resources->totalMemoryBytes());
        self::assertSame(1610612736, $resources->availableMemoryBytes());
        self::assertSame(2, $reader->calls[$command]);

        $reader->answers = [$command => "4194304 524288\n"];
        $clock->seconds += 1;
        self::assertSame(1610612736, $resources->availableMemoryBytes(), 'the failure stands for its few seconds');
        $clock->seconds += SettingsRegistry::WINDOWS_MEMORY_CIM_SECONDS;
        self::assertSame(536870912, $resources->availableMemoryBytes());
        self::assertSame(3, $reader->calls[$command]);
    }

    /** On Windows the command really answers, in the shape {@see HostResources::parseCimMemory()} reads. */
    public function testOnThisWindowsHostTheCimQueryAnswers(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('The CIM query runs only on Windows.');
        }
        $output = (new CommandOutputReader())->read(HostResources::windowsMemoryCommand(), [], SettingsRegistry::WINDOWS_MEMORY_CIM_LIMIT_SECONDS);

        self::assertTrue($output->isSuccess(), $output->getMessage());
        self::assertNotNull(HostResources::parseCimMemory($output->getValue()), $output->getValue());
    }

    /** Neither kernel32 nor CIM answering leaves both figures unknown rather than zero. */
    public function testOnWindowsWithoutFfiOrCimTheMemoryIsUnknown(): void
    {
        foreach (['', "nothing
", "0 0
", '4194304 5000000'] as $answer) {
            $command = implode(' ', HostResources::windowsMemoryCommand()->argv());
            $reader = new MacCommandReader($answer === '' ? [] : [$command => $answer]);
            $resources = new HostResources($this->procRoot . '/absent', $this->cgroupRoot . '/absent', HostPlatform::Windows, $reader, new StatedPhysicalMemory(null));

            self::assertNull($resources->totalMemoryBytes(), $answer);
            self::assertNull($resources->effectiveAvailableMemoryBytes(), $answer);
        }
    }

    /** Linux and macOS never ask kernel32, whatever their `/proc` holds. */
    public function testOffWindowsKernel32IsNeverAsked(): void
    {
        $reader = new StatedPhysicalMemory(new PhysicalMemory(4294967296, 1610612736));
        $resources = new HostResources($this->procRoot . '/absent', $this->cgroupRoot . '/absent', HostPlatform::Linux, new MacCommandReader([]), $reader);

        self::assertNull($resources->totalMemoryBytes());
        self::assertNull($resources->availableMemoryBytes());
        self::assertSame(0, $reader->reads);
    }

    //  The CPU count

    /** A systemd `CPUQuota=` writes `cpu.max` in the unit's own cgroup, not at the root. */
    public function testACpuQuotaOnThisProcessOwnCgroupNarrowsTheCount(): void
    {
        file_put_contents($this->procRoot . '/cpuinfo', str_repeat("processor\t: 0\n\n", 16));
        mkdir($this->procRoot . '/self');
        file_put_contents($this->procRoot . '/self/cgroup', "0::/system.slice/tabularr.service\n");
        mkdir($this->cgroupRoot . '/system.slice/tabularr.service', 0777, true);
        file_put_contents($this->cgroupRoot . '/system.slice/tabularr.service/cpu.max', "150000 100000\n");
        file_put_contents($this->cgroupRoot . '/cpu.max', "max 100000\n");

        self::assertSame(2, (new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux))->effectiveCpuCount());
    }

    /** cgroup v1 names the CPU hierarchy `cpu,cpuacct` and nests the unit under `cpu/`. */
    public function testACgroupV1CpuQuotaIsReadUnderTheControllerDirectory(): void
    {
        file_put_contents($this->procRoot . '/cpuinfo', str_repeat("processor\t: 0\n\n", 16));
        mkdir($this->procRoot . '/self');
        file_put_contents($this->procRoot . '/self/cgroup', "5:memory:/x\n4:cpu,cpuacct:/system.slice/tabularr.service\n");
        mkdir($this->cgroupRoot . '/cpu/system.slice/tabularr.service', 0777, true);
        file_put_contents($this->cgroupRoot . '/cpu/system.slice/tabularr.service/cpu.cfs_quota_us', "300000\n");
        file_put_contents($this->cgroupRoot . '/cpu/system.slice/tabularr.service/cpu.cfs_period_us', "100000\n");
        file_put_contents($this->cgroupRoot . '/cpu/cpu.cfs_quota_us', "-1\n");
        file_put_contents($this->cgroupRoot . '/cpu/cpu.cfs_period_us', "100000\n");

        self::assertSame(3, (new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux))->effectiveCpuCount());
    }

    /** A quota on a parent slice binds as much as one on the leaf, so the tightest wins. */
    public function testTheTightestCpuQuotaInTheChainWins(): void
    {
        file_put_contents($this->procRoot . '/cpuinfo', str_repeat("processor\t: 0\n\n", 16));
        mkdir($this->procRoot . '/self');
        file_put_contents($this->procRoot . '/self/cgroup', "0::/slice/service\n");
        mkdir($this->cgroupRoot . '/slice/service', 0777, true);
        file_put_contents($this->cgroupRoot . '/slice/service/cpu.max', "400000 100000\n");
        file_put_contents($this->cgroupRoot . '/slice/cpu.max', "100000 100000\n");

        self::assertSame(1, (new HostResources($this->procRoot, $this->cgroupRoot, HostPlatform::Linux))->effectiveCpuCount());
    }

    /**
     * `--cpuset-cpus`, `taskset` and `AllowedCPUs=` pin the process without a quota.
     *
     * @return iterable<string, array{string, int}>
     */
    public static function allowedLists(): iterable
    {
        yield 'two of sixteen' => ['0-1', 2];
        yield 'ranges and singles' => ['0-3,8,10-11', 7];
        yield 'one' => ['5', 1];
    }

    #[DataProvider('allowedLists')]
    public function testTheCpusThisProcessMayRunOnNarrowTheCount(string $list, int $expected): void
    {
        file_put_contents($this->procRoot . '/cpuinfo', str_repeat("processor\t: 0\n\n", 16));
        mkdir($this->procRoot . '/self');
        file_put_contents($this->procRoot . '/self/status', "Name:\tphp\nCpus_allowed:\tffff\nCpus_allowed_list:\t{$list}\nMems_allowed_list:\t0\n");

        self::assertSame($expected, (new HostResources($this->procRoot, $this->cgroupRoot . '/absent', HostPlatform::Linux))->effectiveCpuCount());
    }

    /** A list this does not understand narrows nothing, rather than counting part of it. */
    public function testAnUnreadableAllowedListLeavesTheVisibleCount(): void
    {
        file_put_contents($this->procRoot . '/cpuinfo', str_repeat("processor\t: 0\n\n", 4));
        mkdir($this->procRoot . '/self');
        file_put_contents($this->procRoot . '/self/status', "Cpus_allowed_list:\t0-1,x\n");

        self::assertSame(4, (new HostResources($this->procRoot, $this->cgroupRoot . '/absent', HostPlatform::Linux))->effectiveCpuCount());
    }
}

/** A clock a test moves by hand. */
final class HandMovedClock implements MonotonicClock
{
    public function __construct(public float $seconds = 1000.0) {}

    public function now(): float
    {
        return $this->seconds;
    }
}

/** Answers kernel32's figures from a stated value and counts the reads. */
final class StatedPhysicalMemory implements PhysicalMemoryReader
{
    public int $reads = 0;

    public function __construct(public ?PhysicalMemory $memory) {}

    public function read(): ?PhysicalMemory
    {
        $this->reads++;

        return $this->memory;
    }
}

/** Answers each command line from a map and counts the asks, without spawning anything. */
final class MacCommandReader extends CommandOutputReader
{
    /** @var array<string, int> */
    public array $calls = [];

    /** @var array<string, float|null> The time limit each command was last asked with. */
    public array $limits = [];

    /** @param array<string, string> $answers */
    public function __construct(public array $answers) {}

    public function read(CommandLine $command, array $emptyExitCodes = [], ?float $limitSeconds = null): Result
    {
        $key = implode(' ', $command->argv());
        $this->calls[$key] = ($this->calls[$key] ?? 0) + 1;
        $this->limits[$key] = $limitSeconds;

        return array_key_exists($key, $this->answers)
            ? Result::successWithString($this->answers[$key])
            : Result::commandFailure('not answered');
    }
}
