<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Background;

use App\Config\SettingsRegistry;
use App\Core\Background\RunnerStartupWait;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The startup wait counts from the background runner's first start in a launch of the server, and
 * a runner that recycles, or that the server starts again, keeps that start, so the wait never
 * begins again within one launch. A restart of the server is a new launch, which waits again.
 */
final class RunnerStartupWaitTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $path;

    /** The time of day, which a test sets back or forward as a clock change does. */
    private int $now = 1_800_000_000;

    /** The system's monotonic clock, which a change of the time of day does not move. */
    private SettableMonotonicClock $clock;

    protected function setUp(): void
    {
        $this->path = $this->createTemporaryDirectory('runner-start') . '/runtime/' . RunnerStartupWait::FILE_NAME;
        $this->clock = new SettableMonotonicClock(50_000.0);
    }

    public function testTheWaitCountsFromTheRunnersFirstStart(): void
    {
        $wait = $this->wait('launch-a');
        self::assertSame($this->now + SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS, $wait->begin(), 'The wait ends five minutes from now.');
        self::assertSame(SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS, $wait->secondsLeft());

        $this->pass(180);
        self::assertSame(SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 180, $wait->secondsLeft());

        $this->pass(SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS);
        self::assertSame(0, $wait->secondsLeft(), 'The wait has ended.');
    }

    /** The successor a recycle spawns, or a runner the server starts again, keeps the first start. */
    public function testARecycledRunnerKeepsTheFirstStart(): void
    {
        $first = $this->now;
        $this->wait('launch-a')->begin();

        $this->pass(120);
        $successor = $this->wait('launch-a');
        self::assertSame($first + SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS, $successor->begin(), 'The successor does not begin the wait again.');
        self::assertSame(SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 120, $successor->secondsLeft());

        $this->pass(600);
        $later = $this->wait('launch-a');
        self::assertSame($this->now, $later->begin(), 'The wait has ended.');
        self::assertSame(0, $later->secondsLeft(), 'A recycle after the wait ended holds nothing.');
    }

    /** Only the first runner of a launch moves the runs that wait in the queue, so each process knows whether it began the wait. */
    public function testOnlyTheFirstRunnerOfALaunchBeganTheWait(): void
    {
        $first = $this->wait('launch-a');
        self::assertFalse($first->beganTheWait());
        $first->begin();
        self::assertTrue($first->beganTheWait());

        $successor = $this->wait('launch-a');
        $successor->begin();
        self::assertFalse($successor->beganTheWait());

        $restarted = $this->wait('launch-b');
        $restarted->begin();
        self::assertTrue($restarted->beganTheWait());
    }

    /** A restart of the server is a new launch, so its runner waits again. */
    public function testARestartOfTheServerWaitsAgain(): void
    {
        $this->wait('launch-a')->begin();

        $this->pass(3600);
        $restarted = $this->wait('launch-b');
        self::assertSame($this->now + SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS, $restarted->begin());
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
        $this->pass(3600);
        $early = $this->wait('launch-b');
        self::assertSame(SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS, $early->secondsLeft());
        $this->pass(10);
        self::assertSame(SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS, $early->secondsLeft(), 'Nothing was recorded for the launch.');

        $this->wait('launch-b')->begin();
        $this->pass(100);
        self::assertSame(SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 100, $early->secondsLeft());
    }

    /**
     * A clock set back after the runner first started, as when a clock that ran ahead is set
     * right, holds what Tabularr starts by itself for no longer than the wait, rather than for as
     * long as the clock was set back.
     */
    public function testAClockSetBackHoldsNoLongerThanTheWait(): void
    {
        $this->wait('launch-a')->begin();
        $this->pass(60);
        $this->now -= 7200;

        self::assertSame(SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 60, $this->wait('launch-a')->secondsLeft());
        $this->pass(SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS);
        self::assertSame(0, $this->wait('launch-a')->secondsLeft(), 'The wait ended five minutes after the first start.');
    }

    /**
     * A clock set forward after the runner first started, as when a machine without a
     * battery-backed clock learns the time once it reaches the network, ends the wait no sooner.
     */
    public function testAClockSetForwardDoesNotEndTheWait(): void
    {
        $this->wait('launch-a')->begin();
        $this->pass(60);
        $this->now += 7200;

        self::assertSame(SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 60, $this->wait('launch-a')->secondsLeft());
    }

    /**
     * A start on file from before the machine last started is not this launch's, even when the
     * launch is named by a pid the new boot handed out again, as it is where nothing supervises
     * the server, so the runner waits again rather than reading the wait as long over.
     */
    public function testAStartFromBeforeTheMachineStartedIsNotThisLaunchs(): void
    {
        $this->wait('pid:4242')->begin();
        $this->pass(86_400);
        $this->clock->now = 30.0;

        $afterTheReboot = $this->wait('pid:4242');
        self::assertSame(SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS, $afterTheReboot->secondsLeft(), 'A process before the runner reads the whole wait.');
        self::assertSame($this->now + SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS, $afterTheReboot->begin(), 'The runner begins the wait again.');
        $this->pass(100);
        self::assertSame(SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 100, $this->wait('pid:4242')->secondsLeft());
    }

    /** A file that cannot be read as a start, such as one cut short, begins the wait now. */
    public function testAFileThatHoldsNoStartBeginsTheWaitNow(): void
    {
        mkdir(dirname($this->path), 0775, true);
        file_put_contents($this->path, '{"launch":"launch-a","started_at":');

        self::assertSame($this->now + SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS, $this->wait('launch-a')->begin());
        $this->pass(30);
        self::assertSame($this->now + SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 30, $this->wait('launch-a')->begin(), 'The start was written again.');
    }

    private function wait(string $launch): RunnerStartupWait
    {
        return new RunnerStartupWait($this->path, $launch, fn(): int => $this->now, $this->clock);
    }

    /** Time passes, on the time of day and the monotonic clock alike. */
    private function pass(int $seconds): void
    {
        $this->now += $seconds;
        $this->clock->advance($seconds);
    }
}
