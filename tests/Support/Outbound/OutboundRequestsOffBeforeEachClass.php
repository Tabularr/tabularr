<?php

declare(strict_types=1);

namespace Tests\Support\Outbound;

use PHPUnit\Event\TestSuite\Started;
use PHPUnit\Event\TestSuite\StartedSubscriber;

/** Sets the outbound request switch before a test class, so what its `setUpBeforeClass()` starts inherits it. */
final class OutboundRequestsOffBeforeEachClass implements StartedSubscriber
{
    public function notify(Started $event): void
    {
        OutboundRequestsOff::apply();
    }
}
