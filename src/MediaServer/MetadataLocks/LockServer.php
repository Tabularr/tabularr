<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

use App\Config\Model\PathMapper;
use App\Connections\Registry\Connection;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;

/** One media server whose items have field locks, as it is connected. */
final readonly class LockServer
{
    /**
     * @param string $id What tells the server, as it answered.
     * @param PathMapper $mapper The connection's mapper, which logs a path it refuses.
     */
    public function __construct(
        private MediaServerMetadataLocks $service,
        public Connection $connection,
        private string $baseUrl,
        public int $connectionId,
        public string $id,
        private PathMapper $mapper,
    ) {}

    /**
     * @param list<string> $remoteIds
     * @return Result<array<array-key, LockItem>>
     */
    public function items(array $remoteIds): Result
    {
        return $this->service->items($this->connection, $this->baseUrl, $remoteIds);
    }

    /**
     * @param non-empty-list<string> $remoteIds
     * @param non-empty-list<LockField> $fields
     * @return Result<null>
     */
    public function set(string $libraryId, LockItemKind $kind, array $remoteIds, array $fields, bool $locked): Result
    {
        return $this->service->set($this->connection, $this->baseUrl, $libraryId, $kind, $remoteIds, $fields, $locked);
    }

    /** Whether the item is of this file here. */
    public function holds(LockItem $item, string $path): bool
    {
        $key = PathNormalizer::onDiskKey($path);

        return array_any(
            $item->paths,
            fn(string $remote): bool => array_any($this->mapper->toLocalCandidates($remote), static fn(string $local): bool => PathNormalizer::onDiskKey($local) === $key),
        );
    }
}
