<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Statistics\FileAddedDatesOwed;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\FileAddedDatesOwedDuty;
use App\Tasks\System\RebuildTitleMetadataSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Clock\SettableMonotonicClock;

/**
 * While the files of a media server turned on or off wait for their File Added date, and no save
 * queued the run, as after an update or a stopped run, the duty starts Rebuild Title Metadata with
 * only the waiting titles, one run at a time, a while after the last one ended.
 */
final class FileAddedDatesOwedDutyTest extends TestCase
{
    use AssertsResults;

    /** @var list<array<mixed>> */
    private array $launched = [];

    private bool $owed = true;

    private int $active = 0;

    private int $recent = 0;

    public function testItStartsTheRunWhileFilesWaitAndRestsBetweenRuns(): void
    {
        $clock = new SettableMonotonicClock();
        $duty = $this->duty($clock);

        self::assertSame('file-added-dates-owed', $duty->name());
        $first = $duty->tick();
        self::assertTrue($first->isSuccess() && !$first->isNoOp());
        self::assertSame([[
            'task_key'       => (new TaskRegistry())->keyFor(RebuildTitleMetadataSystemTask::class),
            'target_paths'   => [],
            'trigger_source' => 'auto',
            'options'        => [RebuildTitleMetadataSystemTask::OWED_ONLY => true],
            'target_summary' => 'The files of each media server turned on or off, dated again by the media servers in use.',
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

    public function testOnceNoFileWaitsItStartsNothingAndLooksLessOften(): void
    {
        $clock = new SettableMonotonicClock();
        $this->owed = false;
        $duty = $this->duty($clock);

        self::assertNoOp($duty->tick());
        self::assertSame(FileAddedDatesOwedDuty::SETTLED_SECONDS, $duty->secondsUntilNextTick());
        self::assertSame([], $this->launched);
    }

    private function duty(SettableMonotonicClock $clock): FileAddedDatesOwedDuty
    {
        $files = self::createStub(FileAddedDatesOwed::class);
        $files->method('anyOwed')->willReturnCallback(fn(): Result => Result::successWithBool($this->owed));
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (array $input): Result {
            $this->launched[] = $input;

            return Result::successWithInt(7);
        });
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('countActiveByTaskKey')->willReturnCallback(fn(): Result => Result::successWithInt($this->active));
        $jobs->method('countFinishedWithinSeconds')->willReturnCallback(fn(string $key, int $seconds): Result => Result::successWithInt($seconds === FileAddedDatesOwedDuty::REST_SECONDS ? $this->recent : 0));

        return new FileAddedDatesOwedDuty($files, $handler, new TaskRegistry(), $jobs, $clock, new ResultHandler(self::createStub(LoggerInterface::class)));
    }
}
