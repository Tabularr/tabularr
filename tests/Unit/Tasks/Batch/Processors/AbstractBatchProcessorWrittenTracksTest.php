<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Embedding\WrittenSubtitleTrack;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SubtitleOutput;
use App\Tasks\Contracts\Task;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * Every task that writes subtitle tracks through the shared mux reports them, because the engine
 * puts the tracks the mux recorded on the file into the report the task returns, so no task names
 * its outputs itself.
 */
final class AbstractBatchProcessorWrittenTracksTest extends TestCase
{
    public function testTheTracksAMuxRecordedOnTheFileReachTheStoredReport(): void
    {
        $outcome = $this->runWith(ProcessOutcome::changed()->withReport(FileReport::summary('Cleaned 1 subtitle track')));

        self::assertEquals([new SubtitleOutput(1, 'Subtitle 2, English', 1, 'srt', 'srt', true)], $outcome?->report?->subtitleOutputs);
    }

    public function testAFileTheRunLeftListsNoTrack(): void
    {
        $outcome = $this->runWith(ProcessOutcome::evaluated()->withReport(FileReport::summary('Nothing to clean')));

        self::assertSame([], $outcome?->report?->subtitleOutputs);
    }

    private function runWith(ProcessOutcome $returned): ?ProcessOutcome
    {
        $logger = new SpyLogger();
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
        $task = new WritingTracksFixtureTask($config, $logger, new ResultHandler($logger));
        $task->outcome = $returned;

        $taskRunFile = new TaskRunFile(__FILE__);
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

        return $outcomes[spl_object_id($taskRunFile)] ?? null;
    }
}

#[Task(key: 'fixture-writing-tracks', label: 'Writing Tracks', writesFiles: false, mutatesFiles: false)]
final class WritingTracksFixtureTask extends AbstractBatchProcessor
{
    public ?ProcessOutcome $outcome = null;

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        // What a rewrite of the second subtitle track records on the video.
        $taskRunFile->addWrittenSubtitleTracks([new WrittenSubtitleTrack(1, 'English', 'srt', 1, 'srt', true)]);

        return Result::successWithObject($this->outcome ?? ProcessOutcome::evaluated());
    }
}
