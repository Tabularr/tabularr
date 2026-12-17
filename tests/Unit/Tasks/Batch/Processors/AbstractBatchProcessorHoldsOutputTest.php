<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\Models\FinishedOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * FileInstaller holds an item's output only on a live run of a task that declares
 * `stagesOutput` with Finished Output set to Always Wait. The flag is set on each item before the task
 * sees it, so a worker that drains many runs through one processor never carries it over.
 */
final class AbstractBatchProcessorHoldsOutputTest extends TestCase
{
    /** @return iterable<string, array{bool, bool, bool, bool}> */
    public static function runs(): iterable
    {
        yield 'a staging task that always waits' => [true, false, false, true];
        yield 'a staging task that installs' => [true, true, false, false];
        yield 'a dry run writes nothing to hold' => [true, false, true, false];
        yield 'a task that never stages, whatever the default' => [false, false, false, false];
    }

    #[DataProvider('runs')]
    public function testTheItemHoldsOutputOnlyOnALiveStagingRunWithAutoAcceptOff(bool $stagesOutput, bool $autoAccept, bool $dryRun, bool $expected): void
    {
        $task = $stagesOutput ? new StagingFixtureTask(...$this->deps($autoAccept, $dryRun)) : new NonStagingFixtureTask(...$this->deps($autoAccept, $dryRun));
        $item = new TaskRunFile(__FILE__);
        $item->setHoldsOutput(!$expected);

        $task->processBatch($this->batchOf($item));

        self::assertSame($expected, $task->sawHoldsOutput);
    }

    private function batchOf(TaskRunFile $item): BatchContext
    {
        $batch = self::createStub(BatchContext::class);
        $batch->method('getTaskRunFiles')->willReturn([$item]);
        $batch->method('shouldContinueBatch')->willReturn(true);

        return $batch;
    }

    /** @return array{Config, LoggerInterface, ResultHandler} */
    private function deps(bool $autoAccept, bool $dryRun): array
    {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('getFinishedOutputValue')->willReturn(($autoAccept ? FinishedOutput::Install : FinishedOutput::AlwaysWait)->value);
        $runOptions->method('isDryRun')->willReturn($dryRun);
        $config->method('settingInt')->willReturn(0);

        return [$config, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class)];
    }
}

#[Task(key: 'fixture-staging', label: 'Staging', writesFiles: true, mutatesFiles: false, stagesOutput: true)]
final class StagingFixtureTask extends AbstractBatchProcessor
{
    public ?bool $sawHoldsOutput = null;

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->sawHoldsOutput = $taskRunFile->holdsOutput();

        return Result::noOp('nothing to change');
    }
}

#[Task(key: 'fixture-non-staging', label: 'Non-staging', writesFiles: true, mutatesFiles: false)]
final class NonStagingFixtureTask extends AbstractBatchProcessor
{
    public ?bool $sawHoldsOutput = null;

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->sawHoldsOutput = $taskRunFile->holdsOutput();

        return Result::noOp('nothing to change');
    }
}
