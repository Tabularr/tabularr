<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Support;

use App\Core\Events\EventRepository;
use App\Core\Events\EventType;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Support\StoppedRunEvent;
use App\Tasks\Execution\Support\TaskRunEventRecorder;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\User\Convert\ConvertToMkv;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

final class StoppedRunEventTest extends TestCase
{
    /** Each end status looks up its own kind of end row and records the sentence around the label. */
    public function testRecordsTheEndRowOfTheStatusTheRunEndedWith(): void
    {
        $label = (new TaskRegistry())->get(TaskKeys::of(ConvertToMkv::class))?->getLabel();
        self::assertIsString($label);
        $cases = [
            [JobLifecycle::Failed, EventType::TaskFailed],
            [JobLifecycle::CompletedWithErrors, EventType::TaskFailed],
            [JobLifecycle::Canceled, EventType::TaskCanceled],
            [JobLifecycle::Completed, EventType::TaskFinished],
        ];
        foreach ($cases as [$ended, $type]) {
            $events = $this->createMock(EventRepository::class);
            $events->expects(self::once())->method('hasJobEvent')->with(4, $type)
                ->willReturn(Result::successWithBool(false, 'none'));
            $recorder = $this->createMock(TaskRunEventRecorder::class);
            $recorder->expects(self::once())->method('finished')->with(
                4,
                'web',
                self::anything(),
                $ended->value,
                "'" . $label . "' stopped.",
                null,
                LogLevel::Error,
            );

            $this->event($this->job($ended->value), $recorder, $events)
                ->record(4, $ended, "'%s' stopped.", LogLevel::Error);
        }
    }

    /** A stored end row, a status another writer set, or a run that started records nothing. */
    public function testRecordsNothingWhenTheRunIsNotTheOneTheCallerEnded(): void
    {
        $cases = [
            'end row stored' => [$this->job('canceled'), true, false],
            'other status' => [$this->job('completed'), false, false],
            'started after all' => [$this->job('canceled', '2026-01-01T00:00:00+00:00'), false, true],
        ];
        foreach ($cases as [$job, $stored, $neverStarted]) {
            $events = self::createStub(EventRepository::class);
            $events->method('hasJobEvent')->willReturn(Result::successWithBool($stored, 'looked up'));
            $recorder = $this->createMock(TaskRunEventRecorder::class);
            $recorder->expects(self::never())->method('finished');

            $this->event($job, $recorder, $events)->record(4, JobLifecycle::Canceled, "Canceled '%s'.", neverStarted: $neverStarted);
        }
    }

    /** An unknown task or an unreadable job row records nothing. */
    public function testRecordsNothingForAnUnknownTaskOrAMissingRow(): void
    {
        $recorder = $this->createMock(TaskRunEventRecorder::class);
        $recorder->expects(self::never())->method('finished');
        $events = self::createStub(EventRepository::class);
        $events->method('hasJobEvent')->willReturn(Result::successWithBool(false, 'none'));

        $this->event($this->job('failed', null, 'no-such-task'), $recorder, $events)->record(4, JobLifecycle::Failed, "'%s' failed.");

        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn(Result::databaseFailure('No job.'));
        (new StoppedRunEvent($jobs, new TaskRegistry(), $recorder, $events, self::createStub(ResultHandler::class)))
            ->record(4, JobLifecycle::Failed, "'%s' failed.");
    }

    private function event(TaskJob $job, TaskRunEventRecorder $recorder, EventRepository $events): StoppedRunEvent
    {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn(Result::successWithObject($job));

        return new StoppedRunEvent($jobs, new TaskRegistry(), $recorder, $events, self::createStub(ResultHandler::class));
    }

    private function job(string $status, ?string $startedAt = null, ?string $taskKey = null): TaskJob
    {
        return new TaskJob(
            id               : 4,
            taskKey          : $taskKey ?? TaskKeys::of(ConvertToMkv::class),
            status           : $status,
            percent          : 0,
            targetPaths      : [],
            triggerSource    : 'web',
            latestLogLine    : null,
            errorMessage     : null,
            resultTotal      : 0,
            resultEvaluated  : 0,
            resultFailed     : 0,
            resultSkipped    : 0,
            resultChanged    : 0,
            options          : [],
            plan             : [],
            workerPid        : null,
            cancelRequestedAt: null,
            canceledAt       : null,
            queuedAt         : '2026-01-01T00:00:00+00:00',
            startedAt        : $startedAt,
            finishedAt       : null,
            createdAt        : '2026-01-01T00:00:00+00:00',
            updatedAt        : '2026-01-01T00:00:00+00:00',
        );
    }
}
