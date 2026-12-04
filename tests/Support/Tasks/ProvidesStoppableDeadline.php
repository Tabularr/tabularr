<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Jobs\TaskJobLifecycleRepository;

/** Builds a {@see TaskDeadline} bound to a job whose Stop request a test turns on. */
trait ProvidesStoppableDeadline
{
    /**
     * @param \Closure(): bool $stopStored Whether the job's row holds a Stop request now.
     * @param int $reads Counts the reads of the job's row.
     */
    private function deadlineOfAJob(MonotonicClock $clock, \Closure $stopStored, int &$reads = 0): TaskDeadline
    {
        $repository = self::createStub(TaskJobLifecycleRepository::class);
        $repository->method('updateDeadline')->willReturn(Result::successWithInt(1));
        $repository->method('isCancelRequested')->willReturnCallback(static function () use ($stopStored, &$reads): Result {
            $reads++;

            return Result::successWithBool($stopStored());
        });
        $deadline = new TaskDeadline($clock);
        $deadline->bindJob(7, $repository, new ResultHandler(self::createStub(LoggerInterface::class)));

        return $deadline;
    }
}
