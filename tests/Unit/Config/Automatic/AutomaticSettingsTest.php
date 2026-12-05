<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Automatic;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Automatic\HostTimezone;
use App\Config\SettingsRegistry;
use App\Core\Diagnostics\HostResources;
use App\Core\Files\LongNameMode;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\DeclaredCatalogs;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The formulas behind "Automatic".
 *
 * These pin exact numbers on purpose. Every one of them is a promise the settings page
 * makes out loud ("Currently 8. 16 CPU cores ÷ 2"), so a silent change to a coefficient
 * is a change to something a user read and reasoned about, not an implementation detail.
 *
 * The CPU count is stated through a `/proc` fixture rather than taken from the machine
 * running the suite. Otherwise these assertions would pass or fail depending on the
 * developer's laptop, which is the one thing a formula test must not do.
 */
final class AutomaticSettingsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempRoot;

    protected function setUp(): void
    {
        $this->tempRoot = $this->createTemporaryDirectory('auto-settings');
    }

    // mediainfo_workers

    /**
 * The anchor case: an 8-core box lands on 4, which is the fixed default this setting
 * shipped with for years. Automatic is meant to help the machines that default was
 * wrong for, not to churn every install that was already fine.
 */
    public function testEightCoresResolvesToTheHistoricalDefaultOfFour(): void
    {
        self::assertSame(4, $this->settingsForCpus(8)->mediaInfoWorkers()->asInt());
    }

    /**
 * A small NAS is protected from the old default. 4 mediainfo processes on a 2-core box
 * oversubscribes a machine that also has to serve the UI, and nobody running one ever
 * opened this setting to find out.
 */
    public function testASmallMachineIsHeldAtTheFloor(): void
    {
        self::assertSame(
            SettingsRegistry::MEDIAINFO_WORKERS_AUTO_MIN,
            $this->settingsForCpus(2)->mediaInfoWorkers()->asInt(),
        );
    }

    /**
 * The cap is the load-bearing half of this formula. The pool is bound by the storage
 * array, not the CPU. Measured, 3x the workers bought 1.49x the throughput while
 * per-file cost doubled. So a big server must NOT get a proportional pool.
 */
    public function testALargeServerIsCappedWellBelowItsCoreCount(): void
    {
        self::assertSame(
            SettingsRegistry::MEDIAINFO_WORKERS_AUTO_MAX,
            $this->settingsForCpus(48)->mediaInfoWorkers()->asInt(),
        );
    }

    /** An unknown CPU count is treated as a small machine, never as the old default. */
    public function testAnUnknownCpuCountFallsToTheFloor(): void
    {
        $settings = new AutomaticSettings(new HostResources($this->tempRoot . '/absent', $this->tempRoot . '/absent', HostPlatform::Linux));

        // The env fallback inside HostResources may still answer on a developer box, so
        // this asserts the RANGE the formula guarantees rather than a single number.
        $workers = $settings->mediaInfoWorkers()->asInt();
        self::assertGreaterThanOrEqual(SettingsRegistry::MEDIAINFO_WORKERS_AUTO_MIN, $workers);
        self::assertLessThanOrEqual(SettingsRegistry::MEDIAINFO_WORKERS_AUTO_MAX, $workers);
    }

    /**
 * A container pinned to 2 CPUs on a 48-core host must be sized as a 2-CPU machine.
 * `/proc/cpuinfo` reports all 48 there. Cgroups cap scheduling, not visibility. So
 * sizing off the raw count would oversubscribe by 4x exactly where headroom is
 * tightest. This app ships a Docker image, so it is a supported deployment.
 */
    public function testACpuQuotaBeatsTheVisibleCoreCount(): void
    {
        $this->writeCpuInfo(48);
        file_put_contents($this->tempRoot . '/cpu.max', "200000 100000\n");

        $settings = new AutomaticSettings(new HostResources($this->tempRoot, $this->tempRoot, HostPlatform::Linux));

        // 2 quota CPUs ÷ 2 = 1, raised to the floor. Not 48 ÷ 2 capped at 8.
        self::assertSame(
            SettingsRegistry::MEDIAINFO_WORKERS_AUTO_MIN,
            $settings->mediaInfoWorkers()->asInt(),
        );
    }

    /** An unlimited cgroup ("max <period>") must not be read as a quota of zero. */
    public function testAnUnlimitedCpuQuotaIsIgnored(): void
    {
        $this->writeCpuInfo(8);
        file_put_contents($this->tempRoot . '/cpu.max', "max 100000\n");

        $settings = new AutomaticSettings(new HostResources($this->tempRoot, $this->tempRoot, HostPlatform::Linux));

        self::assertSame(4, $settings->mediaInfoWorkers()->asInt());
    }

    /**
 * The second cap, and the reason it is not redundant with the CPU one
 * (docs/PACKAGING.md "Give it at least 256 MB"). A NAS app UI hands out a MEMORY cap far more readily
 * than a CPU one and leaves the core count alone, so an 8-core host still reads 8
 * cores here. Asks for 4 workers, and gets the container killed.
 */
    public function testAMemoryCeilingHoldsThePoolBelowWhatTheCpusWouldAllow(): void
    {
        $this->writeCpuInfo(8);
        $this->writeMemInfo(16384);
        // 256 MiB, which at ~96 MB a worker holds two.
        file_put_contents($this->tempRoot . '/memory.max', (string) (256 * 1048576) . "\n");

        $settings = new AutomaticSettings(new HostResources($this->tempRoot, $this->tempRoot, HostPlatform::Linux));

        self::assertSame(2, $settings->mediaInfoWorkers()->asInt());
        self::assertStringContainsString('memory ceiling', $settings->mediaInfoWorkers()->derivation);
    }

    /**
 * The memory cap may go below the CPU floor, and that is the point: a container that
 * cannot hold two workers cannot hold two workers, and refusing to go under 2 there
 * only moves the same kill one step later.
 */
    public function testAVerySmallCeilingGoesBelowTheCpuFloor(): void
    {
        $this->writeCpuInfo(8);
        $this->writeMemInfo(16384);
        file_put_contents($this->tempRoot . '/memory.max', (string) (128 * 1048576) . "\n");

        $settings = new AutomaticSettings(new HostResources($this->tempRoot, $this->tempRoot, HostPlatform::Linux));

        self::assertSame(
            SettingsRegistry::MEDIAINFO_WORKERS_AUTO_MEMORY_MIN,
            $settings->mediaInfoWorkers()->asInt(),
        );
    }

    /** An ordinary machine with room to spare is sized by CPUs exactly as before. */
    public function testAMachineWithHeadroomIsUnaffectedByTheMemoryCap(): void
    {
        $this->writeCpuInfo(8);
        $this->writeMemInfo(16384);

        $settings = new AutomaticSettings(new HostResources($this->tempRoot, $this->tempRoot, HostPlatform::Linux));

        self::assertSame(4, $settings->mediaInfoWorkers()->asInt());
        self::assertStringNotContainsString('memory ceiling', $settings->mediaInfoWorkers()->derivation);
    }

    // library_cache_size_mb

    /**
 * The ceiling follows the machine's memory and stops at 64 MB, which holds the folder
 * view's 55.8 MB working set whole. Every ceiling from 16 MB to 400 MB answered that view
 * in the same time on a large library, so a small machine loses nothing.
 *
 * @return iterable<string, array{int, int}>
 */
    public static function cacheByMemory(): iterable
    {
        yield '1 GB' => [1024, 16];
        yield '2 GB guest reporting 1,974 MB' => [1974, 30];
        yield '2 GB' => [2048, 32];
        yield '3 GB' => [3072, 48];
        yield '4 GB' => [4096, 64];
        yield '128 GB' => [131072, 64];
        yield '512 MB raised to the floor' => [512, 16];
    }

    #[DataProvider('cacheByMemory')]
    public function testTheCacheSizeFollowsTheMachineMemory(int $totalMb, int $expectedMb): void
    {
        $this->writeMemInfo($totalMb);

        self::assertSame($expectedMb, $this->settingsForCpus(8)->libraryCacheSizeMb()->asInt());
    }

    /** A cgroup ceiling is the machine as far as the cache is concerned. */
    public function testTheCacheSizeFollowsACgroupCeiling(): void
    {
        $this->writeMemInfo(65536);
        file_put_contents($this->tempRoot . '/memory.max', (string) (1024 * 1048576));

        $settings = new AutomaticSettings(new HostResources($this->tempRoot, $this->tempRoot, HostPlatform::Linux));

        self::assertSame(16, $settings->libraryCacheSizeMb()->asInt());
    }

    /** The sentence names the memory and the divisor, so the page shows where 32 came from. */
    public function testTheCacheDerivationNamesTheMemory(): void
    {
        $this->writeMemInfo(2048);

        $resolved = $this->settingsForCpus(8)->libraryCacheSizeMb();

        self::assertSame('2,048 MB of memory ÷ 64', $resolved->derivation);
        self::assertSame(32, $resolved->asInt());
    }

    /** Unknown memory keeps the measured maximum and says why. */
    public function testUnknownMemoryKeepsTheMeasuredWorkingSet(): void
    {
        $resolved = $this->settingsForCpus(8)->libraryCacheSizeMb();

        self::assertSame(SettingsRegistry::LIBRARY_CACHE_AUTO_MB, $resolved->asInt());
        self::assertSame(
            'the maximum, because the available memory is unknown, and it holds all 55.8 MB of database pages that the folder view was measured to read',
            $resolved->derivation,
        );
    }

    // tasks.max_parallel_workers

    /**
 * One task per core, from the floor of two to the four every install ran before.
 *
 * @return iterable<string, array{int, int}>
 */
    public static function tasksByCpus(): iterable
    {
        yield '1 core raised to the floor' => [1, 2];
        yield '2 cores' => [2, 2];
        yield '3 cores' => [3, 3];
        yield '4 cores, the old fixed value' => [4, 4];
        yield '24 cores capped' => [24, 4];
    }

    #[DataProvider('tasksByCpus')]
    public function testParallelTasksFollowTheCores(int $cpus, int $expected): void
    {
        $this->writeMemInfo(16384);

        self::assertSame($expected, $this->settingsForCpus($cpus)->taskWorkers()->asInt());
    }

    /**
 * The memory cap: what is left after 512 MB for the web server and the runner, at 384 MB
 * a task. A 2 GB machine holds four, so its two cores decide, and a container held to 1 GB
 * on eight cores runs one.
 *
 * @return iterable<string, array{int, int, int}>
 */
    public static function tasksByMemory(): iterable
    {
        yield '2 cores on 2 GB' => [2, 2048, 2];
        yield '4 cores on 1.5 GB' => [4, 1536, 2];
        yield '4 cores on 4 GB' => [4, 4096, 4];
        yield '8 cores in 1 GB' => [8, 1024, 1];
        yield '8 cores in 512 MB, never zero' => [8, 512, 1];
    }

    #[DataProvider('tasksByMemory')]
    public function testParallelTasksAreHeldToWhatTheMemoryHolds(int $cpus, int $totalMb, int $expected): void
    {
        $this->writeMemInfo($totalMb);

        self::assertSame($expected, $this->settingsForCpus($cpus)->taskWorkers()->asInt());
    }

    public function testTheParallelTaskDerivationNamesBothCaps(): void
    {
        $this->writeMemInfo(1024);

        $resolved = $this->settingsForCpus(8)->taskWorkers();

        self::assertSame('8 CPU cores, one task each, capped at 4, held to 1 by 1,024 MB of memory', $resolved->derivation);
    }

    /** An unknown CPU count is a small machine, as for the mediainfo workers. */
    public function testAnUnknownCpuCountRunsTheTaskFloor(): void
    {
        $settings = new AutomaticSettings(new HostResources($this->tempRoot . '/absent', $this->tempRoot . '/absent', HostPlatform::Linux));

        $resolved = $settings->taskWorkers();

        self::assertSame(SettingsRegistry::TASK_WORKERS_AUTO_MIN, $resolved->asInt());
        self::assertStringContainsString('number of processor cores is unknown', $resolved->derivation);
    }

    public function testParallelTasksResolveThroughForKey(): void
    {
        $this->writeMemInfo(2048);
        $settings = $this->settingsForCpus(2);

        self::assertSame(2, $settings->forKey('tasks.max_parallel_workers')?->asInt());
    }

    // derivations

    /**
 * Every automatic value carries the sentence the settings page prints. An empty one
 * would render as "Currently 8. ." and turn an auditable choice back into a magic
 * number.
 */
    public function testEveryAutoCapableKeyResolvesWithANonEmptyDerivation(): void
    {
        $settings = $this->settingsForCpus(8);

        foreach (DeclaredCatalogs::autoCapableKeys() as $key) {
            $resolved = $settings->forKey($key);

            self::assertNotNull($resolved, sprintf(
                'SettingsRegistry declares "%s" auto-capable but AutomaticSettings::forKey() '
                . 'has no arm for it, so the settings page would render "Automatic" over a blank.',
                $key,
            ));
            self::assertNotSame('', trim($resolved->value), $key . ' resolved to an empty value.');
            self::assertNotSame('', trim($resolved->derivation), $key . ' resolved with no derivation.');
        }
    }

    /** The derivation names the inputs, so a user can predict it on another machine. */
    public function testTheWorkerDerivationNamesTheCpuCount(): void
    {
        self::assertStringContainsString('16 CPU cores', $this->settingsForCpus(16)->mediaInfoWorkers()->derivation);
    }

    /** A clamped value says so, rather than silently disagreeing with its own arithmetic. */
    public function testAClampedValueSaysItWasCapped(): void
    {
        self::assertStringContainsString('capped at', $this->settingsForCpus(48)->mediaInfoWorkers()->derivation);
    }

    // helpers

    private function settingsForCpus(int $cpus): AutomaticSettings
    {
        $this->writeCpuInfo($cpus);

        return new AutomaticSettings(
            new HostResources($this->tempRoot, $this->tempRoot . '/no-cgroup', HostPlatform::Linux),
            new HostTimezone(),
        );
    }

    /** A minimal `/proc/meminfo`. Only MemTotal is read for the ceiling. */
    private function writeMemInfo(int $totalMb): void
    {
        file_put_contents($this->tempRoot . '/meminfo', sprintf("MemTotal:       %d kB\n", $totalMb * 1024));
    }

    /** A minimal `/proc/cpuinfo`. HostResources counts "processor :" lines. */
    private function writeCpuInfo(int $cpus): void
    {
        $body = '';
        for ($i = 0; $i < $cpus; $i++) {
            $body .= "processor\t: {$i}\nmodel name\t: Test CPU\n\n";
        }
        file_put_contents($this->tempRoot . '/cpuinfo', $body);
    }

    public function testDerivationsDistinguishCpuAndMemoryBoundaries(): void
    {
        $single = $this->settingsForCpus(1)->mediaInfoWorkers();
        self::assertSame('the most at once, from 1 CPU core ÷ 2, raised to the minimum 2. A scan starts with 2, measures how fast it reads the files, and goes down to 1 when that is clearly faster', $single->derivation);
        self::assertSame('the most at once, from 8 CPU cores ÷ 2. A scan starts with 2 and measures how fast it reads the files: it tries one more read at once, and two more when one more is not clearly faster, keeps a number only when it reads the files clearly faster, and goes back down when it does not', $this->settingsForCpus(8)->mediaInfoWorkers()->derivation);

        $this->writeCpuInfo(8);
        file_put_contents($this->tempRoot . '/memory.max', (string) (384 * 1048576));
        $settings = new AutomaticSettings(new HostResources($this->tempRoot, $this->tempRoot, HostPlatform::Linux));
        self::assertStringStartsWith('the most at once, from 8 CPU cores ÷ 2. A scan starts with 2 and measures', $settings->mediaInfoWorkers()->derivation);

        file_put_contents($this->tempRoot . '/memory.max', (string) (192 * 1048576));
        $limited = $settings->mediaInfoWorkers();
        self::assertSame(2, $limited->asInt());
        self::assertSame('the most at once, from 8 CPU cores ÷ 2, held to 2 by a 192 MB memory ceiling. A scan starts with 2, measures how fast it reads the files, and goes down to 1 when that is clearly faster', $limited->derivation);

        file_put_contents($this->tempRoot . '/memory.max', (string) (192 * 1048576 - 1));
        self::assertSame(1, $settings->mediaInfoWorkers()->asInt());
    }

    public function testAnUnknownAutomaticKeyReturnsNoValue(): void
    {
        self::assertNull($this->settingsForCpus(8)->forKey('unregistered.key'));
    }

    // scan.parallel_enrichment_processes

    /**
     * The scanning process grows after its lanes start, by about 130 MB with 70,000 files and
     * by about 1.3 KB a file with a large library on the lab guest, while the queue starts follow-up tasks of up
     * to 250 MB beside it, so the scan keeps a base for one such task and a share for each
     * 100,000 files it walked. On the 2 GB guest Automatic read 886 MB available when the
     * lanes of a scan of 69,887 files started beside the TMDB and TVDB lanes, which holds one.
     */
    public function testAvailableMemoryAndTheScansSizeDecideHowManyScanLanesRunAtOnce(): void
    {
        self::assertSame(384, SettingsRegistry::SCAN_LANES_AUTO_RESERVE_MB);
        self::assertSame(128, SettingsRegistry::SCAN_LANES_AUTO_RESERVE_MB_PER_100K_FILES);

        $twoGb = $this->settingsWithAvailableMb(886)->scanLanes(2, 69887);
        self::assertSame(1, $twoGb->asInt());
        self::assertSame(
            '886 MB available, less 474 MB kept for a scan of 69,887 files and 768 MB for the 2 metadata provider lanes, ÷ 384 MB per process, raised to the minimum 1',
            $twoGb->derivation,
        );

        $settings = $this->settingsWithAvailableMb(3000);
        self::assertSame(4, $settings->scanLanes(2, 69887)->asInt());
        self::assertSame(3, $settings->scanLanes(2, 500000)->asInt());
        self::assertSame(
            '3,000 MB available, less 1,024 MB kept for a scan of 500,000 files and 768 MB for the 2 metadata provider lanes, ÷ 384 MB per process',
            $settings->scanLanes(2, 500000)->derivation,
        );
    }

    /** A scan whose size is not known keeps the base alone and says so in its own words. */
    public function testAScanOfUnknownSizeKeepsTheBaseForTheScan(): void
    {
        self::assertSame(
            '3,000 MB available, less 384 MB kept for the scan, ÷ 384 MB per process',
            $this->settingsWithAvailableMb(3000)->scanLanes()->derivation,
        );
    }

    /** The boundary is exact: one MB short of the next lane's share is one lane fewer. */
    public function testScanLanesStepAtEachLanesShare(): void
    {
        $reserve = SettingsRegistry::SCAN_LANES_AUTO_RESERVE_MB;
        $perLane = SettingsRegistry::SCAN_LANES_AUTO_MEMORY_PER_LANE_MB;

        self::assertSame(3, $this->settingsWithAvailableMb($reserve + 3 * $perLane)->scanLanes()->asInt());
        self::assertSame(2, $this->settingsWithAvailableMb($reserve + 3 * $perLane - 1)->scanLanes()->asInt());
    }

    /**
     * A metadata provider's lane starts whatever the limit is, so the memory it is planned at
     * comes off what the other lanes share. The TMDB lane measured up to 313 MB on the lab
     * guest once it fetched a chunk's episode lists a slice at a time, inside one lane's share.
     */
    public function testEachProviderLaneTakesOneLanesShareBeforeTheOthersAreCounted(): void
    {
        $reserve = SettingsRegistry::SCAN_LANES_AUTO_RESERVE_MB;
        $perLane = SettingsRegistry::SCAN_LANES_AUTO_MEMORY_PER_LANE_MB;
        $settings = $this->settingsWithAvailableMb($reserve + 5 * $perLane);

        self::assertSame(5, $settings->scanLanes()->asInt());
        self::assertSame(4, $settings->scanLanes(1)->asInt());
        self::assertSame(3, $settings->scanLanes(2)->asInt());
        self::assertSame(sprintf(
            '%s MB available, less %s MB kept for the scan and %s MB for the 2 metadata provider lanes, ÷ %d MB per process',
            number_format($reserve + 5 * $perLane),
            number_format($reserve),
            number_format(2 * $perLane),
            $perLane,
        ), $settings->scanLanes(2)->derivation);
        self::assertStringContainsString(
            sprintf('and %d MB for the metadata provider lane,', $perLane),
            $settings->scanLanes(1)->derivation,
        );
    }

    /** Provider lanes that leave nothing for the others still let one more lane run. */
    public function testProviderLanesThatTakeEverythingStillLeaveOneLane(): void
    {
        $perLane = SettingsRegistry::SCAN_LANES_AUTO_MEMORY_PER_LANE_MB;
        $settings = $this->settingsWithAvailableMb(SettingsRegistry::SCAN_LANES_AUTO_RESERVE_MB + 2 * $perLane + 100);
        $resolved = $settings->scanLanes(2);

        self::assertSame(2, $settings->scanLanes()->asInt());
        self::assertSame(SettingsRegistry::SCAN_LANES_AUTO_MIN, $resolved->asInt());
        self::assertStringContainsString('raised to the minimum 1', $resolved->derivation);
    }

    /** Too little memory for even one lane's share still runs one, and says it was raised. */
    public function testATinyMachineStillRunsOneScanLane(): void
    {
        $resolved = $this->settingsWithAvailableMb(300)->scanLanes();

        self::assertSame(SettingsRegistry::SCAN_LANES_AUTO_MIN, $resolved->asInt());
        self::assertStringContainsString('raised to the minimum 1', $resolved->derivation);
    }

    public function testABigMachineIsCappedAtTheScanLaneMaximum(): void
    {
        $resolved = $this->settingsWithAvailableMb(60000)->scanLanes();

        self::assertSame(SettingsRegistry::SCAN_LANES_AUTO_MAX, $resolved->asInt());
        self::assertStringContainsString('capped at', $resolved->derivation);
    }

    /**
     * Unknown available memory plans the lanes as the 2 GB lab guest planned them, with the
     * 886 MB it had available when its scan started its lanes, because starting every lane at
     * once is what a machine that small cannot hold. The line says why, so a person reading
     * the Settings page sees that the figure is an assumption.
     */
    public function testUnknownAvailableMemoryPlansAsForAMachineWithTwoGigabytes(): void
    {
        $settings = $this->settingsForCpus(8);
        self::assertSame(886, SettingsRegistry::SCAN_LANES_AUTO_UNKNOWN_AVAILABLE_MB);

        $resolved = $settings->scanLanes();
        self::assertSame(1, $resolved->asInt());
        self::assertSame(
            'planned as for a machine with 2 GB of memory, because Tabularr cannot read how much memory is available on this machine: 886 MB available, less 384 MB kept for the scan, ÷ 384 MB per process',
            $resolved->derivation,
        );
        self::assertSame(1, $settings->scanLanes(2, 69887)->asInt());
        self::assertStringEndsWith('raised to the minimum 1', $settings->scanLanes(2, 69887)->derivation);
        self::assertSame($resolved->derivation, $settings->forKey('scan.parallel_enrichment_processes')?->derivation);
    }

    /** A cgroup's headroom counts, not the host's free memory, which a capped unit cannot use. */
    public function testACgroupHeadroomHoldsScanLanesBelowTheHostFigure(): void
    {
        file_put_contents($this->tempRoot . '/meminfo', "MemTotal:       16000000 kB\nMemAvailable:   12000000 kB\n");
        file_put_contents($this->tempRoot . '/memory.max', (string) (1800 * 1048576));
        file_put_contents($this->tempRoot . '/memory.current', (string) (500 * 1048576));

        $settings = new AutomaticSettings(new HostResources($this->tempRoot, $this->tempRoot, HostPlatform::Linux));

        self::assertSame(2, $settings->scanLanes()->asInt());
        self::assertSame(2, $settings->forKey('scan.parallel_enrichment_processes')?->asInt());
    }

    private function settingsWithAvailableMb(int $availableMb): AutomaticSettings
    {
        file_put_contents($this->tempRoot . '/meminfo', sprintf(
            "MemTotal:       %d kB\nMemAvailable:   %d kB\n",
            64000 * 1024,
            $availableMb * 1024,
        ));

        return new AutomaticSettings(new HostResources($this->tempRoot, $this->tempRoot . '/no-cgroup', HostPlatform::Linux));
    }

    // library.long_names

    public function testLongNamesFitWindowsPathsOnAWindowsHost(): void
    {
        $resolved = (new AutomaticSettings(platform: HostPlatform::Windows))->longNames();

        self::assertSame(LongNameMode::FitWindowsPaths->value, $resolved->value);
        self::assertSame('Fit Windows Paths, because Tabularr runs on Windows', $resolved->derivation);
    }

    public function testLongNamesFitFileNamesOnEveryOtherHost(): void
    {
        $linux = (new AutomaticSettings(platform: HostPlatform::Linux))->longNames();
        $mac = (new AutomaticSettings(platform: HostPlatform::MacOs))->longNames();

        self::assertSame(LongNameMode::FitFileNames->value, $linux->value);
        self::assertSame('Fit File Names, because Tabularr runs on Linux', $linux->derivation);
        self::assertSame('Fit File Names, because Tabularr runs on macOS', $mac->derivation);
    }

    public function testLongNamesResolvesThroughForKey(): void
    {
        $settings = new AutomaticSettings(platform: HostPlatform::Linux);

        self::assertEquals($settings->longNames(), $settings->forKey('library.long_names'));
    }

}
