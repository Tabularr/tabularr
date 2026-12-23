<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Files\UploadStaging;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Cleanup\TrashFileMover;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Paths\TitlePathResolver;
use App\Library\Services\LiveFileRegistrar;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Plans\UploadConflictPolicy;
use App\Tasks\Plans\UploadPlan;
use App\Tasks\User\Manage\UploadFiles;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileRowLookup;
use Tests\Support\FileTransferFactory;
use Tests\Support\MediaInfo\RecordingMediaInfoHistory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TitleTagPolicyFixture;

final class UploadFilesTest extends TestCase
{
    use \Tests\Support\Logging\AssertsNormalLogs;

    use CreatesTemporaryDirectories;
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    /** The safety policies of a test that has one, set before the subject is built. */
    private ?\App\Library\TitleTags\TitleTagPolicyService $titleTagPolicies = null;

    private const string STAGING_ID = '0123456789abcdef';

    private string $libRoot;
    private string $folder;
    private TaskPlanRegistry $registry;
    private UploadStaging $staging;
    private ProcessState $processState;
    private UploadClock $clock;
    private UploadListener $listener;
    private LiveFileRegistrar $registrar;
    private MediaFileRepository $mediaFiles;
    private MediaFileLifecycleRepository $mediaFileLifecycle;
    private TrashFileMover $trash;
    private TaskQueueRepository $queue;
    private RecordingMediaInfoHistory $history;
    private int $claimTimeout = 5;

    protected function setUp(): void
    {
        $this->libRoot = PathNormalizer::normalize($this->createTemporaryDirectory('uploadfiles'));
        $this->folder = $this->libRoot . '/Show/Season 01';
        mkdir($this->folder, 0777, true);
        $this->registry = new TaskPlanRegistry();
        $this->staging = new UploadStaging(self::createStub(LoggerInterface::class), \Tests\Support\FileTransferFactory::sameDevice());
        $this->processState = new ProcessState();
        $this->clock = new UploadClock();
        $this->history = new RecordingMediaInfoHistory();
        $this->listener = new UploadListener();
        $this->registrar = self::createStub(LiveFileRegistrar::class);
        $this->mediaFiles = self::createStub(MediaFileRepository::class);
        $this->mediaFiles->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileLifecycle = self::createStub(MediaFileLifecycleRepository::class);
        $this->trash = self::createStub(TrashFileMover::class);
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(true));
        $queue->method('releaseFileClaim')->willReturn(Result::successWithInt(1));
        $this->queue = $queue;
    }

    /** Upload installation delegates device and write checks to FileTransfer. */
    #[\PHPUnit\Framework\Attributes\DataProvider('uploadTransferRefusals')]
    public function testARefusedUploadTransferDiscardsItsStaging(string $mode): void
    {
        $plan = $this->seed(['a.srt' => 'subtitle']);
        $this->arrive($plan, 0, 'subtitle');
        $transfer = $mode === 'read-only' ? FileTransferFactory::readOnlyUnder($this->folder) : FileTransferFactory::crossDevice();
        $files = $this->task(transfer: $transfer)->provideFiles($this->listener, $this->claim());

        self::assertSame([[], 1, false, false], [$files, $this->processState->getTotalFailed(), file_exists($this->folder . '/a.srt'), file_exists($this->stagingPath($plan, 0))]);
    }

    /** @return array<string, array{string}> */
    public static function uploadTransferRefusals(): array
    {
        return ['destination refuses writes' => ['read-only'], 'rename refuses another device' => ['cross-device']];
    }

    /** Replacing without trash uses the verified move ladder, including its cross-device failure. */
    #[\PHPUnit\Framework\Attributes\DataProvider('uploadReplacementTransfers')]
    public function testReplacementUsesTheTransferLadder(bool $fail): void
    {
        file_put_contents($this->folder . '/a.srt', 'old');
        $plan = $this->seed(['a.srt' => 'uploaded'], onConflict: UploadConflictPolicy::Replace);
        $this->arrive($plan, 0, 'uploaded');
        $files = $this->task(transfer: FileTransferFactory::crossDevice($fail))->provideFiles($this->listener, $this->claim());

        self::assertSame([$fail ? [] : [$this->folder . '/a.srt'], $fail ? 1 : 0, $fail ? 'old' : 'uploaded', false], [
            $files, $this->processState->getTotalFailed(), file_get_contents($this->folder . '/a.srt'), file_exists($this->stagingPath($plan, 0)),
        ]);
    }

    /** @return array<string, array{bool}> */
    public static function uploadReplacementTransfers(): array
    {
        return ['verified replacement' => [false], 'failed copy preserves old bytes' => [true]];
    }

    public function testACompleteUploadIsRenamedOntoItsRealName(): void
    {
        $plan = $this->seed(['a.srt' => 'subtitle']);
        $this->arrive($plan, 0, 'subtitle');

        $files = $this->task()->provideFiles($this->listener, $this->claim());

        self::assertCount(1, $files);
        self::assertSame('subtitle', file_get_contents($this->folder . '/a.srt'));
        self::assertFileDoesNotExist($this->stagingPath($plan, 0));
        self::assertFileDoesNotExist(UploadStaging::markerPathFor($this->stagingPath($plan, 0)));
        self::assertDirectoryDoesNotExist($this->folder . '/.tmp');
        self::assertSame(0, $this->processState->getTotalFailed());
    }

    /** The switch can go off between the launch and the run, so the run asks it again. */
    public function testAPlanNamingAProgramInstallsNothingWhileScriptTasksAreOff(): void
    {
        $plan = $this->seed(['a.srt' => 'subtitle', 'run.cmd' => 'echo']);
        $this->arrive($plan, 0, 'subtitle');
        $this->arrive($plan, 1, 'echo');

        $files = $this->task()->provideFiles($this->listener, $this->claim());

        self::assertSame([], $files);
        self::assertFileDoesNotExist($this->folder . '/a.srt');
        self::assertFileDoesNotExist($this->folder . '/run.cmd');
        self::assertFileDoesNotExist($this->stagingPath($plan, 1));
        self::assertSame(2, $this->processState->getTotalFailed());
    }

    public function testAPlanNamingAProgramInstallsWhileScriptTasksAreOn(): void
    {
        $plan = $this->seed(['run.cmd' => 'echo']);
        $this->arrive($plan, 0, 'echo');

        $files = $this->task(scriptTasksOn: true)->provideFiles($this->listener, $this->claim());

        self::assertCount(1, $files);
        self::assertSame('echo', file_get_contents($this->folder . '/run.cmd'));
    }

    public function testTheSendersModificationTimeIsKept(): void
    {
        $plan = $this->seed(['a.srt' => 'subtitle'], 1700000000);
        $this->arrive($plan, 0, 'subtitle');

        $this->task()->provideFiles($this->listener, $this->claim());

        clearstatcache();
        self::assertSame(1700000000, filemtime($this->folder . '/a.srt'));
    }

    /** The task reports the bytes that have arrived while it waits for the rest. */
    public function testTheWaitReportsTheBytesThatHaveArrived(): void
    {
        $plan = $this->seed(['a.srt' => 'subtitle']);
        $this->part($plan, 0, 8, 0, 'sub');
        $this->clock->onSleep = function () use ($plan): void {
            $this->part($plan, 0, 8, 3, 'title');
        };

        $files = $this->task()->provideFiles($this->listener, $this->claim());

        self::assertCount(1, $files);
        self::assertContains([$this->folder . '/a.srt', 3, 8, 3, 8], $this->listener->received);
    }

    /** The run's share counts every file ahead of the one arriving, so one bar covers the upload. */
    public function testTheRunsShareCountsTheFilesAheadOfTheOneArriving(): void
    {
        $plan = $this->seed(['a.srt' => 'first', 'b.srt' => 'second']);
        $this->arrive($plan, 0, 'first');
        $this->part($plan, 1, 6, 0, 'sec');
        $this->clock->onSleep = function () use ($plan): void {
            $this->part($plan, 1, 6, 3, 'ond');
        };

        $this->task()->provideFiles($this->listener, $this->claim());

        self::assertContains([$this->folder . '/b.srt', 3, 6, 8, 11], $this->listener->received);
    }

    public function testAFileWhoseStagingWasDeletedIsCountedFailedAndTheRestStillArrive(): void
    {
        $plan = $this->seed(['a.srt' => 'first', 'b.srt' => 'second']);
        $this->staging->discard($this->stagingPath($plan, 0));
        $this->arrive($plan, 1, 'second');

        $registrar = self::createStub(LiveFileRegistrar::class);
        $registrar->method('register')->willReturn(['media_file_id' => 12]);
        $this->registrar = $registrar;
        $logger = new \Tests\Support\Logging\SpyLogger();
        $files = $this->task(logger: $logger)->provideFiles($this->listener, $this->claim());
        $this->assertNormalLog($logger, 'The upload was canceled.');
        self::assertContains('Canceled upload: a.srt', $logger->messagesAt(\App\Core\Models\LogLevel::Debug));

        self::assertCount(1, $files);
        self::assertFileDoesNotExist($this->folder . '/a.srt');
        self::assertFileExists($this->folder . '/b.srt');
        self::assertSame(1, $this->processState->getTotalFailed());
    }

    /** A closed tab looks like silence. The task gives up and deletes what it was waiting for. */
    public function testSilenceForTheIdleTimeoutDiscardsEveryFileThatHadNotArrived(): void
    {
        $plan = $this->seed(['a.srt' => 'first', 'b.srt' => 'second', 'c.srt' => 'third']);
        $this->arrive($plan, 0, 'first');
        $this->part($plan, 1, 6, 0, 'sec');
        $this->clock->step = SettingsRegistry::UPLOAD_IDLE_TIMEOUT_SECONDS / 4;

        $files = $this->task()->provideFiles($this->listener, $this->claim());

        self::assertCount(1, $files);
        self::assertFileExists($this->folder . '/a.srt');
        self::assertFileDoesNotExist($this->folder . '/b.srt');
        self::assertFileDoesNotExist($this->stagingPath($plan, 1));
        self::assertFileDoesNotExist($this->stagingPath($plan, 2));
        self::assertSame(2, $this->processState->getTotalFailed());
    }

    /** Something else took the name during the upload. It is not this run's file, so it stays. */
    public function testAFileThatAppearedUnderTheNameIsNeverReplaced(): void
    {
        $plan = $this->seed(['a.srt' => 'upload']);
        $this->arrive($plan, 0, 'upload');
        file_put_contents($this->folder . '/a.srt', 'theirs');

        $files = $this->task()->provideFiles($this->listener, $this->claim());

        self::assertSame([], $files);
        self::assertSame('theirs', file_get_contents($this->folder . '/a.srt'));
        self::assertFileDoesNotExist($this->stagingPath($plan, 0));
        self::assertSame(1, $this->processState->getTotalFailed());
    }

    /** Replace was chosen in the dialog, so the file already there gives way to the upload. */
    public function testReplaceOverwritesTheFileAlreadyThere(): void
    {
        file_put_contents($this->folder . '/a.srt', 'old');
        $plan = $this->seed(['a.srt' => 'uploaded'], onConflict: UploadConflictPolicy::Replace);
        $this->arrive($plan, 0, 'uploaded');

        $files = $this->task()->provideFiles($this->listener, $this->claim());

        self::assertSame([$this->folder . '/a.srt'], $files);
        self::assertSame('uploaded', file_get_contents($this->folder . '/a.srt'));
        self::assertFileDoesNotExist($this->stagingPath($plan, 0));
        self::assertSame(0, $this->processState->getTotalFailed());
    }

    /** A policy added after the launch keeps the file, and the upload is discarded and counted failed. */
    public function testAProtectedFileIsNeverReplaced(): void
    {
        file_put_contents($this->folder . '/a.srt', 'old');
        $plan = $this->seed(['a.srt' => 'uploaded'], onConflict: UploadConflictPolicy::Replace);
        $this->arrive($plan, 0, 'uploaded');
        $fixture = new TitleTagPolicyFixture();
        $fixture->protect($this->folder . '/a.srt');
        $this->titleTagPolicies = $fixture->service;

        self::assertSame([], $this->task()->provideFiles($this->listener, $this->claim()));

        self::assertSame('old', file_get_contents($this->folder . '/a.srt'));
        self::assertFileDoesNotExist($this->stagingPath($plan, 0));
        self::assertSame(1, $this->processState->getTotalFailed());
    }

    /**
     * The replaced file's row is retired before registration, or the registrar would hand
     * the new bytes the old row with its stale size and hash.
     */
    public function testReplaceRetiresTheReplacedRowBeforeRegistering(): void
    {
        file_put_contents($this->folder . '/a.srt', 'old');
        $plan = $this->seed(['a.srt' => 'uploaded'], onConflict: UploadConflictPolicy::Replace);
        $this->arrive($plan, 0, 'uploaded');
        $order = [];
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findLiveFileByPath')->willReturn(FileRowLookup::found(['media_file_id' => 41]));
        $lifecycle = $this->createMock(MediaFileLifecycleRepository::class);
        $lifecycle->expects(self::once())
            ->method('softDeleteFile')
            ->with(41, self::anything(), DeleteReason::UPLOAD_REPLACED)
            ->willReturnCallback(static function () use (&$order): \App\Core\Models\Result {
                $order[] = 'retire';
                return \App\Core\Models\Result::successWithInt(1);
            });
        $this->mediaFiles = $mediaFiles;
        $this->mediaFileLifecycle = $lifecycle;
        $registrar = $this->createMock(LiveFileRegistrar::class);
        $registrar->expects(self::once())
            ->method('register')
            ->willReturnCallback(static function () use (&$order): array {
                $order[] = 'register';
                return ['media_file_id' => 42];
            });
        $this->registrar = $registrar;

        $this->task()->provideFiles($this->listener, $this->claim());

        self::assertSame(['retire', 'register'], $order);
        // The next scan of the folder deletes the retired row's MediaInfo, so it is kept for a
        // compare first.
        self::assertSame([41], $this->history->kept);
    }

    /** A new name retires nothing, because no row was replaced. */
    public function testAnUploadUnderAFreeNameRetiresNoRow(): void
    {
        $plan = $this->seed(['a.srt' => 'uploaded'], onConflict: UploadConflictPolicy::Replace);
        $this->arrive($plan, 0, 'uploaded');
        $lifecycle = $this->createMock(MediaFileLifecycleRepository::class);
        $lifecycle->expects(self::never())->method('softDeleteFile');
        $this->mediaFileLifecycle = $lifecycle;

        $this->task()->provideFiles($this->listener, $this->claim());

        self::assertSame([], $this->history->kept);
    }

    public function testReplaceNeverOverwritesAFolder(): void
    {
        mkdir($this->folder . '/a.srt');
        $plan = $this->seed(['a.srt' => 'uploaded'], onConflict: UploadConflictPolicy::Replace);
        $this->arrive($plan, 0, 'uploaded');

        $files = $this->task()->provideFiles($this->listener, $this->claim());

        self::assertSame([], $files);
        self::assertDirectoryExists($this->folder . '/a.srt');
        self::assertFileDoesNotExist($this->stagingPath($plan, 0));
        self::assertSame(1, $this->processState->getTotalFailed());
    }

    /** The file there goes to the trash before the upload takes its name, and its row says where. */
    public function testReplaceWithTrashMovesTheReplacedFileToTheTrashFirst(): void
    {
        file_put_contents($this->folder . '/a.srt', 'old');
        $trashFile = $this->libRoot . '/trash/a.srt';
        $plan = $this->seed(['a.srt' => 'uploaded'], onConflict: UploadConflictPolicy::Replace, trashReplaced: true);
        $this->arrive($plan, 0, 'uploaded');
        $this->trash = $this->movingTrash($trashFile);
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findLiveFileByPath')->willReturn(FileRowLookup::found(['media_file_id' => 41]));
        $lifecycle = $this->createMock(MediaFileLifecycleRepository::class);
        $lifecycle->expects(self::once())
            ->method('softDeleteFile')
            ->with(41, self::anything(), DeleteReason::UPLOAD_REPLACED, $trashFile)->willReturn(\App\Core\Models\Result::successWithInt(1));
        $this->mediaFiles = $mediaFiles;
        $this->mediaFileLifecycle = $lifecycle;

        $files = $this->task()->provideFiles($this->listener, $this->claim());

        self::assertSame([$this->folder . '/a.srt'], $files);
        self::assertSame('uploaded', file_get_contents($this->folder . '/a.srt'));
        self::assertSame('old', file_get_contents($trashFile));
        self::assertSame(0, $this->processState->getTotalFailed());
    }

    /** A replaced file the library does not list has no row to keep its trash path, so the item records the copy. */
    public function testAReplacedFileTheLibraryDoesNotListIsRecordedOnTheItem(): void
    {
        file_put_contents($this->folder . '/a.srt', 'old');
        $trashFile = $this->libRoot . '/trash/a.srt';
        $plan = $this->seed(['a.srt' => 'uploaded'], onConflict: UploadConflictPolicy::Replace, trashReplaced: true);
        $this->arrive($plan, 0, 'uploaded');
        $this->trash = $this->movingTrash($trashFile);
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFiles = $mediaFiles;
        $task = $this->task();
        $files = $task->provideFiles($this->listener, $this->claim());
        $item = new TaskRunFile($files[0]);

        self::assertTrue($task->processItem($item)->isSuccess());

        self::assertSame([[
            'role' => 'replaced', 'filename' => $trashFile, 'track' => null, 'original_path' => $this->folder . '/a.srt', 'track_info' => null,
        ]], $item->getItemDataValue('__trash_files'));
    }

    /**
     * When the database does not answer about the row of a file an upload replaced, the upload
     * counts as failed and registers nothing, because the old row would hand the new bytes its
     * size, time, and edge hash. The next scan reads the file as changed.
     */
    public function testAReplacedRowTheDatabaseDoesNotAnswerAboutFailsTheUpload(): void
    {
        file_put_contents($this->folder . '/a.srt', 'old');
        $trashFile = $this->libRoot . '/trash/a.srt';
        $plan = $this->seed(['a.srt' => 'uploaded'], onConflict: UploadConflictPolicy::Replace, trashReplaced: true);
        $this->arrive($plan, 0, 'uploaded');
        $this->trash = $this->movingTrash($trashFile);
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findLiveFileByPath')->willReturnOnConsecutiveCalls(FileRowLookup::found(['media_file_id' => 41]), FileRowLookup::failed());
        $lifecycle = $this->createMock(MediaFileLifecycleRepository::class);
        $lifecycle->expects(self::never())->method('softDeleteFile');
        $registrar = $this->createMock(LiveFileRegistrar::class);
        $registrar->expects(self::never())->method('register');
        $this->mediaFiles = $mediaFiles;
        $this->mediaFileLifecycle = $lifecycle;
        $this->registrar = $registrar;

        $files = $this->task()->provideFiles($this->listener, $this->claim());

        self::assertSame([[], 1], [$files, $this->processState->getTotalFailed()]);
    }

    /** The reader asked for the trash, so a file the trash refuses is never overwritten instead. */
    public function testATrashRefusalKeepsTheFileAndDiscardsItsUpload(): void
    {
        file_put_contents($this->folder . '/a.srt', 'old');
        $plan = $this->seed(['a.srt' => 'uploaded'], onConflict: UploadConflictPolicy::Replace, trashReplaced: true);
        $this->arrive($plan, 0, 'uploaded');
        $trash = $this->createMock(TrashFileMover::class);
        $trash->method('resolveTarget')->willReturn(Result::invalidArgumentFailure('Trash directory is not configured.'));
        $trash->expects(self::never())->method('moveToTrash');
        $this->trash = $trash;

        $files = $this->task()->provideFiles($this->listener, $this->claim());

        self::assertSame([], $files);
        self::assertSame('old', file_get_contents($this->folder . '/a.srt'));
        self::assertFileDoesNotExist($this->stagingPath($plan, 0));
        self::assertSame(1, $this->processState->getTotalFailed());
    }

    /** Without the trash box the trash is never asked, and the file is overwritten. */
    public function testReplaceWithoutTrashNeverAsksTheTrash(): void
    {
        file_put_contents($this->folder . '/a.srt', 'old');
        $plan = $this->seed(['a.srt' => 'uploaded'], onConflict: UploadConflictPolicy::Replace);
        $this->arrive($plan, 0, 'uploaded');
        $trash = $this->createMock(TrashFileMover::class);
        $trash->expects(self::never())->method('resolveTarget');
        $this->trash = $trash;

        $this->task()->provideFiles($this->listener, $this->claim());

        self::assertSame('uploaded', file_get_contents($this->folder . '/a.srt'));
    }

    /**
     * A conversion holding the file would install its output over the upload when it
     * finishes, so the upload waits for it and replaces the file afterwards.
     */
    public function testReplaceWaitsForATaskChangingTheFileBeforeReplacingIt(): void
    {
        file_put_contents($this->folder . '/a.srt', 'old');
        $plan = $this->seed(['a.srt' => 'uploaded'], onConflict: UploadConflictPolicy::Replace);
        $this->arrive($plan, 0, 'uploaded');
        $mediaFiles = $this->liveRow(41);
        $lifecycle = $this->createMock(MediaFileLifecycleRepository::class);
        $lifecycle->expects(self::once())->method('softDeleteFile')->with(41)->willReturn(\App\Core\Models\Result::successWithInt(1));
        $this->mediaFiles = $mediaFiles;
        $this->mediaFileLifecycle = $lifecycle;
        $seen = [];
        $queue = $this->createMock(TaskQueueRepository::class);
        $queue->expects(self::exactly(2))
            ->method('tryClaimFileForProcessing')
            ->with(7, 41, $this->folder . '/a.srt')
            ->willReturnCallback(function () use (&$seen): Result {
                $seen[] = file_get_contents($this->folder . '/a.srt');
                return Result::successWithBool(count($seen) > 1);
            });
        $queue->expects(self::once())
            ->method('releaseFileClaim')
            ->with(7, 41, $this->folder . '/a.srt')
            ->willReturnCallback(function () use (&$seen): Result {
                $seen[] = file_get_contents($this->folder . '/a.srt');
                return Result::successWithInt(1);
            });
        $this->queue = $queue;

        $files = $this->task()->provideFiles($this->listener, $this->claim());

        self::assertSame([$this->folder . '/a.srt'], $files);
        self::assertSame(['old', 'old', 'uploaded'], $seen);
        self::assertSame(0, $this->processState->getTotalFailed());
    }

    /** A file still held when the wait runs out keeps its content, and the upload of it is dropped. */
    public function testAFileStillClaimedAfterTheWaitIsKeptAndItsUploadDiscarded(): void
    {
        file_put_contents($this->folder . '/a.srt', 'old');
        $plan = $this->seed(['a.srt' => 'uploaded'], onConflict: UploadConflictPolicy::Replace, trashReplaced: true);
        $this->arrive($plan, 0, 'uploaded');
        $mediaFiles = $this->liveRow(41);
        $lifecycle = $this->createMock(MediaFileLifecycleRepository::class);
        $lifecycle->expects(self::never())->method('softDeleteFile');
        $this->mediaFiles = $mediaFiles;
        $this->mediaFileLifecycle = $lifecycle;
        $trash = $this->createMock(TrashFileMover::class);
        $trash->expects(self::never())->method('resolveTarget');
        $this->trash = $trash;
        $queue = $this->createMock(TaskQueueRepository::class);
        $queue->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(false));
        $queue->expects(self::never())->method('releaseFileClaim');
        $this->queue = $queue;
        $this->claimTimeout = 0;

        $files = $this->task()->provideFiles($this->listener, $this->claim());

        self::assertSame([], $files);
        self::assertSame('old', file_get_contents($this->folder . '/a.srt'));
        self::assertFileDoesNotExist($this->stagingPath($plan, 0));
        self::assertSame(1, $this->processState->getTotalFailed());
    }

    /** The trash hop is part of the replace, so it happens while the file is claimed. */
    public function testTheTrashHopHappensUnderTheClaim(): void
    {
        file_put_contents($this->folder . '/a.srt', 'old');
        $plan = $this->seed(['a.srt' => 'uploaded'], onConflict: UploadConflictPolicy::Replace, trashReplaced: true);
        $this->arrive($plan, 0, 'uploaded');
        $mediaFiles = $this->liveRow(41);
        $lifecycle = $this->createMock(MediaFileLifecycleRepository::class);
        $lifecycle->expects(self::once())->method('softDeleteFile')->with(41)->willReturn(\App\Core\Models\Result::successWithInt(1));
        $this->mediaFiles = $mediaFiles;
        $this->mediaFileLifecycle = $lifecycle;
        $order = [];
        $trash = self::createStub(TrashFileMover::class);
        $trash->method('resolveTarget')->willReturn(Result::successWithString($this->libRoot . '/trash/a.srt'));
        $trash->method('moveToTrash')->willReturnCallback(static function (string $path, string $target) use (&$order): Result {
            $order[] = 'trash';
            @mkdir(dirname($target), 0777, true);
            rename($path, $target);
            return Result::success();
        });
        $this->trash = $trash;
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('tryClaimFileForProcessing')->willReturnCallback(static function () use (&$order): Result {
            $order[] = 'claim';
            return Result::successWithBool(true);
        });
        $queue->method('releaseFileClaim')->willReturnCallback(static function () use (&$order): Result {
            $order[] = 'release';
            return Result::successWithInt(1);
        });
        $this->queue = $queue;

        $this->task()->provideFiles($this->listener, $this->claim());

        self::assertSame(['claim', 'trash', 'release'], $order);
        self::assertSame('uploaded', file_get_contents($this->folder . '/a.srt'));
    }

    /** The task that held the file renamed it away, so the upload lands under a free name. */
    public function testAFileRenamedAwayDuringTheWaitIsUploadedAsANewFile(): void
    {
        file_put_contents($this->folder . '/a.mkv', 'old');
        $plan = $this->seed(['a.mkv' => 'uploaded'], onConflict: UploadConflictPolicy::Replace);
        $this->arrive($plan, 0, 'uploaded');
        $mediaFiles = $this->liveRow(41);
        $lifecycle = $this->createMock(MediaFileLifecycleRepository::class);
        $lifecycle->expects(self::never())->method('softDeleteFile');
        $this->mediaFiles = $mediaFiles;
        $this->mediaFileLifecycle = $lifecycle;
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('tryClaimFileForProcessing')->willReturnCallback(function (): Result {
            rename($this->folder . '/a.mkv', $this->folder . '/a.mp4');
            return Result::successWithBool(true);
        });
        $queue->method('releaseFileClaim')->willReturn(Result::successWithInt(1));
        $this->queue = $queue;

        $files = $this->task()->provideFiles($this->listener, $this->claim());

        self::assertSame([$this->folder . '/a.mkv'], $files);
        self::assertSame('uploaded', file_get_contents($this->folder . '/a.mkv'));
        self::assertSame('old', file_get_contents($this->folder . '/a.mp4'));
    }

    /** Only a file the upload may replace is claimed. A free name, or one Stop refuses, is not. */
    public function testOnlyAFileTheUploadMayReplaceIsClaimed(): void
    {
        file_put_contents($this->folder . '/b.srt', 'theirs');
        $plan = $this->seed(['a.srt' => 'first', 'b.srt' => 'second']);
        $this->arrive($plan, 0, 'first');
        $this->arrive($plan, 1, 'second');
        $queue = $this->createMock(TaskQueueRepository::class);
        $queue->expects(self::never())->method('tryClaimFileForProcessing');
        $this->queue = $queue;

        $files = $this->task()->provideFiles($this->listener, $this->claim());

        self::assertSame([$this->folder . '/a.srt'], $files);
        self::assertSame('theirs', file_get_contents($this->folder . '/b.srt'));
    }

    /** A run with no job has no claim to take, as for every other task. */
    public function testARunWithNoJobReplacesWithoutAClaim(): void
    {
        file_put_contents($this->folder . '/a.srt', 'old');
        $plan = $this->seed(['a.srt' => 'uploaded'], onConflict: UploadConflictPolicy::Replace);
        $this->arrive($plan, 0, 'uploaded');

        $files = $this->task()->provideFiles($this->listener, null);

        self::assertSame([$this->folder . '/a.srt'], $files);
        self::assertSame('uploaded', file_get_contents($this->folder . '/a.srt'));
    }


    public function testADestinationOutsideEveryLibraryReceivesNothing(): void
    {
        $outside = PathNormalizer::normalize($this->createTemporaryDirectory('uploadfiles-outside'));
        $plan = $this->seed(['a.srt' => 'subtitle'], null, $outside);
        $this->arrive($plan, 0, 'subtitle');

        $files = $this->task()->provideFiles($this->listener, $this->claim());

        self::assertSame([], $files);
        self::assertFileDoesNotExist($outside . '/a.srt');
        self::assertFileDoesNotExist($this->stagingPath($plan, 0));
    }

    /** The declaration is what registers the new file and puts it in the Media Table. */
    public function testAnUploadedFileIsDeclaredForRegistration(): void
    {
        $plan = $this->seed(['a.srt' => 'subtitle']);
        $this->arrive($plan, 0, 'subtitle');
        $task = $this->task();
        [$path] = $task->provideFiles($this->listener, $this->claim());

        $result = $task->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertCount(1, $outcome->outputs);
        self::assertSame(OutputKind::AddIndependent, $outcome->outputs[0]->kind);
        self::assertSame($path, $outcome->outputs[0]->path);
    }

    /** Registered before discovery, so the task monitor lists each upload once, under its id. */
    public function testEveryInstalledFileIsRegisteredBeforeTheRunDiscoversIt(): void
    {
        $plan = $this->seed(['a.srt' => 'first', 'b.srt' => 'second']);
        $this->arrive($plan, 0, 'first');
        $this->staging->discard($this->stagingPath($plan, 1));
        $registrar = $this->createMock(LiveFileRegistrar::class);
        $registrar->expects(self::once())
            ->method('register')
            ->with(self::stringEndsWith('/a.srt'))
            ->willReturn(['media_file_id' => 9]);
        $this->registrar = $registrar;

        $this->task()->provideFiles($this->listener, $this->claim());
    }

    public function testTheChoiceFromTheDialogReachesTheBroadcaster(): void
    {
        $plan = $this->seed(['a.srt' => 'subtitle'], null, null, true);
        $this->arrive($plan, 0, 'subtitle');
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())
            ->method('afterCopy')
            ->with([$this->folder . '/a.srt'], true);
        $task = $this->task($broadcaster);

        $task->provideFiles($this->listener, $this->claim());
        $task->afterRun();
    }

    public function testNothingIsBroadcastWhenNothingArrived(): void
    {
        $plan = $this->seed(['a.srt' => 'subtitle']);
        $this->staging->discard($this->stagingPath($plan, 0));
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::never())->method('afterCopy');
        $task = $this->task($broadcaster);

        $task->provideFiles($this->listener, $this->claim());
        $task->afterRun();
    }

    /** Upload reports retain the conflict decision made before the bytes arrived. */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportCases')]
    public function testEachResultCarriesItsReport(string $case): void
    {
        if ($case === 'missing entry') {
            $result = $this->task()->processItem(new TaskRunFile('/private/missing.mkv'));
            self::assertTrue($result->isFailure());
            $report = \App\Tasks\Batch\Results\FileReport::failure($result);
            self::assertSame('The upload has no entry for this file', $report->summary);
            self::assertSame('/private/missing.mkv', $report->details[0]->text);
            return;
        }
        if ($case === 'replace') {
            file_put_contents($this->folder . '/a.srt', 'old');
        }
        $name = $case === 'keep both' ? 'a (1).srt' : 'a.srt';
        $plan = $this->seed([$name => 'new'], onConflict: $case === 'replace' ? UploadConflictPolicy::Replace : UploadConflictPolicy::Stop);
        if ($case === 'keep both') {
            $entry = $plan->entryAt(0);
            self::assertNotNull($entry);
            $this->registry->initialize($plan, [$entry->path => new \App\Tasks\Plans\UploadEntry($entry->index, $entry->name, $entry->path, $entry->size, $entry->mtime, keptBoth: true)]);
        }
        $this->arrive($plan, 0, 'new');
        $task = $this->task();
        $paths = $task->provideFiles($this->listener, $this->claim());
        self::assertCount(1, $paths);
        $result = $task->processItem(new TaskRunFile($paths[0]));
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertSame(\App\Tasks\Batch\Results\ItemResolution::Evaluated, $outcome->resolution);
        self::assertTrue($outcome->changed);
        self::assertFalse($outcome->wouldChange);
        self::assertFalse($outcome->matched);
        self::assertSame('Uploaded', $outcome->report?->summary, 'The row names the file.');
        if ($case !== 'new') {
            self::assertSame($case === 'replace' ? 'Replaced the file that was there' : 'Kept both', $outcome->report->details[0]->text);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function reportCases(): iterable
    {
        foreach (['new', 'replace', 'keep both', 'missing entry'] as $case) {
            yield $case => [$case];
        }
    }

    public function testAnUploadFitsItsNameAndReportsTheInstalledPath(): void
    {
        $name = str_repeat('Title', 24) . '.mkv';
        $plan = $this->seed([$name => 'payload']);
        $this->arrive($plan, 0, 'payload');
        $task = $this->task(policy: \Tests\Support\Config\FixedLongNameConfig::policy('fit_windows_paths', strlen($this->folder) + 65));
        $files = $task->provideFiles($this->listener, null);
        self::assertCount(1, $files);
        self::assertSame($this->folder, dirname($files[0]));
        self::assertNotSame($name, basename($files[0]));
        self::assertSame('payload', file_get_contents($files[0]));
        $result = $task->processItem(new TaskRunFile($files[0]));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($files[0], $result->getValue()->outputs[0]->path);
        self::assertNotNull($result->getValue()->report);
        self::assertStringContainsString($name, $result->getValue()->report->toLogLine());
        self::assertSame(0, $this->processState->getTotalFailed());
    }

    public function testAChangedPolicyNeverReplacesAnUnreviewedFittedDestination(): void
    {
        $name = str_repeat('Title', 24) . '.mkv';
        $plan = $this->seed([$name => 'payload'], onConflict: UploadConflictPolicy::Replace);
        $this->arrive($plan, 0, 'payload');
        $policy = \Tests\Support\Config\FixedLongNameConfig::policy('fit_windows_paths', strlen($this->folder) + 65);
        $fitted = $policy->fit($this->folder . '/' . $name, [])->getValue();
        file_put_contents($fitted, 'unrelated file');
        $logger = new \Tests\Support\Logging\SpyLogger();
        $files = $this->task(policy: $policy, logger: $logger)->provideFiles($this->listener, null);
        $this->assertNormalLog($logger, 'The fitted upload name is already in use, so the upload is skipped.');
        self::assertContains('Occupied upload destination: ' . $fitted, $logger->messagesAt(\App\Core\Models\LogLevel::Debug));
        self::assertSame([], $files);
        self::assertSame('unrelated file', file_get_contents($fitted));
        self::assertSame(1, $this->processState->getTotalFailed());
        self::assertFileDoesNotExist($this->stagingPath($plan, 0));
    }

    /**
     * @param array<string, string> $files name to the content that will arrive
     */
    private function seed(
        array   $files,
        ?int    $mtime = null,
        ?string $destination = null,
        bool    $ask = false,
        UploadConflictPolicy $onConflict = UploadConflictPolicy::Stop,
        bool    $trashReplaced = false,
    ): UploadPlan {
        $destination ??= $this->folder;
        $entries = [];
        foreach ($files as $name => $content) {
            $entries[] = ['name' => $name, 'path' => $destination . '/' . $name, 'size' => strlen($content), 'mtime' => $mtime];
        }
        $result = UploadPlan::fromArray([
            'version'              => 1,
            'staging_id'           => self::STAGING_ID,
            'destination_dir'      => $destination,
            'ask_connections_to_rescan' => $ask,
            'on_conflict'          => $onConflict->value,
            'trash_replaced'       => $trashReplaced,
            'entries'              => $entries,
        ]);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $plan = $result->getValue();
        self::assertInstanceOf(UploadPlan::class, $plan);

        $byPath = [];
        foreach ($plan->entries() as $entry) {
            $byPath[$entry->path] = $entry;
            self::assertTrue($this->staging->create($plan->stagingPathFor($entry), $entry->size)->isSuccess());
        }
        $this->registry->initialize($plan, $byPath);

        return $plan;
    }

    private function arrive(UploadPlan $plan, int $index, string $content): void
    {
        $result = $this->staging->append(
            $this->stagingPath($plan, $index),
            strlen($content),
            0,
            $this->stream($content),
            hash('crc32b', $content),
            strlen($content),
        );
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($this->staging->isComplete($this->stagingPath($plan, $index)));
    }

    /** Part of a file arrives, and the rest does not yet. */
    private function part(UploadPlan $plan, int $index, int $size, int $offset, string $bytes): void
    {
        $result = $this->staging->append($this->stagingPath($plan, $index), $size, $offset, $this->stream($bytes), hash('crc32b', $bytes), strlen($bytes));
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** A repository whose live row at every path has `$mediaFileId`. */
    private function liveRow(int $mediaFileId): MediaFileRepository&Stub
    {
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findLiveFileByPath')->willReturn(FileRowLookup::found(['media_file_id' => $mediaFileId]));

        return $mediaFiles;
    }

    /** A trash that accepts every file and moves it to `$trashFile`, as the real one would. */
    private function movingTrash(string $trashFile): TrashFileMover
    {
        $trash = self::createStub(TrashFileMover::class);
        $trash->method('resolveTarget')->willReturn(Result::successWithString($trashFile));
        $trash->method('moveToTrash')->willReturnCallback(static function (string $path, string $target): Result {
            @mkdir(dirname($target), 0777, true);
            rename($path, $target);

            return Result::success();
        });

        return $trash;
    }

    /** The run's claim, bound to job 7, polling every millisecond. */
    private function claim(): FileMutationClaim
    {
        return new FileMutationClaim($this->queue, self::createStub(LoggerInterface::class), 7, new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()), 1000);
    }

    private function stagingPath(UploadPlan $plan, int $index): string
    {
        $entry = $plan->entryAt($index);
        self::assertNotNull($entry);

        return $plan->stagingPathFor($entry);
    }

    /** @return resource */
    private function stream(string $bytes): mixed
    {
        $stream = fopen('php://memory', 'r+b');
        self::assertIsResource($stream);
        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }

    private function task(?LibraryChangeBroadcaster $broadcaster = null, ?\App\Core\Files\FileTransfer $transfer = null, ?\App\Core\Files\LongNamePolicy $policy = null, ?LoggerInterface $logger = null, bool $scriptTasksOn = false): UploadFiles
    {
        $scriptTasks = self::createStub(\App\Tasks\Scripts\ScriptTaskMasterSwitch::class);
        $scriptTasks->method('isOn')->willReturn($scriptTasksOn);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
        $config->method('settingInt')->willReturnCallback(
            fn(string $key): int => $key === 'tasks.file_lock_timeout_seconds' ? $this->claimTimeout : 0,
        );

        $libraryRepository = self::createStub(LibraryRepository::class);
        $libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libRoot]));
        $guard = new LibraryPathGuard(
            $libraryRepository,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
        );
        $libraryRegistry = self::createStub(LibraryRegistry::class);
        $libraryRegistry->method('getLibraries')->willReturn([]);

        return new UploadFiles(
            $config,
            $logger ?? self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->registry,
            $guard,
            $libraryRegistry,
            $broadcaster ?? self::createStub(LibraryChangeBroadcaster::class),
            $this->guardedTransfer($this->libRoot, $transfer ?? FileTransferFactory::sameDevice()),
            $this->staging,
            $this->processState,
            $this->registrar,
            self::createStub(TitlePathResolver::class),
            $this->mediaFiles,
            $this->mediaFileLifecycle,
            $this->trash,
            $this->titleTagPolicies ?? TitleTagPolicyFixture::unprotected(),
            $this->clock,
            mediaInfoHistory: $this->history,
            scriptTasks: $scriptTasks,
            sleeper: $this->clock->sleeper(...),
            namePlanner: new \App\Tasks\Plans\FileOperationNamePlanner($policy ?? \Tests\Support\Config\FixedLongNameConfig::policy(), self::createStub(\App\Core\Utils\ResultHandler::class)),
        );
    }
}

/** A clock that moves only when the task sleeps, so an idle timeout passes in no time. */
final class UploadClock implements MonotonicClock
{
    public float $now = 0.0;

    public float $step = 0.5;

    /** @var (callable(): void)|null Runs on the first sleep, standing in for the browser. */
    public $onSleep = null;

    public function now(): float
    {
        return $this->now;
    }

    public function sleeper(int $micros): void
    {
        $this->now += $this->step;
        if ($this->onSleep !== null) {
            $callback = $this->onSleep;
            $this->onSleep = null;
            $callback();
        }
        Assert::assertLessThan(100000, $this->now, 'The task never stopped waiting.');
    }
}

/** Records the progress the task reports. */
final class UploadListener implements BatchProgressListener
{
    /** @var list<array{string, int, int, int, int}> */
    public array $received = [];

    public function onFilesDiscovered(array $files, int $total, int $scopeFileCount): void {}

    public function listedFileId(string $path): int
    {
        return 0;
    }

    public function listNotWritten(): string
    {
        return '';
    }

    public function onListingStarted(): void {}

    public function onFilesListedInTable(\App\Tasks\Batch\Models\ListedFilesTable $table, int $afterSeq, int $lastSeq): void {}

    public function onListComplete(int $total, int $scopeFileCount, int $listed): void {}

    public function useListedIds(array $ids): void {}

    public function onRunPreparing(string $line): void {}

    public function onFileProgress(string $filePath, int $current, int $total): void {}

    public function onResultCounts(TaskRunSummary $counts): void {}

    public function onItemStarted(int $mediaFileId, string $path): void {}

    public function onFileReadStarted(): void {}

    public function onFileTransferProgress(string $filePath, int $bytesDone, int $bytesTotal, string $label): void {}

    public function onBytesReceived(string $filePath, int $fileBytes, int $fileSize, int $runBytes, int $runSize): void
    {
        $this->received[] = [$filePath, $fileBytes, $fileSize, $runBytes, $runSize];
    }

    public function onFileStatusChanged(string $status, int $mediaFileId, string $lane = 'unchanged', string $reason = ''): void {}

    public function onFileStatusBatch(string $status, array $mediaFileIds, string $lane = 'unchanged', array $reasons = []): void {}
}
