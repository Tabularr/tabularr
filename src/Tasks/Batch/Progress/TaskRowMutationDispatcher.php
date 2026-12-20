<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Progress;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Results\MediaMutationFact;
use App\Tasks\Batch\Results\MediaMutationKind;

/**
 * The single place that turns typed {@see MediaMutationFact}s into browser row mutations.
 *
 * Every persisted media mutation {@see \App\Tasks\Batch\Processors\OutputFileReconciler}
 * records flows through here, so the mapping from a domain mutation kind to a
 * {@see \App\Realtime\RowMutation\RowAction} lives in one exhaustive match and no code
 * rediscovers mutations by scanning history status strings.
 *
 * Presence gating, add-remove-many chunking and the result logging live in
 * {@see MercurePublisher}, and this class only decides which publish call each fact maps to.
 * A Media Table known to be absent suppresses every publish, so a task with no open
 * browser produces no row-mutation POSTs.
 */
final class TaskRowMutationDispatcher
{
    public function __construct(
        private readonly MercurePublisher $mercurePublisher,
        private readonly ResultHandler    $resultHandler,
    ) {}

    /**
     * Publish a browser row mutation for each fact. A fact is already scoped to a persisted
     * change, so this decides only which DOM action the fact maps to, never whether to
     * publish.
     *
     * @param MediaMutationFact[] $facts
     */
    public function dispatch(int $jobId, array $facts): void
    {
        foreach ($facts as $fact) {
            $this->dispatchOne($jobId, $fact)->log($this->resultHandler, __METHOD__);
        }
    }

    /** @return Result<null> */
    private function dispatchOne(int $jobId, MediaMutationFact $fact): Result
    {
        $source = $fact->sourceMediaFileId;
        $newId = $fact->newMediaFileIds[0] ?? 0;

        return match ($fact->kind) {
            // One-to-one identity transition. The row swaps in place when the media_file id
            // is unchanged, and otherwise the old row is removed and the new one inserted,
            // because the id is the DOM key and it changed.
            MediaMutationKind::ContentReplaced,
            MediaMutationKind::Renamed
                => $this->replaceOrAddRemove($jobId, $source, $newId, $fact),

            // A file moved out of every library has no new row, so its old one is dropped.
            MediaMutationKind::Moved
                => $newId < 1 && $source !== null && $source > 0
                    ? $this->mercurePublisher->publishFileRemoved($jobId, $source, $fact->leftFolder)
                    : $this->replaceOrAddRemove($jobId, $source, $newId, $fact),

            // Source removed with no successor, so the row is dropped.
            MediaMutationKind::Trashed,
            MediaMutationKind::AuxConsumed
                => $source !== null && $source > 0
                    ? $this->mercurePublisher->publishFileRemoved($jobId, $source, $fact->leftFolder)
                    : Result::noOp('Removal fact had no source ID.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class)),

            // A pure add: a new row with no predecessor.
            MediaMutationKind::SidecarAdded,
            MediaMutationKind::IndependentAdded
                => $newId > 0
                    ? $this->mercurePublisher->publishFileInserted($jobId, $newId)
                    : Result::noOp('Add fact had no new ID.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class)),

            // One source consumed into many: remove the old row and insert every new row
            // atomically. The publisher handles the chunking.
            MediaMutationKind::SplitIntoIndependent
                => $source !== null && $source > 0 && $fact->newMediaFileIds !== []
                    ? $this->mercurePublisher->publishAddRemoveMany($jobId, $fact->newMediaFileIds, $source)
                    : Result::noOp('Split fact was missing source or outputs.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class)),
        };
    }

    /** @return Result<null> */
    private function replaceOrAddRemove(int $jobId, ?int $source, int $newId, MediaMutationFact $fact): Result
    {
        if ($newId < 1) {
            return Result::noOp('Replace fact had no new ID.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if ($source === null || $source < 1 || $source === $newId) {
            // No distinct predecessor to remove, so the row refreshes in place.
            return $this->mercurePublisher->publishFileMutated($jobId, $newId);
        }

        return $this->mercurePublisher->publishAddRemove($jobId, $newId, $source, $fact->leftFolder, $fact->newFolder);
    }
}
