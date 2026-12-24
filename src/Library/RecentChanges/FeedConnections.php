<?php

declare(strict_types=1);

namespace App\Library\RecentChanges;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRole;

/**
 * The media manager and media server connections whose type has a change feed.
 *
 * It is apart from {@see RecentChangesSync}, which reads those feeds, because the background
 * runner asks only which connections there are, before it starts a run, and would otherwise hold
 * the code of every read the sync can make.
 */
class FeedConnections
{
    public function __construct(
        private readonly ConnectionRegistry $connectionRegistry,
        private readonly ConnectionChangeFeeds $feeds,
    ) {}

    /**
     * The connections a run can read.
     *
     * @return list<Connection>
     */
    public function usable(): array
    {
        return array_values(array_filter($this->enabled(), static fn(Connection $connection): bool => $connection->isUsable()));
    }

    /**
     * The enabled connections of those types that hold no API key, which a run leaves out.
     *
     * @return list<Connection>
     */
    public function keyless(): array
    {
        return array_values(array_filter($this->enabled(), static fn(Connection $connection): bool => $connection->lacksApiKey()));
    }

    /** @return list<Connection> */
    private function enabled(): array
    {
        return array_values(array_filter(
            $this->connectionRegistry->getEnabledConnections(),
            fn(Connection $connection): bool => in_array(ConnectionRole::forType($connection->type), [ConnectionRole::MediaManager, ConnectionRole::MediaServer], true)
                && $this->feeds->forType($connection->type) !== null,
        ));
    }
}
