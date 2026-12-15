<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\AppSettingsRepository;
use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderFetch;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\FetchOtherOrdersCatchUpDuty;
use App\Tasks\System\FetchOtherOrdersOwed;
use App\Tasks\System\FetchOtherOrdersSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Tasks\HoldsRunsForTheStartupWait;

/**
 * m496a: while an update owes the library its run of Fetch Other Orders, the duty starts the task
 * by itself, as a system task with the task's own settings, one run at a time and a while after the
 * last one ended, and only while a provider is connected.
 */
final class FetchOtherOrdersCatchUpDutyTest extends TestCase
{
    use HoldsRunsForTheStartupWait;
    use AssertsResults;

    /** @var list<array<mixed>> */
    private array $launched = [];

    private bool $owed = true;

    private bool $available = true;

    private int $active = 0;

    private int $recent = 0;

    /** The series due to be asked, which the run would page through. */
    private int $due = 3;

    /** When the run asks again the series that had no answer, '' for no wait. */
    private string $retryAt = '';

    public function testItStartsTheTaskWhileTheRunIsOwedAndRestsBetweenRuns(): void
    {
        $clock = new SettableMonotonicClock();
        $duty = $this->duty($clock);

        self::assertSame('fetch-other-orders-catch-up', $duty->name());
        $first = $duty->tick();
        self::assertTrue($first->isSuccess() && !$first->isNoOp());
        self::assertSame([[
            'task_key'       => (new TaskRegistry())->keyFor(FetchOtherOrdersSystemTask::class),
            'target_paths'   => [],
            'trigger_source' => 'auto',
            'target_summary' => 'Every series whose episode orders Tabularr does not hold yet, once after the update.',
        ]], $this->launched);

        $clock->advance(30);
        self::assertNoOp($duty->tick(), 'A pass waits a minute after the last.');

        $clock->advance(30);
        $this->active = 1;
        self::assertNoOp($duty->tick(), 'A run is unfinished.');

        $clock->advance(60);
        $this->active = 0;
        $this->recent = 1;
        self::assertNoOp($duty->tick(), 'A run ended a short while ago, so the next one waits.');

        $clock->advance(60);
        $this->recent = 0;
        self::assertTrue($duty->tick()->isSuccess(), 'The limit stopped the last run, so the next one fetches the rest.');
        self::assertCount(2, $this->launched);
    }

    public function testItStartsNothingOnceSettledOrWithoutAProvider(): void
    {
        $clock = new SettableMonotonicClock();
        $this->owed = false;
        self::assertNoOp($this->duty($clock)->tick(), 'A new install, or one whose run finished, owes nothing.');

        $this->owed = true;
        $this->available = false;
        self::assertNoOp($this->duty($clock)->tick(), 'Neither TMDB nor TVDB is connected.');
        self::assertSame([], $this->launched);
    }

    /**
     * m498b item 1: a run that left series without an answer keeps the run owed and sets when it
     * asks again, so the duty starts nothing before that time, and nothing while no series is due,
     * which a failed order that still waits leaves.
     */
    public function testAfterARunThatLeftSeriesWaitingItStartsTheNextOnlyOnceTheirWaitIsOver(): void
    {
        $clock = new SettableMonotonicClock();
        $this->retryAt = DbClock::fromTimestamp(time() + 3600);
        self::assertNoOp($this->duty($clock)->tick(), 'The series wait an hour.');

        $this->retryAt = DbClock::fromTimestamp(time() - 60);
        $this->due = 0;
        self::assertNoOp($this->duty($clock)->tick(), 'Every series that waits has a failed order that waits longer.');
        self::assertSame([], $this->launched);

        $this->due = 1;
        self::assertTrue($this->duty($clock)->tick()->isSuccess());
        self::assertCount(1, $this->launched, 'The wait is over and a series is due.');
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
    private function duty(SettableMonotonicClock $clock): FetchOtherOrdersCatchUpDuty
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturnCallback(fn(string $key): Result => Result::successWithArray(['value' => $key === FetchOtherOrdersOwed::KEY ? $this->owed : $this->retryAt]));
        $fetch = self::createStub(EpisodeOrderFetch::class);
        $fetch->method('available')->willReturnCallback(fn(): bool => $this->available);
        $fetch->method('availableFor')->willReturnCallback(fn(): bool => $this->available);
        $fetch->method('countMissing')->willReturnCallback(fn(): int => $this->due);
        $handler = self::createStub(TaskHandler::class);
        $this->recordLaunchesOf($handler, function (array $input): Result {
            $this->launched[] = $input;

            return Result::successWithInt(7);
        });
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('countActiveByTaskKey')->willReturnCallback(fn(): Result => Result::successWithInt($this->active));
        $jobs->method('countFinishedWithinSeconds')->willReturnCallback(fn(string $key, int $seconds): Result => Result::successWithInt($seconds === FetchOtherOrdersCatchUpDuty::REST_SECONDS ? $this->recent : 0));

        return new FetchOtherOrdersCatchUpDuty(new FetchOtherOrdersOwed($settings), $fetch, $this->afterStartupLauncher($handler), new TaskRegistry(), $jobs, $clock, new ResultHandler(self::createStub(LoggerInterface::class)));
    }
}
