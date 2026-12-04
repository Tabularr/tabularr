<?php

declare(strict_types=1);

namespace Tests\Support\Connections\FakeServer;

use App\MediaServer\MediaServerIdentityRefresh;

/** Counts the identity refreshes a connection save asks `fakeserver` for. */
final class FakeServerIdentityRefresh implements MediaServerIdentityRefresh
{
    public int $refreshes = 0;

    public function refreshAll(): void
    {
        $this->refreshes++;
    }
}
