<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * Source cues and the output cues they became, which the Fix preview shows as one row.
 *
 * `$before` and `$after` are offsets into the preview's Before and After cue lists. A merge
 * holds several Before offsets, a split several After offsets, and a removed cue no After
 * offset. An unchanged group carries no reason and no kind.
 */
final readonly class FixPreviewGroup
{
    /**
     * @param list<int> $before
     * @param list<int> $after
     * @param list<FixReason> $reasons
     * @param list<FixChangeKind> $kinds
     */
    public function __construct(
        public array $before,
        public array $after,
        public array $reasons,
        public array $kinds,
        public bool $changed,
    ) {}
}
