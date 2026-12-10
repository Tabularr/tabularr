<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;

/**
 * The remote application a tag mapping reaches, which is the one connection it names.
 *
 * The `connections` row and the config.json record are two halves of one connection:
 * `tag_mappings.connection_id` names the row and the credential lives on the record,
 * with `config_key` joining them. The provider is the connection's own type.
 *
 * Nothing is kept between calls. The container shares one instance, which lives as long as a
 * worker, so a kept answer would send pushes and Saves to an address or key the person has
 * since changed. Each call costs one indexed read, and the registry answers from its own
 * versioned cache.
 */
final class RemoteTagConnectionResolver
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly ConnectionRegistry $connectionRegistry,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /** The connection a mapping names, or null when it is gone, disabled or has no credential. */
    public function forMapping(int $connectionId): ?RemoteTagConnection
    {
        return $connectionId > 0 ? $this->one($connectionId) : null;
    }

    /**
     * The usable connection of the registry a connection id names, or null when it is gone,
     * disabled or has no credential, so a sync can ask the connection monitor about it.
     */
    public function registryConnection(int $connectionId): ?Connection
    {
        $configKey = $connectionId > 0 ? $this->configKeyFor($connectionId) : null;
        if ($configKey === null) {
            return null;
        }

        foreach ($this->connectionRegistry->getConnections() as $candidate) {
            if ($candidate->id === $configKey) {
                return $candidate->isUsable() ? $candidate : null;
            }
        }

        return null;
    }

    private function one(int $connectionId): ?RemoteTagConnection
    {
        $connection = $this->registryConnection($connectionId);

        return $connection === null ? null : $this->build(strtolower($connection->type), $connectionId, $connection);
    }

    private function configKeyFor(int $connectionId): ?string
    {
        $fetched = $this->runner->fetchAll(
            'SELECT config_key FROM connections WHERE id = :id AND deleted_at IS NULL',
            [':id' => [$connectionId, SQLITE3_INTEGER]],
            'config key for connection',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return null;
        }
        $row = $fetched->getValue()[0] ?? null;
        if ($row === null) {
            return null;
        }
        $configKey = RowCast::string($row['config_key'] ?? null);

        return $configKey === '' ? null : $configKey;
    }

    private function build(string $provider, int $connectionId, Connection $connection): ?RemoteTagConnection
    {
        $baseUrl = $this->connectionRegistry->buildConnectionBaseUrl($connection);
        $credential = trim($connection->apiKey);
        if ($baseUrl === '' || $credential === '') {
            return null;
        }

        return new RemoteTagConnection(
            $connectionId,
            $provider,
            $connection->name,
            strtolower($connection->type),
            $baseUrl,
            $credential,
            $connection->pathMappings,
        );
    }
}
