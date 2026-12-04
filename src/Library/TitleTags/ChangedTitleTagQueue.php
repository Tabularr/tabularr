<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Core\Models\Result;

/** Narrow scanner boundary for durable, changed-title-only rule evaluation. */
interface ChangedTitleTagQueue
{
    /**
     * Queues the changed titles for every enabled rule, and reports which ones.
     *
     * `title_ids` is the ledger the scan resolved, the canonical titles the run touched. It is
     * handed back because the caller needs it for the inbound mapping sweep too. The Servarr
     * phase is scoped to the same set, so it is a superset of what that sweep could have to
     * reconcile and costs nothing to return.
     *
     * @param list<string> $titlePaths
     * @return Result<array{rules: int, titles: int, title_ids: list<int>}>
     */
    public function queueChangedTitlePaths(array $titlePaths): Result;

    /**
     * Runs every enabled rule over the titles a scan changed, so they carry their rule tags
     * when the scan ends.
     *
     * @param list<int> $mediaTitleIds
     * @return Result<array{rules: int, assignments: int, failures: list<string>}>
     */
    public function applyToChangedTitles(array $mediaTitleIds): Result;
}
