<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Library\TitleTags\Models\TagGroup;
use App\Library\TitleTags\Sync\TagSyncMode;

/**
 * The counts the title tag page's header, app cards and left nav show.
 *
 * Every count is a plain row count. None of them reads the per-tag usage aggregate the tag
 * panes sort by, so the nav costs the same at any number of assignments.
 */
final readonly class TagPageSummary
{
    /**
     * @param list<TagGroup> $groups every group in group order
     * @param array<int, int> $groupTagCounts group id to its tag count, archived tags left out
     * @param list<TagConnectionSummary> $connections
     */
    public function __construct(
        public int $tagCount,
        public int $localCount,
        public int $archivedCount,
        public int $ruleCount,
        public int $policyCount,
        public array $groups,
        public array $groupTagCounts,
        public int $ungroupedCount,
        public array $connections,
        public int $unlinkedCount,
        public int $panelShownCount,
        public int $panelHiddenCount,
    ) {}

    public function groupTagCount(int $groupId): int
    {
        return $this->groupTagCounts[$groupId] ?? 0;
    }

    /** The tags an app links to, which with the local tags make up All tags. */
    public function linkedCount(): int
    {
        return $this->tagCount - $this->localCount;
    }

    /** The remote tags waiting in To review across every connection on Review. */
    public function reviewCount(): int
    {
        $total = 0;
        foreach ($this->connections as $summary) {
            $total += $summary->reviewCount ?? 0;
        }

        return $total;
    }

    /** The connections whose mode is Review or Automatic. */
    public function syncingCount(): int
    {
        return count(array_filter(
            $this->connections,
            static fn(TagConnectionSummary $summary): bool => $summary->mode !== TagSyncMode::Off,
        ));
    }

    public function connection(int $connectionId): ?TagConnectionSummary
    {
        foreach ($this->connections as $summary) {
            if ($summary->connectionId === $connectionId) {
                return $summary;
            }
        }

        return null;
    }
}
