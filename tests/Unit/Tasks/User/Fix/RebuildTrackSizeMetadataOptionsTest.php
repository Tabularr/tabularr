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
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\MediaProcessing\Pipeline\Utils\RemuxProcessorResolver;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Fix\RebuildTrackSizeMetadata;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Two global CLI flags once drove this task: `--diff` (whose help called it a
 * "Similarity threshold for duplicate detection". It is nothing of the sort) and
 * `--remux`, shared with RepairUnreadableContainers. Both are task options.
 *
 * `processItem()` calls `filesize()` on the real path, so these run against a real file
 * in a temp directory. Nothing writes to it: every processor that would is a mock.
 */
#[AllowMockObjectsWithoutExpectations]
final class RebuildTrackSizeMetadataOptionsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $file;

    /** @var MediaInfoAnalyzer&MockObject */
    private MediaInfoAnalyzer $analyzer;
    /** @var MkvPropEditProcessor&MockObject */
    private MkvPropEditProcessor $mkvPropEdit;
    /** @var RemuxProcessorResolver&MockObject */
    private RemuxProcessorResolver $remuxResolver;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('fix-streamsize-options');
        $this->file = $this->tempDir . '/S01E01.mkv';
        file_put_contents($this->file, str_repeat('x', 4096));

        $this->analyzer = $this->createMock(MediaInfoAnalyzer::class);
        $this->mkvPropEdit = $this->createMock(MkvPropEditProcessor::class);
        $this->remuxResolver = $this->createMock(RemuxProcessorResolver::class);
    }

    /**
 * @param array<string, mixed> $options
 * @return Result<mixed>
 */
    private function process(array $options, bool $dryRun = true): Result
    {
        $mediainfoService = self::createStub(MediaInfoService::class);
        $mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject(new MediaInfoRecord(), 'ok'));

        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn($dryRun);

        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);

        $task = new RebuildTrackSizeMetadata(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $mediainfoService,
            $this->remuxResolver,
            $this->analyzer,
            $this->mkvPropEdit,
            self::createStub(TaskRunFileFactory::class),
            $runOptions,
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
        );

        return $task->processItem(new TaskRunFile($this->file));
    }

    /**
 * The tolerance is the analyzer's third argument. That it arrives there is the
 * whole of "the option reached the decision".
 */
    public function testTheDefaultToleranceReachesTheAnalyzer(): void
    {
        $this->analyzer->expects($this->once())
            ->method('isValidStreamSize')
            ->with(self::anything(), 4096, 0.025)
            ->willReturn(Result::successWithBool(true));

        self::assertTrue(self::unchanged($this->process([])), 'a valid stream size is a no-op');
    }

    public function testTheSizeDiffRatioOptionReachesTheAnalyzer(): void
    {
        $this->analyzer->expects($this->once())
            ->method('isValidStreamSize')
            ->with(self::anything(), 4096, 0.2)
            ->willReturn(Result::successWithBool(true));

        self::assertTrue(self::unchanged($this->process(['size_diff_ratio' => 0.2])));
    }

    /**
 * The option is a ratio, so it must survive as a float. It travels as a string
 * through a form post, and `0.2` read as an int is `0`. A tolerance of nothing.
 */
    public function testAPostedStringRatioIsReadAsAFloat(): void
    {
        $this->analyzer->expects($this->once())
            ->method('isValidStreamSize')
            ->with(self::anything(), 4096, 0.075)
            ->willReturn(Result::successWithBool(true));

        self::assertTrue(self::unchanged($this->process(['size_diff_ratio' => '0.075'])));
    }

    public function testTheDefaultRepairsWithMkvpropeditRatherThanARemux(): void
    {
        $this->analyzer->method('isValidStreamSize')->willReturn(Result::successWithBool(false));
        $this->mkvPropEdit->method('finalize')->willReturn(Result::success());

        // mkvpropedit rewrites the statistics in place; the remux chain rebuilds the
        // file. Which one runs is the whole of the force_remux decision.
        $this->mkvPropEdit->expects($this->once())
            ->method('addTrackStatistics')
            ->willReturn(Result::success());
        $this->remuxResolver->expects($this->never())->method('resolveProcessorChain');

        // The in-place repair has no dry-run gate of its own, so this must not be a dry
        // run. The gate above it is the only thing standing between it and the file.
        $result = $this->process([], dryRun: false);

        self::assertTrue($result->isFailure(), 'the second validity check still reports false, so the repair is reported as failed');
    }

    public function testForceRemuxSendsTheFileDownTheRemuxChainInstead(): void
    {
        $this->analyzer->method('isValidStreamSize')->willReturn(Result::successWithBool(false));

        $this->mkvPropEdit->expects($this->never())->method('addTrackStatistics');
        $this->remuxResolver->expects($this->once())
            ->method('resolveProcessorChain')
            ->willReturn([]);

        $result = $this->process(['force_remux' => true], dryRun: false);

        // No processors resolved, so every attempt "fails". The assertion that matters
        // is which path was taken, above.
        self::assertTrue($result->isFailure());
    }

    /** Dry run still wins over force_remux: nothing is rebuilt. */
    public function testDryRunStopsBeforeEitherRepairPath(): void
    {
        $this->analyzer->method('isValidStreamSize')->willReturn(Result::successWithBool(false));

        $this->mkvPropEdit->expects($this->never())->method('addTrackStatistics');
        $this->remuxResolver->expects($this->never())->method('resolveProcessorChain');

        self::assertTrue(self::wouldChange($this->process(['force_remux' => true])));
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
