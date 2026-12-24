<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\QueuedJobGate;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\System\DatabaseOptimizeSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\Process\NoSuchProcess;
use Tests\Support\Tasks\TaskKeys;

/** Verifies both directions of the optimize conflict through the queue drain. */
final class TaskConflictTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    public function testEachScanAndOptimizeWaitForTheOther(): void
    {
        $registry = new TaskRegistry();
        foreach ([TaskKeys::scan('scan'), TaskKeys::scan('scan-and-update'), TaskKeys::scan('deep-scan-and-update')] as $scanId) {
            foreach ([[$scanId, TaskKeys::of(DatabaseOptimizeSystemTask::class)], [TaskKeys::of(DatabaseOptimizeSystemTask::class), $scanId]] as [$waiting, $running]) {
                $queue = $this->createMock(TaskQueueRepository::class);
                $queue->method('summarizeRunningByTaskKey')->willReturn(Result::successWithArray([$running => 1]));
                $queue->method('listQueuedJobsByTaskKeys')->willReturn(Result::successWithArray([
                    self::assertSucceeded(TaskJob::fromRow(['id' => 1, 'task_key' => $waiting, 'status' => 'queued'])),
                ]));
                $queue->expects($this->never())->method('claimQueuedJob');
                $queue->expects($this->never())->method('claimQueuedJobWithPathLocks');
                $logger = self::createStub(LoggerInterface::class);
                $gate = new QueuedJobGate($queue, $registry, self::createStub(Config::class), new ResultHandler($logger), $logger, self::createStub(\App\Library\Libraries\LibraryRepository::class), new \Tests\Support\Tasks\FixedBackgroundRoom());

                self::assertNull($gate->claimNextEligible([$waiting], NoSuchProcess::PID), $waiting . ' waits for ' . $running);
            }
        }
    }
}
