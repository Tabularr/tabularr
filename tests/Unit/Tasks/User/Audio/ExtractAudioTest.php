<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Audio;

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
use App\Tasks\Extraction\ExtractionRunLedger;
use App\Tasks\Extraction\TrackExtractionProcessor;
use App\Tasks\User\Audio\ExtractAudio;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;

/** Confirms a reused task reads the current job's extraction choices. */
final class ExtractAudioTest extends TestCase
{
    public function testOptionsAreReadAgainForTheNextJobAndCleanupIsDelegated(): void
    {
        $run = self::createStub(RunOptions::class);
        $run->method('isSkipHidden')->willReturn(true);
        $run->method('isDryRun')->willReturn(true);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($run);
        $handler = self::createStub(ResultHandler::class);
        $logger = self::createStub(LoggerInterface::class);
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray([]));
        $placement = new ExtractionPlacementService(new LibraryPathGuard($libraries, $logger, $handler), FixedWritePolicy::readAndWrite(), $handler);
        $options = new TaskRunOptions();
        $processor = self::createMock(TrackExtractionProcessor::class);
        $requests = [];
        $ledgers = [];
        $processor->expects(self::exactly(2))->method('process')->willReturnCallback(static function (TaskRunFile $item, ExtractionRequest $request, ExtractionRunLedger $ledger, bool $dryRun) use (&$requests, &$ledgers): Result {
            self::assertTrue($dryRun);
            $requests[] = $request;
            $ledgers[] = $ledger;
            return Result::successWithObject(ProcessOutcome::evaluated());
        });
        $item = new TaskRunFile('Movie.mkv');
        $processor->expects(self::once())->method('cleanup')->with($item);
        $task = new ExtractAudio($config, $logger, $handler, $options, $placement, $processor);
        $options->initialize(['languages' => 'ENG', 'audio_codecs' => ['AAC'], 'commentary_tracks' => true]);
        self::assertTrue($task->prepareDiscovery()->isSuccess());
        self::assertTrue($task->processItem($item)->isSuccess());
        $options->initialize(['hidden_files' => true, 'overwrite_existing' => true]);
        self::assertTrue($task->prepareDiscovery()->isSuccess());
        self::assertTrue($task->processItem($item)->isSuccess());
        self::assertSame(['eng'], $requests[0]->languages);
        self::assertSame(['aac'], $requests[0]->codecs);
        self::assertTrue($requests[0]->commentary);
        self::assertFalse($requests[0]->placement->hidden, 'The audio files are visible unless an option hides them.');
        self::assertSame(['en', 'enm'], $requests[1]->languages, 'A job that names no languages extracts English, the default.');
        self::assertSame([], $requests[1]->codecs);
        self::assertFalse($requests[1]->commentary);
        self::assertTrue($requests[1]->placement->hidden);
        self::assertTrue($requests[1]->overwrite);
        self::assertNotSame($ledgers[0], $ledgers[1], 'Each run starts with no claimed output names.');
        $task->processItemCleanup($item);
    }

    /** The task preserves the shared processor's report for every result type. */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportCases')]
    public function testEachResultCarriesItsReport(string $mode): void
    {
        $summary = match ($mode) {
            'unchanged' => 'No audio tracks match the extraction filters',
            'changed' => 'Extracted 1 audio track',
            'dry' => 'Would extract 1 audio track',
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
        $run = self::createStub(RunOptions::class);
        $run->method('isSkipHidden')->willReturn(true);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($run);
        $handler = self::createStub(ResultHandler::class);
        $logger = self::createStub(LoggerInterface::class);
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray([]));
        $placement = new ExtractionPlacementService(new LibraryPathGuard($libraries, $logger, $handler), FixedWritePolicy::readAndWrite(), $handler);
        $task = new ExtractAudio($config, $logger, $handler, $options, $placement, $processor);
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
