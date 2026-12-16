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
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\FileUseInspector;
use App\Library\FileUse\FileUseProbe;
use App\Library\FileUse\FileUseVerdict;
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
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Processors\ReportUnitTracker;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\MetadataChangeKind;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Logging\BatchLogPresenter;
use App\Tasks\User\Rename\RenameReport;
use App\Tasks\User\Rename\MovedTitleFolder;
use App\Tasks\User\Rename\SyncTitleFolderName;
use App\Tasks\User\Rename\TitleFolderFileUse;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaManager\MediaManagerPorts;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\HoldsFolderClaims;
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

    /** @var TitlePathResolver&MockObject */
    private TitlePathResolver $titlePathResolver;

    /** @var ServarrProcessor&MockObject */
    private ServarrProcessor $servarrProcessor;

    /** @var RemoteRenameWait&MockObject */
    private RemoteRenameWait $remoteRenameWait;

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
        $order = [];
        $this->movedTitleFolder = $this->createMock(MovedTitleFolder::class);
        $this->movedTitleFolder->expects(self::once())->method('follow')->with('/media/Series/Show (2020)', '/media/Series/New Folder')->willReturnCallback(static function () use (&$order): void {
            $order[] = 'library';
        });
        $broadcaster = self::createStub(LibraryChangeBroadcaster::class);
        $broadcaster->method('mediaServerTakesChanges')->willReturn(true);
        $broadcaster->method('afterMediaManagerMovedFolder')->willReturnCallback(static function () use (&$order): void {
            $order[] = 'server';
        });
        $this->servarrProcessor->method('awaitTitleFolderMove')->willReturn(Result::success());
        $this->remoteRenameWait->method('untilSeen')->willReturn(true);

        self::assertTrue($this->requestedRename($broadcaster, true)->changed);
        self::assertSame(['library', 'server'], $order);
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
        self::assertTrue($processor->prepareDiscovery()->isSuccess());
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

    /** A wait costs the run time, so it is spent only on a server that takes this app's changes. */
    public function testARenameNoServerTakesIsNotWaitedFor(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->method('mediaServerTakesChanges')->willReturn(false);
        $broadcaster->expects(self::never())->method('afterMediaManagerMovedFolder');
        $this->servarrProcessor->expects(self::never())->method('awaitTitleFolderMove');

        self::assertTrue($this->requestedRename($broadcaster, true)->changed);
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

    /** The library's side of a folder that moved, or null for one that records nothing. */
    private ?MovedTitleFolder $movedTitleFolder = null;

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
        $this->servarrProcessor->expects(self::never())->method('awaitTitleFolderMove');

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
        yield 'outside title' => ['outside', 'The file is not inside a title folder'];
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

    private function titleOfTwoEpisodes(): string
    {
        $title = str_replace('\\', '/', $this->createTemporaryDirectory('sync-title-claim')) . '/Show (2020)';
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
        self::assertSame('Shorten Long Paths for Windows shortened the folder name, which is kept on purpose', $outcome->report?->summary);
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
        self::assertSame(['rename_kept'], array_column($definition->getOptionsSchema(), 'key'));
        self::assertFalse($definition->getDefaultOptions()['rename_kept']);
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

    private function processor(
        ?LibraryChangeBroadcaster $broadcaster = null,
        bool                      $notifyMediaServers = false,
        bool $dryRun = false,
        ?string $type = 'sonarr',
        ?string $keep = null,
        bool $renameKept = false,
        string $reason = '',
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
        $options = new TaskRunOptions();
        $options->initialize(['rename_kept' => $renameKept]);

        return new SyncTitleFolderName(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->titlePathResolver,
            MediaManagerPorts::router(self::createStub(LoggerInterface::class), $type),
            new MediaManagerFolderRenamers(MediaManagerPorts::keyed(new ServarrTitleRecords($this->servarrProcessor, new ServarrLanguageMapper(new LanguageUtils())))),
            $this->presenter(),
            $broadcaster ?? self::createStub(LibraryChangeBroadcaster::class),
            MediaManagerPorts::pathContexts($type),
            $this->remoteRenameWait,
            $keeps,
            $options,
            new TitleFolderFileUse(new FileUseInspector($this->fileUseProbes)),
            $this->movedTitleFolder ?? self::createStub(MovedTitleFolder::class),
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
