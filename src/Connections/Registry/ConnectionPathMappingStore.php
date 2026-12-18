<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Config\Loading\ConfigNormalizer;
use App\Config\Writing\LibrariesAndConnectionsCopy;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

/**
 * Reads and writes the per-connection path mapping rules, which translate a remote path to
 * a local one and are kept in their connection's row.
 *
 * A mapping is machine wiring, like `path_mappings.client_mounts`. It describes where this
 * machine reaches a tree that the service exports, so it belongs with the connection and
 * travels with it in a backup and in the copy of the libraries and the connections.
 *
 * Every method here takes the connection's key rather than a row id, because the key is what
 * a person's settings name.
 *
 * The write changes one connection's mappings in one statement, rather than saving the whole
 * list of connections from a registry snapshot taken before it, so a rename or another
 * connection's mappings that another tab committed in between are kept.
 */
final class ConnectionPathMappingStore
{
    public function __construct(
        private readonly ConnectionRegistry          $connectionRegistry,
        private readonly ConnectionRepository        $connectionRepository,
        private readonly LibrariesAndConnectionsCopy $copy,
        private readonly VersionedCache              $versionedCache,
        private readonly ResultHandler               $resultHandler,
    ) {}

    /**
     * Every connection with its rules, in the order a person listed them.
     *
     * @return list<array{key: string, name: string, type: string, address: string, mappings: list<array{remote: string, local: string}>}>
     */
    public function listAll(): array
    {
        $rows = [];
        foreach ($this->connectionRegistry->getConnections() as $connection) {
            $rows[] = [
                'key'      => $connection->id,
                'name'     => $connection->name,
                'type'     => $connection->type,
                'address'  => $connection->address,
                'mappings' => $connection->pathMappings,
            ];
        }

        return $rows;
    }

    /** @return list<array{remote: string, local: string}> */
    public function mappingsFor(string $configKey): array
    {
        return $this->connectionRegistry->getConnection($configKey)->pathMappings ?? [];
    }

    /**
     * Replace one connection's rules, leaving every other connection untouched.
     *
     * The saved rules come back in the Result rather than being echoed from the request:
     * the normalizer canonicalises prefixes and collapses duplicates, so what was posted
     * and what is now stored are not always the same list, and the editor must show the
     * stored one.
     *
     * @param list<array{remote: string, local: string}> $mappings
     * @return Result<list<array{remote: string, local: string}>>
     */
    public function replaceFor(string $configKey, array $mappings): Result
    {
        $target = $this->connectionRegistry->getConnection($configKey);
        if ($target === null) {
            return Result::invalidArgumentFailure(
                'Unknown connection: ' . $configKey,
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        // Canonicalised here, so the row holds the same spelling a read would produce, and the
        // editor is shown what was stored rather than what it posted.
        $normalized = ConfigNormalizer::normalizePathMappings($mappings);

        $saved = $this->connectionRepository->replacePathMappings($configKey, $normalized);
        if ($saved->isFailure()) {
            return $saved;
        }
        if (!$saved->getValue()) {
            // The registry knew this connection at the start and the database does not know
            // it now, so it was deleted while this dialog was open. Saying so beats reporting
            // a save that wrote nothing.
            return Result::invalidArgumentFailure(
                'Connection no longer exists: ' . $configKey,
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        // What makes a long-lived worker, and this request's own registry, read the rows again.
        $this->versionedCache->bump(CacheNamespace::CONFIG_CONNECTIONS)->log($this->resultHandler, __METHOD__);
        $this->copy->write()->log($this->resultHandler, __METHOD__);

        return Result::successWithArray(
            $normalized,
            'Mappings saved.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The rules configured on OTHER connections that answer at the same address, as a
     * starting point for one that has none.
     *
     * The shared fact is the host filesystem, not an arbitrary named preset: a Sonarr and
     * a Radarr on one box almost always see the same tree, and one production config had
     * the identical three rules pasted into five connections. Same-address only, and only
     * as a suggestion. Dockerized services on one host routinely see different container
     * paths, such as `/movies` against `/data/movies`, so this can never be an inherited
     * value.
     *
     * @return list<array{remote: string, local: string}>
     */
    public function suggestionsFor(string $configKey): array
    {
        $target = $this->connectionRegistry->getConnection($configKey);
        if ($target === null || $target->address === '') {
            return [];
        }

        $suggestions = [];
        $seen = [];
        foreach ($this->connectionRegistry->getConnections() as $connection) {
            if ($connection->id === $target->id || !$this->sameHost($connection, $target)) {
                continue;
            }
            foreach ($connection->pathMappings as $mapping) {
                $key = $mapping['remote'] . "\0" . $mapping['local'];
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $suggestions[] = $mapping;
            }
        }

        return $suggestions;
    }

    private function sameHost(Connection $a, Connection $b): bool
    {
        return strcasecmp(trim($a->address), trim($b->address)) === 0;
    }
}
