<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Servarr\Models\ServarrCommandStatus;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTitleRef;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Connections\Servarr\Updates\ServarrFileRenameProcessor;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseInspector;
use App\Library\FileUse\FileUseProbe;
use App\Library\FileUse\FileUseVerdict;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerLibraryRescan;
use App\MediaManager\MediaManagerLibraryRescans;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Notify\MediaServerNotifier;
use App\MediaServer\Notify\RescanConnections;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\RunWait;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\System\MediaManagerRescanLauncher;
use App\Tasks\System\RescanAsks;
use App\Tasks\User\Manage\AskConnectionsToRescan;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaManager\MediaManagerPorts;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\RescanHoldsFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Drives the task through processBatch(), settleFolders() and afterRun(). Sonarr is mocked at
 * ServarrProcessor and ServarrCommandProcessor, the media servers at MediaServerNotifier, and
 * the follow-up read at TaskHandler.
 */
#[AllowMockObjectsWithoutExpectations]
final class AskConnectionsToRescanTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string TITLE = '/tv/Show (2020) {tvdb-1}';

    private ServarrContext $context;
    private ServarrProcessor&Stub $servarrProcessor;
    private ServarrCommandProcessor&MockObject $commands;
    private TaskHandler&MockObject $taskHandler;
    private \App\MediaManager\MediaManagerOwedReads&MockObject $owedReads;
    private ProcessState $processState;

    /** @var array<string, FileUseVerdict> The verdict for each path the launcher's inspector is asked about. */
    private array $verdicts = [];

    /** The task handler the launcher queues a held title through. */
    private TaskHandler&MockObject $heldHandler;

    private RescanHoldsFactory $holds;
    private TaskDeadline $deadline;
    private SpyLogger $logger;

    /** The wait a run asks for when every title it holds waits. */
    private RunWait $runWait;

    private MediaServerNotifier&MockObject $mediaServers;

    /** @var array<string, bool> The run's own options. */
    private array $options = [];

    /** @var array<string, mixed> The run's master options beside dry run and Skip Files in Use. */
    private array $master = [];

    private MediaManagerLibraryRescan&Stub $libraryRescan;

    protected function setUp(): void
    {
        $this->holds = new RescanHoldsFactory();
        $this->deadline = self::createStub(TaskDeadline::class);
        $this->runWait = new RunWait();
        // The run under test is run #3, the run the holds below record, as a worker names it.
        $this->holds->job(3, 'running');
        putenv('TASK_JOB_ID=3');
        $this->logger = new SpyLogger();
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        $this->context = new ServarrContext($meta, self::TITLE, 'http://host', 'key', 1, 'Sonarr');

        $this->servarrProcessor = self::createStub(ServarrProcessor::class);
        $this->servarrProcessor->method('resolveTitle')->willReturn(
            Result::successWithObject(new ServarrTitleRef($this->context, 34)),
        );
        $this->commands = $this->createMock(ServarrCommandProcessor::class);
        $this->taskHandler = $this->createMock(TaskHandler::class);
        $this->owedReads = $this->createMock(\App\MediaManager\MediaManagerOwedReads::class);
        $this->processState = new ProcessState();
        $this->heldHandler = $this->createMock(TaskHandler::class);
        $this->mediaServers = $this->createMock(MediaServerNotifier::class);
        $this->mediaServers->method('rescanOnRequest')->willReturnCallback(fn(array $paths): array => $this->serversFor(array_values(array_filter($paths, is_string(...)))));
        $this->libraryRescan = self::createStub(MediaManagerLibraryRescan::class);
        $this->libraryRescan->method('types')->willReturn(['sonarr', 'radarr']);
    }

    protected function tearDown(): void
    {
        putenv('TASK_JOB_ID');
        parent::tearDown();
    }

    /** @var list<string> The media servers that hold the paths asked about. */
    private array $servers = [];

    /** @var list<list<string>> The paths the media servers were asked about. */
    private array $serverPaths = [];

    /**
     * @param list<string> $paths
     * @return list<string>
     */
    private function serversFor(array $paths): array
    {
        $this->serverPaths[] = $paths;

        return $this->servers;
    }

    public function testDefaultBatchModeIsTitle(): void
    {
        self::assertSame(BatchMode::TITLE, $this->task()->getDefaultBatchMode());
    }

    public function testTheDefaultsNeverSkipAFileARunAlreadyRescanned(): void
    {
        $attribute = (new \ReflectionClass(AskConnectionsToRescan::class))->getAttributes(Task::class)[0]->newInstance();

        self::assertSame(TaskKeys::of(AskConnectionsToRescan::class), $attribute->key);
        self::assertFalse($attribute->defaults['skip_processed']);
        self::assertFalse($attribute->mutatesFiles);
        self::assertFalse($attribute->writesFiles);
    }

    /**
     * A person who asks for a rescan asks for what the media manager does itself, so Lidarr may add an artist by
     * it, and a run Tabularr started by itself has it add none. What the run is follows from its option alone,
     * because a title a person's run hands on to wait is queued as `auto` too.
     *
     * @param array<string, bool> $options
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('whoAsked')]
    public function testOnlyARunAPersonAskedForMayAddATitle(array $options, bool $mayAddTitles): void
    {
        $this->options = $options;
        $rescan = $this->createMock(\App\MediaManager\MediaManagerTitleRescan::class);
        $rescan->method('types')->willReturn(['sonarr']);
        $rescan->method('resolveTitle')->willReturn(Result::successWithObject(new \App\Connections\Servarr\Models\ServarrTitleRef($this->context, 34)));
        $rescan->expects(self::once())->method('rescanAndWait')->with(self::anything(), $mayAddTitles)->willReturn(Result::success());

        $file = new TaskRunFile(self::TITLE . '/E01.mkv');
        self::assertTrue(self::outcome($this->runBatch($this->task(rescan: $rescan), [$file]), $file)->isEvaluated());
    }

    /** @return iterable<string, array{array<string, bool>, bool}> */
    public static function whoAsked(): iterable
    {
        yield 'a person, a schedule, or the API' => [[], true];
        yield 'a title a person\'s run handed on' => [['ask_media_managers' => true, 'ask_media_servers' => false, 'asked_by_tabularr' => false], true];
        yield 'Tabularr by itself' => [['ask_media_servers' => false, 'asked_by_tabularr' => true], false];
    }

    public function testOneRescanPerTitleAndEveryFileSharesItsOutcome(): void
    {
        $files = [new TaskRunFile(self::TITLE . '/E01.mkv'), new TaskRunFile(self::TITLE . '/E02.mkv')];
        $this->commands->expects(self::once())->method('rescanAndWait')->with($this->context, 34)
            ->willReturn(Result::successWithObject(ServarrCommandStatus::Completed));

        $batch = $this->runBatch($this->task(), $files);

        foreach ($files as $file) {
            $outcome = self::outcome($batch, $file);
            self::assertTrue($outcome->isEvaluated());
            self::assertSame('Asked connections to rescan', self::summary($outcome));
        }
    }

    /**
     * A rescan with no answer may still finish in Sonarr, so the title is skipped rather than
     * failed.
     */
    public function testARescanWithNoAnswerSkipsTheTitleWithTheReason(): void
    {
        $file = new TaskRunFile(self::TITLE . '/E01.mkv');
        $this->commands->method('rescanAndWait')->willReturn(
            Result::runtimeFailure('Sonarr command 7 (RescanSeries) was still queued after 600 seconds.', LogLevel::Warning),
        );
        $this->taskHandler->expects(self::never())->method('launch');

        $task = $this->task();
        $outcome = self::outcome($this->runBatch($task, [$file]), $file);
        $task->afterRun();

        self::assertTrue($outcome->isSkipped());
        self::assertSame('The rescan did not finish', self::summary($outcome));
        self::assertNotNull($outcome->report);
        self::assertStringContainsString('still queued after 600 seconds', $outcome->report->details[0]->text);
    }

    public function testARescanThatEndedUnsuccessfullyFailsTheTitleWithTheReason(): void
    {
        $file = new TaskRunFile(self::TITLE . '/E01.mkv');
        $this->commands->method('rescanAndWait')->willReturn(
            Result::commandFailure('Sonarr command 7 (RescanSeries) ended as failed.'),
        );
        $this->taskHandler->expects(self::never())->method('launch');

        $task = $this->task();
        $outcome = self::outcome($this->runBatch($task, [$file]), $file);
        $task->afterRun();

        self::assertTrue($outcome->isFailed());
        self::assertSame('The rescan did not finish', self::summary($outcome));
        self::assertNotNull($outcome->report);
        self::assertStringContainsString('ended as failed', $outcome->report->details[0]->text);
    }

    public function testATitleNoConnectionCoversIsSkippedWithTheReason(): void
    {
        $file = new TaskRunFile(self::TITLE . '/E01.mkv');
        $this->servarrProcessor = self::createStub(ServarrProcessor::class);
        $this->servarrProcessor->method('resolveTitle')->willReturn(Result::noOp('No Sonarr or Radarr connection covers "x".'));
        $this->commands->expects(self::never())->method('rescanAndWait');

        $outcome = self::outcome($this->runBatch($this->task(), [$file]), $file);

        self::assertTrue($outcome->isSkipped());
        self::assertSame('No connection could be asked', self::summary($outcome));
        self::assertNotNull($outcome->report);
        self::assertStringContainsString('No Sonarr or Radarr connection', $outcome->report->details[0]->text);
    }

    public function testADryRunSendsNothing(): void
    {
        $file = new TaskRunFile(self::TITLE . '/E01.mkv');
        $this->commands->expects(self::never())->method('rescanAndWait');
        $this->taskHandler->expects(self::never())->method('launch');
        $this->owedReads->expects(self::never())->method('markRescanned');

        $task = $this->task(dryRun: true);
        $outcome = self::outcome($this->runBatch($task, [$file]), $file);
        $task->afterRun();

        self::assertTrue($outcome->wouldChange);
        self::assertSame('Would ask connections to rescan', self::summary($outcome));
    }

    public function testTheRunEndsWithOneReadOfTheMediaManagersOverTheRescannedTitles(): void
    {
        $other = '/tv/Other (2021) {tvdb-2}';
        $this->commands->method('rescanAndWait')->willReturn(Result::successWithObject(ServarrCommandStatus::Completed));
        $this->taskHandler->expects(self::once())->method('launch')->with([
            'task_key'        => TaskKeys::scan('force-populate-servarr'),
            'target_paths'   => [self::TITLE, $other],
            'trigger_source' => 'auto',
            'scan_gates'     => 'force-populate-servarr',
        ])->willReturn(Result::success());
        // A finished rescan is recorded, so a scan never asks for the title again.
        $this->owedReads->expects(self::once())->method('markRescanned')->with([self::TITLE, $other]);

        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturnCallback(static fn(string $path): string => dirname($path));
        $task = $this->task(titles: $titles);
        $this->runBatch($task, [new TaskRunFile(self::TITLE . '/E01.mkv')]);
        $this->runBatch($task, [new TaskRunFile(self::TITLE . '/E02.mkv')]);
        $this->runBatch($task, [new TaskRunFile($other . '/E01.mkv')]);
        $task->afterRun();
    }


    /**
     * With Skip Files in Use on, admission defers the episode Sonarr is still copying. A
     * rescan then would store its partial size and drop the episodes not copied yet, so the
     * title waits, and the other title is rescanned. The run keeps its result and hands the
     * waiting title to a run of its own. The title's settled file is free, so it is skipped
     * with the sentence that names the file in use, and it is never counted as deferred.
     */
    public function testATitleWithAFileAdmissionDeferredIsNotRescannedAndIsHandedOn(): void
    {
        $title = $this->createTemporaryDirectory('rescan-held');
        $copying = $title . '/Show S01E02.mkv';
        file_put_contents($copying, 'x');
        $this->verdicts[$copying] = FileUseVerdict::inUse('mtime', 'modified 0 s ago', FileUseCause::RecentModification);
        $this->processState->incrementTotalSkipped();
        $this->processState->incrementTotalDeferred(FileUseCause::RecentModification, path: $copying);

        $held = $this->runHeldTitle($title);

        self::assertTrue($held->isSkipped());
        self::assertFalse($held->deferred, 'A free file of a waiting title is not in use.');
        self::assertSame('The title waits for a file in use', self::summary($held));
        self::assertSame(basename($title) . ' waits for S01E02, which is still being written. Tabularr asks for its rescan once it is done.', self::detail($held));
        self::assertSame(['recent_modification' => 1], $this->processState->getDeferredCauses(), 'Only the file in use is counted, with its own cause.');
        self::assertNull($this->runWait->until(), 'A run that asked about another title keeps its result.');
    }

    /**
     * Sonarr copies a series file by file and gives each finished episode its source's old
     * modification time. On the lab the scan had indexed two finished episodes, the held run
     * found them settled and rescanned, and Sonarr dropped the two episodes not copied yet.
     * The episode still arriving is on disk only, so the title folder on disk holds the title.
     */
    public function testAFileInUseThatNoScanIndexedHoldsTheTitle(): void
    {
        $title = $this->createTemporaryDirectory('rescan-held');
        mkdir($title . '/Season 01');
        $arriving = $title . '/Season 01/E03.mkv';
        file_put_contents($arriving, 'x');
        $this->verdicts[$arriving] = FileUseVerdict::inUse('mtime', 'modified 0 s ago', FileUseCause::RecentModification);

        $held = $this->runHeldTitle($title);

        self::assertFalse($held->deferred);
        self::assertSame('The title waits for a file in use', self::summary($held));
        self::assertStringStartsWith(basename($title) . ' waits for E03.mkv, which is still being written.', self::detail($held));
    }

    /**
     * A run whose every title waits does not end. It goes back to the queue as the same run,
     * and looks again once the folder that holds the title has been quiet for the hot window,
     * rather than at once, which would only hold the title again. Its row says what it waits for
     * and when it looks again, and nothing is queued beside it.
     */
    public function testARunWhoseEveryTitleWaitsLooksAgainAsTheSameRun(): void
    {
        $title = $this->createTemporaryDirectory('rescan-held');
        $settledFile = $title . '/E01.mkv';
        file_put_contents($settledFile, 'x');
        touch($settledFile, time() - 4000);
        $this->verdicts[$title] = FileUseVerdict::inUse('mtime', 'modified 0 s ago', FileUseCause::RecentModification);
        $this->commands->expects(self::never())->method('rescanAndWait');
        $this->heldHandler->expects(self::never())->method('launch');
        $this->heldHandler->expects(self::never())->method('launchDelayed');

        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturn($title);
        $task = $this->task(titles: $titles, checkUse: true);
        $outcome = self::outcome($this->runBatch($task, [$file = new TaskRunFile($settledFile)]), $file);
        $task->afterRun();

        self::assertFalse($outcome->deferred);
        self::assertSame(0, $this->processState->getTotalDeferred());
        self::assertGreaterThan(time() + MediaManagerRescanLauncher::HELD_MIN_WAIT_SECONDS + 60, $this->runWait->until() ?? 0);
        self::assertStringStartsWith(basename($title) . ' waits for its folder, where files were added or removed in the last 2 minutes. Tabularr asks for its rescan once it is done. This run looks again at ', $this->runWait->line());
        self::assertSame([PathNormalizer::normalize($title) => 3], $this->holds->jobs(), 'The run itself keeps the hold.');
    }

    /**
     * A title another run already waits for is left to that run, which the file's row names, and
     * that run looks at the title's busy files again, so nobody has to retry them by hand.
     */
    public function testATitleAnotherRunWaitsForIsLeftToThatRun(): void
    {
        $title = $this->busyTitle('busy');
        $this->holds->job(7, 'queued');
        $this->holds->hold($title, time() - 300, 7, RescanAsks::Both);
        $this->commands->expects(self::never())->method('rescanAndWait');
        $this->heldHandler->expects(self::never())->method('launchDelayed');
        $this->processState->incrementTotalSkipped();
        $this->processState->incrementTotalDeferred(FileUseCause::ProcessingQueue, path: $title . '/E02.mkv');

        $task = $this->task(titles: self::parentTitles(), checkUse: true);
        $file = new TaskRunFile($title . '/E01.mkv');
        $outcome = self::outcome($this->runBatch($task, [$file]), $file);
        $task->afterRun();

        self::assertSame('Task run #7 already waits for the title', self::summary($outcome));
        self::assertFalse($outcome->deferred);
        self::assertNull($this->runWait->until());
        self::assertTrue($this->processState->deferredRetried(), 'The run that waits looks at the busy file again.');
    }

    /** With Skip Files in Use off, as a person runs the task, nothing on disk is checked. */
    public function testWithSkipFilesInUseOffTheTitleIsRescannedWhateverIsInUse(): void
    {
        $title = $this->createTemporaryDirectory('rescan-held');
        $this->verdicts[$title] = FileUseVerdict::inUse('mtime', 'modified 0 s ago', FileUseCause::RecentModification);
        $this->commands->expects(self::once())->method('rescanAndWait')->willReturn(Result::successWithObject(ServarrCommandStatus::Completed));
        $this->heldHandler->expects(self::never())->method('launchDelayed');

        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturn($title);
        $file = new TaskRunFile($title . '/E01.mkv');

        self::assertTrue(self::outcome($this->runBatch($this->task(titles: $titles), [$file]), $file)->isEvaluated());
    }

    /**
     * A folder something always writes to holds its title for good. Once the title has been held
     * for 12 hours its rescan is sent, with one line that says why, and it is not queued again. A
     * second title in use, held for less, stays held.
     */
    public function testATitleHeldPastTheLimitIsRescannedOnceAndAnotherHeldTitleStaysHeld(): void
    {
        $busy = $this->busyTitle('busy');
        $moving = $this->busyTitle('moving');
        $this->holds->hold($busy, time() - 43_260, 3, RescanAsks::Both);
        $this->holds->hold($moving, time() - 43_000, 3, RescanAsks::Both);
        $this->commands->expects(self::once())->method('rescanAndWait')->willReturn(Result::successWithObject(ServarrCommandStatus::Completed));
        $this->owedReads->expects(self::once())->method('markRescanned')->with([$busy]);
        $this->taskHandler->method('launch')->willReturn(Result::success());
        $this->heldHandler->expects(self::once())->method('launchDelayed')
            ->with(self::callback(static fn(array $input): bool => $input['target_paths'] === [$moving] && is_array($input['options'] ?? null) && ($input['options']['asked_by_tabularr'] ?? null) === false), self::lessThanOrEqual(200))
            ->willReturn(Result::successWithArray(['job_id' => 12]));

        $task = $this->task(titles: self::parentTitles(), checkUse: true);
        $busyFile = new TaskRunFile($busy . '/E01.mkv');
        $movingFile = new TaskRunFile($moving . '/E01.mkv');
        $sent = self::outcome($this->runBatch($task, [$busyFile]), $busyFile);
        $held = self::outcome($this->runBatch($task, [$movingFile]), $movingFile);
        $task->afterRun();

        self::assertSame('Asked connections to rescan', self::summary($sent));
        self::assertSame('The title waits for a file in use', self::summary($held));
        self::assertCount(1, $this->limitLines());
        self::assertStringStartsWith('Rescanned ' . PathNormalizer::forDisplay($busy) . ' although ' . PathNormalizer::forDisplay($busy) . ' is in use, because its rescan had been held for 12 hours', $this->limitLines()[0]);
        self::assertSame([PathNormalizer::normalize($moving) => 12], $this->holds->jobs());
    }

    /**
     * Every file of a film being played is deferred at admission, so the title forms no batch. It
     * counts the same way, and the end of the run sends its rescan.
     */
    public function testATitleWhoseEveryFileIsPlayedPastTheLimitIsRescannedWhenTheRunEnds(): void
    {
        $film = $this->busyTitle('film');
        $this->holds->hold($film, time() - 50_000, 3, RescanAsks::Both);
        $this->deferAtAdmission($film . '/E01.mkv');
        $this->commands->expects(self::once())->method('rescanAndWait')->willReturn(Result::successWithObject(ServarrCommandStatus::Completed));
        $this->owedReads->expects(self::once())->method('markRescanned')->with([$film]);
        $this->taskHandler->expects(self::once())->method('launch')->willReturn(Result::success());
        $this->heldHandler->expects(self::never())->method('launchDelayed');

        $this->task(titles: self::parentTitles(), checkUse: true)->afterRun();

        self::assertCount(1, $this->limitLines());
        self::assertStringContainsString(PathNormalizer::forDisplay($film . '/E01.mkv') . ' is in use', $this->limitLines()[0]);
        self::assertSame([], $this->holds->jobs());
    }

    /** A run past its own time limit sends no more rescans, and the title is handed to a run of its own. */
    public function testNoRescanIsSentPastTheRunsTimeLimit(): void
    {
        $film = $this->busyTitle('film');
        $this->holds->hold($film, time() - 50_000, 3, RescanAsks::Both);
        $this->deferAtAdmission($film . '/E01.mkv');
        $this->deadline = self::createStub(TaskDeadline::class);
        $this->deadline->method('runLimitReached')->willReturn(true);
        $this->commands->expects(self::never())->method('rescanAndWait');
        $this->heldHandler->expects(self::once())->method('launchDelayed')->willReturn(Result::successWithArray(['job_id' => 12]));

        $this->task(titles: self::parentTitles(), checkUse: true)->afterRun();

        self::assertSame([PathNormalizer::normalize($film) => 12], $this->holds->jobs());
    }

    /**
     * A film played for less than the limit stays held, its first hold is recorded, and the run
     * waits for it as the same run. The file being played is the one deferred, with its cause
     * and the media server that plays it.
     */
    public function testATitleWhoseEveryFileIsPlayedUnderTheLimitStaysHeld(): void
    {
        $film = $this->createTemporaryDirectory('rescan-film');
        $this->deferAtAdmission($film . '/E01.mkv');
        touch($film . '/E01.mkv', time() - 4000);
        $this->verdicts[$film . '/E01.mkv'] = FileUseVerdict::inUse('Plex', 'Plex is playing it', FileUseCause::Playback, 'plex');
        $this->commands->expects(self::never())->method('rescanAndWait');
        $this->heldHandler->expects(self::never())->method('launchDelayed');

        $this->task(titles: self::parentTitles(), checkUse: true)->afterRun();

        self::assertSame([PathNormalizer::normalize($film) => 3], $this->holds->jobs());
        self::assertSame(['playback' => 1], $this->processState->getDeferredCauses());
        self::assertStringStartsWith(basename($film) . ' waits for E01.mkv, which is playing in Plex.', $this->runWait->line());
        self::assertGreaterThanOrEqual(time() + MediaManagerRescanLauncher::OTHER_USE_WAIT_SECONDS - 5, $this->runWait->until() ?? 0);
    }

    /** A run that waited beside the one that sent the rescan at the limit neither rescans nor holds the title again. */
    public function testARunQueuedBeforeTheRescanAtTheLimitNeverHoldsTheTitleAgain(): void
    {
        $title = $this->busyTitle('busy');
        $this->holds->hold($title, time() - 43_300, 3, RescanAsks::Both);
        $this->holds->job(8, 'queued');
        $this->holds->hold($title, time() - 43_300, 8, RescanAsks::Both);
        self::assertTrue($this->holds->repository->sending($title, RescanAsks::Both)->isSuccess());
        self::assertTrue($this->holds->repository->answer($title, RescanAsks::Both)->isSuccess());
        $this->commands->expects(self::never())->method('rescanAndWait');
        $this->heldHandler->expects(self::never())->method('launchDelayed');

        putenv('TASK_JOB_ID=8');
        try {
            $task = $this->task(titles: self::parentTitles(), checkUse: true);
            $file = new TaskRunFile($title . '/E01.mkv');
            $outcome = self::outcome($this->runBatch($task, [$file]), $file);
            $task->afterRun();
        } finally {
            putenv('TASK_JOB_ID');
        }

        self::assertFalse($outcome->deferred);
        self::assertSame('Its rescan was sent while this run waited', self::summary($outcome));

        self::assertSame([], $this->holds->jobs());
    }

    /** A title that settled starts its next hold from the beginning. */
    public function testATitleThatSettledHasNoHoldLeft(): void
    {
        $title = $this->createTemporaryDirectory('rescan-held');
        $this->holds->hold($title, time() - 43_000, 3, RescanAsks::Both);
        $this->commands->expects(self::once())->method('rescanAndWait')->willReturn(Result::successWithObject(ServarrCommandStatus::Completed));
        $this->taskHandler->method('launch')->willReturn(Result::success());
        $this->heldHandler->expects(self::never())->method('launchDelayed');

        $task = $this->task(titles: self::parentTitles(), checkUse: true);
        $this->runBatch($task, [new TaskRunFile($title . '/E01.mkv')]);
        $task->afterRun();

        self::assertSame([], $this->holds->jobs());
        self::assertSame([], $this->limitLines());
    }

    /** @return iterable<string, array{string, bool}> Whether the hold is over after each answer. */
    public static function answersPastTheLimit(): iterable
    {
        yield 'Sonarr could not be reached to look the title up' => ['lookup', false];
        yield 'Sonarr refused the command' => ['refused', false];
        yield 'Sonarr had not finished when the wait ended' => ['unfinished', true];
        yield 'Sonarr ran the rescan and it failed' => ['ran', true];
        yield 'no connection covers the title' => ['uncovered', true];
        yield 'the folder name has no id' => ['no title', true];
        yield 'Sonarr holds no such title' => ['not matched', true];
    }

    /**
     * The hold ends once the rescan was sent or there is nothing to ask. A rescan never taken is
     * tried again by the same run, which goes back to the queue and looks again after the wait for
     * any other use, rather than ending with errors and queuing another run each time, because a
     * media manager that stays down would then add a run every half hour.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('answersPastTheLimit')]
    public function testAHoldPastTheLimitLastsUntilTheMediaManagerTookTheRescan(string $answer, bool $over): void
    {
        $title = $this->busyTitle('busy');
        $this->holds->hold($title, time() - 50_000, 3, RescanAsks::Both);
        $resolved = match ($answer) {
            'lookup' => Result::commandFailure('Sonarr did not answer.'),
            'not matched' => Result::commandFailure('Sonarr has not matched the title yet.')->withFailureReason(\App\MediaManager\MediaManagerNoItemReason::NotMatched),
            'uncovered' => Result::noOp('No Sonarr or Radarr connection covers "x".'),
            'no title' => Result::invalidArgumentFailure('Sonarr has no series at the folder.'),
            default => null,
        };
        if ($resolved !== null) {
            $this->servarrProcessor = self::createStub(ServarrProcessor::class);
            $this->servarrProcessor->method('resolveTitle')->willReturn($resolved);
        }
        $this->commands->method('rescanAndWait')->willReturn(match ($answer) {
            'refused' => Result::commandFailure('POST /command failed: HTTP 503'),
            'ran' => Result::commandFailure('Sonarr command 7 (RescanSeries) ended as failed.')
                ->withFailureReason(\App\MediaManager\MediaManagerCommandFailureReason::RanUnsuccessfully),
            default => Result::runtimeFailure('Sonarr command 7 was still queued after 600 seconds.'),
        });
        $this->heldHandler->expects(self::never())->method('launchDelayed');

        $task = $this->task(titles: self::parentTitles(), checkUse: true);
        $this->runBatch($task, [new TaskRunFile($title . '/E01.mkv')]);
        $task->afterRun();

        self::assertSame($over ? [] : [PathNormalizer::normalize($title) => 3], $this->holds->jobs(), 'A held title stays with the run itself.');
        if ($over) {
            self::assertNull($this->runWait->until());
        } else {
            self::assertEqualsWithDelta(time() + MediaManagerRescanLauncher::OTHER_USE_WAIT_SECONDS, $this->runWait->until() ?? 0, 5, 'The same run looks again after the wait for any other use.');
        }
        self::assertCount(in_array($answer, ['unfinished', 'ran'], true) ? 1 : 0, $this->limitLines());
    }

    /**
     * The line of a run that waits past the limit for a media manager that did not take the rescan
     * leads with the sentence that names the manager and why, because the manager is what the run
     * waits for now, and goes on to say what holds the title and when the run looks again.
     */
    public function testARunWaitingPastTheLimitNamesTheMediaManagerThatDidNotAnswerFirst(): void
    {
        $title = $this->busyTitle('busy');
        $this->holds->hold($title, time() - 50_000, 3, RescanAsks::Both);
        $this->servarrProcessor = self::createStub(ServarrProcessor::class);
        $this->servarrProcessor->method('resolveTitle')->willReturn(Result::commandFailure('Sonarr did not answer.'));
        $watch = self::createStub(\App\Connections\Registry\ConnectionRunWatch::class);
        $watch->method('mayAsk')->willReturn(true);
        $watch->method('sentences')->willReturnCallback(static fn(string $one): string => 'Lab Sonarr did not answer, so ' . $one . '. Nothing is accepting connections at 192.0.2.7:8989.');

        $task = $this->task(titles: self::parentTitles(), checkUse: true, runWatch: $watch);
        $this->runBatch($task, [new TaskRunFile($title . '/E01.mkv')]);
        $task->afterRun();

        self::assertStringStartsWith('Lab Sonarr did not answer, so its titles were not rescanned. Nothing is accepting connections at 192.0.2.7:8989. ' . basename($title) . ' waits for ', $this->runWait->line());
        self::assertStringContainsString(' This run looks again at ', $this->runWait->line());
    }

    /** A run that asks the media servers alone is held and sent at its limit too, and answers no run that asks Sonarr. */
    public function testARunThatAsksTheMediaServersAloneAnswersOnlyItsOwnHold(): void
    {
        $title = $this->busyTitle('busy');
        $this->holds->hold($title, time() - 43_000, 3, RescanAsks::MediaManagers);
        $this->holds->hold($title, time() - 50_000, 3, RescanAsks::MediaServers);
        $this->servers = ['Plex'];
        $this->options = [AskConnectionsToRescan::ASK_MEDIA_MANAGERS => false];
        $this->commands->expects(self::never())->method('rescanAndWait');
        $this->heldHandler->expects(self::never())->method('launchDelayed');

        $task = $this->task(titles: self::parentTitles(), checkUse: true);
        $file = new TaskRunFile($title . '/E01.mkv');
        self::assertSame('Asked connections to rescan', self::summary(self::outcome($this->runBatch($task, [$file]), $file)));
        $task->afterRun();

        self::assertCount(1, $this->limitLines());
        self::assertSame('media_managers', $this->holds->db->querySingle("SELECT group_concat(asks) FROM runtime.mediamanager_rescan_holds WHERE held_since IS NOT NULL"));
    }

    /**
     * A media server that was asked ends no hold whose media manager could not be reached, and the
     * run waits for that manager as the same run.
     */
    public function testAHoldLastsWhenOnlyTheMediaServerTookTheRescan(): void
    {
        $title = $this->busyTitle('busy');
        $this->holds->hold($title, time() - 50_000, 3, RescanAsks::Both);
        $this->servers = ['Plex'];
        $this->servarrProcessor = self::createStub(ServarrProcessor::class);
        $this->servarrProcessor->method('resolveTitle')->willReturn(Result::commandFailure('Sonarr did not answer.'));
        $this->heldHandler->expects(self::never())->method('launchDelayed');

        $task = $this->task(titles: self::parentTitles(), checkUse: true);
        $this->runBatch($task, [new TaskRunFile($title . '/E01.mkv')]);
        $task->afterRun();

        self::assertSame([PathNormalizer::normalize($title) => 3], $this->holds->jobs());
        self::assertNotNull($this->runWait->until());
        self::assertSame([], $this->limitLines());
    }

    /** A dry run neither counts a hold nor ends one, and holds the title whatever its time. */
    public function testADryRunLeavesTheHoldsAlone(): void
    {
        $busy = $this->busyTitle('busy');
        $settled = $this->createTemporaryDirectory('rescan-held');
        $this->holds->hold($busy, time() - 50_000, 3, RescanAsks::Both);
        $this->holds->hold($settled, time() - 50_000, 3, RescanAsks::Both);
        $this->commands->expects(self::never())->method('rescanAndWait');
        $this->heldHandler->expects(self::never())->method('launchDelayed');

        $task = $this->task(dryRun: true, titles: self::parentTitles(), checkUse: true);
        $file = new TaskRunFile($busy . '/E01.mkv');
        $held = self::outcome($this->runBatch($task, [$file]), $file);
        $this->runBatch($task, [new TaskRunFile($settled . '/E01.mkv')]);
        $task->afterRun();

        self::assertSame('The title waits for a file in use', self::summary($held));
        self::assertNull($this->runWait->until(), 'A dry run waits for nothing.');
        self::assertStringContainsString(basename($busy) . ' waits for its folder', (string) $task->closingSentence());
        self::assertTrue($this->processState->deferredRetried(), 'A real run would look at the busy files again by itself.');
        self::assertCount(2, $this->holds->jobs());
    }

    /** What a run that died before its end noted is not read by the next run of the process. */
    public function testTheNextRunReadsTheHoldAgain(): void
    {
        $title = $this->busyTitle('busy');
        $this->holds->hold($title, time() - 50_000, 3, RescanAsks::Both);
        $this->commands->method('rescanAndWait')->willReturn(Result::commandFailure('POST /command failed: HTTP 503'));
        $task = $this->task(titles: self::parentTitles(), checkUse: true);
        $this->runBatch($task, [new TaskRunFile($title . '/E01.mkv')]);
        self::assertTrue($this->holds->repository->end($title)->isSuccess());

        self::assertTrue($task->prepareDiscovery()->isSuccess());
        $file = new TaskRunFile($title . '/E01.mkv');

        self::assertSame('The title waits for a file in use', self::summary(self::outcome($this->runBatch($task, [$file]), $file)));
    }

    /** A title folder in use on disk. */
    private function busyTitle(string $name): string
    {
        $title = $this->createTemporaryDirectory('rescan-' . $name);
        $this->verdicts[$title] = FileUseVerdict::inUse('mtime', 'modified 0 s ago', FileUseCause::RecentModification);

        return $title;
    }

    private function deferAtAdmission(string $file): void
    {
        file_put_contents($file, 'x');
        $this->verdicts[$file] = FileUseVerdict::inUse('playback', 'playing in Plex', FileUseCause::Playback, 'plex');
        $this->processState->incrementTotalSkipped();
        $this->processState->incrementTotalDeferred(FileUseCause::Playback, path: $file);
    }

    private static function parentTitles(): TitlePathResolver&Stub
    {
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturnCallback(static fn(string $path): string => \dirname($path));

        return $titles;
    }

    /** @return list<string> The lines that say a rescan was sent because its hold reached the limit. */
    private function limitLines(): array
    {
        $lines = [];
        foreach ($this->logger->entries as $entry) {
            if (is_string($entry['message']) && str_contains($entry['message'], 'because its rescan had been held')) {
                $lines[] = $entry['message'];
            }
        }

        return $lines;
    }

    /**
     * Runs a held title and a settled one with Skip Files in Use on, and expects the held one
     * queued again with a wait while the settled one is rescanned.
     */
    private function runHeldTitle(string $title): ProcessOutcome
    {
        $other = '/tv/Other (2021) {tvdb-2}';
        $this->commands->expects(self::once())->method('rescanAndWait')->willReturn(Result::successWithObject(ServarrCommandStatus::Completed));
        $this->heldHandler->expects(self::never())->method('launch');
        $this->heldHandler->expects(self::once())->method('launchDelayed')->with([
            'task_key'       => TaskKeys::of(AskConnectionsToRescan::class),
            'target_paths'   => [$title],
            'trigger_source' => 'auto',
            'options'        => ['ask_media_servers' => true, 'check_file_use' => true, 'ask_media_managers' => true, 'asked_by_tabularr' => false],
        ], self::greaterThan(0))->willReturn(Result::successWithInt(9));
        $this->taskHandler->expects(self::once())->method('launch')->with(self::callback(
            static fn(array $input): bool => $input['target_paths'] === [$other],
        ))->willReturn(Result::success());

        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturnCallback(
            static fn(string $path): string => str_starts_with($path, $title) ? $title : \dirname($path),
        );
        $task = $this->task(titles: $titles, checkUse: true);
        $settled = new TaskRunFile($title . '/E01.mkv');
        $held = self::outcome($this->runBatch($task, [$settled]), $settled);
        $this->runBatch($task, [new TaskRunFile($other . '/E01.mkv')]);
        $task->afterRun();

        return $held;
    }

    /** @return iterable<string, array{string, string}> */
    public static function reportPaths(): iterable
    {
        yield 'rescanned' => ['done', 'Asked connections to rescan'];
        yield 'dry' => ['dry', 'Would ask connections to rescan'];
        yield 'timeout' => ['timeout', 'The rescan did not finish'];
        yield 'failed' => ['failed', 'The rescan did not finish'];
        yield 'no title' => ['outside', 'The file is not inside a title folder'];
        yield 'no owner' => ['owner', 'No connection could be asked'];
        yield 'not reached' => ['unreached', 'Not part of the title asked about'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reportPaths')]
    public function testEachResultCarriesItsReport(string $path, string $summary): void
    {
        $context = new ServarrContext($this->context->getMeta(), self::TITLE, 'http://host', 'key', 1, 'Archive TV');
        $this->servarrProcessor = self::createStub(ServarrProcessor::class);
        $this->servarrProcessor->method('resolveTitle')->willReturn($path === 'owner' ? Result::noOp('no connection /private/title') : Result::successWithObject(new ServarrTitleRef($context, 34)));
        $this->commands->expects(in_array($path, ['done', 'failed', 'timeout'], true) ? self::once() : self::never())->method('rescanAndWait')
            ->willReturn(match ($path) {
                'failed' => Result::commandFailure('tool /private/video ended as failed'), 'timeout' => Result::runtimeFailure('tool /private/video was still queued'), default => Result::successWithObject(ServarrCommandStatus::Completed),
            });
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturn($path === 'outside' ? '' : self::TITLE);
        $task = $this->task($path === 'dry', $titles);
        $file = new TaskRunFile(self::TITLE . '/E01.mkv');
        if ($path === 'unreached') {
            $result = $task->processItem($file);
            self::assertTrue($result->isSuccess());
            $outcome = $result->getValue();
            self::assertInstanceOf(ProcessOutcome::class, $outcome);
        } else {
            $outcome = self::outcome($this->runBatch($task, [$file]), $file);
        }
        self::assertSame(in_array($path, ['done', 'dry'], true), $outcome->isEvaluated());
        self::assertSame($path === 'failed', $outcome->isFailed());
        self::assertSame(in_array($path, ['owner', 'outside', 'unreached', 'timeout'], true), $outcome->isSkipped());
        self::assertSame([false, $path === 'dry', false], [$outcome->changed, $outcome->wouldChange, $outcome->matched]);
        self::assertSame($summary, $outcome->report?->summary);
        self::assertSame([], array_filter($outcome->report->details, static fn($detail): bool => $detail->kind === 'tags'));
        if (in_array($path, ['failed', 'timeout', 'owner'], true)) {
            self::assertStringNotContainsString('/private', $summary);
            self::assertStringContainsString('/private', $outcome->report->details[0]->text);
        }
    }

    /** The media servers are asked first and not waited on, and the summary names everyone asked. */
    public function testATitleIsAskedOfItsMediaManagerAndItsMediaServers(): void
    {
        $this->servers = ['Plex', 'Living Room'];
        $this->commands->expects(self::once())->method('rescanAndWait')->willReturn(Result::successWithObject(ServarrCommandStatus::Completed));
        $file = new TaskRunFile(self::TITLE . '/E01.mkv');
        $task = $this->task();

        $outcome = self::outcome($this->runBatch($task, [$file]), $file);

        self::assertSame([[self::TITLE]], $this->serverPaths);
        self::assertSame('Asked connections to rescan', self::summary($outcome));
        self::assertSame('Asked connections to rescan: Sonarr, Plex, and Living Room.', $task->closingSentence());
    }

    /** A media manager with no such title is no failure while a media server was asked. */
    public function testAMediaServerAloneIsEnoughAndTheMediaManagersAnswerFollows(): void
    {
        $this->servers = ['Plex'];
        $this->servarrProcessor = self::createStub(ServarrProcessor::class);
        $this->servarrProcessor->method('resolveTitle')->willReturn(Result::noOp('No media manager covers it.'));
        $file = new TaskRunFile(self::TITLE . '/E01.mkv');

        $outcome = self::outcome($this->runBatch($this->task(), [$file]), $file);

        self::assertTrue($outcome->isEvaluated());
        self::assertSame('Asked connections to rescan', self::summary($outcome));
        self::assertSame(['Plex', 'No media manager covers it.'], array_column($outcome->report->details ?? [], 'text'));
    }

    public function testARescanWithNoAnswerStillSaysWhichMediaServersWereAsked(): void
    {
        $this->servers = ['Plex'];
        $this->commands->method('rescanAndWait')->willReturn(Result::runtimeFailure('still queued', LogLevel::Warning));
        $file = new TaskRunFile(self::TITLE . '/E01.mkv');

        $outcome = self::outcome($this->runBatch($this->task(), [$file]), $file);

        self::assertTrue($outcome->isSkipped());
        self::assertSame('Asked connections to rescan: Plex.', $outcome->report?->details[1]->text);
    }

    public function testEachHalfIsLeftOutByItsOption(): void
    {
        $this->servers = ['Plex'];
        $this->options = ['ask_media_servers' => false];
        $this->commands->expects(self::once())->method('rescanAndWait')->willReturn(Result::successWithObject(ServarrCommandStatus::Completed));
        $file = new TaskRunFile(self::TITLE . '/E01.mkv');
        self::assertSame('Asked connections to rescan', self::summary(self::outcome($this->runBatch($this->task(), [$file]), $file)));
        self::assertSame([], $this->serverPaths);

        $this->options = ['ask_media_managers' => false];
        self::assertSame('Asked connections to rescan', self::summary(self::outcome($this->runBatch($this->task(), [$file]), $file)));
    }

    public function testARunThatAsksNeitherIsRefused(): void
    {
        self::assertNull(AskConnectionsToRescan::optionRefusal([]));
        self::assertNull(AskConnectionsToRescan::optionRefusal(['ask_media_servers' => false]));
        self::assertSame(
            NameMark::fromStars('Turn on *Ask Media Managers* or *Ask Media Servers*.'),
            AskConnectionsToRescan::optionRefusal(['ask_media_managers' => '0', 'ask_media_servers' => false]),
        );
    }

    /** A whole library path costs one request per connection, and the folders below one stay. */
    public function testAWholeLibraryPathIsAskedOnceAndAFolderBelowOneIsKept(): void
    {
        $this->servers = ['Plex'];
        $this->libraryRescan->method('runningMove')->willReturn(Result::successWithString(''));
        $this->libraryRescan->method('rescanLibrary')->willReturn(Result::successWithString('series'));
        $this->commands->expects(self::never())->method('rescanAndWait');
        $task = $this->task();

        self::assertSame(['/tv/Show (2020) {tvdb-1}'], $task->settleFolders(['/tv', '/tv/Show (2020) {tvdb-1}']));
        self::assertSame([['/tv']], $this->serverPaths);
        self::assertSame('Asked connections to rescan: Sonarr Main and Plex.', $task->closingSentence());
        self::assertFalse($task->leftFoldersUnsettled());
    }

    public function testARunOverEverythingAsksEveryConnection(): void
    {
        $this->master = ['run_all' => true];
        $this->libraryRescan->method('runningMove')->willReturn(Result::successWithString(''));
        $this->libraryRescan->method('rescanLibrary')->willReturn(Result::successWithString('series'));
        $task = $this->task();

        self::assertSame([], $task->settleFolders([]));
        self::assertSame('Asked connections to rescan: Sonarr Main and Radarr.', $task->closingSentence());
    }

    /** A rescan of everything beside a move would record the files the move is still copying. */
    public function testAMediaManagerMovingTitlesIsNotAskedAndIsNamed(): void
    {
        $this->servers = ['Plex'];
        $this->libraryRescan->method('runningMove')->willReturn(Result::successWithString('MoveSeries'));
        $task = $this->task();

        $task->settleFolders(['/tv']);

        self::assertSame('Asked connections to rescan: Plex. Sonarr Main is moving titles, so it was not asked.', $task->closingSentence());
        self::assertTrue($task->leftFoldersUnsettled());
    }

    /** @return iterable<string, array{bool}> */
    public static function unreachable(): iterable
    {
        yield 'its queue cannot be read' => [true];
        yield 'the request is refused' => [false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unreachable')]
    public function testAMediaManagerThatCannotBeAskedIsNamedWithItsAnswer(bool $queue): void
    {
        $down = Result::runtimeFailure('Sonarr did not answer.');
        $this->libraryRescan->method('runningMove')->willReturn($queue ? $down : Result::successWithString(''));
        $this->libraryRescan->method('rescanLibrary')->willReturn($down);
        $task = $this->task();

        $task->settleFolders(['/tv']);

        self::assertSame('Sonarr Main could not be asked: Sonarr did not answer.', $task->closingSentence());
    }

    public function testADryRunOverALibraryPathNamesWhoItWouldAsk(): void
    {
        $task = $this->task(dryRun: true);

        $task->settleFolders(['/tv']);

        self::assertSame([], $this->serverPaths);
        self::assertSame('Would ask connections to rescan: Sonarr Main and Plex.', $task->closingSentence());
    }

    public function testAWholeLibraryPathNoConnectionCoversSaysSo(): void
    {
        $task = $this->task();

        self::assertSame([], $task->settleFolders(['/music']));
        self::assertSame('No connection covers these folders.', $task->closingSentence());
    }

    /** A run whose filters take part of the files is about those files, not about the path. */
    public function testARunWithAFilterGoesTitleByTitle(): void
    {
        $this->master = ['include_extensions' => ['mkv']];
        $task = $this->task();

        self::assertSame(['/tv'], $task->settleFolders(['/tv']));
        self::assertNull($task->closingSentence());
    }

    /** The processor outlives a run, so what one run asked is not said by the next. */
    public function testTheNextRunStartsWithNobodyAsked(): void
    {
        $this->servers = ['Plex'];
        $this->options = ['ask_media_managers' => false];
        $task = $this->task();
        $task->settleFolders(['/tv']);
        self::assertNotNull($task->closingSentence());

        $task->settleFolders(['/tv/Show (2020) {tvdb-1}']);

        self::assertNull($task->closingSentence());
    }

    // helpers

    /** @param list<TaskRunFile> $files */
    private function runBatch(AskConnectionsToRescan $task, array $files): BatchContext
    {
        $batch = new BatchContext($files);
        $task->processBatch($batch);

        return $batch;
    }

    private static function summary(ProcessOutcome $outcome): string
    {
        return $outcome->report === null ? '' : $outcome->report->summary;
    }

    /** The text of the outcome's first detail, which names what holds a waiting title. */
    private static function detail(ProcessOutcome $outcome): string
    {
        return $outcome->report?->details[0]->text ?? '';
    }

    private static function outcome(BatchContext $batch, TaskRunFile $file): ProcessOutcome
    {
        $outcome = $batch->getOutcome($file);
        self::assertNotNull($outcome);

        return $outcome;
    }

    private function task(bool $dryRun = false, ?TitlePathResolver $titles = null, bool $checkUse = false, ?\App\Connections\Registry\ConnectionRunWatch $runWatch = null, ?\App\MediaManager\MediaManagerTitleRescan $rescan = null): AskConnectionsToRescan
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => $dryRun, 'check_file_use' => $checkUse, ...$this->master]));
        if ($titles === null) {
            $titles = self::createStub(TitlePathResolver::class);
            $titles->method('getTitlePath')->willReturn(self::TITLE);
        }
        $logger = $this->logger;

        return new AskConnectionsToRescan(
            $config,
            $logger,
            new ResultHandler($logger),
            $titles,
            $rescan !== null ? new \App\MediaManager\MediaManagerTitles(MediaManagerPorts::pathContexts('sonarr'), new \App\MediaManager\MediaManagerTitleRescans(MediaManagerPorts::keyed($rescan)), $logger) : MediaManagerPorts::servarrTitles(
                MediaManagerPorts::servarrCommands($this->servarrProcessor, $this->commands, self::createStub(ServarrFileRenameProcessor::class)),
                $logger,
            ),
            new MediaManagerLibraryRescans(['sonarr' => $this->libraryRescan, 'radarr' => $this->libraryRescan]),
            $this->mediaServers,
            $this->connections(),
            $this->taskHandler,
            new TaskRegistry(),
            $this->owedReads,
            $this->processState,
            $this->launcher(),
            $this->taskOptions(),
            $this->deadline,
            $this->runWait,
            new \App\Core\Utils\DateFormatterFactory($config, new \App\Config\Automatic\AutomaticSettings()),
            $runWatch,
        );
    }

    private function taskOptions(): TaskRunOptions
    {
        $options = new TaskRunOptions();
        $options->initialize($this->options);

        return $options;
    }

    private function connections(): RescanConnections
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(static fn(string $key): ?Connection => match ($key) {
            'sonarr' => new Connection('sonarr', 'Sonarr Main', 'sonarr', true, 'host', 1, false, '', 'key', ''),
            'radarr' => new Connection('radarr', 'Radarr', 'radarr', true, 'host', 1, false, '', 'key', ''),
            'plex'   => new Connection('plex', 'Plex', 'plex', true, 'host', 1, false, '', 'key', ''),
            default  => null,
        });

        return new RescanConnections(FixedLibraryRegistry::of([new Library('all', 'All', '', [
            new LibraryPath('/tv', 'series', 1, 'sonarr', false, ['plex']),
            new LibraryPath('/movies', 'movie', 1, 'radarr', false, []),
            new LibraryPath('/music', 'music', 2, null, false, []),
        ])]), $registry);
    }

    /** A launcher whose inspector finds every file in use, so a held title is queued with a wait. */
    private function launcher(): MediaManagerRescanLauncher
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn(true);
        $verdicts = &$this->verdicts;
        $probe = new class ($verdicts) implements FileUseProbe {
            /** @param array<string, FileUseVerdict> $verdicts */
            public function __construct(private array &$verdicts) {}

            public function probe(string $path): FileUseVerdict
            {
                foreach ($this->verdicts as $known => $verdict) {
                    if (str_replace('\\', '/', $known) === str_replace('\\', '/', $path)) {
                        return $verdict;
                    }
                }

                return FileUseVerdict::free('fake');
            }
        };

        return new MediaManagerRescanLauncher($this->heldHandler, new TaskRegistry(), new FileUseInspector([$probe]), $config, $this->logger, $this->holds->repository, new ResultHandler($this->logger));
    }
}
