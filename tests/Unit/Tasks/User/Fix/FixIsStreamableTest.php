<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Fix;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Contracts\RemuxProcessorInterface;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Utils\RemuxProcessorResolver;
use App\Tasks\Batch\Models\FileSource;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\User\Fix\FixIsStreamable;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * FixIsStreamable remuxes a file whose MediaInfo `IsStreamable` flag is not true, then
 * verifies the rebuilt file reads back as streamable before claiming success. The task has
 * no options. The decision is the general track's `isStreamable` flag. So what is pinned
 * here is: a streamable file is a real no-op; a successful remux emits a `changed` outcome
 * that ALSO carries `needsUpdate` (the rebuild replaces the file, so the media identity must
 * be refreshed downstream); a remux that does not make the file streamable is a failure.
 *
 * `isStreamable()` only returns true when `general->isStreamable === true`, so a null general
 * or a false flag both mean "not streamable". The branch that sends the file to the remux.
 */
#[AllowMockObjectsWithoutExpectations]
final class FixIsStreamableTest extends TestCase
{
    /** @var (MediaInfoService&Stub)|(MediaInfoService&MockObject) */
    private MediaInfoService $mediainfoService;
    /** @var RemuxProcessorResolver&MockObject */
    private RemuxProcessorResolver $remuxResolver;

    protected function setUp(): void
    {
        $this->mediainfoService = self::createStub(MediaInfoService::class);
        $this->remuxResolver = $this->createMock(RemuxProcessorResolver::class);
    }

    private function record(?bool $isStreamable): MediaInfoRecord
    {
        return new MediaInfoRecord(general: new MediaInfoGeneral(isStreamable: $isStreamable));
    }

    /** @return Result<mixed> */
    private function process(bool $dryRun = false, string $path = '/library/Show/S01E01.mkv'): Result
    {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        // Not QUERY, so the task does its own streamability filtering rather than trusting
        // the search query to have pre-selected only non-streamable files.
        $runOptions->method('getFileSource')->willReturn(FileSource::DISK);
        $runOptions->method('isDryRun')->willReturn($dryRun);
        $runOptions->method('isIgnoreErrors')->willReturn(false);
        $runOptions->method('getDelaySeconds')->willReturn(0);

        $task = new FixIsStreamable(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->mediainfoService,
            $this->remuxResolver,
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
        );

        return $task->processItem(new TaskRunFile($path));
    }

    /**
     * An Automatic run a person started uses the task's query default, whose SQL selected only
     * non-streamable files, so the task goes straight to the remux without reading MediaInfo.
     */
    public function testTheQueryDefaultTrustsTheSqlPrefilter(): void
    {
        $mediainfo = $this->createMock(MediaInfoService::class);
        $mediainfo->expects($this->never())->method('getMediaInfo');

        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('getFileSource')->willReturn('automatic');
        $runOptions->method('isStartedByPersonOrSchedule')->willReturn(true);
        $runOptions->method('isDryRun')->willReturn(true);

        $task = new FixIsStreamable(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $mediainfo,
            $this->remuxResolver,
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
        );

        $outcome = $task->processItem(new TaskRunFile('/library/Show/S01E01.mkv'))->getValue();

        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->wouldChange);
    }

    public function testAStreamableFileIsARealNoOp(): void
    {
        $this->mediainfoService->method('getMediaInfo')
            ->willReturn(Result::successWithObject($this->record(true), 'ok'));
        $this->remuxResolver->expects($this->never())->method('resolvePrimaryProcessor');

        $result = $this->process();

        self::assertTrue(self::unchanged($result));
        self::assertFalse($result->isDryRunNoOp(), 'a streamable file is a real no-op');
    }

    /**
 * A non-streamable file remuxed successfully. The temp file reads back streamable and
 * finalize succeeds. Emits a changed outcome that also flags needsUpdate.
 */
    public function testASuccessfulRemuxEmitsChangedAndNeedsUpdate(): void
    {
        // Original: not streamable. Temp after remux: streamable.
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject($this->record(false), 'ok'));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')->willReturn(Result::successWithObject($this->record(true), 'ok'));

        $processor = $this->createMock(RemuxProcessorInterface::class);
        $processor->method('remux')->willReturn(Result::success());
        $processor->expects($this->once())->method('finalize')->willReturn(Result::success());

        $this->remuxResolver->expects($this->once())->method('resolvePrimaryProcessor')
            ->willReturn($processor);
        $this->remuxResolver->method('resolveTempFile')->willReturn('/tmp/out.tmp.mkv');

        $result = $this->process();

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed, 'a remuxed file must report changed');
        self::assertTrue($outcome->needsUpdate, 'the replaced file needs a downstream identity refresh');
    }

    /**
     * The rebuilt file is a temporary output that no library lists, so the task reads it from the
     * disk. Asking for its stored MediaInfo first found no row, which wrote an error line to the
     * task log and the Events page for every file the task made streamable.
     */
    public function testTheRebuiltFileIsReadFromTheDiskRatherThanAskedForItsStoredMediaInfo(): void
    {
        $mediainfo = $this->createMock(MediaInfoService::class);
        $mediainfo->expects($this->once())->method('getMediaInfo')
            ->with(self::callback(static fn(TaskRunFile $file): bool => basename($file->getRealPath()) === 'S01E01.mkv'))
            ->willReturn(Result::successWithObject($this->record(false)));
        $mediainfo->expects($this->once())->method('getMediaInfoForPathInMemory')
            ->with('/tmp/out.tmp.mkv')
            ->willReturn(Result::successWithObject($this->record(true)));
        $this->mediainfoService = $mediainfo;
        $processor = self::createStub(RemuxProcessorInterface::class);
        $processor->method('remux')->willReturn(Result::success());
        $processor->method('finalize')->willReturn(Result::success());
        $this->remuxResolver->method('resolvePrimaryProcessor')->willReturn($processor);
        $this->remuxResolver->method('resolveTempFile')->willReturn('/tmp/out.tmp.mkv');

        $result = $this->process();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertInstanceOf(ProcessOutcome::class, $result->getValue());
        self::assertTrue($result->getValue()->changed);
    }

    /**
 * A dry-run test proves the task stops EARLY; it can never prove the opposite
 * direction. That a real run hands the resolved processor this run's options. The
 * remux processors are container singletons one worker reuses for every job it
 * drains, so a missing setIsDryRun() does not default to "off": it keeps whatever
 * the PREVIOUS task left there. All four lines could be deleted with the whole suite
 * green until this test existed.
 *
 * setFinalize(false) is the task's own decision, not a run option. The rebuilt file
 * is staged and only installed once it reads back streamable.
 */
    public function testTheRunOptionsAndTheStagingDecisionReachTheResolvedProcessor(): void
    {
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject($this->record(false), 'ok'));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')->willReturn(Result::successWithObject($this->record(true), 'ok'));

        $processor = $this->createMock(RemuxProcessorInterface::class);
        $processor->method('remux')->willReturn(Result::success());
        $processor->method('finalize')->willReturn(Result::success());
        $processor->expects($this->once())->method('setIsDryRun')->with(false);
        $processor->expects($this->once())->method('setIsIgnoreErrors')->with(true);
        $processor->expects($this->once())->method('setFinalize')->with(false);

        $this->remuxResolver->method('resolvePrimaryProcessor')->willReturn($processor);
        $this->remuxResolver->method('resolveTempFile')->willReturn('/tmp/out.tmp.mkv');

        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('getFileSource')->willReturn(FileSource::DISK);
        $runOptions->method('isDryRun')->willReturn(false);
        $runOptions->method('isIgnoreErrors')->willReturn(true);
        $runOptions->method('getDelaySeconds')->willReturn(7);

        $task = new FixIsStreamable(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->mediainfoService,
            $this->remuxResolver,
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
        );

        self::assertTrue($task->processItem(new TaskRunFile('/library/Show/S01E01.mkv'))->isSuccess());
    }

    /**
 * If the remuxed file is still not streamable, the task must NOT claim a change: it is a
 * command failure and finalize never runs.
 */
    public function testARemuxThatDoesNotMakeItStreamableIsFailure(): void
    {
        $this->mediainfoService->method('getMediaInfo')
            ->willReturn(Result::successWithObject($this->record(false), 'ok'));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')
            ->willReturn(Result::successWithObject($this->record(false), 'ok'));

        $processor = $this->createMock(RemuxProcessorInterface::class);
        $processor->method('remux')->willReturn(Result::success());
        $processor->expects($this->never())->method('finalize');

        $this->remuxResolver->method('resolvePrimaryProcessor')->willReturn($processor);
        $this->remuxResolver->method('resolveTempFile')->willReturn('/tmp/out.tmp.mkv');

        self::assertTrue($this->process()->isFailure());
    }

    /** A dry run predicts a change without resolving or running any remux processor. */
    public function testDryRunStopsBeforeTheRemux(): void
    {
        $this->mediainfoService->method('getMediaInfo')
            ->willReturn(Result::successWithObject($this->record(false), 'ok'));
        $this->remuxResolver->expects($this->never())->method('resolvePrimaryProcessor');

        self::assertTrue(self::wouldChange($this->process(dryRun: true)));
    }

    public function testMissingGeneralMetadataStillRequiresAStreamableRebuild(): void
    {
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject(new MediaInfoRecord()));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')->willReturn(Result::successWithObject($this->record(true)));
        $processor = $this->createMock(RemuxProcessorInterface::class);
        $processor->expects(self::once())->method('remux')->willReturn(Result::success());
        $processor->expects(self::once())->method('finalize')->willReturn(Result::success());
        $this->remuxResolver->method('resolvePrimaryProcessor')->willReturn($processor);
        $this->remuxResolver->method('resolveTempFile')->willReturn('/tmp/output.mkv');
        $result = $this->process();
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([true, true], [$outcome->changed, $outcome->needsUpdate]);
    }

    /** @return iterable<string, array{string}> */
    public static function containersWithNoFlag(): iterable
    {
        yield 'MPEG-TS' => ['MPEG-TS'];
        yield 'Windows Media' => ['Windows Media'];
        yield 'MPEG-PS' => ['MPEG-PS'];
    }

    /** A container MediaInfo reports no IsStreamable for is skipped before the remux, since the output would fail the check too. */
    #[DataProvider('containersWithNoFlag')]
    public function testAContainerWithNoStreamableFlagIsSkippedBeforeTheRemux(string $format): void
    {
        $this->mediainfoService->method('getMediaInfo')
            ->willReturn(Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(format: $format))));
        $this->remuxResolver->expects($this->never())->method('resolvePrimaryProcessor');

        $outcome = $this->process()->getValue();

        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame(ItemResolution::Skipped, $outcome->resolution);
        self::assertSame('MediaInfo reports no IsStreamable for ' . $format, $outcome->report?->summary);
    }

    /** mkvmerge leaves an MKV's index at the end and moves its track list, which is what MediaInfo reads. */
    #[DataProvider('movedParts')]
    public function testTheReportNamesThePartTheContainerMoves(string $path, string $summary): void
    {
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject($this->record(false)));

        $result = $this->process(dryRun: true, path: $path);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame($summary, $outcome->report?->summary);
    }

    /** @return iterable<string, array{string, string}> */
    public static function movedParts(): iterable
    {
        yield 'MKV' => ['/library/Movie.MKV', 'Would move the track list to the start of the file'];
        yield 'WebM' => ['/library/Movie.webm', 'Would move the track list to the start of the file'];
        yield 'MP4' => ['/library/Movie.mp4', 'Would move the index to the start of the file'];
        yield 'MOV' => ['/library/Movie.mov', 'Would move the index to the start of the file'];
    }

    /** @return iterable<string, array{string, string, bool, bool, bool, bool}> */
    public static function reportCases(): iterable
    {
        yield 'unchanged' => ['unchanged', 'The file is already streamable', false, false, false, false];
        yield 'dry run' => ['dry run', 'Would move the track list to the start of the file', false, false, true, false];
        yield 'changed' => ['changed', 'Moved the track list to the start of the file', false, true, false, false];
        yield 'source' => ['source', 'Could not read the MediaInfo', true, false, false, false];
        yield 'remux' => ['remux', 'Could not remux the file', true, false, false, false];
        yield 'output' => ['output', 'Could not read the output file', true, false, false, false];
        yield 'validation' => ['validation', 'The output is still not streamable', true, false, false, false];
        yield 'install' => ['install', 'Could not install the fixed file', true, false, false, false];
    }

    /** Every streamability verdict describes the file and keeps tool output in details. */
    #[DataProvider('reportCases')]
    public function testEachResultCarriesItsReport(string $stage, string $summary, bool $failed, bool $changed, bool $wouldChange, bool $skipped): void
    {
        $tool = Result::commandFailure('tool said /library/broken.mkv');
        self::assertTrue($tool->isFailure());
        $this->mediainfoService->method('getMediaInfo')->willReturn($stage === 'source' ? $tool : Result::successWithObject($this->record($stage === 'unchanged')));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')->willReturn($stage === 'output' ? $tool : Result::successWithObject($this->record($stage !== 'validation')));
        $processor = self::createStub(RemuxProcessorInterface::class);
        $processor->method('remux')->willReturn($stage === 'remux' ? $tool : Result::success());
        $processor->method('finalize')->willReturn($stage === 'install' ? $tool : Result::success());
        $this->remuxResolver->expects(in_array($stage, ['unchanged', 'dry run', 'source'], true) ? self::never() : self::once())->method('resolvePrimaryProcessor')->willReturn($processor);
        $this->remuxResolver->method('resolveTempFile')->willReturn('/tmp/output.mkv');
        $result = $this->process(dryRun: $wouldChange);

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
