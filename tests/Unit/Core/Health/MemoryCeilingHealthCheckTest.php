<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Health;

use App\Config\SettingsRegistry;
use App\Core\Diagnostics\HostResources;
use App\Core\Health\HealthSeverity;
use App\Core\Health\MemoryCeilingHealthCheck;
use App\Core\Utils\ByteFormatter;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The Status row that says a server has less memory than Tabularr needs, before a run dies of it.
 *
 * It matters because the platform may not say so: a 128 MiB cap killed the worker at 225 rows while
 * `docker inspect` reported `OOMKilled=false`, because the cgroup killed the child rather than PID 1.
 * The row warns where the memory is too little and stays silent on every server with enough, because
 * a health list that reports healthy servers is a list nobody reads.
 */
final class MemoryCeilingHealthCheckTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempRoot;

    protected function setUp(): void
    {
        $this->tempRoot = $this->createTemporaryDirectory('mem-ceiling');
    }

    protected function tearDown(): void
    {
        foreach (scandir($this->tempRoot) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                @unlink($this->tempRoot . '/' . $entry);
            }
        }
    }

    public function testAContainerLimitBelow1GbIsNamedWithTheAmountAndTheFix(): void
    {
        $issues = $this->check(hostMb: 16384, cgroupBytes: 768 * 1048576)->issues();

        self::assertCount(1, $issues);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertSame('Less memory than Tabularr needs', $issues[0]->title);
        self::assertSame("Tabularr's container or service is limited to 768 MB of memory, and Tabularr needs at least 1 GB. Raise the memory limit where it is set.", $issues[0]->message);
    }

    /**
     * A machine's own memory is something a person cannot raise in a field, so the row says what
     * happens instead of asking for a raise.
     */
    public function testASmallMachineIsToldWhatHappensAndNotToRaiseALimit(): void
    {
        $issues = $this->check(hostMb: 768, cgroupBytes: null)->issues();

        self::assertCount(1, $issues);
        self::assertSame('This machine has 768 MB of memory, and Tabularr needs at least 1 GB, so a library scan can run out of memory and fail.', $issues[0]->message);
    }

    /** The row holds the problem and its fix, and why a platform may not report the failure is in its help. */
    public function testWhyThePlatformMayStaySilentIsInTheRowsHelp(): void
    {
        $issue = $this->check(hostMb: 768, cgroupBytes: null)->issues()[0];

        self::assertStringNotContainsString('main process', $issue->message);
        self::assertNotSame('', $issue->helpTitle);
        self::assertStringContainsString('only for its own main process', implode(' ', $issue->help));
    }

    /** The ordinary install: there is room for everything, so the list says nothing. */
    public function testSilentWhenTheMachineHasRoomForWhatTasksNeed(): void
    {
        self::assertSame([], $this->check(hostMb: 16384, cgroupBytes: null)->issues());
        self::assertSame([], $this->check(hostMb: 2048, cgroupBytes: null)->issues());
    }

    /**
     * A limit reads exactly what was set, so a limit of 1 GB is enough and one byte less is not.
     * Measured on Debian 13 with 2 cores and no swap: with 512 MB a first scan of 2,000 videos failed,
     * and under a service limit of 1 GB a scan, a move, and the Undo of 55,000 files finished with
     * 42 MB left at the least.
     */
    public function testAContainerLimitWarnsBelowExactly1Gb(): void
    {
        self::assertSame([], $this->check(hostMb: 16384, cgroupBytes: 1024 * 1048576)->issues());
        self::assertCount(1, $this->check(hostMb: 16384, cgroupBytes: 1024 * 1048576 - 1)->issues());
        self::assertCount(1, $this->check(hostMb: 16384, cgroupBytes: 960 * 1048576)->issues());
    }

    /**
     * A machine of 1 GB reads a little less than its size, 960 MB on the lab guest, so its own memory
     * warns only below 900 MB.
     */
    public function testAMachineOf1GbIsNotWarnedButOneBelow900MbIs(): void
    {
        self::assertSame([], $this->check(hostMb: 960, cgroupBytes: null)->issues());
        self::assertSame([], $this->check(hostMb: 900, cgroupBytes: null)->issues());
        self::assertCount(1, $this->check(hostMb: 899, cgroupBytes: null)->issues());
    }

    /** A limit above what the machine has limits nothing, so the machine's own memory is what the row names. */
    public function testALimitAboveTheMachinesMemoryIsTheMachinesCase(): void
    {
        $issues = $this->check(hostMb: 768, cgroupBytes: 2048 * 1048576)->issues();

        self::assertCount(1, $issues);
        self::assertStringStartsWith('This machine has 768 MB', $issues[0]->message);
        self::assertSame([], $this->check(hostMb: 960, cgroupBytes: 2048 * 1048576)->issues());
    }

    /** The worker's own smallest memory limit is another figure, which the row does not follow. */
    public function testTheRowsThresholdIsNotTheWorkersFloor(): void
    {
        self::assertSame(256, SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_MIN_MB);
        self::assertCount(1, $this->check(hostMb: 16384, cgroupBytes: 512 * 1048576)->issues());
    }

    public function testSilentWhenTheCeilingCannotBeDetermined(): void
    {
        $check = new MemoryCeilingHealthCheck(
            new HostResources($this->tempRoot . '/absent', $this->tempRoot . '/absent'),
            new ByteFormatter(),
        );

        self::assertSame([], $check->issues());
    }

    private function check(int $hostMb, ?int $cgroupBytes): MemoryCeilingHealthCheck
    {
        file_put_contents($this->tempRoot . '/meminfo', sprintf("MemTotal:       %d kB\n", $hostMb * 1024));
        if ($cgroupBytes !== null) {
            file_put_contents($this->tempRoot . '/memory.max', $cgroupBytes . "\n");
        }

        return new MemoryCeilingHealthCheck(
            new HostResources($this->tempRoot, $this->tempRoot),
            new ByteFormatter(),
        );
    }
}
