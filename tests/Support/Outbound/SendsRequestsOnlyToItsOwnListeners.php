<?php

declare(strict_types=1);

namespace Tests\Support\Outbound;

use PHPUnit\Framework\Attributes\Before;

/**
 * Marks a test class whose tests send real requests, but only to listeners each test opens on
 * this machine, such as a test of the HTTP client's redirects or time limits, or of a download
 * that cannot connect. The outbound request switch would refuse those requests before they
 * connect, so each test of the class runs without it, as {@see OutboundRequestsOff} describes.
 */
trait SendsRequestsOnlyToItsOwnListeners
{
    #[Before]
    protected function liftOutboundRequestSwitch(): void
    {
        OutboundRequestsOff::liftForThisTest();
    }
}
