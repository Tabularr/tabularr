<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Config;
use App\Core\Files\FileTransfer;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Cleanup\TrashFileMover;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Plans\SubtitleFilePlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\SubtitleApply\SubtitleFilePlanAdmission;
use App\Tasks\User\Subtitles\RenameSubtitles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\Files\FileRowLookup;
use Tests\Support\FileTransferFactory;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Subtitles\SubtitleFilePlanAdmissionFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TitleTagPolicyFixture;

/** Rename Subtitle Files run from a plan, on real files in a temporary folder. */
final class RenameSubtitlesTest extends TestCase
{
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;
    use \Tests\Support\Files\UnreadableMediaFiles;

    use CreatesTemporaryDirectories;
    use \Tests\Support\Tasks\ProvidesDeniedMutationClaim;

    private const string SRT = "1\n00:00:01,000 --> 00:00:02,000\nHello.\n";

    private string $dir = '';
    private string $source = '';
    private TaskPlanRegistry $registry;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory(TaskKeys::of(RenameSubtitles::class));
        $this->source = $this->dir . '/Show - S01E04.en.srt';
        file_put_contents($this->source, self::SRT);
        $this->registry = new TaskPlanRegistry();
    }

    /** A dry run reports the replacement without trashing or renaming either file. */
    public function testDryRunReplacementLeavesBothFiles(): void
    {
        $taken = $this->dir . '/Show - S01E04.en.sdh.srt';
        file_put_contents($taken, 'other');
        $outcome = self::outcome($this->task(['new_name' => basename($taken), 'on_conflict' => 'replace'], options: ['dry_run' => true])->processItem(new TaskRunFile($this->source)));

        self::assertSame([true, false, [], self::SRT, 'other', 'Would replace'], [
            $outcome->wouldChange, $outcome->changed, $outcome->outputs, file_get_contents($this->source), file_get_contents($taken), $outcome->report?->details[0]->label,
        ]);
    }

    /** A policy keeps the file holding the new name, so neither file changes. */
    public function testAProtectedFileIsNeverReplaced(): void
    {
        $taken = $this->dir . '/Show - S01E04.en.sdh.srt';
        file_put_contents($taken, 'other');
        $fixture = new TitleTagPolicyFixture();
        $fixture->protect($taken, 'protect_destructive');
        $file = new TaskRunFile($this->source);
        $batch = new BatchContext([$file]);
        $batch->setTitleTagPolicies($fixture->service);

        $this->task(['new_name' => basename($taken), 'on_conflict' => 'replace'])->processBatch($batch);

        self::assertSame('Keep it', $batch->getOutcome($file)?->protectedBy);
        self::assertSame([self::SRT, 'other'], [file_get_contents($this->source), file_get_contents($taken)]);
    }

    /** The transfer engine refuses cross-device renames and destinations that cannot be written. */
    #[\PHPUnit\Framework\Attributes\DataProvider('renameTransferRefusals')]
    public function testRefusedRenamePreservesTheSubtitle(string $mode): void
    {
        $transfer = $mode === 'read-only' ? $this->guardedTransfer(sys_get_temp_dir(), FileTransferFactory::readOnlyUnder($this->dir)) : $this->guardedTransfer(sys_get_temp_dir(), FileTransferFactory::crossDevice());
        $result = $this->task(['new_name' => 'New.en.srt'], transfer: $transfer)->processItem(new TaskRunFile($this->source));

        self::assertSame([true, self::SRT, false], [$result->isFileSystemFailure(), file_get_contents($this->source), file_exists($this->dir . '/New.en.srt')]);
    }

    /** @return array<string, array{string}> */
    public static function renameTransferRefusals(): array
    {
        return ['destination refuses writes' => ['read-only'], 'rename refuses another device' => ['cross-device']];
    }

    /** A claim held by another run preserves the subtitle filename and bytes. */
    public function testAnotherRunsClaimStopsTheSubtitleRename(): void
    {
        $task = $this->task(['new_name' => 'New.en.srt']);
        $file = new TaskRunFile($this->source);
        $this->denyMutation($task, $file);
        $result = $task->processItem($file);

        self::assertSame([true, self::SRT, false], [$result->isRuntimeFailure(), file_get_contents($this->source), file_exists($this->dir . '/New.en.srt')]);
    }

    /** A subtitle pairs with its video by name, so a new name past 255 bytes is refused rather than cut. */
    public function testANewNamePastTheLimitIsRefusedRatherThanCut(): void
    {
        $long = 'Show - S01E04 - ' . trim(str_repeat('Long Title ', 24)) . '.en.sdh.srt';

        $result = $this->task(['new_name' => $long])->processItem(new TaskRunFile($this->source));

        // The batch processor skips a file whose failure holds a refused name in its cause.
        self::assertTrue($result->isFailure());
        self::assertSame(\App\Core\Files\LongNameFailure::Refused, $result->getCause()?->getFailureReason());
        self::assertStringEndsWith(NameMark::of(SettingsPath::FileNaming->then('Long Name Handling')) . '.', (string) $result->getCause()->getMessage());
        self::assertSame(self::SRT, file_get_contents($this->source));
    }

    public function testTheTaskIsPlanOnlyAndRenames(): void
    {
        $task = (new \ReflectionClass(RenameSubtitles::class))->getAttributes(Task::class)[0]->newInstance();

        self::assertTrue($task->requiresPlan);
        self::assertSame(SubtitleFilePlan::class, $task->planClass);
        self::assertSame('renamed', $task->changeVerb);
    }

    /**
     * A run of a plan knows each new name before it works on the file, so a batch writes the renames of its
     * files down with one sync before the first of them is renamed, which a worker killed at any point then
     * leaves in the list for Undo, and each file's own step writes no rename again.
     */
    public function testABatchWritesTheRenamesOfItsFilesDownBeforeTheFirstIsRenamed(): void
    {
        $task = $this->task(['new_name' => 'Show - S01E04.en.sdh.srt']);
        $appended = [];
        $results = self::createStub(\App\Tasks\Results\TaskResultRepository::class);
        $results->method('appendToGroupList')->willReturnCallback(static function (int $jobId, string $group, string $list, array $item, bool $isSynced = false) use (&$appended): Result {
            $appended[] = [$list, $item, $isSynced];

            return Result::success();
        });
        $recorder = new \App\Tasks\Results\TaskResultRecorder($results, self::createStub(\App\Tasks\Jobs\TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 7);
        $moves = static function () use (&$appended): array {
            return array_values(array_filter($appended, static fn(array $append): bool => $append[0] === \App\Tasks\User\Rename\RenameMoveList::LIST_KEY));
        };

        self::assertTrue($task->writeMovesAhead([$this->source], $recorder)->isSuccess());
        self::assertSame([[\App\Tasks\User\Rename\RenameMoveList::LIST_KEY, ['old_path' => $this->source, 'new_path' => $this->dir . '/Show - S01E04.en.sdh.srt'], true]], $moves(), 'the rename is on the disk before the file is renamed');

        $batch = new \App\Tasks\Batch\Models\BatchContext([new TaskRunFile($this->source)]);
        $batch->setResultRecorder($recorder);
        $task->processBatch($batch);

        self::assertFileExists($this->dir . '/Show - S01E04.en.sdh.srt');
        self::assertCount(1, $moves(), 'the file\'s own step writes no rename again');
    }

    public function testAnUntrackedFileTakesItsNewNameAndIsRegistered(): void
    {
        $result = $this->task(['new_name' => 'Show - S01E04.en.sdh.srt'])->processItem(new TaskRunFile($this->source));

        $outcome = self::outcome($result);
        self::assertTrue($outcome->changed);
        self::assertFileDoesNotExist($this->source);
        self::assertSame(self::SRT, file_get_contents($this->dir . '/Show - S01E04.en.sdh.srt'));
        self::assertSame(OutputKind::AddIndependent, $outcome->outputs[0]->kind, 'A file the library does not record gains a row, so it has a history.');
    }

    public function testATrackedFileMovesItsRow(): void
    {
        $file = new TaskRunFile($this->source);
        $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => 41, 'media_item_id' => 9]);

        $outcome = self::outcome($this->task(['new_name' => 'Show - S01E04.en.sdh.srt'])->processItem($file));

        self::assertSame(OutputKind::Move, $outcome->outputs[0]->kind);
    }

    public function testATakenNameIsSkippedWhenTheEntrySaysSo(): void
    {
        file_put_contents($this->dir . '/Show - S01E04.en.sdh.srt', 'other');

        $outcome = self::outcome($this->task(['new_name' => 'Show - S01E04.en.sdh.srt'])->processItem(new TaskRunFile($this->source)));

        self::assertTrue($outcome->isSkipped());
        self::assertFileExists($this->source);
        self::assertSame('other', file_get_contents($this->dir . '/Show - S01E04.en.sdh.srt'));
    }

    public function testKeepBothTakesTheFirstFreeCounter(): void
    {
        file_put_contents($this->dir . '/Show - S01E04.en.sdh.srt', 'other');
        file_put_contents($this->dir . '/Show - S01E04.1.en.sdh.srt', 'another');

        self::outcome($this->task(['new_name' => 'Show - S01E04.en.sdh.srt', 'on_conflict' => 'keep_both'])->processItem(new TaskRunFile($this->source)));

        self::assertSame(self::SRT, file_get_contents($this->dir . '/Show - S01E04.2.en.sdh.srt'));
        self::assertSame('other', file_get_contents($this->dir . '/Show - S01E04.en.sdh.srt'));
    }

    public function testReplaceMovesTheFileHoldingTheNameToTheTrashFirst(): void
    {
        $taken = $this->dir . '/Show - S01E04.en.sdh.srt';
        file_put_contents($taken, 'other');
        $trashPath = $this->createTemporaryDirectory('rename-subtitles-trash') . '/Show - S01E04.en.sdh.srt';
        $media = self::createStub(MediaFileRepository::class);
        $media->method('findLiveFileByPath')->willReturn(FileRowLookup::found(['media_file_id' => 52]));
        $lifecycle = $this->createMock(MediaFileLifecycleRepository::class);
        $lifecycle->expects(self::once())->method('softDeleteFile')->with(52, self::anything(), DeleteReason::TRASHED, $trashPath)->willReturn(\App\Core\Models\Result::successWithInt(1));
        $trash = self::createStub(TrashFileMover::class);
        $trash->method('resolveTarget')->willReturn(Result::successWithString($trashPath));
        $trash->method('moveToTrash')->willReturnCallback(static function (string $from, string $to): Result {
            rename($from, $to);

            return Result::success();
        });

        self::outcome($this->task(['new_name' => 'Show - S01E04.en.sdh.srt', 'on_conflict' => 'replace'], $trash, $media, $lifecycle)->processItem(new TaskRunFile($this->source)));

        self::assertSame(self::SRT, file_get_contents($taken));
        self::assertSame('other', file_get_contents($trashPath));
    }

    /** A replaced file the library does not list has no row to keep its trash path, so the item records the copy. */
    public function testAReplacedFileTheLibraryDoesNotListIsRecordedOnTheItem(): void
    {
        $taken = $this->dir . '/Show - S01E04.en.sdh.srt';
        file_put_contents($taken, 'other');
        $trashPath = $this->createTemporaryDirectory('rename-subtitles-trash') . '/Show - S01E04.en.sdh.srt';
        $media = self::createStub(MediaFileRepository::class);
        $media->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $trash = self::createStub(TrashFileMover::class);
        $trash->method('resolveTarget')->willReturn(Result::successWithString($trashPath));
        $trash->method('moveToTrash')->willReturnCallback(static fn(string $from, string $to): Result => rename($from, $to) ? Result::success() : Result::fileSystemFailure('moved nothing'));
        $item = new TaskRunFile($this->source);

        self::outcome($this->task(['new_name' => 'Show - S01E04.en.sdh.srt', 'on_conflict' => 'replace'], $trash, $media)->processItem($item));

        self::assertSame([[
            'role' => 'replaced', 'filename' => $trashPath, 'track' => null, 'original_path' => $taken, 'track_info' => null,
        ]], $item->getItemDataValue('__trash_files'));
    }

    public function testAFileThatChangedAfterItsPreviewIsLeftAlone(): void
    {
        $outcome = self::outcome($this->task(['new_name' => 'Show - S01E04.en.sdh.srt', 'fingerprint' => ['size' => 1, 'mtime' => 1]])->processItem(new TaskRunFile($this->source)));

        self::assertTrue($outcome->isSkipped());
        self::assertFileExists($this->source);
    }

    public function testTheRunTellsTheMediaManagerAboutEachRenameOnce(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('afterMoveOrRename')->with(
            [['kind' => 'file', 'oldPath' => $this->source, 'newPath' => $this->dir . '/Show - S01E04.en.sdh.srt']],
            true,
        );
        $task = $this->task(['new_name' => 'Show - S01E04.en.sdh.srt'], broadcaster: $broadcaster, options: ['ask_connections_to_rescan' => true]);

        self::outcome($task->processItem(new TaskRunFile($this->source)));
        $task->afterRun();
        $task->afterRun();
    }

    /**
     * A rename that would replace a file whose row the database did not answer about fails
     * before anything moves, because the replaced file would go to the trash with its row still
     * live at the name the rename takes.
     */
    public function testAReplaceWhoseRowReadFailsMovesNothing(): void
    {
        $taken = $this->dir . '/Show - S01E04.en.sdh.srt';
        file_put_contents($taken, 'other');
        $trash = $this->createMock(TrashFileMover::class);
        $trash->expects(self::never())->method('resolveTarget');
        $trash->expects(self::never())->method('moveToTrash');
        $media = $this->unreadableMediaFiles($this->createTemporaryDirectory('rename-subtitle-unread'));
        $task = $this->task(['new_name' => basename($taken), 'on_conflict' => 'replace'], $trash, $media);

        $result = $task->processItem(new TaskRunFile($this->source));

        self::assertSame(
            [true, 'The database did not answer about the file at the new name, so the subtitle was not renamed.', self::SRT, 'other'],
            [$result->isDatabaseFailure(), $result->getMessage(), file_get_contents($this->source), file_get_contents($taken)],
        );
    }

    /**
     * A destination held by another run preserves both files and their library rows. The run asks
     * for the two files together, so it holds neither while it waits for the other.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('destinationIdentities')]
    public function testReplaceLeavesADestinationHeldByAnotherRun(int $destinationId): void
    {
        $taken = $this->dir . '/Show - S01E04.en.sdh.srt';
        file_put_contents($taken, 'other');
        $trash = $this->createMock(TrashFileMover::class);
        $trash->expects(self::never())->method('resolveTarget');
        $trash->expects(self::never())->method('moveToTrash');
        $media = self::createStub(MediaFileRepository::class);
        $media->method('findLiveFileByPath')->willReturn(FileRowLookup::found($destinationId > 0 ? ['media_file_id' => $destinationId] : null));
        $lifecycle = $this->createMock(MediaFileLifecycleRepository::class);
        $lifecycle->expects(self::never())->method('softDeleteFile');
        $task = $this->task(['new_name' => basename($taken), 'on_conflict' => 'replace'], $trash, $media, $lifecycle);
        $file = new TaskRunFile($this->source);
        $claims = [];
        $queue = $this->createMock(TaskQueueRepository::class);
        $queue->expects(self::once())->method('tryClaimFileForProcessing')->willReturnCallback(static function (int $job, int $id, ?string $path, array $along = []) use (&$claims, $taken): Result {
            $claims[] = [$job, $id, $path, $along];
            return Result::successWithBool(!in_array($taken, $along, true));
        });
        $queue->expects(self::never())->method('releaseFileClaim');
        $this->bindClaim($task, $file, $queue);
        $result = $task->processItem($file);

        self::assertTrue($result->isRuntimeFailure(), $result->getMessage());
        self::assertStringStartsWith('Another task kept the file locked for 0 s', $result->getMessage());
        self::assertSame([[82, 0, $this->source, [$taken]]], $claims);
        self::assertSame(self::SRT, file_get_contents($this->source));
        self::assertSame('other', file_get_contents($taken));
    }

    /** @return array<string, array{int}> */
    public static function destinationIdentities(): array
    {
        return ['untracked destination' => [0], 'tracked destination' => [52]];
    }

    /** The destination is claimed with the subtitle before anything is replaced, and on every return path. */
    #[\PHPUnit\Framework\Attributes\DataProvider('replacementOutcomes')]
    public function testReplaceHoldsTheDestinationWithTheSubtitle(string $mode): void
    {
        $taken = $this->dir . '/Show - S01E04.en.sdh.srt';
        $trashPath = $this->dir . '/trash.srt';
        file_put_contents($taken, 'other');
        $held = false;
        $claims = [];
        $queue = $this->createMock(TaskQueueRepository::class);
        $queue->expects(self::once())->method('tryClaimFileForProcessing')->willReturnCallback(static function (int $job, int $id, ?string $path, array $along = []) use (&$held, &$claims, $taken): Result {
            $claims[] = [$job, $id, $path, $along];
            $held = in_array($taken, $along, true);
            return Result::successWithBool(true);
        });
        // The batch engine releases the claim once the item is done, as it does for every task.
        $queue->expects(self::never())->method('releaseFileClaim');
        $media = self::createStub(MediaFileRepository::class);
        $media->method('findLiveFileByPath')->willReturn(FileRowLookup::found(['media_file_id' => 52]));
        $trash = $this->createMock(TrashFileMover::class);
        $trash->expects(self::once())->method('resolveTarget')->willReturnCallback(static function () use (&$held, $mode, $trashPath): Result {
            self::assertTrue($held);
            return $mode === 'target' ? Result::fileSystemFailure('Trash target refused.') : Result::successWithString($trashPath);
        });
        $trash->expects($mode === 'target' ? self::never() : self::once())->method('moveToTrash')->willReturnCallback(function (string $from, string $to) use (&$held, $mode): Result {
            self::assertTrue($held);
            return $mode === 'trash' ? Result::fileSystemFailure('Trash move refused.') : $this->guardedTransfer(sys_get_temp_dir(), FileTransferFactory::sameDevice())->rename($from, $to);
        });
        $lifecycle = $this->createMock(MediaFileLifecycleRepository::class);
        $lifecycle->expects(in_array($mode, ['target', 'trash'], true) ? self::never() : self::once())->method('softDeleteFile')->willReturnCallback(static function () use (&$held, $mode): Result {
            self::assertTrue($held);
            return $mode === 'lifecycle' ? Result::databaseFailure('Retirement refused.') : Result::successWithInt(1);
        });
        $transfer = $mode === 'rename' ? $this->guardedTransfer(sys_get_temp_dir(), FileTransferFactory::readOnlyUnder($this->dir)) : $this->guardedTransfer(sys_get_temp_dir(), FileTransferFactory::sameDevice());
        $task = $this->task(['new_name' => basename($taken), 'on_conflict' => 'replace'], $trash, $media, $lifecycle, transfer: $transfer);
        $file = new TaskRunFile($this->source);
        $this->bindClaim($task, $file, $queue);
        $result = $task->processItem($file);

        self::assertSame([[82, 0, $this->source, [$taken]]], $claims);
        if ($mode === 'success') {
            self::assertTrue(self::outcome($result)->changed);
            self::assertSame('other', file_get_contents($trashPath));
            return;
        }
        self::assertTrue($mode === 'lifecycle' ? $result->isDatabaseFailure() : $result->isFileSystemFailure());
        self::assertSame(self::SRT, file_get_contents($this->source));
        if ($mode === 'target' || $mode === 'trash') {
            self::assertSame('other', file_get_contents($taken));
            self::assertFileDoesNotExist($trashPath);
            return;
        }
        self::assertFileDoesNotExist($taken);
        self::assertSame('other', file_get_contents($trashPath));
    }

    /** @return array<string, array{string}> */
    public static function replacementOutcomes(): array
    {
        return [
            'rename succeeds' => ['success'],
            'trash target fails' => ['target'],
            'trash move fails' => ['trash'],
            'row retirement fails' => ['lifecycle'],
            'rename fails' => ['rename'],
        ];
    }

    /** A destination renamed by its previous owner leaves a free name for the subtitle. */
    public function testReplaceRechecksTheDestinationUnderItsClaim(): void
    {
        $taken = $this->dir . '/Show - S01E04.en.sdh.srt';
        $away = $this->dir . '/away.srt';
        file_put_contents($taken, 'other');
        $trash = $this->createMock(TrashFileMover::class);
        $trash->expects(self::never())->method('resolveTarget');
        $queue = $this->createMock(TaskQueueRepository::class);
        $queue->expects(self::once())->method('tryClaimFileForProcessing')->willReturnCallback(function (int $job, int $id, ?string $path, array $along = []) use ($taken, $away): Result {
            if (in_array($taken, $along, true)) {
                self::assertTrue($this->guardedTransfer(sys_get_temp_dir(), FileTransferFactory::sameDevice())->rename($taken, $away)->isSuccess());
            }
            return Result::successWithBool(true);
        });
        $task = $this->task(['new_name' => basename($taken), 'on_conflict' => 'replace'], $trash);
        $file = new TaskRunFile($this->source);
        $this->bindClaim($task, $file, $queue);

        $outcome = self::outcome($task->processItem($file));
        self::assertTrue($outcome->changed);
        self::assertSame([], $outcome->report?->details);
        self::assertSame(self::SRT, file_get_contents($taken));
        self::assertSame('other', file_get_contents($away));
    }

    /** A dry run touches neither source nor destination claims. */
    public function testDryRunReplacementAcquiresNoClaims(): void
    {
        $taken = $this->dir . '/Show - S01E04.en.sdh.srt';
        file_put_contents($taken, 'other');
        $queue = $this->createMock(TaskQueueRepository::class);
        $queue->expects(self::never())->method('tryClaimFileForProcessing');
        $queue->expects(self::never())->method('releaseFileClaim');
        $task = $this->task(['new_name' => basename($taken), 'on_conflict' => 'replace'], options: ['dry_run' => true]);
        $file = new TaskRunFile($this->source);
        $this->bindClaim($task, $file, $queue);

        self::assertTrue(self::outcome($task->processItem($file))->wouldChange);
        self::assertSame(self::SRT, file_get_contents($this->source));
        self::assertSame('other', file_get_contents($taken));
    }

    /** Attaches the run's claim backend without starting the batch loop. */
    private function bindClaim(RenameSubtitles $task, TaskRunFile $file, TaskQueueRepository $queue): void
    {
        $batch = new BatchContext([$file]);
        $batch->setFileMutationClaim(new FileMutationClaim($queue, FileTransferFactory::silentLogger(), 82, new TaskDeadline(new SettableMonotonicClock())));
        (new \ReflectionProperty(AbstractBatchProcessor::class, 'currentBatch'))->setValue($task, $batch);
    }

    /** @param Result<mixed> $result */
    private static function outcome(Result $result): ProcessOutcome
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return $outcome;
    }

    /** A repository in which no live row lists any path. */
    private static function noLiveRows(): MediaFileRepository
    {
        $media = self::createStub(MediaFileRepository::class);
        $media->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));

        return $media;
    }

    /**
     * The task over a plan naming the source with these entry values, dated now unless the
     * values give a fingerprint.
     *
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $options
     */
    private function task(
        array                         $entry,
        ?TrashFileMover               $trash = null,
        ?MediaFileRepository          $media = null,
        ?MediaFileLifecycleRepository $lifecycle = null,
        ?LibraryChangeBroadcaster     $broadcaster = null,
        array                         $options = [],
        ?FileTransfer $transfer = null,
    ): RenameSubtitles {
        clearstatcache();
        $live = SubtitleFilePlanAdmissionFactory::reader()->fingerprint($this->source)->getValue();
        $plan = SubtitleFilePlan::fromArray(['version' => 1, 'entries' => [[
            'video_id' => 4,
            'path' => $this->source,
            'fingerprint' => ['size' => $live->size, 'mtime' => $live->mtime],
            ...$entry,
        ]]]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $this->registry->initialize($plan->getValue(), [$this->source => $plan->getValue()->entries()[0]]);

        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with($options));
        $logger = self::createStub(LoggerInterface::class);

        return new RenameSubtitles(
            $config,
            $logger,
            new ResultHandler($logger),
            $this->registry,
            new SubtitleFilePlanAdmission($this->registry, SubtitleFilePlanAdmissionFactory::reader()),
            new SubtitleNameParser(new LanguageUtils()),
            $transfer ?? $this->guardedTransfer(sys_get_temp_dir(), FileTransferFactory::sameDevice()),
            $trash ?? self::createStub(TrashFileMover::class),
            $media ?? self::noLiveRows(),
            $lifecycle ?? self::createStub(MediaFileLifecycleRepository::class),
            $broadcaster ?? self::createStub(LibraryChangeBroadcaster::class),
            FixedLongNameConfig::policy(),
        );
    }
    /** A rename rejects line choices because it does not apply them. */
    public function testLineChoicesSkipTheRenameAndPreserveSourceBytes(): void
    {
        $outcome = self::outcome($this->task(['new_name' => 'New.en.srt', 'line_overrides' => ['cue:1' => 'keep']])->processItem(new TaskRunFile($this->source)));
        self::assertTrue($outcome->isSkipped());
        self::assertSame('Cue choices are not accepted by this task', $outcome->report?->summary);
        self::assertSame(self::SRT, file_get_contents($this->source));
        self::assertFileDoesNotExist($this->dir . '/New.en.srt');
    }

    /** Keep both uses counter one when the unnumbered name is the only conflict. */
    public function testKeepBothUsesTheFirstNumberWhenItIsAvailable(): void
    {
        file_put_contents($this->dir . '/Show - S01E04.en.sdh.srt', 'other');
        $outcome = self::outcome($this->task(['new_name' => 'Show - S01E04.en.sdh.srt', 'on_conflict' => 'keep_both'])->processItem(new TaskRunFile($this->source)));
        self::assertSame($this->dir . '/Show - S01E04.1.en.sdh.srt', $outcome->outputs[0]->path);
        self::assertSame(self::SRT, file_get_contents($outcome->outputs[0]->path));
        self::assertSame('other', file_get_contents($this->dir . '/Show - S01E04.en.sdh.srt'));
    }

    /** A subsequent plan cannot broadcast a previous plan's renames. */
    public function testChangingThePlanBeforeAfterRunSuppressesOldNotifications(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::never())->method('afterMoveOrRename');
        $task = $this->task(['new_name' => 'New.en.srt'], broadcaster: $broadcaster);
        self::assertTrue(self::outcome($task->processItem(new TaskRunFile($this->source)))->changed);
        $plan = SubtitleFilePlan::fromArray(['version' => 1, 'entries' => [['video_id' => 4, 'path' => $this->source, 'fingerprint' => ['size' => 1, 'mtime' => 1], 'new_name' => 'Other.en.srt']]]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $this->registry->initialize($plan->getValue(), []);
        $task->afterRun();
    }

    /** Only a name with the same bytes is no change, so a case-only name is never one. */
    public function testOnlyTheSameBytesAreNoChange(): void
    {
        $transfer = $this->createMock(FileTransfer::class);
        $transfer->expects(self::never())->method('rename');

        $outcome = self::outcome($this->task(['new_name' => basename($this->source)], transfer: $transfer)->processItem(new TaskRunFile($this->source)));

        self::assertSame([true, false], [$outcome->isEvaluated(), $outcome->changed]);
    }

    /**
     * A case-only name changes the name on disk, on a case-sensitive filesystem and a
     * case-insensitive one alike, and Replace never trashes the file being renamed.
     */
    public function testACaseOnlyRenameChangesTheNameOnDisk(): void
    {
        $renamed = $this->dir . '/Show - S01E04.EN.srt';
        $trash = $this->createMock(TrashFileMover::class);
        $trash->expects(self::never())->method('resolveTarget');
        $trash->expects(self::never())->method('moveToTrash');
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('afterMoveOrRename')
            ->with([['kind' => 'file', 'oldPath' => $this->source, 'newPath' => $renamed]], false);
        $task = $this->task(['new_name' => basename($renamed), 'on_conflict' => 'replace'], $trash, broadcaster: $broadcaster, options: ['ask_connections_to_rescan' => false]);

        $outcome = self::outcome($task->processItem(new TaskRunFile($this->source)));
        $task->afterRun();

        self::assertSame([true, [], $renamed], [$outcome->changed, $outcome->report?->details, $outcome->outputs[0]->path]);
        self::assertSame([basename($renamed)], array_values(array_diff((array) scandir($this->dir), ['.', '..'])));
        self::assertSame(self::SRT, file_get_contents($renamed));
    }

    /**
     * A case-insensitive filesystem answers the new spelling from the file being renamed,
     * and that is the file itself rather than a name to replace.
     */
    public function testACaseOnlyTargetThatIsTheSourceIsRenamedRatherThanReplaced(): void
    {
        $renamed = $this->caseOnlyPairOnDisk();
        $transfer = $this->createMock(FileTransfer::class);
        $transfer->expects(self::atLeastOnce())->method('sameFileUnderAnotherCase')
            ->with($this->source, $renamed)->willReturn(true);
        $transfer->expects(self::once())->method('rename')
            ->with($this->source, $renamed)->willReturn(Result::success());
        $trash = $this->createMock(TrashFileMover::class);
        $trash->expects(self::never())->method('resolveTarget');
        $trash->expects(self::never())->method('moveToTrash');

        $outcome = self::outcome($this->task(['new_name' => basename($renamed), 'on_conflict' => 'replace'], $trash, transfer: $transfer)->processItem(new TaskRunFile($this->source)));

        self::assertSame([true, [], $renamed], [$outcome->changed, $outcome->report?->details, $outcome->outputs[0]->path]);
    }

    /** A case-only name another file already carries is a conflict, as any taken name is. */
    public function testACaseOnlyTargetThatIsAnotherFileIsSkipped(): void
    {
        $renamed = $this->caseOnlyPairOnDisk();
        $transfer = $this->createMock(FileTransfer::class);
        $transfer->expects(self::once())->method('sameFileUnderAnotherCase')
            ->with($this->source, $renamed)->willReturn(false);
        $transfer->expects(self::never())->method('rename');

        $outcome = self::outcome($this->task(['new_name' => basename($renamed)], transfer: $transfer)->processItem(new TaskRunFile($this->source)));

        self::assertTrue($outcome->isSkipped());
        self::assertSame(self::SRT, file_get_contents($this->source));
    }

    /**
     * The source's name in upper case, answering on disk.
     *
     * A case-insensitive filesystem answers it from the source, and a case-sensitive one
     * gets a second file, so both reach the same branch of the task.
     */
    private function caseOnlyPairOnDisk(): string
    {
        $renamed = $this->dir . '/Show - S01E04.EN.srt';
        if (!file_exists($renamed)) {
            file_put_contents($renamed, 'other');
        }

        return $renamed;
    }

    /** A planned file without a new name is skipped without moving its bytes. */
    public function testAnEmptyNewNameSkipsTheFile(): void
    {
        $outcome = self::outcome($this->task(['new_name' => ''])->processItem(new TaskRunFile($this->source)));
        self::assertTrue($outcome->isSkipped());
        self::assertSame([], $outcome->outputs);
        self::assertSame(self::SRT, file_get_contents($this->source));
    }


    /** @return iterable<string, array{string, string, bool, bool, bool, bool, list<array{string, FileReportTagTone}>}> */
    public static function reportPaths(): iterable
    {
        yield 'same name' => ['same', 'Already named Show - S01E04.en.srt', false, false, false, false, []];
        yield 'changed' => ['changed', 'Renamed to New.en.srt', true, false, false, false, []];
        yield 'dry' => ['dry', 'Would rename to New.en.srt', false, true, false, false, []];
        yield 'replace' => ['replace', 'Renamed to New.en.srt', true, false, false, false, [['Replaced', FileReportTagTone::Removed]]];
        yield 'no new name' => ['no-name', 'The plan gives this file no new name', false, false, false, true, []];
        yield 'conflict' => ['conflict', 'A file named New.en.srt exists', false, false, false, true, []];
        yield 'rename failure' => ['rename-fail', 'Could not rename the subtitle', false, false, true, false, []];
        yield 'trash failure' => ['trash-fail', 'Could not move the replaced subtitle to the trash', false, false, true, false, []];
    }

    /** @param list<array{string, FileReportTagTone}> $tags */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportPaths')]
    public function testEachResultCarriesItsReport(string $path, string $summary, bool $changed, bool $dry, bool $failure, bool $skipped, array $tags): void
    {
        $source = $this->source;
        $target = $this->dir . '/New.en.srt';
        $replace = in_array($path, ['replace', 'trash-fail'], true);
        if ($replace || $path === 'conflict') {
            file_put_contents($target, 'old subtitle');
        }
        $trash = self::createStub(TrashFileMover::class);
        $trash->method('resolveTarget')->willReturn($path === 'trash-fail' ? Result::fileSystemFailure('tool detail') : Result::successWithString($this->dir . '/old.srt'));
        $trash->method('moveToTrash')->willReturnCallback(static function (string $from, string $to): Result {
            rename($from, $to);
            return Result::success();
        });
        $task = $this->task(
            ['new_name' => $path === 'same' ? basename($source) : ($path === 'no-name' ? '' : 'New.en.srt'), 'on_conflict' => $replace ? 'replace' : 'skip'],
            trash: $trash,
            options: ['dry_run' => $dry],
            transfer: $path === 'rename-fail' ? $this->guardedTransfer(sys_get_temp_dir(), FileTransferFactory::crossDevice()) : null,
        );
        $result = $task->processItem(new TaskRunFile($source));

        if ($failure) {
            self::assertTrue($result->isFailure());
            $report = FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString($source, $report->summary);
            self::assertStringNotContainsString('tool detail', $report->summary);
            return;
        }
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame($skipped ? ItemResolution::Skipped : ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame($changed, $outcome->changed);
        self::assertSame($dry, $outcome->wouldChange);
        self::assertFalse($outcome->matched);
        self::assertNotNull($outcome->report);
        self::assertSame($summary, $outcome->report->summary);
        $actual = [];
        foreach ($outcome->report->details as $detail) {
            if ($detail->kind === FileReportDetail::TAGS) {
                $actual[] = [$detail->label, $detail->tone];
                self::assertNotEmpty($detail->items);
            }
        }
        self::assertSame($tags, $actual);

        if (!$changed) {
            self::assertStringEqualsFile($source, self::SRT);
        }
    }

}
