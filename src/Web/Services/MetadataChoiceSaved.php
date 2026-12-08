<?php

declare(strict_types=1);

namespace App\Web\Services;

/** What saving the Metadata Choices dialog did. */
final readonly class MetadataChoiceSaved
{
    /**
     * @param list<int> $titleIds The titles whose choices changed.
     * @param bool $artwork Whether a title's first source moved, so its images may be other ones.
     * @param list<string> $problems The sentences that say what the save left undone, which {@see $message} ends with.
     */
    public function __construct(
        public array $titleIds,
        public bool $artwork,
        public string $message,
        public bool $warns,
        public array $problems = [],
    ) {}
}
