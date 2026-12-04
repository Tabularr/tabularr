<?php

declare(strict_types=1);

namespace App\Web\PlexProvider;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionTypes;

/**
 * Which of the provider's needs this install does not meet yet, for the Experimental callout of the
 * Custom Metadata Provider for Plex section and the Add to Plex dialog.
 *
 * It reads only the connections, never a server, so the page draws without waiting. Plex's version
 * and the address Plex reaches are not known here, so the callout names those and never flags them.
 */
final readonly class PlexProviderNeeds
{
    /** No Plex connection allows Add to Plex to change a library's agent. */
    public const string PERMISSION = 'permission';

    /**
     * No connection of a provider whose text is passed on only under the person's own key, which is
     * TheTVDB, has such a key.
     */
    public const string THETVDB_KEY = 'thetvdb_key';

    public function __construct(
        private ConnectionRegistry $connections,
        private PlexProviderServers $servers,
    ) {}

    /** @return list<self::PERMISSION|self::THETVDB_KEY> */
    public function missing(): array
    {
        $missing = [];
        if (!array_any($this->servers->all(), static fn(Connection $connection): bool => $connection->allows(ConnectionChange::LibraryAgents))) {
            $missing[] = self::PERMISSION;
        }
        if (!array_any(
            $this->connections->getEnabledConnections(),
            static fn(Connection $connection): bool => (ConnectionTypes::find($connection->type)->textNeedsOwnKey ?? false) && $connection->hasUsableApiKey(),
        )) {
            $missing[] = self::THETVDB_KEY;
        }

        return $missing;
    }
}
