<?php

declare(strict_types=1);

namespace App\Web\PlexProvider;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MediaServer\ProviderSetup\MediaServerProviderSetup;
use App\MediaServer\ProviderSetup\MediaServerProviderSetups;
use App\MediaServer\ProviderSetup\ProviderAddress;

/** The connected media servers that can be given the provider. */
final class PlexProviderServers
{
    public function __construct(
        private readonly ConnectionRegistry $connections,
        private readonly MediaServerProviderSetups $setups,
    ) {}

    /** @return list<Connection> */
    public function all(): array
    {
        return array_values(array_filter(
            $this->connections->getEnabledConnections(),
            fn(Connection $connection): bool => $connection->isUsable() && $this->setups->forType($connection->type) !== null,
        ));
    }

    /** The connection of this key, or the only or first one for an empty key, or null. */
    public function find(string $key): ?Connection
    {
        $all = $this->all();

        return $key === '' ? $all[0] ?? null : array_find($all, static fn(Connection $connection): bool => $connection->id === $key);
    }

    public function baseUrl(Connection $connection): string
    {
        return $this->connections->buildConnectionBaseUrl($connection);
    }

    public function setup(Connection $connection): ?MediaServerProviderSetup
    {
        return $this->setups->forType($connection->type);
    }

    /**
     * Each connected server's own id, and whether it lists the provider under its address or under
     * one that was replaced. A server that does not answer is left out.
     *
     * @return Result<list<array{connection: Connection, machine: string, lists: bool, former: bool}>>
     */
    public function listings(PlexProviderKey $key): Result
    {
        $listings = [];
        foreach ($this->all() as $connection) {
            $setup = $this->setup($connection);
            $machine = $setup?->serverId($connection, $this->baseUrl($connection));
            if ($setup === null || $machine === null || $machine->isFailure()) {
                continue;
            }
            $listed = $setup->identifiers($connection, $this->baseUrl($connection));
            // The provider of movies counts as the provider, because it answers at the same address.
            $identifiers = array_map(
                static fn(string $identifier): string => str_ends_with($identifier, ProviderAddress::MOVIES_IDENTIFIER) ? substr($identifier, 0, -strlen(ProviderAddress::MOVIES_IDENTIFIER)) : $identifier,
                $listed->isSuccess() ? $listed->getValue() : [],
            );
            $listings[] = [
                'connection' => $connection,
                'machine'    => $machine->getValue(),
                'lists'      => in_array($key->identifier(), $identifiers, true),
                'former'     => array_intersect($key->formerIdentifiers(), $identifiers) !== [],
            ];
        }

        return Result::successWithArray($listings, '', LogLevel::Debug);
    }
}
