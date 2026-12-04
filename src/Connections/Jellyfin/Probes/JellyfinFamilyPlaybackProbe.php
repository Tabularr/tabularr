<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Probes;

use App\Config\Config;
use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Jellyfin\JellyfinModule;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Playback\PlaybackProbe;

/** Defers a file a Jellyfin or Emby server plays or holds paused, from `GET /Sessions`. */
final class JellyfinFamilyPlaybackProbe extends PlaybackProbe
{
    public function __construct(
        private readonly JellyfinFamilyApiClient $apiClient,
        private readonly ResultHandler $resultHandler,
        ConnectionRegistry $connectionRegistry,
        MonotonicClock $monotonicClock,
        LoggerInterface $logger,
        ?Config $config = null,
    ) {
        parent::__construct($connectionRegistry, $monotonicClock, $logger, $config);
    }

    #[\Override]
    protected function connectionTypes(): array
    {
        return array_map(static fn($descriptor): string => $descriptor->type, JellyfinModule::descriptors());
    }

    #[\Override]
    protected function fetchPlayingFiles(Connection $connection, string $baseUrl): ?array
    {
        $result = $this->apiClient->getPlayingFiles($baseUrl, $connection->apiKey)
            ->log($this->resultHandler, __METHOD__);

        return $result->isSuccess() ? $result->getValue() : null;
    }
}
