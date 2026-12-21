<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\TrashCopyRole;
use App\Library\Paths\TitlePathResolver;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\Services\LiveFileRegistrar;
use App\Library\Services\ProcessedFileLineageService;
use App\Library\Services\ReturningFiles;
use App\Library\ValueObjects\MovedEpisodes;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaManager\FileRecords\KeptFileRecords;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Plexmatch\PlexmatchUpkeep;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\MediaMutationFact;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;

/**
 * Owns the database identity transitions that follow a processed batch and enforces the
 * output-identity contract for file-mutating tasks.
 *
 * An item's identity transitions in exactly two ways, and each is derived from a fact the
 * orchestrator can trust rather than a path a task re-derived by hand:
 *
 *  - Replace, derived from the {@see \App\MediaProcessing\Pipeline\Models\FileReplacement} that
 *    {@see \App\MediaProcessing\Pipeline\Services\FileInstaller} records on the item when it
 *    installs or renames the file. A task never declares a replacement path, so a rename
 *    cannot be lost: the installed path is captured at the choke point.
 *  - Move, Trash or Add, declared by the task through an OutputFile, because the
 *    destination is something the task knows and the installer does not: a clean-name
 *    rename, a trash move, an extracted sidecar.
 *
 * The contract: an item whose outcome is marked `changed` must carry evidence for that
 * claim. That is a recorded replacement, a declared fate output, or, for a change that
 * landed on the records about the file rather than on the file, at least one
 * {@see \App\Tasks\Batch\Results\MetadataChangeFact}. Otherwise the item is marked errored,
 * which turns a downstream no-op into an attributable failure. A declared Move or Add path
 * that does not exist on disk is the same class of failure.
 *
 * Metadata counts as evidence because `changed` means the task accomplished its intended
 * durable change rather than that bytes moved (see {@see ProcessOutcome}). A Servarr tag, a
 * corrected language or a written mediainfo sidecar leaves the file's identity untouched,
 * so those items pass through here with no transition to apply.
 *
 * The orchestrator owns these transitions rather than the individual task, so every task
 * gets consistent lineage and mediainfo repopulation. Per-run state, the run-history id
 * map, is passed in.
 */
class OutputFileReconciler
{
    /**
     * The item data that names the `media_file_id` of the file an item went to the trash with,
     * such as the video an NFO file of Delete Title went with, so the item's own row takes no
     * trash entry here and the batch records its copy as trashed with that file, through
     * {@see \App\Library\Files\TrashedWithMoves}, once the title's files may stay in the trash.
     */
    public const string TRASHED_WITH_ITEM = '__trashedWith';

    /**
     * The item value of a file that a move brings back into the library it left: the modified time the
     * library held for it, see {@see ReturningFiles}.
     */
    public const string TAKEN_BACK_ITEM = '__takenBack';

    /**
     * The new rows of this batch whose old rows held a detailed MediaInfo read, which
     * {@see repopulateMediaInfo()} reads in detail and then forgets.
     *
     * @var list<int>
     */
    private array $readInDetail = [];

    public function __construct(
        private readonly ProcessedFileLineageService $processedFileLineageService,
        private readonly MediaFileRepository         $mediaFileRepository,
        private readonly MediaFileLifecycleRepository $mediaFileLifecycleRepository,
        private readonly LiveFileRegistrar           $liveFileRegistrar,
        private readonly RegenerableFileDataCleaner  $regenerableCleaner,
        private readonly MediaInfoService            $mediainfoService,
        private readonly TitlePathResolver           $titlePathResolver,
        private readonly MediaManagerSatelliteRepository      $mediaManagerSatelliteRepository,
        private readonly ResultHandler               $resultHandler,
        private readonly LoggerInterface              $logger,
        private readonly PlexmatchUpkeep              $plexmatchUpkeep,
        private readonly ?MediaFileReleaseRepository $mediaFileReleaseRepository = null,
        private readonly ?RenumberedFilesFollowUp   $renumberedFiles = null,
        private readonly ?ReturningFiles            $returningFiles = null,
        /**
         * Keeps what Sonarr, Radarr, or Lidarr recorded for a file that a task replaced with its output at another path.
         * Optional for the tests that need none, and the container names it.
         */
        private readonly ?KeptFileRecords           $fileRecords = null,
    ) {}

    /**
     * Post-batch sync: apply each item's identity transition, either Replace from the
     * recorded install or a declared Move, Trash or Add, enforce the output contract, mutate
     * $runHistoryIds with the input and output transitions, and return the media_file_ids
     * whose mediainfo must be refreshed.
     *
     * Each successfully reconciled item that produced a durable change also appends one or
     * more {@see MediaMutationFact} to $mutationFacts, the typed post-persistence record the
     * row-mutation layer maps to a browser action. An item that errors on a contract
     * violation, or produces no durable change, appends nothing, so a fact never exists for
     * an evaluated no-effect, skipped or failed item.
     *
     * @param TaskRunFile[] $taskRunFiles
     * @param array<int, array{inputId: int|null, outputId: int|null}> $runHistoryIds
     * @param MediaMutationFact[] $mutationFacts appended to in place (out-param)
     * @return int[] media_file_ids to repopulate mediainfo for
     */
    public function reconcile(array $taskRunFiles, BatchContext $batchContext, array &$runHistoryIds, array &$mutationFacts = []): array
    {
        /** @var int[] $mediaFileIdsToRepopulate */
        $mediaFileIdsToRepopulate = [];
        /** @var list<array{oldPath: string, newPath: string, places?: array<string, string>}> $renames */
        $renames = [];
        /** @var array<int, MovedEpisodes> $movedEpisodes The episodes each file that went to others had and has, by its row now. */
        $movedEpisodes = [];
        $takenOver = $this->rowsOfNamesTakenOver($taskRunFiles, $batchContext);
        foreach ($taskRunFiles as $taskRunFile) {
            /** @var string|null $originalPathRaw */
            $originalPathRaw = $taskRunFile->getItemDataValue('__originalPath');
            $originalPath = is_string($originalPathRaw) && $originalPathRaw !== ''
                ? $originalPathRaw
                : $taskRunFile->getRealPath();

            $replacement = $taskRunFile->getReplacement();
            $outcome = $batchContext->getOutcome($taskRunFile) ?? ProcessOutcome::evaluated();

            // Partition the declared outputs: a fate (Move or Trash), an Add (sidecar or
            // independent), or a TrashConsumed, an auxiliary file the item absorbed that is
            // soft-deleted by path and allowed alongside a recorded replacement. Replace is
            // never declared; it is derived from the recorded install below.
            $fateOutputs = [];
            $addOutputs = [];
            $consumedOutputs = [];
            $untrackedOutputs = [];
            $auxiliaryMoves = [];
            foreach ($outcome->outputs as $of) {
                if ($of->kind === OutputKind::Add || $of->kind === OutputKind::AddIndependent) {
                    $addOutputs[] = $of;
                } elseif ($of->kind === OutputKind::TrashConsumed || $of->kind === OutputKind::TrashJoined) {
                    $consumedOutputs[] = $of;
                } elseif ($of->kind === OutputKind::MoveAuxiliary) {
                    $auxiliaryMoves[] = $of;
                } elseif ($of->kind === OutputKind::AddUntracked) {
                    $untrackedOutputs[] = $of;
                } else {
                    $fateOutputs[] = $of;
                }
            }
            // The sidecars an install renamed follow it as declared auxiliary moves do. They run
            // after the consumed outputs, so a sidecar the item consumed is no longer live.
            if ($replacement !== null) {
                $auxiliaryMoves = [...$auxiliaryMoves, ...OutputFile::movedSidecars($replacement->sidecarMoves)];
            }

            $fateHandled = false;

            // Per-item mutation-fact accumulators. The source's own replace, rename or move
            // fate resolves to $primaryFact directly. A Trash fate is deferred to
            // $trashedSourceId so it can be coalesced with independent adds into one split
            // fact once the adds are known.
            $primaryFact = null;
            $trashedSourceId = null;
            /** @var int[] $independentNewIds */
            $independentNewIds = [];
            /** @var int[] $sidecarNewIds */
            $sidecarNewIds = [];
            /**
             * The new files cut from another file of the item, such as a split's part subtitles,
             * each with the id of the file it was cut from, or null when that file was not tracked.
             *
             * @var list<array{int, int|null}> $cutNewIds
             */
            $cutNewIds = [];
            /** @var int[] $consumedRemovedIds */
            $consumedRemovedIds = [];
            /** @var array<int, string> $consumedPaths The path each of them had. */
            $consumedPaths = [];
            /** @var list<MediaMutationFact> $auxiliaryFacts */
            $auxiliaryFacts = [];

            // Replace: derived from the recorded install transition.
            if ($replacement !== null) {
                if ($fateOutputs !== []) {
                    $this->markContractError($taskRunFile, $batchContext, sprintf(
                        'recorded a file replacement and declared a %s output. A task that installs a new version must not also declare a fate output',
                        $fateOutputs[0]->kind->value,
                    ), $originalPath);
                    continue;
                }
                $newId = $this->applyReplacement($taskRunFile, $originalPath, $replacement->installedPath, $replacement->trashPath, $runHistoryIds);
                if ($newId === null) {
                    // The install happened on disk but the lineage write failed, so the old
                    // to new identity was never recorded. It surfaces as a contract error
                    // rather than a clean success, which would leave the database with no
                    // lineage and no visible failure.
                    $this->markContractError(
                        $taskRunFile,
                        $batchContext,
                        'recorded a file replacement but the lineage write failed. The old-to-new identity is not recorded',
                        $originalPath,
                    );
                    continue;
                }
                $mediaFileIdsToRepopulate[] = $newId;
                $fateHandled = true;
                $renames[] = ['oldPath' => $originalPath, 'newPath' => $replacement->installedPath];
                // The media manager still records the old path, and its library scan would make the new file a record
                // of its own, so the new file is to have the record of the file it replaced. A join replaces every
                // part, and the media manager may list another part than the first, whose path the joined file takes.
                $laterParts = array_values(array_map(static fn(OutputFile $part): string => $part->path, array_filter($consumedOutputs, static fn(OutputFile $part): bool => $part->kind === OutputKind::TrashJoined)));
                if ($replacement->installedPath !== $originalPath || $laterParts !== []) {
                    $this->fileRecords?->keepReplaced($originalPath, $replacement->installedPath, $laterParts)->log($this->resultHandler, __METHOD__);
                }
                // A path change on the install means the file was renamed as well as
                // rewritten. An identical path is an in-place content replacement.
                $oldId = $runHistoryIds[spl_object_id($taskRunFile)]['inputId'] ?? null;
                if ($oldId !== null && $oldId > 0) {
                    $primaryFact = $replacement->installedPath !== $originalPath
                        ? MediaMutationFact::renamed($oldId, $newId)
                        : MediaMutationFact::contentReplaced($oldId, $newId);
                }
                // Inverse of the contract check: an install was recorded but the task did
                // not mark the item changed. The install record wins and the derived
                // lineage proceeds, and the mismatch is reported so a task that mutates a
                // file without reporting it is not trusted unexamined.
                if (!$outcome->changed) {
                    $this->logger->warning(sprintf(
                        'recorded a file replacement but the file was not marked changed: %s. '
                        . 'Processing continues with the derived lineage because the install record is physical evidence.',
                        LogText::name(basename($originalPath)),
                    ), LogCategory::forClass(self::class));
                }
            } elseif (count($fateOutputs) > 1) {
                $this->markContractError($taskRunFile, $batchContext, sprintf(
                    'declared %s fate outputs. At most one is expected',
                    CountFormatter::format(count($fateOutputs)),
                ), $originalPath);
                continue;
            } elseif ($fateOutputs !== []) {
                $fateHandled = $this->applyFateOutput(
                    $taskRunFile,
                    $batchContext,
                    $fateOutputs[0],
                    $originalPath,
                    $runHistoryIds,
                    $mediaFileIdsToRepopulate,
                    $movedEpisodes,
                );
                if (!$fateHandled) {
                    // A declared fate output that could not be applied, through a dead path
                    // or a missing id, has already marked the item errored.
                    continue;
                }
                $ids = $runHistoryIds[spl_object_id($taskRunFile)] ?? [];
                if ($fateOutputs[0]->kind === OutputKind::Move) {
                    $renames[] = ['oldPath' => $originalPath, 'newPath' => $fateOutputs[0]->path, 'places' => $fateOutputs[0]->plexPlaces];
                    $moveOld = $ids['inputId'] ?? null;
                    $moveNew = $ids['outputId'] ?? null;
                    if ($moveNew !== null && $moveNew > 0 && $taskRunFile->getItemDataValue(self::TAKEN_BACK_ITEM) !== null) {
                        // An open table held no row of the file, so it gets one, with its folder.
                        $primaryFact = MediaMutationFact::independentAdded($moveNew);
                    } elseif ($moveOld !== null && $moveOld > 0 && $moveNew !== null && $moveNew > 0) {
                        $primaryFact = MediaMutationFact::relocated($moveOld, $moveNew, $originalPath, $fateOutputs[0]->path);
                    } elseif ($moveOld !== null && $moveOld > 0 && $moveNew === null) {
                        // The library holds no row of the file any more, so an open table lets it go.
                        $primaryFact = MediaMutationFact::movedOutOfEveryLibrary($moveOld, $originalPath);
                    }
                } else {
                    // Trash: resolved below to a plain trash or a one-to-many split, once
                    // the independent adds are known.
                    $trashedSourceId = $ids['inputId'] ?? null;
                }
            }

            // Add outputs: register each as a new media record.
            foreach ($addOutputs as $addOutput) {
                if (!is_file(WindowsLongPath::forPhp($addOutput->path))) {
                    $this->markContractError($taskRunFile, $batchContext, sprintf(
                        'declared an %s output that does not exist on disk: %s',
                        $addOutput->kind->value,
                        $addOutput->path,
                    ), $originalPath);
                    continue 2;
                }
                if ($addOutput->kind === OutputKind::AddIndependent) {
                    // The file it was cut from is read first, while the consumed outputs below
                    // have not retired it yet. A read the database did not answer is logged, and
                    // the new file is then recorded without the file it was cut from.
                    $cutFromRead = $addOutput->fromPath === null ? null
                        : $this->mediaFileRepository->findLiveFileByPath($addOutput->fromPath)->log($this->resultHandler, __METHOD__);
                    $cutFrom = $cutFromRead === null || $cutFromRead->isFailure() ? null
                        : RowCast::int($cutFromRead->getValue()['media_file_id'] ?? 0);
                    $newId = $this->registerIndependentFile($addOutput->path);
                    if ($newId > 0) {
                        $mediaFileIdsToRepopulate[] = $newId;
                        // A file cut from another file of the item, such as a part's subtitle, is
                        // no part of a split, whose new rows are the parts the source became.
                        if ($addOutput->fromPath === null) {
                            $independentNewIds[] = $newId;
                        } else {
                            $cutNewIds[] = [$newId, $cutFrom !== null && $cutFrom > 0 ? $cutFrom : null];
                        }
                    }
                } else {
                    $newId = $this->registerSidecarFile($taskRunFile, $addOutput->path);
                    if ($newId > 0) {
                        $mediaFileIdsToRepopulate[] = $newId;
                        $sidecarNewIds[] = $newId;
                    }
                }
            }

            // TrashConsumed outputs: soft-delete each auxiliary file's row by path. Allowed
            // alongside a replacement, and an untracked path is not an error.
            foreach ($consumedOutputs as $consumed) {
                $removed = $this->applyConsumedTrash($taskRunFile, $consumed);
                if ($removed->isFailure()) {
                    $this->markDatabaseSilent($taskRunFile, $batchContext, $consumed->path, $originalPath);
                    continue;
                }
                $removedId = $removed->getValue();
                if ($removedId !== null) {
                    $consumedRemovedIds[] = $removedId;
                    $consumedPaths[$removedId] = $consumed->path;
                }
            }

            // Auxiliary moves: each tracked sidecar's row follows it to its new path. An
            // untracked sidecar has no row to move.
            foreach ($auxiliaryMoves as $auxiliaryMove) {
                $applied = $this->applyAuxiliaryMove($auxiliaryMove, $takenOver, $mediaFileIdsToRepopulate);
                if ($applied->isFailure()) {
                    $this->markDatabaseSilent($taskRunFile, $batchContext, $auxiliaryMove->fromPath ?? $auxiliaryMove->path, $originalPath);
                    continue;
                }
                $fact = $applied->getValue();
                if ($fact !== null) {
                    $auxiliaryFacts[] = $fact;
                }
            }

            // Untracked outputs: evidence, and nothing to record. The file is real and
            // outside every library, so there is no row to create and no identity to
            // resolve. It is named in the log because the run changed something the library
            // does not show.
            foreach ($untrackedOutputs as $untracked) {
                $this->logger->verbose(sprintf(
                    'Untracked output (outside every library, no row created): %s',
                    LogText::path($untracked->path),
                ), LogCategory::forClass(self::class));
            }

            // Contract enforcement: changed with no evidence at all. Metadata facts are
            // evidence in their own right, because the change landed on the Servarr record
            // or a sidecar, so there is no replacement to record and no output to declare,
            // and demanding one would turn every tagged file into an error.
            if (!$fateHandled
                && $addOutputs === []
                && $consumedOutputs === []
                && $untrackedOutputs === []
                && $auxiliaryMoves === []
                && $outcome->changed
                && !$outcome->hasMetadataChanges()) {
                $this->markContractError(
                    $taskRunFile,
                    $batchContext,
                    'reported a changed file but recorded no replacement, declared no output, and carried no metadata change',
                    $originalPath,
                );
                continue;
            }

            // Assemble the typed mutation facts for this reconciled item. A deferred Trash
            // fate becomes a split, the source consumed into the new rows, when independent
            // adds accompanied it, and a plain trash otherwise.
            if ($trashedSourceId !== null && $trashedSourceId > 0) {
                if ($independentNewIds !== []) {
                    // The subtitles the split consumed and cut go with it, so its event names them.
                    $primaryFact = MediaMutationFact::splitIntoIndependent(
                        $trashedSourceId,
                        $independentNewIds,
                        $consumedRemovedIds,
                        array_map(static fn(array $cut): int => $cut[0], $cutNewIds),
                    );
                    $independentNewIds = [];
                } else {
                    $primaryFact = MediaMutationFact::trashed($trashedSourceId, $originalPath);
                }
            }
            if ($primaryFact !== null) {
                $mutationFacts[] = $primaryFact;
            }
            // Each add names the run's file it was made from, so the file's row offers it.
            $madeFrom = $runHistoryIds[spl_object_id($taskRunFile)]['inputId'] ?? $taskRunFile->getMediaFileId();
            foreach ($independentNewIds as $addedId) {
                $mutationFacts[] = MediaMutationFact::independentAdded($addedId)->madeFrom($madeFrom);
            }
            foreach ($cutNewIds as [$addedId, $cutFrom]) {
                $mutationFacts[] = MediaMutationFact::independentAdded($addedId, $cutFrom)->madeFrom($madeFrom);
            }
            foreach ($sidecarNewIds as $addedId) {
                $mutationFacts[] = MediaMutationFact::sidecarAdded($addedId)->madeFrom($madeFrom);
            }
            foreach ($consumedRemovedIds as $removedId) {
                $mutationFacts[] = MediaMutationFact::auxConsumed($removedId, $consumedPaths[$removedId] ?? null);
            }
            array_push($mutationFacts, ...$auxiliaryFacts);
        }
        $this->plexmatchUpkeep->afterMoves($renames);
        // Once every row of the batch has moved, because files can swap their episodes.
        $this->renumberedFiles?->after($movedEpisodes);

        return $mediaFileIdsToRepopulate;
    }

    /**
     * Register an OutputKind::Add output, a new file of the source's identity, such as a subtitle
     * extracted from an episode, whose line names the source's video, or an audio track Extract
     * Audio writes beside its video, which gets a line of its own linked to the same episodes. Returns the
     * new media_file_id, or 0 on a logged failure.
     */
    private function registerSidecarFile(TaskRunFile $taskRunFile, string $path): int
    {
        $sourceId = $taskRunFile->getMediaFileId();
        if ($sourceId === null) {
            $this->logger->warning('Add output cannot be registered because there is no source media_file_id.', LogCategory::forClass(self::class));
            return 0;
        }
        $addResult = $this->processedFileLineageService->recordAddedFile($sourceId, $path);
        if ($addResult->isFailure()) {
            $this->logger->warning('Add output registration failed: ' . $addResult->getMessage(), LogCategory::forClass(self::class));
            return 0;
        }
        /** @var array{new_media_file_id?: int} $data */
        $data = $addResult->getValue();
        $newId = $data['new_media_file_id'] ?? 0;
        if ($newId > 0) {
            $this->logger->verbose(sprintf(
                'Add output registered: %s (source=%d new=%d)',
                LogText::name(basename($path)),
                $sourceId,
                $newId,
            ), LogCategory::forClass(self::class));
        }
        return $newId;
    }

    /**
     * Records a file that moved out of every library, as the Undo of an import takes a file back to
     * the folder it was dropped from: its record goes as moved, and no record is made at a path no
     * library holds, as none is for any other output there. Its title and items stay, because a
     * file that leaves never deletes them.
     *
     * @param array<int, array{inputId: int|null, outputId: int|null}> $runHistoryIds
     */
    private function recordMovedOutOfEveryLibrary(TaskRunFile $taskRunFile, BatchContext $batchContext, int $oldId, string $originalPath, string $newPath, array &$runHistoryIds): bool
    {
        $deleted = $this->mediaFileLifecycleRepository->softDeleteFile($oldId, DbClock::now(), DeleteReason::MOVED)->log($this->resultHandler, __METHOD__);
        if ($deleted->isFailure()) {
            $this->markDatabaseSilent($taskRunFile, $batchContext, $newPath, $originalPath);

            return false;
        }
        $runHistoryIds[spl_object_id($taskRunFile)] = ['inputId' => $oldId, 'outputId' => null];
        $this->logger->verbose('File moved out of every library, so it has no record there: ' . LogText::path($newPath), LogCategory::forClass(self::class));

        return true;
    }

    /**
     * Records a file that came back to the library from outside, under the record it had there, see
     * {@see ReturningFiles::takeBack()}. A library made of the folder it was in can hold a row there,
     * which a scan wrote since the run was launched, and that row closes as moved.
     *
     * @param array<int, array{inputId: int|null, outputId: int|null}> $runHistoryIds
     * @param int[] $mediaFileIdsToRepopulate
     */
    private function recordTakenBack(TaskRunFile $taskRunFile, BatchContext $batchContext, int $heldMtime, string $originalPath, string $newPath, array &$runHistoryIds, array &$mediaFileIdsToRepopulate): bool
    {
        $outside = $this->mediaFileRepository->findLiveFileByPath(PathNormalizer::normalize($originalPath))->log($this->resultHandler, __METHOD__);
        $outsideId = $outside->isSuccess() ? RowCast::int($outside->getValue()['media_file_id'] ?? 0) : 0;
        if ($outsideId > 0) {
            $this->mediaFileLifecycleRepository->softDeleteFile($outsideId, DbClock::now(), DeleteReason::MOVED)->log($this->resultHandler, __METHOD__);
            $this->regenerableCleaner->purgeByMediaFileIds([$outsideId])->log($this->resultHandler, __METHOD__);
        }
        $mediaFileId = $this->returningFiles?->takeBack($newPath, $heldMtime) ?? 0;
        if ($mediaFileId < 1) {
            $this->markDatabaseSilent($taskRunFile, $batchContext, $newPath, $originalPath);

            return false;
        }
        $runHistoryIds[spl_object_id($taskRunFile)] = ['inputId' => $mediaFileId, 'outputId' => $mediaFileId];
        // MediaInfo that still describes the file is kept, and a file that has none is read.
        $mediaFileIdsToRepopulate[] = $mediaFileId;
        $this->reattachResolver($taskRunFile, $newPath);

        return true;
    }

    /**
     * Register an OutputKind::AddIndependent file, a new file that resolves its own durable
     * identity rather than the source's. It is used when a task produces distinct media,
     * such as the per-episode files split out of a multi-episode file, where each episode is
     * its own media_item. It registers the file like a scan-discovered one through
     * {@see LiveFileRegistrar}, an episode-aware find-or-create, so the outputs do not
     * collapse onto the source's single item. Each starts a line of versions of its own, because it
     * is a new file, and its `media_file_events` row from the source says where it came from. Returns the new media_file_id, or 0 on a
     * logged failure or for an output outside every library, which gets no row.
     */
    private function registerIndependentFile(string $path): int
    {
        $titlePath = $this->titlePathResolver->getTitlePath($path);
        if ($titlePath === '') {
            $this->logger->notice('Independent output is outside every library, no row created: ' . LogText::path($path), LogCategory::forClass(self::class));
            return 0;
        }
        $row = $this->liveFileRegistrar->register($path, $titlePath, startsLine: true);
        if ($row === null) {
            $this->logger->warning('Independent add registration failed: ' . LogText::path($path), LogCategory::forClass(self::class));
            return 0;
        }
        $newId = RowCast::int($row['media_file_id'] ?? null);
        if ($newId > 0) {
            $this->logger->verbose(sprintf(
                'Independent output registered: %s (new=%d)',
                LogText::name(basename($path)),
                $newId,
            ), LogCategory::forClass(self::class));
        }
        return $newId;
    }

    /**
     * Record an old-to-new replacement in the database from the installed path, update the
     * run-history id map, and re-attach the identity resolver to the new path. Returns the
     * new media_file_id to repopulate, or null on a lineage failure.
     *
     * $trashedPath is the installer's record of where it parked the original. It is the only
     * durable way back to it, so it is persisted on the soft-deleted row.
     *
     * @param array<int, array{inputId: int|null, outputId: int|null}> $runHistoryIds
     */
    private function applyReplacement(TaskRunFile $taskRunFile, string $originalPath, string $installedPath, ?string $trashedPath, array &$runHistoryIds): ?int
    {
        // Pass the frozen pre-batch input id, seeded before processing and so immune to any
        // path or identity mutation during the batch, so the lineage service resolves the
        // old row by durable id rather than an exact path match.
        $frozenInputId = $runHistoryIds[spl_object_id($taskRunFile)]['inputId'] ?? null;
        $lineageResult = $this->processedFileLineageService->recordProcessedReplacement(
            $originalPath,
            $installedPath,
            'processed',
            'processor',
            null,
            $frozenInputId,
            $trashedPath,
            false,
        );
        if ($lineageResult->isFailure()) {
            $this->logger->warning('Replacement lineage failed: ' . $lineageResult->getMessage(), LogCategory::forClass(self::class));
            return null;
        }

        /** @var array{old_media_file_id: int, new_media_file_id: int} $ids */
        $ids = $lineageResult->getValue();
        $runHistoryIds[spl_object_id($taskRunFile)] = [
            'inputId'  => $ids['old_media_file_id'],
            'outputId' => $ids['new_media_file_id'],
        ];
        $this->carryOverMediaManagerMetadata(
            $ids['old_media_file_id'],
            $ids['new_media_file_id'],
            $originalPath,
            $installedPath,
        );
        $this->reattachResolver($taskRunFile, $installedPath);
        $this->logger->verbose(sprintf(
            'File replaced: %s to %s (old=%d new=%d)',
            LogText::name(basename($originalPath)),
            LogText::name(basename($installedPath)),
            $ids['old_media_file_id'],
            $ids['new_media_file_id'],
        ), LogCategory::forClass(self::class));

        return $ids['new_media_file_id'];
    }

    /**
     * Apply a declared Move or Trash output. Returns true when the transition was recorded,
     * and false, after marking the item errored, when it could not be.
     *
     * @param array<int, array{inputId: int|null, outputId: int|null}> $runHistoryIds
     * @param int[] $mediaFileIdsToRepopulate
     * @param array<int, MovedEpisodes> $movedEpisodes
     */
    private function applyFateOutput(
        TaskRunFile $taskRunFile,
        BatchContext $batchContext,
        OutputFile $fateOutput,
        string $originalPath,
        array &$runHistoryIds,
        array &$mediaFileIdsToRepopulate,
        array &$movedEpisodes,
    ): bool {
        if ($fateOutput->kind === OutputKind::Move) {
            // A moved link whose target this run moves later is on disk already, dangling for now.
            $movedPath = WindowsLongPath::forPhp($fateOutput->path);
            if (!is_file($movedPath) && !is_link($movedPath)) {
                $this->markContractError($taskRunFile, $batchContext, sprintf(
                    'declared a Move output that does not exist on disk: %s',
                    $fateOutput->path,
                ), $originalPath);
                return false;
            }
            $heldMtime = $taskRunFile->getItemDataValue(self::TAKEN_BACK_ITEM);
            if (is_int($heldMtime) && $this->returningFiles !== null) {
                return $this->recordTakenBack($taskRunFile, $batchContext, $heldMtime, $originalPath, $fateOutput->path, $runHistoryIds, $mediaFileIdsToRepopulate);
            }
            $oldId = $taskRunFile->getMediaFileId();
            $atMovedPath = $oldId === null ? $this->mediaFileRepository->findLiveFileByPath($fateOutput->path)->log($this->resultHandler, __METHOD__) : null;
            if ($atMovedPath?->isFailure() === true) {
                $this->markDatabaseSilent($taskRunFile, $batchContext, $fateOutput->path, $originalPath);
                return false;
            }
            if ($atMovedPath?->getValue() !== null) {
                // An undo put a file back where the library still has it, because the run that renamed
                // the file ended before the library was told.
                return true;
            }
            if ($oldId === null) {
                $this->markContractError(
                    $taskRunFile,
                    $batchContext,
                    'declared a Move output but the source file has no media_file_id',
                    $originalPath,
                );
                return false;
            }
            if ($this->titlePathResolver->getTitlePath($fateOutput->path) === '') {
                return $this->recordMovedOutOfEveryLibrary($taskRunFile, $batchContext, $oldId, $originalPath, $fateOutput->path, $runHistoryIds);
            }
            $moveResult = $this->processedFileLineageService->recordFileMoved($oldId, $fateOutput->path, false);
            if ($moveResult->isFailure()) {
                $this->markContractError($taskRunFile, $batchContext, $moveResult->getMessage(), $originalPath);
                return false;
            }
            /** @var array{old_media_file_id: int, new_media_file_id: int, moved_episodes: ?MovedEpisodes} $ids */
            $ids = $moveResult->getValue();
            if ($ids['moved_episodes'] !== null) {
                $movedEpisodes[$ids['new_media_file_id']] = $ids['moved_episodes'];
            }
            $runHistoryIds[spl_object_id($taskRunFile)] = [
                'inputId'  => $ids['old_media_file_id'],
                'outputId' => $ids['new_media_file_id'],
            ];
            // The move changed no byte, so the MediaInfo of the old row follows before the purge removes it.
            $followed = $this->mediainfoService->followMovedFile($ids['old_media_file_id'], $ids['new_media_file_id'], $fateOutput->path);
            $this->carryOverMediaManagerMetadata(
                $ids['old_media_file_id'],
                $ids['new_media_file_id'],
                $originalPath,
                $fateOutput->path,
            );
            if (!$followed) {
                $mediaFileIdsToRepopulate[] = $ids['new_media_file_id'];
            }
            $this->reattachResolver($taskRunFile, $fateOutput->path);
            $this->logger->verbose(sprintf(
                'File moved: %s to %s (old=%d new=%d)',
                LogText::name(basename($originalPath)),
                LogText::name(basename($fateOutput->path)),
                $ids['old_media_file_id'],
                $ids['new_media_file_id'],
            ), LogCategory::forClass(self::class));
            return true;
        }

        // Trash: soft-delete the source and purge its regenerable data, with no new row.
        $inputId = $taskRunFile->getMediaFileId();
        if ($inputId === null) {
            $this->markContractError(
                $taskRunFile,
                $batchContext,
                'declared a Trash output but the source file has no media_file_id',
                $originalPath,
            );
            return false;
        }
        // The declared Trash output is the destination on disk. Recording it lets the move
        // be undone from the file's history without a trash-tree search. A file that went with
        // another file records none of its own, because the batch records its copy as trashed
        // with that file once it recorded that file, so the other file's restore puts it back.
        $trashedWith = $taskRunFile->getItemDataValue(self::TRASHED_WITH_ITEM);
        $trashPath = is_int($trashedWith) && $trashedWith > 0 ? null : $fateOutput->path;
        $deleted = $this->mediaFileLifecycleRepository->softDeleteFile($inputId, DbClock::now(), DeleteReason::TRASHED, $trashPath)->log($this->resultHandler, __METHOD__);
        if ($deleted->isFailure()) {
            $this->markContractError($taskRunFile, $batchContext, $deleted->getMessage(), $originalPath);
            return false;
        }
        $purgeResult = $this->regenerableCleaner->purgeByMediaFileIds([$inputId]);
        $this->resultHandler->log($purgeResult, __METHOD__);
        $runHistoryIds[spl_object_id($taskRunFile)] = [
            'inputId'  => $inputId,
            'outputId' => null,
        ];
        $this->logger->verbose(sprintf(
            'File trashed: %s',
            LogText::name(basename($originalPath)),
        ), LogCategory::forClass(self::class));
        return true;
    }

    /**
     * Soft-delete the media_files row for a consumed auxiliary file, declared through
     * {@see OutputKind::TrashConsumed} or {@see OutputKind::TrashJoined} and looked up by its
     * original path, and purge its regenerable data. Best-effort: an untracked path is no error,
     * because the file was consumed whether or not it was tracked. It has no row to keep its trash
     * path, so the item records the copy, and Trash lists it under this run.
     *
     * Returns the soft-deleted media_file_id, so the caller can emit an aux-consumed row
     * mutation, or null when the path was untracked. A read of the row the database did not
     * answer is a failure, because taking it for an untracked path would leave the consumed
     * file's row live with no word of it.
     *
     * @return Result<int|null>
     */
    private function applyConsumedTrash(TaskRunFile $taskRunFile, OutputFile $consumed): Result
    {
        $path = $consumed->path;
        $reason = $consumed->kind === OutputKind::TrashJoined ? DeleteReason::JOINED : DeleteReason::CONSUMED;
        $read = $this->mediaFileRepository->findMediaFileIdentityByPath($path)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }
        $identity = $read->getValue();
        if ($identity === null) {
            $this->logger->verbose('Consumed file not tracked (no row to soft-delete): ' . LogText::name(basename($path)), LogCategory::forClass(self::class));
            if ($consumed->trashPath !== null && $consumed->trashPath !== '') {
                $taskRunFile->addTrashFile(TrashCopyRole::TRASHED, $consumed->trashPath, originalPath: $path);
            }
            return self::removedId(null);
        }

        $deleted = $this->mediaFileLifecycleRepository->softDeleteFile($identity['id'], DbClock::now(), $reason, $consumed->trashPath)->log($this->resultHandler, __METHOD__);
        if ($deleted->isFailure()) {
            return self::removedId(null);
        }
        $this->resultHandler->log($this->regenerableCleaner->purgeByMediaFileIds([$identity['id']]), __METHOD__);
        $this->logger->verbose('Consumed file soft-deleted: ' . LogText::name(basename($path)), LogCategory::forClass(self::class));

        return self::removedId($identity['id'] > 0 ? $identity['id'] : null);
    }

    /** @return Result<int|null> */
    private static function removedId(?int $id): Result
    {
        return Result::successWithNullableInt($id, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The library rows of the files whose old name another file of the batch has now, as files that trade
     * names do, by that old path. They are read before any row moves, because a row is looked up by the
     * path it had, and the other file's row holds that path once it moved.
     *
     * @param array<TaskRunFile> $taskRunFiles
     * @return array<string, Result<array<string, mixed>|null>>
     */
    private function rowsOfNamesTakenOver(array $taskRunFiles, BatchContext $batchContext): array
    {
        $taken = [];
        $left = [];
        foreach ($taskRunFiles as $taskRunFile) {
            foreach ($batchContext->getOutcome($taskRunFile)->outputs ?? [] as $output) {
                if ($output->kind === OutputKind::Move || $output->kind === OutputKind::MoveAuxiliary) {
                    $taken[$output->path] = true;
                    $left[$output->kind === OutputKind::Move ? $taskRunFile->getRealPath() : $output->fromPath ?? ''] = $output->kind === OutputKind::Move ? $taskRunFile : null;
                }
            }
        }
        $rows = [];
        foreach (array_intersect_key($left, $taken) as $path => $movedItself) {
            if ($movedItself !== null) {
                // The row of a file of the run is read once, by the path the file had.
                $movedItself->getMediaFileId();
                continue;
            }
            $rows[$path] = $this->mediaFileRepository->findLiveFileByPath($path)->log($this->resultHandler, __METHOD__);
        }

        return $rows;
    }

    /**
     * Move the live row of an auxiliary file the item's rename took along, declared through
     * {@see OutputKind::MoveAuxiliary}, from its `fromPath` to its declared path. An
     * untracked file, or one no longer at the declared path, is logged and moves no row. A read
     * of the row the database did not answer is a failure, because taking it for an untracked
     * file would leave the row at the path the file left with no word of it. A file that went to a
     * folder no library holds leaves the library, as its video does, and one that comes back from
     * there takes the record it had, see {@see ReturningFiles}.
     *
     * @param array<string, Result<array<string, mixed>|null>> $takenOver The rows {@see rowsOfNamesTakenOver()} read.
     * @param int[] $mediaFileIdsToRepopulate
     * @return Result<MediaMutationFact|null>
     */
    private function applyAuxiliaryMove(OutputFile $output, array $takenOver, array &$mediaFileIdsToRepopulate): Result
    {
        $fromPath = $output->fromPath ?? '';
        $row = $fromPath === '' ? null : ($takenOver[$fromPath] ?? $this->mediaFileRepository->findLiveFileByPath($fromPath)->log($this->resultHandler, __METHOD__));
        if ($row?->isFailure() === true) {
            return $row;
        }
        $oldId = RowCast::int($row?->getValue()['media_file_id'] ?? 0);
        if ($oldId <= 0 && $this->returningFiles !== null && $fromPath !== '' && $this->titlePathResolver->getTitlePath($fromPath) === '') {
            $held = $this->returningFiles->heldMtime($output->path, $output->path)->log($this->resultHandler, __METHOD__);
            $backId = $held->isSuccess() && $held->getValue() !== null ? $this->returningFiles->takeBack($output->path, $held->getValue()) : 0;
            if ($backId > 0) {
                $mediaFileIdsToRepopulate[] = $backId;

                return self::fact(MediaMutationFact::independentAdded($backId));
            }
        }
        if ($oldId <= 0) {
            $this->logger->verbose('Auxiliary file not tracked (no row to move): ' . LogText::name(basename($fromPath)), LogCategory::forClass(self::class));
            return self::fact(null);
        }
        if (!is_file(WindowsLongPath::forPhp($output->path))) {
            $this->logger->warning('An auxiliary file is no longer at the path its move gave it: ' . LogText::path($output->path), LogCategory::forClass(self::class));
            return self::fact(null);
        }

        if ($this->titlePathResolver->getTitlePath($output->path) === '') {
            $left = $this->mediaFileLifecycleRepository->softDeleteFile($oldId, DbClock::now(), DeleteReason::MOVED)->log($this->resultHandler, __METHOD__);

            return self::fact($left->isFailure() ? null : MediaMutationFact::movedOutOfEveryLibrary($oldId, $fromPath));
        }

        $moved = $this->processedFileLineageService->recordFileMoved($oldId, $output->path, false)->log($this->resultHandler, __METHOD__);
        if ($moved->isFailure()) {
            return self::fact(null);
        }
        /** @var array{old_media_file_id: int, new_media_file_id: int} $ids */
        $ids = $moved->getValue();
        $followed = $this->mediainfoService->followMovedFile($ids['old_media_file_id'], $ids['new_media_file_id'], $output->path);
        $this->carryOverMediaManagerMetadata($ids['old_media_file_id'], $ids['new_media_file_id'], $fromPath, $output->path);
        if (!$followed) {
            $mediaFileIdsToRepopulate[] = $ids['new_media_file_id'];
        }
        $this->logger->verbose(sprintf(
            'Auxiliary file moved: %s to %s (old=%d new=%d)',
            LogText::name(basename($fromPath)),
            LogText::name(basename($output->path)),
            $ids['old_media_file_id'],
            $ids['new_media_file_id'],
        ), LogCategory::forClass(self::class));

        return self::fact(MediaMutationFact::relocated($ids['old_media_file_id'], $ids['new_media_file_id'], $fromPath, $output->path));
    }

    /** @return Result<MediaMutationFact|null> */
    private static function fact(?MediaMutationFact $fact): Result
    {
        return Result::successWithNullableObject($fact, MediaMutationFact::class, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Marks an item failed because the database did not answer about one of its files, so the
     * library still lists that file where it was. The run goes on with the other files, and the
     * next library scan finds the file where it is now.
     */
    private function markDatabaseSilent(TaskRunFile $taskRunFile, BatchContext $batchContext, string $path, string $originalPath): void
    {
        $this->logger->error(sprintf(
            'The database did not answer about %s, so its row was not updated (%s).',
            LogText::path($path),
            LogText::name(basename($originalPath)),
        ), LogCategory::forClass(self::class));
        $batchContext->setOutcome($taskRunFile, ProcessOutcome::failed()->withReport(FileReport::summary(sprintf(
            'The database did not answer about the file %s, so Tabularr still lists it where it was.',
            basename($path),
        ))));
    }

    /**
     * Mark an item as an output-identity contract violation: log at error level and
     * overwrite its outcome with `errored`, so the run's accounting records a failure for
     * this file while continuing with the others. It runs before the deferred state updates,
     * so the errored disposition is what {@see BatchItemProcessor} persists.
     */
    private function markContractError(TaskRunFile $taskRunFile, BatchContext $batchContext, string $reason, string $originalPath): void
    {
        $this->logger->error(sprintf(
            'output-identity contract violated: %s (%s).',
            $reason,
            LogText::name(basename($originalPath)),
        ), LogCategory::forClass(self::class));
        $batchContext->setOutcome($taskRunFile, ProcessOutcome::failed()->withReport(FileReport::summary(
            'The task produced a file Tabularr could not account for: ' . $reason,
        )));
    }

    /**
     * Carries the source file's Servarr metadata and filename-derived release facts to the
     * new row before Tier-1 deletes the old satellites. Release facts are diff-merged
     * against the old and new basenames, so a rename changes facts it changed in the name
     * without erasing absent or hand-edited values. Best-effort: failures are logged and do
     * not fail the batch, and release facts that could not be carried stay with the old row. {@see MediaManagerSatelliteRepository::carryOverFile()}.
     */
    private function carryOverMediaManagerMetadata(
        int $oldMediaFileId,
        int $newMediaFileId,
        string $oldPath,
        string $newPath,
    ): void {
        $this->mediaManagerSatelliteRepository
            ->carryOverFile($oldMediaFileId, $newMediaFileId, DbClock::now())
            ->log($this->resultHandler, __METHOD__);

        $carried = $this->mediaFileReleaseRepository?->carryOverAndMerge(
            $oldMediaFileId,
            $newMediaFileId,
            basename($oldPath),
            basename($newPath),
            DbClock::now(),
        )->log($this->resultHandler, __METHOD__);

        // Asked before the purge below removes the old row's MediaInfo.
        if ($this->mediainfoService->wasReadInDetail($oldMediaFileId)) {
            $this->readInDetail[] = $newMediaFileId;
        }

        $this->regenerableCleaner
            ->purgeReplaced($oldMediaFileId, $carried === null || $carried->isSuccess())
            ->log($this->resultHandler, __METHOD__);
    }

    /**
     * Refresh mediainfo for the given media_file records, so every task reads current
     * metadata after a conversion or replacement. Best-effort: a failure is logged and never
     * interrupts the run. A new row whose old row was read in detail is read in detail, because
     * a file must not lose its Detailed MediaInfo to a rename or a change.
     *
     * @param int[] $mediaFileIds
     */
    public function repopulateMediaInfo(array $mediaFileIds): void
    {
        if ($mediaFileIds === []) {
            return;
        }

        $this->logger->verbose(sprintf(
            'Refreshing MediaInfo for %s.',
            CountFormatter::withNoun(count($mediaFileIds), 'changed or converted file', 'changed or converted files'),
        ), LogCategory::forClass(self::class));
        $inDetail = $this->readInDetail;
        $this->readInDetail = [];
        try {
            $this->mediainfoService->populateForMediaFileIds($mediaFileIds, null, null, $inDetail);
        } catch (\Throwable $e) {
            $this->logger->warning('MediaInfo repopulation failed: ' . $e->getMessage(), LogCategory::forClass(self::class));
        }
    }

    /**
     * Attach a database identity resolver for the given output path, so the item
     * re-resolves against its new location on the next access.
     */
    private function reattachResolver(TaskRunFile $taskRunFile, string $outputPath): void
    {
        $newTitlePath = $this->titlePathResolver->getTitlePath($outputPath);
        $taskRunFile->setDbIdentityResolver(
            function () use ($outputPath, $newTitlePath): ?array {
                $row = $this->liveFileRegistrar->register($outputPath, $newTitlePath);
                if ($row === null) {
                    return null;
                }
                $decoded = TaskRunFile::identityFromRow($row)->log($this->resultHandler, __METHOD__);
                return $decoded->isSuccess() ? $decoded->getValue() : null;
            },
        );
    }
}
