<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Cli\RunOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFolder;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Files\TrashCopy;
use App\Library\Files\TrashCopyRepository;
use App\Library\Files\TrashCopyRole;
use App\Library\Restore\BackupCopyRestorer;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Staging\StagedOutputReturner;
use App\Tasks\Staging\WaitingOutputCheck;
use App\Tasks\System\BackupCopyRestoreLauncher;
use App\Tasks\System\BackupCopyRestoreSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/** Restore Backup Copy puts a copy back, and the file it moves out of the way goes to its own folder of the trash. */
final class BackupCopyRestoreSystemTaskTest extends TestCase
{
    private const string PATH = '/movies/Film (2001)/Film (2001).en.ass';

    public function testTheFileARestoreMovesAsideGoesToThisTasksFolder(): void
    {
        $copy = new TrashCopy(3, 5, '/movies/Film (2001)/Film (2001).mkv', '/movies', 1, 'task', TrashCopyRole::ORIGINAL_SUBTITLE, '/trash/CleanSubtitleFiles/Film (2001).en.ORIGINAL.ass.trashed', self::PATH, null, null, 4, '2026-12-01 10:00:00');
        $copies = self::createStub(TrashCopyRepository::class);
        $copies->method('find')->willReturn(Result::successWithNullableObject($copy, TrashCopy::class));
        $restorer = $this->createMock(BackupCopyRestorer::class);
        $restorer->expects(self::once())->method('restore')
            ->with($copy, 1, TaskKeys::of(BackupCopyRestoreSystemTask::class), self::callback(static fn(TrashFolder $folder): bool => $folder->name === 'BackupCopyRestoreSystemTask'))
            ->willReturn(Result::successWithArray(['restored_path' => self::PATH, 'displaced_path' => null]));
        $handler = self::createStub(ResultHandler::class);
        $tasks = self::createStub(TaskHandler::class);
        $tasks->method('launch')->willReturn(Result::successWithArray(['job_id' => 2]));
        $launcher = new BackupCopyRestoreLauncher($tasks, new TaskRegistry(), $handler);
        $taskOptions = new TaskRunOptions();
        $task = new BackupCopyRestoreSystemTask(
            $copies,
            $restorer,
            self::createStub(StagedOutputReturner::class),
            $launcher,
            $handler,
            self::createStub(LoggerInterface::class),
            $taskOptions,
            new TaskOptionApplier(new RunOptions([]), $taskOptions, self::createStub(ExtensionGroupService::class)),
            self::createStub(WaitingOutputCheck::class),
        );

        $result = $task->execute(
            new TaskExecutionContext(1, TaskKeys::of(BackupCopyRestoreSystemTask::class), ['restore_copy_id' => 3], [self::PATH], null),
            self::createStub(TaskProgressReporter::class),
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /**
     * A copy restored over an original whose output waits in Staged Files moves nothing and says
     * which task's output waits.
     */
    public function testARestoreOverAnOriginalWhoseOutputWaitsIsRefused(): void
    {
        $copy = new TrashCopy(3, 5, self::PATH, '/movies', 1, 'task', TrashCopyRole::ORIGINAL_SUBTITLE, '/trash/CleanSubtitleFiles/Film (2001).en.ORIGINAL.ass.trashed', self::PATH, null, null, 4, '2026-12-01 10:00:00');
        $copies = self::createStub(TrashCopyRepository::class);
        $copies->method('find')->willReturn(Result::successWithNullableObject($copy, TrashCopy::class));
        $restorer = $this->createMock(BackupCopyRestorer::class);
        $restorer->expects(self::never())->method('restore');
        $waiting = self::createStub(WaitingOutputCheck::class);
        $waiting->method('refusalFor')->willReturnMap([[self::PATH, 'The output of Clean Subtitle Files is waiting in Staged Files for this file, so accept or reject it first. Nothing was restored.']]);
        $handler = self::createStub(ResultHandler::class);
        $taskOptions = new TaskRunOptions();
        $task = new BackupCopyRestoreSystemTask(
            $copies,
            $restorer,
            self::createStub(StagedOutputReturner::class),
            new BackupCopyRestoreLauncher(self::createStub(TaskHandler::class), new TaskRegistry(), $handler),
            $handler,
            self::createStub(LoggerInterface::class),
            $taskOptions,
            new TaskOptionApplier(new RunOptions([]), $taskOptions, self::createStub(ExtensionGroupService::class)),
            $waiting,
        );

        $result = $task->execute(
            new TaskExecutionContext(1, TaskKeys::of(BackupCopyRestoreSystemTask::class), ['restore_copy_id' => 3], [self::PATH], null),
            self::createStub(TaskProgressReporter::class),
        );

        self::assertTrue($result->isFailure());
        self::assertSame('The output of Clean Subtitle Files is waiting in Staged Files for this file, so accept or reject it first. Nothing was restored.', $result->getMessage());
    }
}
