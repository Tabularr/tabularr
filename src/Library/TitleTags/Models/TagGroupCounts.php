<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Models;

/**
 * The tag counts the left nav shows: each group in group order, and the ungrouped tags.
 * Archived tags are not counted, so the groups and Ungrouped add up to All tags.
 */
final readonly class TagGroupCounts
{
    /**
     * @param list<TagGroup> $groups
     * @param array<int, int> $tagCounts Group id to its tag count.
     */
    public function __construct(
        public array $groups,
        public array $tagCounts,
        public int $ungroupedTagCount,
    ) {}

    public function tagCount(int $groupId): int
    {
        return $this->tagCounts[$groupId] ?? 0;
    }
}
