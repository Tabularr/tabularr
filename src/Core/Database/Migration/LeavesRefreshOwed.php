<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

/**
 * A {@see MigrationStep} that leaves data for a later run to fill.
 *
 * After the step succeeds and before its version is stamped, the migrator records one
 * `refresh.` notice per declaration for the libraries it affects, which Settings → Libraries
 * offers to run. See docs/HEALTH.md "Owed refreshes".
 */
interface LeavesRefreshOwed
{
    /**
     * The refreshes this step leaves owed.
     *
     * @return list<OwedRefresh>
     */
    public function owedRefreshes(): array;
}
