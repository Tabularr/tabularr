<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Paths\TitlePathResolver;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\Rename\SidecarMove;
use App\Library\Services\LiveFileRegistrar;
use App\Library\Services\ProcessedFileLineageService;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaManager\FileRecords\KeptFileRecords;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaProcessing\Pipeline\Models\FileReplacement;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Plexmatch\PlexmatchUpkeep;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\OutputFileReconciler;
use App\Tasks\Batch\Results\MediaMutationKind;
use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileRowLookup;
use Tests\Support\Files\UnreadableMediaFiles;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Guards the output-identity contract: the reconciler derives content replacement
 * from the recorded FileReplacement (never a task-declared path), applies declared
 * Move/Trash/Add outputs, and marks contract violations as errored so a broken task
 * fails loudly instead of silently no-oping downstream.
 */
#[AllowMockObjectsWithoutExpectations]
final class OutputFileReconcilerTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use UnreadableMediaFiles;

    /** @var ProcessedFileLineageService&MockObject */ private ProcessedFileLineageService $lineage;
    /** @var MediaFileRepository&MockObject */ private MediaFileRepository $mediaFileRepository;
    /** @var MediaFileLifecycleRepository&MockObject */ private MediaFileLifecycleRepository $mediaFileLifecycleRepository;
    /** @var LiveFileRegistrar&MockObject */ private LiveFileRegistrar $liveFileRegistrar;
    /** @var list<array{old: int, new: int, old_name: string, new_name: string}> */
    private array $releaseCarryOvers = [];

    private bool $releaseCarryFails = false;

    /** @var list<array{int, bool}> the replaced files whose regenerable data went, and whether their facts were carried */
    private array $purgedReplaced = [];

    /** The title path every output resolves to. Empty means outside every library. */
    private string $titlePath = '/library/Show';

    /** @var array<int, int> The new rows whose stored MediaInfo followed the moved file, by the old row. */
    private array $mediaInfoFollows = [];

    /** @var list<array{string, int, int}> The order in which the MediaInfo of an old row followed and its data went. */
    private array $mediaInfoSteps = [];

    /** The reconciler's own logger. */
    private ?LoggerInterface $logger = null;

    /** @var list<array{oldPath: string, newPath: string}> The renames the `.plexmatch` upkeep was told of. */
    private array $renames = [];

    private function upkeep(): PlexmatchUpkeep
    {
        $upkeep = self::createStub(PlexmatchUpkeep::class);
        $upkeep->method('afterMoves')->willReturnCallback(function (array $moves): void {
            /** @var list<array{oldPath: string, newPath: string}> $moves */
            $this->renames = $moves;
        });

        return $upkeep;
    }

    private function reconciler(?MediaFileRepository $mediaFileRepository = null, ?KeptFileRecords $fileRecords = null): OutputFileReconciler
    {
        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $titlePathResolver->method('getTitlePath')->willReturn($this->titlePath);

        $mediaManagerSatelliteRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaManagerSatelliteRepository->method('carryOverFile')->willReturn(Result::successWithInt(0));

        $regenerableCleaner = self::createStub(RegenerableFileDataCleaner::class);
        $regenerableCleaner->method('purgeByMediaFileIds')->willReturn(Result::success());
        $regenerableCleaner->method('purgeReplaced')->willReturnCallback(function (int $oldId, bool $factsCarried): Result {
            $this->purgedReplaced[] = [$oldId, $factsCarried];
            $this->mediaInfoSteps[] = ['purged', $oldId, 0];

            return Result::success();
        });

        $mediaInfo = self::createStub(MediaInfoService::class);
        $mediaInfo->method('followMovedFile')->willReturnCallback(function (int $oldId, int $newId): bool {
            $this->mediaInfoSteps[] = ['asked', $oldId, $newId];

            return ($this->mediaInfoFollows[$oldId] ?? null) === $newId;
        });

        $releaseRepository = $this->createMock(MediaFileReleaseRepository::class);
        $releaseRepository->method('carryOverAndMerge')->willReturnCallback(
            function (int $oldId, int $newId, string $oldName, string $newName): Result {
                $this->releaseCarryOvers[] = [
                    'old' => $oldId,
                    'new' => $newId,
                    'old_name' => $oldName,
                    'new_name' => $newName,
                ];

                return $this->releaseCarryFails ? Result::databaseFailure('carry refused') : Result::successWithInt(1);
            },
        );

        return new OutputFileReconciler(
            $this->lineage,
            $mediaFileRepository ?? $this->mediaFileRepository,
            $this->mediaFileLifecycleRepository,
            $this->liveFileRegistrar,
            $regenerableCleaner,
            $mediaInfo,
            $titlePathResolver,
            $mediaManagerSatelliteRepository,
            new ResultHandler(self::createStub(LoggerInterface::class)),
            $this->logger ?? self::createStub(LoggerInterface::class),
            $this->upkeep(),
            $releaseRepository,
            fileRecords: $fileRecords,
        );
    }

    protected function setUp(): void
    {
        $this->lineage = $this->createMock(ProcessedFileLineageService::class);
        $this->mediaFileRepository = $this->createMock(MediaFileRepository::class);
        $this->mediaFileLifecycleRepository = $this->createMock(MediaFileLifecycleRepository::class);
        $this->liveFileRegistrar = $this->createMock(LiveFileRegistrar::class);
    }

    private function item(string $originalPath): TaskRunFile
    {
        $item = new TaskRunFile($originalPath);
        $item->setItemDataValue('__originalPath', $originalPath);
        return $item;
    }

    private function outcomeOf(BatchContext $ctx, TaskRunFile $item): ProcessOutcome
    {
        $outcome = $ctx->getOutcome($item);
        self::assertNotNull($outcome);
        return $outcome;
    }

    public function testRecordedReplacementDrivesLineageFromInstalledPath(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $original = '/library/Show/Episode - [WEBDL-1080p].mkv';
        $installed = '/library/Show/Episode - [WEBDL-1080p] [CMv1].mkv';

        $item = $this->item($original);
        $seed = $item->recordReplacement(FileReplacement::make($original, $installed, '/trash/Episode.mkv'));
        self::assertTrue($seed->isSuccess());

        $outcome = (new ProcessOutcomeBuilder())->markChanged()->markNeedsUpdate()->build();
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, $outcome);

        $this->lineage->expects($this->once())
            ->method('recordProcessedReplacement')
            ->with($original, $installed, 'processed', 'processor')
            ->willReturn(Result::successWithArray(['old_media_file_id' => 10, 'new_media_file_id' => 20]));

        $runHistoryIds = [spl_object_id($item) => ['inputId' => 10, 'outputId' => null]];
        $repopulate = $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds);

        self::assertSame([20], $repopulate);
        self::assertSame(['inputId' => 10, 'outputId' => 20], $runHistoryIds[spl_object_id($item)]);
        // The item's outcome is untouched (still a success), NOT errored.
        self::assertTrue($this->outcomeOf($ctx, $item)->isEvaluated());
    }

    /** A joined part's row ends as joined, with where its bytes went, so it can be restored. */
    /** The old row's facts are purged only once the new row has them, and the batch goes on either way. */
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testTheOldRowsFactsStayWhenTheyCouldNotBeCarried(bool $fails): void
    {
        $this->releaseCarryFails = $fails;
        $original = '/library/Show/Episode.mkv';
        $item = $this->item($original);
        self::assertTrue($item->recordReplacement(FileReplacement::make($original, '/library/Show/Episode [CMv1].mkv', null))->isSuccess());
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()->build());
        $this->lineage->method('recordProcessedReplacement')
            ->willReturn(Result::successWithArray(['old_media_file_id' => 10, 'new_media_file_id' => 20]));
        $runHistoryIds = [spl_object_id($item) => ['inputId' => 10, 'outputId' => null]];

        self::assertSame([20], $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds));

        self::assertSame([[10, !$fails]], $this->purgedReplaced);
        self::assertTrue($this->outcomeOf($ctx, $item)->isEvaluated());
    }

    public function testTrashJoinedRecordsTheReasonAndTheTrashPath(): void
    {
        $original = '/library/Movie/Movie - cd1.avi';
        $part = '/library/Movie/Movie - cd2.avi';
        $item = $this->item($original);
        $item->recordReplacement(FileReplacement::make($original, '/library/Movie/Movie.mkv', '/trash/Movie - cd1.avi'))
            ->log(new ResultHandler(self::createStub(LoggerInterface::class)));
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()
            ->withOutput(new OutputFile($part, OutputKind::TrashJoined, trashPath: '/trash/Movie - cd2.avi'))
            ->build());
        $this->lineage->method('recordProcessedReplacement')
            ->willReturn(Result::successWithArray(['old_media_file_id' => 10, 'new_media_file_id' => 20]));
        $this->mediaFileRepository->expects($this->once())->method('findMediaFileIdentityByPath')->with($part)->willReturn(FileRowLookup::found(['id' => 30, 'media_item_id' => 5]));
        $this->mediaFileLifecycleRepository->expects($this->once())
            ->method('softDeleteFile')->with(30, $this->anything(), 'joined', '/trash/Movie - cd2.avi')->willReturn(Result::successWithInt(1));

        $runHistoryIds = [spl_object_id($item) => ['inputId' => 10, 'outputId' => null]];
        $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds);

        self::assertTrue($this->outcomeOf($ctx, $item)->isEvaluated());
    }

    public function testTrashConsumedSoftDeletesAuxiliaryFileAlongsideReplacement(): void
    {
        $original = '/library/Show/Episode.mkv';
        $installed = '/library/Show/Episode [CMv1].mkv';
        $sidecar = '/library/Show/Episode.en.srt';

        $item = $this->item($original);
        $item->recordReplacement(FileReplacement::make($original, $installed, '/trash/Episode.mkv'))
            ->log(new ResultHandler(self::createStub(LoggerInterface::class)));

        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()->markNeedsUpdate()
            ->withOutput(new OutputFile($sidecar, OutputKind::TrashConsumed))
            ->build());

        $this->lineage->method('recordProcessedReplacement')
            ->willReturn(Result::successWithArray(['old_media_file_id' => 10, 'new_media_file_id' => 20]));

        // The consumed sidecar's row is resolved by path and soft-deleted. Alongside
        // the video's recorded replacement, with no contract error.
        $this->mediaFileRepository->expects($this->atLeastOnce())->method('findMediaFileIdentityByPath')
            ->with($sidecar)->willReturn(FileRowLookup::found(['id' => 30, 'media_item_id' => 5]));
        $this->mediaFileLifecycleRepository->expects($this->once())
            ->method('softDeleteFile')->with(30, $this->anything(), 'consumed')->willReturn(\App\Core\Models\Result::successWithInt(1));

        $runHistoryIds = [spl_object_id($item) => ['inputId' => 10, 'outputId' => null]];
        $repopulate = $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds);

        self::assertSame([20], $repopulate);
        self::assertTrue($this->outcomeOf($ctx, $item)->isEvaluated()); // not errored
    }

    /**
     * A consumed file whose row the database did not answer about fails the item with the
     * database's words, because passing it as an untracked file would leave its row live in the
     * library with nothing said.
     */
    public function testAConsumedFileWhoseRowReadFailsFailsTheItem(): void
    {
        $item = $this->item('/library/Show/Episode.mkv');
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markEvaluated()
            ->withOutput(new OutputFile('/library/Show/Episode.en.srt', OutputKind::TrashConsumed))
            ->build());
        $this->mediaFileLifecycleRepository->expects($this->never())->method('softDeleteFile');

        $runHistoryIds = [];
        $this->reconciler($this->unreadableMediaFiles($this->createTemporaryDirectory('reconciler-consumed-unread')))->reconcile([$item], $ctx, $runHistoryIds);

        $outcome = $this->outcomeOf($ctx, $item);
        self::assertSame(
            [true, 'The database did not answer about the file Episode.en.srt, so Tabularr still lists it where it was.'],
            [$outcome->isFailed(), $outcome->report?->summary],
        );
    }

    /**
     * A sidecar the rename took along whose row the database did not answer about fails the
     * item, because passing it as untracked would leave its row at the path the file left.
     */
    public function testAnAuxiliaryMoveWhoseRowReadFailsFailsTheItem(): void
    {
        $dir = $this->createTemporaryDirectory('reconciler-auxiliary-unread');
        file_put_contents($dir . '/Film.en.srt', 'x');
        $item = $this->item('/library/Show/Movie.mkv');
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markEvaluated()
            ->withOutput(new OutputFile($dir . '/Film.en.srt', OutputKind::MoveAuxiliary, '/library/Show/Movie.en.srt'))
            ->build());
        $this->lineage->expects($this->never())->method('recordFileMoved');

        $runHistoryIds = [];
        $this->reconciler($this->unreadableMediaFiles($this->createTemporaryDirectory('reconciler-auxiliary-db')))->reconcile([$item], $ctx, $runHistoryIds);

        $outcome = $this->outcomeOf($ctx, $item);
        self::assertSame(
            [true, 'The database did not answer about the file Movie.en.srt, so Tabularr still lists it where it was.'],
            [$outcome->isFailed(), $outcome->report?->summary],
        );
    }

    /**
     * A consumed file the library does not list has no row to keep its trash path, so the item
     * records the copy, and the run says where every file it moved went. A listed one is recorded
     * on its own row alone, so one copy never has two records.
     */
    public function testAConsumedFileTheLibraryDoesNotListIsRecordedOnTheItem(): void
    {
        $listed = '/library/Show/Episode.en.srt';
        $unlisted = '/library/Show/Episode.fr.srt';
        $item = $this->item('/library/Show/Episode.mkv');
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markEvaluated()
            ->withOutput(new OutputFile($listed, OutputKind::TrashConsumed, trashPath: '/trash/Episode.en.srt.trashed'))
            ->withOutput(new OutputFile($unlisted, OutputKind::TrashConsumed, trashPath: '/trash/Episode.fr.srt.trashed'))
            ->build());
        $this->mediaFileRepository->method('findMediaFileIdentityByPath')
            ->willReturnCallback(FileRowLookup::answering(static fn(string $path): ?array => $path === $listed ? ['id' => 30, 'media_item_id' => 5] : null));
        $this->mediaFileLifecycleRepository->expects($this->once())->method('softDeleteFile')
            ->with(30, $this->anything(), 'consumed', '/trash/Episode.en.srt.trashed')->willReturn(Result::successWithInt(1));

        $runHistoryIds = [];
        $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds);

        self::assertSame([[
            'role' => 'trashed', 'filename' => '/trash/Episode.fr.srt.trashed', 'track' => null, 'original_path' => $unlisted, 'track_info' => null,
        ]], $item->getItemDataValue('__trash_files'));
    }

    public function testTrashConsumedUntrackedPathIsNoOp(): void
    {
        $item = $this->item('/library/Show/Episode.mkv');
        $ctx = new BatchContext([$item]);
        // No replacement, no changed flag. Just a TrashConsumed for an untracked file.
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markEvaluated()
            ->withOutput(new OutputFile('/library/Show/Episode.en.srt', OutputKind::TrashConsumed))
            ->build());

        $this->mediaFileRepository->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileLifecycleRepository->expects($this->never())->method('softDeleteFile');

        $runHistoryIds = [];
        $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds);

        self::assertTrue($this->outcomeOf($ctx, $item)->isEvaluated()); // no contract error
    }

    public function testRecordedReplacementForwardsFrozenInputIdToLineage(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $original = '/library/Show/Episode - [WEBDL-1080p].mkv';
        $installed = '/library/Show/Episode - [WEBDL-1080p] [CMv1].mkv';

        $item = $this->item($original);
        $item->recordReplacement(FileReplacement::make($original, $installed, '/trash/Episode.mkv'))
            ->log(new ResultHandler(self::createStub(LoggerInterface::class)));

        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()->build());

        // The frozen pre-batch input id (10) must be threaded through to the lineage
        // service so the old row is resolved by durable id, not an exact path match.
        $this->lineage->expects($this->once())
            ->method('recordProcessedReplacement')
            ->with($original, $installed, 'processed', 'processor', null, 10)
            ->willReturn(Result::successWithArray(['old_media_file_id' => 10, 'new_media_file_id' => 20]));

        $runHistoryIds = [spl_object_id($item) => ['inputId' => 10, 'outputId' => null]];
        $repopulate = $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds);

        self::assertSame([20], $repopulate);
        self::assertFalse($this->outcomeOf($ctx, $item)->isFailed());
    }

    public function testRecordedReplacementWithFailedLineageWriteIsErrored(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $original = '/library/Show/Episode.mkv';
        $installed = '/library/Show/Episode [CMv1].mkv';

        $item = $this->item($original);
        $item->recordReplacement(FileReplacement::make($original, $installed, null))
            ->log(new ResultHandler(self::createStub(LoggerInterface::class)));

        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()->build());

        // The install landed on disk but the lineage write failed. This must be a
        // loud contract error, not a phantom clean success.
        $this->lineage->expects($this->once())
            ->method('recordProcessedReplacement')
            ->willReturn(Result::databaseFailure('source path not tracked'));

        $runHistoryIds = [spl_object_id($item) => ['inputId' => 10, 'outputId' => null]];
        $repopulate = $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds);

        self::assertSame([], $repopulate);
        self::assertTrue($this->outcomeOf($ctx, $item)->isFailed());
        self::assertFalse($this->outcomeOf($ctx, $item)->isEvaluated());
        // The run-history output id was never set. No phantom lineage.
        self::assertSame(['inputId' => 10, 'outputId' => null], $runHistoryIds[spl_object_id($item)]);
    }

    public function testChangedItemWithNoReplacementAndNoOutputIsErrored(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $item = $this->item('/library/Show/Episode.mkv');
        // Marked changed but recorded no replacement and declared no output. The
        // exact silent-failure shape the contract now catches.
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()->build());

        $this->lineage->expects($this->never())->method('recordProcessedReplacement');

        $runHistoryIds = [];
        $repopulate = $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds);

        self::assertSame([], $repopulate);
        self::assertTrue($this->outcomeOf($ctx, $item)->isFailed());
        self::assertFalse($this->outcomeOf($ctx, $item)->isEvaluated());
    }

    /**
 * A copy to a destination outside every library is evidence, and creates no row.
 *
 * A lab finding, cell 17. `copy-files` to `/var/lib/xfer-dest` verified 2.13 GB and
 * the job still ended `completed_with_errors` on "reported a changed file but
 * recorded no replacement, declared no output and carried no metadata change". The
 * copy was right and the declaration was missing: there is no library row to create
 * for a path no library owns, and a bare `changed` is the shape the contract refuses.
 * The task declares AddUntracked now, which the reconciler counts and does not act on.
 */
    public function testAnUntrackedOutputIsEvidenceAndCreatesNoRow(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $item = $this->item('/library/Show/Episode.mkv');
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())
            ->markChanged()
            ->withOutput(new OutputFile(
                '/var/lib/xfer-dest/Episode.mkv',
                OutputKind::AddUntracked,
            ))
            ->build());

        $this->lineage->expects($this->never())->method('recordProcessedReplacement');

        $runHistoryIds = [];
        $repopulate = $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds);

        self::assertSame([], $repopulate, 'nothing to repopulate: no row was created');
        self::assertFalse(
            $this->outcomeOf($ctx, $item)->isFailed(),
            'a verified copy outside every library is not a contract violation',
        );
    }

    public function testMetadataChangedItemIsNotErrored(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $item = $this->item('/library/Show/Episode.mkv');
        // A Servarr tag changed the record ABOUT the file, not the file: `changed`
        // with metadata facts as its evidence, and nothing for the reconciler to
        // transition. Demanding file evidence here errored every tagged file.
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())
            ->recordMetadataChange(MetadataChangeFact::mediaManagerTagAdded('-rawr'))
            ->recordMetadataChange(MetadataChangeFact::mediaManagerTagAdded('amzn'))
            ->build());

        $this->lineage->expects($this->never())->method('recordProcessedReplacement');

        $runHistoryIds = [spl_object_id($item) => ['inputId' => 10, 'outputId' => null]];
        $facts = [];
        $repopulate = $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds, $facts);

        self::assertSame([], $repopulate);
        self::assertTrue($this->outcomeOf($ctx, $item)->isEvaluated());
        self::assertFalse($this->outcomeOf($ctx, $item)->isFailed());
        // Nothing about the file's identity moved, so there is no row mutation to
        // publish and no lineage to record.
        self::assertSame([], $facts);
        self::assertSame(['inputId' => 10, 'outputId' => null], $runHistoryIds[spl_object_id($item)]);
    }

    public function testMetadataFactDoesNotExcuseAMissingLineageWriteOnARecordedReplacement(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        // Metadata evidence must not paper over FILE evidence that failed to record:
        // the install happened, the lineage write did not, and that is still an error.
        $original = '/library/Show/Episode.mkv';
        $item = $this->item($original);
        $item->recordReplacement(FileReplacement::make($original, '/library/Show/Episode [CMv1].mkv', null))
            ->log(new ResultHandler(self::createStub(LoggerInterface::class)));

        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())
            ->recordMetadataChange(MetadataChangeFact::mediaManagerFieldUpdated('language'))
            ->build());

        $this->lineage->expects($this->once())
            ->method('recordProcessedReplacement')
            ->willReturn(Result::databaseFailure('source path not tracked'));

        $runHistoryIds = [spl_object_id($item) => ['inputId' => 10, 'outputId' => null]];
        $repopulate = $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds);

        self::assertSame([], $repopulate);
        self::assertTrue($this->outcomeOf($ctx, $item)->isFailed());
    }

    public function testReplacementPlusDeclaredFateOutputIsErrored(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $item = $this->item('/library/Show/Episode.mkv');
        $item->recordReplacement(FileReplacement::make('/library/Show/Episode.mkv', '/library/Show/Episode [CMv1].mkv', null))
            ->log(new ResultHandler(self::createStub(LoggerInterface::class)));

        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())
            ->markChanged()
            ->withOutput(new OutputFile('/library/Show/Episode [CMv1].mkv', OutputKind::Move))
            ->build());

        $this->lineage->expects($this->never())->method('recordProcessedReplacement');
        $this->lineage->expects($this->never())->method('recordFileMoved');

        $runHistoryIds = [];
        $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds);

        self::assertTrue($this->outcomeOf($ctx, $item)->isFailed());
    }

    public function testDeclaredMoveToDeadPathIsErrored(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $item = $this->item('/library/Show/Episode.mkv');
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())
            ->markEvaluated()
            ->withOutput(new OutputFile('/nonexistent/does-not-exist.mkv', OutputKind::Move))
            ->build());

        $this->lineage->expects($this->never())->method('recordFileMoved');

        $runHistoryIds = [];
        $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds);

        self::assertTrue($this->outcomeOf($ctx, $item)->isFailed());
    }


    /** @return iterable<string, array{string}> */
    public static function presentOutputContents(): iterable
    {
        yield 'empty output' => [''];
        yield 'smaller output' => ['x'];
        yield 'output already in place' => ['installed media'];
    }

    public function testAMovedFileAndARenamingInstallReachThePlexmatchUpkeep(): void
    {
        $path = $this->createTemporaryDirectory('reconciler-move') . '/New.mkv';
        file_put_contents($path, 'x');
        $item = $this->item('/library/Show/Old.mkv');
        $item->setDbIdentityResolver(static fn(): array => ['media_file_id' => 5]);
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()->withOutput(new OutputFile($path, OutputKind::Move, plexPlaces: [$path => '1:3']))->build());
        $this->lineage->method('recordFileMoved')->willReturn(Result::successWithArray(['old_media_file_id' => 5, 'new_media_file_id' => 6, 'moved_episodes' => null]));
        $history = [];
        $this->reconciler()->reconcile([$item], $ctx, $history);
        self::assertSame([['oldPath' => '/library/Show/Old.mkv', 'newPath' => $path, 'places' => [$path => '1:3']]], $this->renames);

        $installed = $this->item('/library/Show/Episode.mp4');
        $installed->recordReplacement(FileReplacement::make('/library/Show/Episode.mp4', '/library/Show/Episode.mkv', null))->log(new ResultHandler(self::createStub(LoggerInterface::class)));
        $ctx = new BatchContext([$installed]);
        $ctx->setOutcome($installed, (new ProcessOutcomeBuilder())->markChanged()->build());
        $this->lineage->method('recordProcessedReplacement')->willReturn(Result::successWithArray(['old_media_file_id' => 7, 'new_media_file_id' => 8]));
        $this->reconciler()->reconcile([$installed], $ctx, $history);
        self::assertSame([['oldPath' => '/library/Show/Episode.mp4', 'newPath' => '/library/Show/Episode.mkv']], $this->renames);
    }

    #[DataProvider('presentOutputContents')]
    public function testMoveReconciliationUsesIdentityRatherThanOutputSize(string $contents): void
    {
        $path = $this->createTemporaryDirectory('reconciler-size') . '/Episode.mkv';
        file_put_contents($path, $contents);
        $item = $this->item('/library/Show/Episode.mkv');
        $item->setDbIdentityResolver(static fn(): array => ['media_file_id' => 5]);
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()->withOutput(
            new OutputFile($path, OutputKind::Move),
        )->build());
        $this->lineage->expects(self::once())->method('recordFileMoved')->with(5, $path, false)
            ->willReturn(Result::successWithArray(['old_media_file_id' => 5, 'new_media_file_id' => 6, 'moved_episodes' => null]));
        $history = [];
        $facts = [];
        $repopulate = $this->reconciler()->reconcile([$item], $ctx, $history, $facts);
        self::assertSame(
            [[6], ['inputId' => 5, 'outputId' => 6], MediaMutationKind::Moved, false],
            [$repopulate, $history[spl_object_id($item)], $facts[0]->kind, $ctx->getOutcome($item)?->isFailed()],
        );
    }

    public function testAMoveWithoutAnInputIdentityIsAContractFailure(): void
    {
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $path = $this->createTemporaryDirectory('reconciler-no-id') . '/Episode.mkv';
        file_put_contents($path, 'output');
        $item = $this->item('/library/Show/Episode.mkv');
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()->withOutput(
            new OutputFile($path, OutputKind::Move),
        )->build());
        $this->lineage->expects(self::never())->method('recordFileMoved');
        $history = [];
        $facts = [];
        $repopulate = $this->reconciler()->reconcile([$item], $ctx, $history, $facts);
        self::assertSame([[], [], [], true], [$repopulate, $history, $facts, $ctx->getOutcome($item)?->isFailed()]);
    }

    /** The run that renamed the file ended before the library was told, and its undo put the file back. */
    /**
     * A move with no input identity whose destination the database did not answer about fails
     * the item with the database's words, rather than as a task that produced a file Tabularr
     * could not account for.
     */
    public function testAMoveWithoutAnIdentityWhoseDestinationReadFailsSaysTheDatabaseDidNotAnswer(): void
    {
        $path = $this->createTemporaryDirectory('reconciler-back-unread') . '/Episode.mkv';
        file_put_contents($path, 'output');
        $item = $this->item('/library/Show/Renamed.mkv');
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()->withOutput(
            new OutputFile($path, OutputKind::Move),
        )->build());
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::failed());
        $this->lineage->expects(self::never())->method('recordFileMoved');
        $history = [];
        $facts = [];

        $this->reconciler()->reconcile([$item], $ctx, $history, $facts);

        self::assertSame(
            [true, 'The database did not answer about the file Episode.mkv, so Tabularr still lists it where it was.'],
            [$ctx->getOutcome($item)?->isFailed(), $ctx->getOutcome($item)?->report?->summary],
        );
    }

    public function testAFileMovedBackWhereTheLibraryHasItNeedsNoLineage(): void
    {
        $path = $this->createTemporaryDirectory('reconciler-back') . '/Episode.mkv';
        file_put_contents($path, 'output');
        $item = $this->item('/library/Show/Renamed.mkv');
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()->withOutput(
            new OutputFile($path, OutputKind::Move),
        )->build());
        $this->mediaFileRepository->expects($this->atLeastOnce())->method('findLiveFileByPath')->with($path)->willReturn(FileRowLookup::found(['id' => 30]));
        $this->lineage->expects(self::never())->method('recordFileMoved');
        $history = [];
        $facts = [];

        $this->reconciler()->reconcile([$item], $ctx, $history, $facts);

        self::assertFalse($ctx->getOutcome($item)?->isFailed());
    }

    public function testAMoveLineageFailureMarksTheItemFailed(): void
    {
        $path = $this->createTemporaryDirectory('move-lineage-probe') . '/Episode.mkv';
        file_put_contents($path, 'output');
        $item = $this->item('/library/Show/Episode.mkv');
        $item->setDbIdentityResolver(static fn(): array => ['media_file_id' => 5]);
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()->withOutput(
            new OutputFile($path, OutputKind::Move),
        )->build());
        $this->lineage->expects(self::once())->method('recordFileMoved')->with(5, $path, false)
            ->willReturn(Result::databaseFailure('Lineage write failed.'));
        $history = [];
        $facts = [];
        $repopulate = $this->reconciler()->reconcile([$item], $ctx, $history, $facts);
        $outcome = $this->outcomeOf($ctx, $item);

        self::assertTrue($outcome->isFailed());
        self::assertFalse($outcome->changed);
        self::assertSame(
            'The task produced a file Tabularr could not account for: Lineage write failed.',
            $outcome->report?->summary,
        );
        self::assertSame([], $repopulate);
        self::assertSame([], $history);
        self::assertSame([], $facts);
        self::assertSame([], $this->releaseCarryOvers);
    }

    /**
     * A file moved out of every library, as the Undo of an import takes a file back to the folder it
     * was dropped from, leaves the library: its record goes as moved, and no record is made at a path
     * no library holds.
     */
    public function testAFileMovedOutOfEveryLibraryLeavesTheLibrary(): void
    {
        $this->titlePath = '';
        $moved = $this->createTemporaryDirectory('reconciler-out') . '/Film.mkv';
        file_put_contents($moved, 'x');
        $item = $this->item('/library/Film/Film.mkv');
        $item->setDbIdentityResolver(static fn(): array => ['media_file_id' => 5, 'media_item_id' => 1]);
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()->withOutput(new OutputFile($moved, OutputKind::Move))->build());
        $this->lineage->expects(self::never())->method('recordFileMoved');
        $this->mediaFileLifecycleRepository->expects(self::once())->method('softDeleteFile')
            ->with(5, self::anything(), \App\Library\Files\DeleteReason::MOVED)
            ->willReturn(Result::successWithInt(1));
        $history = [];

        $repopulate = $this->reconciler()->reconcile([$item], $ctx, $history);

        self::assertFalse($this->outcomeOf($ctx, $item)->isFailed());
        self::assertSame([], $repopulate);
    }

    public function testDeclaredMoveToLivePathRecordsLineage(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $moved = $this->createTemporaryDirectory('reconciler-move') . '/reconciler-move.mkv';
        file_put_contents($moved, 'x');

        try {
            $item = $this->item('/library/Show/Episode.mkv');
            $item->setDbIdentityResolver(fn(): array => ['media_file_id' => 5, 'media_item_id' => 1]);

            $ctx = new BatchContext([$item]);
            $ctx->setOutcome($item, (new ProcessOutcomeBuilder())
                ->markEvaluated()
                ->withOutput(new OutputFile($moved, OutputKind::Move))
                ->build());

            $this->lineage->expects($this->once())
                ->method('recordFileMoved')
                ->with(5, $moved)
                ->willReturn(Result::successWithArray(['old_media_file_id' => 5, 'new_media_file_id' => 6, 'moved_episodes' => null]));

            $runHistoryIds = [spl_object_id($item) => ['inputId' => 5, 'outputId' => null]];
            $repopulate = $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds);

            self::assertSame([6], $repopulate);
            self::assertFalse($this->outcomeOf($ctx, $item)->isFailed());
        } finally {
            @unlink($moved);
        }
    }

    public function testIndependentAddResolvesOwnIdentityViaRegistrar(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        // Split-multi-episode shape: the source is archived (Trash) and each new
        // episode file is declared AddIndependent, so it must resolve its OWN
        // per-episode media_item via the registrar. Never inherit the source's item.
        $epOne = $this->createTemporaryDirectory('reconciler-indep') . '/reconciler-indep.mkv';
        $epTwo = $this->createTemporaryDirectory('reconciler-indep') . '/reconciler-indep.mkv';
        file_put_contents($epOne, 'x');
        file_put_contents($epTwo, 'y');

        try {
            $item = $this->item('/library/Show/S01E01E02.mkv');
            $ctx = new BatchContext([$item]);
            $ctx->setOutcome($item, (new ProcessOutcomeBuilder())
                ->markEvaluated()
                ->withOutput(new OutputFile($epOne, OutputKind::AddIndependent))
                ->withOutput(new OutputFile($epTwo, OutputKind::AddIndependent))
                ->build());

            // Registrar resolves each path to its own distinct media_file_id.
            $this->liveFileRegistrar->expects($this->exactly(2))
                ->method('register')
                ->willReturnCallback(function (string $path) use ($epOne): array {
                    return ['media_file_id' => $path === $epOne ? 101 : 102];
                });

            // The sidecar path (inherit source item) must NOT be taken for AddIndependent.
            $this->lineage->expects($this->never())->method('recordAddedFile');

            $runHistoryIds = [];
            $repopulate = $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds);

            self::assertSame([101, 102], $repopulate);
            self::assertFalse($this->outcomeOf($ctx, $item)->isFailed());
        } finally {
            @unlink($epOne);
            @unlink($epTwo);
        }
    }

    /**
     * An independent output outside every library gets no row. It is not registered, and it
     * is not reported as a failed registration, which would be a Warning and an Events row.
     */
    public function testAnIndependentOutputOutsideEveryLibraryIsNotRegistered(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $output = $this->createTemporaryDirectory('reconciler-outside') . '/episode.mkv';
        file_put_contents($output, 'x');
        $this->titlePath = '';
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');
        $this->logger = $logger;

        $item = $this->item('/library/Show/S01E01E02.mkv');
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())
            ->markEvaluated()
            ->withOutput(new OutputFile($output, OutputKind::AddIndependent))
            ->build());

        $this->liveFileRegistrar->expects($this->never())->method('register');

        $runHistoryIds = [];
        $repopulate = $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds);

        self::assertSame([], $repopulate);
        self::assertFalse($this->outcomeOf($ctx, $item)->isFailed());
    }

    public function testSidecarAddInheritsSourceItem(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        // OutputKind::Add (subtitle sidecar) keeps the existing behavior: register
        // against the SOURCE file's media_item via the lineage service.
        $sidecar = $this->createTemporaryDirectory('reconciler-add') . '/reconciler-add.srt';
        file_put_contents($sidecar, 'x');

        try {
            $item = $this->item('/library/Show/Episode.mkv');
            $item->setDbIdentityResolver(fn(): array => ['media_file_id' => 5, 'media_item_id' => 1]);

            $ctx = new BatchContext([$item]);
            $ctx->setOutcome($item, (new ProcessOutcomeBuilder())
                ->markEvaluated()
                ->withOutput(new OutputFile($sidecar, OutputKind::Add))
                ->build());

            $this->lineage->expects($this->once())
                ->method('recordAddedFile')
                ->with(5, $sidecar)
                ->willReturn(Result::successWithArray(['new_media_file_id' => 7]));
            $this->liveFileRegistrar->expects($this->never())->method('register');

            $runHistoryIds = [];
            $repopulate = $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds);

            self::assertSame([7], $repopulate);
            self::assertFalse($this->outcomeOf($ctx, $item)->isFailed());
        } finally {
            @unlink($sidecar);
        }
    }

    public function testCompletedNoOpItemIsIgnored(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $item = $this->item('/library/Show/Episode.mkv');
        $ctx = new BatchContext([$item]);
        // No-op: nothing changed, nothing declared. Must NOT be errored.
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markEvaluated()->build());

        $this->lineage->expects($this->never())->method('recordProcessedReplacement');

        $runHistoryIds = [];
        $repopulate = $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds);

        self::assertSame([], $repopulate);
        self::assertFalse($this->outcomeOf($ctx, $item)->isFailed());
        self::assertTrue($this->outcomeOf($ctx, $item)->isEvaluated());
    }


    // Mutation facts. The typed record the row-mutation layer maps


    public function testReplacementWithChangedPathEmitsRenamedFact(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $original = '/library/Show/Episode.mkv';
        $installed = '/library/Show/Episode [CMv1].mkv';

        $item = $this->item($original);
        $item->recordReplacement(FileReplacement::make($original, $installed, null))
            ->log(new ResultHandler(self::createStub(LoggerInterface::class)));
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()->build());

        $this->lineage->method('recordProcessedReplacement')
            ->willReturn(Result::successWithArray(['old_media_file_id' => 10, 'new_media_file_id' => 20]));

        $runHistoryIds = [spl_object_id($item) => ['inputId' => 10, 'outputId' => null]];
        $facts = [];
        $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds, $facts);

        self::assertCount(1, $facts);
        self::assertSame(MediaMutationKind::Renamed, $facts[0]->kind);
        self::assertSame(10, $facts[0]->sourceMediaFileId);
        self::assertSame([20], $facts[0]->newMediaFileIds);
        self::assertSame([
            [
                'old' => 10,
                'new' => 20,
                'old_name' => 'Episode.mkv',
                'new_name' => 'Episode [CMv1].mkv',
            ],
        ], $this->releaseCarryOvers);
    }

    /**
     * A file a task installed at another path, as Convert to MKV installs an MP4 and a version tag names a remuxed
     * file, keeps what Sonarr, Radarr, or Lidarr recorded for the file it replaced, and a file replaced at its own path
     * keeps its record anyway.
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['/library/Show/Episode.mkv', 1])]
    #[\PHPUnit\Framework\Attributes\TestWith(['/library/Show/Episode [CMv1].mp4', 1])]
    #[\PHPUnit\Framework\Attributes\TestWith(['/library/Show/Episode.mp4', 0])]
    public function testAFileInstalledUnderAnotherPathHasTheRecordOfTheFileItReplacedKept(string $installed, int $kept): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(Result::successWithInt(0));
        $original = '/library/Show/Episode.mp4';
        $item = $this->item($original);
        $item->recordReplacement(FileReplacement::make($original, $installed, null))
            ->log(new ResultHandler(self::createStub(LoggerInterface::class)));
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()->build());
        $this->lineage->method('recordProcessedReplacement')
            ->willReturn(Result::successWithArray(['old_media_file_id' => 10, 'new_media_file_id' => 20]));
        $records = $this->createMock(KeptFileRecords::class);
        $records->expects($this->exactly($kept))->method('keepReplaced')->with($original, $installed)->willReturn(Result::success());

        $runHistoryIds = [spl_object_id($item) => ['inputId' => 10, 'outputId' => null]];
        $this->reconciler(fileRecords: $records)->reconcile([$item], $ctx, $runHistoryIds);
    }

    /**
     * A joined file is to have the record of whichever part the media manager lists, so the reconciler names the
     * later parts in their order with the first, a joined file at the first part's own path included. A file that
     * a mux took in is no part, so it is left out.
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['/library/Movie/Movie.mkv'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['/library/Movie/Movie - cd1.avi'])]
    public function testAJoinedFileNamesEveryPartForTheRecordItKeeps(string $joined): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(Result::successWithInt(1));
        $this->mediaFileRepository->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(['id' => 30, 'media_item_id' => 5]));
        $original = '/library/Movie/Movie - cd1.avi';
        $item = $this->item($original);
        $item->recordReplacement(FileReplacement::make($original, $joined, '/trash/Movie - cd1.avi'))
            ->log(new ResultHandler(self::createStub(LoggerInterface::class)));
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()
            ->withOutput(new OutputFile('/library/Movie/Movie - cd2.avi', OutputKind::TrashJoined, trashPath: '/trash/Movie - cd2.avi'))
            ->withOutput(new OutputFile('/library/Movie/Movie - cd3.avi', OutputKind::TrashJoined, trashPath: '/trash/Movie - cd3.avi'))
            ->withOutput(new OutputFile('/library/Movie/Movie.en.srt', OutputKind::TrashConsumed))
            ->build());
        $this->lineage->method('recordProcessedReplacement')
            ->willReturn(Result::successWithArray(['old_media_file_id' => 10, 'new_media_file_id' => 20]));
        $records = $this->createMock(KeptFileRecords::class);
        $records->expects($this->once())->method('keepReplaced')
            ->with($original, $joined, ['/library/Movie/Movie - cd2.avi', '/library/Movie/Movie - cd3.avi'])->willReturn(Result::success());

        $runHistoryIds = [spl_object_id($item) => ['inputId' => 10, 'outputId' => null]];
        $this->reconciler(fileRecords: $records)->reconcile([$item], $ctx, $runHistoryIds);
    }

    public function testReplacementInPlaceEmitsContentReplacedFact(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $path = '/library/Show/Episode.mkv';

        $item = $this->item($path);
        // Installed path identical to the original. A pure in-place content rewrite.
        $item->recordReplacement(FileReplacement::make($path, $path, null))
            ->log(new ResultHandler(self::createStub(LoggerInterface::class)));
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()->build());

        $this->lineage->method('recordProcessedReplacement')
            ->willReturn(Result::successWithArray(['old_media_file_id' => 10, 'new_media_file_id' => 11]));

        $runHistoryIds = [spl_object_id($item) => ['inputId' => 10, 'outputId' => null]];
        $facts = [];
        $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds, $facts);

        self::assertCount(1, $facts);
        self::assertSame(MediaMutationKind::ContentReplaced, $facts[0]->kind);
        self::assertSame(10, $facts[0]->sourceMediaFileId);
        self::assertSame([11], $facts[0]->newMediaFileIds);
    }

    public function testDeclaredMoveEmitsMovedFact(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $moved = $this->createTemporaryDirectory('reconciler-move-fact') . '/reconciler-move-fact.mkv';
        file_put_contents($moved, 'x');

        try {
            $item = $this->item('/library/Show/Episode.mkv');
            $item->setDbIdentityResolver(fn(): array => ['media_file_id' => 5, 'media_item_id' => 1]);
            $ctx = new BatchContext([$item]);
            $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markEvaluated()
                ->withOutput(new OutputFile($moved, OutputKind::Move))->build());

            $this->lineage->method('recordFileMoved')
                ->willReturn(Result::successWithArray(['old_media_file_id' => 5, 'new_media_file_id' => 6, 'moved_episodes' => null]));

            $runHistoryIds = [spl_object_id($item) => ['inputId' => 5, 'outputId' => null]];
            $facts = [];
            $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds, $facts);

            self::assertCount(1, $facts);
            self::assertSame(MediaMutationKind::Moved, $facts[0]->kind);
            self::assertSame(5, $facts[0]->sourceMediaFileId);
            self::assertSame([6], $facts[0]->newMediaFileIds);
        } finally {
            @unlink($moved);
        }
    }

    /** A rename task's Move output that stays in the folder records a rename, sidecar included. */
    public function testADeclaredMoveInItsOwnFolderEmitsRenamedFacts(): void
    {
        $dir = $this->createTemporaryDirectory('reconciler-rename');
        file_put_contents($dir . '/Film.mkv', 'x');
        file_put_contents($dir . '/Film.en.srt', 'x');
        $item = $this->item($dir . '/Film [x].mkv');
        $item->setDbIdentityResolver(fn(): array => ['media_file_id' => 5, 'media_item_id' => 1]);
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()
            ->withOutput(new OutputFile($dir . '/Film.mkv', OutputKind::Move))
            ->withOutput(new OutputFile($dir . '/Film.en.srt', OutputKind::MoveAuxiliary, $dir . '/Film [x].en.srt'))
            ->build());
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(['media_file_id' => 8]));
        $this->lineage->method('recordFileMoved')->willReturnCallback(
            static fn(int $oldId, string $path, bool $purge): Result => Result::successWithArray(
                $oldId === 5 ? ['old_media_file_id' => 5, 'new_media_file_id' => 6, 'moved_episodes' => null] : ['old_media_file_id' => 8, 'new_media_file_id' => 9, 'moved_episodes' => null],
            ),
        );

        $runHistoryIds = [spl_object_id($item) => ['inputId' => 5, 'outputId' => null]];
        $facts = [];
        $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds, $facts);

        self::assertSame(
            [[MediaMutationKind::Renamed, 5, [6]], [MediaMutationKind::Renamed, 8, [9]]],
            array_map(static fn($fact) => [$fact->kind, $fact->sourceMediaFileId, $fact->newMediaFileIds], $facts),
        );
    }

    /** A tracked sidecar the rename took along keeps its identity, beside its video's own move. */
    public function testAnAuxiliaryMoveMovesTheSidecarsRow(): void
    {
        $dir = $this->createTemporaryDirectory('reconciler-auxiliary');
        file_put_contents($dir . '/Film.mkv', 'x');
        file_put_contents($dir . '/Film.en.srt', 'x');
        $item = $this->item('/library/Show/Movie.mkv');
        $item->setDbIdentityResolver(fn(): array => ['media_file_id' => 5, 'media_item_id' => 1]);
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()
            ->withOutput(new OutputFile($dir . '/Film.mkv', OutputKind::Move))
            ->withOutput(new OutputFile($dir . '/Film.en.srt', OutputKind::MoveAuxiliary, '/library/Show/Movie.en.srt'))
            ->build());
        $this->mediaFileRepository->expects(self::once())->method('findLiveFileByPath')
            ->with('/library/Show/Movie.en.srt')->willReturn(FileRowLookup::found(['media_file_id' => 8]));
        $this->lineage->expects(self::exactly(2))->method('recordFileMoved')->willReturnCallback(
            static fn(int $oldId, string $path, bool $purge): Result => Result::successWithArray(
                $oldId === 5 ? ['old_media_file_id' => 5, 'new_media_file_id' => 6, 'moved_episodes' => null] : ['old_media_file_id' => 8, 'new_media_file_id' => 9, 'moved_episodes' => null],
            ),
        );

        $runHistoryIds = [spl_object_id($item) => ['inputId' => 5, 'outputId' => null]];
        $facts = [];
        $repopulate = $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds, $facts);

        self::assertSame([6, 9], $repopulate);
        self::assertSame([MediaMutationKind::Moved, MediaMutationKind::Moved], array_map(static fn($fact) => $fact->kind, $facts));
        self::assertSame(8, $facts[1]->sourceMediaFileId);
        self::assertSame([9], $facts[1]->newMediaFileIds);
        self::assertFalse($this->outcomeOf($ctx, $item)->isFailed());
    }

    /** Two files that traded names each keep their own row, the subtitle beside each included. */
    public function testFilesThatTradedNamesEachKeepTheirOwnRow(): void
    {
        $dir = $this->createTemporaryDirectory('reconciler-traded');
        foreach (['A.mkv', 'B.mkv', 'A.srt', 'B.srt'] as $name) {
            file_put_contents($dir . '/' . $name, $name);
        }
        // The rows by path, which a lookup answers from as the library would, the newest first.
        $rows = [$dir . '/A.mkv' => [1], $dir . '/B.mkv' => [2], $dir . '/A.srt' => [3], $dir . '/B.srt' => [4]];
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturnCallback(
            static function (string $path) use (&$rows): Result {
                return ($rows[$path] ?? []) === [] ? FileRowLookup::found(null) : FileRowLookup::found(['media_file_id' => $rows[$path][0]]);
            },
        );
        $moved = [];
        $this->lineage->method('recordFileMoved')->willReturnCallback(static function (int $oldId, string $path) use (&$rows, &$moved): Result {
            $rows = array_map(static fn(array $ids): array => array_values(array_diff($ids, [$oldId])), $rows);
            $rows[$path] = [$oldId + 10, ...$rows[$path] ?? []];
            $moved[$oldId] = basename($path);

            return Result::successWithArray(['old_media_file_id' => $oldId, 'new_media_file_id' => $oldId + 10, 'moved_episodes' => null]);
        });
        $items = [];
        foreach ([['A', 'B'], ['B', 'A']] as [$from, $to]) {
            $item = $this->item($dir . '/' . $from . '.mkv');
            $item->setDbIdentityResolver(static function () use (&$rows, $dir, $from): array {
                return ['media_file_id' => $rows[$dir . '/' . $from . '.mkv'][0]];
            });
            $items[] = $item;
        }
        $ctx = new BatchContext($items);
        foreach ([['A', 'B'], ['B', 'A']] as $index => [$from, $to]) {
            $ctx->setOutcome($items[$index], (new ProcessOutcomeBuilder())->markChanged()
                ->withOutput(new OutputFile($dir . '/' . $to . '.mkv', OutputKind::Move))
                ->withOutput(new OutputFile($dir . '/' . $to . '.srt', OutputKind::MoveAuxiliary, $dir . '/' . $from . '.srt'))
                ->build());
        }

        $runHistoryIds = [];
        $this->reconciler()->reconcile($items, $ctx, $runHistoryIds);

        ksort($moved);
        self::assertSame([1 => 'B.mkv', 2 => 'A.mkv', 3 => 'B.srt', 4 => 'A.srt'], $moved);
    }

    /**
     * A move changes no byte, so a moved file whose stored MediaInfo follows it is never read again,
     * and the sidecar that moved with it follows the same rule on its own.
     */
    public function testAMovedFileWhoseMediaInfoFollowsIsNotReadAgain(): void
    {
        $dir = $this->createTemporaryDirectory('reconciler-mediainfo');
        file_put_contents($dir . '/Film.mkv', 'x');
        file_put_contents($dir . '/Film.en.srt', 'x');
        $item = $this->item('/library/Show/Movie.mkv');
        $item->setDbIdentityResolver(fn(): array => ['media_file_id' => 5, 'media_item_id' => 1]);
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()
            ->withOutput(new OutputFile($dir . '/Film.mkv', OutputKind::Move))
            ->withOutput(new OutputFile($dir . '/Film.en.srt', OutputKind::MoveAuxiliary, '/library/Show/Movie.en.srt'))
            ->build());
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(['media_file_id' => 8]));
        $this->lineage->expects(self::exactly(2))->method('recordFileMoved')->willReturnCallback(
            static fn(int $oldId): Result => Result::successWithArray(['old_media_file_id' => $oldId, 'new_media_file_id' => $oldId + 1, 'moved_episodes' => null]),
        );
        $this->mediaInfoFollows = [5 => 6];
        $runHistoryIds = [spl_object_id($item) => ['inputId' => 5, 'outputId' => null]];

        self::assertSame([9], $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds), 'Only the sidecar, whose stored read did not follow, is read.');
        self::assertSame(
            [['asked', 5, 6], ['purged', 5, 0], ['asked', 8, 9], ['purged', 8, 0]],
            $this->mediaInfoSteps,
            'The stored read follows before the old row loses its data.',
        );
    }

    /** A tracked sidecar an install renamed keeps its identity, beside the video's recorded replacement. */
    public function testASidecarAnInstallRenamedMovesItsRow(): void
    {
        $dir = $this->createTemporaryDirectory('reconciler-install-sidecar');
        file_put_contents($dir . '/Episode [CMv1].en.srt', 'x');
        $item = $this->item('/library/Show/Episode.mkv');
        $item->recordReplacement(FileReplacement::make('/library/Show/Episode.mkv', $dir . '/Episode [CMv1].mkv', null, [
            new SidecarMove('/library/Show/Episode.en.srt', $dir . '/Episode [CMv1].en.srt'),
        ]))->log(new ResultHandler(self::createStub(LoggerInterface::class)));
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()->build());
        $this->lineage->method('recordProcessedReplacement')
            ->willReturn(Result::successWithArray(['old_media_file_id' => 10, 'new_media_file_id' => 20]));
        $this->mediaFileRepository->expects(self::once())->method('findLiveFileByPath')
            ->with('/library/Show/Episode.en.srt')->willReturn(FileRowLookup::found(['media_file_id' => 8]));
        $this->lineage->expects(self::once())->method('recordFileMoved')->with(8, $dir . '/Episode [CMv1].en.srt', false)
            ->willReturn(Result::successWithArray(['old_media_file_id' => 8, 'new_media_file_id' => 9, 'moved_episodes' => null]));

        $runHistoryIds = [spl_object_id($item) => ['inputId' => 10, 'outputId' => null]];
        $facts = [];
        $repopulate = $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds, $facts);

        self::assertSame([20, 9], $repopulate);
        self::assertSame([MediaMutationKind::Renamed, MediaMutationKind::Moved], array_map(static fn($fact) => $fact->kind, $facts));
        self::assertFalse($this->outcomeOf($ctx, $item)->isFailed());
    }

    /** An untracked sidecar moves no row and leaves the item unharmed. */
    public function testAnUntrackedAuxiliaryMoveIsNoOp(): void
    {
        $item = $this->item('/library/Show/Movie.mkv');
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markEvaluated()
            ->withOutput(new OutputFile('/library/Show/Film.nfo', OutputKind::MoveAuxiliary, '/library/Show/Movie.nfo'))
            ->build());
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->lineage->expects(self::never())->method('recordFileMoved');

        $runHistoryIds = [];
        $facts = [];
        $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds, $facts);

        self::assertSame([], $facts);
        self::assertTrue($this->outcomeOf($ctx, $item)->isEvaluated());
    }

    public function testTrashPlusIndependentAddsEmitsOneSplitFact(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        // Split-multi-episode shape: the source is archived (Trash) and each episode
        // is an independent add. Coalesced into ONE atomic split fact, never a
        // separate trash + N inserts.
        $epOne = $this->createTemporaryDirectory('reconciler-split') . '/reconciler-split.mkv';
        $epTwo = $this->createTemporaryDirectory('reconciler-split') . '/reconciler-split.mkv';
        file_put_contents($epOne, 'x');
        file_put_contents($epTwo, 'y');

        try {
            $item = $this->item('/library/Show/S01E01E02.mkv');
            $item->setDbIdentityResolver(fn(): array => ['media_file_id' => 55, 'media_item_id' => 1]);
            $ctx = new BatchContext([$item]);
            $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()
                ->withOutput(new OutputFile('/archive/S01E01E02.mkv', OutputKind::Trash))
                ->withOutput(new OutputFile($epOne, OutputKind::AddIndependent))
                ->withOutput(new OutputFile($epTwo, OutputKind::AddIndependent))
                ->build());

            $this->liveFileRegistrar->method('register')
                ->willReturnCallback(fn(string $path): array => ['media_file_id' => $path === $epOne ? 101 : 102]);

            $runHistoryIds = [spl_object_id($item) => ['inputId' => 55, 'outputId' => null]];
            $facts = [];
            $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds, $facts);

            self::assertCount(1, $facts);
            self::assertSame(MediaMutationKind::SplitIntoIndependent, $facts[0]->kind);
            self::assertSame(55, $facts[0]->sourceMediaFileId);
            self::assertSame([101, 102], $facts[0]->newMediaFileIds);
        } finally {
            @unlink($epOne);
            @unlink($epTwo);
        }
    }

    /**
     * A split's part subtitles name the subtitle they were cut from. They are no part of the
     * split, whose new rows are the episodes the video became, so each is an independent add
     * that names the subtitle, which the same item consumed.
     */
    public function testAPartSubtitleCutFromAnotherFileIsItsOwnFactAndNamesThatFile(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(1));
        $folder = $this->createTemporaryDirectory('reconciler-split-subtitle');
        $episode = $folder . '/Show S01E01.mkv';
        $subtitle = $folder . '/Show S01E01.en.srt';
        file_put_contents($episode, 'x');
        file_put_contents($subtitle, 'y');
        $original = '/library/Show/Show S01E01-E02.en.srt';

        $item = $this->item('/library/Show/Show S01E01-E02.mkv');
        $item->setDbIdentityResolver(fn(): array => ['media_file_id' => 55, 'media_item_id' => 1]);
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()
            ->withOutput(new OutputFile($episode, OutputKind::AddIndependent))
            ->withOutput(new OutputFile($subtitle, OutputKind::AddIndependent, fromPath: $original))
            ->withOutput(new OutputFile('/archive/Show S01E01-E02.mkv', OutputKind::Trash))
            ->withOutput(new OutputFile($original, OutputKind::TrashConsumed, trashPath: '/archive/Show S01E01-E02.en.srt'))
            ->build());
        $this->liveFileRegistrar->method('register')
            ->willReturnCallback(fn(string $path): array => ['media_file_id' => $path === $episode ? 101 : 102]);
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturnCallback(FileRowLookup::answering(static fn(string $path): ?array => $path === $original ? ['media_file_id' => 77] : null, ));
        $this->mediaFileRepository->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(['id' => 77, 'media_item_id' => 5]));

        $runHistoryIds = [spl_object_id($item) => ['inputId' => 55, 'outputId' => null]];
        $facts = [];
        $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds, $facts);

        $kinds = array_map(static fn(\App\Tasks\Batch\Results\MediaMutationFact $fact): array => [$fact->kind, $fact->sourceMediaFileId, $fact->newMediaFileIds], $facts);
        self::assertSame([
            [MediaMutationKind::SplitIntoIndependent, 55, [101]],
            [MediaMutationKind::IndependentAdded, 77, [102]],
            [MediaMutationKind::AuxConsumed, 77, []],
        ], $kinds);
    }

    public function testReplacementPlusConsumedSidecarEmitsReplaceAndAuxConsumedFacts(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        // Embed-subtitles shape: the video is content-replaced AND the external
        // subtitle it absorbed is consumed. Two distinct rows, two facts.
        $original = '/library/Show/Episode.mkv';
        $installed = '/library/Show/Episode [CMv1].mkv';
        $sidecar = '/library/Show/Episode.en.srt';

        $item = $this->item($original);
        $item->recordReplacement(FileReplacement::make($original, $installed, null))
            ->log(new ResultHandler(self::createStub(LoggerInterface::class)));
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()
            ->withOutput(new OutputFile($sidecar, OutputKind::TrashConsumed))
            ->build());

        $this->lineage->method('recordProcessedReplacement')
            ->willReturn(Result::successWithArray(['old_media_file_id' => 10, 'new_media_file_id' => 20]));
        $this->mediaFileRepository->method('findMediaFileIdentityByPath')
            ->willReturn(FileRowLookup::found(['id' => 30, 'media_item_id' => 5]));

        $runHistoryIds = [spl_object_id($item) => ['inputId' => 10, 'outputId' => null]];
        $facts = [];
        $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds, $facts);

        self::assertCount(2, $facts);
        self::assertSame(MediaMutationKind::Renamed, $facts[0]->kind);
        self::assertSame([20], $facts[0]->newMediaFileIds);
        self::assertSame(MediaMutationKind::AuxConsumed, $facts[1]->kind);
        self::assertSame(30, $facts[1]->sourceMediaFileId);
    }

    public function testSidecarAddEmitsSidecarAddedFact(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $sidecar = $this->createTemporaryDirectory('reconciler-sidecar-fact') . '/reconciler-sidecar-fact.srt';
        file_put_contents($sidecar, 'x');

        try {
            $item = $this->item('/library/Show/Episode.mkv');
            $item->setDbIdentityResolver(fn(): array => ['media_file_id' => 5, 'media_item_id' => 1]);
            $ctx = new BatchContext([$item]);
            $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markEvaluated()
                ->withOutput(new OutputFile($sidecar, OutputKind::Add))->build());

            $this->lineage->method('recordAddedFile')
                ->willReturn(Result::successWithArray(['new_media_file_id' => 7]));

            $runHistoryIds = [];
            $facts = [];
            $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds, $facts);

            self::assertCount(1, $facts);
            self::assertSame(MediaMutationKind::SidecarAdded, $facts[0]->kind);
            self::assertNull($facts[0]->sourceMediaFileId);
            self::assertSame([7], $facts[0]->newMediaFileIds);
        } finally {
            @unlink($sidecar);
        }
    }

    public function testErroredItemEmitsNoFact(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        // Changed but nothing recorded/declared to contract error to no row mutation.
        $item = $this->item('/library/Show/Episode.mkv');
        $ctx = new BatchContext([$item]);
        $ctx->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()->build());

        $runHistoryIds = [];
        $facts = [];
        $this->reconciler()->reconcile([$item], $ctx, $runHistoryIds, $facts);

        self::assertTrue($this->outcomeOf($ctx, $item)->isFailed());
        self::assertSame([], $facts);
    }
}
