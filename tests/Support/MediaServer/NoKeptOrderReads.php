<?php

declare(strict_types=1);

namespace Tests\Support\MediaServer;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MediaServer\EpisodeOrders\KeptOrderRepository;

/** A store of Set Episode Order's kept reads that holds none, for a sync test that is about something else. */
final class NoKeptOrderReads extends KeptOrderRepository
{
    public function __construct() {}

    #[\Override]
    public function keptPaths(int $connectionId): Result
    {
        return Result::successWithArray([], 'No read is kept.', LogLevel::Debug);
    }

    #[\Override]
    public function forget(int $connectionId, array $titleIds): Result
    {
        return Result::successWithInt(0, 'No read is kept.', LogLevel::Debug);
    }
}
