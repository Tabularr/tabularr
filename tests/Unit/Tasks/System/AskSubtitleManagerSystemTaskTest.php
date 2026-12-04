<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Cli\RunOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroupService;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequestRunner;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\System\AskSubtitleManagerSystemTask;
use PHPUnit\Framework\TestCase;

/**
 * Ask the Subtitle Manager takes the requests the page wrote by their ids, says how they ended in
 * one closing line, and never shows in Run Task, because only the page names its requests.
 *
 * A request the subtitle manager declined with its own reason is a warning, because the New
 * Subtitles row already says why, so the run completes and the Health page says no task failed.
 * A request that failed for any other reason, such as a subtitle manager that did not answer,
 * fails the run when no request ended as asked.
 */
final class AskSubtitleManagerSystemTaskTest extends TestCase
{
    public function testTheRequestsGoInTheOptionAsTheirIdsSeparatedByCommas(): void
    {
        self::assertSame('4,9,12', AskSubtitleManagerSystemTask::optionOf([4, 9, 12]));
    }

    public function testTheClosingLineSaysHowManyRequestsEndedAsAsked(): void
    {
        self::assertSame('2 requests to the subtitle manager ended as asked.', AskSubtitleManagerSystemTask::outcomeSentence(2, 0, 0));
        self::assertSame('1 request to the subtitle manager did not end as asked. The New Subtitles page says why on its row.', AskSubtitleManagerSystemTask::outcomeSentence(0, 1, 0));
        self::assertSame('1 request to the subtitle manager ended as asked, and 2 did not. The New Subtitles page says why on each row.', AskSubtitleManagerSystemTask::outcomeSentence(1, 2, 0));
    }

    public function testTheClosingLineSaysHowManyRequestsTheSubtitleManagerDeclined(): void
    {
        self::assertSame('The subtitle manager declined 1 request. The New Subtitles page says why on its row.', AskSubtitleManagerSystemTask::outcomeSentence(0, 0, 1));
        self::assertSame(
            '1 request to the subtitle manager ended as asked. The subtitle manager declined 2 requests. The New Subtitles page says why on each row.',
            AskSubtitleManagerSystemTask::outcomeSentence(1, 0, 2),
        );
    }

    public function testARequestTheSubtitleManagerDeclinedIsAWarningAndTheRunCompletes(): void
    {
        $ran = $this->runTask(['done' => 0, 'failed' => 0, 'declined' => 1, 'stopped' => false]);

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame(LogLevel::Warning, $ran->getLogLevel());
        $outcome = $ran->getValue();
        self::assertInstanceOf(TaskOutcome::class, $outcome);
        self::assertSame(JobLifecycle::Completed->value, $outcome->terminalStatus());
        self::assertSame('The subtitle manager declined 1 request. The New Subtitles page says why on its row.', $outcome->terminalMessage());
    }

    public function testARequestThatFailedOtherwiseStillFailsTheRun(): void
    {
        $ran = $this->runTask(['done' => 0, 'failed' => 1, 'declined' => 1, 'stopped' => false]);

        self::assertTrue($ran->isFailure());
        self::assertSame(
            '1 request to the subtitle manager did not end as asked. The subtitle manager declined 1 request. The New Subtitles page says why on each row.',
            $ran->getMessage(),
        );
        $ran->log(self::createStub(ResultHandler::class), __METHOD__);
    }

    public function testTheTaskIsRegisteredOutOfRunTask(): void
    {
        $registry = new TaskRegistry();
        $definition = $registry->get($registry->keyFor(AskSubtitleManagerSystemTask::class));

        self::assertNotNull($definition);
        self::assertSame('Ask the Subtitle Manager', $definition->getLabel());
        self::assertFalse($definition->isTaskPickerEligible());
    }

    /**
     * Runs the task over one request, with a runner that answers these counts.
     *
     * @param array{done: int, failed: int, declined: int, stopped: bool} $counts
     * @return Result<TaskOutcome|null>
     */
    private function runTask(array $counts): Result
    {
        $runner = self::createStub(SubtitleManagerRequestRunner::class);
        $runner->method('run')->willReturn(Result::successWithArray($counts));
        $taskRunOptions = new TaskRunOptions();
        $runOptions = new RunOptions([]);
        $task = new AskSubtitleManagerSystemTask(
            $runner,
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(TaskDeadline::class),
            $taskRunOptions,
            new TaskOptionApplier($runOptions, $taskRunOptions, self::createStub(ExtensionGroupService::class)),
            $runOptions,
        );

        return $task->execute(new TaskExecutionContext(7, 'manual', [AskSubtitleManagerSystemTask::OPTION_REQUESTS => '3'], [], null), self::createStub(TaskProgressReporter::class));
    }
}
