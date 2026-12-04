<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Library\MetadataChoices\MetadataChoicePart;

/** What a change of a library path's metadata choices comes to for its titles. */
final readonly class LibraryPathMetadataPlan
{
    /**
     * @param list<MetadataChoicePart> $parts The fields that change.
     * @param int $titles The titles under the path.
     * @param list<int> $changed The titles whose sources, language, or country change.
     * @param list<int> $firstMoved The titles whose first source changes.
     * @param list<int> $originalTitle The titles that now use the one they were released under.
     * @param int $ordered The series whose episode order changes.
     * @param array<string, array{titles: list<int>, requests: int}> $due The titles each provider is asked for again.
     * @param array<string, int> $kept How many titles keep a choice of their own, by {@see MetadataChoicePart} value.
     */
    public function __construct(
        public array $parts,
        public int $titles = 0,
        public array $changed = [],
        public array $firstMoved = [],
        public array $originalTitle = [],
        public int $ordered = 0,
        public array $due = [],
        public array $kept = [],
    ) {}

    /** The titles any provider is asked for again. */
    public function dueTitles(): int
    {
        return count(array_unique(array_merge([], ...array_column($this->due, 'titles'))));
    }
}
