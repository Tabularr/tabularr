<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/** Reads, sets, and takes away the field locks of one media server type's items. */
interface MediaServerMetadataLocks extends ConnectionPort
{
    /**
     * What tells this server from another one at the same address.
     *
     * @return Result<string>
     */
    public function serverId(Connection $connection, string $baseUrl): Result;

    /**
     * The items as the server shows them now, by their ids. One the server no longer holds is absent.
     *
     * @param list<string> $remoteIds
     * @return Result<array<array-key, LockItem>>
     */
    public function items(Connection $connection, string $baseUrl, array $remoteIds): Result;

    /**
     * Locks or unlocks fields of items of one kind in one library. The server answers the same
     * whether or not an item took it, so the caller reads the items again.
     *
     * @param non-empty-list<string> $remoteIds
     * @param non-empty-list<LockField> $fields
     * @return Result<null>
     */
    public function set(Connection $connection, string $baseUrl, string $libraryId, LockItemKind $kind, array $remoteIds, array $fields, bool $locked): Result;
}
