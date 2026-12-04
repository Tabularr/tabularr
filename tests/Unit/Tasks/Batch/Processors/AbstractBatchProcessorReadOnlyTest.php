<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Contracts\Task;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;

/**
 * The second of the three read-only layers, which is the one per-item loop every batch task
 * passes through whichever door opened the run.
 *
 * It is what catches the two runs the launch refusal cannot. `bin/run.php --run <slug>` never
 * sees `TaskHandler`, and a scheduled or filter-driven run resolves its targets after launch,
 * so at launch time there was no path to judge.
 *
 * The item is not evaluated at all: `processItem()` is never entered, which is what makes
 * this a guarantee rather than a request for each task to behave. A refused item resolves as
 * a read-only skip, a named subset of the skip bucket, so the run's closing sentence can say
 * why it processed nothing rather than reading as a filter that matched nothing.
 *
 * See docs/LIBRARY_ACCESS.md "The three layers".
 */
final class AbstractBatchProcessorReadOnlyTest extends TestCase
{
    private const string WRITABLE = '/media/Movies/Dune (2021)/Dune.mkv';
    private const string ARCHIVED = '/media/Archive/Dune (2021)/Dune.mkv';

    public function testAWritingTaskDoesNotEnterAnItemUnderAReadOnlyLibrary(): void
    {
        $task = new ReadOnlyWritingFixtureTask(...$this->deps());

        $outcome = $this->runSingleItemBatch(
            $task,
            FixedWritePolicy::readOnlyUnder(['/media/Archive']),
            self::ARCHIVED,
        );

        self::assertNotNull($outcome);
        self::assertTrue($outcome->isSkippedReadOnly());
        self::assertSame([], $task->seen, 'a refused item must never reach processItem');
    }

    /** The same task, the same policy, a path the user did not put out of reach. */
    public function testTheSameTaskProcessesAnItemUnderAWritableLibrary(): void
    {
        $task = new ReadOnlyWritingFixtureTask(...$this->deps());

        $outcome = $this->runSingleItemBatch(
            $task,
            FixedWritePolicy::readOnlyUnder(['/media/Archive']),
            self::WRITABLE,
        );

        self::assertNotNull($outcome);
        self::assertTrue($outcome->changed);
        self::assertSame([self::WRITABLE], $task->seen);
    }

    /**
     * Global read only reaches the loop only through the CLI, because the web launch
     * refused it already. Reaching it is the case worth pinning: a cron line that ran every
     * night must stop changing files the moment the setting says so.
     */
    public function testGlobalReadOnlySkipsEveryItem(): void
    {
        $task = new ReadOnlyWritingFixtureTask(...$this->deps());

        $outcome = $this->runSingleItemBatch(
            $task,
            FixedWritePolicy::globallyReadOnly(),
            self::WRITABLE,
        );

        self::assertNotNull($outcome);
        self::assertTrue($outcome->isSkippedReadOnly());
        self::assertSame([], $task->seen);
    }

    /**
     * Read only stops file changes and nothing else. Every finder, analyzer and report
     * keeps running over a read-only library, which is the whole proposition of the setting.
     */
    public function testAFinderRunsOverAReadOnlyLibrary(): void
    {
        $task = new ReadOnlyFinderFixtureTask(...$this->deps());

        $outcome = $this->runSingleItemBatch(
            $task,
            FixedWritePolicy::globallyReadOnly(),
            self::ARCHIVED,
        );

        self::assertNotNull($outcome);
        self::assertTrue($outcome->matched);
        self::assertSame([self::ARCHIVED], $task->seen);
    }

    /**
     * A dry run writes nothing, so it is allowed to report what a real run would do. The
     * real run is refused at its own launch, which is where the user hears about it.
     */
    public function testADryRunOfAWritingTaskStillReports(): void
    {
        $task = new ReadOnlyWritingFixtureTask(...$this->deps(dryRun: true));

        $outcome = $this->runSingleItemBatch(
            $task,
            FixedWritePolicy::globallyReadOnly(),
            self::ARCHIVED,
        );

        self::assertNotNull($outcome);
        self::assertSame([self::ARCHIVED], $task->seen);
    }

    /**
     * A context built outside a task run carries no policy. The check is then skipped rather
     * than fabricating an answer, which is how {@see BatchContext::getFileUseInspector()}
     * behaves for the same reason. The launch refusal and `FileTransfer` still apply there.
     */
    public function testAContextWithNoPolicyProcessesTheItem(): void
    {
        $task = new ReadOnlyWritingFixtureTask(...$this->deps());

        $outcome = $this->runSingleItemBatch($task, null, self::ARCHIVED);

        self::assertNotNull($outcome);
        self::assertSame([self::ARCHIVED], $task->seen);
    }

    private function runSingleItemBatch(
        AbstractBatchProcessor $task,
        ?WritePolicy $writePolicy,
        string $itemPath,
    ): ?ProcessOutcome {
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getMediaFileId')->willReturn(42);
        $taskRunFile->method('getRealPath')->willReturn($itemPath);

        $outcomes = [];
        $batch = self::createStub(BatchContext::class);
        $batch->method('getTaskRunFiles')->willReturn([$taskRunFile]);
        $batch->method('shouldContinueBatch')->willReturn(true);
        $batch->method('getWritePolicy')->willReturn($writePolicy);
        $batch->method('setOutcome')->willReturnCallback(
            static function (TaskRunFile $item, ProcessOutcome $outcome) use (&$outcomes): void {
                $outcomes[spl_object_id($item)] = $outcome;
            },
        );
        $batch->method('getOutcome')->willReturnCallback(
            static fn(TaskRunFile $item): ?ProcessOutcome => $outcomes[spl_object_id($item)] ?? null,
        );

        $task->processBatch($batch);

        return $outcomes[spl_object_id($taskRunFile)] ?? null;
    }

    /** @return array{Config, LoggerInterface, ResultHandler} */
    private function deps(bool $dryRun = false): array
    {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('getFileTimeLimitSeconds')->willReturn(0);
        $runOptions->method('isRemoveTempTracks')->willReturn(false);
        $runOptions->method('isDryRun')->willReturn($dryRun);
        $runOptions->method('isCheckFileUse')->willReturn(false);
        $config->method('settingInt')->willReturn(0);

        return [
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
        ];
    }
}

/**
 * A task that writes the user's files. It records every path it was asked about, so a test
 * can say the item was never entered rather than only that the outcome was a skip.
 */
#[Task(key: 'fixture-read-only-writing', label: 'Writing', writesFiles: true, mutatesFiles: false)]
final class ReadOnlyWritingFixtureTask extends AbstractBatchProcessor
{
    /** @var list<string> */
    public array $seen = [];

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->seen[] = $taskRunFile->getRealPath();

        return Result::successWithObject((new ProcessOutcomeBuilder())->markChanged()->build());
    }
}

/** A task that writes nothing of the user's, which read only never asks about. */
#[Task(key: 'fixture-read-only-finder', label: 'Finder', writesFiles: false, mutatesFiles: false)]
final class ReadOnlyFinderFixtureTask extends AbstractBatchProcessor
{
    /** @var list<string> */
    public array $seen = [];

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->seen[] = $taskRunFile->getRealPath();

        return Result::successWithObject((new ProcessOutcomeBuilder())->markMatched()->build());
    }
}
