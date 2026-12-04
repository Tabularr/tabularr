<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\LongNameFailure;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\Task;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * A failure whose cause chain holds a refused long name skips the file with the refusal as
 * its reason, because the name was refused before any tool ran. Any other failure fails.
 */
final class AbstractBatchProcessorLongNameRefusalTest extends TestCase
{
    public function testAWrappedLongNameRefusalSkipsTheFileWithTheRefusal(): void
    {
        $refusal = Result::fileSystemFailure('The name a.mkv cannot be written. See Settings → File Naming → Long Name Handling.')
            ->withFailureReason(LongNameFailure::Refused);

        $outcome = $this->outcomeOf(Result::commandFailure('Could not remux the file')->withCause($refusal));

        self::assertTrue($outcome->isSkipped());
        self::assertSame(LongNameFailure::SUMMARY, $outcome->report?->summary);
        self::assertSame($refusal->getMessage(), $outcome->report->details[0]->text);
    }

    public function testAnyOtherFailureFailsTheFile(): void
    {
        $outcome = $this->outcomeOf(Result::commandFailure('Could not remux the file')->withCause(Result::fileSystemFailure('Disk full')));

        self::assertFalse($outcome->isSkipped());
        self::assertSame('Could not remux the file', $outcome->report?->summary);
    }

    /** @param Result<ProcessOutcome> $result */
    private function outcomeOf(Result $result): ProcessOutcome
    {
        $logger = new SpyLogger();
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
        $task = new LongNameRefusalFixtureTask($config, $logger, new ResultHandler($logger));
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

#[Task(key: 'fixture-long-name-refusal', label: 'Long name refusal', writesFiles: false, mutatesFiles: false)]
final class LongNameRefusalFixtureTask extends AbstractBatchProcessor
{
    /** @var Result<ProcessOutcome>|null */
    public ?Result $result = null;

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        return $this->result ?? Result::noOp();
    }
}
