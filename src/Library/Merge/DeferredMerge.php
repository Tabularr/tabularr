<?php

declare(strict_types=1);

namespace App\Library\Merge;

/**
 * The titles a scan's syncs wrote satellite rows for and did not merge, collected so the scan
 * merges them once after every source has finished.
 *
 * `MetadataMergeService::merge()` reads every satellite outside its write transaction. When
 * sources run in parallel, a merge that reads before another source's satellite write and
 * commits after that source's own merge writes canonical values from a stale snapshot. One
 * merge after the last source removes that race, and it writes each title once rather than
 * once per source. A sync handed one of these records its titles here instead of merging.
 * A sync handed none merges at once, which is what a caller outside the scan wants.
 *
 * A title whose metadata provider data a fetch deleted is not held here. The delete records it in
 * `media_title_owed_merges` in its own transaction, so the debt survives a stopped scan.
 */
final class DeferredMerge
{
    /** @var array<int, true> */
    private array $titleIds = [];

    /** @param list<int> $titleIds */
    public function owe(array $titleIds): void
    {
        foreach ($titleIds as $titleId) {
            if ($titleId > 0) {
                $this->titleIds[$titleId] = true;
            }
        }
    }

    /** @return list<int> */
    public function titleIds(): array
    {
        return array_keys($this->titleIds);
    }

}
