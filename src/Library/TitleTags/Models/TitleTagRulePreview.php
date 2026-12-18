<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Models;

/** Explainable three-valued evaluation and the exact assignment delta. */
final readonly class TitleTagRulePreview
{
    /**
     * @param list<int> $matchingTitleIds
     * @param list<int> $nonMatchingTitleIds
     * @param list<int> $unknownTitleIds
     * @param list<int> $excludedTitleIds
     * @param list<int> $assignmentTitleIdsToAdd
     * @param list<int> $assignmentTitleIdsToRemove
     * @param list<array{id: int, title: string}> $matchSample
     * @param list<array{id: int, title: string}> $unknownSample
     * @param list<string> $unknownReasons
     * @param list<int> $waitingTitleIds the unknown titles that wait for a value Tabularr is working out again
     */
    public function __construct(
        public array $matchingTitleIds,
        public array $nonMatchingTitleIds,
        public array $unknownTitleIds,
        public array $excludedTitleIds,
        public array $assignmentTitleIdsToAdd,
        public array $assignmentTitleIdsToRemove,
        public array $matchSample,
        public array $unknownSample,
        public array $unknownReasons,
        public string $explanation,
        public array $waitingTitleIds = [],
    ) {}
}
