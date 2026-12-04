<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

use App\Connections\Registry\Connection;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;

/**
 * Typed model for the media manager connection that covers a library path.
 *
 * Hydrated from a row joining `library_paths` to `connections` (see
 * {@see \App\MediaManager\Repositories\MediaManagerSatelliteRepository::resolveMediaManagerConnectionForPath()}),
 * this is the database-sourced counterpart to the config.json-sourced
 * {@see \App\Connections\Registry\Connection} value object. It carries the two things the plain
 * {@see Connection} value object cannot: the normalized library-path prefix used for
 * longest-match resolution ({@see $candidatePath}) and the `connections.id` surrogate key
 * ({@see $id}).
 *
 * Casting happens exactly once, here in {@see fromRow()} through {@see RowCast}. Callers
 * read typed properties and use {@see toConnection()} to bridge to the shared
 * {@see Connection} value object instead of re-casting a loose array row at every call
 * site.
 */
final readonly class MediaManagerPathConnection
{
    public function __construct(
        public string $candidatePath,
        public int    $id,
        public string $configKey,
        public string $name,
        public string $type,
        public string $address,
        public int    $port,
        public bool   $ssl,
        public string $baseUrl,
        #[\SensitiveParameter]
        public string $apiKey,
        public string $mediaType,
    ) {}

    /**
     * @param array<string, mixed> $row raw SQLite ASSOC row joining library_paths to connections
     */
    public static function fromRow(array $row): self
    {
        $candidatePath = PathNormalizer::normalize(RowCast::string($row['path'] ?? null));

        return new self(
            candidatePath: $candidatePath,
            id           : RowCast::int($row['id'] ?? null),
            configKey    : RowCast::string($row['config_key'] ?? null),
            name         : RowCast::string($row['name'] ?? null),
            type         : RowCast::string($row['type'] ?? null),
            address      : RowCast::string($row['address'] ?? null),
            port         : RowCast::int($row['port'] ?? null),
            ssl          : RowCast::bool($row['ssl'] ?? null),
            baseUrl      : RowCast::string($row['base_url'] ?? null),
            apiKey       : RowCast::string($row['api_key'] ?? null),
            mediaType    : RowCast::string($row['media_type'] ?? 'unknown'),
        );
    }

    /**
     * Bridges to the shared {@see Connection} value object so consumers that only need
     * connection settings (address, port, ssl, base URL, API key) can treat a
     * database-sourced connection identically to a config.json-sourced one. The
     * `config_key` becomes the value object's `id`. The connection is always `enabled`,
     * because the query already filters to enabled rows, and it carries no `web_url`.
     */
    public function toConnection(): Connection
    {
        return new Connection(
            $this->configKey,
            $this->name,
            $this->type,
            true,
            $this->address,
            $this->port,
            $this->ssl,
            $this->baseUrl,
            $this->apiKey,
            '',
        );
    }
}
