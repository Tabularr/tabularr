<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/**
 * One port's services keyed by the connection types they serve.
 *
 * `ConnectionsDefinitions` builds the keyed array from the services the connection modules
 * list, and refuses a type two services claim before a registry exists.
 *
 * @template T of ConnectionPort
 */
abstract class ConnectionPortRegistry
{
    /** @param array<string, T> $byType type => the service that serves it, in module order */
    public function __construct(private readonly array $byType) {}

    /**
     * The service for a type, or null when no module serves it.
     *
     * @return T|null
     */
    public function forType(string $type): ?ConnectionPort
    {
        return $this->byType[strtolower(trim($type))] ?? null;
    }

    /** @return list<string> every type a service serves, in module order */
    public function types(): array
    {
        return array_keys($this->byType);
    }

    /** @return list<T> each service once, in the order of the first type it serves */
    public function services(): array
    {
        $services = [];
        foreach ($this->byType as $service) {
            $services[spl_object_id($service)] ??= $service;
        }

        return array_values($services);
    }
}
