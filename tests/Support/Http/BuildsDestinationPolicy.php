<?php

declare(strict_types=1);

namespace Tests\Support\Http;

use App\Config\Config;
use App\Core\Http\OutboundDestinationPolicy;
use App\Core\Net\PortHolder;
use App\Core\Net\ThisMachineNames;
use Tests\Support\Clock\SettableMonotonicClock;

/**
 * Builds an {@see OutboundDestinationPolicy} for a test, with the app's port and this
 * computer's addresses chosen by the test rather than read from the machine running it.
 *
 * Who holds the app's port is not asked unless the test passes a holder that reads a table.
 */
trait BuildsDestinationPolicy
{
    /** @param list<string> $thisComputer the addresses this computer answers on, beside loopback */
    protected static function destinationPolicy(int $appPort = 7676, array $thisComputer = [], ?PortHolder $portHolder = null): OutboundDestinationPolicy
    {
        $config = self::createStub(Config::class);
        $config->method('fileSettingInt')->willReturnCallback(static fn(string $key): int => $key === 'server.port' ? $appPort : 0);

        return new OutboundDestinationPolicy(
            $config,
            new ThisMachineNames(new SettableMonotonicClock(), static fn(): array => $thisComputer),
            $portHolder ?? new PortHolder(null),
        );
    }
}
