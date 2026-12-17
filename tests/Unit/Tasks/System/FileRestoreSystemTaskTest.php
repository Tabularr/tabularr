<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Cli\RunOptions;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFolder;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Files\TrashCopyRepository;
use App\Library\Restore\FileRestoreService;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Staging\WaitingOutputCheck;
use App\Tasks\System\FileRestoreLauncher;
use App\Tasks\System\FileRestoreSystemTask;
use App\Tasks\System\FileVersionRestorer;
use App\Tasks\TrackEdit\TrackPropertyReverter;
use App\Tasks\TrackEdit\TrackRevertCheck;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/** Restore File Version restores the version its launch named, and its job carries the outcome. */
final class FileRestoreSystemTaskTest extends TestCase
{
    private const string PATH = '/tv/Show {tvdb-123}/S01E01.mkv';

    public function testTheLaunchNamesTheVersionAndItsPath(): void
    {
        $launched = Result::successWithArray(['job_id' => 7]);
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->with([
            'task_key' => TaskKeys::of(FileRestoreSystemTask::class),
            'media_file_id' => 5,
            'options' => ['restore_media_file_id' => 5],
            'target_paths' => [self::PATH],
            'trigger_source' => 'external',
        ])->willReturn($launched);

        $launcher = new FileRestoreLauncher($handler, new TaskRegistry(), self::createStub(ResultHandler::class));

        self::assertSame($launched, $launcher->launch(5, self::PATH, 'external'));
    }

    public function testARestoreCompletesWithTheRestoredPath(): void
    {
        $service = $this->createMock(FileRestoreService::class);
        // A file the restore moves out of the way goes to this task's folder of the trash.
        $service->expects(self::once())->method('restore')->with(5, self::callback(static fn(TrashFolder $folder): bool => $folder->name === 'FileRestoreSystemTask'), null)->willReturn(Result::successWithArray([
            'restored_media_file_id' => 5, 'restored_path' => self::PATH, 'superseded_media_file_id' => 9, 'source_path' => '/trash/S01E01.mkv',
        ]));

        $result = $this->task($service, new RunOptions([]))->execute($this->context(), self::createStub(TaskProgressReporter::class));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame([JobLifecycle::Completed->value, 'Restored ' . self::PATH . '.'], [$outcome->terminalStatus(), $outcome->terminalMessage()]);
    }

    /** A split's original says which of its subtitle files came back with it, after the path. */
    public function testARestoreOfASplitSaysWhatItsSubtitlesDid(): void
    {
        $said = 'The subtitle file S01E01-E02.en.srt came back from the trash with it.';
        $service = self::createStub(FileRestoreService::class);
        $service->method('restore')->willReturn(Result::successWithArray([
            'restored_media_file_id' => 5, 'restored_path' => self::PATH, 'superseded_media_file_id' => null, 'source_path' => '/trash/S01E01.mkv', 'subtitles' => $said,
        ]));

        $outcome = $this->task($service, new RunOptions([]))->execute($this->context(), self::createStub(TaskProgressReporter::class))->getValue();

        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('Restored ' . self::PATH . '. ' . $said, $outcome->terminalMessage());
    }

    public function testARefusedRestoreFailsTheJobWithItsReason(): void
    {
        $refusal = Result::fileNotFoundFailure('The original file is no longer available.');
        $service = self::createStub(FileRestoreService::class);
        $service->method('restore')->willReturn($refusal);

        $result = $this->task($service, new RunOptions([]))->execute($this->context(), self::createStub(TaskProgressReporter::class));

        self::assertTrue($result->isFailure());
        self::assertSame('The original file is no longer available.', $result->getMessage());
    }

    /**
     * A restore over an original whose output waits in Staged Files changes nothing and says
     * which task's output waits, because the restored file would leave that output with no
     * original to replace.
     */
    public function testARestoreOverAnOriginalWhoseOutputWaitsIsRefused(): void
    {
        $service = $this->createMock(FileRestoreService::class);
        $service->expects(self::never())->method('restore');
        $waiting = self::createStub(WaitingOutputCheck::class);
        $waiting->method('refusalFor')->willReturnMap([[self::PATH, 'The output of Add Stereo AAC Track is waiting in Staged Files for this file, so accept or reject it first. Nothing was restored.']]);

        $result = $this->task($service, new RunOptions([]), $waiting)->execute($this->context(), self::createStub(TaskProgressReporter::class));

        self::assertTrue($result->isFailure());
        self::assertSame('The output of Add Stereo AAC Track is waiting in Staged Files for this file, so accept or reject it first. Nothing was restored.', $result->getMessage());
    }

    public function testADryRunJobReachesTheServiceAsADryRun(): void
    {
        $options = new RunOptions([]);
        $service = $this->createMock(FileRestoreService::class);
        $service->expects(self::once())->method('restore')->willReturnCallback(static fn(): Result => $options->isDryRun()
            ? Result::dryRunNoOp('The file would be restored to ' . self::PATH . '.')
            : Result::logicFailure('The job ran for real.'));
        $context = new TaskExecutionContext(1, TaskKeys::of(FileRestoreSystemTask::class), ['restore_media_file_id' => 5, 'dry_run' => true], [self::PATH], null);

        self::assertTrue($this->task($service, $options)->execute($context, self::createStub(TaskProgressReporter::class))->isDryRunNoOp());
    }

    public function testValidationRequiresTheVersionAndItsPath(): void
    {
        $task = $this->task(self::createStub(FileRestoreService::class), new RunOptions([]));
        foreach ([[null, [self::PATH]], [0, [self::PATH]], [5, []]] as [$id, $paths]) {
            self::assertTrue($task->validate(new TaskExecutionContext(1, TaskKeys::of(FileRestoreSystemTask::class), ['restore_media_file_id' => $id], $paths, null))->isFailure());
        }
        self::assertTrue($task->validate($this->context())->isSuccess());
    }

    private function task(FileRestoreService $service, RunOptions $options, ?WaitingOutputCheck $waiting = null): FileRestoreSystemTask
    {
        $handler = self::createStub(ResultHandler::class);
        $copies = self::createStub(TrashCopyRepository::class);
        $copies->method('originalCopyOf')->willReturn(Result::successWithString(''));
        $copies->method('deleteOriginalCopiesOf')->willReturn(Result::success());
        $taskOptions = new TaskRunOptions();

        return new FileRestoreSystemTask(
            new FileVersionRestorer($service, $copies, $handler, self::noTrackReverts()),
            $handler,
            $taskOptions,
            new TaskOptionApplier($options, $taskOptions, self::createStub(ExtensionGroupService::class)),
            $waiting ?? self::createStub(WaitingOutputCheck::class),
        );
    }

    private function context(): TaskExecutionContext
    {
        return new TaskExecutionContext(1, TaskKeys::of(FileRestoreSystemTask::class), ['restore_media_file_id' => 5], [self::PATH], null);
    }

    private static function noTrackReverts(): TrackPropertyReverter
    {
        $reverter = self::createStub(TrackPropertyReverter::class);
        $reverter->method('check')->willReturn(TrackRevertCheck::none());

        return $reverter;
    }
}
