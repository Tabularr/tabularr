<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Models\Result;

/**
 * Hears which connections were taken into use or out of it: turned on or off, deleted, marked
 * missing from config.json, or brought back.
 *
 * `ConnectionRepository` calls it inside the transaction that makes the change, so what another
 * domain records about it commits with the change or not at all. The interface lives in
 * `App\Connections\Registry` and a domain implements it, so the registry does not depend on a
 * domain, as {@see ConnectionTypeChangePurge} does.
 */
interface ConnectionUseChange
{
    /**
     * Records what follows from these connections' change of use.
     *
     * @param non-empty-list<int> $connectionIds
     * @return Result<null>
     */
    public function changed(array $connectionIds): Result;
}
