<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Models\Result;
use App\Library\Statistics\FileAddedDatesOwed;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\RebuildFileAddedDatesLauncher;
use App\Tasks\System\RebuildFileAddedDatesSystemTask;
use App\Tasks\System\RebuildTitleMetadataSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * A media server turned on or off owes its files their File Added date, so the change queues Rebuild
 * File Added Dates, and a change that left no file waiting queues nothing.
 */
final class RebuildFileAddedDatesLauncherTest extends TestCase
{
    public function testFilesWaitingForTheirDateQueueTheRun(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launchNow')->with([
            'task_key'       => TaskKeys::of(RebuildFileAddedDatesSystemTask::class),
            'target_paths'   => [],
            'trigger_source' => 'auto',
        ])->willReturn(Result::successWithArray(['job_id' => 11, 'status' => 'queued']));

        self::assertTrue((new RebuildFileAddedDatesLauncher(self::fileDates(Result::successWithBool(true)), $handler, new TaskRegistry()))->launchWhenOwed()->isSuccess());
    }

    public function testNoFileWaitingQueuesNothing(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launchNow');

        self::assertTrue((new RebuildFileAddedDatesLauncher(self::fileDates(Result::successWithBool(false)), $handler, new TaskRegistry()))->launchWhenOwed()->isNoOp());
    }

    /** The caller logs a failed read, and nothing is queued on a guess. */
    public function testAFailedReadReachesTheCallerAndQueuesNothing(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launchNow');
        $failure = Result::databaseFailure('The record could not be read.')->withCategory('test');

        self::assertSame($failure, (new RebuildFileAddedDatesLauncher(self::fileDates($failure), $handler, new TaskRegistry()))->launchWhenOwed());
    }

    /**
     * The dating and Rebuild Title Metadata conflict, so the merge a change of a connection's use
     * queues behind the dating waits until the files are dated, as when one run did both, and the
     * save that queues both spawns one worker rather than two.
     */
    public function testTheMergeWaitsForTheDatingAndTheDatingForTheMerge(): void
    {
        $registry = new TaskRegistry();
        $dating = $registry->get(TaskKeys::of(RebuildFileAddedDatesSystemTask::class));
        $merge = $registry->get(TaskKeys::of(RebuildTitleMetadataSystemTask::class));

        self::assertNotNull($dating);
        self::assertNotNull($merge);
        self::assertContains($merge->getKey(), $registry->conflictingTaskKeys($dating));
        self::assertContains($dating->getKey(), $registry->conflictingTaskKeys($merge));
    }

    /** @param Result<bool> $owed */
    private static function fileDates(Result $owed): FileAddedDatesOwed
    {
        return self::createConfiguredStub(FileAddedDatesOwed::class, ['anyOwed' => $owed]);
    }
}
