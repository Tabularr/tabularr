<?php

declare(strict_types=1);

namespace App\Tasks\TrackRemoval;

/** Plain criteria read once for one file's audio selection. */
final readonly class AudioTrackRemovalOptions
{
    /** @param list<string> $languagesToKeep
     * @param list<string> $languagesToRemove
     * @param list<string> $codecsToKeep
     * @param list<string> $codecsToRemove
     * @param list<string> $positions
     */
    public function __construct(
        public array $languagesToKeep = [],
        public array $languagesToRemove = [],
        public array $codecsToKeep = [],
        public array $codecsToRemove = [],
        public int $minChannels = 0,
        public int $maxChannels = 0,
        public bool $removeCommentary = false,
        public bool $removeAudioDescription = false,
        public bool $removeUntagged = false,
        public array $positions = [],
    ) {}
}
