<?php

declare(strict_types=1);

namespace App\Tasks\User\Find;

use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Facts\LibraryLookups;

/**
 * The `season.episode` label the mixed-attribute finders print beside each file.
 *
 * Resolved once per batch. Reading it per file costs two statements each, and the three
 * finders that print it are only ever run over a whole season.
 */
final class EpisodeLabelResolver
{
    public function __construct(
        private readonly LibraryLookups $libraryLookups,
    ) {}

    /**
     * The keys are ignored, so a batch's own item array is passed straight in.
     *
     * @param array<array-key, TaskRunFile> $items
     * @return array<int, string> Entry id to `season.episode`.
     */
    public function labelsFor(array $items): array
    {
        $entryIds = [];
        foreach ($items as $item) {
            $entryId = $item->getPrimaryMediaEntryId();
            if ($entryId !== null) {
                $entryIds[$entryId] = $entryId;
            }
        }
        if ($entryIds === []) {
            return [];
        }

        return $this->libraryLookups->episodeLabels(array_values($entryIds));
    }

    /**
     * @param array<int, string> $labels From {@see labelsFor()}.
     */
    public function label(array $labels, TaskRunFile $item, string $fallback): string
    {
        $entryId = $item->getPrimaryMediaEntryId();
        if ($entryId === null) {
            return $fallback;
        }

        return $labels[$entryId] ?? $fallback;
    }
}
