<?php

declare(strict_types=1);

namespace Tests\Support\PlexProvider;

use App\Config\Config;
use App\Core\Net\ThisMachineNames;
use App\MediaServer\ProviderSetup\MediaServerProviderSetups;
use App\Web\PlexProvider\PlexProviderCallers;
use App\Web\PlexProvider\PlexProviderServers;
use App\Web\Security\AuthPolicyFactory;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\StubConnectionRegistry;

/**
 * A {@see PlexProviderCallers} with no Plex connection, so every request is another caller's. Its
 * policy is never read, because without a connection no request's address is, so its Config is an
 * empty object that reads no file.
 */
final class PlexProviderCallersFactory
{
    public static function withoutConnections(): PlexProviderCallers
    {
        $clock = new SettableMonotonicClock();

        return new PlexProviderCallers(
            new PlexProviderServers(StubConnectionRegistry::of([]), new MediaServerProviderSetups([])),
            new ThisMachineNames($clock, static fn(): array => []),
            $clock,
            static fn(string $host): array => [],
            new AuthPolicyFactory((new \ReflectionClass(Config::class))->newInstanceWithoutConstructor()),
        );
    }
}
