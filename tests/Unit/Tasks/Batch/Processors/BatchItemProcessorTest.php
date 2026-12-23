<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\Result;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseInspector;
use App\Library\FileUse\FileUseProbe;
use App\Library\FileUse\FileUseVerdict;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\FilmDiscTrees;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Services\LiveFileRegistrar;
use App\Library\TitleTags\TitleTagPolicyService;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\DetailedMediaInfoField;
use App\MediaInfo\DetailedMediaInfoNeed;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\FilterEvaluator;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Contracts\RelocatesSourcesInterface;
use App\Tasks\Batch\DetailedMediaInfoCheck;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Processors\BatchItemProcessor;
use App\Tasks\Batch\Processors\GroupCompletionTracker;
use App\Tasks\Batch\Processors\MovedFileFollower;
use App\Tasks\Batch\Processors\OutputFileReconciler;
use App\Tasks\Batch\Progress\DeferredResolutionBuffer;
use App\Tasks\Batch\Progress\NullBatchProgressListener;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\JobFileEffect;
use App\Tasks\Batch\Results\MediaMutationFact;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\History\TaskRunHistory;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Logging\TaskLogRepository;
use App\Tasks\Staging\StagedOutputHolder;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\Staging\StagingSkips;
use App\Tasks\Staging\StagingSkipSet;
use App\Tasks\User\Convert\ConvertToMp4;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use DI\NotFoundException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TitleTagPolicyFixture;

/**
 * BatchItemProcessor::countAndPersistOutcome() is the single place a processed item's
 * authoritative outcome is tallied: exactly ONE execution resolution
 * (evaluated / skipped / failed) plus the orthogonal effect counters
 * (changed / matched / would_change), and the transient needsUpdate flag. Getting the
 * resolution/effect split wrong corrupts the `jobs.result_*` accounting the whole
 * monitor reads, so every bucket is asserted from a real ProcessState.
 *
 * The method is private and its only public caller, processBatchPaths(), needs an
 * 18-collaborator graph (several `final`, plus real files on disk). Following the
 * pattern already established in this suite ({@see BatchProcessorCharacterizationTest}),
 * it is invoked directly via reflection with only the collaborators it touches wired.
 * And, run in dry-run mode with no job id, it touches nothing but the ProcessState, the
 * silent Logger, and a no-op progress listener.
 */
final class BatchItemProcessorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private function countOutcome(ProcessState $state, ProcessOutcome $outcome): void
    {
        $reflection = new \ReflectionClass(BatchItemProcessor::class);
        /** @var BatchItemProcessor $instance */
        $instance = $reflection->newInstanceWithoutConstructor();
        $this->setProp($instance, 'lostDolbyVisionRecords', null);
        $this->setProp($instance, 'processorInterface', self::createStub(ProcessorInterface::class));
        $this->setProp($instance, 'leavesDiscTreesWhole', false);

        $this->setProp($instance, 'deadline', new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()));
        $this->setProp($instance, 'pacing', self::createStub(\App\Tasks\Execution\TaskPacing::class));
        $this->setProp($instance, 'runOptions', $this->dryRunRunOptions());
        $this->setProp($instance, 'processState', $state);
        $this->setProp($instance, 'progressListener', new NullBatchProgressListener());
        $this->setProp($instance, 'logger', $this->silentLogger());
        $this->setProp($instance, 'jobId', 0);
        $this->setProp($instance, 'runHistoryIds', []);
        $this->setProp($instance, 'outputIsProcessed', false);
        $this->setProp($instance, 'stagedOutputHolder', self::createStub(StagedOutputHolder::class));
        $this->setProp($instance, 'taskRunHistory', self::createStub(TaskRunHistory::class));

        $method = new ReflectionMethod(BatchItemProcessor::class, 'countAndPersistOutcome');
        $method->invoke($instance, new TaskRunFile('/library/Show/S01E01.mkv'), $outcome);
    }

    private function setProp(BatchItemProcessor $instance, string $name, mixed $value): void
    {
        $prop = new ReflectionProperty(BatchItemProcessor::class, $name);
        $prop->setValue($instance, $value);
    }

    private function dryRunRunOptions(): RunOptions
    {
        // Dry run short-circuits the run-history write, so TaskRunHistory and the
        // repositories are never touched. The ProcessState counting still runs in full.
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isDryRun')->willReturn(true);
        return $runOptions;
    }

    private \Tests\Support\Logging\CollectingLogSink $normalRecords;
    private \App\Core\Events\EventBuffer $normalEvents;

    private function silentLogger(): Logger
    {
        $config = self::createStub(Config::class);
        $config->method('getStringSetting')->willReturnArgument(1);

        return new Logger(
            LogThreshold::Silent,
            LogThreshold::Silent,
            new LogClock($config),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [],
            $this->normalRecords = new \Tests\Support\Logging\CollectingLogSink(),
            eventSink: $this->normalEvents = new \App\Core\Events\EventBuffer(),
        );
    }

    public function testAMatchedOutcomeCountsOneEvaluatedAndOneMatch(): void
    {
        $state = new ProcessState();
        $this->countOutcome($state, ProcessOutcome::matched());

        self::assertSame(1, $state->getTotalEvaluated(), 'a match is an evaluated item');
        self::assertSame(1, $state->getTotalMatched());
        self::assertSame(0, $state->getTotalChanged(), 'a finder match is not a change');
        self::assertSame(0, $state->getTotalWouldChange());
        self::assertSame(0, $state->getTotalSkipped());
        self::assertSame(0, $state->getTotalFailed());
    }

    public function testAChangedOutcomeCountsEvaluatedPlusChangedAndFlagsNeedsUpdate(): void
    {
        $state = new ProcessState();
        $this->countOutcome($state, ProcessOutcome::changed(needsUpdate: true));

        self::assertSame(1, $state->getTotalEvaluated());
        self::assertSame(1, $state->getTotalChanged());
        self::assertSame(0, $state->getTotalMatched());
        self::assertTrue($state->isCurrentTitleNeedsUpdate(), 'needsUpdate rides along to drive a rescan');
    }

    public function testAChangedOutcomeWithoutNeedsUpdateDoesNotFlagARescan(): void
    {
        $state = new ProcessState();
        $this->countOutcome($state, ProcessOutcome::changed(needsUpdate: false));

        self::assertSame(1, $state->getTotalChanged());
        self::assertFalse($state->isCurrentTitleNeedsUpdate(), 'a plain change asks for no rescan');
    }

    public function testAWouldChangeOutcomeCountsEvaluatedPlusWouldChange(): void
    {
        $state = new ProcessState();
        $this->countOutcome($state, ProcessOutcome::wouldChange());

        self::assertSame(1, $state->getTotalEvaluated());
        self::assertSame(1, $state->getTotalWouldChange());
        self::assertSame(0, $state->getTotalChanged());
    }

    public function testAnEvaluatedNoEffectOutcomeCountsEvaluatedWithNoEffects(): void
    {
        $state = new ProcessState();
        $this->countOutcome($state, ProcessOutcome::evaluated());

        self::assertSame(1, $state->getTotalEvaluated());
        self::assertSame(0, $state->getTotalMatched());
        self::assertSame(0, $state->getTotalChanged());
        self::assertSame(0, $state->getTotalWouldChange());
    }

    public function testASkippedOutcomeCountsOnlySkipped(): void
    {
        $state = new ProcessState();
        $this->countOutcome($state, ProcessOutcome::skipped());

        self::assertSame(1, $state->getTotalSkipped());
        self::assertSame(0, $state->getTotalEvaluated(), 'a skip is not an evaluation');
        self::assertSame(0, $state->getTotalFailed());
    }

    public function testAFailedOutcomeCountsOnlyFailed(): void
    {
        $state = new ProcessState();
        $this->countOutcome($state, ProcessOutcome::failed());

        self::assertSame(1, $state->getTotalFailed());
        self::assertSame(0, $state->getTotalEvaluated(), 'a failure is not an evaluation');
        self::assertSame(0, $state->getTotalSkipped());
    }


    // checkItem(). The batched --skip-processed snapshot


    /**
     * The id-keyed backstop asks the processed memory about one library file at a time, once
     * each in a run, and never reads the task's whole memory, which holds every file the task
     * ever processed in every library. A member skips and a non-member passes.
     */
    public function testTheBackstopAsksAboutEachFileOnceAndNeverReadsTheWholeMemory(): void
    {
        $tempFile = $this->createTemporaryFile('bip', 'bip.tmp');
        try {
            $history = $this->createMock(TaskRunHistory::class);
            $history->method('currentTaskKey')->willReturn('the-task');
            $history->expects($this->exactly(2))->method('wasProcessedBefore')
                ->willReturnCallback(static fn(int $id, string $taskKey): Result => Result::successWithBool($taskKey === 'the-task' && $id === 42));
            $history->expects($this->never())->method('fetchProcessedAmong');

            $filter = self::createStub(FilterEvaluator::class);
            $filter->method('passesFilters')->willReturn(true);

            $runOptions = self::createStub(RunOptions::class);
            $runOptions->method('isCheckFileUse')->willReturn(false);
            $runOptions->method('isSkipProcessed')->willReturn(true);

            $reflection = new \ReflectionClass(BatchItemProcessor::class);
            /** @var BatchItemProcessor $instance */
            $instance = $reflection->newInstanceWithoutConstructor();
            $this->setProp($instance, 'lostDolbyVisionRecords', null);
            $this->setProp($instance, 'leavesDiscTreesWhole', false);
            $this->setProp($instance, 'taskEvaluatesFilters', false);
            $this->setProp($instance, 'deadline', new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()));
            $this->setProp($instance, 'pacing', self::createStub(\App\Tasks\Execution\TaskPacing::class));
            $this->setProp($instance, 'processorInterface', self::createStub(ProcessorInterface::class));
            $this->setProp($instance, 'runOptions', $runOptions);
            $this->setProp($instance, 'logger', $this->silentLogger());
            $this->setProp($instance, 'taskRunHistory', $history);
            $this->setProp($instance, 'filterEvaluator', $filter);
            $this->setProp($instance, 'detailedMediaInfoCheck', null);
            $this->setProp($instance, 'resultHandler', self::createStub(ResultHandler::class));
            $this->setProp($instance, 'stagingSkipSet', new StagingSkipSet());

            $checkItem = new ReflectionMethod(BatchItemProcessor::class, 'checkItem');

            $processed = $checkItem->invoke($instance, $this->itemAt($tempFile, 42));
            $passing = $checkItem->invoke($instance, $this->itemAt($tempFile, 7));
            $processedAgain = $checkItem->invoke($instance, $this->itemAt($tempFile, 42));

            self::assertInstanceOf(ProcessOutcome::class, $processed, 'member of the set skips');
            self::assertTrue($processed->isSkipped());
            self::assertNull($passing, 'non-member passes every check');
            self::assertInstanceOf(ProcessOutcome::class, $processedAgain, 'the answer is kept, not asked again');
        } finally {
            @unlink($tempFile);
        }
    }

    /**
     * A file this task already holds staged output for is skipped with a reason, whatever
     * Skip processed and Force say, so a second output never piles up beside the first.
     * The staged set is read once per run, like the processed set.
     */
    public function testAFileWithStagedOutputIsSkippedEvenWithSkipProcessedOffAndForceOn(): void
    {
        $tempFile = $this->createTemporaryFile('bip', 'bip.tmp');
        try {
            $history = self::createStub(TaskRunHistory::class);
            $history->method('currentTaskKey')->willReturn(TaskKeys::of(SplitMultiEpisodeFile::class));
            $staged = $this->createMock(StagedOutputRepository::class);
            $staged->expects($this->once())->method('stagedTaskKeysByFile')
                ->willReturn(Result::successWithArray([42 => [TaskKeys::of(SplitMultiEpisodeFile::class)]]));
            $staged->method('rejectionsForTask')->willReturn(Result::successWithArray([]));

            $filter = self::createStub(FilterEvaluator::class);
            $filter->method('passesFilters')->willReturn(true);
            $runOptions = self::createStub(RunOptions::class);
            $runOptions->method('isCheckFileUse')->willReturn(false);
            $runOptions->method('isSkipProcessed')->willReturn(false);

            $reflection = new \ReflectionClass(BatchItemProcessor::class);
            /** @var BatchItemProcessor $instance */
            $instance = $reflection->newInstanceWithoutConstructor();
            $this->setProp($instance, 'lostDolbyVisionRecords', null);
            $this->setProp($instance, 'leavesDiscTreesWhole', false);
            $this->setProp($instance, 'taskEvaluatesFilters', false);
            $this->setProp($instance, 'deadline', new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()));
            $this->setProp($instance, 'pacing', self::createStub(\App\Tasks\Execution\TaskPacing::class));
            $this->setProp($instance, 'processorInterface', self::createStub(ProcessorInterface::class));
            $this->setProp($instance, 'runOptions', $runOptions);
            $this->setProp($instance, 'logger', $this->silentLogger());
            $this->setProp($instance, 'taskRunHistory', $history);
            $this->setProp($instance, 'filterEvaluator', $filter);
            $this->setProp($instance, 'detailedMediaInfoCheck', null);
            $this->setProp($instance, 'resultHandler', self::createStub(ResultHandler::class));
            $this->setProp($instance, 'stagingSkips', $this->stagingSkips($staged));

            $checkItem = new ReflectionMethod(BatchItemProcessor::class, 'checkItem');
            $waiting = $checkItem->invoke($instance, $this->itemAt($tempFile, 42));
            $other = $checkItem->invoke($instance, $this->itemAt($tempFile, 7));

            self::assertInstanceOf(ProcessOutcome::class, $waiting);
            self::assertTrue($waiting->isSkipped());
            self::assertSame(FileReport::REASON_STAGED, $waiting->report?->summary);
            self::assertNull($other, 'a file with nothing staged passes');
        } finally {
            @unlink($tempFile);
        }
    }

    /**
     * A task that changes files passes over a file whose output from another task waits, naming
     * that task, so the waiting output keeps its original and its own rerun can replace it.
     */
    public function testATaskThatChangesFilesSkipsAFileWhoseOutputFromAnotherTaskWaits(): void
    {
        $tempFile = $this->createTemporaryFile('bip', 'bip.tmp');
        try {
            $history = self::createStub(TaskRunHistory::class);
            $history->method('currentTaskKey')->willReturn(TaskKeys::of(\App\Tasks\User\Audio\AddAc3TrackFromDtsOrTrueHd::class));
            $staged = $this->createMock(StagedOutputRepository::class);
            $staged->expects($this->once())->method('stagedTaskKeysByFile')
                ->willReturn(Result::successWithArray([42 => [TaskKeys::of(\App\Tasks\User\Audio\AddStereoAacTrack::class)]]));
            $staged->method('rejectionsForTask')->willReturn(Result::successWithArray([]));

            $filter = self::createStub(FilterEvaluator::class);
            $filter->method('passesFilters')->willReturn(true);
            $runOptions = self::createStub(RunOptions::class);
            $runOptions->method('isCheckFileUse')->willReturn(false);
            $runOptions->method('isSkipProcessed')->willReturn(false);

            $reflection = new \ReflectionClass(BatchItemProcessor::class);
            /** @var BatchItemProcessor $instance */
            $instance = $reflection->newInstanceWithoutConstructor();
            $this->setProp($instance, 'lostDolbyVisionRecords', null);
            $this->setProp($instance, 'leavesDiscTreesWhole', false);
            $this->setProp($instance, 'taskEvaluatesFilters', false);
            $this->setProp($instance, 'deadline', new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()));
            $this->setProp($instance, 'pacing', self::createStub(\App\Tasks\Execution\TaskPacing::class));
            $this->setProp($instance, 'processorInterface', self::createStub(ProcessorInterface::class));
            $this->setProp($instance, 'runOptions', $runOptions);
            $this->setProp($instance, 'logger', $this->silentLogger());
            $this->setProp($instance, 'taskRunHistory', $history);
            $this->setProp($instance, 'filterEvaluator', $filter);
            $this->setProp($instance, 'detailedMediaInfoCheck', null);
            $this->setProp($instance, 'resultHandler', self::createStub(ResultHandler::class));
            $this->setProp($instance, 'stagingSkips', $this->stagingSkips($staged));

            $checkItem = new ReflectionMethod(BatchItemProcessor::class, 'checkItem');
            $waiting = $checkItem->invoke($instance, $this->itemAt($tempFile, 42));
            $other = $checkItem->invoke($instance, $this->itemAt($tempFile, 7));

            self::assertInstanceOf(ProcessOutcome::class, $waiting);
            self::assertTrue($waiting->isSkipped());
            self::assertSame(NameMark::fromStars('The output of Add Stereo AAC Track is waiting in *Staged Files*, so accept or reject it first'), $waiting->report?->summary);
            self::assertSame(FileReport::CODE_STAGED_BY_OTHER_TASK, $waiting->report->code);
            self::assertNull($other, 'a file with nothing staged passes');
        } finally {
            @unlink($tempFile);
        }
    }

    /**
     * A file the user rejected with Skip on later runs is skipped with the date and a code
     * the monitor offers Allow again on, even with Skip processed on and Force on, and
     * before the processed memory is consulted.
     */
    public function testARejectedFileIsSkippedWithItsDateEvenWithForceOn(): void
    {
        $tempFile = $this->createTemporaryFile('bip', 'bip.tmp');
        try {
            $history = $this->createMock(TaskRunHistory::class);
            $history->method('currentTaskKey')->willReturn(TaskKeys::of(ConvertToMp4::class));
            $history->expects($this->never())->method('wasProcessedBefore');
            $history->expects($this->never())->method('fetchProcessedAmong');
            $staged = self::createStub(StagedOutputRepository::class);
            $staged->method('stagedTaskKeysByFile')->willReturn(Result::successWithArray([]));
            $staged->method('rejectionsForTask')->willReturn(Result::successWithArray([42 => '2026-09-24 21:30:00']));

            $runOptions = self::createStub(RunOptions::class);
            $runOptions->method('isCheckFileUse')->willReturn(false);
            $runOptions->method('isSkipProcessed')->willReturn(true);

            $reflection = new \ReflectionClass(BatchItemProcessor::class);
            /** @var BatchItemProcessor $instance */
            $instance = $reflection->newInstanceWithoutConstructor();
            $this->setProp($instance, 'lostDolbyVisionRecords', null);
            $this->setProp($instance, 'leavesDiscTreesWhole', false);
            $this->setProp($instance, 'taskEvaluatesFilters', false);
            $this->setProp($instance, 'deadline', new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()));
            $this->setProp($instance, 'pacing', self::createStub(\App\Tasks\Execution\TaskPacing::class));
            $this->setProp($instance, 'processorInterface', self::createStub(ProcessorInterface::class));
            $this->setProp($instance, 'runOptions', $runOptions);
            $this->setProp($instance, 'logger', $this->silentLogger());
            $this->setProp($instance, 'taskRunHistory', $history);
            $this->setProp($instance, 'resultHandler', self::createStub(ResultHandler::class));
            $this->setProp($instance, 'stagingSkips', $this->stagingSkips($staged));

            $rejected = (new ReflectionMethod(BatchItemProcessor::class, 'checkItem'))->invoke($instance, $this->itemAt($tempFile, 42));

            self::assertInstanceOf(ProcessOutcome::class, $rejected);
            self::assertTrue($rejected->isSkipped());
            self::assertSame('Rejected on 2026-09-24, so this task skips it', $rejected->report?->summary);
            self::assertSame(FileReport::CODE_REJECTED, $rejected->report->code);
        } finally {
            @unlink($tempFile);
        }
    }

    /** The real service over a stubbed table, with dates shown in UTC. */
    private function stagingSkips(StagedOutputRepository $staged): StagingSkips
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(
            static fn(string $key): string => $key === 'general.timezone' ? 'UTC' : SettingsRegistry::defaultFor($key),
        );

        return new StagingSkips(
            $staged,
            new DateFormatterFactory($config, new AutomaticSettings()),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            new \App\Tasks\Execution\TaskRegistry(),
        );
    }

    private function itemAt(string $realPath, int $mediaFileId): TaskRunFile
    {
        $item = self::createStub(TaskRunFile::class);
        $item->method('getRealPath')->willReturn($realPath);
        $item->method('getMediaFileId')->willReturn($mediaFileId);
        return $item;
    }


    // checkItem(). The in-use gate and the hidden-file clause it no longer owns


    /**
 * Run checkItem() against a real temp file with the given config and probe set.
 *
     * @param list<FileUseProbe> $probes
 */
    private function runCheckItem(RunOptions $runOptions, array $probes, string $path, bool $leavesDiscTreesWhole = false, string $titlePath = '', ?ProcessorInterface $processor = null, bool $filterPasses = true, bool $taskEvaluatesFilters = false, ?\App\Tasks\Batch\DetailedMediaInfoCheck $detailedMediaInfoCheck = null, ?FilterEvaluator $filterEvaluator = null): ?ProcessOutcome
    {
        $filter = $filterEvaluator;
        if ($filter === null) {
            $filter = self::createStub(FilterEvaluator::class);
            $filter->method('passesFilters')->willReturn($filterPasses);
            $filter->method('detailedMediaInfoNeed')->willReturn(DetailedMediaInfoNeed::none());
        }

        $reflection = new \ReflectionClass(BatchItemProcessor::class);
        /** @var BatchItemProcessor $instance */
        $instance = $reflection->newInstanceWithoutConstructor();
        $this->setProp($instance, 'lostDolbyVisionRecords', null);
        $this->setProp($instance, 'leavesDiscTreesWhole', $leavesDiscTreesWhole);
        $this->setProp($instance, 'deadline', new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()));
        $this->setProp($instance, 'pacing', self::createStub(\App\Tasks\Execution\TaskPacing::class));
        $this->setProp($instance, 'processorInterface', $processor ?? self::createStub(ProcessorInterface::class));
        $this->setProp($instance, 'runOptions', $runOptions);
        $this->setProp($instance, 'logger', $this->silentLogger());
        $this->setProp($instance, 'filterEvaluator', $filter);
        $this->setProp($instance, 'fileUseInspector', new FileUseInspector($probes));
        $this->setProp($instance, 'fileUseUnknownReported', false);
        $this->setProp($instance, 'stagingSkipSet', new StagingSkipSet());
        $this->setProp($instance, 'taskEvaluatesFilters', $taskEvaluatesFilters);
        $this->setProp($instance, 'detailedMediaInfoCheck', $detailedMediaInfoCheck);
        if ($leavesDiscTreesWhole) {
            $classifier = self::createStub(MediaTypeClassifier::class);
            $classifier->method('getMediaKind')->willReturn(MediaKind::Movie);
            $titles = self::createStub(TitlePathResolver::class);
            $titles->method('getTitlePath')->willReturn($titlePath);
            $this->setProp($instance, 'filmDiscTrees', new FilmDiscTrees($classifier, new FilmFileRoleParser()));
            $this->setProp($instance, 'titlePathResolver', $titles);
        }

        $method = new ReflectionMethod(BatchItemProcessor::class, 'checkItem');

        /** @var ProcessOutcome|null $outcome */
        $outcome = $method->invoke($instance, $this->itemAt($path, 1));
        return $outcome;
    }

    private function checkUseConfig(bool $checkUse, bool $skipHidden = false): RunOptions
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isCheckFileUse')->willReturn($checkUse);
        $runOptions->method('isSkipHidden')->willReturn($skipHidden);
        $runOptions->method('isSkipProcessed')->willReturn(false);
        return $runOptions;
    }

    /**
     * A file that waits for its Detailed MediaInfo is settled by the pre-check, before it joins
     * a batch, and the outcome the check gives is the item's.
     */
    public function testAFileThatWaitsForItsDetailedMediaInfoIsLeftOutByThePreCheck(): void
    {
        $file = $this->createTemporaryFile('bip', 'bip.tmp');
        try {
            $waits = \App\Tasks\Batch\Results\ProcessOutcome::deferred(reason: 'It waits.');
            $check = $this->createMock(\App\Tasks\Batch\DetailedMediaInfoCheck::class);
            $check->expects(self::once())->method('outcomeFor')->willReturn($waits);

            self::assertSame($waits, $this->runCheckItem($this->checkUseConfig(checkUse: false), [], $file, detailedMediaInfoCheck: $check));
        } finally {
            @unlink($file);
        }
    }

    /**
     * Claims audit 2026-12-12, finding 11: a run's File Filters read the stored MediaInfo, and a
     * fast read stores a DTS-HD Master Audio track as plain DTS with no commercial name. A filter
     * for DTS-HD Master Audio must not leave such a file out as one the filter excluded, because
     * nobody knows yet that it is not one. It waits for its Detailed MediaInfo, which the run names.
     */
    public function testAFileAFilterWouldLeaveOutOnlyByAFastReadWaitsForItsDetailedMediaInfo(): void
    {
        $file = $this->createTemporaryFile('bip', 'bip.tmp');
        try {
            $runOptions = self::createStub(RunOptions::class);
            $runOptions->method('isCheckFileUse')->willReturn(false);
            $runOptions->method('getFilters')->willReturn(['mediainfo:Audio.Format_Commercial_IfAny=DTS-HD Master Audio']);
            $runOptions->method('isStartedByPersonOrSchedule')->willReturn(true);
            $service = self::createStub(MediaInfoService::class);
            $service->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject(new MediaInfoRecord(audioTracks: [new MediaInfoAudio(format: 'DTS')])));
            $service->method('bringStoredUpToDate')->willReturn(Result::successWithBool(false));
            $repository = self::createStub(MediaInfoRepository::class);
            $repository->method('fastReadTracks')->willReturn(Result::successWithArray([
                'audio' => [['format' => 'DTS', 'format_commercial_if_any' => '', 'channel_layout' => '', 'service_kind' => '']],
                'video' => [],
                'unreadable' => false,
            ]));
            $config = self::createStub(Config::class);
            $config->method('settingString')->willReturn('after');
            $check = new DetailedMediaInfoCheck($config, $runOptions, $repository, $service, new ResultHandler($this->silentLogger()), $this->silentLogger());
            $filters = new FilterEvaluator($runOptions, $service, $this->silentLogger(), new ResultHandler($this->silentLogger()), new LanguageMatcher(new LanguageUtils()));

            $outcome = $this->runCheckItem($runOptions, [], $file, detailedMediaInfoCheck: $check, filterEvaluator: $filters);

            self::assertInstanceOf(ProcessOutcome::class, $outcome);
            self::assertNotSame(FileReport::REASON_FILTERED, $outcome->report?->summary, 'Only a fast read says the track is not DTS-HD Master Audio.');
            self::assertTrue($outcome->isDeferred());
            self::assertSame(DetailedMediaInfoCheck::STILL_BEING_READ, $outcome->report?->summary);
        } finally {
            @unlink($file);
        }
    }

    /**
     * A file a filter lets in only by what a fast read stored waits too, such as a filter that keeps
     * every track but DTS-HD Master Audio and a DTS track a fast read did not open, because the task
     * would otherwise act on a file the filter is there to keep out.
     */
    public function testAFileAFilterLetsInOnlyByAFastReadWaitsForItsDetailedMediaInfo(): void
    {
        $file = $this->createTemporaryFile('bip', 'bip.tmp');
        try {
            $runOptions = self::createStub(RunOptions::class);
            $runOptions->method('isCheckFileUse')->willReturn(false);
            $runOptions->method('getFilters')->willReturn(['mediainfo:Audio.Format_Commercial_IfAny!=DTS-HD Master Audio']);
            $runOptions->method('isStartedByPersonOrSchedule')->willReturn(true);
            $service = self::createStub(MediaInfoService::class);
            $service->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject(new MediaInfoRecord(audioTracks: [new MediaInfoAudio(format: 'DTS')])));
            $service->method('bringStoredUpToDate')->willReturn(Result::successWithBool(false));
            $repository = self::createStub(MediaInfoRepository::class);
            $repository->method('fastReadTracks')->willReturn(Result::successWithArray([
                'audio' => [['format' => 'DTS', 'format_commercial_if_any' => '', 'channel_layout' => '', 'service_kind' => '']],
                'video' => [],
                'unreadable' => false,
            ]));
            $config = self::createStub(Config::class);
            $config->method('settingString')->willReturn('after');
            $check = new DetailedMediaInfoCheck($config, $runOptions, $repository, $service, new ResultHandler($this->silentLogger()), $this->silentLogger());
            $filters = new FilterEvaluator($runOptions, $service, $this->silentLogger(), new ResultHandler($this->silentLogger()), new LanguageMatcher(new LanguageUtils()));

            $outcome = $this->runCheckItem($runOptions, [], $file, detailedMediaInfoCheck: $check, filterEvaluator: $filters);

            self::assertInstanceOf(ProcessOutcome::class, $outcome, 'Only a fast read says the track is not DTS-HD Master Audio, so the task may not act on the file yet.');
            self::assertTrue($outcome->isDeferred());
            self::assertSame(DetailedMediaInfoCheck::STILL_BEING_READ, $outcome->report?->summary);
        } finally {
            @unlink($file);
        }
    }

    /**
     * A run nobody watches reads the file in detail when a filter on a fast-read field fails it,
     * and the filters then judge the detailed row: a file that passes goes on, and one that still
     * fails is excluded.
     */
    public function testAFileReadInDetailForTheFiltersIsJudgedAgainByThem(): void
    {
        $file = $this->createTemporaryFile('bip', 'bip.tmp');
        try {
            foreach ([[[false, true], null], [[false, false], FileReport::REASON_FILTERED]] as [$verdicts, $expected]) {
                $filters = self::createStub(FilterEvaluator::class);
                $filters->method('passesFilters')->willReturnOnConsecutiveCalls(...$verdicts);
                $filters->method('detailedMediaInfoNeed')->willReturn(DetailedMediaInfoNeed::ofEveryTrack(DetailedMediaInfoField::AudioFormat));
                $check = $this->createMock(DetailedMediaInfoCheck::class);
                $check->expects(self::once())->method('outcomeForNeed')->willReturn(null);
                $check->method('outcomeFor')->willReturn(null);

                $outcome = $this->runCheckItem($this->checkUseConfig(checkUse: false), [], $file, detailedMediaInfoCheck: $check, filterEvaluator: $filters);

                self::assertSame($expected, $outcome?->report?->summary);
            }
        } finally {
            @unlink($file);
        }
    }

    /** A filter on no field a fast read can get wrong excludes the file without asking about its Detailed MediaInfo. */
    public function testAFilterOnAnotherFieldExcludesTheFileAtOnce(): void
    {
        $file = $this->createTemporaryFile('bip', 'bip.tmp');
        try {
            $filters = self::createStub(FilterEvaluator::class);
            $filters->method('passesFilters')->willReturn(false);
            $filters->method('detailedMediaInfoNeed')->willReturn(DetailedMediaInfoNeed::none());
            $check = $this->createMock(DetailedMediaInfoCheck::class);
            $check->expects(self::never())->method('outcomeForNeed');
            $check->expects(self::never())->method('outcomeFor');

            $outcome = $this->runCheckItem($this->checkUseConfig(checkUse: false), [], $file, detailedMediaInfoCheck: $check, filterEvaluator: $filters);

            self::assertSame(FileReport::REASON_FILTERED, $outcome?->report?->summary);
        } finally {
            @unlink($file);
        }
    }

    /** A file the run leaves out for another reason is never asked about, so it pays for no detailed read. */
    public function testAFileTheFiltersLeaveOutIsNeverAskedAboutItsDetailedMediaInfo(): void
    {
        $file = $this->createTemporaryFile('bip', 'bip.tmp');
        try {
            $check = $this->createMock(\App\Tasks\Batch\DetailedMediaInfoCheck::class);
            $check->expects(self::never())->method('outcomeFor');

            $outcome = $this->runCheckItem($this->checkUseConfig(checkUse: false), [], $file, filterPasses: false, detailedMediaInfoCheck: $check);

            self::assertInstanceOf(ProcessOutcome::class, $outcome);
            self::assertTrue($outcome->isSkipped());
        } finally {
            @unlink($file);
        }
    }

    public function testAnInUseVerdictSkipsTheItem(): void
    {
        $file = $this->createTemporaryFile('bip', 'bip.tmp');
        try {
            $outcome = $this->runCheckItem(
                $this->checkUseConfig(checkUse: true),
                [new FixedVerdictProbe(FileUseVerdict::inUse('Tdarr', 'Tdarr has it staged or queued', FileUseCause::ProcessingQueue, connectionType: 'tdarr'))],
                $file,
            );

            self::assertInstanceOf(ProcessOutcome::class, $outcome);
            self::assertTrue($outcome->isSkipped());
            self::assertSame(['Deferred: Tdarr has it staged or queued.'], $this->normalRecords->messages());
            self::assertSame(\App\Core\Models\LogLevel::Info, $this->normalRecords->records[0]->level);
            self::assertSame([], $this->normalEvents->drain());
            self::assertSame(FileUseCause::ProcessingQueue, $outcome->deferredCause);
            self::assertSame('tdarr', $outcome->deferredConnectionType);
            self::assertSame('Deferred: Tdarr has it staged or queued', $outcome->report?->summary);
        } finally {
            @unlink($file);
        }
    }

    /**
 * An Unknown (a probe's source went dark. E.g. Tdarr is unreachable) must NOT
 * skip. The local probes still answer for every file and the claim-time recheck
 * still guards the mutation, so withholding the whole library because one
 * ancillary source is down would turn an outage into a task that does nothing.
 */
    public function testAnUnknownVerdictProcessesTheItemRatherThanWithholdingTheLibrary(): void
    {
        $file = $this->createTemporaryFile('bip', 'bip.tmp');
        try {
            $outcome = $this->runCheckItem(
                $this->checkUseConfig(checkUse: true),
                [new FixedVerdictProbe(FileUseVerdict::unknown('Tdarr', 'Tdarr did not answer'))],
                $file,
            );

            self::assertNull($outcome, 'an unanswerable probe must not become a skip');
        } finally {
            @unlink($file);
        }
    }

    /**
     * A file whose folder an earlier item renamed is checked where it is now, not skipped. It
     * has moved already, so its use is not asked, and a deferral would leave its row behind.
     */
    public function testAFileAnEarlierItemMovedIsCheckedWhereItIsNow(): void
    {
        $dir = $this->createTemporaryDirectory('bip-relocated');
        mkdir($dir . '/Show Renamed');
        file_put_contents($dir . '/Show Renamed/e2.mkv', 'video');
        $processor = self::createStubForIntersectionOfInterfaces([ProcessorInterface::class, RelocatesSourcesInterface::class]);
        $processor->method('relocatedSource')->willReturnCallback(
            static fn(string $path): ?string => $path === $dir . '/Show/e2.mkv' ? $dir . '/Show Renamed/e2.mkv' : null,
        );
        self::assertInstanceOf(ProcessorInterface::class, $processor);
        $probe = new FixedVerdictProbe(FileUseVerdict::inUse('mtime', 'modified 1s ago', FileUseCause::RecentModification));

        $moved = $this->runCheckItem($this->checkUseConfig(checkUse: true), [$probe], $dir . '/Show/e2.mkv', processor: $processor);
        $gone = $this->runCheckItem($this->checkUseConfig(checkUse: false), [], $dir . '/Show/e3.mkv', processor: $processor);

        self::assertNull($moved);
        self::assertSame(0, $probe->calls);
        self::assertInstanceOf(ProcessOutcome::class, $gone);
        self::assertSame(FileReport::REASON_NOT_FOUND, $gone->report?->summary);
    }

    public function testTheInUseCheckIsNotConsultedWhenTheOptionIsOff(): void
    {
        $file = $this->createTemporaryFile('bip', 'bip.tmp');
        try {
            $probe = new FixedVerdictProbe(FileUseVerdict::inUse('mtime', 'modified 1s ago'));

            $outcome = $this->runCheckItem($this->checkUseConfig(checkUse: false), [$probe], $file);

            self::assertNull($outcome);
            self::assertSame(0, $probe->calls, 'the option off means no probe cost at all');
        } finally {
            @unlink($file);
        }
    }

    /**
     * skip_hidden is independent of the in-use check. Turning off
     * "check file in use" must not turn off hidden-file skipping.
     */
    /** @return iterable<string, array{bool, ?string}> */
    public static function filterGates(): iterable
    {
        yield 'a task that leaves the conditions to the engine' => [false, FileReport::REASON_FILTERED];
        yield 'a task that tests the conditions itself' => [true, null];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('filterGates')]
    public function testAFileThatFailsTheConditionsReachesOnlyATaskThatTestsThem(bool $taskEvaluatesFilters, ?string $summary): void
    {
        $dir = $this->createTemporaryDirectory('bip-filter');
        $path = $dir . DIRECTORY_SEPARATOR . 'Film.mkv';
        touch($path);

        $outcome = $this->runCheckItem($this->checkUseConfig(checkUse: false, skipHidden: false), [], $path, filterPasses: false, taskEvaluatesFilters: $taskEvaluatesFilters);

        self::assertSame($summary, $outcome?->report?->summary);
    }

    public function testHiddenFilesAreSkippedEvenWithTheInUseCheckOff(): void
    {
        $dir = $this->createTemporaryDirectory('bip-hidden');
        $hidden = $dir . DIRECTORY_SEPARATOR . '.Film.mkv';
        touch($hidden);

        try {
            $outcome = $this->runCheckItem(
                $this->checkUseConfig(checkUse: false, skipHidden: true),
                [],
                $hidden,
            );

            self::assertInstanceOf(ProcessOutcome::class, $outcome);
            self::assertTrue($outcome->isSkipped());
            self::assertSame(['The hidden file is skipped.'], $this->normalRecords->messages());
            self::assertSame(\App\Core\Models\LogLevel::Info, $this->normalRecords->records[0]->level);
            self::assertSame([], $this->normalEvents->drain());
        } finally {
            @unlink($hidden);
            @rmdir($dir);
        }
    }

    /**
     * Edit Subtitles writes into the copy that waits in Staged Files, whose name starts with a dot so
     * that no media server lists it. Only a plan names such a file, so the run is meant for it.
     */
    public function testAFileThatWaitsInStagedFilesIsNoHiddenFile(): void
    {
        $dir = $this->createTemporaryDirectory('bip-waiting') . DIRECTORY_SEPARATOR . \App\Core\Files\TempDirectoryNames::OUTPUT;
        mkdir($dir);
        $waiting = $dir . DIRECTORY_SEPARATOR . \App\Core\Files\TempDirectoryNames::waitingName('Film', '.7be41a0c.mkv');
        touch($waiting);

        self::assertNotInstanceOf(ProcessOutcome::class, $this->runCheckItem($this->checkUseConfig(checkUse: false, skipHidden: true), [], $waiting));
    }

    public function testHiddenFilesPassWhenSkipHiddenIsOff(): void
    {
        $dir = $this->createTemporaryDirectory('bip-hidden');
        $hidden = $dir . DIRECTORY_SEPARATOR . '.Film.mkv';
        touch($hidden);

        try {
            $outcome = $this->runCheckItem(
                $this->checkUseConfig(checkUse: false, skipHidden: false),
                [],
                $hidden,
            );

            self::assertNull($outcome);
        } finally {
            @unlink($hidden);
            @rmdir($dir);
        }
    }

    public function testATaskThatLeavesDiscTreesWholeSkipsAFilmsDiscClipWithItsReason(): void
    {
        $title = $this->createTemporaryDirectory('bip-disc') . DIRECTORY_SEPARATOR . 'The Kid (1921)';
        $clip = $title . DIRECTORY_SEPARATOR . 'BDMV' . DIRECTORY_SEPARATOR . 'STREAM' . DIRECTORY_SEPARATOR . '00800.m2ts';
        $feature = $title . DIRECTORY_SEPARATOR . 'The Kid (1921).mkv';
        mkdir(dirname($clip), 0777, true);
        touch($clip);
        touch($feature);

        $skipped = $this->runCheckItem($this->checkUseConfig(checkUse: false), [], $clip, leavesDiscTreesWhole: true, titlePath: $title);
        $passed = $this->runCheckItem($this->checkUseConfig(checkUse: false), [], $feature, leavesDiscTreesWhole: true, titlePath: $title);

        self::assertInstanceOf(ProcessOutcome::class, $skipped);
        self::assertSame([true, FileReport::REASON_DISC_TREE, null], [$skipped->isSkipped(), $skipped->report?->summary, $passed]);
    }

    public function testATaskThatTakesTheTreeWholeProcessesADiscClip(): void
    {
        $title = $this->createTemporaryDirectory('bip-disc') . DIRECTORY_SEPARATOR . 'The Kid (1921)';
        $clip = $title . DIRECTORY_SEPARATOR . 'BDMV' . DIRECTORY_SEPARATOR . 'STREAM' . DIRECTORY_SEPARATOR . '00800.m2ts';
        mkdir(dirname($clip), 0777, true);
        touch($clip);

        self::assertNull($this->runCheckItem($this->checkUseConfig(checkUse: false), [], $clip));
    }


    // processBatchPaths(). The path-keyed fast --skip-processed lane


    /**
 * A file whose CURRENT path is in the processed map must skip at the very top
 * of the file loop: no TaskRunFile is ever constructed, the id-keyed set is
 * never loaded, and the skip still counts and converges. Group accounting by
 * path, ProcessState skip tally, and a status-only 'skipped' entry through the
 * deferred buffer. Kills: moving the check back behind item construction (the
 * regression that made an all-skipped 34k-file run take minutes).
 */
    public function testPathMappedFilesSkipBeforeAnyItemConstruction(): void
    {
        $p1 = '/lib/Show/S01E01.mkv';
        $p2 = '/lib/Show/S01E02.mkv';

        $history = $this->createMock(TaskRunHistory::class);
        $history->method('currentTaskKey')->willReturn('the-task');
        $history->expects($this->once())->method('fetchProcessedAmong')
            ->with('the-task', [$p1, $p2])
            ->willReturn(Result::successWithArray([$p1 => [41, true], $p2 => [42, true]]));
        $history->expects($this->never())->method('wasProcessedBefore');
        $seen = null;
        $history->expects($this->once())->method('addResolvedBatch')
            ->willReturnCallback(static function (array $entries) use (&$seen): Result {
                $seen = $entries;
                return Result::successWithArray([]);
            });

        $factory = $this->createMock(TaskRunFileFactory::class);
        $factory->expects($this->never())->method('createTaskRunFile');

        $groupPaths = [];
        $groupTracker = self::createStub(GroupCompletionTracker::class);
        $groupTracker->method('markGroupFileDoneByPath')
            ->willReturnCallback(static function (string $path) use (&$groupPaths): void {
                $groupPaths[] = $path;
            });

        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isSkipProcessed')->willReturn(true);
        $runOptions->method('isShowProgress')->willReturn(false);

        $state = new ProcessState();
        $instance = $this->fastLaneInstance($runOptions, $history, $factory, $groupTracker, $state);
        $instance->followRunOrder([$p1, $p2]);

        $method = new ReflectionMethod(BatchItemProcessor::class, 'processBatchPaths');
        $method->invoke($instance, [$p1], BatchMode::SINGLE, 'fast-lane');
        $method->invoke($instance, [$p2], BatchMode::SINGLE, 'fast-lane');
        $instance->flushDeferredResolutions();

        // Each carries the skip's reason, so the task monitor says why beside the file.
        $reason = '{"v":1,"summary":"Already processed by this task","details":[]}';
        self::assertSame(
            [
                ['mediaFileId' => 41, 'status' => 'skipped', 'writeHistory' => false, 'matched' => null, 'report' => $reason, 'effect' => null, 'keepDetail' => false],
                ['mediaFileId' => 42, 'status' => 'skipped', 'writeHistory' => false, 'matched' => null, 'report' => $reason, 'effect' => null, 'keepDetail' => false],
            ],
            $seen,
            'both files converge as skipped dispositions through the buffer',
        );
        self::assertSame(2, $state->getTotalSkipped());
        self::assertSame([$p1, $p2], $groupPaths, 'group totals stay accurate via the path variant');
    }

    /**
     * The loop reports the file after the settled ones, the count the post-item tick reports.
     * Its own position runs a batch ahead, so beside the settled count the dashboard would
     * jump back and forth.
     */
    public function testTheLoopTickReportsTheFileAfterTheSettledOnes(): void
    {
        $history = self::createStub(TaskRunHistory::class);
        $history->method('currentTaskKey')->willReturn('the-task');
        $history->method('fetchProcessedAmong')->willReturn(Result::successWithArray(['/lib/A.mkv' => [41, true], '/lib/B.mkv' => [42, true]]));
        $history->method('addResolvedBatch')->willReturn(Result::successWithArray([]));
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isSkipProcessed')->willReturn(true);

        $state = new ProcessState();
        $state->setTotalItems(10);
        $state->incrementTotalEvaluated();
        $state->incrementTotalFailed();
        $state->incrementTotalSkipped();
        $ticks = [];
        $listener = self::createStub(BatchProgressListener::class);
        $listener->method('onFileProgress')->willReturnCallback(static function (string $path, int $current) use (&$ticks): void {
            $ticks[] = $current;
        });
        $instance = $this->fastLaneInstance($runOptions, $history, self::createStub(TaskRunFileFactory::class), self::createStub(GroupCompletionTracker::class), $state, listener: $listener);

        (new ReflectionMethod(BatchItemProcessor::class, 'processBatchPaths'))->invoke($instance, ['/lib/A.mkv', '/lib/B.mkv'], BatchMode::SINGLE, 'loop');

        self::assertSame([4, 5], $ticks, '3 settled earlier, then each fast skip settles one more');
    }

    /**
 * A path NOT in the map falls through to normal item construction. The map
 * gates the fast lane only, it never swallows unprocessed files.
 */
    public function testPathMapMissFallsThroughToItemConstruction(): void
    {
        $miss = '/lib/Show/S01E03.mkv';

        $history = self::createStub(TaskRunHistory::class);
        $history->method('currentTaskKey')->willReturn('the-task');
        $history->method('fetchProcessedAmong')
            ->willReturn(Result::successWithArray(['/lib/Show/S01E01.mkv' => [41, true], $miss => [43, false]]));

        $factory = $this->createMock(TaskRunFileFactory::class);
        // Halting item construction right here keeps the test scoped to the gate:
        // the loop's catch marks the file done by path and moves on.
        $factory->expects($this->once())->method('createTaskRunFile')
            ->with($miss)
            ->willThrowException(new NotFoundException('halt after the gate'));

        $groupTracker = $this->createMock(GroupCompletionTracker::class);
        $groupTracker->expects($this->once())->method('markGroupFileDoneByPath')->with($miss);

        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isSkipProcessed')->willReturn(true);
        $runOptions->method('isShowProgress')->willReturn(false);

        $state = new ProcessState();
        $instance = $this->fastLaneInstance($runOptions, $history, $factory, $groupTracker, $state);

        $method = new ReflectionMethod(BatchItemProcessor::class, 'processBatchPaths');
        $method->invoke($instance, [$miss], BatchMode::SINGLE, 'fast-lane-miss');

        self::assertSame(0, $state->getTotalSkipped(), 'a map miss is not a skip');
    }

    /** A run in which nothing moved never asks where a file went, so it costs the database nothing. */
    public function testAFileAtItsPlaceIsNeverLookedUp(): void
    {
        $file = $this->createTemporaryDirectory('at-its-place') . '/S01E01.mkv';
        touch($file);
        $factory = $this->createMock(TaskRunFileFactory::class);
        $factory->expects($this->once())->method('createTaskRunFile')->willThrowException(new NotFoundException('halt after the gate'));
        $follower = $this->createMock(MovedFileFollower::class);
        $follower->expects($this->never())->method('follow');
        $listener = $this->createMock(BatchProgressListener::class);
        $listener->expects($this->never())->method('listedFileId');
        $runOptions = self::createStub(RunOptions::class);
        $instance = $this->fastLaneInstance($runOptions, self::createStub(TaskRunHistory::class), $factory, self::createStub(GroupCompletionTracker::class), new ProcessState(), listener: $listener, movedFileFollower: $follower);

        new ReflectionMethod(BatchItemProcessor::class, 'processBatchPaths')->invoke($instance, [$file], BatchMode::SINGLE, 'nothing-moved');
    }

    // processBatchPaths(). A file outside every library


    /**
     * A file whose title path is empty is outside every library. It is skipped at the top of
     * the loop, before a TaskRunFile exists, so nothing registers it, and it is counted in the
     * named subset the closing sentence reads. The check comes before the processed-memory
     * lane, so a file processed while it was misfiled still counts as outside.
     */
    public function testAFileOutsideEveryLibrarySkipsBeforeAnyItemConstruction(): void
    {
        $outside = '/elsewhere/corpus/a.srt';

        $history = $this->createMock(TaskRunHistory::class);
        $history->method('currentTaskKey')->willReturn('the-task');
        $history->method('fetchProcessedAmong')->willReturn(Result::successWithArray([$outside => [41, true]]));
        $history->expects($this->never())->method('addResolvedBatch');

        $factory = $this->createMock(TaskRunFileFactory::class);
        $factory->expects($this->never())->method('createTaskRunFile');

        $groupTracker = $this->createMock(GroupCompletionTracker::class);
        $groupTracker->expects($this->once())->method('markGroupFileDoneByPath')->with($outside);

        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isSkipProcessed')->willReturn(true);
        $runOptions->method('getDirectories')->willReturn([]);

        $state = new ProcessState();
        $instance = $this->fastLaneInstance($runOptions, $history, $factory, $groupTracker, $state, $this->titlePaths([]));

        $method = new ReflectionMethod(BatchItemProcessor::class, 'processBatchPaths');
        $method->invoke($instance, [$outside], BatchMode::SINGLE, 'outside');
        $instance->flushDeferredResolutions();

        self::assertSame(1, $state->getTotalSkipped());
        self::assertSame(1, $state->getTotalSkippedOutsideLibrary());
    }

    /** An untracked outside file converges its path-keyed job_files row with the reason. */
    public function testAnUntrackedOutsideFileIsResolvedByPathWithItsReason(): void
    {
        $outside = '/elsewhere/corpus/a.srt';

        $lifecycle = $this->createMock(TaskJobLifecycleRepository::class);
        $lifecycle->expects($this->once())->method('updateJobFileStatusByPath')
            ->with(7, $outside, 'skipped', '{"v":1,"summary":"Outside every library","details":[]}')
            ->willReturn(Result::successWithInt(1, 'updated'));

        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn([]);

        $instance = $this->fastLaneInstance(
            $runOptions,
            self::createStub(TaskRunHistory::class),
            self::createStub(TaskRunFileFactory::class),
            self::createStub(GroupCompletionTracker::class),
            new ProcessState(),
            $this->titlePaths([]),
            7,
        );
        $this->setProp($instance, 'taskJobLifecycleRepository', $lifecycle);

        $method = new ReflectionMethod(BatchItemProcessor::class, 'processBatchPaths');
        $method->invoke($instance, [$outside], BatchMode::SINGLE, 'outside');
    }

    /**
     * A tracked outside file, such as one the empty-path title already holds, converges its
     * id-keyed row through the buffer, because its seed row carries no path.
     */
    public function testATrackedOutsideFileIsResolvedByIdWithItsReason(): void
    {
        $outside = '/elsewhere/corpus/a.srt';

        $history = $this->createMock(TaskRunHistory::class);
        $seen = null;
        $history->expects($this->once())->method('addResolvedBatch')
            ->willReturnCallback(static function (array $entries) use (&$seen): Result {
                $seen = $entries;
                return Result::successWithArray([]);
            });

        $repo = self::createStub(MediaFileScopeRepository::class);
        $repo->method('countLiveFilesByPathPrefix')->willReturn(Result::successWithInt(1, 'counted'));
        $repo->method('findLiveFilesByPathPrefix')
            ->willReturn(Result::successWithArray([$outside => ['media_file_id' => 88]]));

        $lifecycle = $this->createMock(TaskJobLifecycleRepository::class);
        $lifecycle->expects($this->never())->method('updateJobFileStatusByPath');

        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn(['/elsewhere/corpus']);

        $instance = $this->fastLaneInstance(
            $runOptions,
            $history,
            self::createStub(TaskRunFileFactory::class),
            self::createStub(GroupCompletionTracker::class),
            new ProcessState(),
            $this->titlePaths([]),
            7,
        );
        $this->setProp($instance, 'mediaFileScopeRepository', $repo);
        $this->setProp($instance, 'taskJobLifecycleRepository', $lifecycle);

        $method = new ReflectionMethod(BatchItemProcessor::class, 'processBatchPaths');
        $method->invoke($instance, [$outside], BatchMode::SINGLE, 'outside');
        $instance->flushDeferredResolutions();

        self::assertSame(
            [['mediaFileId' => 88, 'status' => 'skipped', 'writeHistory' => false, 'matched' => null,
                'report' => '{"v":1,"summary":"Outside every library","details":[]}', 'effect' => null, 'keepDetail' => false]],
            $seen,
        );
    }

    /**
     * A protected file is skipped before anything is built for it: by its row when the library
     * holds it, and by its path when no scan has read it. Neither one is registered.
     */
    public function testAProtectedFileIsSkippedWithItsPolicy(): void
    {
        $tracked = '/lib/Protected/A.mkv';
        $unread = '/lib/Protected/B.mkv';
        $fixture = new TitleTagPolicyFixture();
        $fixture->protect($tracked, titlePath: '/lib/Protected');

        $history = $this->createMock(TaskRunHistory::class);
        $seen = [];
        $history->expects($this->once())->method('addResolvedBatch')->willReturnCallback(static function (array $entries) use (&$seen): Result {
            /** @var list<array{mediaFileId: int, report: string|null}> $entries */
            foreach ($entries as $entry) {
                $seen[] = ['mediaFileId' => $entry['mediaFileId'], 'report' => $entry['report']];
            }

            return Result::successWithArray([]);
        });
        $report = '{"v":1,"summary":"Protected by the safety policy \\"Keep it\\"","details":[]}';
        $lifecycle = $this->createMock(TaskJobLifecycleRepository::class);
        $lifecycle->expects($this->once())->method('updateJobFileStatusByPath')
            ->with(7, $unread, 'skipped', $report)
            ->willReturn(Result::successWithInt(1));
        $factory = $this->createMock(TaskRunFileFactory::class);
        $factory->expects($this->never())->method('createTaskRunFile');
        $groups = $this->createMock(GroupCompletionTracker::class);
        $groups->expects($this->exactly(2))->method('markGroupFileDoneByPath');
        $state = new ProcessState();
        $instance = $this->fastLaneInstance(self::createStub(RunOptions::class), $history, $factory, $groups, $state, jobId: 7, titleTagPolicies: $fixture->service);
        $this->setProp($instance, 'taskJobLifecycleRepository', $lifecycle);

        (new ReflectionMethod(BatchItemProcessor::class, 'processBatchPaths'))->invoke($instance, [$tracked, $unread], BatchMode::SINGLE, 'protected');
        $instance->flushDeferredResolutions();

        self::assertSame([['mediaFileId' => 1, 'report' => $report]], $seen);
        self::assertSame([2, ['Keep it' => 2]], [$state->getTotalSkipped(), $state->getProtectedBy()]);
    }

    /** A file whose policies cannot be read fails, so nothing is changed on an answer nobody has. */
    public function testAFileFailsWhenTheSafetyPoliciesCannotBeRead(): void
    {
        $fixture = new TitleTagPolicyFixture();
        $fixture->db->exec('DROP TABLE tag_definition_titles');
        $fixture->db->exec('DROP TABLE tag_definition_tags');
        $fixture->db->exec('DROP TABLE tag_definitions');
        $lifecycle = $this->createMock(TaskJobLifecycleRepository::class);
        $lifecycle->expects($this->once())->method('updateJobFileStatusByPath')
            ->with(7, '/lib/A/A.mkv', 'failed', self::stringContains('Could not read the safety policies'))
            ->willReturn(Result::successWithInt(1));
        $factory = $this->createMock(TaskRunFileFactory::class);
        $factory->expects($this->never())->method('createTaskRunFile');
        $state = new ProcessState();
        $instance = $this->fastLaneInstance(self::createStub(RunOptions::class), self::createStub(TaskRunHistory::class), $factory, self::createStub(GroupCompletionTracker::class), $state, jobId: 7, titleTagPolicies: $fixture->service);
        $this->setProp($instance, 'taskJobLifecycleRepository', $lifecycle);

        (new ReflectionMethod(BatchItemProcessor::class, 'processBatchPaths'))->invoke($instance, ['/lib/A/A.mkv'], BatchMode::SINGLE, 'unreadable');

        self::assertSame(1, $state->getTotalFailed());
    }

    /**
     * Import Files accepts outside paths, so its source outside every library becomes an item
     * rather than a skip. The item has no identity, so nothing registers the file. The path
     * here is not on disk, which ends the item at the not-found check.
     */
    public function testATaskThatAcceptsOutsidePathsTakesAnOutsideFileAsAnItem(): void
    {
        $outside = '/elsewhere/downloads/a.mkv';

        $factory = $this->createMock(TaskRunFileFactory::class);
        $factory->expects($this->once())->method('createTaskRunFile')->with($outside)
            ->willReturn(new TaskRunFile($outside));

        $registrar = $this->createMock(LiveFileRegistrar::class);
        $registrar->expects($this->never())->method('register');

        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn([]);

        $state = new ProcessState();
        $instance = $this->fastLaneInstance(
            $runOptions,
            self::createStub(TaskRunHistory::class),
            $factory,
            self::createStub(GroupCompletionTracker::class),
            $state,
            $this->titlePaths([]),
            acceptsOutsideLibraryPaths: true,
        );
        $this->setProp($instance, 'liveFileRegistrar', $registrar);

        $method = new ReflectionMethod(BatchItemProcessor::class, 'processBatchPaths');
        $method->invoke($instance, [$outside], BatchMode::SINGLE, 'import');

        self::assertSame([1, 0], [$state->getTotalSkipped(), $state->getTotalSkippedOutsideLibrary()]);
    }

    /**
     * Edit Subtitle Files takes an SRT file that waits in Staged Files in a Custom Folder, outside
     * every library, as an item, because Save in Edit Cues writes it there, and it is asked about
     * each outside file, so every other file outside every library is still skipped. The waiting
     * path here is not on disk, which ends its item at the not-found check.
     */
    public function testATaskThatTakesSomeFilesOutsideLibrariesTakesOnlyThoseAsItems(): void
    {
        $waiting = '/work/.tmp/Show.1a2b3c4d.srt';
        $other = '/work/.tmp/Other.srt';

        $factory = $this->createMock(TaskRunFileFactory::class);
        $factory->expects($this->once())->method('createTaskRunFile')->with($waiting)
            ->willReturn(new TaskRunFile($waiting));

        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn([]);

        $processor = self::createStubForIntersectionOfInterfaces([ProcessorInterface::class, \App\Tasks\Batch\Contracts\TakesFilesOutsideLibrariesInterface::class]);
        $processor->method('takesFileOutsideLibraries')->willReturnCallback(static fn(string $path): bool => $path === $waiting);
        self::assertInstanceOf(ProcessorInterface::class, $processor);
        $state = new ProcessState();
        $instance = $this->fastLaneInstance(
            $runOptions,
            self::createStub(TaskRunHistory::class),
            $factory,
            self::createStub(GroupCompletionTracker::class),
            $state,
            $this->titlePaths([]),
            processor: $processor,
        );

        $method = new ReflectionMethod(BatchItemProcessor::class, 'processBatchPaths');
        $method->invoke($instance, [$waiting, $other], BatchMode::SINGLE, 'edit');
        $instance->flushDeferredResolutions();

        self::assertSame([2, 1], [$state->getTotalSkipped(), $state->getTotalSkippedOutsideLibrary()], 'only the other file is skipped as outside');
    }

    /**
     * A library made of the outside folder after the undo was launched has read no file of it yet. The
     * file goes back under the record it had, so nothing looks it up or registers it where it is first. The
     * path is not on disk, which ends its item at the not-found check.
     */
    public function testAFileThatIsTakenBackIsNotRegisteredWhereItIs(): void
    {
        $returning = '/elsewhere/Show/Show.S01E01.mkv';
        $item = new TaskRunFile($returning);
        $factory = self::createStub(TaskRunFileFactory::class);
        $factory->method('createTaskRunFile')->willReturn($item);
        $registrar = $this->createMock(LiveFileRegistrar::class);
        $registrar->expects($this->never())->method('register');
        $registrar->expects($this->never())->method('lastKnown');
        $processor = self::createStubForIntersectionOfInterfaces([ProcessorInterface::class, \App\Tasks\Batch\Contracts\TakesFilesBackInterface::class]);
        $processor->method('takesFileOutsideLibraries')->willReturn(true);
        self::assertInstanceOf(ProcessorInterface::class, $processor);
        $instance = $this->fastLaneInstance(
            self::createStub(RunOptions::class),
            self::createStub(TaskRunHistory::class),
            $factory,
            self::createStub(GroupCompletionTracker::class),
            new ProcessState(),
            $this->titlePaths([$returning => dirname($returning)]),
            processor: $processor,
        );
        $this->setProp($instance, 'liveFileRegistrar', $registrar);

        (new ReflectionMethod(BatchItemProcessor::class, 'processBatchPaths'))->invoke($instance, [$returning], BatchMode::SINGLE, 'move');

        self::assertNull($item->getMediaFileId());
    }

    /**
     * An imported file has no media_files id, and the run listed it by its path, so its result
     * lands on the row for that path. Keyed on the id alone, the row kept its seed state.
     */
    public function testAResultWithNoIdentityIsWrittenToTheRowForItsPath(): void
    {
        $source = '/elsewhere/downloads/a.mkv';

        $history = self::createStub(TaskRunHistory::class);
        $history->method('add')->willReturn(Result::noOp('Skipping: no media_file_id.'));

        $lifecycle = $this->createMock(TaskJobLifecycleRepository::class);
        $lifecycle->expects($this->never())->method('updateJobFileStatus');
        $lifecycle->expects($this->once())->method('updateJobFileStatusByPath')
            ->with(7, $source, 'evaluated', null, null, JobFileEffect::Changed)
            ->willReturn(Result::successWithInt(3, 'written'));

        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isDryRun')->willReturn(false);

        $reflection = new \ReflectionClass(BatchItemProcessor::class);
        /** @var BatchItemProcessor $instance */
        $instance = $reflection->newInstanceWithoutConstructor();
        $this->setProp($instance, 'lostDolbyVisionRecords', null);
        $this->setProp($instance, 'processorInterface', self::createStub(ProcessorInterface::class));
        $this->setProp($instance, 'runOptions', $runOptions);
        $this->setProp($instance, 'processState', new ProcessState());
        $this->setProp($instance, 'progressListener', new NullBatchProgressListener());
        $this->setProp($instance, 'logger', $this->silentLogger());
        $this->setProp($instance, 'jobId', 7);
        $this->setProp($instance, 'runHistoryIds', []);
        $this->setProp($instance, 'outputIsProcessed', false);
        $this->setProp($instance, 'taskRunHistory', $history);
        $this->setProp($instance, 'taskJobLifecycleRepository', $lifecycle);
        $this->setProp($instance, 'stagedOutputHolder', self::createStub(StagedOutputHolder::class));

        $item = new TaskRunFile($source);
        $item->setItemDataValue('__originalPath', $source);
        (new ReflectionMethod(BatchItemProcessor::class, 'countAndPersistOutcome'))->invoke($instance, $item, ProcessOutcome::changed());
    }

    /**
     * A file that came back to the library was listed by its path, because it had no record when the
     * run listed its files. Its row takes the id the file has again before its result is written, so
     * the run shows one row for the file and not two.
     */
    public function testAFileThatCameBackKeepsItsOneRowInTheRunsList(): void
    {
        $source = '/elsewhere/Show/Show.S01E01.mkv';
        $order = [];
        $lifecycle = $this->createMock(TaskJobLifecycleRepository::class);
        $lifecycle->expects($this->once())->method('rebindJobFileByPath')->with(7, $source, 5)->willReturnCallback(static function () use (&$order): Result {
            $order[] = 'bound';

            return Result::successWithInt(1);
        });
        $lifecycle->expects($this->once())->method('updateJobFileStatus')->willReturnCallback(static function () use (&$order): Result {
            $order[] = 'written';

            return Result::successWithInt(3);
        });
        $history = self::createStub(TaskRunHistory::class);
        $history->method('add')->willReturn(Result::noOp(''));
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isDryRun')->willReturn(false);
        /** @var BatchItemProcessor $instance */
        $instance = (new \ReflectionClass(BatchItemProcessor::class))->newInstanceWithoutConstructor();
        $item = new TaskRunFile($source);
        $item->setItemDataValue('__originalPath', $source);
        $item->setItemDataValue(OutputFileReconciler::TAKEN_BACK_ITEM, 1_700_000_000);
        foreach ([
            'processorInterface' => self::createStub(ProcessorInterface::class), 'runOptions' => $runOptions, 'processState' => new ProcessState(),
            'progressListener' => new NullBatchProgressListener(), 'logger' => $this->silentLogger(), 'jobId' => 7,
            'runHistoryIds' => [spl_object_id($item) => ['inputId' => 5, 'outputId' => 5]], 'outputIsProcessed' => false, 'taskRunHistory' => $history,
            'taskJobLifecycleRepository' => $lifecycle, 'stagedOutputHolder' => self::createStub(StagedOutputHolder::class),
            'resultHandler' => new ResultHandler(self::createStub(LoggerInterface::class)),
        ] as $name => $value) {
            $this->setProp($instance, $name, $value);
        }

        (new ReflectionMethod(BatchItemProcessor::class, 'countAndPersistOutcome'))->invoke($instance, $item, ProcessOutcome::changed());

        self::assertSame(['bound', 'written'], $order);
    }

    /**
     * A title path resolver answering from a fixed map, and '' for any path it does not name,
     * which is how a file outside every library resolves.
     *
     * @param array<string, string> $titlePaths
     */
    private function titlePaths(array $titlePaths): TitlePathResolver
    {
        $resolver = self::createStub(TitlePathResolver::class);
        $resolver->method('getTitlePath')
            ->willReturnCallback(static fn(string $path): string => $titlePaths[$path] ?? '');

        return $resolver;
    }

    /** A title path resolver that places every file in a library, at its own folder. */
    private function insideEveryLibrary(): TitlePathResolver
    {
        $resolver = self::createStub(TitlePathResolver::class);
        $resolver->method('getTitlePath')->willReturnCallback(static fn(string $path): string => dirname($path));

        return $resolver;
    }

    /** The paths after a Stop are left without a row of their own, and the worker records them as canceled. */
    public function testAStopAskedLeavesTheLaterPathsOfABatchUnresolved(): void
    {
        $repository = self::createStub(\App\Tasks\Jobs\TaskJobLifecycleRepository::class);
        $repository->method('updateDeadline')->willReturn(Result::successWithInt(1));
        $repository->method('isCancelRequested')->willReturn(Result::successWithBool(true));
        $deadline = new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock());
        $deadline->bindJob(7, $repository, new ResultHandler(self::createStub(LoggerInterface::class)));
        $history = $this->createMock(TaskRunHistory::class);
        $history->expects($this->never())->method('addResolvedBatch');
        $factory = $this->createMock(TaskRunFileFactory::class);
        $factory->expects($this->never())->method('createTaskRunFile');
        $state = new ProcessState();
        $state->setTotalItems(2);

        $instance = $this->fastLaneInstance(self::createStub(RunOptions::class), $history, $factory, self::createStub(GroupCompletionTracker::class), $state, deadline: $deadline);
        $instance->processBatchPaths(['/lib/A/one.mkv', '/lib/A/two.mkv'], 'all', 'all');
        $instance->flushDeferredResolutions();

        self::assertSame(0, $state->getTotalSkipped());
    }

    public function testRunLimitSkipsLaterBatchesWithoutCreatingModelsAndBuffersTheirReasons(): void
    {
        $clock = new \Tests\Support\Clock\SettableMonotonicClock();
        $deadline = new \App\Tasks\Execution\TaskDeadline($clock);
        $deadline->beginBatchRun(5, 0);
        $clock->advance(5);
        $history = $this->createMock(TaskRunHistory::class);
        $seen = [];
        $history->expects($this->once())->method('addResolvedBatch')->willReturnCallback(static function (array $entries) use (&$seen): Result {
            $seen = $entries;
            return Result::successWithArray([]);
        });
        $factory = $this->createMock(TaskRunFileFactory::class);
        $factory->expects($this->never())->method('createTaskRunFile');
        $groups = $this->createMock(GroupCompletionTracker::class);
        $groups->expects($this->exactly(2))->method('markGroupFileDoneByPath');
        $state = new ProcessState();
        $instance = $this->fastLaneInstance(self::createStub(RunOptions::class), $history, $factory, $groups, $state, deadline: $deadline);
        $this->setProp($instance, 'scopeIdentityMapLoaded', true);
        $this->setProp($instance, 'scopeIdentityMap', ['/one.mkv' => ['media_file_id' => 42], '/two.mkv' => ['media_file_id' => 43]]);
        $method = new ReflectionMethod(BatchItemProcessor::class, 'processBatchPaths');
        foreach (['/one.mkv', '/two.mkv'] as $path) {
            $method->invoke($instance, [$path], BatchMode::SINGLE, 'later');
        }
        $instance->flushDeferredResolutions();
        self::assertSame(2, $state->getTotalSkipped());
        self::assertSame(2, $state->getTotalSkippedRunTimeLimit());
        self::assertCount(2, $seen);
        foreach ($seen as $entry) {
            self::assertIsArray($entry);
            self::assertSame('skipped', $entry['status']);
            self::assertFalse($entry['writeHistory']);
            self::assertIsString($entry['report']);
            $report = json_decode($entry['report'], true);
            self::assertIsArray($report);
            self::assertSame('Not reached before the time limit per run', $report['summary']);
        }
    }

    /** Wire only what the fast lane touches; the buffer is real (final class). */
    private function fastLaneInstance(
        RunOptions $runOptions,
        TaskRunHistory $history,
        TaskRunFileFactory $factory,
        GroupCompletionTracker $groupTracker,
        ProcessState $state,
        ?TitlePathResolver $titlePathResolver = null,
        int $jobId = 0,
        ?\App\Tasks\Execution\TaskDeadline $deadline = null,
        ?BatchProgressListener $listener = null,
        bool $acceptsOutsideLibraryPaths = false,
        ?TitleTagPolicyService $titleTagPolicies = null,
        ?MovedFileFollower $movedFileFollower = null,
        ?ProcessorInterface $processor = null,
    ): BatchItemProcessor {
        $buffer = new DeferredResolutionBuffer(
            $history,
            self::createStub(TaskLogRepository::class),
            new TaskLogCapture(),
            new NullBatchProgressListener(),
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
            100,
            3600.0,
            static fn(): float => 0.0,
        );

        $reflection = new \ReflectionClass(BatchItemProcessor::class);
        /** @var BatchItemProcessor $instance */
        $instance = $reflection->newInstanceWithoutConstructor();
        $this->setProp($instance, 'lostDolbyVisionRecords', null);
        $this->setProp($instance, 'processorInterface', $processor ?? self::createStub(ProcessorInterface::class));
        $this->setProp($instance, 'leavesDiscTreesWhole', false);
        $this->setProp($instance, 'task', null);
        $this->setProp($instance, 'titleTagPolicies', $titleTagPolicies ?? TitleTagPolicyFixture::unprotected());
        $this->setProp($instance, 'movedFileFollower', $movedFileFollower);
        $this->setProp($instance, 'acceptsOutsideLibraryPaths', $acceptsOutsideLibraryPaths);
        $this->setProp($instance, 'deadline', $deadline ?? new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()));
        $this->setProp($instance, 'pacing', self::createStub(\App\Tasks\Execution\TaskPacing::class));
        $this->setProp($instance, 'runOptions', $runOptions);
        $this->setProp($instance, 'logger', $this->silentLogger());
        $this->setProp($instance, 'taskRunFileFactory', $factory);
        $this->setProp($instance, 'titlePathResolver', $titlePathResolver ?? $this->insideEveryLibrary());
        $this->setProp($instance, 'taskRunHistory', $history);
        $this->setProp($instance, 'processState', $state);
        $this->setProp($instance, 'groupTracker', $groupTracker);
        $this->setProp($instance, 'progressListener', $listener ?? new NullBatchProgressListener());
        $this->setProp($instance, 'deferredResolutionBuffer', $buffer);
        $this->setProp($instance, 'resultHandler', self::createStub(ResultHandler::class));
        $this->setProp($instance, 'jobId', $jobId);

        return $instance;
    }


    // resolveIdentityRow(). The per-run scope identity prefetch


    public function testIdentityResolutionServesFromThePrefetchedScopeMap(): void
    {
        $row = ['media_file_id' => 55, 'file_path' => '/lib/A/e1.mkv'];

        $repo = $this->createMock(MediaFileScopeRepository::class);
        $repo->expects($this->atLeastOnce())->method('countLiveFilesByPathPrefix')->with('/lib')
            ->willReturn(Result::successWithInt(1, 'counted'));
        // Loaded exactly ONCE for the whole run. That is the prefetch.
        $repo->expects($this->once())->method('findLiveFilesByPathPrefix')->with('/lib')
            ->willReturn(Result::successWithArray(['/lib/A/e1.mkv' => $row]));

        $registrar = $this->createMock(LiveFileRegistrar::class);
        $registrar->expects($this->never())->method('register');

        $instance = $this->identityInstance(directories: ['/lib'], repo: $repo, registrar: $registrar);
        $resolve = new ReflectionMethod(BatchItemProcessor::class, 'resolveIdentityRow');

        self::assertSame($row, $resolve->invoke($instance, '/lib/A/e1.mkv', '/lib/A'));
        self::assertSame($row, $resolve->invoke($instance, '/lib/A/e1.mkv', '/lib/A'), 'map is cached per run');
    }

    /**
     * A task that writes no files, such as a Find task, looks each file up on its own and never
     * loads the scope's map, which cost it more memory and time than it saved.
     */
    public function testATaskThatWritesNoFilesLoadsNoScopeMap(): void
    {
        $repo = $this->createMock(MediaFileScopeRepository::class);
        $repo->expects($this->never())->method('countLiveFilesByPathPrefix');
        $repo->expects($this->never())->method('findLiveFilesByPathPrefix');
        $registrar = $this->createMock(LiveFileRegistrar::class);
        $registrar->expects($this->once())->method('register')->with('/lib/A/e1.mkv')->willReturn(['media_file_id' => 55]);
        $reads = (new \ReflectionClass(\App\Tasks\User\Find\FindMixedReleaseGroups::class))->getAttributes(\App\Tasks\Contracts\Task::class)[0]->newInstance();
        self::assertFalse($reads->writesFiles, 'fixture assumption: a Find task writes no files');

        $instance = $this->identityInstance(directories: ['/lib'], repo: $repo, registrar: $registrar, task: $reads);
        $resolve = new ReflectionMethod(BatchItemProcessor::class, 'resolveIdentityRow');

        self::assertSame(['media_file_id' => 55], $resolve->invoke($instance, '/lib/A/e1.mkv', '/lib/A'));
    }

    /**
     * Every task that writes files keeps the scope's map, which the skip of a task that writes no
     * files must not reach: each built-in task that declares writesFiles loads it once for the run
     * and finds its files' rows in it.
     */
    public function testEveryTaskThatWritesFilesStillLoadsTheScopeMap(): void
    {
        $row = ['media_file_id' => 55, 'file_path' => '/lib/A/e1.mkv'];
        $writers = 0;
        foreach ((new \App\Tasks\Execution\TaskClassScanner())->scan(\App\Tasks\Execution\TaskRegistry::userTaskDir(), 'App\\Tasks\\User') as $class) {
            $task = (new \ReflectionClass($class))->getAttributes(\App\Tasks\Contracts\Task::class)[0]->newInstance();
            if (!$task->writesFiles) {
                continue;
            }
            $writers++;
            $repo = $this->createMock(MediaFileScopeRepository::class);
            $repo->method('countLiveFilesByPathPrefix')->willReturn(Result::successWithInt(1, 'counted'));
            $repo->expects($this->once())->method('findLiveFilesByPathPrefix')->with('/lib')
                ->willReturn(Result::successWithArray(['/lib/A/e1.mkv' => $row]));
            $registrar = $this->createMock(LiveFileRegistrar::class);
            $registrar->expects($this->never())->method('register');

            $instance = $this->identityInstance(directories: ['/lib'], repo: $repo, registrar: $registrar, task: $task);
            $resolve = new ReflectionMethod(BatchItemProcessor::class, 'resolveIdentityRow');

            self::assertSame($row, $resolve->invoke($instance, '/lib/A/e1.mkv', '/lib/A'), $class);
        }
        self::assertGreaterThan(50, $writers, 'fixture assumption: most user tasks write files');
    }

    /** A file an earlier item consumed keeps the row it had, and no live row is made for it. */
    public function testAFileThatIsGoneIsNotRegisteredAgain(): void
    {
        $repo = self::createStub(MediaFileScopeRepository::class);
        $repo->method('countLiveFilesByPathPrefix')->willReturn(Result::successWithInt(0, 'counted'));
        $repo->method('findLiveFilesByPathPrefix')->willReturn(Result::successWithArray([]));
        $registrar = $this->createMock(LiveFileRegistrar::class);
        $registrar->expects($this->once())->method('register')->willReturn(['media_file_id' => 1]);
        $registrar->expects($this->once())->method('lastKnown')->with('/lib/A/gone-cd2.avi')->willReturn(['media_file_id' => 12]);
        $instance = $this->identityInstance(directories: ['/lib'], repo: $repo, registrar: $registrar);
        $identityOf = new ReflectionMethod(BatchItemProcessor::class, 'identityRowOf');

        self::assertSame(['media_file_id' => 12], $identityOf->invoke($instance, '/lib/A/gone-cd2.avi', '/lib/A'));
        self::assertSame(['media_file_id' => 1], $identityOf->invoke($instance, __FILE__, '/lib/A'));
    }

    /**
     * A file whose folder an earlier item of the run moved, as Shorten the Title Folder has Sonarr
     * or Radarr move one, keeps the row the move took to the new folder, so its result is written
     * on its own listed row. When the move left the rows at the old folder, the old path finds it.
     */
    public function testAFileAnEarlierItemMovedKeepsItsRowAtTheNewFolder(): void
    {
        $repo = self::createStub(MediaFileScopeRepository::class);
        $repo->method('countLiveFilesByPathPrefix')->willReturn(Result::successWithInt(0, 'counted'));
        $repo->method('findLiveFilesByPathPrefix')->willReturn(Result::successWithArray([]));
        $registrar = $this->createMock(LiveFileRegistrar::class);
        $registrar->expects($this->never())->method('register');
        $registrar->method('lastKnown')->willReturnCallback(static fn(string $path): ?array => match ($path) {
            '/lib/Show.../e2.mkv' => ['media_file_id' => 6],
            '/lib/Kept/e3.mkv'    => ['media_file_id' => 7],
            default               => null,
        });
        $processor = self::createStubForIntersectionOfInterfaces([ProcessorInterface::class, RelocatesSourcesInterface::class]);
        $processor->method('relocatedSource')->willReturnCallback(static fn(string $path): ?string => match ($path) {
            '/lib/Show/e2.mkv' => '/lib/Show.../e2.mkv',
            '/lib/Kept/e3.mkv' => '/lib/Kept.../e3.mkv',
            default            => null,
        });
        self::assertInstanceOf(ProcessorInterface::class, $processor);
        $instance = $this->identityInstance(directories: ['/lib'], repo: $repo, registrar: $registrar, processor: $processor);
        $identityOf = new ReflectionMethod(BatchItemProcessor::class, 'identityRowOf');

        self::assertSame(['media_file_id' => 6], $identityOf->invoke($instance, '/lib/Show/e2.mkv', '/lib/Show'));
        self::assertSame(['media_file_id' => 7], $identityOf->invoke($instance, '/lib/Kept/e3.mkv', '/lib/Kept'));
    }

    public function testIdentityMapMissFallsBackToPerFileRegistration(): void
    {
        $repo = self::createStub(MediaFileScopeRepository::class);
        $repo->method('countLiveFilesByPathPrefix')->willReturn(Result::successWithInt(1, 'counted'));
        $repo->method('findLiveFilesByPathPrefix')
            ->willReturn(Result::successWithArray(['/lib/A/e1.mkv' => ['media_file_id' => 55]]));

        $registrar = $this->createMock(LiveFileRegistrar::class);
        $registrar->expects($this->once())->method('register')
            ->with('/lib/A/NEW.mkv', '/lib/A')
            ->willReturn(['media_file_id' => 77]);

        $instance = $this->identityInstance(directories: ['/lib'], repo: $repo, registrar: $registrar);
        $resolve = new ReflectionMethod(BatchItemProcessor::class, 'resolveIdentityRow');

        self::assertSame(['media_file_id' => 77], $resolve->invoke($instance, '/lib/A/NEW.mkv', '/lib/A'));
    }

    public function testOversizedScopeSkipsThePrefetchEntirely(): void
    {
        $repo = $this->createMock(MediaFileScopeRepository::class);
        $repo->method('countLiveFilesByPathPrefix')
            ->willReturn(Result::successWithInt(SettingsRegistry::TASK_IDENTITY_PREFETCH_MAX_ROWS + 1, 'huge'));
        // The memory bound: an oversized scope must never be loaded.
        $repo->expects($this->never())->method('findLiveFilesByPathPrefix');

        $registrar = $this->createMock(LiveFileRegistrar::class);
        $registrar->expects($this->once())->method('register')->willReturn(['media_file_id' => 5]);

        $instance = $this->identityInstance(directories: ['/lib'], repo: $repo, registrar: $registrar);
        $resolve = new ReflectionMethod(BatchItemProcessor::class, 'resolveIdentityRow');

        self::assertSame(['media_file_id' => 5], $resolve->invoke($instance, '/lib/A/e1.mkv', '/lib/A'));
    }

    public function testNoDirectoryScopeUsesThePerFileLookup(): void
    {
        $repo = $this->createMock(MediaFileScopeRepository::class);
        $repo->expects($this->never())->method('countLiveFilesByPathPrefix');
        $repo->expects($this->never())->method('findLiveFilesByPathPrefix');

        $registrar = $this->createMock(LiveFileRegistrar::class);
        $registrar->expects($this->once())->method('register')->willReturn(['media_file_id' => 6]);

        $instance = $this->identityInstance(directories: [], repo: $repo, registrar: $registrar);
        $resolve = new ReflectionMethod(BatchItemProcessor::class, 'resolveIdentityRow');

        self::assertSame(['media_file_id' => 6], $resolve->invoke($instance, '/lib/A/e1.mkv', '/lib/A'));
    }

    /**
     * A file first registered by the run was seeded into runtime.job_files by path with id 0.
     * Its row takes the new id, so the task monitor shows its outcome instead of a skip.
     */
    public function testAFileRegisteredByTheRunRebindsItsSeededJobRow(): void
    {
        $repo = self::createStub(MediaFileScopeRepository::class);
        $repo->method('countLiveFilesByPathPrefix')->willReturn(Result::successWithInt(0, 'counted'));
        $repo->method('findLiveFilesByPathPrefix')->willReturn(Result::successWithArray([]));

        $registrar = self::createStub(LiveFileRegistrar::class);
        $registrar->method('register')->willReturnCallback(
            static function (string $file, string $titlePath, ?\Closure $onInserted = null): array {
                if ($onInserted !== null) {
                    $onInserted(77);
                }
                return ['media_file_id' => 77];
            },
        );

        $lifecycle = $this->createMock(TaskJobLifecycleRepository::class);
        $lifecycle->expects($this->once())->method('rebindJobFileByPath')
            ->with(9, '/work/NEW.srt', 77)
            ->willReturn(Result::successWithInt(1, 'rebound'));

        $instance = $this->identityInstance(directories: ['/work'], repo: $repo, registrar: $registrar, jobId: 9);
        $this->setProp($instance, 'taskJobLifecycleRepository', $lifecycle);
        $resolve = new ReflectionMethod(BatchItemProcessor::class, 'resolveIdentityRow');

        self::assertSame(['media_file_id' => 77], $resolve->invoke($instance, '/work/NEW.srt', '/work/NEW.srt'));
    }

    /** A file a run registers reaches the subtitle checks with the job's trigger source, as Bazarr's download does. */
    public function testAFileRegisteredByTheRunIsReportedWithTheJobsTriggerSource(): void
    {
        $repo = self::createStub(MediaFileScopeRepository::class);
        $repo->method('countLiveFilesByPathPrefix')->willReturn(Result::successWithInt(0, 'counted'));
        $repo->method('findLiveFilesByPathPrefix')->willReturn(Result::successWithArray([]));
        $registrar = self::createStub(LiveFileRegistrar::class);
        $registrar->method('register')->willReturnCallback(
            static function (string $file, string $titlePath, ?\Closure $onInserted = null): array {
                if ($onInserted !== null) {
                    $onInserted(78);
                }
                return ['media_file_id' => 78];
            },
        );
        $follower = $this->createMock(\App\Tasks\SubtitleChecks\TaskSubtitleCheckFollower::class);
        $follower->expects($this->once())->method('inputRegistered')->with(78, 'bazarr');

        $instance = $this->identityInstance(directories: ['/work'], repo: $repo, registrar: $registrar, triggerSource: 'bazarr', follower: $follower);
        $resolve = new ReflectionMethod(BatchItemProcessor::class, 'resolveIdentityRow');

        self::assertSame(['media_file_id' => 78], $resolve->invoke($instance, '/work/Show - S01E01.en.srt', '/work'));
    }

    /**
     * The track checks hear of the batch's facts with what each task run recorded about its
     * video's tracks, keyed by the file it replaced, and a dry run tells them nothing.
     */
    public function testTheTrackChecksHearOfTheBatchWithWhatEachRunRecorded(): void
    {
        $file = new TaskRunFile('/work/Show - S01E01.mkv');
        $facts = (new \App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackFacts())->withRetimed('uid:7');
        $facts->recordOn($file);
        $other = new TaskRunFile('/work/Show - S01E02.mkv');
        $mutations = [MediaMutationFact::contentReplaced(40, 41), MediaMutationFact::contentReplaced(42, 43)];
        $follower = $this->createMock(\App\Tasks\SubtitleChecks\TaskTrackCheckFollower::class);
        $follower->expects($this->once())->method('follow')->with(self::anything(), $mutations, [40 => $facts], []);

        $instance = $this->trackInstance($follower, dryRun: false);
        $this->setProp($instance, 'runHistoryIds', [spl_object_id($file) => ['inputId' => 40], spl_object_id($other) => ['inputId' => 42]]);
        (new ReflectionMethod(BatchItemProcessor::class, 'followSubtitleTracks'))->invoke($instance, $mutations, [$file, $other]);

        $dry = $this->createMock(\App\Tasks\SubtitleChecks\TaskTrackCheckFollower::class);
        $dry->expects($this->never())->method('follow');
        (new ReflectionMethod(BatchItemProcessor::class, 'followSubtitleTracks'))->invoke($this->trackInstance($dry, dryRun: true), $mutations, [$file]);
    }

    private function trackInstance(\App\Tasks\SubtitleChecks\TaskTrackCheckFollower $follower, bool $dryRun): BatchItemProcessor
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isDryRun')->willReturn($dryRun);
        $instance = (new \ReflectionClass(BatchItemProcessor::class))->newInstanceWithoutConstructor();
        $this->setProp($instance, 'processorInterface', self::createStub(ProcessorInterface::class));
        $this->setProp($instance, 'runOptions', $runOptions);
        $this->setProp($instance, 'runHistoryIds', []);
        $this->setProp($instance, 'subtitleTrackFollower', $follower);

        return $instance;
    }

    /** @param list<string> $directories */
    private function identityInstance(
        array $directories,
        MediaFileScopeRepository $repo,
        LiveFileRegistrar $registrar,
        int $jobId = 0,
        string $triggerSource = 'manual',
        ?\App\Tasks\SubtitleChecks\TaskSubtitleCheckFollower $follower = null,
        ?ProcessorInterface $processor = null,
        ?\App\Tasks\Contracts\Task $task = null,
    ): BatchItemProcessor {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn($directories);
        $runOptions->method('getTriggerSource')->willReturn($triggerSource);

        $reflection = new \ReflectionClass(BatchItemProcessor::class);
        /** @var BatchItemProcessor $instance */
        $instance = $reflection->newInstanceWithoutConstructor();
        $this->setProp($instance, 'lostDolbyVisionRecords', null);
        $this->setProp($instance, 'processorInterface', $processor ?? self::createStub(ProcessorInterface::class));
        $this->setProp($instance, 'leavesDiscTreesWhole', false);
        $this->setProp($instance, 'deadline', new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()));
        $this->setProp($instance, 'pacing', self::createStub(\App\Tasks\Execution\TaskPacing::class));
        $this->setProp($instance, 'runOptions', $runOptions);
        $this->setProp($instance, 'logger', $this->silentLogger());
        $this->setProp($instance, 'mediaFileScopeRepository', $repo);
        $this->setProp($instance, 'liveFileRegistrar', $registrar);
        $this->setProp($instance, 'resultHandler', self::createStub(ResultHandler::class));
        $this->setProp($instance, 'jobId', $jobId);
        $this->setProp($instance, 'subtitleCheckFollower', $follower);
        $this->setProp($instance, 'task', $task);

        return $instance;
    }
}

/** A probe that returns a fixed verdict and counts how often it was asked. */
final class FixedVerdictProbe implements FileUseProbe
{
    public int $calls = 0;

    public function __construct(private readonly FileUseVerdict $verdict) {}

    #[\Override]
    public function probe(string $path): FileUseVerdict
    {
        $this->calls++;
        return $this->verdict;
    }
}
