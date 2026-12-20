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
use App\Library\Services\LiveFileRegistrar;
use App\Library\Services\ProcessedFileLineageService;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaProcessing\Pipeline\Models\FileReplacement;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Plexmatch\PlexmatchUpkeep;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\OutputFileReconciler;
use App\Tasks\Batch\Results\MediaMutationFact;
use App\Tasks\Batch\Results\MediaMutationKind;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileRowLookup;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The id boundaries and the per-item loop of `reconcile()`.
 *
 * Every mutation fact this class emits is gated on "is this a real media_file_id".
 * Eight separate `!== null && > 0` pairs, each individually deletable in an Infection run's
 * measurement (40 escapes here). A fact carrying id 0 is a `media_file_events` row
 * pointing at nothing, which the file-history modal then shows forever; a fact that is
 * never emitted loses the only durable record that the file was renamed, moved,
 * trashed or split. Neither is visible to a test that reconciles one well-formed item.
 *
 * {@see OutputFileReconcilerTest} covers the contract itself. Which shapes are legal.
 * This file covers the boundaries of the ids inside them, and that the loop reaches
 * every item rather than stopping at the first that skips.
 */
final class OutputFileReconcilerIdentityBoundariesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var list<array{0: string, 1: mixed, 2?: mixed}> */
    private array $calls = [];

    /** @var array<int, string|null> The trash path each soft-delete recorded, by row. */
    private array $trashedPaths = [];

    private string $temporaryDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->calls = [];
        $this->temporaryDir = '';
    }

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    // The lineage id boundary on a recorded replacement

    /**
 * The rename-versus-in-place fact needs a real *input* id to point back at. Zero is
 * not one. It is what an unseeded run-history entry reads as, and emitting a fact
 * from it puts a dangling old-id into the file's permanent history.
 *
 * @return iterable<string, array{int|null, bool}>
 */
    public static function inputIdsForAReplacementFact(): iterable
    {
        yield 'no input id at all' => [null, false];
        yield 'zero' => [0, false];
        yield 'the first real id' => [1, true];
        yield 'an ordinary id' => [10, true];
    }

    #[DataProvider('inputIdsForAReplacementFact')]
    public function testAReplacementFactNeedsARealInputId(?int $inputId, bool $emitted): void
    {
        $item = $this->item('/library/Show/Episode.mkv');
        self::assertTrue($item->recordReplacement(
            FileReplacement::make('/library/Show/Episode.mkv', '/library/Show/Episode [CMv1].mkv', null),
        )->isSuccess());

        $context = $this->contextFor($item);
        $runHistoryIds = [spl_object_id($item) => ['inputId' => $inputId, 'outputId' => null]];
        $facts = [];

        $this->reconciler(replacementIds: ['old_media_file_id' => $inputId ?? 0, 'new_media_file_id' => 20])
            ->reconcile([$item], $context, $runHistoryIds, $facts);

        self::assertCount($emitted ? 1 : 0, $facts);
    }

    /**
 * A replacement installed under a different name is a rename; installed over
 * itself it is a content replacement. The comparison is against the item's
 * *recorded original* path, not its current one. After the install those are the
 * same string, so falling back to the current path would report every rename as an
 * in-place rewrite.
 *
 * @return iterable<string, array{string, MediaMutationKind}>
 */
    public static function replacementPaths(): iterable
    {
        yield 'installed under a new name' => ['/library/Show/Episode [CMv1].mkv', MediaMutationKind::Renamed];
        yield 'installed over itself' => ['/library/Show/Episode.mkv', MediaMutationKind::ContentReplaced];
    }

    #[DataProvider('replacementPaths')]
    public function testTheRenameDecisionIsMadeAgainstTheRecordedOriginalPath(string $installed, MediaMutationKind $kind): void
    {
        $original = '/library/Show/Episode.mkv';
        // The item now sits at the installed path. Which is the state the reconciler
        // actually sees after a processor has run.
        $item = new TaskRunFile($installed);
        $item->setItemDataValue('__originalPath', $original);
        self::assertTrue($item->recordReplacement(FileReplacement::make($original, $installed, null))->isSuccess());

        $context = $this->contextFor($item);
        $runHistoryIds = [spl_object_id($item) => ['inputId' => 10, 'outputId' => null]];
        $facts = [];

        $this->reconciler(replacementIds: ['old_media_file_id' => 10, 'new_media_file_id' => 20])
            ->reconcile([$item], $context, $runHistoryIds, $facts);

        self::assertCount(1, $facts);
        self::assertSame($kind, $facts[0]->kind);
    }

    /**
     * A task that renames or replaces a file gives it a new row, and the read that fills that row
     * is detailed when the old row's was, so a file never loses its Detailed MediaInfo to a task.
     *
     * @return iterable<string, array{bool, list<int>}>
     */
    public static function levelsOfTheReplacedRow(): iterable
    {
        yield 'the replaced row was read in detail' => [true, [20]];
        yield 'the replaced row was a fast read, or the file had none' => [false, []];
    }

    /** @param list<int> $inDetail */
    #[DataProvider('levelsOfTheReplacedRow')]
    public function testTheNewRowOfAReplacedFileIsReadAtTheLevelTheOldRowHad(bool $oldRowDetailed, array $inDetail): void
    {
        $original = '/library/Show/Episode.mkv';
        $installed = '/library/Show/Episode [DTS-HD MA].mkv';
        $item = new TaskRunFile($installed);
        $item->setItemDataValue('__originalPath', $original);
        self::assertTrue($item->recordReplacement(FileReplacement::make($original, $installed, null))->isSuccess());
        $context = $this->contextFor($item);
        $runHistoryIds = [spl_object_id($item) => ['inputId' => 10, 'outputId' => null]];
        $facts = [];
        $asked = [];
        $reads = [];
        $service = self::createStub(MediaInfoService::class);
        $service->method('wasReadInDetail')->willReturnCallback(static function (int $id) use (&$asked, $oldRowDetailed): bool {
            $asked[] = $id;

            return $oldRowDetailed;
        });
        $service->method('populateForMediaFileIds')->willReturnCallback(
            static function (array $ids, ?callable $onFilePopulated = null, ?\App\MediaInfo\Services\SilentShareBudget $shares = null, array $inDetail = []) use (&$reads): array {
                $reads[] = [$ids, $inDetail];

                return ['processed' => 1, 'skipped' => 0, 'refreshed' => 1, 'failed' => 0, 'gone' => 0];
            },
        );
        $reconciler = $this->reconciler(replacementIds: ['old_media_file_id' => 10, 'new_media_file_id' => 20], mediainfoService: $service);

        $ids = $reconciler->reconcile([$item], $context, $runHistoryIds, $facts);
        $reconciler->repopulateMediaInfo($ids);
        $reconciler->repopulateMediaInfo([30]);

        self::assertSame([10], $asked, 'The old row is asked about before its MediaInfo is removed.');
        self::assertSame([[[20], $inDetail], [[30], []]], $reads, 'The level holds for the files of one batch only.');
    }

    // The id boundary on a consumed auxiliary file

    /**
 * A consumed file's row is soft-deleted by path, and the id that comes back is
 * reported as an aux-consumed fact only when it is a real one.
 *
 * @return iterable<string, array{int, bool}>
 */
    public static function consumedIdentityIds(): iterable
    {
        yield 'zero' => [0, false];
        yield 'the first real id' => [1, true];
        yield 'an ordinary id' => [30, true];
    }

    #[DataProvider('consumedIdentityIds')]
    public function testAConsumedFileNeedsARealIdToBeReported(int $identityId, bool $emitted): void
    {
        $original = '/library/Show/Episode.mkv';
        $item = $this->item($original);
        self::assertTrue($item->recordReplacement(
            FileReplacement::make($original, '/library/Show/Episode [CMv1].mkv', null),
        )->isSuccess());

        $context = $this->contextFor($item, (new ProcessOutcomeBuilder())
            ->markChanged()
            ->withOutput(new OutputFile('/library/Show/Episode.eng.srt', OutputKind::TrashConsumed))
            ->build());
        $runHistoryIds = [spl_object_id($item) => ['inputId' => 10, 'outputId' => null]];
        $facts = [];

        $this->reconciler(
            replacementIds: ['old_media_file_id' => 10, 'new_media_file_id' => 20],
            consumedIdentity: ['id' => $identityId],
        )->reconcile([$item], $context, $runHistoryIds, $facts);

        $auxFacts = array_values(array_filter(
            $facts,
            static fn(MediaMutationFact $fact): bool => $fact->kind === MediaMutationKind::AuxConsumed,
        ));
        self::assertCount($emitted ? 1 : 0, $auxFacts);
        self::assertSame(
            [
                // The replacement carries the Servarr metadata onto the new row first.
                ['carryOverFile', 10, 20],
                ['purgeReplaced', 10, true],
                ['softDeleteFile', $identityId],
                ['purgeByMediaFileIds', [$identityId]],
            ],
            $this->calls,
            'The soft delete and the purge both run on the id that was found, whatever it is.',
        );
    }

    /** An untracked consumed path is a no-op, not an error and not a fact. */
    public function testAnUntrackedConsumedPathIsSilentlyIgnored(): void
    {
        $original = '/library/Show/Episode.mkv';
        $item = $this->item($original);
        self::assertTrue($item->recordReplacement(
            FileReplacement::make($original, '/library/Show/Episode [CMv1].mkv', null),
        )->isSuccess());

        $context = $this->contextFor($item, (new ProcessOutcomeBuilder())
            ->markChanged()
            ->withOutput(new OutputFile('/library/Show/Episode.eng.srt', OutputKind::TrashConsumed))
            ->build());
        $runHistoryIds = [spl_object_id($item) => ['inputId' => 10, 'outputId' => null]];
        $facts = [];

        $this->reconciler(
            replacementIds: ['old_media_file_id' => 10, 'new_media_file_id' => 20],
            consumedIdentity: null,
        )->reconcile([$item], $context, $runHistoryIds, $facts);

        self::assertSame(
            [
                ['carryOverFile', 10, 20],
                ['purgeReplaced', 10, true],
            ],
            $this->calls,
            'Nothing is soft-deleted or purged for a path the library never tracked.',
        );
        self::assertCount(1, $facts, 'Only the replacement fact.');
    }

    // The per-item loop

    /**
 * One item's contract violation must not end the pass. A batch is up to a hundred
 * files, and stopping at the first broken one would leave every file after it
 * unreconciled. No lineage, no repopulation, and no error naming them either.
 */
    public function testAnItemThatViolatesTheContractDoesNotStopTheOnesBehindIt(): void
    {
        $broken = $this->item('/library/Show/Broken.mkv');
        $good = $this->item('/library/Show/Good.mkv');
        self::assertTrue($good->recordReplacement(
            FileReplacement::make('/library/Show/Good.mkv', '/library/Show/Good [CMv1].mkv', null),
        )->isSuccess());

        $context = new BatchContext([$broken, $good]);
        // Changed with no replacement, no output and no metadata fact: the "no evidence
        // at all" violation.
        $context->setOutcome($broken, (new ProcessOutcomeBuilder())->markChanged()->build());
        $context->setOutcome($good, (new ProcessOutcomeBuilder())->markChanged()->build());

        $runHistoryIds = [
            spl_object_id($broken) => ['inputId' => 1, 'outputId' => null],
            spl_object_id($good) => ['inputId' => 10, 'outputId' => null],
        ];
        $facts = [];

        $repopulate = $this->reconciler(replacementIds: ['old_media_file_id' => 10, 'new_media_file_id' => 20])
            ->reconcile([$broken, $good], $context, $runHistoryIds, $facts);

        self::assertSame([20], $repopulate, 'The second item still reconciled.');
        self::assertCount(1, $facts);
        $brokenOutcome = $context->getOutcome($broken);
        self::assertNotNull($brokenOutcome);
        self::assertTrue($brokenOutcome->isFailed(), 'The first item is still marked errored.');
    }

    /**
 * A declared Add output that is not on disk errors its own item and moves to the
 * next. The `continue 2` is what makes that "next item", not "next output".
 */
    public function testAMissingAddOutputErrorsItsItemAndTheNextItemStillReconciles(): void
    {
        $broken = $this->item('/library/Show/Broken.mkv');
        $good = $this->item('/library/Show/Good.mkv');
        self::assertTrue($good->recordReplacement(
            FileReplacement::make('/library/Show/Good.mkv', '/library/Show/Good [CMv1].mkv', null),
        )->isSuccess());

        $context = new BatchContext([$broken, $good]);
        $context->setOutcome($broken, (new ProcessOutcomeBuilder())
            ->markChanged()
            ->withOutput(new OutputFile('/library/Show/does-not-exist.srt', OutputKind::Add))
            ->build());
        $context->setOutcome($good, (new ProcessOutcomeBuilder())->markChanged()->build());

        $runHistoryIds = [
            spl_object_id($broken) => ['inputId' => 1, 'outputId' => null],
            spl_object_id($good) => ['inputId' => 10, 'outputId' => null],
        ];
        $facts = [];

        $repopulate = $this->reconciler(replacementIds: ['old_media_file_id' => 10, 'new_media_file_id' => 20])
            ->reconcile([$broken, $good], $context, $runHistoryIds, $facts);

        self::assertSame([20], $repopulate);
        $brokenOutcome = $context->getOutcome($broken);
        self::assertNotNull($brokenOutcome);
        self::assertTrue($brokenOutcome->isFailed());
    }

    // A declared Move

    /**
 * A move records old to new lineage, carries the Servarr metadata across, re-points the
 * item's identity resolver at the new path, queues the new row for mediainfo, and
 * emits one moved fact. Each of those is a separate call the reconciler is the only
 * caller of, so a dropped one leaves the library pointing at a path that no longer
 * has a file on it.
 */
    public function testAMoveRecordsLineageAndCarriesEverythingAcross(): void
    {
        $moved = $this->existingFile('moved.mkv');
        $item = $this->item('/library/Show/Episode.mkv', mediaFileId: 10);

        $context = $this->contextFor($item, (new ProcessOutcomeBuilder())
            ->markChanged()
            ->withOutput(new OutputFile($moved, OutputKind::Move))
            ->build());
        $runHistoryIds = [];
        $facts = [];

        $repopulate = $this->reconciler(
            replacementIds: ['old_media_file_id' => 0, 'new_media_file_id' => 0],
            moveIds: ['old_media_file_id' => 10, 'new_media_file_id' => 20],
            // What the re-attached resolver finds when the item next resolves itself.
            registeredIds: [20],
        )->reconcile([$item], $context, $runHistoryIds, $facts);

        self::assertSame([20], $repopulate);
        self::assertSame(['inputId' => 10, 'outputId' => 20], $runHistoryIds[spl_object_id($item)]);
        self::assertSame([
            ['carryOverFile', 10, 20],
            ['purgeReplaced', 10, true],
        ], $this->calls);
        self::assertCount(1, $facts);
        self::assertSame(MediaMutationKind::Moved, $facts[0]->kind);
        // The resolver is re-pointed at the destination, so the item's next identity
        // read registers the file where it now is rather than where it was.
        self::assertSame(20, $item->getMediaFileId());
    }

    /**
 * The moved fact needs BOTH ids to be real. A move whose lineage came back with a
 * zero on either side is recorded in the run history but not announced as a fact,
 * because half a lineage is not a lineage.
 *
 * @return iterable<string, array{int, int, bool}>
 */
    public static function moveLineageIds(): iterable
    {
        yield 'both real' => [10, 20, true];
        yield 'the old id is zero' => [0, 20, false];
        yield 'the new id is zero' => [10, 0, false];
        yield 'both are the first real id' => [1, 2, true];
    }

    #[DataProvider('moveLineageIds')]
    public function testAMovedFactNeedsBothSidesOfItsLineage(int $oldId, int $newId, bool $emitted): void
    {
        $moved = $this->existingFile('moved.mkv');
        $item = $this->item('/library/Show/Episode.mkv', mediaFileId: 10);

        $context = $this->contextFor($item, (new ProcessOutcomeBuilder())
            ->markChanged()
            ->withOutput(new OutputFile($moved, OutputKind::Move))
            ->build());
        $runHistoryIds = [];
        $facts = [];

        $this->reconciler(
            replacementIds: ['old_media_file_id' => 0, 'new_media_file_id' => 0],
            moveIds: ['old_media_file_id' => $oldId, 'new_media_file_id' => $newId],
        )->reconcile([$item], $context, $runHistoryIds, $facts);

        self::assertCount($emitted ? 1 : 0, $facts);
    }

    /** A Move whose declared destination is not on disk errors the item and records nothing. */
    public function testAMoveToAPathWithNoFileOnItIsRefused(): void
    {
        $item = $this->item('/library/Show/Episode.mkv', mediaFileId: 10);

        $context = $this->contextFor($item, (new ProcessOutcomeBuilder())
            ->markChanged()
            ->withOutput(new OutputFile('/library/Show/never-existed.mkv', OutputKind::Move))
            ->build());
        $runHistoryIds = [];
        $facts = [];

        $repopulate = $this->reconciler(
            replacementIds: ['old_media_file_id' => 0, 'new_media_file_id' => 0],
            moveIds: ['old_media_file_id' => 10, 'new_media_file_id' => 20],
        )->reconcile([$item], $context, $runHistoryIds, $facts);

        self::assertSame([], $repopulate);
        self::assertSame([], $facts);
        self::assertSame([], $this->calls);
        $outcome = $context->getOutcome($item);
        self::assertNotNull($outcome);
        self::assertTrue($outcome->isFailed());
    }

    // A declared Trash, alone and with independent adds

    /**
 * Trashing soft-deletes the source, purges its regenerable data by that id, and
 * emits one trashed fact. The purge list is what decides which cached artwork and
 * mediainfo rows go with it. An empty one leaves them orphaned.
 */
    public function testATrashSoftDeletesAndPurgesTheSourceById(): void
    {
        $item = $this->item('/library/Show/Episode.mkv', mediaFileId: 10);

        $context = $this->contextFor($item, (new ProcessOutcomeBuilder())
            ->markChanged()
            ->withOutput(new OutputFile('/trash/Show/Episode.mkv', OutputKind::Trash))
            ->build());
        $runHistoryIds = [];
        $facts = [];

        $this->reconciler(
            replacementIds: ['old_media_file_id' => 0, 'new_media_file_id' => 0],
        )->reconcile([$item], $context, $runHistoryIds, $facts);

        self::assertSame([['softDeleteFile', 10], ['purgeByMediaFileIds', [10]]], $this->calls);
        self::assertSame(['inputId' => 10, 'outputId' => null], $runHistoryIds[spl_object_id($item)]);
        self::assertCount(1, $facts);
        self::assertSame([MediaMutationKind::Trashed, '/library/Show'], [$facts[0]->kind, $facts[0]->leftFolder]);
    }

    /** The library closes the record of a file that a move took out of it, so an open table lets its row go. */
    public function testAMoveOutOfEveryLibraryIsReportedWithTheFolderTheFileLeft(): void
    {
        $item = $this->item('/library/Show/Episode.mkv', mediaFileId: 10);
        $context = $this->contextFor($item, (new ProcessOutcomeBuilder())
            ->markChanged()
            ->withOutput(new OutputFile($this->existingFile('moved.mkv'), OutputKind::Move))
            ->build());
        $runHistoryIds = [];
        $facts = [];

        $this->reconciler(
            replacementIds: ['old_media_file_id' => 0, 'new_media_file_id' => 0],
            titlePath: '',
        )->reconcile([$item], $context, $runHistoryIds, $facts);

        self::assertCount(1, $facts);
        self::assertSame([MediaMutationKind::Moved, 10, [], '/library/Show'], [$facts[0]->kind, $facts[0]->sourceMediaFileId, $facts[0]->newMediaFileIds, $facts[0]->leftFolder]);
    }

    /**
     * A file that went to the trash with another, such as an NFO file Delete Title took with its
     * video, leaves the library with no trash entry of its own, because Record Trash Moves records
     * its copy as trashed with that file.
     */
    public function testATrashWithAnotherFileRecordsNoTrashEntryOfItsOwn(): void
    {
        $item = $this->item('/library/Show/tvshow.nfo', mediaFileId: 21);
        $item->setItemDataValue(OutputFileReconciler::TRASHED_WITH_ITEM, 11);
        $plain = $this->item('/library/Show/Episode.mkv', mediaFileId: 11);
        $context = $this->contextFor($item, (new ProcessOutcomeBuilder())
            ->markChanged()
            ->withOutput(new OutputFile('/trash/Show/tvshow.nfo', OutputKind::Trash))
            ->build());
        $context->setOutcome($plain, (new ProcessOutcomeBuilder())->markChanged()->withOutput(new OutputFile('/trash/Show/Episode.mkv', OutputKind::Trash))->build());
        $runHistoryIds = [];

        $this->reconciler(replacementIds: ['old_media_file_id' => 0, 'new_media_file_id' => 0])->reconcile([$item, $plain], $context, $runHistoryIds);

        self::assertSame([21 => null, 11 => '/trash/Show/Episode.mkv'], $this->trashedPaths);
    }

    /**
 * A trash accompanied by independent adds is a SPLIT. One source consumed into N
 * new rows. Not a trash plus N unrelated additions. The distinction is what the
 * file-history modal draws, and it is decided by whether the adds registered ids at
 * all.
 */
    public function testATrashWithIndependentAddsIsOneSplitFact(): void
    {
        $first = $this->existingFile('S01E01.mkv');
        $second = $this->existingFile('S01E02.mkv');
        $item = $this->item('/library/Show/Episode.mkv', mediaFileId: 10);

        $context = $this->contextFor($item, (new ProcessOutcomeBuilder())
            ->markChanged()
            ->withOutput(new OutputFile($first, OutputKind::AddIndependent))
            ->withOutput(new OutputFile($second, OutputKind::AddIndependent))
            ->withOutput(new OutputFile('/trash/Show/Episode.mkv', OutputKind::Trash))
            ->build());
        $runHistoryIds = [];
        $facts = [];

        $repopulate = $this->reconciler(
            replacementIds: ['old_media_file_id' => 0, 'new_media_file_id' => 0],
            registeredIds: [31, 32],
        )->reconcile([$item], $context, $runHistoryIds, $facts);

        self::assertSame([31, 32], $repopulate);
        self::assertCount(1, $facts);
        self::assertSame(MediaMutationKind::SplitIntoIndependent, $facts[0]->kind);
    }

    /**
 * A registrar that could not resolve an identity returns 0, and a zero is not queued
 * for repopulation, not announced, and does not turn a trash into a split.
 *
 * @return iterable<string, array{int, int, MediaMutationKind}>
 */
    public static function independentRegistrationIds(): iterable
    {
        yield 'both registered' => [31, 32, MediaMutationKind::SplitIntoIndependent];
        yield 'one registered' => [31, 0, MediaMutationKind::SplitIntoIndependent];
        yield 'neither registered' => [0, 0, MediaMutationKind::Trashed];
    }

    #[DataProvider('independentRegistrationIds')]
    public function testOnlyARegisteredIndependentAddCountsTowardsASplit(int $firstId, int $secondId, MediaMutationKind $kind): void
    {
        $first = $this->existingFile('S01E01.mkv');
        $second = $this->existingFile('S01E02.mkv');
        $item = $this->item('/library/Show/Episode.mkv', mediaFileId: 10);

        $context = $this->contextFor($item, (new ProcessOutcomeBuilder())
            ->markChanged()
            ->withOutput(new OutputFile($first, OutputKind::AddIndependent))
            ->withOutput(new OutputFile($second, OutputKind::AddIndependent))
            ->withOutput(new OutputFile('/trash/Show/Episode.mkv', OutputKind::Trash))
            ->build());
        $runHistoryIds = [];
        $facts = [];

        $repopulate = $this->reconciler(
            replacementIds: ['old_media_file_id' => 0, 'new_media_file_id' => 0],
            registeredIds: [$firstId, $secondId],
        )->reconcile([$item], $context, $runHistoryIds, $facts);

        self::assertSame(
            array_values(array_filter([$firstId, $secondId], static fn(int $id): bool => $id > 0)),
            $repopulate,
        );
        self::assertCount(1, $facts);
        self::assertSame($kind, $facts[0]->kind);
    }

    /**
 * Independent adds with no trash beside them are each announced on their own.
 * Every one of them, not the first.
 */
    public function testEveryIndependentAddWithoutATrashIsAnnouncedSeparately(): void
    {
        $first = $this->existingFile('S01E01.mkv');
        $second = $this->existingFile('S01E02.mkv');
        $item = $this->item('/library/Show/Episode.mkv', mediaFileId: 10);
        self::assertTrue($item->recordReplacement(
            FileReplacement::make('/library/Show/Episode.mkv', '/library/Show/Episode [CMv1].mkv', null),
        )->isSuccess());

        $context = $this->contextFor($item, (new ProcessOutcomeBuilder())
            ->markChanged()
            ->withOutput(new OutputFile($first, OutputKind::AddIndependent))
            ->withOutput(new OutputFile($second, OutputKind::AddIndependent))
            ->build());
        $runHistoryIds = [spl_object_id($item) => ['inputId' => 10, 'outputId' => null]];
        $facts = [];

        $this->reconciler(
            replacementIds: ['old_media_file_id' => 10, 'new_media_file_id' => 20],
            registeredIds: [31, 32],
        )->reconcile([$item], $context, $runHistoryIds, $facts);

        $kinds = array_map(static fn(MediaMutationFact $fact): MediaMutationKind => $fact->kind, $facts);
        self::assertSame([
            MediaMutationKind::Renamed,
            MediaMutationKind::IndependentAdded,
            MediaMutationKind::IndependentAdded,
        ], $kinds);
    }

    /**
 * A sidecar add inherits the source's identity rather than resolving its own, and
 * the id it comes back with is only queued when it is real. A lineage service that
 * answered without a `new_media_file_id` has registered nothing.
 *
 * @return iterable<string, array{array<string, int>, list<int>}>
 */
    public static function sidecarRegistrationPayloads(): iterable
    {
        yield 'a registered sidecar' => [['new_media_file_id' => 40], [40]];
        yield 'the first real id' => [['new_media_file_id' => 1], [1]];
        yield 'an explicit zero' => [['new_media_file_id' => 0], []];
        yield 'no id in the payload at all' => [[], []];
    }

    /**
 * @param array<string, int> $payload
 * @param list<int> $expected
 */
    #[DataProvider('sidecarRegistrationPayloads')]
    public function testOnlyARegisteredSidecarIsQueuedForRepopulation(array $payload, array $expected): void
    {
        $sidecar = $this->existingFile('Episode.eng.srt');
        $item = $this->item('/library/Show/Episode.mkv', mediaFileId: 10);

        $context = $this->contextFor($item, (new ProcessOutcomeBuilder())
            ->markChanged()
            ->withOutput(new OutputFile($sidecar, OutputKind::Add))
            ->build());
        $runHistoryIds = [];
        $facts = [];

        $repopulate = $this->reconciler(
            replacementIds: ['old_media_file_id' => 0, 'new_media_file_id' => 0],
            sidecarPayload: $payload,
        )->reconcile([$item], $context, $runHistoryIds, $facts);

        self::assertSame($expected, $repopulate);
    }

    // Fixtures

    private function item(string $path, ?int $mediaFileId = null): TaskRunFile
    {
        $item = new TaskRunFile($path);
        $item->setItemDataValue('__originalPath', $path);
        if ($mediaFileId !== null) {
            $item->setDbIdentityResolver(static fn(): array => ['media_file_id' => $mediaFileId]);
        }

        return $item;
    }

    /** A real file under a per-test temporary directory, for the on-disk checks. */
    private function existingFile(string $name): string
    {
        if ($this->temporaryDir === '') {
            $this->temporaryDir = $this->createTemporaryDirectory('reconciler');
        }
        $path = $this->temporaryDir . '/' . $name;
        file_put_contents($path, 'x');

        return $path;
    }

    /** @param list<int> $registeredIds */
    private function registrarReturning(array $registeredIds): LiveFileRegistrar
    {
        $remaining = $registeredIds;
        $registrar = self::createStub(LiveFileRegistrar::class);
        $registrar->method('register')->willReturnCallback(
            static function () use (&$remaining): array {
                $id = array_shift($remaining) ?? 0;

                return ['media_file_id' => $id];
            },
        );

        return $registrar;
    }

    private function contextFor(TaskRunFile $item, ?\App\Tasks\Batch\Results\ProcessOutcome $outcome = null): BatchContext
    {
        $context = new BatchContext([$item]);
        $context->setOutcome($item, $outcome ?? (new ProcessOutcomeBuilder())->markChanged()->build());

        return $context;
    }

    /**
 * @param array{old_media_file_id: int, new_media_file_id: int} $replacementIds
 * @param array{id: int}|null $consumedIdentity
 * @param array{old_media_file_id: int, new_media_file_id: int}|null $moveIds
 * @param list<int> $registeredIds ids the independent registrar hands back, in order
 * @param array<string, int>|null $sidecarPayload what recordAddedFile answers with
 */
    private function reconciler(
        array $replacementIds,
        ?array $consumedIdentity = null,
        ?array $moveIds = null,
        string $titlePath = '/library/Show',
        array $registeredIds = [],
        ?array $sidecarPayload = null,
        ?MediaInfoService $mediainfoService = null,
    ): OutputFileReconciler {
        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $titlePathResolver->method('getTitlePath')->willReturn($titlePath);

        $mediaManagerSatelliteRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $mediaManagerSatelliteRepository->method('carryOverFile')->willReturnCallback(
            function (int $oldMediaFileId, int $newMediaFileId): Result {
                $this->calls[] = ['carryOverFile', $oldMediaFileId, $newMediaFileId];

                return Result::successWithInt(0);
            },
        );

        $regenerableCleaner = self::createStub(RegenerableFileDataCleaner::class);
        $regenerableCleaner->method('purgeByMediaFileIds')->willReturnCallback(
            function (array $ids): Result {
                $this->calls[] = ['purgeByMediaFileIds', $ids];

                return Result::success();
            },
        );

        $regenerableCleaner->method('purgeReplaced')->willReturnCallback(
            function (int $id, bool $factsCarried): Result {
                $this->calls[] = ['purgeReplaced', $id, $factsCarried];

                return Result::success();
            },
        );

        $lineage = self::createStub(ProcessedFileLineageService::class);
        $lineage->method('recordProcessedReplacement')->willReturn(Result::successWithArray($replacementIds));
        $lineage->method('recordFileMoved')->willReturn(Result::successWithArray(
            [...($moveIds ?? ['old_media_file_id' => 0, 'new_media_file_id' => 0]), 'moved_episodes' => null],
        ));
        $lineage->method('recordAddedFile')->willReturn(Result::successWithArray($sidecarPayload ?? ['new_media_file_id' => 40]));

        $mediaFileRepository = self::createStub(MediaFileRepository::class);
        $mediaFileLifecycleRepository = self::createStub(MediaFileLifecycleRepository::class);
        $mediaFileRepository->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found($consumedIdentity));
        $mediaFileLifecycleRepository->method('softDeleteFile')->willReturnCallback(
            function (int $mediaFileId, string $deletedAt = '', string $reason = '', ?string $trashedPath = null): \App\Core\Models\Result {
                $this->calls[] = ['softDeleteFile', $mediaFileId];
                $this->trashedPaths[$mediaFileId] = $trashedPath;

                return \App\Core\Models\Result::successWithInt(1);
            },
        );

        return new OutputFileReconciler(
            $lineage,
            $mediaFileRepository,
            $mediaFileLifecycleRepository,
            $this->registrarReturning($registeredIds),
            $regenerableCleaner,
            $mediainfoService ?? self::createStub(MediaInfoService::class),
            $titlePathResolver,
            $mediaManagerSatelliteRepository,
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            self::createStub(PlexmatchUpkeep::class),
        );
    }
}
