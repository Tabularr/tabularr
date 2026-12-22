<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Cli\RunOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroupService;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleFilter;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleOrigin;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleShow;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleStatus;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\System\MarkNewSubtitlesCheckedSystemTask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\SystemTaskLines;

/**
 * The page's filters travel to Mark New Subtitles as Checked as a query string and come back as
 * the same filter, on Waiting, because Select All Shown takes only the subtitles that wait.
 */
final class MarkNewSubtitlesCheckedSystemTaskTest extends TestCase
{
    /** @return iterable<string, array{NewSubtitleFilter}> */
    public static function filters(): iterable
    {
        yield 'every subtitle that waits' => [new NewSubtitleFilter()];
        yield 'every filter set' => [new NewSubtitleFilter(NewSubtitleStatus::Waiting, NewSubtitleShow::Shows, NewSubtitleOrigin::External, ['EN', NewSubtitleFilter::NO_LANGUAGE], 'Copper & "Valley" 100%')];
        yield 'All, which marks only what waits' => [new NewSubtitleFilter(null, NewSubtitleShow::Movies, NewSubtitleOrigin::All, ['PT'], '')];
    }

    #[DataProvider('filters')]
    public function testTheFiltersComeBackAsTheyWereSentOnWaiting(NewSubtitleFilter $filter): void
    {
        $text = MarkNewSubtitlesCheckedSystemTask::filterOf($filter);

        self::assertNotSame('', $text, 'The option is never empty, which the task refuses as a launch from elsewhere.');
        self::assertEquals($filter->withStatus(NewSubtitleStatus::Waiting), MarkNewSubtitlesCheckedSystemTask::selection($text)->filter);
    }

    public function testTheClosingLineUsesTheWordsOfThePagesOwnLine(): void
    {
        self::assertSame(NameMark::fromStars('1 subtitle is marked as checked, and *New Subtitles* lists it on *Checked*.'), MarkNewSubtitlesCheckedSystemTask::outcomeSentence(1));
        self::assertSame(NameMark::fromStars('335,000 subtitles are marked as checked, and *New Subtitles* lists them on *Checked*.'), MarkNewSubtitlesCheckedSystemTask::outcomeSentence(335000));
    }

    /** A finished run's line says nothing the bar's "120 subtitles marked" says. */
    public function testAFinishedRunLeavesItsCountToTheBar(): void
    {
        $checks = self::createStub(SubtitleChecks::class);
        $checks->method('markSelectionChecked')->willReturn(Result::successWithInt(120));
        $taskRunOptions = new TaskRunOptions();
        $runOptions = new RunOptions([]);
        $task = new MarkNewSubtitlesCheckedSystemTask(
            $checks,
            self::createStub(NewSubtitlesNotifier::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(TaskDeadline::class),
            $taskRunOptions,
            new TaskOptionApplier($runOptions, $taskRunOptions, self::createStub(ExtensionGroupService::class)),
            $runOptions,
        );
        $context = new TaskExecutionContext(7, 'manual', [MarkNewSubtitlesCheckedSystemTask::OPTION_FILTER => 'status=waiting'], [], null);
        self::assertTrue($task->validate($context)->isSuccess());

        $result = $task->execute($context, self::createStub(TaskProgressReporter::class));

        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('120 subtitles marked.', $outcome->terminalMessage());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);
    }

    /**
     * A run that reaches its Time Limit Per Run ends as Canceled with a line that says how many
     * subtitles it marked, because the subtitles it did not reach still wait for the next run.
     */
    public function testATimeLimitEndsTheRunAsCanceledAndSaysHowManyItMarked(): void
    {
        $clock = new SettableMonotonicClock();
        $deadline = new TaskDeadline($clock);
        $deadline->beginSystemRun(1800);
        $checks = self::createStub(SubtitleChecks::class);
        $checks->method('markSelectionChecked')->willReturnCallback(static function (mixed $selection, mixed $kind, \Closure $progress) use ($clock): Result {
            self::assertTrue($progress(500, 2000));
            $clock->advance(1800);
            self::assertFalse($progress(1000, 2000));

            return Result::successWithInt(1000);
        });
        $taskRunOptions = new TaskRunOptions();
        $runOptions = new RunOptions([]);
        $task = new MarkNewSubtitlesCheckedSystemTask(
            $checks,
            self::createStub(NewSubtitlesNotifier::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            $deadline,
            $taskRunOptions,
            new TaskOptionApplier($runOptions, $taskRunOptions, self::createStub(ExtensionGroupService::class)),
            $runOptions,
        );
        $context = new TaskExecutionContext(7, 'manual', [MarkNewSubtitlesCheckedSystemTask::OPTION_FILTER => 'status=waiting'], [], null);

        $outcome = $task->execute($context, self::createStub(TaskProgressReporter::class))->getValue();

        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('canceled', $outcome->terminalStatus());
        self::assertSame(NameMark::fromStars('*Mark New Subtitles as Checked* stopped at its time limit of 30 minutes after it marked 1,000 subtitles as checked, and the next run goes on from there.'), $outcome->terminalMessage());
    }
}
