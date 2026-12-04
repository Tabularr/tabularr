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
 * The Status row that makes a memory clamp visible before a run dies of it.
 *
 * The measured failure it answers is that the platform
 * lies: a 128 MiB cap killed the worker at 225 rows while `docker inspect` reported
 * `OOMKilled=false`, because the cgroup killed the exec'd child rather than PID 1. So the
 * two cases that matter are "fires where the ceiling really is low" and. Just as much.
 * "silent on every install where nothing is being lowered", since a health list that
 * reports healthy installs is a list nobody reads.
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

    public function testReportsACgroupCeilingBelowWhatTasksNeed(): void
    {
        $issues = $this->check(hostMb: 16384, cgroupBytes: 128 * 1048576)->issues();

        self::assertCount(1, $issues);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertStringContainsString('128.00 MB', $issues[0]->message);
        self::assertStringContainsString('container or service is limited to', $issues[0]->message);
        self::assertStringContainsString('Raise the memory limit where it is set', $issues[0]->message);
    }

    /**
     * A raise the reader can actually make is named; one they cannot is not. Telling
     * someone with a 200 MB machine to raise their app's memory limit is advice with no
     * field to type it into.
     */
    public function testASmallBareMetalMachineIsNotToldToRaiseAContainerLimit(): void
    {
        $issues = $this->check(hostMb: 200, cgroupBytes: null)->issues();

        self::assertCount(1, $issues);
        self::assertStringContainsString('This machine has', $issues[0]->message);
        self::assertStringNotContainsString('Raise the memory limit', $issues[0]->message);
    }

    /** The ordinary install: there is room for everything, so the list says nothing. */
    public function testSilentWhenTheMachineHasRoomForWhatTasksNeed(): void
    {
        self::assertSame([], $this->check(hostMb: 16384, cgroupBytes: null)->issues());
    }

    /** Exactly the engine's minimum is enough. The row is about a shortfall, not a tie. */
    public function testSilentWhenTheCeilingExactlyMeetsTheMinimum(): void
    {
        $ceiling = SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_MIN_MB * 1048576;

        self::assertSame([], $this->check(hostMb: 16384, cgroupBytes: $ceiling)->issues());
    }

    /**
     *  The measurement the threshold is drawn from: on the
     * lab's 1,830-file subset a first full index FAILS under a 128 MiB container cap and
     * COMPLETES under 256 MiB. The row has to fall on that line, or it is either a warning
     * nobody needs or a silence where the run is about to die.
     */
    public function testTheRowFallsOnTheMeasuredLine(): void
    {
        self::assertCount(1, $this->check(hostMb: 16384, cgroupBytes: 128 * 1048576)->issues());
        self::assertSame([], $this->check(hostMb: 16384, cgroupBytes: 256 * 1048576)->issues());
        self::assertSame([], $this->check(hostMb: 16384, cgroupBytes: 512 * 1048576)->issues());
        self::assertSame([], $this->check(hostMb: 16384, cgroupBytes: 1024 * 1048576)->issues());
    }

    /** Windows, or any host whose figures cannot be read: no claim rather than a guess. */
    /**
     * The minimum is read in MEGABYTES and compared in bytes.
     *
     * The registry states the floor as MB and the ceiling arrives from cgroups as bytes,
     * so the conversion is the whole comparison: one factor of 1,048,576 out in either
     * direction turns the check into "every install is fine" or "every install is
     * starved". One byte under the converted floor must warn, and the floor itself must
     * not. The sibling case above pins the equal side.
     */
    public function testOneByteUnderTheConvertedMinimumWarns(): void
    {
        $wantedBytes = SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_MIN_MB * 1048576;

        $issues = $this->check(hostMb: 8192, cgroupBytes: $wantedBytes - 1)->issues();

        self::assertCount(1, $issues);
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
