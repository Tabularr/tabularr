<?php

declare(strict_types=1);

namespace App\Library\RecentChanges;

use App\Connections\Registry\ConnectionDataPurge;
use App\Connections\Registry\ConnectionRows;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Deletes how far Get Recent Changes from Managers and Servers has read a connection and its root folders as last read,
 * so a cleared connection is read again from the start.
 */
final readonly class ConnectionReadPurge implements ConnectionDataPurge
{
    private const array STATEMENTS = [
        'DELETE FROM "runtime"."connection_change_cursors"
          WHERE connection_config_key = (SELECT config_key FROM connections WHERE id = :connection_id)',
        'DELETE FROM "runtime"."mediamanager_root_reads"
          WHERE connection_config_key = (SELECT config_key FROM connections WHERE id = :connection_id)',
    ];

    public function __construct(private ConnectionRows $rows) {}

    public function clear(int $connectionId): \Generator
    {
        yield $this->rows->execute($connectionId, self::STATEMENTS);
    }

    /** A person misses none of these. */
    public function countData(int $connectionId): Result
    {
        return Result::successWithArray([], 'No counted data.', LogLevel::Debug);
    }
}
