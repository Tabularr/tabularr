<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Core\Files\FileTransfer;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TempDirectoryNames;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashPathProvider;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\JobFileEffect;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Execution\History\JobSettingsRepository;
use App\Tasks\Execution\Models\RunSettingSource;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Staging\JoinedInstallUndo;
use App\Tasks\Staging\SplitInstallUndo;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputDecisions;
use App\Tasks\Staging\StagedOutputNotifier;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\User\Manage\AcceptStagedOutput;
use App\Tasks\User\Manage\JoinVideoParts;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\OutputTempPaths;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Accept enqueues one run per staging run with that run's push choices, and Reject deletes
 * the outputs, never the original, and remembers the rejection only when asked.
 */
final class StagedOutputDecisionsTest extends TestCase
{
    use \Tests\Support\Logging\AssertsNormalLogs;

    use \Tests\Support\AssertsResults;

    use CreatesTemporaryDirectories;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('staged-decisions');
        mkdir($this->dir . '/.tmp');
    }

    /**
     * Each staging run gets its own Accept run, which carries the run's own value for a push
     * option when it set one and the default it recorded otherwise.
     */
    public function testAcceptStartsOneRunPerStagingRunWithThatRunsPushChoices(): void
    {
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('keepRejectedOutput')->willReturn(Result::success());
        $repository->method('dropRejectedOutputWithoutCopies')->willReturn(Result::success());
        $repository->method('findMany')->willReturn(Result::successWithArray([
            $this->row(1, 12, 40), $this->row(2, 12, 41), $this->row(3, 13, 42),
        ]));
        $repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([]));
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturnCallback(static fn(int $id): Result => Result::successWithObject(self::assertSucceeded(TaskJob::fromRow([
            'id' => $id, 'task_key' => TaskKeys::of(SplitMultiEpisodeFile::class),
            'options_json' => $id === 12 ? '{"ask_connections_to_rescan":false}' : '{}',
        ]))));
        $settings = self::createStub(JobSettingsRepository::class);
        $settings->method('forJob')->willReturnCallback(static fn(int $id): Result => Result::successWithArray($id === 12
            ? ['ask_connections_to_rescan' => ['value' => true, 'source' => RunSettingSource::Settings]]
            : []));
        $launches = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (array $input) use (&$launches): Result {
            $launches[] = $input;

            return Result::successWithArray(['job_id' => 100 + count($launches)]);
        });

        $result = $this->decisions($repository, handler: $handler, jobs: $jobs, settings: $settings)->accept([1, 2, 3]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([101, 102], $result->getValue());
        /** @var list<array{task_key: string, options: array<string, mixed>, plan: array{version: int, staging_job_id: int, entries: list<array<string, int|string>>}}> $launches */
        self::assertSame(TaskKeys::of(AcceptStagedOutput::class), $launches[0]['task_key']);
        self::assertSame(1, $launches[0]['plan']['version']);
        self::assertSame([$this->dir . '/Show S01E40-E41.mkv', $this->dir . '/Show S01E41-E42.mkv'], array_column($launches[0]['plan']['entries'], 'path'));
        self::assertSame(12, $launches[0]['plan']['staging_job_id']);
        self::assertSame([1, 2], array_column($launches[0]['plan']['entries'], 'staged_id'));
        self::assertSame([40, 41], array_column($launches[0]['plan']['entries'], 'media_file_id'));
        self::assertSame(['ask_connections_to_rescan' => false], $launches[0]['options'], 'What the run was given beats the default it recorded.');
        self::assertSame([3], array_column($launches[1]['plan']['entries'], 'staged_id'));
        self::assertSame([], $launches[1]['options'], 'a run with nothing recorded leaves the defaults');
    }

    /**
     * Accept moves each output into the library, so the player's conversions of every output it
     * accepts end first and none outlives its output or holds it open while it moves. The
     * archive entry is the original, which plays through its own library row, so it has none.
     */
    public function testAcceptEndsThePlaybackOfEveryOutputItAccepts(): void
    {
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('findMany')->willReturn(Result::successWithArray([$this->row(1, 12, 40), $this->row(3, 13, 42)]));
        $repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([]));
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturn(Result::successWithArray(['job_id' => 101]));
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn(Result::fileNotFoundFailure('No run.'));
        $settings = self::createStub(JobSettingsRepository::class);
        $settings->method('forJob')->willReturn(Result::successWithArray([]));
        $playback = $this->createMock(\App\Streaming\HlsSessionStopper::class);
        $playback->expects($this->once())->method('stopSubjects')->with(['st1o0', 'st3o0'])->willReturn(2);

        self::assertTrue($this->decisions($repository, handler: $handler, jobs: $jobs, settings: $settings, playback: $playback)->accept([1, 3])->isSuccess());
    }

    /** Reject deletes the outputs, so their conversions end before the files go. */
    public function testRejectEndsThePlaybackOfTheRowsItRejects(): void
    {
        $row = $this->row(1, 12, 40);
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('keepRejectedOutput')->willReturn(Result::success());
        $repository->method('dropRejectedOutputWithoutCopies')->willReturn(Result::success());
        $repository->method('findMany')->willReturn(Result::successWithArray([$row]));
        $repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([]));
        $repository->method('delete')->willReturn(Result::successWithInt(1));
        $playback = $this->createMock(\App\Streaming\HlsSessionStopper::class);
        $playback->expects($this->once())->method('stopSubjects')->with(['st1o0'])->willReturnCallback(static function () use ($row): int {
            self::assertFileExists($row->files[0]->tempPath, 'The conversion ends before the output is deleted.');

            return 1;
        });

        self::assertTrue($this->decisions($repository, playback: $playback)->reject([1], false)->isSuccess());
        self::assertFileDoesNotExist($row->files[0]->tempPath);
    }

    public function testAcceptWithNothingLeftStartsNothing(): void
    {
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('keepRejectedOutput')->willReturn(Result::success());
        $repository->method('dropRejectedOutputWithoutCopies')->willReturn(Result::success());
        $repository->method('findMany')->willReturn(Result::successWithArray([]));
        $repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([]));
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects($this->never())->method('launch');

        $result = $this->decisions($repository, handler: $handler)->accept([9]);

        self::assertTrue($result->isNoOp());
        $this->assertNormalResult($result, 'These outputs were already accepted or rejected.');
    }

    /**
     * Without a trash directory the parts are deleted from disk. The original, which the
     * archive entry names, stays, and so does the skip memory unless it was asked for.
     */
    public function testRejectDeletesThePartsAndLeavesTheOriginal(): void
    {
        $row = $this->row(1, 12, 40);
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->method('keepRejectedOutput')->willReturn(Result::success());
        $repository->method('dropRejectedOutputWithoutCopies')->willReturn(Result::success());
        $repository->method('findMany')->willReturn(Result::successWithArray([$row]));
        $repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([]));
        $repository->expects($this->once())->method('delete')->with(1)->willReturn(Result::successWithInt(1));
        $repository->expects($this->never())->method('recordRejection');
        $lifecycle = $this->createMock(TaskJobLifecycleRepository::class);
        $lifecycle->expects($this->once())->method('updateJobFileStatus')
            ->with(12, 40, 'evaluated', null, JobFileEffect::Rejected, self::callback(
                static fn(string $json): bool => FileReport::fromJson($json, $problem)?->toLogLine() === 'Rejected in Staged Files (Staged change: Split into 2 episodes)',
            ))
            ->willReturn(Result::successWithInt(1));

        $result = $this->decisions($repository, lifecycle: $lifecycle)->reject([1], false);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $result->getValue());
        self::assertFileDoesNotExist($row->files[0]->tempPath);
        self::assertFileExists($row->sourcePath);
    }

    /**
     * A staged split that a later run replaced after that run's own install sent the original to
     * the trash puts nothing back, because those moves are the later run's, and the replaced row
     * never installed. Before, its Reject brought the original back beside the new parts.
     */
    public function testARowAReplacingInstallRetiresLeavesThatInstallsMovesAlone(): void
    {
        $row = $this->row(1, 12, 40);
        $archive = $row->files[1]->finalPath;
        mkdir(dirname($archive));
        rename($row->sourcePath, $archive);
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('keepRejectedOutput')->willReturn(Result::success());
        $repository->method('dropRejectedOutputWithoutCopies')->willReturn(Result::success());
        $repository->method('findMany')->willReturn(Result::successWithArray([$row]));
        $repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([]));
        $repository->method('delete')->willReturn(Result::successWithInt(1));

        $result = $this->decisions($repository)->reject([1], false, replaced: true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileDoesNotExist($row->sourcePath, 'The original stays in the trash the later install sent it to.');
        self::assertFileExists($archive);
        self::assertFileDoesNotExist($row->files[0]->tempPath);
    }

    public function testRejectWithSkipOnLaterRunsRemembersTheRejection(): void
    {
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->method('keepRejectedOutput')->willReturn(Result::success());
        $repository->method('dropRejectedOutputWithoutCopies')->willReturn(Result::success());
        $repository->method('findMany')->willReturn(Result::successWithArray([$this->row(1, 12, 40)]));
        $repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([]));
        $repository->method('delete')->willReturn(Result::successWithInt(1));
        $repository->expects($this->once())->method('recordRejection')
            ->with(TaskKeys::of(SplitMultiEpisodeFile::class), 40, 12)
            ->willReturn(Result::successWithInt(1));

        $result = $this->decisions($repository)->reject([1], true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $result->getValue());
    }

    /**
     * A Reject with Skip on Later Runs tells the open task monitors of every run that rejected the
     * file, because the skip that stands again makes each such row say the file is skipped and
     * offer Allow Again, and a Reject without it tells none of them.
     */
    public function testRejectWithSkipOnLaterRunsTellsTheRunsThatRejectedTheFile(): void
    {
        $split = TaskKeys::of(SplitMultiEpisodeFile::class);
        foreach ([[true, 1, 40], [false, 0, 50]] as [$skip, $told, $file]) {
            $repository = self::createStub(StagedOutputRepository::class);
            $repository->method('keepRejectedOutput')->willReturn(Result::success());
            $repository->method('dropRejectedOutputWithoutCopies')->willReturn(Result::success());
            $repository->method('findMany')->willReturn(Result::successWithArray([$this->row(1, 12, $file)]));
            $repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([]));
            $repository->method('delete')->willReturn(Result::successWithInt(1));
            $repository->method('recordRejection')->willReturn(Result::successWithInt(1));
            $notifier = $this->createMock(StagedOutputNotifier::class);
            $notifier->expects(self::exactly($told))->method('skipChanged')->with($split, 40);

            self::assertSame(1, self::assertSucceeded($this->decisions($repository, notifier: $notifier)->reject([1], $skip)));
        }
    }

    /** With a trash directory the parts move there, as any file the app removes does. */
    public function testRejectMovesThePartsToTheTrashWhenOneIsSet(): void
    {
        $row = $this->row(1, 12, 40);
        mkdir($this->dir . '/trash');
        $trashed = $this->dir . '/trash/Show S01E40.REJECTED.mkv';
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('keepRejectedOutput')->willReturn(Result::success());
        $repository->method('dropRejectedOutputWithoutCopies')->willReturn(Result::success());
        $repository->method('findMany')->willReturn(Result::successWithArray([$row]));
        $repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([]));
        $repository->method('delete')->willReturn(Result::successWithInt(1));
        $trash = self::createStub(TrashPathProvider::class);
        $trash->method('getTrashVariantFile')->willReturn(Result::successWithString($trashed));

        $result = $this->decisions($repository, trash: $trash)->reject([1], false);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $result->getValue());
        self::assertSame('part 40', file_get_contents($trashed));
        self::assertFileExists($row->sourcePath);
    }

    /**
     * A rejected output goes to the folder of the task that staged it, so a rejected split lands
     * under SplitMultiEpisodeFile, because a Reject is a web request, which runs no task of its
     * own and used to put the output at the top of the trash.
     */
    public function testARejectedOutputGoesToTheFolderOfTheTaskThatStagedIt(): void
    {
        $row = $this->row(1, 12, 40);
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('keepRejectedOutput')->willReturn(Result::success());
        $repository->method('dropRejectedOutputWithoutCopies')->willReturn(Result::success());
        $repository->method('findMany')->willReturn(Result::successWithArray([$row]));
        $repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([]));
        $repository->method('delete')->willReturn(Result::successWithInt(1));
        $trash = new \Tests\Support\FlatTrashPathProvider(fn(): string => $this->dir . '/.trash');
        $trash->runName = '';

        $result = $this->decisions($repository, trash: $trash)->reject([1], false);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['SplitMultiEpisodeFile'], array_values(array_unique($trash->folders)));
    }

    /** A row whose task no longer exists still names a folder of its own. */
    public function testARejectedOutputOfAnUnknownTaskGoesToTheStagedFilesFolder(): void
    {
        self::assertSame('StagedFiles', \App\Tasks\Staging\StagingTaskTrashFolder::of(new TaskRegistry(), 'ffffffff')->name);
        self::assertSame('SplitMultiEpisodeFile', \App\Tasks\Staging\StagingTaskTrashFolder::of(new TaskRegistry(), TaskKeys::of(SplitMultiEpisodeFile::class))->name);
    }

    /**
     * A Reject asked as a move to the trash keeps the row when the trash has gone since the
     * page was drawn, rather than deleting the outputs the page said would come back.
     */
    public function testARejectToTheTrashKeepsTheOutputsWhenTheTrashHasGone(): void
    {
        $row = $this->row(1, 12, 40);
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->method('keepRejectedOutput')->willReturn(Result::success());
        $repository->method('dropRejectedOutputWithoutCopies')->willReturn(Result::success());
        $repository->method('findMany')->willReturn(Result::successWithArray([$row]));
        $repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([]));
        $repository->expects($this->never())->method('delete');
        $trash = self::createStub(TrashPathProvider::class);
        $trash->method('unavailableReason')->willReturn('The trash folder does not exist: /mnt/trash.');

        $result = $this->decisions($repository, trash: $trash)->reject([1], false, true);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('The trash folder does not exist: /mnt/trash.', $result->getMessage());
        foreach ($row->files as $file) {
            self::assertFileExists($file->tempPath);
        }

        $deleted = $this->decisions($this->rejecting($row), trash: $trash)->reject([1], false);
        self::assertTrue($deleted->isSuccess(), 'A Reject drawn red still deletes where no trash takes the outputs.');
        self::assertFileDoesNotExist($row->files[0]->tempPath);
    }

    private function rejecting(StagedOutput $row): StagedOutputRepository
    {
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('keepRejectedOutput')->willReturn(Result::success());
        $repository->method('dropRejectedOutputWithoutCopies')->willReturn(Result::success());
        $repository->method('findMany')->willReturn(Result::successWithArray([$row]));
        $repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([]));
        $repository->method('delete')->willReturn(Result::successWithInt(1));

        return $repository;
    }

    /** Reject keeps the snapshot first and records each moved output as a rejected copy. */
    public function testRejectKeepsTheSnapshotAndRecordsTheCopy(): void
    {
        $row = $this->row(1, 12, 40);
        mkdir($this->dir . '/trash');
        $trashed = $this->dir . '/trash/Show S01E40.REJECTED.mkv';
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->expects(self::once())->method('keepRejectedOutput')->with($row)->willReturn(Result::success());
        $repository->expects(self::once())->method('dropRejectedOutputWithoutCopies')->with(12, 40)->willReturn(Result::success());
        $repository->method('findMany')->willReturn(Result::successWithArray([$row]));
        $repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([]));
        $repository->method('delete')->willReturn(Result::successWithInt(1));
        $trash = self::createStub(TrashPathProvider::class);
        $trash->method('getTrashVariantFile')->willReturn(Result::successWithString($trashed));
        $copies = $this->createMock(\App\Library\Files\TrashCopyRepository::class);
        $copies->expects(self::once())->method('record')
            ->with(40, 12, $row->taskKey, $row->sourcePath, [['role' => 'rejected', 'filename' => $trashed, 'original_path' => $this->dir . '/Show S01E40.mkv']], self::anything())
            ->willReturn(Result::successWithInt(1));

        $result = $this->decisions($repository, trash: $trash, copies: $copies)->reject([1], false);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** A row whose output could not be removed stays in Staged Files, to be rejected again. */
    public function testARowWhoseOutputCannotBeRemovedStays(): void
    {
        $row = $this->row(1, 12, 40);
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->method('keepRejectedOutput')->willReturn(Result::success());
        $repository->method('dropRejectedOutputWithoutCopies')->willReturn(Result::success());
        $repository->method('findMany')->willReturn(Result::successWithArray([$row]));
        $repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([]));
        $repository->expects($this->never())->method('delete');
        $trash = self::createStub(TrashPathProvider::class);
        $trash->method('getTrashVariantFile')->willReturn(Result::successWithString($this->dir . '/trash.mkv'));

        $result = $this->decisions(
            $repository,
            trash: $trash,
            transfer: FileTransferFactory::refusingToMoveFrom($row->files[0]->tempPath),
        )->reject([1], true);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Rejected 0 of 1', $result->getMessage());
        self::assertFileExists($row->files[0]->tempPath);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function refusedOutputs(): iterable
    {
        $temp = '/' . TempDirectoryNames::OUTPUT;
        foreach ([false, true] as $useTrash) {
            $mode = $useTrash ? 'trash' : 'delete';
            yield $mode . ' original' => ['/Show S01E40-E41.mkv', 'file', $useTrash];
            yield $mode . ' outside' => ['/outside.mkv', 'file', $useTrash];
            yield $mode . ' lookalike' => [$temp . 'x/output.mkv', 'file', $useTrash];
            yield $mode . ' nested' => [$temp . '/nested/output.mkv', 'file', $useTrash];
            yield $mode . ' traversal' => [$temp . '/../outside.mkv', 'file', $useTrash];
            yield $mode . ' directory' => [$temp . '/directory.mkv', 'directory', $useTrash];
            yield $mode . ' symlink outside' => [$temp . '/linked.mkv', 'symlink', $useTrash];
            yield $mode . ' symlink inside' => ['/linked.mkv', 'symlink', $useTrash];
        }
    }

    /** Refuses the entire row before deleting, moving or releasing any output. */
    #[DataProvider('refusedOutputs')]
    public function testRejectPreservesEveryFileInARefusedRow(string $relativePath, string $kind, bool $useTrash): void
    {
        $row = $this->row(1, 12, 40);
        $path = $this->dir . $relativePath;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        if ($kind === 'directory') {
            mkdir($path);
        } elseif ($kind === 'symlink') {
            $target = $relativePath === '/linked.mkv' ? $row->files[0]->tempPath : $row->sourcePath;
            self::assertTrue(symlink($target, $path));
        } elseif ($kind === 'file' && !is_file($path)) {
            file_put_contents($path, 'keep');
        }
        $malformed = new StagedOutput(
            1,
            12,
            $row->taskKey,
            40,
            $row->sourcePath,
            8,
            1,
            [...$row->files, new StagedFile($path, $this->dir . '/bad.mkv', StagedFileRole::Part)],
            7,
            $row->stagedAt,
        );
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->method('keepRejectedOutput')->willReturn(Result::success());
        $repository->method('dropRejectedOutputWithoutCopies')->willReturn(Result::success());
        $repository->method('findMany')->willReturn(Result::successWithArray([$malformed]));
        $repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([]));
        $repository->expects(self::never())->method('delete');
        $repository->expects(self::never())->method('recordRejection');
        $lifecycle = $this->createMock(TaskJobLifecycleRepository::class);
        $lifecycle->expects(self::never())->method('updateJobFileStatus');
        $transfer = $this->createMock(FileTransfer::class);
        $transfer->expects(self::never())->method('move');
        $trash = $this->createMock(TrashPathProvider::class);
        $trash->expects(self::never())->method('getTrashVariantFile');
        $trash->method('unavailableReason')->willReturn($useTrash ? '' : 'Trash is unavailable.');
        $temps = $this->createMock(OutputTempPathProvider::class);
        $temps->expects(self::never())->method('release');
        $notifier = $this->createMock(StagedOutputNotifier::class);
        $notifier->expects(self::never())->method('changed');

        $result = $this->decisions(
            $repository,
            lifecycle: $lifecycle,
            trash: $trash,
            transfer: $transfer,
            temps: $temps,
            notifier: $notifier,
        )->reject([1], true);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Rejected 0 of 1', $result->getMessage());
        self::assertStringContainsString(PathNormalizer::forDisplay($path), $result->getMessage());
        self::assertSame('part 40', file_get_contents($row->files[0]->tempPath));
        self::assertSame('original', file_get_contents($row->sourcePath));
        if ($kind === 'directory') {
            self::assertDirectoryExists($path);
        } else {
            self::assertFileExists($path);
        }
    }

    /** A refused row does not prevent rejection of another valid row. */
    public function testRejectContinuesWithValidRowsAfterARefusal(): void
    {
        $row = $this->row(1, 12, 40);
        file_put_contents($this->dir . '/outside.mkv', 'keep');
        $invalid = new StagedOutput(
            1,
            12,
            $row->taskKey,
            40,
            $row->sourcePath,
            8,
            1,
            [...$row->files, new StagedFile($this->dir . '/outside.mkv', $this->dir . '/bad.mkv', StagedFileRole::Part)],
            7,
            $row->stagedAt,
        );
        $valid = $this->row(2, 12, 41);
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->method('keepRejectedOutput')->willReturn(Result::success());
        $repository->method('dropRejectedOutputWithoutCopies')->willReturn(Result::success());
        $repository->method('findMany')->willReturn(Result::successWithArray([$invalid, $valid]));
        $repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([]));
        $repository->expects(self::once())->method('delete')->with(2)->willReturn(Result::successWithInt(1));
        $repository->expects(self::never())->method('recordRejection');

        $result = $this->decisions($repository)->reject([1, 2], false);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Rejected 1 of 2', $result->getMessage());
        self::assertFileDoesNotExist($valid->files[0]->tempPath);
        self::assertSame('original', file_get_contents($invalid->sourcePath));
        self::assertSame('original', file_get_contents($valid->sourcePath));
        self::assertSame('keep', file_get_contents($this->dir . '/outside.mkv'));
    }

    /** A row whose temp output is already gone is still rejected, and the gone path is released. */
    /**
     * A Join Video Parts run stopped after it put the joined file in place, renamed the NFO file,
     * and moved both parts to the trash. Reject of its row puts both parts and the NFO file back
     * with the times they had, and removes the joined file, so the folder is as it was before the
     * join.
     */
    public function testRejectOfAJoinStoppedWhileItInstalledPutsEveryPartBack(): void
    {
        $folder = $this->dir . '/Movie (1999)';
        mkdir($folder . '/.tmp', 0777, true);
        mkdir($this->dir . '/trash');
        file_put_contents($folder . '/Movie (1999) [MBv1].mkv', 'joined');
        file_put_contents($folder . '/Movie (1999) [MBv1].nfo', 'nfo');
        foreach (['cd1.avi' => 'part 1', 'cd2.avi' => 'part 2'] as $name => $bytes) {
            file_put_contents($this->dir . '/trash/' . $name, $bytes);
        }
        $files = [
            new StagedFile($folder . '/.tmp/joined.mkv', $folder . '/Movie (1999) [MBv1].mkv', StagedFileRole::Joined),
            new StagedFile($folder . '/Movie (1999) - cd2.avi', $this->dir . '/trash/cd2.avi', StagedFileRole::Archive, OutputKind::TrashJoined, sourceSize: 6, sourceMtime: 1_700_000_000),
            new StagedFile($folder . '/Movie (1999) - cd1.nfo', $folder . '/Movie (1999) [MBv1].nfo', StagedFileRole::FollowingSidecar),
            new StagedFile($folder . '/Movie (1999) - cd1.avi', $this->dir . '/trash/cd1.avi', StagedFileRole::ReplacedPart, sourceSize: 6, sourceMtime: 1_700_000_000),
        ];
        $row = new StagedOutput(1, 12, TaskKeys::of(JoinVideoParts::class), 40, $folder . '/Movie (1999) - cd1.avi', 6, 1_700_000_000, $files, 6, '2026-09-24 10:00:00', reviewReason: StagedOutputRepository::INSTALL_UNFINISHED);
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('keepRejectedOutput')->willReturn(Result::success());
        $repository->method('dropRejectedOutputWithoutCopies')->willReturn(Result::success());
        $repository->method('findMany')->willReturn(Result::successWithArray([$row]));
        $repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([]));
        $repository->method('delete')->willReturn(Result::successWithInt(1));

        $result = $this->decisions($repository)->reject([1], false);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['.tmp', 'Movie (1999) - cd1.avi', 'Movie (1999) - cd1.nfo', 'Movie (1999) - cd2.avi'], array_values(array_diff(scandir($folder) ?: [], ['.', '..'])));
        self::assertSame('part 1', file_get_contents($folder . '/Movie (1999) - cd1.avi'));
        self::assertSame('part 2', file_get_contents($folder . '/Movie (1999) - cd2.avi'));
        clearstatcache();
        self::assertSame(1_700_000_000, filemtime($folder . '/Movie (1999) - cd1.avi'));
        self::assertSame([], glob($this->dir . '/trash/*'));
        self::assertFileDoesNotExist($folder . '/.tmp/joined.mkv', 'The joined file, back in .tmp, goes with the rejected output.');
    }

    /** A cut-off Accept left a copy of a joined part in the trash. Another file of that name is not one. */
    public function testRejectRemovesTheCopiesACutOffAcceptLeft(): void
    {
        $row = $this->row(1, 12, 40);
        mkdir($this->dir . '/trash');
        $files = [$row->files[0]];
        foreach (['cd2.avi' => 'part 2', 'cd3.avi' => 'another'] as $name => $copy) {
            file_put_contents($this->dir . '/' . $name, 'part 2');
            touch($this->dir . '/' . $name, 1_700_000_000);
            file_put_contents($this->dir . '/trash/' . $name, $copy);
            touch($this->dir . '/trash/' . $name, 1_700_000_000);
            $files[] = new StagedFile($this->dir . '/' . $name, $this->dir . '/trash/' . $name, StagedFileRole::Archive, OutputKind::TrashJoined, sourceSize: 6, sourceMtime: 1_700_000_000);
        }
        $row = new StagedOutput(1, 12, $row->taskKey, 40, $row->sourcePath, 8, 1, $files, 7, '2026-09-24 10:00:00');
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('keepRejectedOutput')->willReturn(Result::success());
        $repository->method('dropRejectedOutputWithoutCopies')->willReturn(Result::success());
        $repository->method('findMany')->willReturn(Result::successWithArray([$row]));
        $repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([]));
        $repository->method('delete')->willReturn(Result::successWithInt(1));

        $result = $this->decisions($repository)->reject([1], false);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileDoesNotExist($this->dir . '/trash/cd2.avi');
        self::assertFileExists($this->dir . '/trash/cd3.avi');
        self::assertFileExists($this->dir . '/cd2.avi');
        self::assertFileExists($this->dir . '/cd3.avi');
    }

    public function testRejectReleasesAnOutputThatIsAlreadyGone(): void
    {
        $row = $this->row(1, 12, 40);
        $gone = $row->files[0]->tempPath;
        unlink($gone);
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->method('keepRejectedOutput')->willReturn(Result::success());
        $repository->method('dropRejectedOutputWithoutCopies')->willReturn(Result::success());
        $repository->method('findMany')->willReturn(Result::successWithArray([$row]));
        $repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([]));
        $repository->expects(self::once())->method('delete')->with(1)->willReturn(Result::successWithInt(1));
        $temps = $this->createMock(OutputTempPathProvider::class);
        $temps->expects(self::once())->method('release')->with($gone);

        $result = $this->decisions($repository, temps: $temps)->reject([1], false);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('original', file_get_contents($row->sourcePath));
    }

    /** A row an earlier Accept run covers is left to that run, so no file installs twice. */
    public function testAcceptLeavesARowAnEarlierAcceptCovers(): void
    {
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('keepRejectedOutput')->willReturn(Result::success());
        $repository->method('dropRejectedOutputWithoutCopies')->willReturn(Result::success());
        $repository->method('findMany')->willReturn(Result::successWithArray([$this->row(1, 12, 40), $this->row(2, 12, 41)]));
        $repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([2 => true]));
        $launches = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (array $input) use (&$launches): Result {
            $launches[] = $input;

            return Result::successWithArray(['job_id' => 100]);
        });

        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn(Result::successWithObject(self::assertSucceeded(TaskJob::fromRow(['id' => 12, 'task_key' => TaskKeys::of(SplitMultiEpisodeFile::class)]))));
        $settings = self::createStub(JobSettingsRepository::class);
        $settings->method('forJob')->willReturn(Result::successWithArray([]));

        $result = $this->decisions($repository, handler: $handler, jobs: $jobs, settings: $settings)->accept([1, 2]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        /** @var list<array{plan: array{entries: list<array<string, int|string>>}}> $launches */
        self::assertCount(1, $launches);
        self::assertSame([1], array_column($launches[0]['plan']['entries'], 'staged_id'));
    }

    /**
     * Allow Again tells the open task monitors of the runs that rejected the file once it lifted a
     * skip, so the button leaves their rows, and tells nobody when there was no skip to lift.
     */
    public function testAllowAgainTellsTheRunsThatRejectedTheFileOnlyWhenItLiftedASkip(): void
    {
        $split = TaskKeys::of(SplitMultiEpisodeFile::class);
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn(Result::successWithObject(self::assertSucceeded(TaskJob::fromRow(['id' => 14, 'task_key' => $split]))));
        foreach ([[1, 1], [0, 0]] as [$lifted, $told]) {
            $repository = $this->createMock(StagedOutputRepository::class);
            $repository->expects(self::once())->method('allowAgain')->with($split, 40)->willReturn(Result::successWithInt($lifted));
            $notifier = $this->createMock(StagedOutputNotifier::class);
            $notifier->expects(self::exactly($told))->method('skipChanged')->with($split, 40);

            self::assertSame($lifted, self::assertSucceeded($this->decisions($repository, jobs: $jobs, notifier: $notifier)->allowAgain(14, 40)));
        }
    }

    public function testAcceptOfRowsAlreadyBeingAcceptedStartsNothing(): void
    {
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('keepRejectedOutput')->willReturn(Result::success());
        $repository->method('dropRejectedOutputWithoutCopies')->willReturn(Result::success());
        $repository->method('findMany')->willReturn(Result::successWithArray([$this->row(1, 12, 40)]));
        $repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([1 => true]));
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects($this->never())->method('launch');

        $result = $this->decisions($repository, handler: $handler)->accept([1]);

        self::assertTrue($result->isNoOp());
        $this->assertNormalResult($result, 'These outputs are already being accepted.');
    }

    /**
     * Reject leaves a row an Accept run covers, because the run may already be moving its
     * files and deleting them under it would leave a split half installed.
     */
    public function testRejectLeavesARowBeingAccepted(): void
    {
        $row = $this->row(1, 12, 40);
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->method('keepRejectedOutput')->willReturn(Result::success());
        $repository->method('dropRejectedOutputWithoutCopies')->willReturn(Result::success());
        $repository->method('findMany')->willReturn(Result::successWithArray([$row]));
        $repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([1 => true]));
        $repository->expects($this->never())->method('delete');
        $repository->expects($this->never())->method('recordRejection');

        $result = $this->decisions($repository)->reject([1], true);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('already being accepted', $result->getMessage());
        self::assertFileExists($row->files[0]->tempPath);
    }

    /** A decision that cannot tell which rows an Accept run covers is refused, not raced. */
    public function testADecisionIsRefusedWhenTheRunsBeingAcceptedCannotBeRead(): void
    {
        $row = $this->row(1, 12, 40);
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->method('keepRejectedOutput')->willReturn(Result::success());
        $repository->method('dropRejectedOutputWithoutCopies')->willReturn(Result::success());
        $repository->method('findMany')->willReturn(Result::successWithArray([$row]));
        $repository->method('idsBeingAccepted')->willReturn(Result::databaseFailure('locked'));
        $repository->expects($this->never())->method('delete');
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects($this->never())->method('launch');
        $decisions = $this->decisions($repository, handler: $handler);

        self::assertTrue($decisions->accept([1])->isFailure());
        self::assertTrue($decisions->reject([1], false)->isFailure());
        self::assertFileExists($row->files[0]->tempPath);
    }

    private function row(int $id, int $jobId, int $mediaFileId): StagedOutput
    {
        $source = $this->dir . '/Show S01E' . $mediaFileId . '-E' . ($mediaFileId + 1) . '.mkv';
        $temp = $this->dir . '/.tmp/Show S01E' . $mediaFileId . '.a1.mkv';
        file_put_contents($source, 'original');
        file_put_contents($temp, 'part ' . $mediaFileId);

        return new StagedOutput(
            id         : $id,
            jobId      : $jobId,
            taskKey     : TaskKeys::of(SplitMultiEpisodeFile::class),
            mediaFileId: $mediaFileId,
            sourcePath : $source,
            sourceSize : 8,
            sourceMtime: 1,
            files      : [
                new StagedFile($temp, $this->dir . '/Show S01E' . $mediaFileId . '.mkv', StagedFileRole::Part, OutputKind::AddIndependent),
                new StagedFile($source, $this->dir . '/Originals/' . basename($source), StagedFileRole::Archive, OutputKind::Trash),
            ],
            bytes      : 7,
            stagedAt   : '2026-09-24 10:00:00',
            report     : FileReport::summary('Split into 2 episodes'),
        );
    }

    private function decisions(
        StagedOutputRepository      $repository,
        ?TaskHandler                $handler = null,
        ?TaskJobRepository          $jobs = null,
        ?JobSettingsRepository      $settings = null,
        ?TaskJobLifecycleRepository $lifecycle = null,
        ?TrashPathProvider          $trash = null,
        ?FileTransfer               $transfer = null,
        ?OutputTempPathProvider     $temps = null,
        ?StagedOutputNotifier       $notifier = null,
        ?\App\Library\Files\TrashCopyRepository $copies = null,
        ?\App\Streaming\HlsSessionStopper $playback = null,
    ): StagedOutputDecisions {
        if ($lifecycle === null) {
            $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
            $lifecycle->method('updateJobFileStatus')->willReturn(Result::successWithInt(1));
        }
        if (!is_dir($this->dir . '/.trash')) {
            mkdir($this->dir . '/.trash');
        }
        $logger = FileTransferFactory::silentLogger();

        return new StagedOutputDecisions(
            $repository,
            $handler ?? self::createStub(TaskHandler::class),
            $jobs ?? self::createStub(TaskJobRepository::class),
            $settings ?? self::createStub(JobSettingsRepository::class),
            $lifecycle,
            $notifier ?? self::createStub(StagedOutputNotifier::class),
            $transfer ?? FileTransferFactory::sameDevice(),
            $trash ?? new \Tests\Support\FlatTrashPathProvider(fn(): string => $this->dir . '/.trash'),
            $temps ?? OutputTempPaths::alwaysReturning('/unused'),
            new ResultHandler($logger),
            $logger,
            new TaskRegistry(),
            $copies ?? $this->trashCopies(),
            $playback ?? self::createStub(\App\Streaming\HlsSessionStopper::class),
            new JoinedInstallUndo($transfer ?? FileTransferFactory::sameDevice(), FixedLongNameConfig::policy(), new ResultHandler($logger), $logger),
            new SplitInstallUndo($transfer ?? FileTransferFactory::sameDevice(), FixedLongNameConfig::policy(), new ResultHandler($logger), $logger),
        );
    }

    /** The copies ledger, which a test of what Reject records reads through its database. */
    private function trashCopies(): \App\Library\Files\TrashCopyRepository
    {
        $copies = self::createStub(\App\Library\Files\TrashCopyRepository::class);
        $copies->method('record')->willReturn(Result::successWithInt(1));

        return $copies;
    }
}
