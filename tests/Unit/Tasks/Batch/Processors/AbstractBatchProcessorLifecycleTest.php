<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\Task;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;

/** Exercises item hooks and outcomes across consecutive batch runs. */
final class AbstractBatchProcessorLifecycleTest extends TestCase
{
    private function task(bool $cleanup = false): HookFixtureTask
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['remove_temp_tracks' => $cleanup]));

        return new HookFixtureTask($config, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class));
    }

    public function testASkippedItemDoesNotStopItsSiblingAndHooksRunInOrder(): void
    {
        $task = $this->task(cleanup: true);
        $files = [new TaskRunFile('/skip.mkv'), new TaskRunFile('/work.mkv')];
        $batch = new BatchContext($files);

        $task->processBatch($batch);

        self::assertTrue($batch->getOutcome($files[0])?->isSkipped());
        self::assertTrue($batch->getOutcome($files[1])?->isEvaluated());
        self::assertSame(['beforeBatch', 'skipped', 'beforeItem', 'work', 'success', 'afterItem', 'cleanup', 'afterBatch'], $task->events);
    }

    /** With Remove Temporary Tracks off, a task still resets the processors the next task shares. */
    public function testCleanupOffStillRunsItemCleanupAndAStoppedBatchRunsNoItemWork(): void
    {
        $task = $this->task();
        $task->stop = true;
        $task->processBatch(new BatchContext([new TaskRunFile('/work.mkv')]));
        self::assertSame(['beforeBatch'], $task->events);
        $task->stop = false;
        $task->events = [];
        $task->processBatch(new BatchContext([new TaskRunFile('/work.mkv')]));
        self::assertSame(['beforeBatch', 'beforeItem', 'work', 'success', 'afterItem', 'cleanup', 'afterBatch'], $task->events);
    }

    /** @return iterable<string, array{ProcessOutcome, bool}> */
    public static function priorOutcomes(): iterable
    {
        yield 'neutral can be replaced' => [ProcessOutcome::evaluated(), false];
        yield 'skip survives' => [ProcessOutcome::skipped(), true];
        yield 'failure survives' => [ProcessOutcome::failed(), true];
        yield 'change survives' => [ProcessOutcome::changed(), true];
        yield 'rescan survives' => [new ProcessOutcome(\App\Tasks\Batch\Results\ItemResolution::Evaluated, needsUpdate: true), true];
    }

    #[DataProvider('priorOutcomes')]
    public function testBeforeBatchOutcomesSurviveNeutralSuccess(ProcessOutcome $prior, bool $preserved): void
    {
        $task = $this->task();
        $task->prior = $prior;
        $file = new TaskRunFile('/work.mkv');
        $batch = new BatchContext([$file]);

        $task->processBatch($batch);

        if ($preserved) {
            self::assertSame($prior, $batch->getOutcome($file));
            return;
        }
        self::assertNotSame($prior, $batch->getOutcome($file));
        self::assertTrue($batch->getOutcome($file)?->isEvaluated());
    }
}

/** Records hooks around a neutral item result. */
#[Task(key: 'fixture-hooks', label: 'Hooks', writesFiles: false, mutatesFiles: false)]
final class HookFixtureTask extends AbstractBatchProcessor
{
    /** @var list<string> */
    public array $events = [];
    public bool $stop = false;
    public ?ProcessOutcome $prior = null;

    protected function beforeBatch(BatchContext $batch): void
    {
        $this->events[] = 'beforeBatch';
        if ($this->stop) {
            $batch->stopBatch();
        }
        if ($this->prior !== null) {
            foreach ($batch->getTaskRunFiles() as $file) {
                $batch->setOutcome($file, $this->prior);
            }
        }
    }

    protected function shouldProcessItem(TaskRunFile $file, BatchContext $batch): bool
    {
        return $file->getRealPath() !== '/skip.mkv';
    }

    protected function onSkippedItem(TaskRunFile $file, BatchContext $batch): void
    {
        $this->events[] = 'skipped';
    }

    protected function beforeItem(TaskRunFile $file, BatchContext $batch): void
    {
        $this->events[] = 'beforeItem';
    }

    protected function afterItemSuccess(TaskRunFile $file, BatchContext $batch): void
    {
        $this->events[] = 'success';
    }

    protected function afterItem(TaskRunFile $file, BatchContext $batch): void
    {
        $this->events[] = 'afterItem';
    }

    protected function afterBatch(BatchContext $batch): void
    {
        $this->events[] = 'afterBatch';
    }

    /** @return Result<ProcessOutcome> */
    public function processItem(TaskRunFile $file): Result
    {
        $this->events[] = 'work';

        return Result::successWithObject(ProcessOutcome::evaluated());
    }

    public function processItemCleanup(TaskRunFile $file): void
    {
        $this->events[] = 'cleanup';
    }
}
