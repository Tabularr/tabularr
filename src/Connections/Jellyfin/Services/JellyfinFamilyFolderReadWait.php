<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Services;

use App\Config\SettingsRegistry;
use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionProperty;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ServiceVersionObserver;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use Override;

/**
 * Reads how long a Jellyfin or Emby server waits before it reads a folder a library scan request
 * names, and keeps it with the connection, where {@see \App\MediaServer\Notify\ServerFolderReadWait}
 * reads it.
 *
 * Both servers wait their library monitor delay after the request, and Emby starts its wait over on
 * each new request: Jellyfin 10.11.11 at its 60 listed a renamed series 62.7 s after the request,
 * and Emby 4.9.5 at its 90 read a folder 90 s after it (lab guest 1547, 2026-12-19). The connection
 * monitor hands every connection that answered to {@see observe()}, which asks the server again once
 * {@see SettingsRegistry::MEDIASERVER_FOLDER_READ_WAIT_ASK_SECONDS} have passed, as often as the
 * monitor asks a media manager whether it writes NFO files.
 */
final class JellyfinFamilyFolderReadWait implements ServiceVersionObserver
{
    /** @var array<string, float> when each connection was last asked, by its key */
    private array $askedAt = [];

    public function __construct(
        private readonly JellyfinFamilyApiClient $client,
        private readonly ConnectionRegistry $registry,
        private readonly ConnectionRepository $connections,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $resultHandler,
    ) {}

    #[Override]
    public function observe(Connection $connection, string $version): void
    {
        $type = strtolower($connection->type);
        if (!in_array($type, ['jellyfin', 'emby'], true)) {
            return;
        }
        $last = $this->askedAt[$connection->id] ?? null;
        if ($last !== null && $this->clock->now() - $last < SettingsRegistry::MEDIASERVER_FOLDER_READ_WAIT_ASK_SECONDS) {
            return;
        }
        $this->askedAt[$connection->id] = $this->clock->now();
        $delay = $this->client->getLibraryMonitorDelay($this->registry->buildConnectionBaseUrl($connection), trim($connection->apiKey))
            ->log($this->resultHandler, __METHOD__);
        if ($delay->isFailure()) {
            return;
        }
        $id = $this->connections->getIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);
        if ($id->isSuccess() && $id->getValue() > 0) {
            $this->connections->mergeProperties($id->getValue(), [ConnectionProperty::FolderReadWait->value => $delay->getValue()])->log($this->resultHandler, __METHOD__);
        }
    }
}
