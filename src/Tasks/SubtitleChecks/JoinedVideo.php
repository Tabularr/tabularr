<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleChecks;

use App\Tasks\Batch\Results\MediaMutationFact;
use App\Tasks\Batch\Results\MediaMutationKind;

/**
 * One join of Join Video Parts among the facts of a batch: the first part's `media_files` row, the
 * joined video that took its place, the subtitles the join wrote, and the later parts and the
 * parts' subtitles that went to the trash.
 *
 * {@see \App\Tasks\Batch\Processors\OutputFileReconciler} records the facts of one file together,
 * the file's own change first, then what was added, then what was consumed, so the facts after a
 * joined video belong to it until the next file's own change.
 */
final readonly class JoinedVideo
{
    /**
     * @param list<int> $sidecarIds
     * @param list<int> $consumedIds
     */
    private function __construct(
        public int $firstPartId,
        public int $joinedId,
        public array $sidecarIds,
        public array $consumedIds,
    ) {}

    /**
     * @param list<MediaMutationFact> $facts the batch's facts
     * @param array<int, string> $madeBy the class of the task that made a file Accept Staged
     *                                   Output installed, by the id of the file it replaced
     * @return list<self>
     */
    public static function among(string $taskClass, array $facts, array $madeBy): array
    {
        $joins = [];
        $open = null;
        foreach ($facts as $fact) {
            $source = $fact->sourceMediaFileId;
            $new = array_values($fact->newMediaFileIds);
            if ($fact->kind === MediaMutationKind::SidecarAdded) {
                $open = $open === null ? null : new self($open->firstPartId, $open->joinedId, [...$open->sidecarIds, ...$new], $open->consumedIds);
                continue;
            }
            if ($fact->kind === MediaMutationKind::AuxConsumed) {
                $open = $open === null || $source === null ? $open : new self($open->firstPartId, $open->joinedId, $open->sidecarIds, [...$open->consumedIds, $source]);
                continue;
            }
            if ($open !== null) {
                $joins[] = $open;
            }
            $replaced = $fact->kind === MediaMutationKind::ContentReplaced || $fact->kind === MediaMutationKind::Renamed;
            $open = $replaced && $source !== null && $new !== [] && TaskSubtitleTiming::shortName($madeBy[$source] ?? $taskClass) === 'JoinVideoParts'
                ? new self($source, $new[0], [], [])
                : null;
        }

        return $open === null ? $joins : [...$joins, $open];
    }
}
