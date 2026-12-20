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
     * @return array<int, array{int, int}> Entry id to its season and its episode number.
     */
    public function labelsFor(array $items): array
    {
        $entryIds = [];
        foreach ($items as $item) {
            foreach ($item->getMediaEntryIds() as $entryId) {
                $entryIds[$entryId] = $entryId;
            }
        }
        if ($entryIds === []) {
            return [];
        }

        return $this->libraryLookups->episodeNumbers(array_values($entryIds));
    }

    /**
     * The episodes a file holds, such as `S01E02` or `S01E02-E03`.
     *
     * @param array<int, array{int, int}> $labels From {@see labelsFor()}.
     */
    public function label(array $labels, TaskRunFile $item, string $fallback): string
    {
        $code = $this->libraryLookups->episodeCode(array_values(array_intersect_key($labels, array_flip($item->getMediaEntryIds()))));

        return $code === '' ? $fallback : $code;
    }
}
