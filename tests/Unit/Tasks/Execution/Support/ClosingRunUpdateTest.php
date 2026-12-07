<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Support;

use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\TaskProgressEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\Support\ClosingRunUpdate;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use PHPUnit\Framework\TestCase;

/** The last update of a run something other than its worker ended, as the Task Monitor shows it. */
final class ClosingRunUpdateTest extends TestCase
{
    /**
     * A canceled run says how far it got, such as the files a purge removed, rather than the
     * reason the app recorded for its log, which names the worker process.
     */
    public function testACanceledRunClosesWithTheLastLineItWrote(): void
    {
        self::assertSame('Removed 82,618 of 82,618 files.', $this->closingMessage('canceled'));
    }

    /** A failed run closes with why it failed. */
    public function testAFailedRunClosesWithItsReason(): void
    {
        self::assertSame('Canceled (worker process terminated) at 85%. Last progress: Removed 82,618 of 82,618 files.', $this->closingMessage('failed'));
    }

    private function closingMessage(string $status): string
    {
        $job = TaskJob::fromRow([
            'id' => 9, 'task_key' => 'b4631100', 'status' => $status, 'percent' => 85,
            'latest_log_line' => 'Removed 82,618 of 82,618 files.',
            'error_message' => 'Canceled (worker process terminated) at 85%. Last progress: Removed 82,618 of 82,618 files.',
        ]);
        self::assertTrue($job->isSuccess());
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn(Result::successWithObject($job->getValue()));
        $sent = '';
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishTaskEvent')->willReturnCallback(static function (int $jobId, TaskProgressEvent $event) use (&$sent): Result {
            $sent = Cast::toString($event->toArray()['message'] ?? '');

            return Result::success();
        });

        (new ClosingRunUpdate($jobs, $publisher, self::createStub(ResultHandler::class)))->publish(9);

        return $sent;
    }
}
