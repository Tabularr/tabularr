<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Config\Config;
use App\Connections\Servarr\Models\ServarrLanguageMapper;
use App\Connections\Servarr\Services\ServarrTitleRecords;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Files\RemoteRenameWait;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StringUtils;
use App\Library\Files\MediaWriteTransaction;
use App\Library\FileUse\FileUseInspector;
use App\Library\FileUse\FileUseProbe;
use App\Library\FileUse\FileUseVerdict;
use App\Library\Libraries\Location\MediaLocationMove;
use App\Library\Libraries\Location\MediaLocationMoveRepository;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerFolderRenamers;
use App\MediaManager\Models\MediaManagerFolderRename;
use App\MediaManager\Models\MediaManagerFolderRenameState;
use App\MediaManager\Models\MediaManagerFolderSuggestion;
use App\MediaManager\TitleFolders\MediaTitleFolderChoice;
use App\MediaManager\TitleFolders\MediaTitleFolderChoiceRepository;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\ListedRunTitles;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Processors\ReportUnitTracker;
use App\Tasks\Batch\Processors\StoppedTitleFolderMoves;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\MetadataChangeKind;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Logging\BatchLogPresenter;
use App\Tasks\User\Rename\EpisodeRenameRunFactory;
use App\Tasks\User\Rename\KeptTitleFolderMove;
use App\Tasks\User\Rename\MovedTitleFolder;
use App\Tasks\User\Rename\RenameReport;
use App\Tasks\User\Rename\SpecialCharacterOptions;
use App\Tasks\User\Rename\SyncTitleFolderName;
use App\Tasks\User\Rename\TitleFolderFileUse;
use App\Tasks\User\Rename\TitleFolderNameOptions;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\MediaManager\MediaManagerPorts;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\HoldsFolderClaims;
use Tests\Support\Tasks\KeepsWatchHistoryInRuns;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TitleTagPolicyFixture;

/**
 * SyncTitleFolderName does its work in beforeBatch(): it resolves the title path from
 * the first item and hands the whole batch to ServarrProcessor::renameTitleDirectory().
 * The transform under test is that dispatch and its guards (empty batch / unresolvable
 * title path both skip the Servarr call).
 */
#[AllowMockObjectsWithoutExpectations]
final class SyncTitleFolderNameTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use HoldsFolderClaims;
    use KeepsWatchHistoryInRuns;
    /** Whether the run starts the task with its title folders, as a run by pages does, or with its whole list. */
    private bool $byTitles = false;

    /** @var TitlePathResolver&MockObject */
    private TitlePathResolver $titlePathResolver;

    /** @var ServarrProcessor&MockObject */
    private ServarrProcessor $servarrProcessor;

    /** @var RemoteRenameWait&MockObject */
    private RemoteRenameWait $remoteRenameWait;

    /** @var list<string> What the media manager, the kept names, and the stored paths were asked, in order. */
    private array $asked = [];

    /** @var list<string> What the run wrote down of each move, and the request between, in order. */
    private array $written = [];

    /** Whether the database takes the new path of a folder. */
    private bool $libraryIsWritten = true;

    /** @var list<FileUseProbe> The checks Check File Use asks, none unless a test adds one. */
    private array $fileUseProbes = [];

    protected function setUp(): void
    {
        $this->titlePathResolver = $this->createMock(TitlePathResolver::class);
        $this->servarrProcessor = $this->createMock(ServarrProcessor::class);
        $this->remoteRenameWait = $this->createMock(RemoteRenameWait::class);
    }

    public function testDefaultBatchModeIsTitle(): void
    {
        self::assertSame(BatchMode::TITLE, $this->processor()->getDefaultBatchMode());
    }

    public function testResolvesTitlePathAndDispatchesTheWholeBatchToSyncTitleFolderName(): void
    {
        $first = new TaskRunFile('/library/series/Show/Season 01/Show - S01E01.mkv');
        $second = new TaskRunFile('/library/series/Show/Season 01/Show - S01E02.mkv');

        $this->titlePathResolver->expects($this->once())
            ->method('getTitlePath')
            ->with('/library/series/Show/Season 01/Show - S01E01.mkv')
            ->willReturn('/library/series/Show');

        $this->servarrProcessor->expects($this->once())
            ->method('renameTitleDirectory')
            ->with(
                '/library/series/Show',
                $this->callback(static fn(array $items): bool => $items === [$first, $second]),
            )
            ->willReturn(Result::successWithObject(new MediaManagerFolderRename('New Folder', MediaManagerFolderRenameState::Requested)));

        $this->processor()->processBatch(new BatchContext([$first, $second]));
    }

    public function testEmptyBatchNeverTouchesTheResolverOrServarr(): void
    {
        $this->titlePathResolver->expects($this->never())->method('getTitlePath');
        $this->servarrProcessor->expects($this->never())->method('renameTitleDirectory');

        $this->processor()->processBatch(new BatchContext([]));
    }

    public function testUnresolvableTitlePathSkipsTheRename(): void
    {
        $item = new TaskRunFile('/loose/file.mkv');

        $this->titlePathResolver->method('getTitlePath')->willReturn('');
        $this->servarrProcessor->expects($this->never())->method('renameTitleDirectory');

        $this->processor()->processBatch(new BatchContext([$item]));
    }

    // The post-rename broadcast

    // The *arr is never asked to rescan here: the rename above was the Servarr
    // call, so it already knows. Only the media-server half is a decision. A
    // hard-coded `true` would tell Plex about every folder rename whether or not
    // anybody had opted in.

    public function testAFinishedRenameTellsMediaServersOfBothFoldersWhenTheRunAsksForIt(): void
    {
        $order = [];
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('mediaServerTakesChanges')->with('/media/Series/Show (2020)')->willReturn(true);
        $broadcaster->expects(self::never())->method('afterInPlaceChange');
        $broadcaster->expects(self::once())
            ->method('afterMediaManagerMovedFolder')
            ->with('/media/Series/Show (2020)', '/media/Series/New Folder')
            ->willReturnCallback(static function () use (&$order): void {
                $order[] = 'told';
            });
        $this->servarrProcessor->expects(self::once())->method('awaitTitleFolderMove')->with('/media/Series/New Folder', 42)
            ->willReturnCallback(static function () use (&$order): Result {
                $order[] = 'finished';

                return Result::success();
            });
        $this->remoteRenameWait->expects(self::once())->method('untilSeen')->with('/media/Series/Show (2020)', '/media/Series/New Folder')
            ->willReturnCallback(static function () use (&$order): bool {
                $order[] = 'seen';

                return true;
            });

        $outcome = $this->requestedRename($broadcaster, true);

        self::assertSame(['finished', 'seen', 'told'], $order, 'A server asked before the move ends reads a folder that is going.');
        self::assertSame([], self::texts($outcome->report));
    }

    /** The library's rows follow the folder before a media server is told of it, so each file keeps its ID. */
    public function testTheLibraryFollowsTheFolderBeforeAMediaServerIsTold(): void
    {
        $broadcaster = self::createStub(LibraryChangeBroadcaster::class);
        $broadcaster->method('mediaServerTakesChanges')->willReturn(true);
        $broadcaster->method('afterMediaManagerMovedFolder')->willReturnCallback(function (): void {
            $this->asked[] = 'server';
        });
        $this->servarrProcessor->method('awaitTitleFolderMove')->willReturn(Result::success());
        $this->remoteRenameWait->method('untilSeen')->willReturn(true);

        self::assertTrue($this->requestedRename($broadcaster, true)->changed);
        self::assertSame(['library Show (2020) > New Folder', 'server'], $this->asked);
    }

    /** @return iterable<string, array{0: Result<null>, 1: bool, 2: list<string>, 3?: bool}> How a move ends, and what becomes of the note of it. */
    public static function endsOfAMove(): iterable
    {
        yield 'the library follows the folder' => [Result::success(), true, ['write Show (2020) > New Folder', 'request', 'done']];
        yield 'Sonarr did not finish in time' => [Result::runtimeFailure('Main command 9 (MoveSeries) was still started after 600 seconds.'), false, ['write Show (2020) > New Folder', 'request', 'left']];
        yield 'the database did not take the new path' => [Result::success(), true, ['write Show (2020) > New Folder', 'request', 'left'], false];
        yield 'this host sees the folder at neither path' => [Result::success(), false, ['write Show (2020) > New Folder', 'request', 'left']];
    }

    /**
     * The move is written down before Sonarr is asked for it, and the note goes only once the library has
     * the new folder, so a run stopped at any point in between leaves it for the background runner.
     *
     * @param Result<null> $finished
     * @param list<string> $written
     */
    #[DataProvider('endsOfAMove')]
    public function testTheMoveIsWrittenDownBeforeItIsAskedFor(Result $finished, bool $isSeen, array $written, bool $libraryIsWritten = true): void
    {
        $this->libraryIsWritten = $libraryIsWritten;
        $this->titlePathResolver->method('getTitlePath')->willReturn('/media/Series/Show (2020)');
        $this->servarrProcessor->method('renameTitleDirectory')->willReturnCallback(function (string $titlePath, ?array $files, ?\Closure $beforeRequest): Result {
            self::assertNotNull($beforeRequest);
            $beforeRequest('/media/Series/New Folder');
            $this->written[] = 'request';

            return Result::successWithObject(new MediaManagerFolderRename('New Folder', MediaManagerFolderRenameState::Requested, newTitlePath: '/media/Series/New Folder', itemId: 42));
        });
        $this->servarrProcessor->method('awaitTitleFolderMove')->willReturn($finished);
        $this->remoteRenameWait->method('untilSeen')->willReturn($isSeen);

        $this->processor()->processBatch(new BatchContext([new TaskRunFile('/media/Series/Show (2020)/S01/e01.mkv')]));

        self::assertSame($written, $this->written);
    }

    /** The folder an option names is written down too, by the name the option gives it. */
    public function testAMoveToAnOptionsNameIsWrittenDownToo(): void
    {
        $titlePath = $this->suggestsFor('/media/Series/Old', 'Café ★ A Title (2002) {tvdb-1}');
        $this->servarrProcessor->method('moveTitleDirectory')->willReturnCallback(function (string $titlePath, string $name, ?\Closure $beforeRequest): Result {
            self::assertNotNull($beforeRequest);
            $beforeRequest(dirname($titlePath) . '/' . $name);

            return Result::commandFailure('The media manager did not accept the title path update');
        });

        $this->processor(options: ['replace_special_characters' => true])->processBatch(new BatchContext([new TaskRunFile($titlePath . '/S01/e01.mkv')]));

        self::assertSame(['write Old > Café _ A Title (2002) {tvdb-1}', 'left'], $this->written, 'Sonarr may have taken a request it gave no answer to');
    }

    /** The note of a folder an option names stays too while the database does not take the new path. */
    public function testTheNoteOfAnOptionsNameStaysWhileTheLibraryHasTheOldFolder(): void
    {
        $this->libraryIsWritten = false;
        $titlePath = $this->suggestsFor('/media/Series/Old', 'Café ★ A Title (2002) {tvdb-1}');
        $this->servarrProcessor->method('moveTitleDirectory')->willReturnCallback(static function (string $titlePath, string $name, ?\Closure $beforeRequest): Result {
            self::assertNotNull($beforeRequest);
            $beforeRequest(dirname($titlePath) . '/' . $name);

            return Result::successWithObject(new MediaManagerFolderRename($name, MediaManagerFolderRenameState::Requested, newTitlePath: dirname($titlePath) . '/' . $name, itemId: 42));
        });
        $this->remoteRenameWait->method('untilSeen')->willReturn(true);

        $this->processor(options: ['replace_special_characters' => true])->processBatch(new BatchContext([new TaskRunFile($titlePath . '/S01/e01.mkv')]));

        self::assertSame(['write Old > Café _ A Title (2002) {tvdb-1}', 'left'], $this->written);
    }

    /**
     * A media manager that takes a request and never finishes it holds the run for ten minutes, once.
     * The title fails, and each later title waits for a retry without being asked for.
     */
    public function testAMediaManagerThatNeverFinishesIsWaitedForOnce(): void
    {
        $this->titlePathResolver->method('getTitlePath')->willReturnCallback(static fn(string $path): string => dirname($path, 2));
        $this->servarrProcessor->expects(self::once())->method('renameTitleDirectory')->willReturn(Result::successWithObject(
            new MediaManagerFolderRename('New Folder', MediaManagerFolderRenameState::Requested, newTitlePath: '/media/Series/New Folder', itemId: 42),
        ));
        $this->servarrProcessor->expects(self::once())->method('awaitTitleFolderMove')->willReturn(Result::runtimeFailure('Main command 9 (MoveSeries) was still started after 600 seconds.'));
        $broadcaster = self::createStub(LibraryChangeBroadcaster::class);
        $broadcaster->method('mediaServerTakesChanges')->willReturn(true);
        $processor = $this->processor($broadcaster, true);
        $processor->beforeRun([]);
        $outcomes = [];
        foreach (['Show (2020)', 'Other (2021)', 'Third (2022)'] as $title) {
            $file = new TaskRunFile('/media/Series/' . $title . '/S01/e01.mkv');
            $batch = new BatchContext([$file]);
            $processor->processBatch($batch);
            $outcomes[] = $batch->getOutcome($file);
        }

        self::assertTrue($outcomes[0]?->isFailed());
        self::assertStringContainsString('was still started after 600 seconds', $outcomes[0]->report?->toLogLine() ?? '');
        foreach ([$outcomes[1], $outcomes[2]] as $outcome) {
            self::assertTrue($outcome?->isDeferred());
            self::assertStringContainsString('had not finished the rename of "Show (2020)"', $outcome->deferredReason);
        }
    }

    /** Sonarr puts the old path back after a move it could not make, so a folder still at its old path did not move. */
    public function testAFinishedMoveThatLeftTheFolderWhereItWasFails(): void
    {
        $root = \App\Core\Utils\PathNormalizer::normalize($this->createTemporaryDirectory('sync-title-stays'));
        mkdir($root . '/Show (2020)');
        $this->servarrProcessor->method('awaitTitleFolderMove')->willReturn(Result::success());
        $this->remoteRenameWait->method('untilSeen')->willReturn(false);
        $broadcaster = self::createStub(LibraryChangeBroadcaster::class);
        $broadcaster->method('mediaServerTakesChanges')->willReturn(true);

        $outcome = $this->requestedRename($broadcaster, true, $root . '/Show (2020)', $root . '/New Folder');

        self::assertTrue($outcome->isFailed());
        self::assertStringContainsString('the folder is still at its old path', $outcome->report?->toLogLine() ?? '');
    }

    /**
     * Keep Watch History saves the marks of each series whose folder gets a new name before the
     * first one is asked for, and writes the folder down once Sonarr took the request, so the task
     * that puts watch history back finds every file at its new path.
     */
    public function testKeepWatchHistorySavesFirstAndWritesDownTheFolderSonarrMoves(): void
    {
        [$root, $file] = $this->titleOnDisk();
        $this->keepWatchHistory($root, [$root . '/Show (2020)/S01/e01.mkv']);
        $this->remoteRenameWait->method('untilSeen')->willReturnCallback(static fn(string $old, string $new): bool => rename($old, $new));

        [$outcome, $task] = $this->keptRename($root, $file);

        self::assertTrue($outcome->changed);
        self::assertSame([[$root . '/Show (2020)']], $this->saved);
        $part = $this->ledger?->contents()->parts[0];
        self::assertNotNull($part);
        self::assertSame([$root . '/New Folder/S01/e01.mkv'], $part->expected());
        $task->afterRun();
        self::assertSame(1, $this->ledgersLeftFor($root, $root . '/New Folder'));
    }

    /** A folder Sonarr left where it was moved no file, so nothing is owed for it. */
    public function testAFolderSonarrLeftWhereItWasOwesNoWatchHistory(): void
    {
        [$root, $file] = $this->titleOnDisk();
        $this->keepWatchHistory($root, [$root . '/Show (2020)/S01/e01.mkv']);
        $this->remoteRenameWait->method('untilSeen')->willReturn(false);

        [$outcome, $task] = $this->keptRename($root, $file);

        self::assertTrue($outcome->isFailed());
        self::assertFalse($this->ledger?->contents()->owes());
        $task->afterRun();
        self::assertSame(0, $this->ledgersLeftFor($root, $root . '/Show (2020)'));
    }

    public function testKeepWatchHistoryIsOnUnlessThePersonTurnsItOff(): void
    {
        $definition = new TaskRegistry()->get(TaskKeys::of(SyncTitleFolderName::class));
        self::assertNotNull($definition);
        self::assertTrue($definition->getDefaultOptions()[SyncTitleFolderName::SAVE_WATCH_HISTORY] ?? null);
        self::assertSame('Keep Watch History', array_column($definition->getOptionsSchema(), 'label', 'key')[SyncTitleFolderName::SAVE_WATCH_HISTORY] ?? null);
    }

    /** @return array{string, TaskRunFile} A temporary library with the title folder Show (2020) and one file in it. */
    private function titleOnDisk(): array
    {
        $root = \App\Core\Utils\PathNormalizer::normalize($this->createTemporaryDirectory('sync-title-history'));
        mkdir($root . '/Show (2020)/S01', 0777, true);
        file_put_contents($root . '/Show (2020)/S01/e01.mkv', 'a');

        return [$root, new TaskRunFile($root . '/Show (2020)/S01/e01.mkv')];
    }

    /** @return array{\App\Tasks\Batch\Results\ProcessOutcome, SyncTitleFolderName} The title's outcome, and the task, whose run has not ended. */
    private function keptRename(string $root, TaskRunFile $file): array
    {
        $this->titlePathResolver->method('getTitlePath')->willReturn($root . '/Show (2020)');
        $this->servarrProcessor->method('renameTitleDirectory')->willReturn(Result::successWithObject(
            new MediaManagerFolderRename('New Folder', MediaManagerFolderRenameState::Requested, newTitlePath: $root . '/New Folder', itemId: 42),
        ));
        $task = $this->processor();
        $task->beforeRunOfTitles(ListedRunTitles::of([$file->getRealPath()], static fn(): string => $root . '/Show (2020)'));
        $batch = new BatchContext([$file]);
        $this->trackUnit($batch);
        $task->processBatch($batch);
        $outcome = $batch->getOutcome($file);
        self::assertNotNull($outcome);

        return [$outcome, $task];
    }

    /** A move that failed or is still running leaves the files anywhere, so no server is asked and the title fails with the reason. */
    public function testAnUnfinishedRenameTellsNobodyAndSaysWhy(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->method('mediaServerTakesChanges')->willReturn(true);
        $broadcaster->expects(self::never())->method('afterMediaManagerMovedFolder');
        $this->servarrProcessor->method('awaitTitleFolderMove')->willReturn(Result::commandFailure('Main command 9 (MoveSeries) ended as failed.'));

        $outcome = $this->requestedRename($broadcaster, true);

        self::assertTrue($outcome->isFailed());
        self::assertSame('Main command 9 (MoveSeries) ended as failed.', self::texts($this->unitReport)[0] ?? null);
    }

    /** Sonarr and Radarr finish a move they could not make and put the old path back, so the disk decides. */
    public function testAFinishedMoveThatMovedNothingTellsNobody(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->method('mediaServerTakesChanges')->willReturn(true);
        $broadcaster->expects(self::never())->method('afterMediaManagerMovedFolder');
        $this->servarrProcessor->method('awaitTitleFolderMove')->willReturn(Result::success());
        $this->remoteRenameWait->method('untilSeen')->willReturn(false);

        $outcome = $this->requestedRename($broadcaster, true);

        self::assertSame('The media servers were not asked to scan the new folder. The media manager finished, and the folder is not at its new path.', self::texts($this->unitReport)[0] ?? null);
    }

    /** The library follows the folder at once whether or not a media server is told, so the run waits for the move. */
    public function testTheLibraryFollowsARenameNoServerTakes(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->method('mediaServerTakesChanges')->willReturn(false);
        $broadcaster->expects(self::never())->method('afterMediaManagerMovedFolder');
        $this->servarrProcessor->expects(self::once())->method('awaitTitleFolderMove')->willReturn(Result::success());
        $this->remoteRenameWait->method('untilSeen')->willReturn(true);

        self::assertTrue($this->requestedRename($broadcaster, true)->changed);
        self::assertSame(['library Show (2020) > New Folder'], $this->asked);
    }

    /** Either spelling of a folder answers where letter case does not count, so only the new one is looked for. */
    public function testARenameOfLetterCaseAloneIsSeenAtItsNewName(): void
    {
        $root = \App\Core\Utils\PathNormalizer::normalize($this->createTemporaryDirectory('sync-title-case'));
        mkdir($root . '/Show (2020)');
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->method('mediaServerTakesChanges')->willReturn(true);
        $broadcaster->expects(self::once())->method('afterMediaManagerMovedFolder')->with($root . '/show (2020)', $root . '/Show (2020)');
        $this->servarrProcessor->method('awaitTitleFolderMove')->willReturn(Result::success());
        $this->remoteRenameWait->expects(self::never())->method('untilSeen');

        $outcome = $this->requestedRename($broadcaster, true, $root . '/show (2020)', $root . '/Show (2020)');

        self::assertSame([], self::texts($outcome->report));
    }

    /** The task's report for the title, which the title's row in the task monitor shows. */
    private ?FileReport $unitReport = null;

    /** Hands the batch a tracker of one unit holding its files, which keeps the task's report for it. */
    private function trackUnit(BatchContext $batch): void
    {
        $paths = array_map(static fn(TaskRunFile $file): string => $file->getRealPath(), $batch->getTaskRunFiles());
        $batch->setUnitTracker(new class (array_fill_keys($paths, 1), function (FileReport $report): void {
            $this->unitReport = $report;
        }) extends ReportUnitTracker {
            /** @param array<string, int> $unitOf */
            public function __construct(array $unitOf, private readonly \Closure $sink)
            {
                parent::__construct($unitOf, [1 => 'unit'], 0);
            }

            #[\Override]
            public function report(string $path, FileReport $report): void
            {
                ($this->sink)($report);
            }
        });
    }

    private function requestedRename(
        LibraryChangeBroadcaster $broadcaster,
        bool $ask,
        string $titlePath = '/media/Series/Show (2020)',
        string $newTitlePath = '/media/Series/New Folder',
    ): \App\Tasks\Batch\Results\ProcessOutcome {
        $this->titlePathResolver->method('getTitlePath')->willReturn($titlePath);
        $this->servarrProcessor->method('renameTitleDirectory')->willReturn(Result::successWithObject(
            new MediaManagerFolderRename('New Folder', MediaManagerFolderRenameState::Requested, newTitlePath: $newTitlePath, itemId: 42),
        ));
        $file = new TaskRunFile($titlePath . '/S01/e01.mkv');
        $batch = new BatchContext([$file]);
        $this->trackUnit($batch);
        $this->processor($broadcaster, $ask)->processBatch($batch);
        $outcome = $batch->getOutcome($file);
        self::assertNotNull($outcome);

        return $outcome;
    }

    /**
 * The mirror. And the half that protects the user. Without it, a task that had gone
 * back to passing a literal `true` would still pass.
 */
    public function testASuccessfulRenameNotifiesNobodyWhenTheRunDidNotAsk(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->method('mediaServerTakesChanges')->willReturn(true);
        $broadcaster->expects(self::never())->method('afterMediaManagerMovedFolder');
        $this->servarrProcessor->method('awaitTitleFolderMove')->willReturn(Result::success());
        $this->remoteRenameWait->method('untilSeen')->willReturn(true);

        self::assertTrue($this->requestedRename($broadcaster, false)->changed);
    }

    /** A rename the *arr refused changed nothing on disk, so there is nothing to announce. */
    public function testAFailedRenameBroadcastsNothing(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::never())->method('afterMediaManagerMovedFolder');

        $this->titlePathResolver->method('getTitlePath')->willReturn('/media/Series/Show (2020)');
        $this->servarrProcessor->method('renameTitleDirectory')->willReturn(Result::commandFailure('request refused /private/Show'));

        $this->processor($broadcaster, true)
            ->processBatch(new BatchContext([new TaskRunFile('/media/Series/Show (2020)/S01/e01.mkv')]));
    }


    /** @return iterable<string, array{string, string}> */
    public static function reportPaths(): iterable
    {
        yield 'no owner' => ['owner', 'No media manager owns this title'];
        yield 'outside title' => ['outside', 'The file is in no library, so it has no title folder'];
        yield 'already matches' => ['unchanged', 'The folder already matches Main'];
        yield 'already requested' => ['already requested', 'Main already uses the suggested title path'];
        yield 'asked to rename' => ['asked', 'Asked Main to rename the title folder to New Folder'];
        yield 'dry run' => ['dry', 'Would ask Main to rename the title folder'];
        yield 'request refused' => ['failed', 'The media manager did not rename the title folder'];
        yield 'unsupported kind' => ['kind', 'Main does not rename this kind of title'];
        yield 'a copy of a title held at another folder' => ['copy', 'Main holds this title at another folder'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reportPaths')]
    public function testEveryFileOfTheTitleSaysWhatHappened(string $path, string $summary): void
    {
        $first = new TaskRunFile('/media/Show/E01.mkv');
        $second = new TaskRunFile('/media/Show/E02.mkv');
        $this->titlePathResolver->method('getTitlePath')->willReturn($path === 'outside' ? '' : '/media/Show');
        $renamed = match ($path) {
            'failed' => Result::commandFailure('request refused /private/Show'),
            'copy' => Result::noOp('Sonarr holds series 5 at "/media/Other/Show", which is another folder than "/media/Show".'),
            default => Result::successWithObject(new MediaManagerFolderRename($path === 'kind' ? null : 'New Folder', match ($path) {
                'unchanged' => MediaManagerFolderRenameState::AlreadyMatches, 'kind' => MediaManagerFolderRenameState::Unsupported, 'already requested' => MediaManagerFolderRenameState::AlreadyRequested, default => MediaManagerFolderRenameState::Requested,
            })),
        };
        $this->servarrProcessor->expects(in_array($path, ['owner', 'outside'], true) ? self::never() : self::once())
            ->method('renameTitleDirectory')->willReturn($renamed);
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->method('mediaServerTakesChanges')->willReturn(true);
        $broadcaster->expects($path === 'asked' ? self::once() : self::never())->method('afterMediaManagerMovedFolder');
        $this->servarrProcessor->method('awaitTitleFolderMove')->willReturn(Result::success());
        $this->remoteRenameWait->method('untilSeen')->willReturn(true);
        $task = $this->processor($broadcaster, true, $path === 'dry', $path === 'owner' ? null : 'sonarr');
        $batch = new BatchContext([$first, $second]);
        $this->trackUnit($batch);
        $task->processBatch($batch);

        // The title's row carries the one request's report, named by the title folder.
        $unit = $this->unitReport;
        self::assertNotNull($unit);
        self::assertSame($summary, $unit->summary);
        self::assertSame($path === 'outside' ? '' : 'Show', $unit->subject, 'the row names the title folder');
        self::assertSame(in_array($path, ['asked', 'dry'], true) ? [RenameReport::NEW_NAME => 'New Folder'] : [], self::tags($unit));
        if ($path === 'failed') {
            self::assertSame($summary, \App\Tasks\Batch\Results\FileReport::failure(Result::commandFailure($summary)->withCause($renamed))->summary);
            self::assertSame("Main\nrequest refused /private/Show", self::texts($unit)[0]);
            self::assertStringNotContainsString('/private', $summary);
        }
        if ($path === 'copy') {
            self::assertSame('Sonarr holds series 5 at "/media/Other/Show", which is another folder than "/media/Show".', self::texts($unit)[0]);
        }

        // Each file carries the title's outcome, says what became of it, and keeps the request in
        // its history, which a changed file needs as its evidence.
        $fileSummary = match ($path) {
            'asked' => 'Moves with the title folder',
            'dry' => 'Would move with the title folder',
            default => $summary,
        };
        foreach ([$first, $second] as $file) {
            $outcome = $batch->getOutcome($file);
            self::assertNotNull($outcome);
            self::assertSame(in_array($path, ['asked', 'dry', 'unchanged', 'already requested'], true), $outcome->isEvaluated());
            self::assertSame($path === 'failed', $outcome->isFailed());
            self::assertSame(in_array($path, ['owner', 'outside', 'kind', 'copy'], true), $outcome->isSkipped());
            self::assertSame([$path === 'asked', $path === 'dry', false], [$outcome->changed, $outcome->wouldChange, $outcome->matched]);
            self::assertSame($fileSummary, $outcome->report?->summary);
            if ($path === 'asked') {
                self::assertSame(MetadataChangeKind::MediaManagerTitlePathUpdated, $outcome->metadataChanges[0]->kind);
                self::assertSame('New Folder', $outcome->metadataChanges[0]->detail);
            } else {
                self::assertSame([], $outcome->metadataChanges);
            }
        }
    }

    /**
     * Romance and Save Your Last Dance for Me as a real Sonarr 5 library held them on
     * 2026-11-13. Renaming would have named each folder after another show, so every file is
     * skipped. Romance's folder name is its id's title, so the folder is right and the fix is in
     * Sonarr. TheTVDB spells the other "Save the Last Dance For Me", so its folder name settles
     * nothing and the user is asked to check.
     *
     * @return iterable<string, array{string, string, string, string, string, string}>
     */
    public static function wrongTitlesHeld(): iterable
    {
        yield 'Romance, whose folder is right' => [
            'Romance (2002) {tvdb-475104}', '475104', 'Romance (2002)', '438923', 'The Romance (2021)',
            'The folder is right and Main holds the wrong series. In Main, remove the series without deleting its files, then add it again by searching tvdb:475104.',
        ];
        yield 'Save Your Last Dance for Me, whose name settles nothing' => [
            'Save Your Last Dance for Me (2004) {tvdb-475105}', '475105', 'Save the Last Dance For Me (2004)', '84821', 'Aim for the Ace! (2004)',
            'The folder name does not settle which series is right. Check whether it holds Save the Last Dance For Me (2004) or Aim for the Ace! (2004), then correct the series in Main or the ID in the folder name.',
        ];
    }

    /**
     * The media manager moves the whole folder, so a protected file in it that this batch never
     * held keeps the folder where it is, and so does a policy added since the run started.
     */
    public function testAFolderHoldingAProtectedFileIsNeverRenamed(): void
    {
        $this->titlePathResolver->method('getTitlePath')->willReturn('/media/Series/Show (2020)');
        $this->servarrProcessor->expects(self::never())->method('renameTitleDirectory');
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::never())->method('afterInPlaceChange');
        $fixture = new TitleTagPolicyFixture();
        $fixture->protect('/media/Series/Show (2020)/S01/e02.mkv');
        $file = new TaskRunFile('/media/Series/Show (2020)/S01/e01.mkv');
        $batch = new BatchContext([$file]);
        $batch->setTitleTagPolicies($fixture->service);

        $this->processor($broadcaster, true)->processBatch($batch);

        self::assertSame(['Keep it', 'Protected by the safety policy "Keep it"'], [$batch->getOutcome($file)?->protectedBy, $batch->getOutcome($file)?->report?->summary]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('wrongTitlesHeld')]
    public function testAFolderItsMediaManagerHoldsTheWrongTitleForIsRefused(string $folder, string $folderId, string $idTitle, string $managerId, string $heldTitle, string $fix): void
    {
        $suggestion = new MediaManagerFolderSuggestion($folder, null, true, 'tvdb', $managerId, heldTitle: $heldTitle, folderId: $folderId, folderIdTitle: $idTitle);
        $this->titlePathResolver->method('getTitlePath')->willReturn('/media/Series/' . $folder);
        $this->servarrProcessor->expects(self::once())->method('renameTitleDirectory')
            ->willReturn(Result::successWithObject(new MediaManagerFolderRename(null, MediaManagerFolderRenameState::HoldsAnotherTitle, $suggestion)));
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::never())->method('afterInPlaceChange');
        $first = new TaskRunFile('/media/Series/' . $folder . '/S01/E01.mkv');
        $second = new TaskRunFile('/media/Series/' . $folder . '/S01/E02.mkv');
        $batch = new BatchContext([$first, $second]);
        $this->trackUnit($batch);

        $this->processor($broadcaster, true)->processBatch($batch);

        $outcome = $batch->getOutcome($first);
        self::assertTrue($outcome?->isSkipped());
        self::assertSame('Main holds the wrong title for this folder', $outcome->report?->summary);
        self::assertSame([
            sprintf('Main holds %s, tvdb-%s, and the folder names %s, tvdb-%s', $heldTitle, $managerId, $idTitle, $folderId),
            $fix,
        ], self::texts($this->unitReport));
        self::assertSame([], $outcome->metadataChanges);
        self::assertSame('Main holds the wrong title for this folder', $batch->getOutcome($second)?->report?->summary);
    }

    /**
     * A folder name kept on purpose in Find Renamed Title Folders stays as it is, and the media
     * manager is not asked, while *Rename Kept Folder Names* is off.
     */
    /**
     * The media manager moves every file of the folder, so a file in use anywhere in it, though
     * the run did not pick it, defers every file of the title, names the file, and the media
     * manager is never asked. Once the file is free, a retry asks it.
     */
    public function testAFileInUseAnywhereInTheTitleDefersTheWholeTitleUntilItIsFree(): void
    {
        $title = str_replace('\\', '/', $this->createTemporaryDirectory('sync-title-in-use')) . '/Show (2020)';
        mkdir($title . '/Season 01', 0777, true);
        file_put_contents($title . '/Season 01/Show - S01E01.mkv', 'a');
        file_put_contents($title . '/Season 01/Show - S01E02.mkv', 'b');
        $held = true;
        $this->fileUseProbes = [new class ($held) implements FileUseProbe {
            public function __construct(private bool &$held) {}

            public function probe(string $path): FileUseVerdict
            {
                return $this->held && str_ends_with($path, 'S01E02.mkv')
                    ? FileUseVerdict::inUse('lsof', 'open for writing by another program')
                    : FileUseVerdict::free('lsof');
            }
        }];
        $this->titlePathResolver->method('getTitlePath')->willReturn($title);
        $this->servarrProcessor->expects(self::once())->method('renameTitleDirectory')
            ->willReturn(Result::successWithObject(new MediaManagerFolderRename('Show (2020) {tvdb-1}', MediaManagerFolderRenameState::Requested)));
        $file = new TaskRunFile($title . '/Season 01/Show - S01E01.mkv');
        $batch = new BatchContext([$file]);

        $this->processor()->processBatch($batch);

        $outcome = $batch->getOutcome($file);
        self::assertTrue($outcome?->isDeferred());
        self::assertStringContainsString('Show - S01E02.mkv is in use: open for writing by another program', $outcome->deferredReason);

        $held = false;
        $retry = new BatchContext([$file]);
        $this->processor()->processBatch($retry);
        self::assertFalse($retry->getOutcome($file)?->isDeferred());
    }

    /**
     * The run holds every file in the folder from before it asks until the media manager has moved
     * the folder, though it tells no media server, so no other run takes a file that is moving.
     */
    public function testTheRunHoldsEveryFileUntilTheMediaManagerHasMovedTheFolder(): void
    {
        $title = $this->titleOfTwoEpisodes();
        $all = [$title, $title . '/Season 01/Show - S01E01.mkv', $title . '/Season 01/Show - S01E02.mkv'];
        $held = [];
        $this->remoteRenameWait->method('untilSeen')->willReturn(true);
        $this->servarrProcessor->expects(self::once())->method('renameTitleDirectory')->willReturnCallback(function () use (&$held): Result {
            $held['asked'] = $this->claimed;

            return Result::successWithObject(new MediaManagerFolderRename('Show (2020) {tvdb-1}', MediaManagerFolderRenameState::Requested, newTitlePath: '/new', itemId: 42));
        });
        $this->servarrProcessor->expects(self::once())->method('awaitTitleFolderMove')->with('/new', 42)->willReturnCallback(function () use (&$held): Result {
            $held['moved'] = $this->claimed;

            return Result::success();
        });
        $file = new TaskRunFile($all[1]);
        $batch = $this->claimsFiles(new BatchContext([$file]));

        $this->processor()->processBatch($batch);

        self::assertTrue($batch->getOutcome($file)?->changed);
        self::assertEqualsCanonicalizing($all, $held['asked'] ?? []);
        self::assertEqualsCanonicalizing($all, $held['moved'] ?? []);
        self::assertSame([], $this->claimed, 'Nothing is held once the folder has moved.');
    }

    /** A file another run keeps in work leaves the title where it is, with the reason, and the media manager is never asked. */
    public function testAFileAnotherRunKeepsInWorkDefersTheTitle(): void
    {
        $title = $this->titleOfTwoEpisodes();
        $this->inWork = ['Show - S01E02.mkv'];
        $this->servarrProcessor->expects(self::never())->method('renameTitleDirectory');
        $this->servarrProcessor->method('suggestTitleDirectory')->willReturn(Result::successWithObject(new MediaManagerFolderSuggestion('Show (2020)', 'Show (2020) {tvdb-1}', true)));
        $file = new TaskRunFile($title . '/Season 01/Show - S01E01.mkv');
        $batch = $this->claimsFiles(new BatchContext([$file]));

        $this->processor()->processBatch($batch);

        $outcome = $batch->getOutcome($file);
        self::assertTrue($outcome?->isDeferred());
        self::assertStringContainsString('another task still worked on the file Show - S01E02.mkv', $outcome->deferredReason);
        self::assertSame([], $this->claimed);
    }

    /** A title whose folder already has its name waits for nobody. */
    public function testATitleWhoseFolderKeepsItsNameWaitsForNoOtherRun(): void
    {
        $title = $this->titleOfTwoEpisodes();
        $this->inWork = ['Show - S01E02.mkv'];
        $this->servarrProcessor->expects(self::never())->method('renameTitleDirectory');
        $this->servarrProcessor->expects(self::once())->method('suggestTitleDirectory')->willReturn(Result::successWithObject(new MediaManagerFolderSuggestion('Show (2020)', 'Show (2020)', true)));
        $file = new TaskRunFile($title . '/Season 01/Show - S01E01.mkv');
        $batch = $this->claimsFiles(new BatchContext([$file]));

        $this->processor()->processBatch($batch);

        $outcome = $batch->getOutcome($file);
        self::assertNotNull($outcome);
        self::assertFalse($outcome->isDeferred());
        self::assertFalse($outcome->changed);
    }

    private function titleOfTwoEpisodes(string $folder = 'Show (2020)'): string
    {
        $title = str_replace('\\', '/', $this->createTemporaryDirectory('sync-title-claim')) . '/' . $folder;
        mkdir($title . '/Season 01', 0777, true);
        file_put_contents($title . '/Season 01/Show - S01E01.mkv', 'a');
        file_put_contents($title . '/Season 01/Show - S01E02.mkv', 'b');
        $this->titlePathResolver->method('getTitlePath')->willReturn($title);

        return $title;
    }

    public function testAFolderNameKeptOnPurposeIsNotRenamed(): void
    {
        $this->titlePathResolver->method('getTitlePath')->willReturn('/media/Series/Show');
        $this->servarrProcessor->expects(self::never())->method('renameTitleDirectory');
        $file = new TaskRunFile('/media/Series/Show/S01/e01.mkv');
        $batch = new BatchContext([$file]);

        $this->processor(keep: 'Show')->processBatch($batch);

        $outcome = $batch->getOutcome($file);
        self::assertTrue($outcome?->isEvaluated());
        self::assertFalse($outcome->changed);
        self::assertSame('The folder name is kept on purpose', $outcome->report?->summary);
    }

    /**
     * A folder Shorten Long Paths for Windows shortened keeps its shorter name, and its skip says
     * that task shortened it, so the long name never comes back while *Rename Kept Folder Names* is off.
     */
    public function testAFolderShortenLongPathsForWindowsShortenedIsNotRenamedBack(): void
    {
        $this->titlePathResolver->method('getTitlePath')->willReturn('/media/Series/Show... (2024)');
        $this->servarrProcessor->expects(self::never())->method('renameTitleDirectory');
        $file = new TaskRunFile('/media/Series/Show... (2024)/S01/e01.mkv');
        $batch = new BatchContext([$file]);

        $this->processor(keep: 'Show... (2024)', reason: MediaTitleFolderChoice::REASON_SHORTENED)->processBatch($batch);

        $outcome = $batch->getOutcome($file);
        self::assertFalse($outcome?->changed);
        self::assertSame(NameMark::fromStars('*Shorten Long Paths for Windows* shortened the folder name, which is kept on purpose'), $outcome->report?->summary);
    }

    /** With *Rename Kept Folder Names* on, a kept name is renamed like any other. */
    public function testRenameKeptFolderNamesRenamesAKeptFolder(): void
    {
        $this->titlePathResolver->method('getTitlePath')->willReturn('/media/Series/Show');
        $this->servarrProcessor->expects(self::once())->method('renameTitleDirectory')
            ->willReturn(Result::successWithObject(new MediaManagerFolderRename('New Folder', MediaManagerFolderRenameState::Requested)));
        $file = new TaskRunFile('/media/Series/Show/S01/e01.mkv');
        $batch = new BatchContext([$file]);

        $this->processor(keep: 'Show', renameKept: true)->processBatch($batch);

        self::assertTrue($batch->getOutcome($file)?->changed);
    }

    /** A kept mark for a name the folder no longer has says nothing about the folder's name now. */
    public function testAKeptNameTheFolderNoLongerHasDoesNotHoldTheFolder(): void
    {
        $this->titlePathResolver->method('getTitlePath')->willReturn('/media/Series/Show');
        $this->servarrProcessor->expects(self::once())->method('renameTitleDirectory')
            ->willReturn(Result::successWithObject(new MediaManagerFolderRename('New Folder', MediaManagerFolderRenameState::Requested)));
        $batch = new BatchContext([new TaskRunFile('/media/Series/Show/S01/e01.mkv')]);

        $this->processor(keep: 'Old Show')->processBatch($batch);
    }

    /** The task's own option fills its Task Options tab, and it starts off, so a kept name stays kept. */
    public function testTheTaskOffersRenameKeptFolderNamesStartingOff(): void
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of(SyncTitleFolderName::class));
        self::assertNotNull($definition);
        self::assertContains('rename_kept', array_column($definition->getOptionsSchema(), 'key'));
        self::assertFalse($definition->getDefaultOptions()['rename_kept']);
    }

    /**
     * With an option on, the media manager moves the folder to the name the option makes of the one
     * it suggests, the name is kept on purpose before it is asked, with the ID once it answers, and
     * the stored paths follow the folder.
     */
    public function testAnOptionHasTheMediaManagerMoveTheFolderToItsNameAndKeepsIt(): void
    {
        $title = $this->suggestsFor('/media/Series/Old', 'Café ★ A Title (2002) {tvdb-1}');
        $this->servarrProcessor->expects(self::never())->method('renameTitleDirectory');
        $this->movesTo('Café _ A Title (2002) {tvdb-1}');
        $batch = new BatchContext([$file = new TaskRunFile($title . '/S01/e01.mkv')]);

        $this->processor(options: ['replace_special_characters' => true])->processBatch($batch);

        self::assertTrue($batch->getOutcome($file)?->changed);
        self::assertSame([
            'keep Café _ A Title (2002) {tvdb-1}  characters',
            'move Café _ A Title (2002) {tvdb-1}',
            'keep Café _ A Title (2002) {tvdb-1} tvdb-1 characters',
            'library Old > Café _ A Title (2002) {tvdb-1}',
        ], $this->asked);
    }

    /** A dry run shows the name each folder would get, and neither keeps a name nor moves a stored path. */
    public function testADryRunShowsTheNameTheOptionsGive(): void
    {
        $title = $this->suggestsFor('/media/Series/Old', 'Alpha Beta Gamma Delta (2002) {tvdb-1}');
        $this->movesTo('Alpha... (2002) {tvdb-1}');
        $file = new TaskRunFile($title . '/S01/e01.mkv');
        $batch = new BatchContext([$file]);
        $this->trackUnit($batch);

        $this->processor(dryRun: true, options: ['shorten_long_titles' => true, 'most_title_characters' => 12])->processBatch($batch);

        self::assertTrue($batch->getOutcome($file)?->wouldChange);
        self::assertSame(['move Alpha... (2002) {tvdb-1}'], $this->asked);
        self::assertNotNull($this->unitReport);
        self::assertSame([RenameReport::NEW_NAME => 'Alpha... (2002) {tvdb-1}'], self::tags($this->unitReport));
    }

    /** A person who turns Shorten Long Titles on gets the shorter name, also in a folder name with no ID. */
    public function testATitleIsCutInANameWithNoId(): void
    {
        $title = $this->suggestsFor('/media/Series/Old', 'Garden Stories from the Old Farm House (2019)');
        $this->movesTo('Garden... (2019)');
        $file = new TaskRunFile($title . '/S01/e01.mkv');
        $task = $this->processor(options: ['shorten_long_titles' => true, 'most_title_characters' => 12]);

        $task->beforeRun([$file->getRealPath()]);
        $task->processBatch($batch = new BatchContext([$file]));

        self::assertTrue($batch->getOutcome($file)?->changed);
        self::assertContains('move Garden... (2019)', $this->asked);
    }

    /** The media manager's own title says where a title that holds braces ends, so the title is cut and its tags stay. */
    public function testATitleWithBracesIsCutWhereTheMediaManagersTitleEnds(): void
    {
        $melloi = "Lord El-Melloi II's Case Files {Rail Zeppelin} Grace note";
        $title = $this->suggestsFor('/media/Series/Old', $melloi . ' (2019) {tvdb-1}', $melloi);
        $this->movesTo("Lord El-Melloi II's Case Files {Rail Zeppelin}... (2019) {tvdb-1}");
        $file = new TaskRunFile($title . '/S01/e01.mkv');
        $task = $this->processor(options: ['shorten_long_titles' => true]);

        $task->beforeRun([$file->getRealPath()]);
        $task->processBatch($batch = new BatchContext([$file]));

        self::assertTrue($batch->getOutcome($file)?->changed);
        self::assertContains("move Lord El-Melloi II's Case Files {Rail Zeppelin}... (2019) {tvdb-1}", $this->asked);
    }

    /** A name neither option changes goes to the media manager as it does without them, and nothing is kept. */
    public function testANameTheOptionsDoNotChangeIsRenamedAsWithoutThem(): void
    {
        $title = $this->suggestsFor('/media/Series/Old', 'Plain (2002) {tvdb-1}');
        $this->servarrProcessor->expects(self::once())->method('renameTitleDirectory')
            ->willReturn(Result::successWithObject(new MediaManagerFolderRename('Plain (2002) {tvdb-1}', MediaManagerFolderRenameState::Requested)));
        $batch = new BatchContext([new TaskRunFile($title . '/S01/e01.mkv')]);

        $this->processor(options: ['replace_special_characters' => true, 'shorten_long_titles' => true])->processBatch($batch);

        self::assertSame([], $this->asked);
    }

    /**
     * The library follows the folder at once whatever gave it its name, with no option on, with one
     * that changes the name, and with one that leaves this title's name as the media manager has it.
     *
     * @param array<string, mixed> $options
     */
    #[\PHPUnit\Framework\Attributes\TestWith([[], 'A ★ B (2002) {tvdb-1}', 'A ★ B (2002) {tvdb-1}'])]
    #[\PHPUnit\Framework\Attributes\TestWith([['replace_special_characters' => true], 'A ★ B (2002) {tvdb-1}', 'A _ B (2002) {tvdb-1}'])]
    #[\PHPUnit\Framework\Attributes\TestWith([['replace_special_characters' => true], 'Plain (2002) {tvdb-1}', 'Plain (2002) {tvdb-1}'])]
    public function testTheLibraryFollowsTheFolderWhateverGaveItsName(array $options, string $suggested, string $name): void
    {
        $title = $this->suggestsFor('/media/Series/Old', $suggested);
        $this->servarrProcessor->method('renameTitleDirectory')
            ->willReturn(Result::successWithObject(new MediaManagerFolderRename($suggested, MediaManagerFolderRenameState::Requested, newTitlePath: '/media/Series/' . $suggested, itemId: 5)));
        $this->movesTo($name);
        $batch = new BatchContext([$file = new TaskRunFile($title . '/S01/e01.mkv')]);

        $this->processor(options: $options)->processBatch($batch);

        self::assertTrue($batch->getOutcome($file)?->changed);
        self::assertSame('library Old > ' . $name, $this->asked[count($this->asked) - 1] ?? null);
    }

    /**
     * A folder that has the name the media manager suggests can still get another from an option, so
     * such a title waits for the file in work like any other that is renamed.
     */
    public function testATitleAnOptionRenamesIsNotTakenForOneThatMatches(): void
    {
        $title = $this->titleOfTwoEpisodes('A ★ B (2002) {tvdb-1}');
        $this->servarrProcessor->method('suggestTitleDirectory')->willReturn(Result::successWithObject(new MediaManagerFolderSuggestion(basename($title), basename($title), true, 'tvdb', '1')));
        $this->movesTo('A _ B (2002) {tvdb-1}');
        $file = new TaskRunFile($title . '/Season 01/Show - S01E01.mkv');
        $this->inWork = ['Show - S01E02.mkv'];
        $waiting = $this->claimsFiles(new BatchContext([$file]));

        $this->processor(options: ['replace_special_characters' => true])->processBatch($waiting);
        self::assertTrue($waiting->getOutcome($file)?->isDeferred());

        $this->inWork = [];
        $free = $this->claimsFiles(new BatchContext([$file]));
        $this->processor(options: ['replace_special_characters' => true])->processBatch($free);
        self::assertTrue($free->getOutcome($file)?->changed);
        self::assertContains('move A _ B (2002) {tvdb-1}', $this->asked);
        self::assertSame([], $this->claimed);
    }

    /** A folder that has the option's name already is left, and its name is kept, so a run without the option does not rename it. */
    public function testAFolderThatHasTheOptionsNameIsKeptWithoutARequest(): void
    {
        $title = $this->suggestsFor('/media/Series/A _ B (2002)', 'A ★ B (2002)');
        $this->servarrProcessor->expects(self::never())->method('moveTitleDirectory');
        $batch = new BatchContext([$file = new TaskRunFile($title . '/S01/e01.mkv')]);

        $this->processor(options: ['replace_special_characters' => true])->processBatch($batch);

        self::assertSame('The folder already has the name the options give it', $batch->getOutcome($file)?->report?->summary);
        self::assertSame(['keep A _ B (2002) tvdb-1 characters'], $this->asked);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function optionMarks(): iterable
    {
        yield 'both off' => [MediaTitleFolderChoice::REASON_CHARACTERS_AND_LENGTH, [], 'Replace Special Characters and Shorten Long Titles'];
        yield 'the characters off' => [MediaTitleFolderChoice::REASON_CHARACTERS, ['shorten_long_titles' => true], 'Replace Special Characters'];
        yield 'one of two off' => [MediaTitleFolderChoice::REASON_CHARACTERS_AND_LENGTH, ['replace_special_characters' => true], 'Replace Special Characters and Shorten Long Titles'];
        yield 'the length off' => [MediaTitleFolderChoice::REASON_TITLE_LENGTH, [], 'Shorten Long Titles'];
    }

    /**
     * A later run with the option off, as a schedule has it, leaves the folder its name and says
     * which option gave it, without a request.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('optionMarks')]
    public function testALaterRunWithTheOptionOffKeepsItsName(string $reason, array $options, string $named): void
    {
        $this->titlePathResolver->method('getTitlePath')->willReturn('/media/Series/Show');
        $this->servarrProcessor->expects(self::never())->method('renameTitleDirectory');
        $this->servarrProcessor->expects(self::never())->method('suggestTitleDirectory');
        $batch = new BatchContext([$file = new TaskRunFile('/media/Series/Show/S01/e01.mkv')]);

        $task = $this->processor(keep: 'Show', reason: $reason, options: $options);
        $task->beforeRun([$file->getRealPath()]);
        $task->processBatch($batch);

        self::assertFalse($batch->getOutcome($file)?->changed);
        self::assertSame($named . ' gave the folder name, which is kept on purpose', $batch->getOutcome($file)->report?->summary);
    }

    /** With the option on, a title renamed at its provider gets its new name, though the option's old name is kept. */
    public function testARunWithTheOptionOnWorksOutTheNameAgain(): void
    {
        $title = $this->suggestsFor('/media/Series/Old _ Name (2002)', 'New ★ Name (2002)');
        $this->movesTo('New _ Name (2002)');
        $batch = new BatchContext([$file = new TaskRunFile($title . '/S01/e01.mkv')]);

        $this->processor(keep: 'Old _ Name (2002)', reason: MediaTitleFolderChoice::REASON_CHARACTERS, options: ['replace_special_characters' => true])->processBatch($batch);

        self::assertTrue($batch->getOutcome($file)?->changed);
        self::assertContains('move New _ Name (2002)', $this->asked);
    }

    /** A name a person kept stays with the options on, because Rename Kept Folder Names is off. */
    public function testAPersonsKeptNameStaysWithTheOptionsOn(): void
    {
        $this->titlePathResolver->method('getTitlePath')->willReturn('/media/Series/Mine');
        $this->servarrProcessor->expects(self::never())->method('suggestTitleDirectory');
        $batch = new BatchContext([$file = new TaskRunFile('/media/Series/Mine/S01/e01.mkv')]);

        $this->processor(keep: 'Mine', options: ['replace_special_characters' => true, 'shorten_long_titles' => true])->processBatch($batch);

        self::assertSame('The folder name is kept on purpose', $batch->getOutcome($file)?->report?->summary);
    }

    /** Two titles of one run that the cut would give one name both keep their own, and each names the other. */
    /** A run started with its title folders, as a run by pages starts it, reads the same names as the whole list. */
    public function testARunStartedWithItsTitleFoldersReadsTheSameNames(): void
    {
        $this->byTitles = true;
        $this->testTwoTitlesThatWouldGetOneNameAreBothLeft();
    }

    public function testTwoTitlesThatWouldGetOneNameAreBothLeft(): void
    {
        $this->titlePathResolver->method('getTitlePath')->willReturnCallback(static fn(string $path): string => dirname($path));
        $this->servarrProcessor->method('suggestTitleDirectory')->willReturnCallback(static fn(string $path): Result => Result::successWithObject(new MediaManagerFolderSuggestion(
            basename($path),
            ['one' => 'Alpha Beta Gamma First (2002) {tvdb-1}', 'two' => 'Alpha Beta Gamma Second (2002) {tvdb-1}', 'three' => 'Other Title of Its Own (2002) {tvdb-3}'][basename($path)],
            true,
        )));
        $this->movesTo('Other Title of... (2002) {tvdb-3}');
        $files = array_map(static fn(string $name): TaskRunFile => new TaskRunFile('/media/Series/' . $name . '/e01.mkv'), ['one', 'two', 'three']);
        $task = $this->processor(options: ['shorten_long_titles' => true, 'most_title_characters' => 19]);

        $lines = [];
        $paths = array_map(static fn(TaskRunFile $file): string => $file->getRealPath(), $files);
        $report = static function (string $line) use (&$lines): void {
            $lines[] = $line;
        };
        if ($this->byTitles) {
            $task->beforeRunOfTitles(ListedRunTitles::of($paths, static fn(string $path): string => dirname($path)), $report);
        } else {
            $task->beforeRun($paths, $report);
        }
        self::assertSame('Reading the suggested folder name of title 1 of 3…', $lines[0] ?? null);
        self::assertCount(3, $lines, 'a person sees the run move while Sonarr and Radarr are asked');
        $reports = [];
        foreach ($files as $file) {
            $task->processBatch($batch = new BatchContext([$file]));
            $reports[] = $batch->getOutcome($file);
        }

        self::assertSame('Another title of this run would get the same folder name', $reports[0]?->report?->summary);
        self::assertSame(['This folder and the folder two would both be named Alpha Beta Gamma... (2002) {tvdb-1}.'], self::texts($reports[0]->report));
        self::assertSame(['This folder and the folder one would both be named Alpha Beta Gamma... (2002) {tvdb-1}.'], self::texts($reports[1]?->report));
        self::assertTrue($reports[2]?->changed);
        self::assertNotContains('move Alpha Beta Gamma... (2002) {tvdb-1}', $this->asked);
    }

    /** A new name the media manager refuses, as one another folder has, fails the title and gives back the mark it had. */
    public function testARefusedNameFailsTheTitleAndKeepsNoMark(): void
    {
        $title = $this->suggestsFor('/media/Series/Old', 'A ★ B (2002)');
        $this->servarrProcessor->method('moveTitleDirectory')->willReturn(Result::fileSystemFailure('A folder or file named "A _ B (2002)" is already there.'));
        $batch = new BatchContext([$file = new TaskRunFile($title . '/S01/e01.mkv')]);

        $this->processor(options: ['replace_special_characters' => true])->processBatch($batch);

        self::assertTrue($batch->getOutcome($file)?->isFailed());
        self::assertSame(['The title folder keeps its name, because Main did not move it: A folder or file named "A _ B (2002)" is already there.'], self::texts($batch->getOutcome($file)->report));
        self::assertSame(['keep A _ B (2002)  characters', 'forget A _ B (2002) characters'], $this->asked);
    }

    /** The media manager suggests `$suggested` for the title folder `$titlePath`, whose path this answers. */
    private function suggestsFor(string $titlePath, string $suggested, string $managerTitle = ''): string
    {
        $this->titlePathResolver->method('getTitlePath')->willReturn($titlePath);
        $this->servarrProcessor->method('suggestTitleDirectory')->willReturn(Result::successWithObject(new MediaManagerFolderSuggestion(basename($titlePath), $suggested, true, 'tvdb', '1', managerTitle: $managerTitle)));

        return $titlePath;
    }

    /** The media manager moves a folder to `$name`, which is the only name it may be asked for, and this host then sees it there. */
    private function movesTo(string $name): void
    {
        $this->servarrProcessor->method('moveTitleDirectory')->willReturnCallback(function (string $titlePath, string $asked) use ($name): Result {
            self::assertSame($name, $asked);
            $this->asked[] = 'move ' . $asked;

            return Result::successWithObject(new MediaManagerFolderRename($asked, MediaManagerFolderRenameState::Requested, newTitlePath: dirname($titlePath) . '/' . $asked, itemId: 5, managerId: 'tvdb-1'));
        });
        $this->servarrProcessor->method('awaitTitleFolderMove')->willReturn(Result::success());
        $this->remoteRenameWait->method('untilSeen')->willReturn(true);
    }

    /** @return array<string, string> Each tag detail's label and first item. */
    private static function tags(FileReport $report): array
    {
        $tags = [];
        foreach ($report->details as $detail) {
            if ($detail->kind === FileReportDetail::TAGS) {
                $tags[$detail->label] = $detail->items[0]['text'] ?? '';
            }
        }

        return $tags;
    }

    /** @return list<string> The text details of the report, without its tags. */
    private static function texts(?FileReport $report): array
    {
        $texts = [];
        foreach ($report->details ?? [] as $detail) {
            if ($detail->kind !== FileReportDetail::TAGS) {
                $texts[] = $detail->text;
            }
        }

        return $texts;
    }

    // helpers

    /** @param array<string, mixed> $options The options of the run that change a folder name. */
    private function processor(
        ?LibraryChangeBroadcaster $broadcaster = null,
        bool                      $notifyMediaServers = false,
        bool $dryRun = false,
        ?string $type = 'sonarr',
        ?string $keep = null,
        bool $renameKept = false,
        string $reason = '',
        array $options = [],
    ): SyncTitleFolderName {
        // A real RunOptions rather than a mock: the task reads the flag through the same
        // setScriptDefaults() path a live run uses, so an override key this codebase does
        // not know would fail here instead of being cheerfully answered by a stub.
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(
            RunOptionsFactory::with(['ask_connections_to_rescan' => $notifyMediaServers, 'dry_run' => $dryRun, 'check_file_use' => true]),
        );
        $keeps = self::createStub(MediaTitleFolderChoiceRepository::class);
        $keeps->method('findForTitlePath')->willReturn(Result::successWithNullableObject(
            $keep === null ? null : new MediaTitleFolderChoice(7, $keep, 'tvdb-1', '2026-11-30 00:00:00', $reason),
            MediaTitleFolderChoice::class,
        ));
        $keeps->method('keepGivenName')->willReturnCallback(function (string $titlePath, string $name, string $managerId, string $reason): Result {
            $this->asked[] = 'keep ' . $name . ' ' . $managerId . ' ' . $reason;

            return Result::successWithInt(1);
        });
        $keeps->method('forgetGivenName')->willReturnCallback(function (string $titlePath, string $name, string $reason): Result {
            $this->asked[] = 'forget ' . $name . ' ' . $reason;

            return Result::successWithInt(1);
        });
        $keeps->method('keep')->willReturn(Result::successWithInt(1));
        $runOptions = new TaskRunOptions();
        $runOptions->initialize([...TitleFolderNameOptions::DEFAULTS, 'rename_kept' => $renameKept, SyncTitleFolderName::SAVE_WATCH_HISTORY => $this->runs !== null, ...$options]);
        $logger = self::createStub(LoggerInterface::class);
        $router = MediaManagerPorts::router($logger, $type);
        $renamers = new MediaManagerFolderRenamers(MediaManagerPorts::keyed(new ServarrTitleRecords($this->servarrProcessor, new ServarrLanguageMapper(new LanguageUtils()))));
        $broadcaster ??= self::createStub(LibraryChangeBroadcaster::class);
        $locations = self::createStub(MediaLocationMoveRepository::class);
        $locations->method('conflictsUnder')->willReturn(Result::successWithArray(['live_files' => 0, 'titles' => 0, 'library_paths' => 0]));
        $locations->method('rewrite')->willReturnCallback(function (MediaLocationMove $move): Result {
            $this->asked[] = 'library ' . basename($move->oldPrefix) . ' > ' . basename($move->newPrefix);

            return Result::successWithArray([]);
        });
        $writes = self::createStub(MediaWriteTransaction::class);
        $writes->method('run')->willReturnCallback(fn(callable $operation): mixed => $this->libraryIsWritten ? $operation() : null);

        // What a test says itself comes first, so these answer only where it says nothing.
        $this->servarrProcessor->method('awaitTitleFolderMove')->willReturn(Result::success());
        $this->servarrProcessor->method('suggestTitleDirectory')->willReturn(Result::successWithObject(new MediaManagerFolderSuggestion('Show', 'New Folder', true)));
        $moved = new MovedTitleFolder($locations, $writes, $this->remoteRenameWait, $broadcaster, self::createStub(ResultHandler::class), $logger);

        $written = self::createStub(StoppedTitleFolderMoves::class);
        $written->method('begin')->willReturnCallback(function (string $oldPath, string $newPath): int {
            $this->written[] = 'write ' . basename($oldPath) . ' > ' . basename($newPath);

            return 9;
        });
        $written->method('end')->willReturnCallback(function (int $id, bool $isFollowed): void {
            if ($id > 0) {
                $this->written[] = $isFollowed ? 'done' : 'left';
            }
        });

        return new SyncTitleFolderName(
            $config,
            $logger,
            self::createStub(ResultHandler::class),
            $this->titlePathResolver,
            $router,
            $renamers,
            $this->presenter(),
            MediaManagerPorts::pathContexts($type),
            $keeps,
            $runOptions,
            new TitleFolderFileUse(new FileUseInspector($this->fileUseProbes)),
            new TitleFolderNameOptions($runOptions, new SpecialCharacterOptions($runOptions, new StringUtils($logger), $logger)),
            new KeptTitleFolderMove($router, $renamers, $keeps, $moved, self::createStub(ResultHandler::class)),
            $moved,
            new TaskDeadline(new SettableMonotonicClock()),
            $this->runs ?? self::createStub(EpisodeRenameRunFactory::class),
            $written,
        );
    }

    /** A real BatchLogPresenter (it is final): the task only calls setShowItemPath() on it. */
    private function presenter(): BatchLogPresenter
    {
        $config = self::createStub(Config::class);
        $config->method('getStringSetting')->willReturnArgument(1);

        $logger = new Logger(
            LogThreshold::Silent,
            LogThreshold::Silent,
            new LogClock($config),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [],
            new TaskLogCapture(),
        );

        return new BatchLogPresenter($logger, self::createStub(ProcessState::class));
    }
}
