<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRemovalRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\MediaIdentityPurgeRepository;
use App\Library\Identity\PeopleRepository;
use App\Library\Libraries\LibraryFirstScans;
use App\MediaInfo\History\MediaInfoSnapshotRepository;

/**
 * Hard-deletes the scanned data of a library, one library path, or every file orphaned by a
 * removed or changed library path.
 *
 * {@see LibraryPathDeletionCleaner} soft-deletes because the path config itself is being
 * removed. A purge keeps the library and path configuration intact and removes every trace of
 * scanned data for it, so the next scan discovers the files as new rather than restoring the
 * old rows through `MediaFileLifecycleRepository::tryRestoreDeletedFile`.
 *
 * It runs inside one MediaWriteTransaction, so a mid-step failure rolls back everything. The
 * deletion order follows the foreign keys: regenerable data, then per-run task bookkeeping,
 * then media_files, then the ref-counted orphaned identity rows from items through entries and
 * volumes to titles.
 *
 * Foreign keys are enforced and no satellite table cascades, so a table that points at a
 * purged row and is not cleared first aborts the whole transaction and reverts the purge after
 * it did all its work, rather than leaving a stale row. Each such table has one owner on this
 * path: the per-file tables mediainfo_*, mediamanager_files and mediaserver_files in
 * {@see RegenerableFileDataCleaner}, media_file_events, media_file_snapshots,
 * task_processed_files and task_track_reverts in step 3 of {@see purgeFileIds()}, and the
 * per-identity tables in each `MediaIdentityPurgeRepository::deleteOrphaned*()` method. A new table referencing media_files
 * or the identity chain joins one of those lists. A staged output keeps its row, because it finds
 * its original by path and still waits for Accept or Reject, and a rejected output keeps its
 * snapshot for the same reason.
 *
 * A purge leaves the trash and both its ledgers. A media_file_trash_entries or task_trash_copies
 * row has no foreign key and carries its own paths, so a copy on disk stays listed until Empty
 * or retention removes it. Step 3 writes the file's facts onto its trash entry first.
 *
 * The FTS5 search indexes need the opposite treatment. They are external-content, so no
 * foreign key points at them and their triggers already removed the purged rows. What they
 * keep is physical: each delete appends a marker rather than erasing a posting, so a purge
 * makes the index files bigger while emptying them. {@see SearchIndexCompactor} runs after the
 * transaction to give those pages back. Compaction stops at the freelist, and this path runs
 * no Optimize Databases or `VACUUM`, because a purge is a library-scale rewrite and an
 * exclusive lock on the whole file at that moment is what this install refuses.
 *
 * The scope is emptied rather than unlinked. Walking outwards from the purged files reaches
 * only identity rows some file pointed at, and leaves behind every row the metadata sources
 * created that no file ever matched: a Sonarr episode with no release, a season holding only
 * those, and the `mediamanager_*` and `mediaserver_*` satellites on all of them. Those survivors
 * hold their title alive on its ref-count guard, so a library purged to zero files keeps its
 * skeleton, and a plain rescan does not repair it, because `findTitlesNeedingSync()` skips a
 * title whose leftover `mediamanager_titles` row still carries a `remote_updated_at`.
 * {@see purgeFileIds()} therefore widens its candidates twice, to every item of a candidate
 * title and then to every entry and volume of the titles left with no item, and finally reaps
 * the uncredited `people`. A title that kept an item belongs to an un-purged library and is
 * not touched.
 *
 * The identity purge is scoped. {@see purgeByPath()} and {@see purgeByLibrary()}, the
 * user-confirmed "Purge Scanned Data" action, remove the identity rows of the files they purge.
 * {@see purgeOrphanedFiles()} keeps them, because a file leaving every configured library says
 * nothing about whether its title or episode identity should be forgotten, and removes only the
 * identity of the titles with an empty `title_path`, which nothing can resolve to. See
 * docs/MEDIA_IDENTITY.md.
 *
 * Scope resolution includes already soft-deleted media_files rows as well as live ones.
 */
class LibraryDataPurger
{
    public function __construct(
        private readonly MediaFileScopeRepository        $mediaFileScopeRepository,
        private readonly MediaFileRemovalRepository      $mediaFileRemovalRepository,
        private readonly MediaIdentityPurgeRepository    $mediaIdentityPurgeRepository,
        private readonly PeopleRepository                $peopleRepository,
        private readonly MediaWriteTransaction           $mediaWriteTransaction,
        private readonly RegenerableFileDataCleaner      $regenerableCleaner,
        private readonly MediaFileEventRepository        $mediaFileEventRepository,
        private readonly TaskFileHistoryPurge            $taskFileHistory,
        private readonly MediaInfoSnapshotRepository     $mediaInfoSnapshots,
        private readonly SearchIndexCompactor            $searchIndexCompactor,
        private readonly BulkDeletionGuard               $bulkDeletionGuard,
        private readonly LibraryFirstScans               $libraryFirstScans,
        private readonly ResultHandler                   $resultHandler,
        private readonly LoggerInterface                 $logger,
    ) {}

    /**
     * Purges all scanned data for every media_files row under $path.
     *
     * @return Result<array{
     *     files_deleted: int,
     *     mediainfo: int,
     *     mediamanager: int,
     *     mediaserver: int,
     *     events: int,
     *     last_run: int,
     *     job_files: int,
     *     items_deleted: int,
     *     entries_deleted: int,
     *     volumes_deleted: int,
     *     titles_deleted: int,
     *     people_deleted: int
     * }>
     */
    public function purgeByPath(string $path): Result
    {
        // A configured path inside this one is another library path's scope, and the person
        // confirmed this path alone. A failed read purges nothing, because without the list
        // the purge would take those paths' titles with a person's tags and choices on them.
        $keptResult = $this->mediaFileRemovalRepository->configuredPathsInside($path);
        $this->resultHandler->log($keptResult, __METHOD__);
        if ($keptResult->isFailure()) {
            return $keptResult;
        }
        $keptPaths = $keptResult->getValue();
        if ($keptPaths !== []) {
            $this->logger->info(sprintf(
                'The purge of "%s" leaves %s inside it alone: %s.',
                LogText::path($path),
                CountFormatter::withNoun(count($keptPaths), 'other library path', 'other library paths'),
                implode(', ', array_map(LogText::path(...), $keptPaths)),
            ), LogCategory::forClass(self::class));
        }

        $idsResult = $this->mediaFileRemovalRepository->collectFileIdsUnderPath($path, $keptPaths);
        $this->resultHandler->log($idsResult, __METHOD__);
        if ($idsResult->isFailure()) {
            return $idsResult;
        }

        $titleIdsResult = $this->mediaIdentityPurgeRepository->collectTitleIdsUnderPath($path, $keptPaths);
        $this->resultHandler->log($titleIdsResult, __METHOD__);
        if ($titleIdsResult->isFailure()) {
            return $titleIdsResult;
        }

        return $this->purgeFileIds(
            $idsResult->getValue(),
            'path="' . $path . '"',
            $idsResult->getValue(),
            $titleIdsResult->getValue(),
            forgetFirstScans: fn(): Result => $this->libraryFirstScans->forgetPath($path, $keptPaths),
        );
    }

    /**
     * Purges all scanned data for every media_files row belonging to $libraryId.
     *
     * @return Result<array{
     *     files_deleted: int,
     *     mediainfo: int,
     *     mediamanager: int,
     *     mediaserver: int,
     *     events: int,
     *     last_run: int,
     *     job_files: int,
     *     items_deleted: int,
     *     entries_deleted: int,
     *     volumes_deleted: int,
     *     titles_deleted: int,
     *     people_deleted: int
     * }>
     */
    public function purgeByLibrary(int $libraryId): Result
    {
        $idsResult = $this->mediaFileRemovalRepository->collectFileIdsForLibrary($libraryId);
        $this->resultHandler->log($idsResult, __METHOD__);
        if ($idsResult->isFailure()) {
            return $idsResult;
        }

        $titleIdsResult = $this->mediaIdentityPurgeRepository->collectTitleIdsForLibrary($libraryId);
        $this->resultHandler->log($titleIdsResult, __METHOD__);
        if ($titleIdsResult->isFailure()) {
            return $titleIdsResult;
        }

        return $this->purgeFileIds(
            $idsResult->getValue(),
            'library_id=' . $libraryId,
            $idsResult->getValue(),
            $titleIdsResult->getValue(),
            forgetFirstScans: fn(): Result => $this->libraryFirstScans->forgetLibrary($libraryId),
        );
    }

    /**
     * Why {@see purgeTitlesEmptiedByMoves()} removed nothing, when nothing was there to remove.
     *
     * It is a sentence rather than a zero, because a zero and a failure read the same in a
     * dialog and this is the ordinary case: a library where nothing has left a name behind.
     */
    private const string NOTHING_EMPTIED_BY_MOVES = 'There is no empty title to remove.';

    /** Why a removal took nothing when every empty title holds a person's tags or choices and none was checked. */
    private const string NOTHING_UNHELD_EMPTIED_BY_MOVES = 'Every empty title holds tags or choices you made, and none was checked, so nothing was removed.';

    /**
     * Removes the empty titles, which the user has confirmed.
     *
     * The candidate set is {@see emptyTitles()}: a title that held files, holds no live one,
     * and whose every row was soft-deleted as moved or renamed, and a title that holds no file
     * row at all and nothing of a person's. The content of the first is still in the library
     * under whichever title owns its new path, and the second holds nothing, so what is removed
     * here is a name with nothing under it.
     *
     * It goes through {@see purgeFileIds()} with every file in the identity scope, so the ref-counted
     * deletes run in the purger's own order and under its guards. That matters more here than
     * in a path purge: an item shared with a library nobody purged survives on
     * `deleteOrphanedMediaItems()`'s refusal to remove an item a live file names, and nothing
     * in this set has a live file by construction.
     *
     * Identity is durable, and this is the explicit action docs/MEDIA_IDENTITY.md reserves the
     * right to. No scan reaches it.
     *
     * A title that holds something a person made, as
     * {@see MediaIdentityPurgeRepository::findTitlesHoldingAPersonsWork()} finds it, is kept unless
     * its id is in `$heldTitleIdsToRemove`, the titles the person checked in the dialog.
     *
     * @param list<int> $heldTitleIdsToRemove
     * @return Result<array{
     *     files_deleted: int,
     *     mediainfo: int,
     *     mediamanager: int,
     *     mediaserver: int,
     *     events: int,
     *     last_run: int,
     *     job_files: int,
     *     items_deleted: int,
     *     entries_deleted: int,
     *     volumes_deleted: int,
     *     titles_deleted: int,
     *     people_deleted: int
     * }>
     */
    public function purgeTitlesEmptiedByMoves(array $heldTitleIdsToRemove = []): Result
    {
        $empty = $this->emptyTitles();
        if ($empty->isFailure()) {
            return $empty;
        }
        ['candidates' => $candidates, 'held' => $held] = $empty->getValue();
        $kept = array_values(array_diff(array_column($held, 'id'), $heldTitleIdsToRemove));
        $titleIds = array_values(array_diff($candidates, $kept));
        if ($kept !== []) {
            $this->logger->info(sprintf(
                'Remove Empty Titles keeps %s that hold tags or choices a person made.',
                CountFormatter::withNoun(count($kept), 'title', 'titles'),
            ), LogCategory::forClass(self::class));
        }

        $fileIdsResult = $this->mediaFileRemovalRepository->collectFileIdsForTitles($titleIds);
        $this->resultHandler->log($fileIdsResult, __METHOD__);
        if ($fileIdsResult->isFailure()) {
            return $fileIdsResult;
        }

        return $this->purgeFileIds(
            $fileIdsResult->getValue(),
            'titles emptied by moves',
            $fileIdsResult->getValue(),
            $titleIds,
            match (true) {
                $candidates === [] => self::NOTHING_EMPTIED_BY_MOVES,
                $titleIds === [] => self::NOTHING_UNHELD_EMPTIED_BY_MOVES,
                default => '',
            },
        );
    }

    /**
     * Purges chosen titles with every file record they hold, live and removed, as Purge Scanned
     * Data purges a folder. The files on disk stay.
     *
     * `$before` runs first in the purge's transaction, so a caller can check the titles are
     * still the ones the person chose and roll the whole purge back when they are not.
     *
     * @param list<int> $titleIds
     * @param \Closure(): Result<mixed> $before
     * @return Result<array{
     *     files_deleted: int,
     *     mediainfo: int,
     *     mediamanager: int,
     *     mediaserver: int,
     *     events: int,
     *     last_run: int,
     *     job_files: int,
     *     items_deleted: int,
     *     entries_deleted: int,
     *     volumes_deleted: int,
     *     titles_deleted: int,
     *     people_deleted: int
     * }>
     */
    public function purgeTitles(array $titleIds, string $scopeLabel, \Closure $before): Result
    {
        $fileIdsResult = $this->mediaFileRemovalRepository->collectFileIdsForTitles($titleIds);
        $this->resultHandler->log($fileIdsResult, __METHOD__);
        if ($fileIdsResult->isFailure()) {
            return $fileIdsResult;
        }

        return $this->purgeFileIds(
            $fileIdsResult->getValue(),
            $scopeLabel,
            $fileIdsResult->getValue(),
            $titleIds,
            before: $before,
        );
    }

    /**
     * The titles Remove Empty Titles takes, and those among them that hold a person's tags or
     * choices, which it keeps unless the person checks them.
     *
     * A title is taken when every file row it holds was closed as moved or renamed, or when it
     * holds no file row at all, as a scan leaves a title whose files it placed in another title.
     * A title of the second kind that holds a person's work is left out altogether, so the dialog
     * neither counts nor names it, because nothing says its content is anywhere else.
     *
     * @return Result<array{candidates: list<int>, held: list<array{id: int, title: string, title_path: string, holds: list<string>}>}>
     */
    private function emptyTitles(): Result
    {
        $moved = $this->mediaIdentityPurgeRepository->collectTitleIdsEmptiedByMoves();
        $this->resultHandler->log($moved, __METHOD__);
        if ($moved->isFailure()) {
            return $moved;
        }
        $bare = $this->mediaIdentityPurgeRepository->collectTitleIdsWithoutFileRows();
        $this->resultHandler->log($bare, __METHOD__);
        if ($bare->isFailure()) {
            return $bare;
        }
        $heldMoved = $this->mediaIdentityPurgeRepository->findTitlesHoldingAPersonsWork($moved->getValue());
        $this->resultHandler->log($heldMoved, __METHOD__);
        if ($heldMoved->isFailure()) {
            return $heldMoved;
        }
        $heldBare = $this->mediaIdentityPurgeRepository->findTitlesHoldingAPersonsWork($bare->getValue());
        $this->resultHandler->log($heldBare, __METHOD__);
        if ($heldBare->isFailure()) {
            return $heldBare;
        }
        $unheldBare = array_diff($bare->getValue(), array_column($heldBare->getValue(), 'id'));

        return Result::successWithArray([
            'candidates' => array_values(array_unique([...$moved->getValue(), ...$unheldBare])),
            'held'       => $heldMoved->getValue(),
        ]);
    }

    /**
     * What {@see purgeTitlesEmptiedByMoves()} would remove, for the dialog that asks first.
     *
     * `titles` is what the user is agreeing to. `files` is the soft-deleted rows that go with
     * them, stated separately because the two numbers differ and a person reading "10 titles"
     * should not be surprised by a file count in the result.
     *
     * `mass` measures every candidate against the same `library.bulk_delete_guard_percent` the
     * orphan preview uses, so one threshold decides what counts as a large removal. Nothing
     * blocks here: the user is present and the click is the confirmation.
     *
     * `held` lists the titles that hold a person's tags or choices, which `titles` and `files`
     * leave out, because the removal keeps them unless the person checks them.
     *
     * @return Result<array{
     *     titles: int,
     *     files: int,
     *     held: list<array{id: int, title: string, title_path: string, holds: list<string>}>,
     *     live_total: int,
     *     percent: float,
     *     threshold_percent: int,
     *     mass: bool,
     *     refusal: string
     * }>
     */
    public function previewTitlesEmptiedByMoves(): Result
    {
        $empty = $this->emptyTitles();
        if ($empty->isFailure()) {
            return $empty;
        }
        ['candidates' => $candidates, 'held' => $held] = $empty->getValue();
        $titleIds = array_values(array_diff($candidates, array_column($held, 'id')));

        $fileIdsResult = $this->mediaFileRemovalRepository->collectFileIdsForTitles($titleIds);
        $this->resultHandler->log($fileIdsResult, __METHOD__);
        if ($fileIdsResult->isFailure()) {
            return $fileIdsResult;
        }

        $titleTotalResult = $this->mediaIdentityPurgeRepository->countTitles();
        $this->resultHandler->log($titleTotalResult, __METHOD__);
        if ($titleTotalResult->isFailure()) {
            return $titleTotalResult;
        }

        $assessment = $this->bulkDeletionGuard->assess(count($candidates), $titleTotalResult->getValue());

        return Result::successWithArray([
            'titles'            => count($titleIds),
            'files'             => count($fileIdsResult->getValue()),
            'held'              => $held,
            'live_total'        => $assessment->liveTotal,
            'percent'           => $assessment->percent(),
            'threshold_percent' => $assessment->thresholdPercent,
            'mass'              => $assessment->trips(),
            'refusal'           => $candidates === [] ? self::NOTHING_EMPTIED_BY_MOVES : '',
        ]);
    }

    /**
     * Removes a title whose files the user folded into another title, through Keep as One
     * Title in Metadata Matches.
     *
     * `$fold` runs first in the purge's transaction and moves the title's files onto the other
     * title's items. The purge then deletes the title's identity, which holds no file, and
     * `$then` runs last, before the commit, so the kept title can take the folder. A failure of
     * either rolls the whole fold back. A file left on the title keeps it, and `$then` fails on
     * the folder it still holds. See docs/MEDIA_IDENTITY.md "The one destructive path".
     *
     * It does not compact the search indexes. One title leaves a few delete markers, a merge
     * costs about 1.3 s on production's library, and `DatabaseOptimizeSystemTask` rebuilds them weekly.
     *
     * @param \Closure(): Result<mixed> $fold
     * @param \Closure(): Result<mixed> $then
     * @return Result<array{
     *     files_deleted: int,
     *     mediainfo: int,
     *     mediamanager: int,
     *     mediaserver: int,
     *     events: int,
     *     last_run: int,
     *     job_files: int,
     *     items_deleted: int,
     *     entries_deleted: int,
     *     volumes_deleted: int,
     *     titles_deleted: int,
     *     people_deleted: int
     * }>
     */
    public function purgeFoldedTitle(int $foldedTitleId, \Closure $fold, \Closure $then): Result
    {
        if ($foldedTitleId < 1) {
            return Result::invalidArgumentFailure('A folded title needs an ID.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->purgeFileIds([], 'title ' . $foldedTitleId . ' folded into another', [], [$foldedTitleId], before: $fold, after: $then, compactSearchIndex: false);
    }

    /**
     * The rows of each search index's table before a purge. A failed count leaves that index
     * out, and {@see SearchIndexCompactor::compactAfterRemoving()} then merges it.
     *
     * @return array<string, int>
     */
    private function searchIndexRowCounts(): array
    {
        $counts = $this->searchIndexCompactor->rowCounts();
        $this->resultHandler->log($counts, __METHOD__);

        return $counts->isSuccess() ? $counts->getValue() : [];
    }

    /**
     * Purges the scanned file data of every media_files row whose file_path no longer falls
     * under a configured library path, and every title whose `title_path` is empty.
     *
     * An orphan is the leftover of a library path changed or removed after its files were
     * scanned, and its identity rows stay. A file falling outside every configured library says
     * nothing about its title or episode identity, and identity is durable. See
     * docs/MEDIA_IDENTITY.md.
     *
     * A title with an empty `title_path` goes with its identity and every file on it, library
     * files included. Files registered outside every library joined it, and nothing can resolve
     * to it again, so its identity has no file to reconnect. The next scan finds a library file
     * that was on it and registers it under its own title.
     *
     * An install with no configured library path purges nothing, misfiled titles included,
     * and the message says why.
     *
     * @return Result<array{
     *     files_deleted: int,
     *     mediainfo: int,
     *     mediamanager: int,
     *     mediaserver: int,
     *     events: int,
     *     last_run: int,
     *     job_files: int,
     *     items_deleted: int,
     *     entries_deleted: int,
     *     volumes_deleted: int,
     *     titles_deleted: int,
     *     people_deleted: int
     * }>
     */
    public function purgeOrphanedFiles(): Result
    {
        $idsResult = $this->mediaFileRemovalRepository->collectOrphanedFileIds();
        $this->resultHandler->log($idsResult, __METHOD__);
        if ($idsResult->isFailure()) {
            return $idsResult;
        }
        if ($idsResult->getMessage() !== '') {
            return $this->purgeFileIds([], 'orphaned files', [], [], $idsResult->getMessage());
        }

        $titleIdsResult = $this->mediaIdentityPurgeRepository->collectMisfiledTitleIds();
        $this->resultHandler->log($titleIdsResult, __METHOD__);
        if ($titleIdsResult->isFailure()) {
            return $titleIdsResult;
        }
        $misfiledTitleIds = $titleIdsResult->getValue();

        $misfiledFilesResult = $this->mediaFileRemovalRepository->collectFileIdsForTitles($misfiledTitleIds);
        $this->resultHandler->log($misfiledFilesResult, __METHOD__);
        if ($misfiledFilesResult->isFailure()) {
            return $misfiledFilesResult;
        }
        $misfiledFileIds = $misfiledFilesResult->getValue();

        return $this->purgeFileIds(
            array_values(array_unique([...$idsResult->getValue(), ...$misfiledFileIds])),
            'orphaned files',
            $misfiledFileIds,
            $misfiledTitleIds,
        );
    }

    /**
     * What {@see purgeOrphanedFiles()} would remove, for the dialog that asks first.
     *
     * A purge of orphans is confirmed by a checkbox, and a checkbox reads the same whether the
     * run removes eleven files or the library, so the dialog states the share. `mass` is that
     * share measured against `library.bulk_delete_guard_percent`, the threshold this install
     * uses to decide a removal is too large to pass unremarked. Nothing here blocks, because
     * the user is present and an explicit action is the confirmation. It changes what the user
     * is agreeing to.
     *
     * `refusal` is non-empty when there is no scope to measure orphanhood against, and the
     * caller shows it instead of the dialog. `live_total` is the live library. `orphaned`
     * counts soft-deleted rows too, because that is what the purge removes, so the share errs
     * high, which is the direction a warning should err in.
     *
     * `misfiled_titles` counts the titles with an empty `title_path`. The rows on them that a
     * library claims are not orphans and are counted apart: `misfiled_library_files` for the
     * live ones the next scan registers again, and `misfiled_deleted_files` for the rest. The
     * share is measured against all three file counts.
     *
     * @return Result<array{
     *     orphaned: int,
     *     misfiled_titles: int,
     *     misfiled_library_files: int,
     *     misfiled_deleted_files: int,
     *     live_total: int,
     *     percent: float,
     *     threshold_percent: int,
     *     mass: bool,
     *     refusal: string
     * }>
     */
    public function previewOrphanedFiles(): Result
    {
        $countResult = $this->mediaFileRemovalRepository->countOrphanedFiles();
        $this->resultHandler->log($countResult, __METHOD__);
        if ($countResult->isFailure()) {
            return $countResult;
        }

        $liveTotalResult = $this->mediaFileScopeRepository->countLiveFiles();
        $this->resultHandler->log($liveTotalResult, __METHOD__);
        if ($liveTotalResult->isFailure()) {
            return $liveTotalResult;
        }

        $refusal = $countResult->getMessage();
        $misfiledTitleIds = [];
        $claimed = ['live' => 0, 'deleted' => 0];
        if ($refusal === '') {
            $titleIdsResult = $this->mediaIdentityPurgeRepository->collectMisfiledTitleIds();
            $this->resultHandler->log($titleIdsResult, __METHOD__);
            if ($titleIdsResult->isFailure()) {
                return $titleIdsResult;
            }
            $misfiledTitleIds = $titleIdsResult->getValue();

            $claimedResult = $this->mediaFileRemovalRepository->countClaimedFilesForTitles($misfiledTitleIds);
            $this->resultHandler->log($claimedResult, __METHOD__);
            if ($claimedResult->isFailure()) {
                return $claimedResult;
            }
            $claimed = $claimedResult->getValue();
        }

        $assessment = $this->bulkDeletionGuard->assess(
            $countResult->getValue() + $claimed['live'] + $claimed['deleted'],
            $liveTotalResult->getValue(),
        );

        return Result::successWithArray([
            'orphaned'               => $countResult->getValue(),
            'misfiled_titles'        => count($misfiledTitleIds),
            'misfiled_library_files' => $claimed['live'],
            'misfiled_deleted_files' => $claimed['deleted'],
            'live_total'             => $assessment->liveTotal,
            'percent'                => $assessment->percent(),
            'threshold_percent'      => $assessment->thresholdPercent,
            'mass'                   => $assessment->trips(),
            'refusal'                => $refusal,
        ]);
    }

    /**
     * Runs the scope's first-scan forgetting and logs it.
     *
     * @param \Closure(): Result<int> $forget
     * @return Result<int>
     */
    private function forgetFirstScans(\Closure $forget): Result
    {
        $forgotten = $forget();
        $this->resultHandler->log($forgotten, __METHOD__);

        return $forgotten;
    }

    /**
     * @param list<int> $fileIds Every media_files row to hard-delete.
     * @param list<int> $identityFileIds The rows among $fileIds whose items, entries, volumes
     *                            and titles are candidates for the ref-counted identity
     *                            delete. The other rows keep their identity, as an orphan does.
     * @param list<int> $scopeTitleIds Titles the scope owns, independent of which files
     *                            survive. Supplying these is what lets a re-run finish a
     *                            scope whose files an earlier under-deleting purge
     *                            already removed. Without them the empty-file guard
     *                            below returns all zeros and cleans nothing. The identity
     *                            delete runs when this or $identityFileIds is not empty.
     * @param string $nothingToPurgeMessage Why there was nothing to purge, when the caller
     *                            knows a reason worth telling the user. Carried on the
     *                            all-zeros result so the run's outcome can state it.
     * @param (\Closure(): Result<int>)|null $forgetFirstScans Clears the first-scan stamps of
     *                            the purged library paths, inside the purge's transaction,
     *                            and also when the scope held nothing to purge.
     * @param (\Closure(): Result<mixed>)|null $before Runs first inside the transaction, before
     *                            the candidates are read.
     * @param (\Closure(): Result<mixed>)|null $after Runs last inside the transaction, after
     *                            the identity delete.
     * @param bool $compactSearchIndex Merges or rebuilds the search indexes after a purge that succeeded.
     * @return Result<array{
     *     files_deleted: int,
     *     mediainfo: int,
     *     mediamanager: int,
     *     mediaserver: int,
     *     events: int,
     *     last_run: int,
     *     job_files: int,
     *     items_deleted: int,
     *     entries_deleted: int,
     *     volumes_deleted: int,
     *     titles_deleted: int,
     *     people_deleted: int
     * }>
     */
    private function purgeFileIds(
        array  $fileIds,
        string $scopeLabel,
        array  $identityFileIds,
        array  $scopeTitleIds,
        string $nothingToPurgeMessage = '',
        ?\Closure $forgetFirstScans = null,
        ?\Closure $before = null,
        ?\Closure $after = null,
        bool $compactSearchIndex = true,
    ): Result {
        $purgeIdentity = $identityFileIds !== [] || $scopeTitleIds !== [];

        if ($fileIds === [] && $scopeTitleIds === []) {
            $this->logger->debug(LogText::name($scopeLabel) . ' — nothing to purge.', LogCategory::forClass(self::class));
            $forgotten = $forgetFirstScans === null ? null : $this->forgetFirstScans($forgetFirstScans);
            if ($forgotten !== null && $forgotten->isFailure()) {
                return $forgotten;
            }

            return Result::successWithArray([
                'files_deleted'   => 0,
                'mediainfo'       => 0,
                'mediamanager'    => 0,
                'mediaserver'     => 0,
                'events'          => 0,
                'last_run'        => 0,
                'job_files'       => 0,
                'items_deleted'   => 0,
                'entries_deleted' => 0,
                'volumes_deleted' => 0,
                'titles_deleted'  => 0,
                'people_deleted'  => 0,
            ], $nothingToPurgeMessage, LogLevel::Debug);
        }

        $searchRowsBefore = $compactSearchIndex ? $this->searchIndexRowCounts() : [];

        $result = $this->mediaWriteTransaction->run(function () use ($fileIds, $scopeLabel, $purgeIdentity, $identityFileIds, $scopeTitleIds, $forgetFirstScans, $before, $after): Result {
            if ($before !== null) {
                $began = $before();
                $this->resultHandler->log($began, __METHOD__);
                if ($began->isFailure()) {
                    return $began;
                }
            }

            // 1. Collect the candidate identity ids before the files are deleted, which is
            //    needed only when identity rows are purged too.
            /** @var list<int> $itemIds */
            $itemIds = [];
            /** @var array{entry_ids: list<int>, title_ids: list<int>} $entryTitleIds */
            $entryTitleIds = ['entry_ids' => [], 'title_ids' => []];
            /** @var list<int> $volumeIds */
            $volumeIds = [];

            if ($purgeIdentity) {
                $itemIdsResult = $this->mediaFileRemovalRepository->getDistinctMediaItemIdsForFiles($identityFileIds);
                $this->resultHandler->log($itemIdsResult, __METHOD__);
                if ($itemIdsResult->isFailure()) {
                    return $itemIdsResult;
                }
                $itemIds = $itemIdsResult->getValue();

                $entryTitleResult = $this->mediaIdentityPurgeRepository->getDistinctEntryAndTitleIdsForItems($itemIds);
                $this->resultHandler->log($entryTitleResult, __METHOD__);
                if ($entryTitleResult->isFailure()) {
                    return $entryTitleResult;
                }
                $entryTitleIds = $entryTitleResult->getValue();
                // Titles the scope owns by path, whether or not a file survived to name
                // them, which is what lets a re-run finish a scope an earlier purge already
                // stripped of files.
                $entryTitleIds['title_ids'] = array_values(array_unique([...$entryTitleIds['title_ids'], ...$scopeTitleIds]));

                $volumeIdsResult = $this->mediaIdentityPurgeRepository->getDistinctVolumeIdsForEntries($entryTitleIds['entry_ids']);
                $this->resultHandler->log($volumeIdsResult, __METHOD__);
                if ($volumeIdsResult->isFailure()) {
                    return $volumeIdsResult;
                }
                $volumeIds = $volumeIdsResult->getValue();
            }

            // 2. Purge the Tier-1 tables mediainfo_*, mediamanager_files and mediaserver_files.
            $tier1Result = $this->regenerableCleaner->purgeForDeletedRows($fileIds);
            $this->resultHandler->log($tier1Result, __METHOD__);
            if ($tier1Result->isFailure()) {
                return $tier1Result;
            }
            /** @var array{mediainfo: int, mediamanager: int, mediaserver: int} $tier1Counts */
            $tier1Counts = $tier1Result->getValue();

            // 3. Durable per-file bookkeeping tied to these exact file ids. A trash entry stays,
            //    so it first takes what it reads from the rows this purge deletes.
            $carried = $this->mediaFileRemovalRepository->carryTrashRecordFacts($fileIds);
            $this->resultHandler->log($carried, __METHOD__);
            if ($carried->isFailure()) {
                return $carried;
            }

            $eventsResult = $this->mediaFileEventRepository->deleteByMediaFileIds($fileIds);
            $this->resultHandler->log($eventsResult, __METHOD__);
            if ($eventsResult->isFailure()) {
                return $eventsResult;
            }
            $eventsDeleted = $eventsResult->getValue();

            $snapshotsResult = $this->mediaInfoSnapshots->deleteByMediaFileIds($fileIds);
            $this->resultHandler->log($snapshotsResult, __METHOD__);
            if ($snapshotsResult->isFailure()) {
                return $snapshotsResult;
            }

            $lastRunResult = $this->taskFileHistory->deleteLastRunByMediaFileIds($fileIds);
            $this->resultHandler->log($lastRunResult, __METHOD__);
            if ($lastRunResult->isFailure()) {
                return $lastRunResult;
            }
            $lastRunDeleted = $lastRunResult->getValue();

            $jobFilesResult = $this->taskFileHistory->deleteJobFilesByMediaFileIds($fileIds);
            $this->resultHandler->log($jobFilesResult, __METHOD__);
            if ($jobFilesResult->isFailure()) {
                return $jobFilesResult;
            }
            $jobFilesDeleted = $jobFilesResult->getValue();

            // 4. Hard-delete the media_files rows themselves, and forget the first scans of
            //    the paths they came from, because the next scan reads every file anew.
            $filesDeletedResult = $this->mediaFileRemovalRepository->deleteFilesByIds($fileIds);
            $this->resultHandler->log($filesDeletedResult, __METHOD__);
            if ($filesDeletedResult->isFailure()) {
                return $filesDeletedResult;
            }
            $filesDeleted = $filesDeletedResult->getValue();
            if ($forgetFirstScans !== null) {
                $forgotten = $this->forgetFirstScans($forgetFirstScans);
                if ($forgotten->isFailure()) {
                    return $forgotten;
                }
            }

            // 5. Ref-counted delete of the orphaned identity rows, items first, then
            //    entries, volumes and titles. A scope with no identity candidates skips it
            //    and keeps identity durable.
            $itemsDeleted = 0;
            $entriesDeleted = 0;
            $volumesDeleted = 0;
            $titlesDeleted = 0;
            $peopleDeleted = 0;

            if ($purgeIdentity) {
                // Widen the item candidates to everything these titles own, so a stray that
                // was already file-less before this purge started is reaped too. Otherwise it
                // keeps its title alive on the media_items guard and no later purge revisits
                // it, because no surviving file names it.
                $allItemIdsResult = $this->mediaIdentityPurgeRepository->getAllItemIdsForTitles($entryTitleIds['title_ids']);
                $this->resultHandler->log($allItemIdsResult, __METHOD__);
                if ($allItemIdsResult->isFailure()) {
                    return $allItemIdsResult;
                }
                $itemIds = array_values(array_unique([...$itemIds, ...$allItemIdsResult->getValue()]));

                $itemsDeletedResult = $this->mediaIdentityPurgeRepository->deleteOrphanedMediaItems($itemIds);
                $this->resultHandler->log($itemsDeletedResult, __METHOD__);
                if ($itemsDeletedResult->isFailure()) {
                    return $itemsDeletedResult;
                }
                $itemsDeleted = $itemsDeletedResult->getValue();

                // With the items gone, a title that kept none of them is a title this scope
                // owned outright. Its entries and volumes are swept whole, including the ones
                // no file ever matched, which are invisible to the media_entry_items walk
                // above and are what left a purged library holding its Servarr and
                // media-server skeleton. A title that kept an item belongs to a library that
                // was not purged and is skipped.
                $itemlessResult = $this->mediaIdentityPurgeRepository->getEntryAndVolumeIdsForItemlessTitles($entryTitleIds['title_ids']);
                $this->resultHandler->log($itemlessResult, __METHOD__);
                if ($itemlessResult->isFailure()) {
                    return $itemlessResult;
                }
                $itemless = $itemlessResult->getValue();
                $entryTitleIds['entry_ids'] = array_values(array_unique([...$entryTitleIds['entry_ids'], ...$itemless['entry_ids']]));
                $volumeIds = array_values(array_unique([...$volumeIds, ...$itemless['volume_ids']]));

                $entriesDeletedResult = $this->mediaIdentityPurgeRepository->deleteOrphanedMediaEntries($entryTitleIds['entry_ids']);
                $this->resultHandler->log($entriesDeletedResult, __METHOD__);
                if ($entriesDeletedResult->isFailure()) {
                    return $entriesDeletedResult;
                }
                $entriesDeleted = $entriesDeletedResult->getValue();

                $volumesDeletedResult = $this->mediaIdentityPurgeRepository->deleteOrphanedMediaVolumes($volumeIds);
                $this->resultHandler->log($volumesDeletedResult, __METHOD__);
                if ($volumesDeletedResult->isFailure()) {
                    return $volumesDeletedResult;
                }
                $volumesDeleted = $volumesDeletedResult->getValue();

                $titlesDeletedResult = $this->mediaIdentityPurgeRepository->deleteOrphanedMediaTitles($entryTitleIds['title_ids']);
                $this->resultHandler->log($titlesDeletedResult, __METHOD__);
                if ($titlesDeletedResult->isFailure()) {
                    return $titlesDeletedResult;
                }
                $titlesDeleted = $titlesDeletedResult->getValue();

                // The credits died with their titles and entries above, so the people they
                // named are unreferenced scanned data. The sweep is global, because a person
                // spans titles and a surviving credit anywhere keeps them.
                $peopleDeletedResult = $this->peopleRepository->deleteUnreferencedPeople();
                $this->resultHandler->log($peopleDeletedResult, __METHOD__);
                if ($peopleDeletedResult->isFailure()) {
                    return $peopleDeletedResult;
                }
                $peopleDeleted = $peopleDeletedResult->getValue();
            }

            if ($after !== null) {
                $ended = $after();
                $this->resultHandler->log($ended, __METHOD__);
                if ($ended->isFailure()) {
                    return $ended;
                }
            }

            $this->logger->info(sprintf(
                '%s purge complete. Removed %d files and %d titles from the library.',
                LogText::name($scopeLabel),
                $filesDeleted,
                $titlesDeleted,
            ), LogCategory::forClass(self::class));
            $this->logger->debug(sprintf(
                '%s purge also removed %d items, %d entries, %d volumes, %d people, %d events, %d last-run rows and %d job file rows.',
                LogText::name($scopeLabel),
                $itemsDeleted,
                $entriesDeleted,
                $volumesDeleted,
                $peopleDeleted,
                $eventsDeleted,
                $lastRunDeleted,
                $jobFilesDeleted,
            ), LogCategory::forClass(self::class));

            return Result::successWithArray([
                'files_deleted'   => $filesDeleted,
                'mediainfo'       => $tier1Counts['mediainfo'],
                'mediamanager'    => $tier1Counts['mediamanager'],
                'mediaserver'     => $tier1Counts['mediaserver'],
                'events'          => $eventsDeleted,
                'last_run'        => $lastRunDeleted,
                'job_files'       => $jobFilesDeleted,
                'items_deleted'   => $itemsDeleted,
                'entries_deleted' => $entriesDeleted,
                'volumes_deleted' => $volumesDeleted,
                'titles_deleted'  => $titlesDeleted,
                'people_deleted'  => $peopleDeleted,
            ]);
        });

        if ($compactSearchIndex && $result !== null && $result->isSuccess()) {
            // Deleting identity rows fires the FTS triggers, and each writes a delete
            // marker that grows the index. See SearchIndexCompactor. It runs outside the
            // transaction, because compaction is maintenance and must not widen the window
            // the purge holds the write lock, and because its failure must not roll back a
            // purge that succeeded. It is logged rather than returned.
            $this->searchIndexCompactor->compactAfterRemoving($searchRowsBefore)->log($this->resultHandler, __METHOD__);
        }

        return $result ?? Result::databaseFailure(LogText::name($scopeLabel) . ': purge transaction returned null.')->withCategory(LogCategory::forClass(self::class));
    }
}
