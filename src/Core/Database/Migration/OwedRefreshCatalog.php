<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

/**
 * Every refresh a migration step or a connection type declares, keyed on its key.
 *
 * A stored `refresh.` row carries only its library ids, so its title, benefit, preset and
 * cost are read from here. A row whose declaration is gone has no entry and is ignored. The
 * kernel passes the connection types' declarations in, because `App\Core` names no
 * connection code.
 */
class OwedRefreshCatalog
{
    /** @param list<OwedRefresh> $serviceRefreshes the refreshes a service version owes */
    public function __construct(private readonly array $serviceRefreshes = []) {}

    /** @return array<string, OwedRefresh> migration steps in step order, then the service refreshes */
    public function byKey(): array
    {
        $refreshes = [];
        foreach (SchemaMigrator::migrationSteps() as $step) {
            if (!$step instanceof LeavesRefreshOwed) {
                continue;
            }
            foreach ($step->owedRefreshes() as $refresh) {
                $refreshes[$refresh->key] = $refresh;
            }
        }
        foreach ($this->serviceRefreshes as $refresh) {
            $refreshes[$refresh->key] ??= $refresh;
        }

        return $refreshes;
    }
}
