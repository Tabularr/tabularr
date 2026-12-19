<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Convert;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
use App\MediaProcessing\Pipeline\Utils\RemuxProcessorResolver;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Convert\Remux;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Both of this task's accept/reject checks on a rebuilt file were literals: the size
 * may not swing by more than 10% of the larger of the two, and the duration may not
 * drift by more than half a second. A remux copies streams rather than re-encoding
 * them, so both are tight on purpose. But "tight" is a judgment about a library, and
 * it belongs to whoever owns the library.
 *
 * The task compares real file sizes, so the input and the rebuilt output are real files
 * of known length in a temp directory. The remux itself is stubbed: nothing is encoded.
 */
final class RemuxOptionsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $source;
    private string $output;

    /** @var MkvMergeProcessor&Stub */
    private MkvMergeProcessor $mkvMergeProcessor;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('remux-options');
        $this->source = $this->tempDir . '/S01E01.mkv';
        $this->output = $this->tempDir . '/S01E01.tmp.mkv';

        $this->mkvMergeProcessor = self::createStub(MkvMergeProcessor::class);
        $this->mkvMergeProcessor->method('remux')->willReturn(Result::success());
        $this->mkvMergeProcessor->method('getTempFile')->willReturn($this->output);
        $this->mkvMergeProcessor->method('finalize')->willReturn(Result::success());
    }

    /**
     * A remuxed file is a new file in the library, so Remux says that its output is processed.
     * Without that, Skip Processed Files knows only the file the run took, and a second run
     * remuxes the first run's output.
     */
    public function testRemuxMarksItsOutputAsProcessed(): void
    {
        $task = new \ReflectionClass(Remux::class)->getAttributes(\App\Tasks\Contracts\Task::class)[0]->newInstance();

        self::assertTrue($task->outputIsProcessed);
    }

    /**
     * Remux follows the Skip Processed Files setting, which is on unless a person turns it off,
     * so a second run passes over a file the first run remuxed. With its own default of off, a
     * second run remuxed every file again and sent the first run's output to the trash.
     */
    public function testRemuxFollowsTheSkipProcessedFilesSetting(): void
    {
        $task = new \ReflectionClass(Remux::class)->getAttributes(\App\Tasks\Contracts\Task::class)[0]->newInstance();

        self::assertArrayNotHasKey('skip_processed', $task->defaults);
    }

    /** @return array<string, mixed> */
    private function metadataOfDuration(float $seconds): array
    {
        return ['container' => ['properties' => ['duration' => $seconds * 1_000_000_000]]];
    }

    /**
 * @param array<string, mixed> $options
 * @return Result<mixed>
 */
    private function process(
        array $options,
        int   $sourceBytes,
        int   $outputBytes,
        float $sourceDuration = 3600.0,
        ?float $outputDuration = null,
    ): Result {
        file_put_contents($this->source, str_repeat('x', $sourceBytes));
        file_put_contents($this->output, str_repeat('x', $outputBytes));

        $mkvMergeProvider = self::createStub(MkvMergeProvider::class);
        // Original first, then the rebuilt output.
        $mkvMergeProvider->method('getMetadataResult')->willReturnOnConsecutiveCalls(
            \App\Core\Models\Result::successWithArray($this->metadataOfDuration($sourceDuration)),
            \App\Core\Models\Result::successWithArray($this->metadataOfDuration($outputDuration ?? $sourceDuration)),
        );

        $taskRunFileFactory = self::createStub(TaskRunFileFactory::class);
        $taskRunFileFactory->method('createTaskRunFile')->willReturn(new TaskRunFile($this->output));

        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        // Remux returns at its dry-run gate before doing anything, so these checks are
        // only reachable on a real run.
        $masterOptions->method('isDryRun')->willReturn(false);

        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);

        $task = new Remux(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new RemuxProcessorResolver($this->mkvMergeProcessor, self::createStub(FfmpegProcessor::class)),
            $mkvMergeProvider,
            $taskRunFileFactory,
            $runOptions,
            self::createStub(MediaInfoService::class),
        );

        return $task->processItem(new TaskRunFile($this->source));
    }

    // size_tolerance_ratio

    public function testTheDefaultAcceptsASmallSizeChangeAndRejectsALargeOne(): void
    {
        // 5% smaller. A remux legitimately drops some container overhead.
        self::assertTrue($this->process([], 10_000, 9_500)->isSuccess(), '5% must be accepted by default');

        $result = $this->process([], 10_000, 7_000);
        self::assertTrue($result->isFailure(), '30% must be rejected by default');
        self::assertStringContainsString('limit: 10%', $result->getMessage());
    }

    public function testRaisingTheSizeToleranceAcceptsASwingTheDefaultRejects(): void
    {
        self::assertTrue(
            $this->process(['size_tolerance_ratio' => 0.5], 10_000, 7_000)->isSuccess(),
            '30% must be accepted once the tolerance is above it',
        );
    }

    public function testLoweringTheSizeToleranceRejectsASwingTheDefaultAccepts(): void
    {
        $result = $this->process(['size_tolerance_ratio' => 0.01], 10_000, 9_500);

        self::assertTrue($result->isFailure(), '5% must be rejected once the tolerance is below it');
        self::assertStringContainsString('limit: 1%', $result->getMessage(), 'the message must quote the tolerance actually applied');
    }

    /**
     * The message must not say "over 10%" unconditionally. Once the bar moves, a
     * message naming the old number is worse than none: it sends you looking for a
     * 10% swing that never happened.
 */
    public function testTheRejectionMessageQuotesTheConfiguredTolerance(): void
    {
        $result = $this->process(['size_tolerance_ratio' => 0.025], 10_000, 9_500);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('limit: 2.5%', $result->getMessage());
    }

    // duration_tolerance_seconds

    public function testTheDefaultRejectsDurationDriftOverHalfASecond(): void
    {
        $result = $this->process([], 10_000, 9_900, sourceDuration: 3600.0, outputDuration: 3598.0);

        self::assertTrue($result->isFailure(), '2s of drift must be rejected by default');
        self::assertStringContainsString("The remuxed file's duration differs from the original", $result->getMessage());
    }

    public function testTheDefaultAcceptsDriftInsideHalfASecond(): void
    {
        self::assertTrue(
            $this->process([], 10_000, 9_900, sourceDuration: 3600.0, outputDuration: 3599.8)->isSuccess(),
            '0.2s of drift must be accepted by default',
        );
    }

    public function testRaisingTheDurationToleranceAcceptsDriftTheDefaultRejects(): void
    {
        self::assertTrue(
            $this->process(['duration_tolerance_seconds' => 5], 10_000, 9_900, sourceDuration: 3600.0, outputDuration: 3598.0)
                ->isSuccess(),
            '2s of drift must be accepted once the tolerance is above it',
        );
    }

    public function testLoweringTheDurationToleranceRejectsDriftTheDefaultAccepts(): void
    {
        $result = $this->process(
            ['duration_tolerance_seconds' => 0.1],
            10_000,
            9_900,
            sourceDuration: 3600.0,
            outputDuration: 3599.8,
        );

        self::assertTrue($result->isFailure(), '0.2s of drift must be rejected once the tolerance is below it');
        self::assertStringContainsString("The remuxed file's duration differs from the original", $result->getMessage());
    }
}
