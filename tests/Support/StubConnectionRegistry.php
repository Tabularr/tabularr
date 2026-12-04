<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use Override;

/**
 * A {@see ConnectionRegistry} serving a fixed set of connections, plus the
 * {@see ProviderAvailability} built over it.
 *
 * Availability is one production rule, {@see Connection::isUsable()}, asked in one place, so the
 * doubles that feed it have to express the interesting shapes too: a connection that is enabled
 * but has no address, or holds the `replace-me` placeholder, or is a keyless Tdarr, which is
 * legitimate. {@see allScanProviders()} keeps the convenience for the many tests that only need
 * something other than the empty case.
 */
final class StubConnectionRegistry extends ConnectionRegistry
{
    /**
     * @param list<Connection> $fixed
     * @param (\Closure(): list<Connection>)|null $source the connections as they are now, for a test
     *        that changes them between two reads
     */
    private function __construct(private readonly array $fixed, private readonly ?\Closure $source = null)
    {
        // Parent dependencies are not constructed. Every read this double answers is overridden
        // below, so none of them would ever be touched.
    }

    /** @param list<Connection> $connections */
    public static function of(array $connections): self
    {
        return new self($connections);
    }

    /**
     * The connections the callback gives each time they are read, as a save between two reads changes them.
     *
     * @param \Closure(): list<Connection> $source
     */
    public static function ofCallback(\Closure $source): self
    {
        return new self([], $source);
    }

    /** @return list<Connection> */
    private function current(): array
    {
        return $this->source === null ? $this->fixed : ($this->source)();
    }

    /** One enabled, fully credentialed connection per named `connections.type`. */
    public static function withTypes(string ...$types): self
    {
        return new self(array_map(
            static fn(string $type): Connection => self::connection($type),
            array_values($types),
        ));
    }

    /** Every provider a scan can enrich from, all reachable. */
    public static function allScanProviders(): self
    {
        return self::withTypes('sonarr', 'radarr', 'lidarr', 'plex', 'jellyfin', 'emby');
    }

    /** Nothing configured at all. */
    public static function empty(): self
    {
        return new self([]);
    }

    /** A ready-made, enabled connection of `$type`; override a field to make it unusable. */
    public static function connection(
        string $type,
        string $address = 'localhost',
        string $apiKey = 'test',
        bool $enabled = true,
    ): Connection {
        return new Connection(
            id: $type,
            name: ucfirst($type),
            type: $type,
            enabled: $enabled,
            address: $address,
            port: 1,
            ssl: false,
            baseUrl: '',
            apiKey: $apiKey,
            webUrl: '',
        );
    }

    /** The production availability service reading this double. */
    public function providers(): ProviderAvailability
    {
        return new ProviderAvailability($this);
    }

    /** @return list<Connection> */
    #[Override]
    public function getConnections(): array
    {
        return $this->current();
    }

    #[Override]
    public function getConnection(?string $id): ?Connection
    {
        foreach ($this->current() as $connection) {
            if ($connection->id === $id) {
                return $connection;
            }
        }

        return null;
    }

    /** @return list<Connection> */
    #[Override]
    public function getEnabledConnections(?string $type = null): array
    {
        return array_values(array_filter(
            $this->current(),
            static fn(Connection $connection): bool => $connection->enabled
                && ($type === null || strtolower($connection->type) === strtolower($type)),
        ));
    }
}
