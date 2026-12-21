<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileEventRepository;
use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseVerdict;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Utils\RemuxProcessorResolver;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Contracts\NamesRowSubjectInterface;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\BatchItemProcessor;
use App\Tasks\Batch\Progress\DeferredResolutionBuffer;
use App\Tasks\Batch\Progress\NullBatchProgressListener;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\JobFileEffect;
use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\History\TaskRunHistory;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Logging\TaskLogRepository;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutputHolder;
use App\Tasks\Staging\StagedOutputNotifier;
use App\Tasks\Staging\StagedOutputProbe;
use App\Tasks\Staging\StagedOutputProber;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\Staging\StagedProbeTrack;
use App\Tasks\User\Fix\RepairUnreadableContainers;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\OutputTempPaths;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Tasks\TaskKeys;

/**
 * Where each item's outcome is recorded. This half of the per-item sequence
 * decides whether a file's resolution is buffered, written immediately, or written
 * twice.
 *
 * {@see BatchItemProcessorTest} covers the counters. The routing decisions here are
 * the deferral gate, the "work happened" trash check, the run-history gate, the
 * redundant-write suppression, and the job-id guard. Each of those decides whether
 * a row reaches `runtime.job_files` at all. A monitor reading a stale status is
 * the failure this guards against.
 *
 * Like the sibling file, `countAndPersistOutcome()` is invoked through reflection with
 * only the collaborators the exercised path touches. See that file's header for why.
 */
final class BatchItemProcessorOutcomeRoutingTest extends TestCase
{
    use CreatesMigratedJobDatabase;

    /** @var list<array{0: string, 1: int|string|null, 2?: string}> */
    private array $calls = [];

    /** @var list<int> */
    private array $ticks = [];

    /** @var list<list<int|string>> */
    private array $progress = [];

    /** @var list<mixed> What the test's buffer wrote through addResolvedBatch(), one entry for each file. */
    private array $lightWrites = [];

    /** The job log of the test's buffer, which a written entry's log text folds into. */
    private TaskLogCapture $lightLog;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calls = [];
        $this->ticks = [];
        $this->progress = [];
        $this->lightWrites = [];
        $this->lightLog = new TaskLogCapture();
    }

    // The deferral gate

    /**
 * An inconsequential outcome on a real media file goes through the buffer, which writes it in
 * its light write as the file ends, and nothing else: no full write of the file and no emit of
 * its own, because its status message waits with those of about 100 files.
 */
    public function testAnInconsequentialOutcomeOnALiveFileTakesTheLightWriteAndNotTheFullOne(): void
    {
        $buffer = $this->buffer();

        $this->record(ProcessOutcome::skipped(), mediaFileId: 5, buffer: $buffer);

        self::assertSame(
            [['mediaFileId' => 5, 'status' => 'skipped', 'writeHistory' => false, 'fileLog' => '']],
            $this->bufferedEntries($buffer),
        );
        self::assertSame([], $this->calls, 'Nothing goes through the full write on the deferred path.');
    }

    /**
 * The gate needs a real media_file_id to key the buffered row on. Every value that
 * is not one falls through to the immediate path, where the row is written by the
 * item's path and the item is emitted rather than dropped.
 *
 * @return iterable<string, array{int|null, bool, list<array{0: string, 1: int|string|null, 2?: string}>}>
 */
    public static function mediaFileIdsAtTheDeferralBoundary(): iterable
    {
        // An id of 0 is not deferrable and keys no row, but it still reaches the emit,
        // which is how the difference between 0 and 1 is visible.
        $byPath = ['updateJobFileStatusByPath', '/library/Show/S01E01.mkv', 'skipped'];
        yield 'no identity at all' => [null, false, [$byPath]];
        yield 'zero' => [0, false, [$byPath, ['emit', 0, 'skipped']]];
        yield 'the first real id' => [1, true, []];
        yield 'an ordinary id' => [5, true, []];
    }

    /** @param list<array{0: string, 1: int|string|null, 2?: string}> $expectedCalls */
    #[DataProvider('mediaFileIdsAtTheDeferralBoundary')]
    public function testOnlyARealMediaFileIdMayBeDeferred(?int $mediaFileId, bool $deferred, array $expectedCalls): void
    {
        $buffer = $this->buffer();

        $this->record(ProcessOutcome::skipped(), mediaFileId: $mediaFileId, buffer: $buffer);

        self::assertCount($deferred ? 1 : 0, $this->bufferedEntries($buffer));
        self::assertSame($expectedCalls, $this->calls);
    }

    /**
 * A consequential outcome is never buffered however ordinary its identity is.
 * A changed file's status has to be durable before the run can be interrupted.
 */
    public function testAConsequentialOutcomeIsWrittenImmediatelyEvenWithARealMediaFileId(): void
    {
        $buffer = $this->buffer();

        $this->record(ProcessOutcome::changed(), mediaFileId: 5, buffer: $buffer, dryRun: false);

        self::assertSame([], $this->bufferedEntries($buffer));
        self::assertSame([
            ['runHistoryAdd', 'evaluated'],
            ['recordMetadataChanges', 5],
            ['emit', 5, 'evaluated'],
        ], $this->calls);
    }

    /**
 * "Work happened" is decided by the item's recorded trash files, and only a
 * non-empty array of them counts. A value of the wrong type, or an empty list, is
 * not evidence of work. Treating it as such would push every skipped file back
 * onto the per-file write path.
 *
 * @return iterable<string, array{mixed, bool}>
 */
    public static function trashFileStates(): iterable
    {
        yield 'nothing recorded' => [null, true];
        yield 'an empty list' => [[], true];
        yield 'one trashed file' => [['/library/Show/S01E01.old.mkv'], false];
        yield 'a non-array value' => ['/library/Show/S01E01.old.mkv', true];
    }

    #[DataProvider('trashFileStates')]
    public function testOnlyRecordedTrashFilesMakeASkipConsequential(mixed $trash, bool $deferred): void
    {
        $buffer = $this->buffer();
        $item = new TaskRunFile('/library/Show/S01E01.mkv');
        $item->setDbIdentityResolver(static fn(): array => ['media_file_id' => 5]);
        $item->setItemDataValue('__trash_files', $trash);

        $this->recordItem($item, ProcessOutcome::skipped(), $buffer);

        self::assertCount($deferred ? 1 : 0, $this->bufferedEntries($buffer));
    }

    // The run-history gate on a deferred entry

    /**
 * A deferred entry writes run history only for an evaluated outcome, outside a dry
 * run, when the outcome asks for it. Each of the three is required: a skip has
 * no history, a dry run writes nothing at all, and a task that opts out of history
 * must keep its opt-out through the buffer.
 *
 * @return iterable<string, array{ProcessOutcome, bool, bool}>
 */
    public static function deferredHistoryGates(): iterable
    {
        yield 'an evaluated no-op on a wet run' => [ProcessOutcome::evaluated(), false, true];
        yield 'the same outcome on a dry run' => [ProcessOutcome::evaluated(), true, false];
        yield 'a skip on a wet run' => [ProcessOutcome::skipped(), false, false];
        yield 'an outcome that opts out of history' => [new ProcessOutcome(\App\Tasks\Batch\Results\ItemResolution::Evaluated, writeRunHistory: false), false, false];
    }

    #[DataProvider('deferredHistoryGates')]
    public function testTheDeferredEntryCarriesItsOwnRunHistoryDecision(ProcessOutcome $outcome, bool $dryRun, bool $writeHistory): void
    {
        $buffer = $this->buffer();
        $item = new TaskRunFile('/library/Show/S01E01.mkv');
        $item->setDbIdentityResolver(static fn(): array => ['media_file_id' => 5]);
        $item->setItemDataValue('__file_log', 'per-file log text');

        $this->recordItem($item, $outcome, $buffer, dryRun: $dryRun);

        $entries = $this->bufferedEntries($buffer);
        self::assertCount(1, $entries);
        self::assertSame($writeHistory, $entries[0]['writeHistory']);
        self::assertSame(
            $writeHistory ? 'per-file log text' : '',
            $entries[0]['fileLog'],
            'The log text moves onto the entry only when the entry will write history.',
        );
        self::assertSame(
            $writeHistory ? '' : 'per-file log text',
            $item->getItemDataValue('__file_log'),
            'A status-only entry leaves the text on the item for the inline fold.',
        );
    }

    /**
     * A run that only reports, of a task that can also change files, leaves no processed-file
     * memory, so a later run that changes files still reaches every file it reported. A run
     * that can change files keeps the memory.
     *
     * @return iterable<string, array{bool, ProcessOutcome, bool}>
     */
    public static function runsOfATaskWithAReportMode(): iterable
    {
        $sound = ProcessOutcome::unchanged(FileReport::summary('The file has audio and video tracks'));
        yield 'a report run, a file it would rebuild' => [false, ProcessOutcome::evaluated(), false];
        yield 'a report run, a sound file' => [false, $sound, false];
        yield 'a rebuild run, a sound file' => [true, $sound, true];
    }

    #[DataProvider('runsOfATaskWithAReportMode')]
    public function testARunThatOnlyReportsLeavesNoProcessedFileMemory(bool $rebuild, ProcessOutcome $outcome, bool $writeHistory): void
    {
        $buffer = $this->buffer();
        $item = new TaskRunFile('/library/Show/S01E01.mkv');
        $item->setDbIdentityResolver(static fn(): array => ['media_file_id' => 5]);

        $this->recordItem($item, $outcome, $buffer, dryRun: false, processor: $this->repairUnreadableContainers($rebuild));

        $entries = $this->bufferedEntries($buffer);
        self::assertCount(1, $entries);
        self::assertSame($writeHistory, $entries[0]['writeHistory']);
    }

    /** A report run writes a consequential result to the run's list and no processed-file memory either. */
    public function testAReportRunWritesNoRunHistoryForAConsequentialOutcome(): void
    {
        $item = new TaskRunFile('/library/Show/S01E01.mkv');
        $item->setDbIdentityResolver(static fn(): array => ['media_file_id' => 5]);

        $this->recordItem($item, ProcessOutcome::changed(), dryRun: false, processor: $this->repairUnreadableContainers(false));

        self::assertSame([['updateJobFileStatus', 5, 'evaluated'], ['emit', 5, 'evaluated']], $this->calls);
    }

    private function repairUnreadableContainers(bool $rebuild): RepairUnreadableContainers
    {
        $options = new TaskRunOptions();
        $options->initialize(['force_remux' => $rebuild]);

        return new RepairUnreadableContainers(
            self::createStub(Config::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            self::createStub(RemuxProcessorResolver::class),
            self::createStub(MediaInfoService::class),
            self::createStub(TaskRunFileFactory::class),
            $options,
            LiveFileQueryFactory::create(),
        );
    }

    // The immediate path

    /**
 * A successful run-history write already sets `job_files.status`, so the explicit
 * UPDATE is skipped. Doing both is a second fsync per changed file for a value that
 * is already correct.
 */
    public function testASuccessfulHistoryWriteSuppressesTheRedundantStatusUpdate(): void
    {
        $this->record(ProcessOutcome::changed(), mediaFileId: 5, historyId: 77, dryRun: false);

        self::assertSame([
            ['runHistoryAdd', 'evaluated'],
            ['recordMetadataChanges', 5],
            ['emit', 5, 'evaluated'],
        ], $this->calls);
    }

    /**
 * When the history write is skipped or fails there is no such row, so the explicit
 * UPDATE is the only thing keeping the monitor's status current. It is the
 * backstop, not a duplicate.
 */
    public function testAFailedHistoryWriteFallsBackToTheExplicitStatusUpdate(): void
    {
        $this->record(ProcessOutcome::changed(), mediaFileId: 5, historyId: false, dryRun: false);

        self::assertSame([
            ['runHistoryAdd', 'evaluated'],
            ['recordMetadataChanges', 5],
            ['updateJobFileStatus', 5, 'evaluated'],
            ['emit', 5, 'evaluated'],
        ], $this->calls);
    }

    /** A dry run writes no history at all, and the status update is what remains. */
    public function testADryRunStillConvergesTheMonitorStatusWithoutWritingHistory(): void
    {
        $this->record(ProcessOutcome::changed(), mediaFileId: 5, dryRun: true);

        self::assertSame([
            ['updateJobFileStatus', 5, 'evaluated'],
            ['emit', 5, 'evaluated'],
        ], $this->calls);
    }

    /**
 * A run with no job row has no `job_files` to update. Guarding on the job id rather
 * than letting the repository refuse keeps a CLI run from a query per file.
 */
    public function testWithoutAJobRowNoStatusUpdateIsAttempted(): void
    {
        $this->record(ProcessOutcome::changed(), mediaFileId: 5, dryRun: true, jobId: 0);

        self::assertSame([['emit', 5, 'evaluated']], $this->calls);
    }

    /** A job id of one is a real job, not the boundary of "no job". */
    public function testTheFirstJobIdIsARealJob(): void
    {
        $this->record(ProcessOutcome::changed(), mediaFileId: 5, dryRun: true, jobId: 1);

        self::assertSame([
            ['updateJobFileStatus', 5, 'evaluated'],
            ['emit', 5, 'evaluated'],
        ], $this->calls);
    }

    // Progress

    /**
 * A processed file ticks progress and a skip does not, because a skip settles in
 * moments and the next file's tick reports it.
 *
 * @return iterable<string, array{ProcessOutcome, list<int>}>
 */
    public static function progressTicks(): iterable
    {
        yield 'an evaluated item' => [ProcessOutcome::evaluated(), [1]];
        yield 'a failed item' => [ProcessOutcome::failed(), [1]];
        yield 'a changed item' => [ProcessOutcome::changed(), [1]];
        yield 'a skipped item' => [ProcessOutcome::skipped(), []];
        yield 'a deferred item' => [ProcessOutcome::deferred(), []];
    }

    /** @param list<int> $expected */
    #[DataProvider('progressTicks')]
    public function testProgressCountsAttemptedWorkOnly(ProcessOutcome $outcome, array $expected): void
    {
        $this->record($outcome, mediaFileId: null);

        self::assertSame($expected, $this->ticks);
    }

    /**
 * The tick is the settled count, skips included, taken after this item has been
 * counted. The loop reports the same count, so the two never pull the bar apart.
 */
    public function testTheProgressTickIsTheSettledCount(): void
    {
        $state = new ProcessState();
        $state->incrementTotalEvaluated();
        $state->incrementTotalEvaluated();
        $state->incrementTotalFailed();
        $state->incrementTotalSkipped();

        $this->record(ProcessOutcome::failed(), mediaFileId: null, state: $state);

        self::assertSame([5], $this->ticks, '2 evaluated + 1 failed + 1 skipped already counted, plus this failure.');
    }

    /** The tally reaches the listener before the tick it causes, so the tick's write carries it. */
    public function testTheTallyArrivesBeforeTheProgressTick(): void
    {
        $state = new ProcessState();
        $state->incrementTotalEvaluated();
        $state->incrementTotalChanged();

        $this->record(ProcessOutcome::failed(), mediaFileId: null, state: $state);

        self::assertSame([['counts', 1, 1, 1], ['tick', 2]], $this->progress);
    }

    // Counters that are subsets of one another

    /**
 * A deferral is a skip the run was denied. It is counted on top of the skip, never
 * instead of it. Without the subset a run that got at nothing because every file was
 * mid-write is arithmetically identical to one whose filter matched nothing, and it
 * reported as the latter.
 */
    public function testADeferralIsCountedOnTopOfTheSkipRatherThanInsteadOfIt(): void
    {
        $state = new ProcessState();

        $this->record(ProcessOutcome::deferred(), mediaFileId: null, state: $state);

        self::assertSame(1, $state->getTotalSkipped());
        self::assertSame(1, $state->getTotalDeferred());
    }

    public function testAProcessingDeferralIsCountedByItsConnectionType(): void
    {
        $state = new ProcessState();
        $verdict = FileUseVerdict::inUse('probe', 'Queued', FileUseCause::ProcessingQueue, connectionType: 'fakeprocessor');

        $this->record(ProcessOutcome::deferredFor($verdict), mediaFileId: null, state: $state);
        $this->record(ProcessOutcome::deferredFor($verdict), mediaFileId: null, state: $state);
        $this->record(ProcessOutcome::deferred(FileUseCause::RecentModification), mediaFileId: null, state: $state);

        self::assertSame(3, $state->getTotalSkipped());
        self::assertSame(3, $state->getTotalDeferred());
        self::assertSame(['fakeprocessor' => 2, 'recent_modification' => 1], $state->getDeferredCauses());
    }

    /** An ordinary skip is not a deferral, so only one of the two counters moves. */
    public function testAPlainSkipDoesNotCountAsADeferral(): void
    {
        $state = new ProcessState();

        $this->record(ProcessOutcome::skipped(), mediaFileId: null, state: $state);

        self::assertSame(1, $state->getTotalSkipped());
        self::assertSame(0, $state->getTotalDeferred());
    }

    public function testReadOnlySkipsHaveTheirOwnSubsetAndOrdinarySkipsDoNot(): void
    {
        $state = new ProcessState();
        $this->record(ProcessOutcome::skippedReadOnly(), mediaFileId: null, state: $state);
        self::assertSame(1, $state->getTotalSkippedReadOnly());
        $this->record(ProcessOutcome::skipped(), mediaFileId: null, state: $state);
        self::assertSame(1, $state->getTotalSkippedReadOnly());
        self::assertSame(2, $state->getTotalSkipped());
    }

    /**
     * The run counts the files whose rows the monitor's Blocked tab lists, so its closing sentence
     * names the same number as the tab: a skip or a check whose reason blocks the task's work, and
     * a read-only refusal, but not a skip that needed nothing or a deferral.
     */
    public function testTheRunCountsTheFilesItsBlockedTabLists(): void
    {
        $state = new ProcessState();
        $blocked = FileReport::summary(FileReport::REASON_NOT_FOUND);
        $this->record(ProcessOutcome::skipped()->withReport($blocked), mediaFileId: 5, buffer: $this->buffer(), state: $state);
        $this->record(ProcessOutcome::skippedReadOnly(), mediaFileId: 5, buffer: $this->buffer(), state: $state);
        $this->record(ProcessOutcome::evaluated()->withReport($blocked), mediaFileId: 5, buffer: $this->buffer(), state: $state);
        $this->record(ProcessOutcome::skipped()->withReport(FileReport::summary(FileReport::REASON_PROCESSED)), mediaFileId: 5, buffer: $this->buffer(), state: $state);
        $this->record(ProcessOutcome::deferred(reason: 'modified 2 s ago')->withReport($blocked), mediaFileId: 5, buffer: $this->buffer(), state: $state);

        self::assertSame([2, 1], [$state->getTotalBlockedSkipped(), $state->getTotalBlockedChecked()]);
        self::assertSame([4, 1], [$state->getTotalSkipped(), $state->getTotalEvaluated()]);
    }

    /** The row tells a file the task could not work on from one that needed nothing, and says why. */
    public function testTheRowTellsABlockedFileFromOneThatNeededNothing(): void
    {
        $blocked = FileReport::summary(FileReport::REASON_NOT_FOUND);
        $outcomes = [
            [ProcessOutcome::skippedReadOnly(), 'blocked', ''],
            [ProcessOutcome::skipped()->withReport($blocked), 'blocked', FileReport::REASON_NOT_FOUND],
            [ProcessOutcome::skipped()->withReport(FileReport::summary(FileReport::REASON_PROCESSED)), 'unchanged', FileReport::REASON_PROCESSED],
            [ProcessOutcome::deferred(reason: 'modified 2 s ago')->withReport($blocked), 'deferred', 'modified 2 s ago'],
        ];
        foreach ($outcomes as [$outcome, $lane, $reason]) {
            $buffer = $this->buffer();
            $this->record($outcome, mediaFileId: 5, buffer: $buffer);
            $entry = $this->bufferedEntry($buffer);
            self::assertSame([$lane, $reason], [$entry['lane'], $entry['reason']]);
        }
    }

    /** A processor whose rows stand for whole titles has each row's report name its title, with or without a report of its own. */
    public function testARowOfATitleTaskNamesItsTitle(): void
    {
        $processor = self::createStubForIntersectionOfInterfaces([ProcessorInterface::class, NamesRowSubjectInterface::class]);
        $processor->method('rowSubject')->willReturnCallback(static fn(string $path): string => basename(dirname($path, 2)));
        self::assertInstanceOf(ProcessorInterface::class, $processor);
        foreach ([ProcessOutcome::skipped()->withReport(FileReport::summary('Locked')), ProcessOutcome::skipped()] as $outcome) {
            $buffer = $this->buffer();
            $item = new TaskRunFile('/library/Show/Season 01/S01E01.mkv');
            $item->setDbIdentityResolver(static fn(): array => ['media_file_id' => 5]);
            $this->recordItem($item, $outcome, $buffer, processor: $processor);

            self::assertSame('Show', FileReport::fromJson($this->bufferedEntry($buffer)['report'], $problem)?->subject);
        }
    }

    /** @return array{report: ?string, lane: string, reason: string} The first file's written report, and the lane and reason its waiting status message carries. */
    private function bufferedEntry(DeferredResolutionBuffer $buffer): array
    {
        $waiting = (new ReflectionProperty(DeferredResolutionBuffer::class, 'entries'))->getValue($buffer);
        self::assertIsArray($waiting);
        $message = $waiting[0] ?? null;
        self::assertIsArray($message);
        $written = $this->lightWrites[0] ?? null;
        self::assertIsArray($written);
        $report = $written['report'] ?? null;

        $lane = $message[2] ?? null;
        $reason = $message[3] ?? null;
        self::assertIsString($lane);
        self::assertIsString($reason);

        return ['report' => is_string($report) ? $report : null, 'lane' => $lane, 'reason' => $reason];
    }

    public function testOnlyUnreachedSkipsIncrementTheTimeLimitSubset(): void
    {
        $state = new ProcessState();
        $report = \App\Tasks\Batch\Results\FileReport::summary(\App\Tasks\Batch\Results\FileReport::REASON_RUN_TIME_LIMIT);
        $this->record(ProcessOutcome::skipped()->withReport($report), mediaFileId: null, state: $state);
        self::assertSame(1, $state->getTotalSkippedRunTimeLimit());
        $this->record(ProcessOutcome::failed()->withReport($report), mediaFileId: null, state: $state);
        $this->record(ProcessOutcome::skipped(), mediaFileId: null, state: $state);
        self::assertSame(1, $state->getTotalSkippedRunTimeLimit());
    }

    // The metadata-fact and status-update id boundaries

    /**
 * The durable `media_file_events` rows key on the ORIGINAL media_file_id and are
 * written only for a real one. A row keyed on 0 points at nothing and the
 * file-history modal shows it forever.
 *
 * @return iterable<string, array{int|null, list<array{0: string, 1: int|string|null, 2?: string}>}>
 */
    public static function idsOnTheImmediateWritePath(): iterable
    {
        yield 'no identity' => [null, [['runHistoryAdd', 'evaluated']]];
        yield 'zero' => [0, [['runHistoryAdd', 'evaluated'], ['emit', 0, 'evaluated']]];
        yield 'the first real id' => [1, [
            ['runHistoryAdd', 'evaluated'],
            ['recordMetadataChanges', 1],
            ['emit', 1, 'evaluated'],
        ]];
    }

    /** @param list<array{0: string, 1: int|string|null, 2?: string}> $expected */
    #[DataProvider('idsOnTheImmediateWritePath')]
    public function testTheMetadataFactWritesOnlyForARealMediaFileId(?int $mediaFileId, array $expected): void
    {
        $this->record(ProcessOutcome::changed(), mediaFileId: $mediaFileId, dryRun: false);

        self::assertSame($expected, $this->calls);
    }

    /**
 * The `job_files` status update has the same boundary on the file id as on the job
 * id: one is the first real row, and zero is "there is none", so the row is found by
 * the path the run listed the file under.
 *
 * @return iterable<string, array{int, bool}>
 */
    public static function statusUpdateFileIds(): iterable
    {
        yield 'zero' => [0, false];
        yield 'the first real id' => [1, true];
        yield 'an ordinary id' => [5, true];
    }

    #[DataProvider('statusUpdateFileIds')]
    public function testTheStatusUpdateKeysOnARealFileIdOrElseThePath(int $mediaFileId, bool $byId): void
    {
        $this->record(ProcessOutcome::changed(), mediaFileId: $mediaFileId, dryRun: true);

        $expected = $byId
            ? [['updateJobFileStatus', $mediaFileId, 'evaluated'], ['emit', $mediaFileId, 'evaluated']]
            : [['updateJobFileStatusByPath', '/library/Show/S01E01.mkv', 'evaluated'], ['emit', $mediaFileId, 'evaluated']];
        self::assertSame($expected, $this->calls);
    }

    // The per-file log

    /**
 * The per-file log is written against the run-history row it belongs to, and there
 * is no such row when the history write was skipped or failed. Writing it anyway
 * would attach a file's output to whatever `job_files` row happened to hold that id.
 *
 * @return iterable<string, array{int|false, bool}>
 */
    public static function historyIdsForALogWrite(): iterable
    {
        yield 'the write failed' => [false, false];
        yield 'zero' => [0, false];
        yield 'the first real row' => [1, true];
        yield 'an ordinary row' => [77, true];
    }

    #[DataProvider('historyIdsForALogWrite')]
    public function testThePerFileLogIsWrittenOnlyAgainstARealHistoryRow(int|false $historyId, bool $written): void
    {
        $item = new TaskRunFile('/library/Show/S01E01.mkv');
        $item->setDbIdentityResolver(static fn(): array => ['media_file_id' => 5]);
        $item->setItemDataValue('__file_log', 'per-file log text');

        $this->recordItem($item, ProcessOutcome::changed(), dryRun: false, historyId: $historyId);

        self::assertSame(
            $written ? [['writeFileLog', $historyId, 'per-file log text']] : [],
            array_values(array_filter($this->calls, static fn(array $call): bool => $call[0] === 'writeFileLog')),
        );
        self::assertSame(
            $written ? '' : 'per-file log text',
            $item->getItemDataValue('__file_log'),
            'A written log is cleared off the item; an unwritten one is left for the inline fold.',
        );
    }

    /**
 * Blank output is not output. A file that produced only whitespace has nothing to
 * attach, and writing it would put an empty entry in the stitched job log with a
 * marker pointing at it.
 *
 * @return iterable<string, array{string, bool}>
 */
    public static function fileLogContents(): iterable
    {
        yield 'nothing at all' => ['', false];
        yield 'whitespace only' => ["  \n\t ", false];
        yield 'real output' => ['ffmpeg said something', true];
    }

    #[DataProvider('fileLogContents')]
    public function testOnlyANonBlankPerFileLogIsWritten(string $log, bool $written): void
    {
        $item = new TaskRunFile('/library/Show/S01E01.mkv');
        $item->setDbIdentityResolver(static fn(): array => ['media_file_id' => 5]);
        $item->setItemDataValue('__file_log', $log);

        $this->recordItem($item, ProcessOutcome::changed(), dryRun: false);

        self::assertSame(
            $written ? [['writeFileLog', 77, $log]] : [],
            array_values(array_filter($this->calls, static fn(array $call): bool => $call[0] === 'writeFileLog')),
        );
    }


    /** Failed facts reach durable events while skipped facts write nothing. */
    public function testAcceptedFactsAreStoredForAFailureAndDroppedForASkip(): void
    {
        $this->createJobDatabase();
        $this->seedMetadataFile(5);
        $this->seedMetadataFile(6);
        $previousJob = getenv('TASK_JOB_ID');
        $previousTask = getenv('TASK_ID');
        putenv('TASK_JOB_ID=1');
        putenv('TASK_ID=scan');
        try {
            $history = $this->metadataHistory();
            foreach ([ItemResolution::Failed, ItemResolution::Skipped] as $index => $resolution) {
                $builder = new ProcessOutcomeBuilder();
                $builder->recordMetadataChange(MetadataChangeFact::mediaManagerTagRemoved('-other'));
                $builder->resolve($resolution);
                $item = new TaskRunFile(__FILE__);
                $item->setDbIdentityResolver(static fn(): array => ['media_file_id' => 5 + $index]);
                $this->recordItem($item, $builder->build(), dryRun: false, jobId: 1, history: $history);
            }

            self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_file_events'));
            self::assertSame([
                'media_file_id' => 5,
                'kind' => 'media_manager_tag_removed',
                'details_json' => '{"detail":"-other"}',
            ], $this->db->querySingle('SELECT media_file_id, kind, details_json FROM media_file_events', true));
            self::assertSame('failed', $this->db->querySingle('SELECT status FROM runtime.job_files WHERE media_file_id = 5'));
            self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM task_processed_files WHERE media_file_id = 6'));
        } finally {
            putenv($previousJob === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $previousJob);
            putenv($previousTask === false ? 'TASK_ID' : 'TASK_ID=' . $previousTask);
            $this->closeJobDatabase();
        }
    }

    /** An outcome carrying facts keeps the failure's logging, accounting, status, and grouping. */
    public function testAFailedOutcomeAndAFailureResultReachTheSameFailureSurfaces(): void
    {
        $this->createJobDatabase();
        $this->seedMetadataFile(10);
        $this->seedMetadataFile(11);
        $previousJob = getenv('TASK_JOB_ID');
        $previousTask = getenv('TASK_ID');
        putenv('TASK_JOB_ID=1');
        putenv('TASK_ID=scan');
        try {
            $errorLines = [];
            foreach ([false, true] as $index => $withFacts) {
                $cause = Result::commandFailure('The adapter rejected nf');
                $failure = Result::commandFailure('Could not update the locking tags')->withCause($cause);
                $builder = new ProcessOutcomeBuilder();
                $builder->recordMetadataChange(MetadataChangeFact::mediaManagerTagRemoved('-other'));
                $builder->markFailed()->report(FileReport::failure($failure));
                $result = $withFacts
                    ? Result::successWithObject($builder->build(), $failure->getMessage(), $failure->getLogLevel())->withCause($cause)
                    : $failure;
                $logger = new SpyLogger();
                $config = self::createStub(Config::class);
                $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => false]));
                $task = new FailedOutcomeRoutingTask($config, $logger, new ResultHandler($logger));
                $task->result = $result;
                $item = new TaskRunFile(__FILE__);
                $item->setDbIdentityResolver(static fn(): array => ['media_file_id' => 10 + $index]);
                $batch = new BatchContext([$item]);

                $task->processBatch($batch);

                $outcome = $batch->getOutcome($item);
                self::assertNotNull($outcome);
                self::assertTrue($outcome->isFailed());
                self::assertFalse($outcome->hasEffect());
                $state = new ProcessState();
                $this->recordItem($item, $outcome, dryRun: false, jobId: 1, state: $state, history: $this->metadataHistory());
                self::assertSame([1, 0, 0, 0], [$state->getTotalFailed(), $state->getTotalEvaluated(), $state->getTotalSkipped(), $state->getTotalChanged()]);
                self::assertSame(['status' => 'failed', 'effect' => null], $this->db->querySingle('SELECT status, effect FROM runtime.job_files WHERE media_file_id = ' . (10 + $index), true));
                $errorLines[] = $logger->messagesAt(LogLevel::Error);
            }
            self::assertSame(['Could not update the locking tags | cause: The adapter rejected nf'], $errorLines[0]);
            self::assertSame($errorLines[0], $errorLines[1]);
            $groups = (new TaskFileHistoryRepository($this->library, new SqliteRunnerFactory(), $this->logger))->getFailureGroupsForJob(1);
            self::assertTrue($groups->isSuccess());
            self::assertSame([['reason' => 'Could not update the locking tags', 'count' => 2, 'folder' => str_replace('\\', '/', __DIR__)]], $groups->getValue());
            self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_file_events'));
        } finally {
            putenv($previousJob === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $previousJob);
            putenv($previousTask === false ? 'TASK_ID' : 'TASK_ID=' . $previousTask);
            $this->closeJobDatabase();
        }
    }


    /** Seeds the file identity that the history and event foreign keys require. */
    private function seedMetadataFile(int $id): void
    {
        $statement = $this->db->prepare('INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (:id, :path, :name, :extension, 1, 1, CURRENT_TIMESTAMP)');
        self::assertNotFalse($statement);
        $statement->bindValue(':id', $id, SQLITE3_INTEGER);
        $statement->bindValue(':path', __FILE__ . $id, SQLITE3_TEXT);
        $statement->bindValue(':name', basename(__FILE__) . $id, SQLITE3_TEXT);
        $statement->bindValue(':extension', 'php', SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
    }

    /** The real history and event writers share the disposable migrated database. */
    private function metadataHistory(): TaskRunHistory
    {
        $factory = new SqliteRunnerFactory();
        return new TaskRunHistory(
            $this->logger,
            $this->library,
            $factory,
            new MediaFileEventRepository($this->library, $factory, $this->logger),
            new ResultHandler($this->logger),
            new \App\Tasks\Execution\History\JobListedFileRepository($this->library, $factory, $this->logger),
            \Tests\Support\TrashRecordRepositoryFactory::trashCopies($this->library, \Tests\Support\TrashLocationsFactory::forConfig(self::createStub(\App\Config\Config::class)), $this->logger),
            \Tests\Support\TrashRecordRepositoryFactory::trackReverts($this->library, $this->logger),
        );
    }

    // Fixtures

    private function record(
        ProcessOutcome $outcome,
        ?int $mediaFileId,
        ?DeferredResolutionBuffer $buffer = null,
        bool $dryRun = true,
        int|false $historyId = 77,
        int $jobId = 9,
        ?ProcessState $state = null,
    ): void {
        $item = new TaskRunFile('/library/Show/S01E01.mkv');
        if ($mediaFileId !== null) {
            $item->setDbIdentityResolver(static fn(): array => ['media_file_id' => $mediaFileId]);
        }

        $this->recordItem($item, $outcome, $buffer, $dryRun, $historyId, $jobId, $state);
    }

    private function recordItem(
        TaskRunFile $item,
        ProcessOutcome $outcome,
        ?DeferredResolutionBuffer $buffer = null,
        bool $dryRun = true,
        int|false $historyId = 77,
        int $jobId = 9,
        ?ProcessState $state = null,
        ?TaskRunHistory $history = null,
        ?ProcessorInterface $processor = null,
    ): void {
        $reflection = new \ReflectionClass(BatchItemProcessor::class);
        /** @var BatchItemProcessor $instance */
        $instance = $reflection->newInstanceWithoutConstructor();

        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isDryRun')->willReturn($dryRun);

        $this->setProp($instance, 'runOptions', $runOptions);
        $this->setProp($instance, 'processState', $state ?? new ProcessState());
        $this->setProp($instance, 'progressListener', $this->recordingProgressListener());
        $this->setProp($instance, 'logger', $this->silentLogger());
        $this->setProp($instance, 'jobId', $jobId);
        $this->setProp($instance, 'runHistoryIds', []);
        $this->setProp($instance, 'outputIsProcessed', false);
        $this->setProp($instance, 'deferredResolutionBuffer', $buffer ?? $this->buffer());
        $this->setProp($instance, 'taskRunHistory', $history ?? $this->recordingRunHistory($historyId));
        $this->setProp($instance, 'taskJobLifecycleRepository', $this->recordingLifecycleRepository());
        $this->setProp($instance, 'taskLogRepository', $this->recordingLogRepository());
        $this->setProp($instance, 'taskLogCapture', new TaskLogCapture());
        $this->setProp($instance, 'resultHandler', new ResultHandler(self::createStub(LoggerInterface::class)));
        $this->setProp($instance, 'stagedOutputHolder', self::createStub(StagedOutputHolder::class));
        $this->setProp($instance, 'processorInterface', $processor ?? self::createStub(ProcessorInterface::class));

        (new ReflectionMethod(BatchItemProcessor::class, 'countAndPersistOutcome'))->invoke($instance, $item, $outcome);
    }

    // Staged output

    /**
     * A staged outcome is recorded in `staged_outputs` with the original's size and
     * modified time, and none of the post-install bookkeeping runs: no run-history row, so
     * no `task_processed_files` memory, and the job_files row carries the `staged` effect.
     */
    public function testAStagedOutcomeIsRecordedAndWritesNoRunHistory(): void
    {
        $dir = $this->createTemporaryDirectory('staged-route');
        $source = $dir . '/Show.S01E01-E02.mkv';
        $part = $dir . '/.tmp/Show.S01E01.a1b2c3d4.mkv';
        mkdir(dirname($part));
        file_put_contents($source, str_repeat('s', 900));
        file_put_contents($part, str_repeat('p', 400));
        touch($source, 1_700_000_000);
        $file = new StagedFile($part, $dir . '/Show.S01E01.mkv', StagedFileRole::Part, OutputKind::AddIndependent);

        $stagedOutputs = $this->createMock(StagedOutputRepository::class);
        $archive = new StagedFile($source, $dir . '/archive/Show.S01E01-E02.mkv', StagedFileRole::Archive, OutputKind::Trash);
        $stagedOutputs->expects($this->once())->method('stage')
            ->with(9, TaskKeys::of(SplitMultiEpisodeFile::class), 5, $source, 900, 1_700_000_000, [$file, $archive], self::anything(), 400)
            ->willReturn(Result::successWithInt(1));
        $effects = [];
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('updateJobFileStatus')->willReturnCallback(
            function (int $jobId, int $mediaFileId, string $status, ?bool $matched = null, ?JobFileEffect $effect = null) use (&$effects): Result {
                $effects[] = [$mediaFileId, $status, $effect];

                return Result::success();
            },
        );
        $state = new ProcessState();

        $this->recordStaged(ProcessOutcome::staged($file, $archive), $source, $stagedOutputs, $lifecycle, $state);

        self::assertNotContains(['runHistoryAdd', 'evaluated'], $this->calls, 'a staged output writes no processed memory');
        self::assertSame([[5, 'evaluated', JobFileEffect::Staged]], $effects);
        self::assertSame(1, $state->getTotalEvaluated());
        self::assertSame(0, $state->getTotalChanged(), 'nothing was installed');
        self::assertSame(1, $state->getTotalStaged(), 'the run\'s sentence counts the output that waits in Staged Files');
        self::assertFileExists($part);
    }

    /**
     * An output the table refused is deleted and the file fails, because an output nothing
     * points at would wait in `.tmp/` for a decision nobody can make.
     */
    public function testAStagingTheTableRefusesDeletesTheOutputAndFailsTheFile(): void
    {
        $dir = $this->createTemporaryDirectory('staged-refused');
        $source = $dir . '/Movie.mkv';
        $output = $dir . '/.tmp/Movie.a1b2c3d4.mkv';
        mkdir(dirname($output));
        file_put_contents($source, 'original');
        file_put_contents($output, 'converted');

        $stagedOutputs = self::createStub(StagedOutputRepository::class);
        $stagedOutputs->method('stage')->willReturn(Result::logicFailure('This task already holds a staged output.'));
        $state = new ProcessState();

        $this->recordStaged(
            ProcessOutcome::staged(
                new StagedFile($output, $dir . '/Movie.mkv', StagedFileRole::Replacement),
                new StagedFile($source, $dir . '/archive/Movie.mkv', StagedFileRole::Archive, OutputKind::Trash),
            ),
            $source,
            $stagedOutputs,
            $this->recordingLifecycleRepository(),
            $state,
        );

        self::assertFileDoesNotExist($output);
        self::assertFileExists($source, 'the original is never discarded');
        self::assertSame(1, $state->getTotalFailed());
        self::assertSame(0, $state->getTotalEvaluated());
        self::assertContains(['runHistoryAdd', 'failed'], $this->calls, 'the failure is recorded like any other');
    }

    /**
     * Each held output is probed as it is staged and the probe is stored with its entry, so
     * the Changes panel can compare it with the original. The archive entry names the
     * original, which is never probed here.
     */
    public function testEachHeldOutputIsStagedWithItsProbe(): void
    {
        $dir = $this->createTemporaryDirectory('staged-probe');
        $source = $dir . '/Show.S01E01-E02.mkv';
        $part = $dir . '/.tmp/Show.S01E01.a1b2c3d4.mkv';
        mkdir(dirname($part));
        file_put_contents($source, 'original');
        file_put_contents($part, 'part');
        $file = new StagedFile($part, $dir . '/Show.S01E01.mkv', StagedFileRole::Part, OutputKind::AddIndependent);
        $archive = new StagedFile($source, $dir . '/archive/Show.S01E01-E02.mkv', StagedFileRole::Archive, OutputKind::Trash);
        $probe = new StagedOutputProbe('Matroska', 1351.0, [new StagedProbeTrack(format: 'HEVC', width: 1920, height: 1080)]);

        $prober = $this->createMock(StagedOutputProber::class);
        $prober->expects($this->once())->method('probe')->with($part)->willReturn($probe);
        $staged = null;
        $stagedOutputs = self::createStub(StagedOutputRepository::class);
        $stagedOutputs->method('stage')->willReturnCallback(
            function (int $jobId, string $taskKey, int $mediaFileId, string $sourcePath, int $size, int $mtime, array $files) use (&$staged): Result {
                $staged = $files;

                return Result::successWithInt(1);
            },
        );

        $this->recordStaged(
            ProcessOutcome::staged($file, $archive),
            $source,
            $stagedOutputs,
            $this->recordingLifecycleRepository(),
            new ProcessState(),
            $prober,
        );

        self::assertEquals([$file->withProbe($probe), $archive], $staged);
    }

    private function recordStaged(
        ProcessOutcome $outcome,
        string $source,
        StagedOutputRepository $stagedOutputs,
        TaskJobLifecycleRepository $lifecycle,
        ProcessState $state,
        ?StagedOutputProber $prober = null,
    ): void {
        if ($prober === null) {
            $prober = self::createStub(StagedOutputProber::class);
            $prober->method('probe')->willReturn(null);
        }

        $item = new TaskRunFile($source);
        $item->setDbIdentityResolver(static fn(): array => ['media_file_id' => 5]);

        $reflection = new \ReflectionClass(BatchItemProcessor::class);
        /** @var BatchItemProcessor $instance */
        $instance = $reflection->newInstanceWithoutConstructor();
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isDryRun')->willReturn(false);
        $history = $this->recordingRunHistory(77, TaskKeys::of(SplitMultiEpisodeFile::class));

        $this->setProp($instance, 'runOptions', $runOptions);
        $this->setProp($instance, 'processState', $state);
        $this->setProp($instance, 'progressListener', $this->recordingProgressListener());
        $this->setProp($instance, 'logger', $this->silentLogger());
        $this->setProp($instance, 'jobId', 9);
        $this->setProp($instance, 'runHistoryIds', []);
        $this->setProp($instance, 'outputIsProcessed', false);
        $this->setProp($instance, 'deferredResolutionBuffer', $this->buffer());
        $this->setProp($instance, 'taskRunHistory', $history);
        $this->setProp($instance, 'taskJobLifecycleRepository', $lifecycle);
        $this->setProp($instance, 'taskLogRepository', $this->recordingLogRepository());
        $this->setProp($instance, 'taskLogCapture', new TaskLogCapture());
        $this->setProp($instance, 'resultHandler', new ResultHandler(self::createStub(LoggerInterface::class)));
        $resultHandler = new ResultHandler(self::createStub(LoggerInterface::class));
        $this->setProp($instance, 'stagedOutputHolder', new StagedOutputHolder(
            $stagedOutputs,
            $prober,
            self::createStub(StagedOutputNotifier::class),
            $resultHandler,
            $this->silentLogger(),
            OutputTempPaths::alwaysReturning('/unused'),
            self::createStub(\App\Tasks\Staging\StagedReplacement::class),
        ));
        $this->setProp($instance, 'processorInterface', self::createStub(ProcessorInterface::class));

        (new ReflectionMethod(BatchItemProcessor::class, 'countAndPersistOutcome'))->invoke($instance, $item, $outcome);
    }

    private function setProp(BatchItemProcessor $instance, string $name, mixed $value): void
    {
        (new ReflectionProperty(BatchItemProcessor::class, $name))->setValue($instance, $value);
    }

    /**
 * A real buffer, wired so that nothing sends its status messages. Each light write it makes is
 * kept in $lightWrites, and a written entry's log text folds into $lightLog, because the write
 * keeps no row for it.
 */
    private function buffer(): DeferredResolutionBuffer
    {
        $history = self::createStub(TaskRunHistory::class);
        $history->method('addResolvedBatch')->willReturnCallback(function (array $entries): Result {
            foreach ($entries as $entry) {
                $this->lightWrites[] = $entry;
            }

            return Result::successWithArray(array_fill(0, count($entries), 0));
        });

        return new DeferredResolutionBuffer(
            $history,
            self::createStub(TaskLogRepository::class),
            $this->lightLog,
            new NullBatchProgressListener(),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            PHP_INT_MAX,
            (float) PHP_INT_MAX,
            static fn(): float => 0.0,
        );
    }

    /**
     * The files the test's buffer wrote, each with the log text that came with it.
     *
     * @return list<array{mediaFileId: mixed, status: mixed, writeHistory: mixed, fileLog: string}>
     */
    private function bufferedEntries(DeferredResolutionBuffer $buffer): array
    {
        $log = (string) $this->lightLog->flushJobLogBuffer();

        $entries = [];
        foreach ($this->lightWrites as $entry) {
            self::assertIsArray($entry);
            $entries[] = [
                'mediaFileId' => $entry['mediaFileId'] ?? null,
                'status' => $entry['status'] ?? null,
                'writeHistory' => $entry['writeHistory'] ?? null,
                'fileLog' => ($entry['keepDetail'] ?? false) === true ? $log : '',
            ];
        }

        return $entries;
    }

    private function recordingRunHistory(int|false $historyId, string $taskKey = 'the-task'): TaskRunHistory
    {
        $history = self::createStub(TaskRunHistory::class);
        $history->method('currentTaskKey')->willReturn($taskKey);
        $history->method('add')->willReturnCallback(
            function (TaskRunFile $item, string $status) use ($historyId): Result {
                $this->calls[] = ['runHistoryAdd', $status];

                return $historyId === false
                    ? Result::databaseFailure('history write refused')
                    : Result::successWithInt($historyId);
            },
        );
        $history->method('recordMetadataChanges')->willReturnCallback(
            function (int $mediaFileId): void {
                $this->calls[] = ['recordMetadataChanges', $mediaFileId];
            },
        );

        return $history;
    }

    private function recordingLifecycleRepository(): TaskJobLifecycleRepository
    {
        $repository = self::createStub(TaskJobLifecycleRepository::class);
        $repository->method('updateJobFileStatus')->willReturnCallback(
            function (int $jobId, int $mediaFileId, string $status): Result {
                $this->calls[] = ['updateJobFileStatus', $mediaFileId, $status];

                return Result::success();
            },
        );
        $repository->method('updateJobFileStatusByPath')->willReturnCallback(
            function (int $jobId, string $path, string $status): Result {
                $this->calls[] = ['updateJobFileStatusByPath', $path, $status];

                return Result::success();
            },
        );
        return $repository;
    }

    /**
 * The emit half of the sequence goes through the progress listener, and the
 * progress tick through the same object. Recorded apart because one is the
 * monitor's per-file status and the other its counter.
 */
    private function recordingProgressListener(): BatchProgressListener
    {
        $listener = self::createStub(BatchProgressListener::class);
        $listener->method('onFileStatusChanged')->willReturnCallback(
            function (string $status, int $mediaFileId): void {
                $this->calls[] = ['emit', $mediaFileId, $status];
            },
        );
        $listener->method('onFileProgress')->willReturnCallback(
            function (string $filePath, int $current, int $total): void {
                $this->ticks[] = $current;
                $this->progress[] = ['tick', $current];
            },
        );
        $listener->method('onResultCounts')->willReturnCallback(
            function (TaskRunSummary $counts): void {
                $this->progress[] = ['counts', $counts->evaluated, $counts->failed, $counts->changed];
            },
        );

        return $listener;
    }

    private function recordingLogRepository(): TaskLogRepository
    {
        $repository = self::createStub(TaskLogRepository::class);
        $repository->method('writeFileLog')->willReturnCallback(
            function (int $jobFileId, ?int $jobId, ?int $mediaFileId, string $rawOutput): Result {
                $this->calls[] = ['writeFileLog', $jobFileId, $rawOutput];

                return Result::success();
            },
        );

        return $repository;
    }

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
            new TaskLogCapture(),
        );
    }
}

/** Returns the supplied result through the real processor boundary. */
#[Task(key: 'fixture-failed-routing', label: 'Failure routing', writesFiles: false, mutatesFiles: false)]
final class FailedOutcomeRoutingTask extends AbstractBatchProcessor
{
    /** @var Result<ProcessOutcome> */
    public Result $result;

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        return $this->result;
    }
}
