<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Runs every domain's purge for a connection whose type is about to change, in order, and
 * stops at the first failure so the caller's transaction rolls the others back.
 */
final readonly class ConnectionTypeChangePurges implements ConnectionTypeChangePurge
{
    /** @var list<ConnectionTypeChangePurge> */
    private array $purges;

    public function __construct(ConnectionTypeChangePurge ...$purges)
    {
        $this->purges = array_values($purges);
    }

    public function purgeConnection(int $connectionId): Result
    {
        foreach ($this->purges as $purge) {
            $purged = $purge->purgeConnection($connectionId);
            if ($purged->isFailure()) {
                return $purged;
            }
        }

        return Result::success('Purged the rows of connection ' . $connectionId . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
