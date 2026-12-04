<?php

declare(strict_types=1);

namespace App\Connections\Plex\Probes;

use App\Config\Config;
use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\PlexModule;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Playback\PlaybackProbe;

/** Defers a file a Plex server plays or holds paused, from `GET /status/sessions`. */
final class PlexPlaybackProbe extends PlaybackProbe
{
    public function __construct(
        private readonly PlexApiClient $plexApiClient,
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
        return array_map(static fn($descriptor): string => $descriptor->type, PlexModule::descriptors());
    }

    #[\Override]
    protected function fetchPlayingFiles(Connection $connection, string $baseUrl): ?array
    {
        $result = $this->plexApiClient->getPlayingFiles($baseUrl, $connection->apiKey)
            ->log($this->resultHandler, __METHOD__);

        return $result->isSuccess() ? $result->getValue() : null;
    }
}
