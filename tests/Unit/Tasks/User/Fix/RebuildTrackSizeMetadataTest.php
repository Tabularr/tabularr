<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Fix;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Metadata\Analyzers\MediaInfoAnalyzer;
use App\MediaProcessing\Pipeline\Contracts\RemuxProcessorInterface;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\MediaProcessing\Pipeline\Utils\RemuxProcessorResolver;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\User\Fix\RebuildTrackSizeMetadata;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The option plumbing (tolerance, force_remux path selection, dry-run gate) is pinned by
 * {@see RebuildTrackSizeMetadataOptionsTest}. This file pins the two outcomes that plumbing exists to
 * reach: a file whose metadata is already correct is a REAL no-op that touches nothing, and
 * a repaired file emits a `changed` ProcessOutcome. The emission a past bug shipped while
 * the repair itself was commented out.
 *
 * `processItem()` calls `filesize()` on the real path, so these run against a real file in a
 * temp directory; every processor that would write to it is a mock.
 */
#[AllowMockObjectsWithoutExpectations]
final class RebuildTrackSizeMetadataTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $file;

    /** @var MediaInfoAnalyzer&Stub */
    private MediaInfoAnalyzer $analyzer;
    /** @var MkvPropEditProcessor&MockObject */
    private MkvPropEditProcessor $mkvPropEdit;
    /** @var RemuxProcessorResolver&MockObject */
    private RemuxProcessorResolver $remuxResolver;
    /** @var MediaInfoService&Stub */
    private MediaInfoService $mediainfoService;
    /** @var TaskRunFileFactory&Stub */
    private TaskRunFileFactory $taskRunFileFactory;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('fix-streamsize');
        $this->file = $this->tempDir . '/S01E01.mkv';
        file_put_contents($this->file, str_repeat('x', 4096));

        $this->analyzer = self::createStub(MediaInfoAnalyzer::class);
        $this->mkvPropEdit = $this->createMock(MkvPropEditProcessor::class);
        $this->remuxResolver = $this->createMock(RemuxProcessorResolver::class);
        $this->taskRunFileFactory = self::createStub(TaskRunFileFactory::class);
        $this->taskRunFileFactory->method('createTaskRunFile')->willReturn(new TaskRunFile($this->file));
        $this->mediainfoService = self::createStub(MediaInfoService::class);
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject(new MediaInfoRecord(), 'ok'));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')
            ->willReturn(Result::successWithObject(new MediaInfoRecord(), 'ok'));
    }

    /**
 * @param array<string, mixed> $options
 * @return Result<mixed>
 */
    private function process(array $options, bool $dryRun = false, bool $ignoreErrors = false, int $delay = 0, ?TaskQueueRepository $queue = null): Result
    {
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn($dryRun);
        $masterOptions->method('isIgnoreErrors')->willReturn($ignoreErrors);
        $masterOptions->method('getDelaySeconds')->willReturn($delay);

        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);

        $task = new RebuildTrackSizeMetadata(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->mediainfoService,
            $this->remuxResolver,
            $this->analyzer,
            $this->mkvPropEdit,
            $this->taskRunFileFactory,
            $runOptions,
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
        );

        $item = new TaskRunFile($this->file);
        if ($queue !== null) {
            $batch = new BatchContext([$item]);
            $batch->setFileMutationClaim(new FileMutationClaim($queue, self::createStub(LoggerInterface::class), 7, new TaskDeadline(new SettableMonotonicClock())));
            (new \ReflectionProperty(AbstractBatchProcessor::class, 'currentBatch'))->setValue($task, $batch);
        }

        return $task->processItem($item);
    }

    /**
 * A file whose metadata already matches the real size is a genuine evaluated no-op. Not
 * a dry-run "would change". Nothing repairs it: the proof is the two processors that
 * never run.
 */
    public function testAValidStreamSizeIsARealNoOp(): void
    {
        $this->analyzer->method('isValidStreamSize')->willReturn(Result::successWithBool(true));
        $this->mkvPropEdit->expects($this->never())->method('addTrackStatistics');
        $this->remuxResolver->expects($this->never())->method('resolveProcessorChain');

        $result = $this->process([]);

        self::assertTrue(self::unchanged($result));
        self::assertFalse($result->isDryRunNoOp(), 'a valid file is a real no-op, not a dry-run prediction');
    }

    /**
 * The default repair rewrites the statistics in place with mkvpropedit. A successful
 * repair must emit a `changed` ProcessOutcome. The whole point of the task. The first
 * validity read is false (broken), the post-repair read is true (fixed).
 */
    public function testMkvpropeditRepairEmitsAChangedOutcome(): void
    {
        $this->analyzer->method('isValidStreamSize')->willReturnOnConsecutiveCalls(
            Result::successWithBool(false),
            Result::successWithBool(true),
        );
        $this->mkvPropEdit->expects($this->once())->method('addTrackStatistics')
            ->willReturn(Result::success());
        $this->mkvPropEdit->method('finalize')->willReturn(Result::success());

        $result = $this->process([]);

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed, 'a repaired file must report changed');
        self::assertTrue($outcome->needsUpdate, 'a changed file asks the media managers and servers to rescan');
        self::assertTrue($outcome->isEvaluated());
    }

    /**
 * A dry-run test proves the task stops EARLY; it can never prove the opposite
 * direction. That a real run hands the processor this run's options. These
 * processors are container singletons one worker reuses for every job it drains, so
 * a missing setIsDryRun() does not default to "off": it keeps whatever the PREVIOUS
 * task left there. This task wires TWO processors on two different branches, and
 * every one of the eight lines could be deleted with the suite green.
 */
    public function testTheRunOptionsReachTheMkvpropeditBranch(): void
    {
        $this->analyzer->method('isValidStreamSize')->willReturnOnConsecutiveCalls(
            Result::successWithBool(false),
            Result::successWithBool(true),
        );
        $this->mkvPropEdit->method('addTrackStatistics')->willReturn(Result::success());
        $this->mkvPropEdit->method('finalize')->willReturn(Result::success());

        $this->mkvPropEdit->expects($this->once())->method('setIsDryRun')->with(false);
        $this->mkvPropEdit->expects($this->once())->method('setIsIgnoreErrors')->with(true);
        $this->mkvPropEdit->expects($this->once())->method('setFinalize')->with(false);

        self::assertTrue($this->process([], ignoreErrors: true, delay: 7)->isSuccess());
    }

    /** The same wiring on the force_remux branch, onto each processor in the chain. */
    public function testTheRunOptionsReachEveryProcessorInTheRemuxChain(): void
    {
        $this->analyzer->method('isValidStreamSize')->willReturnOnConsecutiveCalls(
            Result::successWithBool(false),
            Result::successWithBool(true),
        );

        $processor = $this->createMock(RemuxProcessorInterface::class);
        $processor->method('remux')->willReturn(Result::success());
        $processor->method('finalize')->willReturn(Result::success());
        $processor->expects($this->once())->method('setIsDryRun')->with(false);
        $processor->expects($this->once())->method('setIsIgnoreErrors')->with(true);
        $processor->expects($this->once())->method('setFinalize')->with(false);

        $this->remuxResolver->method('resolveProcessorChain')
            ->willReturn([['processor' => $processor, 'name' => 'mkvmerge']]);
        $this->remuxResolver->method('resolveTempFile')->willReturn($this->file);

        self::assertTrue($this->process(['force_remux' => true], ignoreErrors: true, delay: 7)->isSuccess());
    }

    /**
 * When mkvpropedit runs but the post-repair read still reports the size as wrong, the
 * task must NOT claim a change. It reports the repair as failed instead.
 */
    public function testMkvpropeditThatDoesNotFixIsReportedAsFailure(): void
    {
        $this->analyzer->method('isValidStreamSize')->willReturn(Result::successWithBool(false));
        $this->mkvPropEdit->method('addTrackStatistics')->willReturn(Result::success());
        $this->mkvPropEdit->expects($this->never())->method('finalize');

        self::assertTrue($this->process([])->isFailure());
    }

    /**
 * With force_remux, a processor from the resolved chain rebuilds the file; a successful
 * rebuild (temp file validates) emits the same `changed` outcome.
 */
    public function testForceRemuxRepairEmitsAChangedOutcome(): void
    {
        // Original read false (broken), temp-file read true (rebuilt correctly).
        $this->analyzer->method('isValidStreamSize')->willReturnOnConsecutiveCalls(
            Result::successWithBool(false),
            Result::successWithBool(true),
        );

        $processor = self::createStub(RemuxProcessorInterface::class);
        $processor->method('remux')->willReturn(Result::success());
        $processor->method('finalize')->willReturn(Result::success());

        $this->remuxResolver->method('resolveProcessorChain')
            ->willReturn([['processor' => $processor, 'name' => 'mkvmerge']]);
        $this->remuxResolver->method('resolveTempFile')->willReturn($this->file);
        $this->mkvPropEdit->expects($this->never())->method('addTrackStatistics');

        $result = $this->process(['force_remux' => true]);

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertTrue($outcome->needsUpdate, 'a changed file asks the media managers and servers to rescan');
    }

    /**
     * The first processor to install ends the chain. A second one would run against a
     * source that is already in the trash and install a second version over the first.
     */
    public function testTheChainStopsAfterTheFirstInstalledRepair(): void
    {
        $this->analyzer->method('isValidStreamSize')->willReturnOnConsecutiveCalls(
            Result::successWithBool(false),
            Result::successWithBool(true),
        );
        $first = $this->createMock(RemuxProcessorInterface::class);
        $first->method('remux')->willReturn(Result::success());
        $first->expects($this->once())->method('finalize')->willReturn(Result::success());
        $second = $this->createMock(RemuxProcessorInterface::class);
        $second->expects($this->never())->method('remux');
        $second->expects($this->never())->method('finalize');

        $this->remuxResolver->method('resolveProcessorChain')->willReturn([
            ['processor' => $first, 'name' => 'mkvmerge'],
            ['processor' => $second, 'name' => 'ffmpeg'],
        ]);
        $this->remuxResolver->method('resolveTempFile')->willReturn($this->file);

        self::assertTrue($this->process(['force_remux' => true])->isSuccess());
    }

    /** mkvpropedit cannot edit an MP4, and the default route never rebuilds one into MKV. */
    public function testAnMp4IsSkippedWhenRemuxIsOff(): void
    {
        $this->file = $this->tempDir . '/S01E01.mp4';
        file_put_contents($this->file, str_repeat('x', 4096));
        $this->analyzer->method('isValidStreamSize')->willReturn(Result::successWithBool(false));
        $this->mkvPropEdit->expects($this->never())->method('addTrackStatistics');
        $this->remuxResolver->expects($this->never())->method('resolveProcessorChain');

        foreach ([false, true] as $dryRun) {
            $result = $this->process([], dryRun: $dryRun);

            self::assertTrue($result->isSuccess());
            $outcome = $result->getValue();
            self::assertInstanceOf(ProcessOutcome::class, $outcome);
            self::assertTrue($outcome->isSkipped());
            self::assertStringContainsString('Only an MKV is repaired in place', $result->getMessage());
        }
    }

    /** With Remux on, an MP4 goes through the container-keeping chain the resolver builds. */
    public function testAnMp4IsRemuxedThroughTheResolverChainWhenRemuxIsOn(): void
    {
        $this->file = $this->tempDir . '/S01E01.mp4';
        file_put_contents($this->file, str_repeat('x', 4096));
        $this->analyzer->method('isValidStreamSize')->willReturnOnConsecutiveCalls(
            Result::successWithBool(false),
            Result::successWithBool(true),
        );
        $processor = self::createStub(RemuxProcessorInterface::class);
        $processor->method('remux')->willReturn(Result::success());
        $processor->method('finalize')->willReturn(Result::success());
        $this->remuxResolver->expects($this->once())->method('resolveProcessorChain')
            ->with(self::callback(fn(TaskRunFile $item): bool => $item->getExtension() === 'mp4'))
            ->willReturn([['processor' => $processor, 'name' => 'ffmpeg']]);
        $this->remuxResolver->method('resolveTempFile')->willReturn($this->file);

        self::assertTrue($this->process(['force_remux' => true])->isSuccess());
    }

    /** A held claim stops both repair routes while a dry run projects the repair. */
    #[DataProvider('claimCases')]
    public function testACompetingRunBlocksBothRepairRoutes(bool $dryRun, bool $forceRemux): void
    {
        $this->analyzer->method('isValidStreamSize')->willReturn(Result::successWithBool(false));
        $this->mkvPropEdit->expects(self::never())->method('addTrackStatistics');
        $this->remuxResolver->expects(self::never())->method('resolveProcessorChain');
        $queue = $this->createMock(TaskQueueRepository::class);
        $queue->expects($dryRun ? self::never() : self::once())->method('tryClaimFileForProcessing')
            ->with(7, 0, $this->file)->willReturn(Result::successWithBool(false));
        $queue->expects(self::never())->method('releaseFileClaim');

        $result = $this->process(['force_remux' => $forceRemux], dryRun: $dryRun, queue: $queue);

        $outcome = $result->isSuccess() ? $result->getValue() : null;
        if ($dryRun) {
            self::assertInstanceOf(ProcessOutcome::class, $outcome);
        }
        self::assertSame(
            [$dryRun, !$dryRun, $dryRun ? ($forceRemux ? 'Would rebuild the track sizes by remuxing' : 'Would rebuild the track sizes with mkvpropedit') : 'Another task kept the file locked for 0 s'],
            [self::wouldChange($result), $result->isRuntimeFailure(), $outcome instanceof ProcessOutcome ? $outcome->report?->summary : explode("\n", $result->getMessage())[0]],
        );
    }

    /** @return array<string, array{bool, bool}> */
    public static function claimCases(): array
    {
        return ['preview props' => [true, false], 'real props' => [false, false],
            'preview remux' => [true, true], 'real remux' => [false, true]];
    }
    /** @return iterable<string, array{string, string, bool, bool, bool, bool}> */
    public static function reportCases(): iterable
    {
        yield 'unchanged' => ['unchanged', 'The track sizes are already right', false, false, false, false];
        yield 'skip' => ['skip', NameMark::fromStars('Only an MKV is repaired in place. Turn on *Rebuild File Container* to repair this video'), false, false, false, true];
        yield 'dry props' => ['dry props', 'Would rebuild the track sizes with mkvpropedit', false, false, true, false];
        yield 'dry remux' => ['dry remux', 'Would rebuild the track sizes by remuxing', false, false, true, false];
        yield 'changed props' => ['changed props', 'Rebuilt the track sizes with mkvpropedit', false, true, false, false];
        yield 'changed remux' => ['changed remux', 'Rebuilt the track sizes by remuxing', false, true, false, false];
        yield 'source' => ['source', 'Could not read the MediaInfo', true, false, false, false];
        yield 'check' => ['check', 'Could not check the track sizes', true, false, false, false];
        yield 'statistics' => ['statistics', 'Could not rebuild the track sizes with mkvpropedit', true, false, false, false];
        yield 'props output' => ['props output', 'Could not read the MediaInfo', true, false, false, false];
        yield 'props check' => ['props check', 'Could not check the track sizes', true, false, false, false];
        yield 'validation' => ['validation', 'The track sizes are still wrong after mkvpropedit', true, false, false, false];
        yield 'install' => ['install', 'Could not install the fixed file', true, false, false, false];
        yield 'remux' => ['remux', 'The track sizes are still wrong after remuxing', true, false, false, false];
        yield 'remux output' => ['remux output', 'The track sizes are still wrong after remuxing', true, false, false, false];
        yield 'remux check' => ['remux check', 'The track sizes are still wrong after remuxing', true, false, false, false];
        yield 'remux install' => ['remux install', 'The track sizes are still wrong after remuxing', true, false, false, false];
        yield 'remux validation' => ['remux validation', 'The track sizes are still wrong after remuxing', true, false, false, false];
        yield 'dependency' => ['dependency', 'Could not read the output file', true, false, false, false];
    }

    /** Both repair routes report their method and retain failures from exhausted attempts. */
    #[DataProvider('reportCases')]
    public function testEachResultCarriesItsReport(string $stage, string $summary, bool $failed, bool $changed, bool $wouldChange, bool $skipped): void
    {
        $this->mediainfoService = self::createStub(MediaInfoService::class);
        $tool = Result::commandFailure('tool said /library/broken.mkv');
        self::assertTrue($tool->isFailure());
        $remux = str_contains($stage, 'remux') || $stage === 'dependency';
        if ($skipped) {
            $this->file = $this->tempDir . '/Episode.mp4';
            file_put_contents($this->file, str_repeat('x', 4096));
        }
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')->willReturnOnConsecutiveCalls(
            $stage === 'source' ? $tool : Result::successWithObject(new MediaInfoRecord()),
            $stage === 'props output' ? $tool : Result::successWithObject(new MediaInfoRecord()),
        );
        $this->mediainfoService->method('getMediaInfoForPathInMemory')->willReturn($stage === 'remux output' ? $tool : Result::successWithObject(new MediaInfoRecord()));
        $this->analyzer->method('isValidStreamSize')->willReturnOnConsecutiveCalls(
            $stage === 'check' ? $tool : Result::successWithBool($stage === 'unchanged'),
            in_array($stage, ['props check', 'remux check'], true) ? $tool : Result::successWithBool(!str_contains($stage, 'validation')),
        );
        $this->mkvPropEdit->expects(!$remux && !in_array($stage, ['unchanged', 'skip', 'dry props', 'source', 'check'], true) ? self::once() : self::never())->method('addTrackStatistics')->willReturn($stage === 'statistics' ? $tool : Result::success());
        $this->mkvPropEdit->method('finalize')->willReturn($stage === 'install' ? $tool : Result::success());
        $processor = self::createStub(RemuxProcessorInterface::class);
        $processor->method('remux')->willReturn($stage === 'remux' ? $tool : Result::success());
        $processor->method('finalize')->willReturn($stage === 'remux install' ? $tool : Result::success());
        $this->remuxResolver->expects($remux && !$wouldChange ? self::once() : self::never())->method('resolveProcessorChain')->willReturn([['processor' => $processor, 'name' => 'mkvmerge']]);
        $this->remuxResolver->method('resolveTempFile')->willReturn($this->file);
        if ($stage === 'dependency') {
            $this->taskRunFileFactory->method('createTaskRunFile')->willThrowException(new \DI\DependencyException('tool said /library/broken.mkv'));
        }
        $result = $this->process(['force_remux' => $remux], dryRun: $wouldChange);

        if ($failed) {
            self::assertTrue($result->isFailure());
            $report = FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString('/library/', $report->summary);
            self::assertStringNotContainsString('tool said', $report->summary);
            if (!str_contains($stage, 'validation')) {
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


    /** A size that cannot be read is no size of 0, which the analyzer would call wrong and the task would rebuild. */
    public function testASizeThatCannotBeReadFailsTheFileBeforeTheCheck(): void
    {
        unlink($this->file);
        $this->mkvPropEdit->expects(self::never())->method('addTrackStatistics');
        $this->remuxResolver->expects(self::never())->method('resolveProcessorChain');

        $result = $this->process(['force_remux' => false]);

        self::assertTrue($result->isFailure());
        self::assertSame('Could not check the track sizes', $result->getMessage());
        self::assertStringContainsString('stat failed', $result->getCause()?->getMessage() ?? '');
    }

    public function testASizeThatCannotBeReadAfterMkvpropeditFailsTheFile(): void
    {
        $this->analyzer->method('isValidStreamSize')->willReturnOnConsecutiveCalls(Result::successWithBool(false), Result::successWithBool(true));
        $this->mkvPropEdit->method('addTrackStatistics')->willReturnCallback(function (): Result {
            unlink($this->file);

            return Result::success();
        });
        $this->mkvPropEdit->expects(self::never())->method('finalize');

        $result = $this->process(['force_remux' => false]);

        self::assertTrue($result->isFailure());
        self::assertSame('Could not check the track sizes', $result->getMessage());
    }

    /** An output whose size cannot be read is not installed, and the failure carries the reason. */
    public function testAnOutputWhoseSizeCannotBeReadIsNotInstalled(): void
    {
        $this->analyzer->method('isValidStreamSize')->willReturnOnConsecutiveCalls(Result::successWithBool(false), Result::successWithBool(true));
        $this->taskRunFileFactory = self::createStub(TaskRunFileFactory::class);
        $this->taskRunFileFactory->method('createTaskRunFile')->willReturn(new TaskRunFile($this->tempDir . '/gone.mkv'));
        $processor = $this->createMock(RemuxProcessorInterface::class);
        $processor->method('remux')->willReturn(Result::success());
        $processor->expects(self::never())->method('finalize');
        $this->remuxResolver->method('resolveProcessorChain')->willReturn([['processor' => $processor, 'name' => 'mkvmerge']]);
        $this->remuxResolver->method('resolveTempFile')->willReturn($this->tempDir . '/gone.mkv');

        $result = $this->process(['force_remux' => true]);

        self::assertTrue($result->isFailure());
        self::assertSame('The track sizes are still wrong after remuxing', $result->getMessage());
        self::assertSame('Could not check the track sizes', $result->getCause()?->getMessage());
    }
}
