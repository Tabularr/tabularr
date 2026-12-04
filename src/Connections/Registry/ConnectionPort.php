<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/**
 * A service an adapter registers for the connection types it serves.
 *
 * {@see ConnectionPortRegistry} keys each port's services by these types, and refuses a type
 * two services claim.
 */
interface ConnectionPort
{
    /** @return list<string> the connection types this service serves */
    public function types(): array;
}
