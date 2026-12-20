<?php

declare(strict_types=1);

namespace Tests\Support\Connections;

use App\Connections\Registry\ConnectionCheckObserver;
use App\Connections\Registry\ConnectionHealthTransition;

/** Keeps what each check of the connection monitor changed. */
final class SpyConnectionCheckObserver implements ConnectionCheckObserver
{
    /** @var list<ConnectionHealthTransition> */
    public array $changes = [];

    #[\Override]
    public function checked(ConnectionHealthTransition $change): void
    {
        $this->changes[] = $change;
    }
}
