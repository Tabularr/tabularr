<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Cli;

use App\Config\Cli\RunOptions;
use App\Core\Cache\VersionedCache;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Logging\LiveLogSink;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogRecord;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Models\ScanStats;
use App\Library\Scanner\LibraryScanner;
use App\Library\Scanner\LibraryScanRunner;
use App\Library\Scanner\MercureRowUpdatePublisher;
use App\Library\Scanner\RowUpdatePublisherFactory;
use App\Library\Scanner\ScanOutcomeSentence;
use App\Library\ValueObjects\ScanGates;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Cli\LibraryScanCliRunner;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Execution\Support\TaskRunEventRecorder;
use App\Tasks\Execution\TaskJobLifecycle;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Logging\TaskLogRepository;
use App\Tasks\System\ScanNotifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Throwable;

/**
 * CLI scans finalize only the jobs they open and preserve the scan's outcome.
 */
final class LibraryScanCliRunnerTest extends TestCase
{
    use \Tests\Support\Scanner\BuildsScanProgressReporterFactories;
    use CreatesTemporaryDirectories;

    private const int JOB_ID = 9;
    private const array TARGET_PATHS = ['/media/tv'];

    private string|false $originalTaskJobId;

    private string $originalMemoryLimit;
    private string $taskLabel;

    /** @var list<array<string, mixed>> */
    private array $created = [];

    /** @var list<array{int, string, ?string}> */
    private array $finished = [];

    /** @var list<array{int, string, int, string}> */
    private array $progress = [];

    /** @var list<?string> Each progress write's step list, or null for a write that keeps the stored one. */
    private array $stagesWritten = [];

    /** The listener the run gave the scanner last. */
    private ?\App\Library\Contracts\ScanProgressListener $scanListener = null;

    private \Tests\Support\Clock\SettableMonotonicClock $clock;

    /** @var list<array{int, array<string, mixed>}> */
    private array $published = [];

    /** @var list<array{int, array<string, int|null>}> */
    private array $counts = [];

    /** @var list<array{EventType, string, ?int}> */
    private array $events = [];

    private LiveLogSink $live;

    /** @var list<bool> Whether the live file still existed at each saved-log write. */
    private array $liveFileAtSave = [];

    /** @var list<array{int, string, ?int, list<string>}> Each finished scan's job, task name, start title id and target paths. */
    private array $announced = [];

    /** @var array<string, int> Each count the run counted again, with how many jobs had ended then. */
    private array $recounted = [];

    /**
     * What the scanner's ledger holds once the scan ended: the changed title folders, the moves,
     * the sidecar-only folders, the folders files went to that held files before, and the files
     * found gone.
     *
     * @var array{list<string>, array<string, list<string>>, list<string>, list<string>, list<string>}
     */
    private array $ledger = [[], [], [], [], []];

    /** @var list<array{list<string>, string, array<string, list<string>>, list<string>, list<string>, list<string>}> Each ledger the run handed the media servers' notifier. */
    private array $toldServers = [];

    /** Whether a ledger handed to the media servers' notifier fails the test, for a scan that threw. */
    private bool $noServerIsTold = false;

    protected function setUp(): void
    {
        $this->originalTaskJobId = getenv('TASK_JOB_ID');
        $this->originalMemoryLimit = (string) ini_get('memory_limit');
        putenv('TASK_JOB_ID');
        $this->clock = new \Tests\Support\Clock\SettableMonotonicClock(100.0);
        $this->live = new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->createTemporaryDirectory('scan-live'));
    }

    /**
     * Restores the environment even when the scan or an assertion throws.
     */
    protected function tearDown(): void
    {
        putenv($this->originalTaskJobId === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $this->originalTaskJobId);
        ini_set('memory_limit', $this->originalMemoryLimit);
    }

    /**
     * A scan from the command line takes the memory the scan tasks declare, as a worker gives
     * them, because no install shape's php.ini sets a limit for the command line, and PHP's
     * 128 MB ran a scan of a large library out of memory.
     */
    public function testTheScanTakesTheMemoryTheScanTasksDeclare(): void
    {
        // A limit below what this process already holds makes PHP warn, so the scan starts on a
        // limit just above it, which is below the 2,048 MB the scan tasks declare.
        $start = max(256, intdiv(memory_get_usage(true), 1048576) + 128);
        self::assertLessThan(\App\Config\SettingsRegistry::SYSTEM_SCAN_MEMORY_LIMIT_MB, $start);
        ini_set('memory_limit', $start . 'M');

        $this->runner(Result::successWithObject(new ScanStats()))->run(null);

        self::assertSame(\App\Config\SettingsRegistry::SYSTEM_SCAN_MEMORY_LIMIT_MB . 'M', ini_get('memory_limit'));
    }

    /**
     * An owned scan stores its summary and completes its job at 100 percent.
     */
    #[DataProvider('ownedJobInputs')]
    public function testAnOwnedRunOpensAndCompletesItsJob(?string $taskJobId, ?string $scanJobId): void
    {
        putenv($taskJobId === null ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $taskJobId);
        $stats = new ScanStats();
        $stats->incrementTotalScanned();
        $stats->incrementTotalScanned();
        $stats->incrementNewFiles();
        $stats->addMissing(1);

        self::assertSame(0, $this->runner(Result::successWithObject($stats))->run($scanJobId));

        $this->assertOpenedJob();
        self::assertSame([[self::JOB_ID, 'completed', null]], $this->finished);
        $this->assertClosingProgress('completed', '1 of 2 files added; 1 changed.');
        self::assertSame([[self::JOB_ID, 'Scan & Update', 41, self::TARGET_PATHS]], $this->announced, 'The scan announces its titles from the id before it ran.');
        self::assertSame([[self::JOB_ID, [
            'total' => 2,
            'evaluated' => 2,
            'failed' => 0,
            'skipped' => 0, 'deferred' => 0,
            'changed' => 2,
            'matched' => 1,
            'would_change' => 0,
            'scope_file_count' => 0,
        ]]], $this->counts);
        self::assertSame([
            [EventType::TaskStarted, "Started '$this->taskLabel' on 1 folder.", self::JOB_ID],
            [EventType::TaskFinished, "'$this->taskLabel' finished: 1 of 2 files added; 1 changed.", self::JOB_ID],
        ], $this->events);
    }

    /**
     * A scan this process opened writes its opening line with the scan's steps, the scan's own
     * lines as it goes, and its finished step list, as a scan the task worker runs does, so the
     * Tasks page follows it to its end rather than showing it stuck at its start.
     */
    public function testAnOwnedRunWritesItsLinesAndItsStepsAsTheWorkersScanDoes(): void
    {
        $stats = new ScanStats();
        $stats->incrementTotalScanned();
        $runner = $this->runner(Result::successWithObject($stats), during: function (): void {
            $this->clock->advance(10.0);
            self::assertNotNull($this->scanListener, 'the scan reports to the run');
            $this->scanListener->onScanProgress(\App\Library\ValueObjects\ScanPhase::mediaInfo(), 40, 'Reading MediaInfo 1 of 4 files');
        });

        self::assertSame(0, $runner->run(null));

        $lines = array_column($this->progress, 3);
        self::assertStringStartsWith('Library scan starts with', $lines[1] ?? '', implode(' | ', $lines));
        self::assertContains('Reading MediaInfo 1 of 4 files', $lines);
        self::assertContains('Finishing the library scan.', $lines);
        $written = array_values(array_filter($this->stagesWritten, static fn(?string $json): bool => $json !== null));
        self::assertNotSame([], $written, 'the run writes its step list');
        self::assertStringContainsString('"Scanned"', $written[count($written) - 1], 'the last step list carries the run\'s counts');
        self::assertInstanceOf(\App\Library\Scanner\NullScanProgressListener::class, $this->scanListener, 'the scanner reports to nobody once the run ends');
    }

    /**
     * The live file goes only after the saved log is stored, because a viewer reads the
     * saved log the moment the live file is gone.
     */
    public function testAnOwnedRunStoresItsLogBeforeRemovingItsLiveFile(): void
    {
        $this->live->write(new LogRecord(LogLevel::Info, 'scanning', '2026-10-08 10:00:00.000 -07:00', 'scan', 42, jobId: self::JOB_ID, sequence: 1));

        self::assertSame(0, $this->runner(Result::successWithObject(new ScanStats()))->run(null));

        self::assertSame([true], $this->liveFileAtSave);
        self::assertFileDoesNotExist($this->live->logFile(self::JOB_ID));
    }

    /** @return array<string, array{?string, ?string}> */
    public static function ownedJobInputs(): array
    {
        return [
            'unset environment' => [null, null],
            'zero job id and empty row update value' => ['0', ''],
            'negative job id and blank row update value' => ['-1', '  '],
        ];
    }

    /**
     * A scan run here hands its ledger to the media servers' notifier once it ended, as the
     * Library Scan task does, so Plex, Jellyfin, and Emby get the same library scans of the
     * folders that changed, the files added and the files gone alike, through the same notifier
     * and its guard. A scan that did not end, or found nothing to open, sends nothing.
     */
    #[DataProvider('jobOwners')]
    public function testAScanHandsItsLedgerToTheMediaServersAsTheTaskDoes(?string $taskJobId, ?string $scanJobId): void
    {
        putenv($taskJobId === null ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $taskJobId);
        $this->ledger = [
            ['/media/tv/Show (2020)', '/media/movies/New (2021)'],
            ['/media/tv/Old (2019)' => ['/media/tv/Show (2020)']],
            ['/media/movies/New (2021)'],
            ['/media/tv/Show (2020)'],
            ['/media/tv/Gone (2018)/Season 01/Gone (2018) - S01E01.mkv'],
        ];

        self::assertSame(0, $this->runner(Result::successWithObject(new ScanStats()), $scanJobId !== null)->run($scanJobId));

        self::assertSame([[
            ['/media/tv/Show (2020)', '/media/movies/New (2021)'],
            'manual',
            ['/media/tv/Old (2019)' => ['/media/tv/Show (2020)']],
            ['/media/movies/New (2021)'],
            ['/media/tv/Show (2020)'],
            ['/media/tv/Gone (2018)/Season 01/Gone (2018) - S01E01.mkv'],
        ]], $this->toldServers);
    }

    /** @return array<string, array{?string, ?string}> */
    public static function jobOwners(): array
    {
        return [
            'a run that opens its own job' => [null, null],
            'a run under a worker\'s job' => ['7', null],
            'a run that writes row updates' => [null, 'scan-job-42'],
        ];
    }

    /** A scan that failed sends the media servers nothing. */
    public function testAScanThatFailedTellsNoServer(): void
    {
        $this->ledger = [['/media/tv/Show (2020)'], [], [], [], ['/media/tv/Show (2020)/a.mkv']];

        self::assertSame(1, $this->runner(Result::runtimeFailure('The scan path is missing.'))->run(null));
        self::assertSame([], $this->toldServers);
    }

    /** A scan that threw sends the media servers nothing, and its exception reaches the caller. */
    public function testAScanThatThrewTellsNoServer(): void
    {
        $this->ledger = [['/media/tv/Show (2020)'], [], [], [], ['/media/tv/Show (2020)/a.mkv']];
        $runner = $this->runner(new RuntimeException('The scan crashed.'));

        $this->noServerIsTold = true;

        $this->expectExceptionObject(new RuntimeException('The scan crashed.'));
        $runner->run(null);
    }

    /** A scan of named paths that are all gone opened nothing, so it sends the media servers nothing. */
    public function testAScanWithNothingToOpenTellsNoServer(): void
    {
        $this->ledger = [['/media/tv/Show (2020)'], [], [], [], []];

        self::assertSame(0, $this->runner(Result::fileNotFoundFailure('Nothing to scan. None of these paths could be opened: /media/tv: That folder is not on disk.', LogLevel::Notice))->run(null));
        self::assertSame([], $this->toldServers);
    }

    /**
     * A failed scan Result closes the owned job as failed and returns 1.
     */
    public function testAScanFailureFinalizesTheOwnedJobAndReturnsOne(): void
    {
        self::assertSame(1, $this->runner(Result::runtimeFailure('The scan path is missing.'))->run(null));

        $this->assertOpenedJob();
        $this->assertFailedJob('The scan path is missing.');
        self::assertSame([], $this->announced, 'A failed scan announces nothing.');
    }

    /**
     * A scan exception closes the job before the original exception reaches the caller.
     */
    public function testAScanExceptionFinalizesTheOwnedJobAndIsRethrown(): void
    {
        $error = new RuntimeException('The scan crashed.');
        $runner = $this->runner($error);
        $this->expectExceptionObject($error);
        try {
            $runner->run(null);
        } finally {
            $this->assertOpenedJob();
            $this->assertFailedJob('The scan crashed.');
        }
    }

    /**
     * A scan run here counts again the counts its writes left stale, the stored ones and the
     * default Folder view's, before its job ends, as the task worker does when a run ends, also
     * when the scan failed after it wrote.
     */
    #[DataProvider('scanOutcomes')]
    public function testTheScanCountsTheSharedCountsAgainBeforeItsJobEnds(bool $fails): void
    {
        $this->runner($fails ? Result::runtimeFailure('The scan path is missing.') : Result::successWithObject(new ScanStats()))->run(null);

        self::assertSame(['shared' => 0, 'folder' => 0], $this->recounted);
        self::assertCount(1, $this->finished);
    }

    /** @return array<string, array{bool}> */
    public static function scanOutcomes(): array
    {
        return ['a scan that succeeded' => [false], 'a scan that failed' => [true]];
    }

    /**
     * A worker job stays under its worker's lifecycle on success and failure.
     */
    #[DataProvider('workerJobInputs')]
    public function testAnExistingTaskJobIsNeitherOpenedNorFinalized(string $jobId, bool $fails): void
    {
        putenv('TASK_JOB_ID=' . $jobId);
        $result = $fails ? Result::runtimeFailure('The scan failed.') : Result::successWithObject(new ScanStats());

        self::assertSame($fails ? 1 : 0, $this->runner($result)->run(null));

        $this->assertNoJobLifecycle();
        self::assertSame($jobId, getenv('TASK_JOB_ID'));
    }

    /** @return array<string, array{string, bool}> */
    public static function workerJobInputs(): array
    {
        return [
            'job one succeeds' => ['1', false],
            'job one fails' => ['1', true],
            'padded job id succeeds' => [' 42 ', false],
            'padded job id fails' => [' 42 ', true],
        ];
    }

    /**
     * A row update job wires its publisher without creating or finalizing a CLI job.
     */
    #[DataProvider('scanFailures')]
    public function testARowUpdatesJobDoesNotOwnAJob(bool $fails): void
    {
        $result = $fails ? Result::runtimeFailure('The scan failed.') : Result::successWithObject(new ScanStats());

        self::assertSame($fails ? 1 : 0, $this->runner($result, true)->run(' scan-job-42 '));

        $this->assertNoJobLifecycle();
        self::assertFalse(getenv('TASK_JOB_ID'));
    }

    /** @return array<string, array{bool}> */
    public static function scanFailures(): array
    {
        return ['success' => [false], 'failure' => [true]];
    }

    /**
     * A scan of named paths that are all gone completes with the scan's sentence and exits 0,
     * as the worker's scan task does, so it raises no failed-task alert.
     */
    public function testATargetedScanWithNothingToOpenCompletesItsJob(): void
    {
        $sentence = 'Nothing to scan. None of these paths could be opened: /media/tv: That folder is not on disk.'
            . ' No files were indexed and nothing was removed from the library.';

        self::assertSame(0, $this->runner(Result::fileNotFoundFailure($sentence, LogLevel::Notice))->run(null));

        $this->assertOpenedJob();
        self::assertSame([[self::JOB_ID, 'completed', $sentence]], $this->finished);
        self::assertSame([], $this->announced, 'A scan that opened nothing announces nothing.');
    }

    /**
     * A whole-library scan with nothing to open is still a failure, because every library it
     * was meant to cover is out of reach.
     */
    public function testAWholeLibraryScanWithNothingToOpenStillFails(): void
    {
        $sentence = 'Nothing to scan. None of these paths could be opened: /media/tv: That folder is not on disk.';

        self::assertSame(1, $this->runner(Result::fileNotFoundFailure($sentence, LogLevel::Notice), directories: [])->run(null));

        self::assertSame([[self::JOB_ID, 'failed', $sentence]], $this->finished);
    }

    /**
     * A `--dir` scan named at a library path itself that opens nothing fails, because the
     * scanner gives it the filesystem kind.
     */
    public function testAScanNamedAtALibraryPathWithNothingToOpenFails(): void
    {
        $sentence = 'Nothing to scan. None of these paths could be opened: /media/tv: That folder is not on disk.';

        self::assertSame(1, $this->runner(Result::fileSystemFailure($sentence, LogLevel::Notice))->run(null));

        self::assertSame([[self::JOB_ID, 'failed', $sentence]], $this->finished);
    }

    /**
     * An incomplete scan keeps its warning through the summary's terminal verdict.
     */
    public function testAnIncompleteScanKeepsItsSummaryMessage(): void
    {
        $stats = new ScanStats();
        $stats->recordUnreadableDirectories(['/media/tv/private']);

        self::assertSame(0, $this->runner(Result::successWithObject($stats))->run(null));

        $message = ScanOutcomeSentence::forStats($stats);
        self::assertNotNull($message);
        self::assertSame([[self::JOB_ID, 'completed', $message]], $this->finished);
        $this->assertClosingProgress('completed', $message);
        self::assertSame([EventType::TaskFinished, $message, self::JOB_ID], $this->events[1]);
    }

    /**
     * Builds a real lifecycle over observers and substitutes the scan outcome.
     * @param Result<ScanStats|null>|Throwable $outcome
     * @param list<string> $directories The CLI's --dir values; empty is a whole-library run.
     */
    private function runner(Result|Throwable $outcome, bool $rowUpdates = false, array $directories = [' /media/tv ', ''], ?\Closure $during = null): LibraryScanCliRunner
    {
        $registry = new TaskRegistry();
        $definition = $registry->get(TaskKeys::scan('scan-and-update'));
        self::assertNotNull($definition);
        $this->taskLabel = $definition->getLabel();

        $repository = self::createStub(TaskJobLifecycleRepository::class);
        $repository->method('createJob')->willReturnCallback($this->captureJob(...));
        $repository->method('markRunning')->willReturn(Result::successWithInt(1, '', LogLevel::Debug));
        $repository->method('updateWorkerPid')->willReturn(Result::successWithInt(1, '', LogLevel::Debug));
        $repository->method('finalizeUnresolvedJobFiles')->willReturn(Result::successWithInt(0, '', LogLevel::Debug));
        $repository->method('markFinished')->willReturnCallback(function (int $jobId, string $status, ?string $error = null): Result {
            $this->finished[] = [$jobId, $status, $error];
            return Result::successWithInt(1, '', LogLevel::Debug);
        });
        $repository->method('updateProgress')->willReturnCallback(function (int $jobId, string $status, int $percent, ?string $message, ?string $rawOutput = null, ?string $stagesJson = null): Result {
            $this->progress[] = [$jobId, $status, $percent, (string) $message];
            $this->stagesWritten[] = $stagesJson;
            return Result::successWithInt(1, '', LogLevel::Debug);
        });
        $repository->method('updateResultCounts')->willReturnCallback($this->captureCounts(...));
        $repository->method('updateResultSnapshot')->willReturn(Result::successWithInt(1, '', LogLevel::Debug));
        // How far the run got, which a failed run's closing event carries.
        $repository->method('storedPercent')->willReturn(37);

        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishTaskEvent')->willReturnCallback(function (int $jobId, MercureEvent $event): Result {
            $this->published[] = [$jobId, $event->toArray()];
            return Result::success('', LogLevel::Debug);
        });
        $recorder = self::createStub(EventRecorder::class);
        $recorder->method('record')->willReturnCallback(function (EventType $type, string $message, ?int $jobId = null): void {
            $this->events[] = [$type, $message, $jobId];
        });
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $lifecycle = new TaskJobLifecycle($repository, $publisher, $handler, $logger, $registry, new TaskRunEventRecorder($recorder, self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class), self::createStub(\App\Library\Paths\TitlePathResolver::class)), $this->live, self::createStub(\App\Tasks\Execution\AwaitedOutages::class), self::createStub(\App\Tasks\Jobs\RunFolderHold::class));

        $scan = $this->createMock(LibraryScanRunner::class);
        $scanCall = $scan->expects($this->once())->method('run')->with(self::equalTo(ScanGates::scanAndUpdate()));
        if ($outcome instanceof Throwable) {
            $scanCall->willThrowException($outcome);
        } elseif ($during !== null) {
            $scanCall->willReturnCallback(static function () use ($during, $outcome): Result {
                $during();

                return $outcome;
            });
        } else {
            $scanCall->willReturn($outcome);
        }
        $scanner = $this->createMock(LibraryScanner::class);
        $scanner->expects($rowUpdates ? $this->once() : $this->never())->method('setRowUpdatePublisher')
            ->with(self::isInstanceOf(MercureRowUpdatePublisher::class));
        $scanner->method('changedTitlePaths')->willReturnCallback(fn(): array => $this->ledger[0]);
        $scanner->method('moveDestinations')->willReturnCallback(fn(): array => $this->ledger[1]);
        $scanner->method('sidecarOnlyTitlePaths')->willReturnCallback(fn(): array => $this->ledger[2]);
        $scanner->method('heldMoveDestinations')->willReturnCallback(fn(): array => $this->ledger[3]);
        $scanner->method('goneFiles')->willReturnCallback(fn(): array => $this->ledger[4]);
        $scanner->method('setProgressListener')->willReturnCallback(function (\App\Library\Contracts\ScanProgressListener $listener): void {
            $this->scanListener = $listener;
        });
        $scanner->method('stageSnapshot')->willReturnCallback(fn(): \App\Core\Progress\StageSnapshot => $this->scanListener instanceof \App\Library\Scanner\NullScanProgressListener || $this->scanListener === null
            ? \App\Core\Progress\StageSnapshot::empty()
            : \App\Library\Scanner\ScanProgressReporter::pendingSnapshot(\App\Library\ValueObjects\ScanPlan::fromGates(ScanGates::scanAndUpdate(), ['plex'])));
        $factory = new RowUpdatePublisherFactory(
            new \App\Core\Utils\SystemMonotonicClock(),
            $publisher,
            $logger,
            $handler,
        );
        $options = self::createStub(RunOptions::class);
        $options->method('getDirectories')->willReturn($directories);
        $options->method('getTriggerSource')->willReturn('manual');
        $capture = new TaskLogCapture();
        $capture->appendJobLogLine('scan line');
        $logs = self::createStub(TaskLogRepository::class);
        $logs->method('appendJobLog')->willReturnCallback(function (int $jobId): void {
            $this->liveFileAtSave[] = is_file($this->live->logFile($jobId));
        });

        $notifier = self::createStub(ScanNotifier::class);
        $notifier->method('begin')->willReturn(41);
        $notifier->method('finished')->willReturnCallback(
            function (int $jobId, string $taskName, ?int $startTitleId, ScanStats $stats, array $ledger, array $libraryIds, array $paths): void {
                $this->announced[] = [$jobId, $taskName, $startTitleId, Cast::toStringList($paths)];
            },
        );

        $broadcaster = self::createStub(LibraryChangeBroadcaster::class);
        $broadcaster->method('afterScanLedger')->willReturnCallback(
            function (array $changed, string $trigger, array $moves = [], array $sidecars = [], array $held = [], array $gone = []): void {
                if ($this->noServerIsTold) {
                    self::fail('A scan that did not end told the media servers what it found.');
                }
                $this->toldServers[] = [
                    Cast::toStringList($changed),
                    $trigger,
                    array_map(Cast::toStringList(...), Cast::toStringKeyedArray($moves)),
                    Cast::toStringList($sidecars),
                    Cast::toStringList($held),
                    Cast::toStringList($gone),
                ];
            },
        );

        $scanProgress = self::buildScanProgressReporterFactory(\Tests\Support\StubConnectionRegistry::allScanProviders()->providers(), $logger);

        return new LibraryScanCliRunner(
            $options,
            $scan,
            $scanner,
            $lifecycle,
            $factory,
            $logger,
            $handler,
            self::createStub(VersionedCache::class),
            $capture,
            $logs,
            new TaskRegistry(),
            $notifier,
            new \App\Tasks\Execution\WorkerMemoryLimit($logger, $this->machineWith16Gigabytes()),
            new \App\Core\Database\Changes\SharedCountRefresher(new \Tests\Support\Database\KeptSharedCounts(), [new class (function (): void {
                $this->recounted['shared'] = count($this->finished);
            }) implements \App\Core\Database\Changes\SharedCountSource {
                public function __construct(private readonly \Closure $counted) {}

                public function refreshSharedCounts(): void
                {
                    ($this->counted)();
                }
            }], [new class (function (): void {
                $this->recounted['folder'] = count($this->finished);
            }) implements \App\Core\Database\Changes\RunEndCount {
                public function __construct(private readonly \Closure $counted) {}

                public function countAfterRun(): void
                {
                    ($this->counted)();
                }
            }]),
            new \App\Tasks\Execution\Support\TaskProgressReporterFactory($this->clock, $repository, $publisher, $handler, self::createStub(\App\Core\Events\EventFlusher::class), new \App\Tasks\Batch\Progress\RunStopWrites(self::createStub(\App\Core\Logging\LoggerInterface::class), self::createStub(\App\Core\Database\MainConnection::class))),
            $scanProgress,
            new \App\Tasks\Execution\Support\TaskScanProgressListenerFactory(),
            $broadcaster,
        );
    }

    /**
     * A machine with 16 GB and no memory ceiling of a container, so the limit a test reads does not
     * follow how much memory the computer that runs the test has free.
     */
    private function machineWith16Gigabytes(): \App\Core\Diagnostics\HostResources
    {
        $root = $this->createTemporaryDirectory('scan-machine');
        mkdir($root . '/proc');
        mkdir($root . '/cgroup');
        file_put_contents($root . '/proc/meminfo', sprintf("MemTotal:       %d kB\n", 16384 * 1024));

        return new \App\Core\Diagnostics\HostResources($root . '/proc', $root . '/cgroup');
    }

    /**
     * Captures the job payload without writing to a database.
     * @param array<string, mixed> $payload
     * @return Result<int>
     */
    private function captureJob(array $payload): Result
    {
        $snapshot = $payload['result_snapshot'] ?? null;
        $payload['result_snapshot'] = $snapshot instanceof TaskResultSnapshot ? $snapshot->toArray() : $snapshot;
        // The run's worker is this process, which the expectation names by its id.
        $worker = $payload['worker'] ?? null;
        $payload['worker'] = $worker instanceof ProcessIdentity ? $worker->pid : $worker;
        $this->created[] = $payload;
        return Result::successWithInt(self::JOB_ID);
    }

    /**
     * Captures the summary counts stored for the job.
     * @param array<string, int|null> $counts
     * @return Result<int>
     */
    private function captureCounts(int $jobId, array $counts): Result
    {
        $this->counts[] = [$jobId, $counts];
        return Result::successWithInt(1, '', LogLevel::Debug);
    }

    /**
     * The job opens under the Scan & Update task for its normalized target directories, and
     * records that kind, because a Scan & Update is what the script runs.
     */
    private function assertOpenedJob(): void
    {
        self::assertSame([[
            'preset_snapshots' => [],
            'task_key' => TaskKeys::scan('scan-and-update'),
            'status' => 'running',
            'worker' => getmypid(),
            'target_paths' => self::TARGET_PATHS,
            'trigger_source' => 'cli',
            'options'        => ['scan_gates' => 'scan-and-update'],
            'result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::System)->toArray(),
            'result_columns' => [],
        ]], $this->created);
        self::assertSame((string) self::JOB_ID, getenv('TASK_JOB_ID'));
    }

    /**
     * Both stored progress and its published event close at 100 percent, after the opening lines.
     */
    private function assertClosingProgress(string $status, string $message): void
    {
        self::assertSame([self::JOB_ID, 'running', 5, 'CLI task started.'], $this->progress[0] ?? null);
        self::assertStringStartsWith('Library scan starts with', $this->progress[1][3] ?? '', 'the run names its steps, as the worker\'s scan does');
        self::assertSame([self::JOB_ID, $status, 100, $message], $this->progress[count($this->progress) - 1]);
        [$jobId, $event] = $this->published[count($this->published) - 1];
        self::assertSame(self::JOB_ID, $jobId);
        self::assertSame($status, $event['status']);
        self::assertSame($status === 'failed' ? 37 : 100, $event['percent'], 'a completed run closes at 100 and a failed one at the percent it reached');
        self::assertSame($message, $event['message']);
        self::assertSame(self::TARGET_PATHS[0], $event['current_file']);
        self::assertSame(TaskKeys::scan('scan-and-update'), $event['task_key']);
    }

    /**
     * Scan failures keep their cause on the job and record the task's failure event.
     */
    private function assertFailedJob(string $message): void
    {
        self::assertSame([[self::JOB_ID, 'failed', $message]], $this->finished);
        $this->assertClosingProgress('failed', $message);
        self::assertSame([], $this->counts);
        self::assertSame([
            [EventType::TaskStarted, "Started '$this->taskLabel' on 1 folder.", self::JOB_ID],
            [EventType::TaskFailed, "'$this->taskLabel' failed.", self::JOB_ID],
        ], $this->events);
    }

    /**
     * A subprocess leaves all job and event transitions to its owner.
     */
    private function assertNoJobLifecycle(): void
    {
        self::assertSame([], $this->created);
        self::assertSame([], $this->finished);
        self::assertSame([], $this->counts);
        self::assertSame([], $this->progress);
        self::assertSame([], $this->published);
        self::assertSame([], $this->events);
    }
}
