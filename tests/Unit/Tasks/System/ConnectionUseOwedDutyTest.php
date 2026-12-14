<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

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

/**
 * While a connection turned on or off waits for its titles to be owed a merge, or a media server's
 * files wait for their File Added date, and no save queued the run, as after an update or a stopped
 * run, the duty starts Rebuild Title Metadata with only the waiting titles, one run at a time, a
 * while after the last one ended.
 */
final class ConnectionUseOwedDutyTest extends TestCase
{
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

    private function duty(SettableMonotonicClock $clock): ConnectionUseOwedDuty
    {
        $files = self::createStub(FileAddedDatesOwed::class);
        $files->method('anyOwed')->willReturnCallback(fn(): Result => Result::successWithBool($this->owed));
        $titles = self::createStub(MediaTitleOwedMergeRepository::class);
        $titles->method('anyConnectionRecorded')->willReturnCallback(fn(): Result => Result::successWithBool($this->recorded));
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (array $input): Result {
            $this->launched[] = $input;

            return Result::successWithInt(7);
        });
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('countActiveByTaskKey')->willReturnCallback(fn(): Result => Result::successWithInt($this->active));
        $jobs->method('countFinishedWithinSeconds')->willReturnCallback(fn(string $key, int $seconds): Result => Result::successWithInt($seconds === ConnectionUseOwedDuty::REST_SECONDS ? $this->recent : 0));

        return new ConnectionUseOwedDuty($files, $titles, $handler, new TaskRegistry(), $jobs, $clock, new ResultHandler(self::createStub(LoggerInterface::class)));
    }
}
