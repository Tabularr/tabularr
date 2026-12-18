<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Config\Loading\ConfigNormalizer;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;

/**
 * The single read API for the connections, which the `connections` table holds.
 *
 * The normalized set is loaded through {@see VersionedCache} keyed by
 * {@see CacheNamespace::CONFIG_CONNECTIONS}, so a save of the connections in one FrankenPHP worker,
 * which bumps that namespace, makes every other worker read the table again on its next request
 * instead of serving what it read at its start. {@see StoredLibrariesAndConnections} reads the
 * rows in the shape {@see ConfigNormalizer} normalizes.
 *
 * Resolved as a shared (singleton) instance by the DI container; the cross-worker freshness
 * lives in the injected {@see VersionedCache} it delegates to, not in this object's own state.
 */
class ConnectionRegistry
{
    public function __construct(
        private readonly StoredLibrariesAndConnections $stored,
        private readonly ConfigNormalizer     $normalizer,
        private readonly VersionedCache       $cache,
        private readonly LoggerInterface      $logger,
    ) {}

    /** @return list<Connection> */
    public function getConnections(): array
    {
        return array_values($this->all());
    }

    public function getConnection(?string $id): ?Connection
    {
        if ($id === null || trim($id) === '') {
            return null;
        }

        return $this->all()[ConfigNormalizer::sanitizeKey($id)] ?? null;
    }

    /** @return list<Connection> */
    public function getEnabledConnections(?string $type = null): array
    {
        $type = $type !== null ? strtolower(trim($type)) : null;

        return array_values(array_filter(
            $this->all(),
            static fn(Connection $connection): bool => $connection->enabled
                && ($type === null || $connection->type === $type),
        ));
    }

    /** The URL a connection's API answers at: its type's fixed base URL, else its own address. */
    public function buildConnectionBaseUrl(Connection $connection): string
    {
        return $connection->apiUrl();
    }

    /**
     * Returns the web-facing base URL for a connection.
     * If web_url is set it is used as-is (intended for browser links when browsing remotely).
     * Falls back to buildConnectionBaseUrl() when web_url is blank.
     */
    public function buildConnectionWebUrl(Connection $connection): string
    {
        return $connection->browserUrl();
    }

    /** @return array<string, Connection> */
    private function all(): array
    {
        return $this->cache->get(
            CacheNamespace::CONFIG_CONNECTIONS,
            'all',
            fn(): array => $this->load(),
        );
    }

    /** @return array<string, Connection> */
    private function load(): array
    {
        $entries = $this->stored->connectionEntries();
        if ($entries->isFailure()) {
            $this->logger->error('Failed to read the connections: ' . $entries->getMessage(), LogCategory::forClass(self::class));
            return [];
        }

        $connectionsResult = $this->normalizer->normalizeConnections($entries->getValue());
        if ($connectionsResult->isFailure()) {
            $this->logger->error('Failed to normalize connections: ' . $connectionsResult->getMessage(), LogCategory::forClass(self::class));
            return [];
        }

        return $connectionsResult->getValue();
    }
}
