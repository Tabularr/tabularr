<?php

declare(strict_types=1);

namespace Tests\Support\Outbound;

use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;

/** Sets the outbound request switch before a test and its `setUp()`, which may still turn it off for that test. */
final class OutboundRequestsOffBeforeEachTest implements PreparationStartedSubscriber
{
    public function notify(PreparationStarted $event): void
    {
        OutboundRequestsOff::apply();
    }
}
