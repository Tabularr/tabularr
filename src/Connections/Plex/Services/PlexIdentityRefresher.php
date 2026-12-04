<?php

declare(strict_types=1);

namespace App\Connections\Plex\Services;

use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Registry\ConnectionProperty;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Utils\ResultHandler;
use App\MediaServer\MediaServerIdentityRefresh;

/**
 * Stores the id each enabled Plex server answers with after a connection save, so a changed
 * address that reaches another server is known before the next sync.
 *
 * A server that does not answer changes nothing and is asked again by its next sync.
 */
class PlexIdentityRefresher implements MediaServerIdentityRefresh
{
    public function __construct(
        private readonly PlexApiClient $apiClient,
        private readonly ConnectionRepository $connectionRepository,
        private readonly ConnectionRegistry $connectionRegistry,
        private readonly ResultHandler $resultHandler,
    ) {}

    public function refreshAll(): void
    {
        foreach ($this->connectionRegistry->getEnabledConnections('plex') as $connection) {
            $token = trim($connection->apiKey);
            $connectionId = $this->connectionRepository->getIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);
            if ($token === '' || $connectionId->isFailure() || $connectionId->getValue() < 1) {
                continue;
            }
            $identity = $this->apiClient->getIdentity($this->connectionRegistry->buildConnectionBaseUrl($connection), $token)
                ->log($this->resultHandler, __METHOD__);
            if ($identity->isFailure()) {
                continue;
            }
            $this->connectionRepository->recordServerId($connectionId->getValue(), ConnectionProperty::PlexMachineIdentifier, $identity->getValue())
                ->log($this->resultHandler, __METHOD__);
        }
    }
}
