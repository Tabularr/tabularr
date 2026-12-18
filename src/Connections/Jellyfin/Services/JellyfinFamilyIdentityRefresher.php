<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Services;

use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionProperty;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Utils\ResultHandler;
use App\MediaServer\MediaServerIdentityRefresh;

/**
 * The single owner of discovering a Jellyfin or Emby connection's own server id and storing
 * it.
 *
 * The value is the `serverId` both projects' web clients put in a detail route, and Emby's
 * will not resolve a bare `?id=` without it; see
 * {@see \App\Web\Services\MediaRowEnricher::buildMediaServerLink()}.
 *
 * It is a service rather than two call sites, because two unrelated places reach it: the
 * library sync in {@see JellyfinFamilySyncService::confirmServer()} and the connection save
 * path in {@see \App\Library\Services\LibrariesAndConnectionsSave::saveConnections()}. Both need
 * the same three steps in the same order, being probe, merge onto the connection row and
 * log, and a second hand-rolled copy is the kind of duplicate that drifts once and then
 * reports success while writing nothing.
 *
 * Every path here swallows failure after logging it, as the Plex sync's identity refresh
 * does. A briefly unreachable server must not fail a metadata walk or block a settings save.
 * A miss costs one deep link rendered without its `serverId` until the next attempt.
 */
class JellyfinFamilyIdentityRefresher implements MediaServerIdentityRefresh
{
    public function __construct(
        private readonly JellyfinFamilyApiClient $apiClient,
        private readonly ConnectionRepository    $connectionRepository,
        private readonly ConnectionRegistry      $connectionRegistry,
        private readonly ResultHandler           $resultHandler,
    ) {}

    /**
     * Discovers and stores the server id for one already-resolved connection row.
     *
     * `$connectionId` is the `connections`-table integer key rather than the config key,
     * because the property is stored on that row's `properties_json`.
     */
    public function refresh(int $connectionId, string $baseUrl, #[\SensitiveParameter] string $token): void
    {
        if ($connectionId < 1 || trim($baseUrl) === '' || trim($token) === '') {
            return;
        }

        $serverIdResult = $this->apiClient->getServerId($baseUrl, $token);
        $this->resultHandler->log($serverIdResult, __METHOD__);
        if ($serverIdResult->isFailure()) {
            return;
        }

        $recorded = $this->connectionRepository->recordServerId($connectionId, ConnectionProperty::MediaServerId, $serverIdResult->getValue());
        $this->resultHandler->log($recorded, __METHOD__);
    }

    /**
     * Discovers the server id for every enabled Jellyfin/Emby connection.
     *
     * Called after a connection save, so the id lands the moment a server is configured
     * rather than waiting for the next library walk. The id is static, so a sync is a
     * disproportionate price for one 32-character string, and a user who has just added a
     * server would otherwise see broken deep links until an unrelated task ran.
     */
    public function refreshAll(): void
    {
        foreach (JellyfinFamilySyncService::familyTypes() as $type) {
            foreach ($this->connectionRegistry->getEnabledConnections($type) as $connection) {
                $this->refreshConnection($connection);
            }
        }
    }

    /**
     * Resolves one config-level connection to its table row and refreshes it.
     *
     * A connection with no `connections` row yields no work. On the save path
     * `syncFromConfig()` writes the row earlier in the same request, so the only way to land
     * here is a save that already failed and reported itself.
     */
    private function refreshConnection(Connection $connection): void
    {
        $connectionIdResult = $this->connectionRepository->getIdByConfigKey($connection->id);
        $this->resultHandler->log($connectionIdResult, __METHOD__);
        if ($connectionIdResult->isFailure()) {
            return;
        }

        $this->refresh(
            $connectionIdResult->getValue(),
            $this->connectionRegistry->buildConnectionBaseUrl($connection),
            trim($connection->apiKey),
        );
    }
}
