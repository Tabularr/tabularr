<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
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
    public function testAWrappedToolRefusalSkipsTheFileAndNamesTheTool(): void
    {
        $refusal = Result::commandFailure('mkvmerge is not installed, or not on this machine\'s PATH.')
            ->withFailureReason(ExternalTool::MkvMerge);

        $outcome = $this->outcomeOf(
            Result::dependencyFailure('Could not read the track timestamps')
                ->withCause(Result::commandFailure('Could not read the file with mkvmerge')->withCause($refusal)),
        );

        self::assertTrue($outcome->isSkipped());
        self::assertSame(FileReport::REASON_TOOL_UNAVAILABLE, $outcome->report?->summary);
        self::assertSame($refusal->getMessage(), $outcome->report->details[0]->text);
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
        $logger = new SpyLogger();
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
