<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\SettingsRegistry;
use App\Core\Diagnostics\HostResources;
use App\Core\Logging\LoggerInterface;
use App\Tasks\Execution\WorkerMemoryLimit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The worker's memory ceiling is the task's declared `memory_limit_mb` when it has
 * one, and {@see SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_DEFAULT_MB} when it does
 * not. Every case here is about one of three failure modes: the option silently
 * doing nothing (what it did before this class existed), the baseline failing to
 * cover a task that declared nothing (what it did before the baseline existed), or
 * the baseline overriding a box that had deliberately chosen more.
 *
 * A task declaring no limit does not keep whatever it inherited.
 * {@see testRaisesAnInheritedLimitBelowTheBaseline()} is the opposite of "leave
 * it alone". Inventing a baseline is not a fabricated tier-3 default. The
 * inherited limit was not something reasonable.
 *
 * It was not. No php.ini ships for the Linux deployment and no `bin/*` entry point
 * sets one, so every task except the scan family inherited the interpreter default,
 * measured at 128M in production (the `[WorkerMemoryLimit] Worker memory_limit
 * 128M -> 2048M` line a scan logs is the receipt). That is half the web tier's 256M,
 * on the side of the app that reads the library in bulk: a whole-library batch
 * discovery peaks at 246 MB before the run does any work, and 640 MB once the
 * default SINGLE batch mode has assembled its batches.
 *
 * A baseline is tier 1, not tier 3. It sits *under* a task's declared value rather
 * than over it, exactly as `tasks.default_file_time_limit_seconds` does. So filling one in
 * never was the thing the contract forbids. What the old test correctly protected is
 * kept, and now has its own case: an operator who set a more generous CLI php.ini
 * still keeps it ({@see testLeavesAnInheritedLimitThatAlreadyMeetsTheBaseline()}).
 */
final class WorkerMemoryLimitTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** A root that resolves to nothing, so HostResources reports no figures at all. */
    private const string ABSENT_ROOT = '/no-such-root/for-this-test';

    private string $originalLimit;

    private string $tempRoot;

    protected function setUp(): void
    {
        $this->originalLimit = (string) ini_get('memory_limit');
        $this->tempRoot = $this->createTemporaryDirectory('wml');
    }

    protected function tearDown(): void
    {
        ini_set('memory_limit', $this->originalLimit);
    }

    public function testAppliesTheDeclaredLimitToTheProcess(): void
    {
        $applied = $this->limiter()->apply(['memory_limit_mb' => 1024]);

        self::assertSame(1024, $applied);
        self::assertSame('1024M', ini_get('memory_limit'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOneMegabyteIsADeclaredPolicyRaisedToTheFloor(): void
    {
        ini_set('memory_limit', '2048M');
        self::assertSame(SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_MIN_MB, $this->limiter()->apply(['memory_limit_mb' => 1]));
        self::assertSame(SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_MIN_MB . 'M', ini_get('memory_limit'));
    }

    public function testAnInheritedLimitAtTheBaselineOrHardCeilingNeedsNoWrite(): void
    {
        ini_set('memory_limit', SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_DEFAULT_MB . 'M');
        self::assertNull($this->limiter()->apply([]));
        ini_set('memory_limit', '1024M');
        self::assertNull($this->limiterOnMachine(16384, (string) (1024 * 1048576))->apply([]));
        self::assertSame('1024M', ini_get('memory_limit'));
    }

    public function testAnUnlimitedInheritedLimitIsBoundByAHardCeiling(): void
    {
        ini_set('memory_limit', '-1');
        self::assertSame(SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_DEFAULT_MB, $this->limiterOnMachine(16384, (string) (1024 * 1048576))->apply([]));
        self::assertSame(SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_DEFAULT_MB . 'M', ini_get('memory_limit'));
    }

    /**
 * A declared limit is a deliberate policy, so it applies in both directions.
 * That is how the scan family pins itself to its own ceiling regardless of what
 * the box hands it.
 */
    public function testADeclaredLimitAlsoLowersAMoreGenerousInheritedLimit(): void
    {
        ini_set('memory_limit', '2048M');

        $applied = $this->limiter()->apply(['memory_limit_mb' => 1024]);

        self::assertSame(1024, $applied);
        self::assertSame('1024M', ini_get('memory_limit'));
    }

    /**
 * The case the baseline exists for: a task that declares nothing must not be left
 * on an inherited limit that cannot hold its own discovery pass.
 *
 * Isolated for the same reason as the floor test below. The assertion is about a
 * process-global the rest of the suite competes for, and starting from a limit as
 * low as 128M fails outright once the process already holds more than that.
 */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRaisesAnInheritedLimitBelowTheBaseline(): void
    {
        ini_set('memory_limit', '128M');

        $applied = $this->limiter()->apply(['run_all' => true, 'file_time_limit_seconds' => 7200]);

        self::assertSame(SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_DEFAULT_MB, $applied);
        self::assertSame(
            SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_DEFAULT_MB . 'M',
            ini_get('memory_limit'),
            'a task that declares no limit must still get the engine baseline',
        );
    }

    /**
 * The half of the old contract that was worth keeping: the baseline raises, it
 * does not cap. An operator who gave the CLI more than the baseline chose that.
 */
    public function testLeavesAnInheritedLimitThatAlreadyMeetsTheBaseline(): void
    {
        ini_set('memory_limit', '2048M');

        $applied = $this->limiter()->apply(['run_all' => true]);

        self::assertNull($applied);
        self::assertSame('2048M', ini_get('memory_limit'), 'a more generous box setting must survive untouched');
    }

    /** An unlimited CLI limit is already more generous than any baseline. */
    public function testLeavesAnUnlimitedInheritedLimitAlone(): void
    {
        ini_set('memory_limit', '-1');

        $applied = $this->limiter()->apply(['run_all' => true]);

        self::assertNull($applied);
        self::assertSame('-1', ini_get('memory_limit'));
    }

    /**
 * Isolated because the assertion is about a process-global that the rest of the
 * suite competes for. `ini_set('memory_limit', '256M')` FAILS outright once the
 * process is already holding more than 256M. PHP refuses to set a ceiling below
 * current usage. And `apply()` then correctly returns null. The full suite peaks
 * near 380M, so whether this test passed depended on how much memory PHPUnit
 * happened to be holding when it ran: it was passing on a coin-flip, and any test
 * added anywhere in the suite could flip it. A fresh process has the headroom the
 * assertion needs.
 */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRaisesAnUnusablySmallLimitToTheFloorRatherThanApplyingIt(): void
    {
        $applied = $this->limiter()->apply(['memory_limit_mb' => 8]);

        self::assertSame(SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_MIN_MB, $applied);
        self::assertSame(
            SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_MIN_MB . 'M',
            ini_get('memory_limit'),
            'a typo\'d tiny value must not OOM the worker before the task even starts',
        );
    }

    /** @return array<string, array{0: mixed}> */
    public static function unusableValues(): array
    {
        return [
            'zero'        => [0],
            'negative'    => [-1],
            'empty string' => [''],
            'non-numeric' => ['lots'],
            'null'        => [null],
        ];
    }

    /**
 * A present-but-unusable value must not be treated as "unlimited" or as zero, and
 * it must not be treated as a policy either: it carries none of a declared value's
 * authority to LOWER a more generous inherited limit. It falls through to the
 * baseline's raise-only path, which here means leaving the 2048M box setting alone.
 */
    #[DataProvider('unusableValues')]
    public function testAPresentButUnusableValueCannotLowerTheInheritedLimit(mixed $value): void
    {
        ini_set('memory_limit', '2048M');

        $applied = $this->limiter()->apply(['memory_limit_mb' => $value]);

        self::assertNull($applied);
        self::assertSame('2048M', ini_get('memory_limit'));
    }

    // The machine's ceiling

    /**
 * The finding itself: the scan family declares 2048M, the container is capped at
 * 1024 MiB, and before this the worker applied and announced 2048M right up until
 * the cgroup killed it. With `docker inspect` then denying an OOM happened.
 */
    public function testACgroupCeilingLowersADeclaredLimit(): void
    {
        ini_set('memory_limit', '2048M');

        $applied = $this->limiterOnMachine(16384, (string) (1024 * 1048576))->apply(['memory_limit_mb' => 2048]);

        self::assertSame(1024, $applied);
        self::assertSame('1024M', ini_get('memory_limit'));
    }

    /**
 * The ceiling outranks the floor. A container smaller than
 * {@see SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_MIN_MB} cannot be argued into
 * being bigger, and a limit above the cgroup's cap keeps the anonymous kill this
 * whole change exists to replace with an honest PHP fatal.
 *
 * Isolated for the same reason as the floor case above: 200M is below what the whole
 * suite holds at its peak, and `ini_set()` refuses a ceiling under current usage. So
 * in-process this asserted on how much memory PHPUnit happened to be holding.
 */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheCeilingWinsAgainstTheFloor(): void
    {
        $limiter = $this->limiterOnMachine(16384, (string) (200 * 1048576));

        // 200 MiB. Under the 256M floor, so the floor would otherwise raise it.
        self::assertSame(200, $limiter->apply(['memory_limit_mb' => 2048]));
    }

    /**
 * A limit the process merely INHERITED is lowered too, not only one a task declared.
 * This is the shape a `.deb` or bundled-runtime install lands in: a generous php.ini,
 * a task that declares nothing, and a container cap under both.
 */
    public function testACgroupCeilingLowersAGenerousInheritedLimit(): void
    {
        ini_set('memory_limit', '2048M');

        $applied = $this->limiterOnMachine(16384, (string) (1024 * 1048576))->apply([]);

        self::assertSame(
            SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_DEFAULT_MB,
            $applied,
            'the baseline still owns the value; the ceiling only removed the reason to skip applying it',
        );
        self::assertSame(SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_DEFAULT_MB . 'M', ini_get('memory_limit'));
    }

    /**
 * The promise this change had to keep: physical RAM is a SOFT wall with swap behind
 * it, so it may bound the number the app chose but never a number the operator chose.
 * A box with less RAM than the baseline that was deliberately left unlimited stays
 * unlimited. Only a cgroup, a hard wall, is allowed to overrule that.
 */
    public function testPhysicalMemoryDoesNotOverruleAnOperatorsUnlimitedSetting(): void
    {
        ini_set('memory_limit', '-1');

        $applied = $this->limiterOnMachine(512, null)->apply([]);

        self::assertNull($applied);
        self::assertSame('-1', ini_get('memory_limit'));
    }

    /**
 * A cgroup file reading `max` is not a ceiling, and neither is one set above the
 * machine's own RAM. Both would otherwise announce an 8 EiB "limit" on every
 * unconstrained Linux box.
 */
    public function testAnUnlimitedCgroupIsNotACeiling(): void
    {
        ini_set('memory_limit', '2048M');

        $applied = $this->limiterOnMachine(16384, 'max')->apply(['memory_limit_mb' => 2048]);

        self::assertSame(2048, $applied);
        self::assertSame('2048M', ini_get('memory_limit'));
    }

    /**
 * A limiter over a machine with no readable memory figures at all, so every case
 * above exercises the tier chain alone. The ceiling cases below build their own.
 */
    private function limiter(): WorkerMemoryLimit
    {
        return $this->limiterOn(new HostResources(self::ABSENT_ROOT, self::ABSENT_ROOT));
    }

    private function limiterOn(HostResources $host): WorkerMemoryLimit
    {
        return new WorkerMemoryLimit(self::createStub(LoggerInterface::class), $host);
    }

    /**
 * A `/proc` + `/sys` pair stating a host memory total and, optionally, a cgroup v2
 * ceiling, then a limiter reading them.
 */
    private function limiterOnMachine(int $hostMb, ?string $cgroupMax): WorkerMemoryLimit
    {
        $procRoot = $this->tempRoot . '/proc';
        $cgroupRoot = $this->tempRoot . '/cgroup';
        mkdir($procRoot, 0777, true);
        mkdir($cgroupRoot, 0777, true);
        file_put_contents($procRoot . '/meminfo', sprintf("MemTotal:       %d kB\n", $hostMb * 1024));
        if ($cgroupMax !== null) {
            file_put_contents($cgroupRoot . '/memory.max', $cgroupMax . "\n");
        }

        return $this->limiterOn(new HostResources($procRoot, $cgroupRoot));
    }
}
