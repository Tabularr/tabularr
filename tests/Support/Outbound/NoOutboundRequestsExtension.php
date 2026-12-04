<?php

declare(strict_types=1);

namespace Tests\Support\Outbound;

use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Sets the outbound request switch again before every test class and every test, as
 * {@see OutboundRequestsOff} says, so a test that took it out of the environment leaves no later
 * test or child process able to send a request off this machine.
 */
final class NoOutboundRequestsExtension implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        OutboundRequestsOff::apply();
        $facade->registerSubscribers(
            new OutboundRequestsOffBeforeEachClass(),
            new OutboundRequestsOffBeforeEachTest(),
        );
    }
}
