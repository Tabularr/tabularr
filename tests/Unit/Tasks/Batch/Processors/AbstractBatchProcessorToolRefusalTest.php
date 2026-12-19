<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolAvailability;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\BlockedReasons;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\Task;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * A file that needs a tool which cannot run is skipped, and the reason names the tool.
 *
 * CommandRunner gives a command it refuses for a missing tool that tool as its failure reason,
 * and the batch processor finds it anywhere in the cause chain.
 */
final class AbstractBatchProcessorToolRefusalTest extends TestCase
{
    private SpyLogger $logger;

    public function testAWrappedToolRefusalSkipsTheFileAndNamesTheTool(): void
    {
        $refusal = Result::commandFailure('mkvmerge is not installed, or not on this machine\'s PATH.')
            ->withFailureReason(ExternalTool::MkvMerge);

        $outcome = $this->outcomeOf(
            Result::dependencyFailure('Could not read the track timestamps')
                ->withCause(Result::commandFailure('Could not read the file with mkvmerge')->withCause($refusal)),
        );

        self::assertTrue($outcome->isSkipped());
        self::assertSame('mkvmerge is not installed, or not on this machine\'s PATH', $outcome->report?->summary);
        self::assertSame([], $outcome->report->details);
    }

    /**
     * The tool that cannot run is the cause, so it heads the report, and where to set the tool's
     * location follows, rather than a general sentence over the cause.
     */
    public function testTheToolHeadsTheReportAndWhereToSetItFollows(): void
    {
        $refusal = Result::commandFailure('mkvextract at C:/Tools/MKVToolNix/mkvextract.exe is the desktop application, not the command-line build Tabularr runs. It opens a window instead of writing its output. ' . ToolAvailability::FIX_HINT)
            ->withFailureReason(ExternalTool::MkvExtract);

        $outcome = $this->outcomeOf(Result::dependencyFailure('Could not extract the picture subtitles')->withCause($refusal));

        self::assertTrue($outcome->isSkipped());
        self::assertSame('mkvextract cannot run', $outcome->report?->summary);
        self::assertSame(
            ['mkvextract at C:/Tools/MKVToolNix/mkvextract.exe is the desktop application, not the command-line build Tabularr runs. It opens a window instead of writing its output.', ToolAvailability::FIX_HINT],
            array_map(static fn($detail): string => $detail->text, $outcome->report->details),
        );
    }

    /**
     * A tool that cannot run stops the work on the file, so its file is blocked, as a file a model
     * that is not installed left is, and Retry Blocked runs it again once the tool runs. A file an
     * earlier run left with the sentence it gave then reads as blocked too.
     */
    public function testAFileAToolCannotRunForIsBlocked(): void
    {
        foreach (['mkvmerge is not installed, or not on this machine\'s PATH', 'mkvextract cannot run', 'A tool it needs cannot run'] as $summary) {
            self::assertTrue(BlockedReasons::contain(ToolRefusalFixtureTask::class, $summary), $summary);
        }
        self::assertFalse(BlockedReasons::contain(ToolRefusalFixtureTask::class, 'Could not remux the file'));
    }

    /**
     * CommandRunner made the Events row of the refusal, which names the tool first, so the task's
     * wrapper is kept to the file's log and makes no second row that leads with "Could not ...".
     */
    public function testTheWrapperOfARefusalMakesNoEventsRowOfItsOwn(): void
    {
        $refusal = Result::commandFailure('mkvmerge is not installed, or not on this machine\'s PATH.')->withFailureReason(ExternalTool::MkvMerge);

        $this->outcomeOf(Result::dependencyFailure('Could not read the track timestamps')->withCause($refusal));

        self::assertSame([], [...$this->logger->messagesAt(LogLevel::Warning), ...$this->logger->messagesAt(LogLevel::Error)]);
    }

    public function testAToolThatRanAndFailedFailsTheFile(): void
    {
        $outcome = $this->outcomeOf(Result::commandFailure('Could not remux the file')->withCause(Result::commandFailure('Exit code 2')));

        self::assertFalse($outcome->isSkipped());
        self::assertSame('Could not remux the file', $outcome->report?->summary);
    }

    /** @param Result<ProcessOutcome> $result */
    private function outcomeOf(Result $result): ProcessOutcome
    {
        $logger = $this->logger = new SpyLogger();
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
        $task = new ToolRefusalFixtureTask($config, $logger, new ResultHandler($logger));
        $task->result = $result;

        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn(__FILE__);
        $outcomes = [];
        $batch = self::createStub(BatchContext::class);
        $batch->method('getTaskRunFiles')->willReturn([$taskRunFile]);
        $batch->method('shouldContinueBatch')->willReturn(true);
        $batch->method('setOutcome')->willReturnCallback(
            static function (TaskRunFile $item, ProcessOutcome $outcome) use (&$outcomes): void {
                $outcomes[spl_object_id($item)] = $outcome;
            },
        );
        $batch->method('getOutcome')->willReturnCallback(
            static fn(TaskRunFile $item): ?ProcessOutcome => $outcomes[spl_object_id($item)] ?? null,
        );
        $task->processBatch($batch);

        $outcome = $outcomes[spl_object_id($taskRunFile)] ?? null;
        self::assertNotNull($outcome);

        return $outcome;
    }
}

#[Task(key: 'fixture-tool-refusal', label: 'Tool refusal', writesFiles: false, mutatesFiles: false)]
final class ToolRefusalFixtureTask extends AbstractBatchProcessor
{
    /** @var Result<ProcessOutcome>|null */
    public ?Result $result = null;

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        return $this->result ?? Result::noOp();
    }
}
