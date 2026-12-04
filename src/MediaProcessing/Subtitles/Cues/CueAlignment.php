<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cues;

/**
 * Which Before cues became which After cues, as offsets into the two lists.
 *
 * One offset on each side is a cue that was kept, perhaps changed. Several After offsets are
 * a split and several Before offsets a merge. An empty side is a removed or an added cue.
 */
final readonly class CueAlignment
{
    /**
     * @param list<int> $before
     * @param list<int> $after
     */
    public function __construct(
        public array $before,
        public array $after,
    ) {}

    public function isRemoved(): bool
    {
        return $this->after === [];
    }

    public function isAdded(): bool
    {
        return $this->before === [];
    }

    public function isSplit(): bool
    {
        return count($this->before) === 1 && count($this->after) > 1;
    }

    public function isMerged(): bool
    {
        return count($this->before) > 1 && count($this->after) === 1;
    }

    public function isPair(): bool
    {
        return count($this->before) === 1 && count($this->after) === 1;
    }
}
