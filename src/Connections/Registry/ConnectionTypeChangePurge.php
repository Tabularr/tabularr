<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Models\Result;

/**
 * Deletes the rows another domain stored for a connection whose type is about to change.
 *
 * `ConnectionRepository` calls it before a row keeps its id under a new type, so rows written
 * under the old type do not outlive it. The interface lives in `App\Connections\Registry` and
 * each domain implements it, so the registry does not depend on a domain.
 */
interface ConnectionTypeChangePurge
{
    /**
     * Deletes every row stored for the connection under its current type.
     *
     * @return Result<null>
     */
    public function purgeConnection(int $connectionId): Result;
}
