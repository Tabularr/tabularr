<?php

declare(strict_types=1);

namespace App\Library\Files;

/**
 * What the newest split of a file made of it and took with it, as its
 * {@see MediaFileEventRepository::KIND_SPLIT} event names them by `media_files` id, so a Restore
 * of the file can undo the split after the run's own rows are pruned.
 */
final readonly class SplitEvent
{
    /**
     * @param list<int> $parts the files the split made, one per episode
     * @param list<int> $subtitles the subtitle files of the original that went to the trash with it
     * @param list<int> $subtitleParts the subtitle files the split cut for the parts
     */
    public function __construct(
        public array $parts = [],
        public array $subtitles = [],
        public array $subtitleParts = [],
    ) {}
}
