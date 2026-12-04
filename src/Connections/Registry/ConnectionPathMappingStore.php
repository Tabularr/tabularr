<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Config\Config;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Writing\ConfigJsonStore;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

/**
 * Reads and writes the per-connection path mapping rules, which translate a remote path to
 * a local one and live under their connection in config.json.
 *
 * They live in config.json rather than in a table. A `connection_path_mappings` table keyed
 * by the integer id of the `connections` mirror puts the parent in one store and its
 * children in another, and the mirror is rebuilt from config.json on every connection save.
 * The seam shows the first time someone exercises it: a user who deletes the data directory
 * and keeps config.json gets every connection back with its address, port and API key
 * intact and its mappings gone. The split also strands the rows of a connection deleted
 * from config.json behind a foreign key nothing looks up again.
 *
 * A mapping is machine wiring, like `path_mappings.client_mounts`. It describes where this
 * machine reaches a tree that the service exports. Machine wiring belongs in the file that
 * holds the connection it belongs to, and travels, or does not travel, with it.
 *
 * Every method here takes the connection's config.json key rather than a row id. The
 * integer id is not identity, because the mirror's insert order assigns it and a rebuild
 * can reassign it, so a mapping addressed by it is addressed by a moving target.
 *
 * The write edits one key, and edits it inside the read. Handing
 * {@see \App\Library\Services\LibraryConfigSyncService::saveConnections()} a payload built
 * from a registry snapshot taken before the write replaces the whole `connections` key with
 * that snapshot, so anything another writer committed in between, a rename or another
 * connection's mappings, is put back as it was. Two browser tabs is all it takes. The edit
 * happens inside {@see ConfigJsonStore::mutate()}'s own read-modify-write, against the
 * document that call re-read and under the lock it holds, and it touches one connection's
 * `path_mappings`.
 *
 * The mirror is not re-synced, and not only because that is cheaper. Mappings are not in
 * the `connections` table, and rebuilding it reassigns the integer ids this class exists to
 * stop depending on. `CONFIG_CONNECTIONS` is still bumped, which is what makes a
 * long-lived FrankenPHP worker re-read the file.
 */
final class ConnectionPathMappingStore
{
    public function __construct(
        private readonly ConnectionRegistry $connectionRegistry,
        private readonly ConfigJsonStore    $configJsonStore,
        private readonly Config             $config,
        private readonly VersionedCache     $versionedCache,
        private readonly ResultHandler      $resultHandler,
    ) {}

    /**
     * Every connection with its rules, in config order.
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

        // Canonicalised here because this write bypasses the whole-payload path: the file
        // must hold the same spelling a read would produce, and the editor is shown what
        // was stored rather than what it posted.
        $normalized = ConfigNormalizer::normalizePathMappings($mappings);

        $applied = false;
        $mutateResult = $this->configJsonStore->mutate(
            $this->config->getConfigJsonPath(),
            static function (array $document) use ($configKey, $normalized, &$applied): array {
                /** @var array<string, mixed> $connections */
                $connections = is_array($document['connections'] ?? null) ? $document['connections'] : [];
                if (!is_array($connections[$configKey] ?? null)) {
                    return $document;
                }
                $connections[$configKey]['path_mappings'] = $normalized;
                $document['connections'] = $connections;
                $applied = true;

                return $document;
            },
        );
        if ($mutateResult->isFailure()) {
            return Result::fileSystemFailure($mutateResult->getMessage());
        }
        if (!$applied) {
            // The registry knew this connection at the start and config.json does not
            // know it now, so it was deleted while this dialog was open. Saying so beats
            // reporting a save that wrote nothing.
            return Result::invalidArgumentFailure(
                'Connection no longer exists: ' . $configKey,
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        // What makes a long-lived worker (and this request's own registry) re-read the file.
        $this->versionedCache->bump(CacheNamespace::CONFIG_CONNECTIONS)->log($this->resultHandler, __METHOD__);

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
