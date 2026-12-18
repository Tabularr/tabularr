<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Contracts\Task;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * A file that changed or would change logs its report as one info line, and the
 * processor's own success message drops to verbose. Every other result keeps its level.
 */
final class AbstractBatchProcessorReportLineTest extends TestCase
{
    public function testAChangedFileLogsItsReportAndDemotesTheSuccessMessage(): void
    {
        $logger = $this->runWith(Result::successWithObject(
            (new ProcessOutcomeBuilder())->markChanged()->report(
                FileReport::summary('Removed 2 audio tracks')->withDetail(FileReportDetail::tags('Removed', [['text' => 'French'], ['text' => 'German']], FileReportTagTone::Removed)),
            )->build(),
            'Remuxing complete.',
        ));

        self::assertSame(['Removed 2 audio tracks (French, German)'], $logger->messagesAt(LogLevel::Info));
        self::assertSame(['Remuxing complete.'], $logger->messagesAt(LogLevel::Verbose));
    }

    public function testADryRunLogsTheWouldChangeReport(): void
    {
        $logger = $this->runWith(Result::successWithObject(
            (new ProcessOutcomeBuilder())->markWouldChange()->report(FileReport::summary('Would remove 1 audio track'))->build(),
            'Would remove audio tracks.',
        ));

        self::assertSame(['Would remove 1 audio track'], $logger->messagesAt(LogLevel::Info));
    }

    public function testAnUnchangedFileLogsNothingAtInfo(): void
    {
        $logger = $this->runWith(Result::successWithObject(ProcessOutcome::evaluated(), 'Nothing to remove.', LogLevel::Verbose));

        self::assertSame([], $logger->messagesAt(LogLevel::Info));
    }

    /**
     * The log names a track's format as the media table does while that setting is on, TrueHD for
     * MediaInfo's "MLP FBA", both in a changed file's report line and in a skip's message, because
     * the log is written once and reads as the task monitor does.
     */
    public function testTheLogNamesFormatsAsTheMediaTableDoes(): void
    {
        $report = FileReport::summary('Added 1 stereo AAC track')
            ->withDetail(FileReportDetail::text('Tabularr is unsure of the main track, because English, Audio 1, MLP FBA came first.')->withFormats([['kind' => 'audio', 'format' => 'MLP FBA']]));
        $left = FileReport::summary('Left 1 track as it is')
            ->withDetail(FileReportDetail::text('Left English, Audio 2, MLP FBA as it is.')->withFormats([['kind' => 'audio', 'format' => 'MLP FBA']]));

        $changed = $this->runWith(Result::successWithObject((new ProcessOutcomeBuilder())->markChanged()->report($report)->build(), 'Added.'), friendlyLabels: true);
        $skipped = $this->runWith(ItemResult::skipped($left), friendlyLabels: true);
        $raw = $this->runWith(ItemResult::skipped($left), friendlyLabels: false);

        self::assertSame(['Added 1 stereo AAC track (Tabularr is unsure of the main track, because English, Audio 1, TrueHD came first.)'], $changed->messagesAt(LogLevel::Info));
        self::assertSame(['Skipped: Left 1 track as it is (Left English, Audio 2, TrueHD as it is.).'], $skipped->messagesAt(LogLevel::Info));
        self::assertSame(['Skipped: Left 1 track as it is (Left English, Audio 2, MLP FBA as it is.).'], $raw->messagesAt(LogLevel::Info));
    }

    public function testAChangeWithoutAReportKeepsTheProcessorMessage(): void
    {
        $logger = $this->runWith(Result::successWithObject((new ProcessOutcomeBuilder())->markChanged()->build(), 'Moved a.mkv to b.mkv'));

        self::assertSame(['Moved a.mkv to b.mkv'], $logger->messagesAt(LogLevel::Info));
    }

    /** @param Result<ProcessOutcome> $result */
    private function runWith(Result $result, bool $friendlyLabels = false): SpyLogger
    {
        $logger = new SpyLogger();
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnCallback(static fn(string $key): bool => $key === 'ui.mediainfo_friendly_labels' && $friendlyLabels);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $task = new ReportingFixtureTask($config, $logger, new ResultHandler($logger));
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

        return $logger;
    }
}

#[Task(key: 'fixture-reporting', label: 'Reporting', writesFiles: false, mutatesFiles: false)]
final class ReportingFixtureTask extends AbstractBatchProcessor
{
    /** @var Result<ProcessOutcome>|null */
    public ?Result $result = null;

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        return $this->result ?? Result::noOp();
    }
}
