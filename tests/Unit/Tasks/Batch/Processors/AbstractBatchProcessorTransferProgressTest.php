<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\Task;
use PHPUnit\Framework\TestCase;

/** The batch attaches transfer progress before a task can install its output. */
final class AbstractBatchProcessorTransferProgressTest extends TestCase
{
    public function testEachItemForwardsItsOwnPathAndHopToTheBatchListener(): void
    {
        $task = $this->task();
        $first = new TaskRunFile(__FILE__);
        $second = new TaskRunFile(__DIR__ . '/AbstractBatchProcessorHoldsOutputTest.php');
        $batch = new BatchContext([$first, $second]);
        $listener = $this->createMock(BatchProgressListener::class);
        $reports = [];
        $listener->expects($this->exactly(4))->method('onFileTransferProgress')
            ->willReturnCallback(static function (string $path, int $done, int $total, string $label) use (&$reports): void {
                $reports[] = [$path, $done, $total, $label];
            });
        $batch->setProgressListener($listener);

        $task->processBatch($batch);

        self::assertSame([
            [$first->getRealPath(), 12, 100, 'trash'],
            [$first->getRealPath(), 24, 100, 'move-task'],
            [$second->getRealPath(), 12, 100, 'trash'],
            [$second->getRealPath(), 24, 100, 'move-task'],
        ], $reports);
    }

    public function testEachProcessedItemIsAnnouncedAsStartedWithItsMediaFileId(): void
    {
        $first = new TaskRunFile(__FILE__);
        $first->setDbIdentityResolver(static fn(): array => ['media_file_id' => 41]);
        $unknown = new TaskRunFile(__DIR__ . '/AbstractBatchProcessorHoldsOutputTest.php');
        $batch = new BatchContext([$first, $unknown]);
        $listener = $this->createMock(BatchProgressListener::class);
        $listener->expects($this->once())->method('onItemStarted')->with(41, $first->getRealPath());
        $batch->setProgressListener($listener);

        $this->task()->processBatch($batch);
    }

    public function testABatchWithoutALiveListenerStillAttachesACallback(): void
    {
        $item = new TaskRunFile(__FILE__);

        $this->task()->processBatch(new BatchContext([$item]));

        self::assertNotNull($item->getTransferProgressCallback());
    }

    public function testDirectInvocationNeedsNeitherABatchNorAListener(): void
    {
        $item = new TaskRunFile(__FILE__);
        self::assertNull($item->getTransferProgressCallback());
        $task = $this->task();
        $callback = $task->options($item)->progressCallback();
        self::assertNotNull($callback);
        $callback(12, 100);

        self::assertTrue($task->processItem($item)->isSuccess());
    }

    private function task(): TransferProgressFixtureTask
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
        $config->method('settingInt')->willReturn(0);

        return new TransferProgressFixtureTask($config, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class));
    }
}

/** Exercises both transfer adapters while the batch owns the listener. */
#[Task(key: 'fixture-transfer-progress', label: 'Transfer progress', writesFiles: true, mutatesFiles: false)]
final class TransferProgressFixtureTask extends AbstractBatchProcessor
{
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $callback = $taskRunFile->getTransferProgressCallback();
        if ($callback !== null) {
            $callback('trash', 12, 100);
        }
        $progress = $this->options($taskRunFile)->progressCallback();
        if ($progress !== null) {
            $progress(24, 100);
        }

        return Result::successWithObject(ProcessOutcome::evaluated());
    }

    public function options(TaskRunFile $item): TransferOptions
    {
        return $this->transferOptions('move-task', $item->getRealPath(), preserveMtime: true);
    }
}
