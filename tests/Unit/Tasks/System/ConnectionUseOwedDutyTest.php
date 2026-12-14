<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Statistics\FileAddedDatesOwed;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\ConnectionUseOwedDuty;
use App\Tasks\System\RebuildFileAddedDatesSystemTask;
use App\Tasks\System\RebuildTitleMetadataSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Tasks\HoldsRunsForTheStartupWait;

/**
 * While a media server's files wait for their File Added date and no save queued the run, as after
 * an update or a stopped run, the duty starts Rebuild File Added Dates, and while a connection turned
 * on or off waits for its titles to be owed a merge, Rebuild Title Metadata with only the waiting
 * titles, each one run at a time, a while after its last run ended, and a run it starts in the
 * first minutes after startup waits for the end of the startup wait.
 */
final class ConnectionUseOwedDutyTest extends TestCase
{
    use AssertsResults;
    use HoldsRunsForTheStartupWait;

    /** @var list<array<mixed>> */
    private array $launched = [];

    private bool $owed = true;

    private bool $recorded = false;

    /** @var array<string, int> Active runs by task key. */
    private array $active = [];

    /** @var array<string, int> Runs that ended within the rest, by task key. */
    private array $recent = [];

    public function testItStartsTheRunWhileFilesWaitAndRestsBetweenRuns(): void
    {
        $clock = new SettableMonotonicClock();
        $duty = $this->duty($clock);

        self::assertSame('connection-use-owed', $duty->name());
        $first = $duty->tick();
        self::assertTrue($first->isSuccess() && !$first->isNoOp());
        self::assertSame([[
            'task_key'       => self::dating(),
            'target_paths'   => [],
            'trigger_source' => 'auto',
            'target_summary' => 'The files of each media server that was turned on or off, which a stopped run or an update left waiting.',
        ]], $this->launched);

        $clock->advance(30);
        self::assertNoOp($duty->tick(), 'A look waits a minute after the last.');

        $clock->advance(30);
        $this->active[self::dating()] = 1;
        self::assertNoOp($duty->tick(), 'A run waits or runs, such as the one a save queued.');

        $clock->advance(60);
        $this->active = [];
        $this->recent[self::dating()] = 1;
        self::assertNoOp($duty->tick(), 'A run ended a short while ago, so the next one waits.');

        $clock->advance(60);
        $this->recent = [];
        self::assertTrue($duty->tick()->isSuccess(), 'The run that was stopped goes on from its place.');
        self::assertCount(2, $this->launched);
    }

    /** A run stopped before it owed the titles of a connection turned on or off leaves its record, which the duty finishes. */
    public function testItStartsTheMergeWhileAConnectionWaitsForItsTitlesToBeOwed(): void
    {
        $this->owed = false;
        $this->recorded = true;

        self::assertTrue($this->duty(new SettableMonotonicClock())->tick()->isSuccess());
        self::assertSame([[
            'task_key'       => self::merge(),
            'target_paths'   => [],
            'trigger_source' => 'auto',
            'options'        => [RebuildTitleMetadataSystemTask::OWED_ONLY => true],
            'target_summary' => 'The titles of each connection that was turned on or off, which a stopped run or an update left waiting.',
        ]], $this->launched);
    }

    /**
     * Files and titles waiting start both runs, the dating first, and a merge that waits or rests
     * holds back no dating, because each task is judged on its own.
     */
    public function testFilesAndTitlesWaitingStartBothRunsTheDatingFirst(): void
    {
        $this->recorded = true;
        self::assertTrue($this->duty(new SettableMonotonicClock())->tick()->isSuccess());
        self::assertSame([self::dating(), self::merge()], array_column($this->launched, 'task_key'));

        $this->launched = [];
        $this->active[self::merge()] = 1;
        self::assertTrue($this->duty(new SettableMonotonicClock())->tick()->isSuccess());
        self::assertSame([self::dating()], array_column($this->launched, 'task_key'));
    }

    /**
     * In the first five minutes after the background runner first started, a run the duty starts
     * waits on its row until the startup wait ends. A recycled runner keeps the first start, so a
     * run its successor starts waits only for the rest of the wait, and once the wait has ended a
     * run starts at once.
     */
    public function testARunStartedDuringTheStartupWaitWaitsForItsEnd(): void
    {
        $this->recorded = true;
        $this->sinceRunnerStart = 60;
        self::assertTrue($this->duty(new SettableMonotonicClock())->tick()->isSuccess());
        self::assertSame([self::dating(), self::merge()], array_column($this->launched, 'task_key'));
        self::assertSame([SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 60, SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 60], $this->startDelays);

        $this->startDelays = [];
        $this->sinceRunnerStart = 200;
        self::assertTrue($this->duty(new SettableMonotonicClock())->tick()->isSuccess(), 'The runner recycled, and its successor looks at once.');
        self::assertSame([SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 200, SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 200], $this->startDelays, 'The successor does not begin the wait again.');

        $this->startDelays = [];
        $this->sinceRunnerStart = SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS;
        self::assertTrue($this->duty(new SettableMonotonicClock())->tick()->isSuccess());
        self::assertSame([null, null], $this->startDelays, 'The wait has ended, so the runs start at once.');
    }

    public function testOnceNoFileWaitsItStartsNothingAndLooksLessOften(): void
    {
        $clock = new SettableMonotonicClock();
        $this->owed = false;
        $duty = $this->duty($clock);

        self::assertNoOp($duty->tick());
        self::assertSame(ConnectionUseOwedDuty::SETTLED_SECONDS, $duty->secondsUntilNextTick());
        self::assertSame([], $this->launched);
    }

    private static function dating(): string
    {
        return (new TaskRegistry())->keyFor(RebuildFileAddedDatesSystemTask::class);
    }

    private static function merge(): string
    {
        return (new TaskRegistry())->keyFor(RebuildTitleMetadataSystemTask::class);
    }

    /** A duty whose background runner first started {@see $sinceRunnerStart} seconds ago, by default after the startup wait. */
    private function duty(SettableMonotonicClock $clock): ConnectionUseOwedDuty
    {
        $files = self::createStub(FileAddedDatesOwed::class);
        $files->method('anyOwed')->willReturnCallback(fn(): Result => Result::successWithBool($this->owed));
        $titles = self::createStub(MediaTitleOwedMergeRepository::class);
        $titles->method('anyConnectionRecorded')->willReturnCallback(fn(): Result => Result::successWithBool($this->recorded));
        $handler = self::createStub(TaskHandler::class);
        $this->recordLaunchesOf($handler, function (array $input): Result {
            $this->launched[] = $input;

            return Result::successWithInt(7);
        });
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('countActiveByTaskKey')->willReturnCallback(fn(string $key): Result => Result::successWithInt($this->active[$key] ?? 0));
        $jobs->method('countFinishedWithinSeconds')->willReturnCallback(fn(string $key, int $seconds): Result => Result::successWithInt($seconds === ConnectionUseOwedDuty::REST_SECONDS ? $this->recent[$key] ?? 0 : 0));

        return new ConnectionUseOwedDuty($files, $titles, $this->afterStartupLauncher($handler), new TaskRegistry(), $jobs, $clock, new ResultHandler(self::createStub(LoggerInterface::class)));
    }
}
