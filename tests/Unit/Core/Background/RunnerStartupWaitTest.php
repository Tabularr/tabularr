<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Background;

use App\Config\SettingsRegistry;
use App\Core\Background\RunnerStartupWait;
use PHPUnit\Framework\TestCase;

/**
 * The startup wait counts from the background runner's first start in a launch of the server, and
 * a runner that recycles, or that the server starts again, keeps that start, so the wait never
 * begins again within one launch. A restart of the server is a new launch, which waits again.
 */
final class RunnerStartupWaitTest extends TestCase
{
    private string $path;

    private int $now = 1_800_000_000;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/runner-start-' . bin2hex(random_bytes(5)) . '/' . RunnerStartupWait::FILE_NAME;
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        @rmdir(dirname($this->path));
    }

    public function testTheWaitCountsFromTheRunnersFirstStart(): void
    {
        $wait = $this->wait('launch-a');
        self::assertSame($this->now, $wait->begin());
        self::assertSame(SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS, $wait->secondsLeft());

        $this->now += 180;
        self::assertSame(SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 180, $wait->secondsLeft());

        $this->now += SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS;
        self::assertSame(0, $wait->secondsLeft(), 'The wait has ended.');
    }

    /** The successor a recycle spawns, or a runner the server starts again, keeps the first start. */
    public function testARecycledRunnerKeepsTheFirstStart(): void
    {
        $first = $this->now;
        $this->wait('launch-a')->begin();

        $this->now += 120;
        $successor = $this->wait('launch-a');
        self::assertSame($first, $successor->begin(), 'The successor does not begin the wait again.');
        self::assertSame(SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 120, $successor->secondsLeft());

        $this->now += 600;
        $later = $this->wait('launch-a');
        self::assertSame($first, $later->begin());
        self::assertSame(0, $later->secondsLeft(), 'A recycle after the wait ended holds nothing.');
    }

    /** A restart of the server is a new launch, so its runner waits again. */
    public function testARestartOfTheServerWaitsAgain(): void
    {
        $this->wait('launch-a')->begin();

        $this->now += 3600;
        $restarted = $this->wait('launch-b');
        self::assertSame($this->now, $restarted->begin());
        self::assertSame(SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS, $restarted->secondsLeft());
    }

    /**
     * A process of a launch whose runner has not started yet, as bin/migrate.php before it starts
     * the runner, reads the whole wait from now and writes nothing, and reads the runner's start
     * once the runner has recorded it.
     */
    public function testAProcessBeforeTheRunnerReadsTheWholeWait(): void
    {
        $this->wait('launch-a')->begin();
        $this->now += 3600;
        $early = $this->wait('launch-b');
        self::assertSame(SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS, $early->secondsLeft());
        $this->now += 10;
        self::assertSame(SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS, $early->secondsLeft(), 'Nothing was recorded for the launch.');

        $this->wait('launch-b')->begin();
        $this->now += 100;
        self::assertSame(SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 100, $early->secondsLeft());
    }

    /** A file that cannot be read as a start, such as one cut short, begins the wait now. */
    public function testAFileThatHoldsNoStartBeginsTheWaitNow(): void
    {
        @mkdir(dirname($this->path), 0775, true);
        file_put_contents($this->path, '{"launch":"launch-a","started_at":');

        self::assertSame($this->now, $this->wait('launch-a')->begin());
        self::assertSame($this->now, $this->wait('launch-a')->begin(), 'The start was written again.');
    }

    private function wait(string $launch): RunnerStartupWait
    {
        return new RunnerStartupWait($this->path, $launch, fn(): int => $this->now);
    }
}
