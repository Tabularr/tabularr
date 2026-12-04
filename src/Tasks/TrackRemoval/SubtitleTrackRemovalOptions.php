<?php

declare(strict_types=1);

namespace App\Tasks\TrackRemoval;

/** Plain criteria read once for one file's subtitle selection. */
final readonly class SubtitleTrackRemovalOptions
{
    /** @param list<string> $languagesToKeep
     * @param list<string> $languagesToRemove
     * @param list<string> $formatsToKeep
     * @param list<string> $formatsToRemove
     * @param list<string> $positions
     */
    public function __construct(
        public array $languagesToKeep = [],
        public array $languagesToRemove = [],
        public array $formatsToKeep = [],
        public array $formatsToRemove = [],
        public bool $keepForced = false,
        public bool $removeSdh = false,
        public bool $removeCommentary = false,
        public bool $removeUntagged = false,
        public array $positions = [],
    ) {}
}
