<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Convert;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Libraries\LibraryRepository;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Extraction\ExtractionPlacementService;
use App\Tasks\Extraction\ExtractionRequest;
use App\Tasks\Extraction\TrackExtractionProcessor;
use App\Tasks\User\Convert\ExtractVideo;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;

/** Checks video admission and chapter options at the task boundary. */
final class ExtractVideoTest extends TestCase
{
    public function testReadingHiddenFilesRefusesBlankDestinationBeforeProcessing(): void
    {
        $task = $this->task(false, new TaskRunOptions(), self::createStub(TrackExtractionProcessor::class));
        self::assertTrue($task->prepareDiscovery()->isFailure());
        self::assertTrue($task->processItem(new TaskRunFile('Movie.mkv'))->isFailure());
    }

    public function testVideoIsHiddenBesideSourceAndChaptersCanBeDisabled(): void
    {
        $options = new TaskRunOptions();
        $options->initialize(['chapters' => false]);
        $processor = self::createMock(TrackExtractionProcessor::class);
        $processor->expects(self::once())->method('process')->willReturnCallback(static function (TaskRunFile $item, ExtractionRequest $request): Result {
            self::assertTrue($request->video);
            self::assertTrue($request->placement->hidden);
            self::assertFalse($request->chapters);
            return Result::successWithObject(ProcessOutcome::evaluated());
        });
        $task = $this->task(true, $options, $processor);
        self::assertTrue($task->prepareDiscovery()->isSuccess());
        self::assertTrue($task->processItem(new TaskRunFile('Movie.mkv'))->isSuccess());
    }

    private function task(bool $skipHidden, TaskRunOptions $options, TrackExtractionProcessor $processor): ExtractVideo
    {
        $run = self::createStub(RunOptions::class);
        $run->method('isSkipHidden')->willReturn($skipHidden);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($run);
        $handler = self::createStub(ResultHandler::class);
        $logger = self::createStub(LoggerInterface::class);
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray([]));
        return new ExtractVideo($config, $logger, $handler, $options, new ExtractionPlacementService(new LibraryPathGuard($libraries, $logger, $handler), FixedWritePolicy::readAndWrite(), $handler), $processor);
    }

    /** The task preserves the shared processor's report for every result type. */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportCases')]
    public function testEachResultCarriesItsReport(string $mode): void
    {
        $summary = match ($mode) {
            'unchanged' => 'The file has no video track',
            'changed' => 'Extracted video',
            'dry' => 'Would extract video',
            'skip' => 'Already extracted',
            default => 'Could not extract the tracks',
        };
        $report = \App\Tasks\Batch\Results\FileReport::summary($summary);
        if (in_array($mode, ['changed', 'dry', 'skip'], true)) {
            $report = $report->withDetail(\App\Tasks\Batch\Results\FileReportDetail::tags(
                $mode === 'skip' ? 'Kept' : ($mode === 'dry' ? 'Would extract' : 'Outputs'),
                [['text' => 'Track 1', 'title' => 'Movie.mka']],
                $mode === 'skip' ? \App\Tasks\Batch\Results\FileReportTagTone::Kept : \App\Tasks\Batch\Results\FileReportTagTone::Added,
            ));
        }
        $outcome = match ($mode) {
            'changed' => ProcessOutcome::changed(), 'dry' => ProcessOutcome::wouldChange(),
            'skip' => ProcessOutcome::skipped(), default => ProcessOutcome::evaluated(),
        };
        $expected = $mode === 'failure'
            ? Result::commandFailure($summary)->withCause(Result::commandFailure('/tool/failed'))
            : Result::successWithObject($outcome->withReport($report));
        $processor = self::createMock(TrackExtractionProcessor::class);
        $processor->expects(self::once())->method('process')->willReturn($expected);
        $options = new TaskRunOptions();
        $task = $this->task(true, $options, $processor);
        self::assertTrue($task->prepareDiscovery()->isSuccess());
        $result = $task->processItem(new TaskRunFile('Movie.mkv'));
        self::assertSame($expected, $result);
        if ($mode === 'failure') {
            $failure = \App\Tasks\Batch\Results\FileReport::failure($result);
            self::assertSame($summary, $failure->summary);
            self::assertStringNotContainsString('/tool', $failure->summary);
            self::assertNotEmpty($failure->details);
            return;
        }
        self::assertTrue($result->isSuccess());
        $actual = $result->getValue();
        self::assertSame(
            [$mode === 'skip', $mode === 'changed', $mode === 'dry', false],
            [$actual->isSkipped(), $actual->changed, $actual->wouldChange, $actual->matched],
        );
        self::assertSame($report, $actual->report);
    }

    /** @return iterable<string, array{string}> */
    public static function reportCases(): iterable
    {
        foreach (['unchanged', 'changed', 'dry', 'skip', 'failure'] as $mode) {
            yield $mode => [$mode];
        }
    }

}
