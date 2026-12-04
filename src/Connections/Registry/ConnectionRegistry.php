<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;

/**
 * The single read API for the connections defined in config.json.
 *
 * This owns everything that used to be a connection method on {@see Config}
 * (`getConnections`, `getConnection`, `getEnabledConnections`, `buildConnectionBaseUrl`,
 * `buildConnectionWebUrl`). Extracting it keeps Config focused and, crucially, fixes
 * cross-worker staleness: the normalized set is loaded
 * through {@see VersionedCache} keyed by {@see CacheNamespace::CONFIG_CONNECTIONS}, so a
 * `saveConnections()` in one FrankenPHP worker (which bumps that namespace) makes every other
 * worker reload on its next request instead of serving a boot-time snapshot forever.
 *
 * Resolved as a shared (singleton) instance by the DI container; the cross-worker freshness
 * lives in the injected {@see VersionedCache} it delegates to, not in this object's own state.
 */
class ConnectionRegistry
{
    public function __construct(
        private readonly Config               $config,
        private readonly ConfigDocumentLoader $documentLoader,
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
        $documentResult = $this->documentLoader->load($this->config->getConfigJsonPath());
        if ($documentResult->isFailure()) {
            $this->logger->error('Failed to load config document: ' . $documentResult->getMessage(), LogCategory::forClass(self::class));
            return [];
        }

        $connectionsResult = $this->normalizer->normalizeConnections((array) ($documentResult->getValue()['connections'] ?? []));
        if ($connectionsResult->isFailure()) {
            $this->logger->error('Failed to normalize connections: ' . $connectionsResult->getMessage(), LogCategory::forClass(self::class));
            return [];
        }

        return $connectionsResult->getValue();
    }
}
