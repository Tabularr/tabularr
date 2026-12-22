<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Fix;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Metadata\Analyzers\MediaInfoAnalyzer;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\User\Fix\RebuildFrameCountMetadata;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * RebuildFrameCountMetadata rebuilds a video whose frame-count metadata MediaInfo reports as null,
 * then verifies the rebuilt file actually has one before claiming success. The task has
 * no options. The decision is entirely {@see MediaInfoAnalyzer::hasFrameCount()}. So what
 * is pinned here is the three outcomes: a file that already has a frame count is a real
 * no-op, a successful mkvmerge rebuild emits a `changed` ProcessOutcome, and a rebuild that
 * does not restore the frame count is a command failure rather than a false change claim.
 */
final class RebuildFrameCountMetadataTest extends TestCase
{
    /** @var MediaInfoService&Stub */
    private MediaInfoService $mediainfoService;
    /** @var MediaInfoAnalyzer&Stub */
    private MediaInfoAnalyzer $analyzer;
    /** @var MkvMergeProcessor&MockObject */
    private MkvMergeProcessor $mkvMergeProcessor;

    protected function setUp(): void
    {
        $this->mediainfoService = self::createStub(MediaInfoService::class);
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject(new MediaInfoRecord(), 'ok'));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')
            ->willReturn(Result::successWithObject(new MediaInfoRecord(), 'ok'));

        $this->analyzer = self::createStub(MediaInfoAnalyzer::class);
        $this->mkvMergeProcessor = $this->createMock(MkvMergeProcessor::class);
    }

    /** @return Result<mixed> */
    private function process(bool $dryRun = false, string $path = '/library/Show/S01E01.mkv', ?TaskRunFileFactory $factory = null): Result
    {
        $taskRunFileFactory = self::createStub(TaskRunFileFactory::class);
        $taskRunFileFactory->method('createTaskRunFile')->willReturn(new TaskRunFile('/tmp/out.tmp.mkv'));

        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('isDryRun')->willReturn($dryRun);
        $runOptions->method('isIgnoreErrors')->willReturn(false);
        $runOptions->method('getDelaySeconds')->willReturn(0);

        $task = new RebuildFrameCountMetadata(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->mediainfoService,
            $this->mkvMergeProcessor,
            $this->analyzer,
            $factory ?? $taskRunFileFactory,
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
        );

        return $task->processItem(new TaskRunFile($path));
    }

    /** mkvmerge writes only Matroska, so repairing an MP4 here would convert it. */
    public function testAnMp4IsSkippedBeforeAnythingIsProbedOrRemuxed(): void
    {
        $this->analyzer->method('hasFrameCount')->willReturn(Result::successWithBool(false));
        $this->mkvMergeProcessor->expects($this->never())->method('remux');
        $this->mkvMergeProcessor->expects($this->never())->method('finalize');

        foreach ([false, true] as $dryRun) {
            $result = $this->process($dryRun, '/library/Show/S01E01.mp4');

            self::assertTrue($result->isSuccess());
            $outcome = $result->getValue();
            self::assertInstanceOf(ProcessOutcome::class, $outcome);
            self::assertTrue($outcome->isSkipped());
            self::assertStringContainsString('MKV files only', $result->getMessage());
        }
    }

    public function testAFileThatAlreadyHasAFrameCountIsARealNoOp(): void
    {
        $this->analyzer->method('hasFrameCount')->willReturn(Result::successWithBool(true));
        $this->mkvMergeProcessor->expects($this->never())->method('remux');

        $result = $this->process();

        self::assertTrue(self::unchanged($result));
        self::assertFalse($result->isDryRunNoOp(), 'a file with a frame count is a real no-op');
    }

    /**
 * The frame count is null (rebuild needed), the post-remux read reports one present, and
 * finalize succeeds. The run emits a `changed` outcome.
 */
    public function testASuccessfulRemuxEmitsAChangedOutcome(): void
    {
        $this->analyzer->method('hasFrameCount')->willReturnOnConsecutiveCalls(
            Result::successWithBool(false),
            Result::successWithBool(true),
        );
        $this->mkvMergeProcessor->expects($this->once())->method('remux')
            ->willReturn(Result::success());
        $this->mkvMergeProcessor->method('getTempFile')->willReturn('/tmp/out.tmp.mkv');
        $this->mkvMergeProcessor->expects($this->once())->method('finalize')
            ->willReturn(Result::success());

        $result = $this->process();

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed, 'a rebuilt file must report changed');
        self::assertTrue($outcome->needsUpdate, 'a changed file asks the media managers and servers to rescan');
        self::assertTrue($outcome->isEvaluated());
    }

    /**
 * A dry-run test proves the task stops EARLY; it can never prove the opposite
 * direction. That a real run hands the processor this run's options. These
 * processors are container singletons that one worker reuses for every job it
 * drains, so a missing setIsDryRun() does not default to "off": it keeps whatever
 * the PREVIOUS file's task left there. Each of these lines could be deleted with
 * the whole suite green until this test existed.
 *
 * setFinalize(false) is the task's own decision, not a run option. The rebuilt
 * file is staged and only installed once the verification read has passed.
 */
    public function testTheRunOptionsAndTheStagingDecisionReachTheProcessor(): void
    {
        $this->analyzer->method('hasFrameCount')->willReturnOnConsecutiveCalls(
            Result::successWithBool(false),
            Result::successWithBool(true),
        );
        $this->mkvMergeProcessor->method('remux')->willReturn(Result::success());
        $this->mkvMergeProcessor->method('getTempFile')->willReturn('/tmp/out.tmp.mkv');
        $this->mkvMergeProcessor->method('finalize')->willReturn(Result::success());

        $this->mkvMergeProcessor->expects($this->once())->method('setIsDryRun')->with(false);
        $this->mkvMergeProcessor->expects($this->once())->method('setIsIgnoreErrors')->with(true);
        $this->mkvMergeProcessor->expects($this->once())->method('setFinalize')->with(false);

        $taskRunFileFactory = self::createStub(TaskRunFileFactory::class);
        $taskRunFileFactory->method('createTaskRunFile')->willReturn(new TaskRunFile('/tmp/out.tmp.mkv'));

        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn(false);
        $masterOptions->method('isIgnoreErrors')->willReturn(true);
        $masterOptions->method('getDelaySeconds')->willReturn(7);

        $task = new RebuildFrameCountMetadata(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->mediainfoService,
            $this->mkvMergeProcessor,
            $this->analyzer,
            $taskRunFileFactory,
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
        );

        self::assertTrue($task->processItem(new TaskRunFile('/library/Show/S01E01.mkv'))->isSuccess());
    }

    /**
 * If the rebuilt file still has no frame count, the task must NOT claim a change: it is a
 * command failure and finalize never runs.
 */
    public function testARemuxThatDoesNotRestoreTheFrameCountIsFailure(): void
    {
        $this->analyzer->method('hasFrameCount')->willReturn(Result::successWithBool(false));
        $this->mkvMergeProcessor->method('remux')->willReturn(Result::success());
        $this->mkvMergeProcessor->method('getTempFile')->willReturn('/tmp/out.tmp.mkv');
        $this->mkvMergeProcessor->expects($this->never())->method('finalize');

        self::assertTrue($this->process()->isFailure());
    }

    /** A dry run predicts a change without touching the file. */
    public function testDryRunStopsBeforeTheRemux(): void
    {
        $this->analyzer->method('hasFrameCount')->willReturn(Result::successWithBool(false));
        $this->mkvMergeProcessor->expects($this->never())->method('remux');

        self::assertTrue(self::wouldChange($this->process(dryRun: true)));
    }

    public function testUppercaseMatroskaIsRebuiltRatherThanSkipped(): void
    {
        $this->analyzer->method('hasFrameCount')->willReturnOnConsecutiveCalls(Result::successWithBool(false), Result::successWithBool(true));
        $this->mkvMergeProcessor->expects(self::once())->method('remux')->willReturn(Result::success());
        $this->mkvMergeProcessor->method('getTempFile')->willReturn('/tmp/output.mkv');
        $this->mkvMergeProcessor->expects(self::once())->method('finalize')->willReturn(Result::success());
        $result = $this->process(path: '/library/Episode.MKV');
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([true, false], [$outcome->changed, $outcome->isSkipped()]);
    }

    /** @return iterable<string, array{string, string, bool, bool, bool, bool}> */
    public static function reportCases(): iterable
    {
        yield 'unchanged' => ['unchanged', 'The file already records its frame count', false, false, false, false];
        yield 'dry run' => ['dry run', 'Would rebuild the frame count', false, false, true, false];
        yield 'changed' => ['changed', 'Rebuilt the frame count', false, true, false, false];
        yield 'skip' => ['skip', 'This task repairs MKV files only. Convert this video to MKV first', false, false, false, true];
        yield 'source' => ['source', 'Could not read the MediaInfo', true, false, false, false];
        yield 'check' => ['check', 'Could not read the frame count', true, false, false, false];
        yield 'remux' => ['remux', 'Could not remux the file', true, false, false, false];
        yield 'dependency' => ['dependency', 'Could not read the output file', true, false, false, false];
        yield 'output' => ['output', 'Could not read the output file', true, false, false, false];
        yield 'output check' => ['output check', 'Could not read the frame count', true, false, false, false];
        yield 'validation' => ['validation', 'The output still has no frame count', true, false, false, false];
        yield 'install' => ['install', 'Could not install the fixed file', true, false, false, false];
    }

    /** Every frame-count verdict names the repair, refusal or fixed failure cause. */
    #[DataProvider('reportCases')]
    public function testEachResultCarriesItsReport(string $stage, string $summary, bool $failed, bool $changed, bool $wouldChange, bool $skipped): void
    {
        $this->mediainfoService = self::createStub(MediaInfoService::class);
        $tool = Result::commandFailure('tool said /library/broken.mkv');
        self::assertTrue($tool->isFailure());
        $record = new MediaInfoRecord(general: new \App\MediaInfo\Models\MediaInfoGeneral(frameCount: 12345));
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')->willReturn($stage === 'source' ? $tool : Result::successWithObject($record));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')->willReturn($stage === 'output' ? $tool : Result::successWithObject($record));
        $this->analyzer->method('hasFrameCount')->willReturnOnConsecutiveCalls(
            $stage === 'check' ? $tool : Result::successWithBool($stage === 'unchanged'),
            $stage === 'output check' ? $tool : Result::successWithBool($stage !== 'validation'),
        );
        $this->mkvMergeProcessor->expects(in_array($stage, ['unchanged', 'dry run', 'skip', 'source', 'check'], true) ? self::never() : self::once())->method('remux')->willReturn($stage === 'remux' ? $tool : Result::success());
        $this->mkvMergeProcessor->method('getTempFile')->willReturn('/tmp/output.mkv');
        $this->mkvMergeProcessor->method('finalize')->willReturn($stage === 'install' ? $tool : Result::success());
        $factory = self::createStub(TaskRunFileFactory::class);
        if ($stage === 'dependency') {
            $factory->method('createTaskRunFile')->willThrowException(new \DI\DependencyException('tool said /library/broken.mkv'));
        } else {
            $factory->method('createTaskRunFile')->willReturn(new TaskRunFile('/tmp/output.mkv'));
        }
        $result = $this->process(dryRun: $wouldChange, path: $skipped ? '/library/Episode.mp4' : '/library/Episode.mkv', factory: $factory);

        if ($failed) {
            self::assertTrue($result->isFailure());
            $report = FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString('/library/', $report->summary);
            self::assertStringNotContainsString('tool said', $report->summary);
            if ($stage !== 'validation') {
                self::assertStringContainsString('tool said', implode("\n", array_column($report->details, 'text')));
            }
            return;
        }
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFalse($result->isDryRunNoOp());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([$skipped ? ItemResolution::Skipped : ItemResolution::Evaluated, $changed, $wouldChange], [$outcome->resolution, $outcome->changed, $outcome->wouldChange]);
        self::assertSame($summary, $outcome->report?->summary);
        self::assertSame([], array_values(array_filter($outcome->report->details, static fn($detail): bool => $detail->kind === 'tags')));

        if ($changed) {
            self::assertSame([], array_column($outcome->report->details, 'text'), 'A plain count of the frames is no news.');
        }
    }

    /** @param Result<mixed> $result */
    private static function unchanged(Result $result): bool
    {
        return $result->isSuccess()
            && $result->getValue() instanceof \App\Tasks\Batch\Results\ProcessOutcome
            && $result->getValue()->isEvaluated()
            && !$result->getValue()->hasEffect();
    }

    /** @param Result<mixed> $result */
    private static function wouldChange(Result $result): bool
    {
        return $result->isSuccess()
            && $result->getValue() instanceof \App\Tasks\Batch\Results\ProcessOutcome
            && $result->getValue()->isEvaluated()
            && !$result->getValue()->changed
            && $result->getValue()->wouldChange;
    }

}
