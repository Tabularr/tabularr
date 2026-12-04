<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;

/**
 * Builds a {@see ServarrContext} from a connection without a title path, for
 * naming-config and custom-format calls that are instance-wide rather than per file.
 */
final class ServarrConnectionContextFactory
{
    public function __construct(
        private readonly ConnectionRegistry $connectionRegistry,
    ) {}

    /**
     * The same context from loose parts, for a caller holding no `Connection`.
     *
     * @param list<array{remote: string, local: string}> $pathMappings
     */
    public function fromParts(
        string $type,
        string $baseUrl,
        #[\SensitiveParameter]
        string $apiKey,
        string $connectionName,
        array $pathMappings = [],
    ): ?ServarrContext {
        $meta = ServarrTypeMeta::forType(strtolower($type));
        if ($meta === null || $baseUrl === '') {
            return null;
        }

        return new ServarrContext($meta, '', $baseUrl, $apiKey, null, $connectionName, $pathMappings);
    }

    public function fromConnection(Connection $connection, ?int $dbId = null): ?ServarrContext
    {
        $meta = ServarrTypeMeta::forType(strtolower($connection->type));
        if ($meta === null) {
            return null;
        }

        $baseUrl = $this->connectionRegistry->buildConnectionBaseUrl($connection);
        if ($baseUrl === '') {
            return null;
        }

        return new ServarrContext(
            $meta,
            '',
            $baseUrl,
            $connection->apiKey,
            $dbId,
            $connection->name,
            $connection->pathMappings,
            $connection->scanRequests,
        );
    }
}
