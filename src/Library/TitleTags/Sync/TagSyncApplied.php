<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

/**
 * What an apply wrote: the plan it applied, the links it created, and the assignments the
 * sweep of those links added and removed.
 */
final readonly class TagSyncApplied
{
    /** @param list<int> $linkIds */
    private function __construct(
        public TagSyncPlan $plan,
        public array $linkIds,
        public int $added,
        public int $removed,
    ) {}

    /** @param list<int> $linkIds */
    public static function of(TagSyncPlan $plan, array $linkIds, int $added, int $removed): self
    {
        return new self($plan, $linkIds, $added, $removed);
    }
}
