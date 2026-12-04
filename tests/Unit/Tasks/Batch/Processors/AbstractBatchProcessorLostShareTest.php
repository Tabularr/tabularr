<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\TransferFailure;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\Task;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * A file whose copy failed because a share stopped answering, or whose move the read-only
 * attribute refused, fails with a report that says so, and that tells the person what to do,
 * wherever the copy's failure sits in the cause chain.
 */
final class AbstractBatchProcessorLostShareTest extends TestCase
{
    private const string SENTENCE = 'The share that holds /mnt/share/Show stopped answering during the copy, so the file was not copied there, and the original is untouched. Check that the server of the share is on and that the computer Tabularr runs on can reach it, then run the task again, which removes the partial copy and copies the file again.';

    private const string TECHNICAL = 'move-task: failed to copy /lib/Show/a.mkv to /mnt/share/Show/a.mkv after 3 attempts: could not open /mnt/share/Show/.tmp/a.mkv.1a2b3c4d for writing (fopen(/mnt/share/Show/.tmp/a.mkv.1a2b3c4d): Failed to open stream: Host is down). The original is untouched.';

    public function testAWrappedLostShareFailsTheFileWithItsSentence(): void
    {
        $lost = Result::fileSystemFailure(self::SENTENCE . "\n" . self::TECHNICAL)->withFailureReason(TransferFailure::ShareStoppedAnswering);

        $outcome = $this->outcomeOf(Result::fileSystemFailure('Could not move the file')->withCause($lost));

        self::assertTrue($outcome->isFailed());
        self::assertSame('The share stopped answering', $outcome->report?->summary);
        self::assertSame([FileReportDetail::TEXT, FileReportDetail::OUTPUT], array_map(static fn(FileReportDetail $detail): string => $detail->kind, $outcome->report->details));
        self::assertSame(self::SENTENCE, $outcome->report->details[0]->text);
        self::assertSame(self::TECHNICAL, $outcome->report->details[1]->text);
    }

    /** A move refused because of the read-only attribute fails with a summary that names it, and the sentence that says how to clear it. */
    public function testAMoveRefusedForTheReadOnlyAttributeFailsTheFileWithItsSentence(): void
    {
        $sentence = 'C:/Movies/a.mkv has the read-only attribute, and Windows does not let Tabularr delete such a file after it copies it to another drive, so nothing was copied.';
        $refused = Result::fileSystemFailure($sentence)->withFailureReason(TransferFailure::ReadOnlyAttribute);

        $outcome = $this->outcomeOf(Result::fileSystemFailure('Could not move the file')->withCause($refused));

        self::assertTrue($outcome->isFailed());
        self::assertSame('The file has the read-only attribute', $outcome->report?->summary);
        self::assertSame([FileReportDetail::TEXT], array_map(static fn(FileReportDetail $detail): string => $detail->kind, $outcome->report->details));
        self::assertSame($sentence, $outcome->report->details[0]->text);
    }

    public function testAnotherFailureKeepsItsOwnSummary(): void
    {
        $outcome = $this->outcomeOf(Result::fileSystemFailure('Could not move the file')->withCause(Result::fileSystemFailure('No space left on device')));

        self::assertTrue($outcome->isFailed());
        self::assertSame('Could not move the file', $outcome->report?->summary);
    }

    /** @param Result<ProcessOutcome> $result */
    private function outcomeOf(Result $result): ProcessOutcome
    {
        $logger = new SpyLogger();
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
        $task = new LostShareFixtureTask($config, $logger, new ResultHandler($logger));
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

#[Task(key: 'fixture-lost-share', label: 'Lost share', writesFiles: false, mutatesFiles: false)]
final class LostShareFixtureTask extends AbstractBatchProcessor
{
    /** @var Result<ProcessOutcome>|null */
    public ?Result $result = null;

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        return $this->result ?? Result::noOp();
    }
}
