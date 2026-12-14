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
use App\Tasks\System\RebuildTitleMetadataSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Tasks\HoldsRunsForTheStartupWait;

/**
 * While a connection turned on or off waits for its titles to be owed a merge, or a media server's
 * files wait for their File Added date, and no save queued the run, as after an update or a stopped
 * run, the duty starts Rebuild Title Metadata with only the waiting titles, one run at a time, a
 * while after the last one ended.
 */
final class ConnectionUseOwedDutyTest extends TestCase
{
    use HoldsRunsForTheStartupWait;
    use AssertsResults;

    /** @var list<array<mixed>> */
    private array $launched = [];

    private bool $owed = true;

    private bool $recorded = false;

    private int $active = 0;

    private int $recent = 0;

    public function testItStartsTheRunWhileFilesWaitAndRestsBetweenRuns(): void
    {
        $clock = new SettableMonotonicClock();
        $duty = $this->duty($clock);

        self::assertSame('connection-use-owed', $duty->name());
        $first = $duty->tick();
        self::assertTrue($first->isSuccess() && !$first->isNoOp());
        self::assertSame([[
            'task_key'       => (new TaskRegistry())->keyFor(RebuildTitleMetadataSystemTask::class),
            'target_paths'   => [],
            'trigger_source' => 'auto',
            'options'        => [RebuildTitleMetadataSystemTask::OWED_ONLY => true],
            'target_summary' => 'The titles and files of each connection that was turned on or off, which a stopped run or an update left waiting.',
        ]], $this->launched);

        $clock->advance(30);
        self::assertNoOp($duty->tick(), 'A look waits a minute after the last.');

        $clock->advance(30);
        $this->active = 1;
        self::assertNoOp($duty->tick(), 'A run waits or runs, such as the one a save queued.');

        $clock->advance(60);
        $this->active = 0;
        $this->recent = 1;
        self::assertNoOp($duty->tick(), 'A run ended a short while ago, so the next one waits.');

        $clock->advance(60);
        $this->recent = 0;
        self::assertTrue($duty->tick()->isSuccess(), 'The run that was stopped goes on from its place.');
        self::assertCount(2, $this->launched);
    }

    /** A run stopped before it owed the titles of a connection turned on or off leaves its record, which the duty finishes. */
    public function testItStartsTheRunWhileAConnectionWaitsForItsTitlesToBeOwed(): void
    {
        $this->owed = false;
        $this->recorded = true;

        self::assertTrue($this->duty(new SettableMonotonicClock())->tick()->isSuccess());
        self::assertCount(1, $this->launched);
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


    /**
     * In the first five minutes after the background runner first started, the run waits on its row
     * until the startup wait ends. A recycled runner keeps the first start, so a run its successor
     * starts waits only for the rest of the wait, and once the wait has ended a run starts at once.
     */
    public function testARunStartedDuringTheStartupWaitWaitsForItsEnd(): void
    {
        $this->sinceRunnerStart = 60;
        self::assertTrue($this->duty(new SettableMonotonicClock())->tick()->isSuccess());
        self::assertSame([SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 60], $this->startDelays);

        $this->sinceRunnerStart = 200;
        self::assertTrue($this->duty(new SettableMonotonicClock())->tick()->isSuccess(), 'The runner recycled, and its successor looks at once.');
        self::assertSame([SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 60, SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 200], $this->startDelays, 'The successor does not begin the wait again.');

        $this->sinceRunnerStart = SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS;
        self::assertTrue($this->duty(new SettableMonotonicClock())->tick()->isSuccess());
        self::assertSame([SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 60, SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 200, null], $this->startDelays, 'The wait has ended, so the run starts at once.');
        self::assertCount(3, $this->launched);
    }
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
        $jobs->method('countActiveByTaskKey')->willReturnCallback(fn(): Result => Result::successWithInt($this->active));
        $jobs->method('countFinishedWithinSeconds')->willReturnCallback(fn(string $key, int $seconds): Result => Result::successWithInt($seconds === ConnectionUseOwedDuty::REST_SECONDS ? $this->recent : 0));

        return new ConnectionUseOwedDuty($files, $titles, $this->afterStartupLauncher($handler), new TaskRegistry(), $jobs, $clock, new ResultHandler(self::createStub(LoggerInterface::class)));
    }
}
