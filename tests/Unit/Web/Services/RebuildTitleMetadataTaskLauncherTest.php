<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Models\Result;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\RebuildTitleMetadataSystemTask;
use App\Web\Services\RebuildTitleMetadataTaskLauncher;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * The canonical re-merge must go through a task, never the request.
 *
 * Run inline it took ~37 seconds on the reference library even writing nothing, held the PHP
 * session lock for all of it, and so froze every other page in the browser. The reported
 * "switching preferred metadata hangs the whole app".
 */
final class RebuildTitleMetadataTaskLauncherTest extends TestCase
{
    /**
     * Every save asks for a run. A run already reading the old precedence never goes back to
     * the titles it has passed, so it cannot stand in for this one, and the queue folds a
     * repeat into a run still waiting in it.
     */
    public function testEverySaveAsksForAWholeLibraryMerge(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())
            ->method('launch')
            ->with([
                'task_key'       => TaskKeys::of(RebuildTitleMetadataSystemTask::class),
                'target_paths'   => [],
                'trigger_source' => 'auto',
            ])
            ->willReturn(Result::successWithArray(['job_id' => 7, 'status' => 'queued']));

        self::assertTrue((new RebuildTitleMetadataTaskLauncher($handler, new TaskRegistry(), self::owed(false)))->launch()->isSuccess());
    }

    /**
     * A connection turned on or off owes a merge of only the titles it holds, so the run it asks for
     * merges only the titles waiting, and a save that left none waiting asks for no run.
     */
    public function testTheTitlesWaitingAreMergedInARunOfTheirOwn(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())
            ->method('launch')
            ->with([
                'task_key'       => TaskKeys::of(RebuildTitleMetadataSystemTask::class),
                'target_paths'   => [],
                'trigger_source' => 'auto',
                'options'        => [RebuildTitleMetadataSystemTask::OWED_ONLY => true],
            ])
            ->willReturn(Result::successWithArray(['job_id' => 8, 'status' => 'queued']));

        self::assertTrue((new RebuildTitleMetadataTaskLauncher($handler, new TaskRegistry(), self::owed(true)))->launchForTitlesWaiting()->isSuccess());
        self::assertTrue((new RebuildTitleMetadataTaskLauncher($handler, new TaskRegistry(), self::owed(false)))->launchForTitlesWaiting()->isNoOp());
    }

    private static function owed(bool $any): \App\Library\Merge\MediaTitleOwedMergeRepository
    {
        $owed = self::createStub(\App\Library\Merge\MediaTitleOwedMergeRepository::class);
        $owed->method('anyOwed')->willReturn(Result::successWithBool($any));

        return $owed;
    }

    /** The caller tells the user, so a refusal reaches it unchanged. */
    public function testARefusalReachesTheCaller(): void
    {
        $handler = self::createStub(TaskHandler::class);
        $refusal = Result::commandFailure('The queue is closed.');
        $handler->method('launch')->willReturn($refusal);

        self::assertSame($refusal, (new RebuildTitleMetadataTaskLauncher($handler, new TaskRegistry(), self::owed(false)))->launch());
    }

    /** The fold is the queue's, and it applies only to a task that never runs twice at once. */
    public function testTheMergeNeverRunsTwiceAtOnce(): void
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of(RebuildTitleMetadataSystemTask::class));

        self::assertNotNull($definition);
        self::assertFalse($definition->allowDuplicateWhileRunning());
    }
}
