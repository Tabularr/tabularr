<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Notify;

use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Jellyfin\Services\JellyfinFamilySyncService;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Notify\MediaServerNotifyClient;
use App\MediaServer\Notify\MediaServerRequests;

/**
 * Tells Jellyfin or Emby that directories changed, with the whole batch in one
 * `/Library/Media/Updated` request.
 *
 * A move needs nothing more. Jellyfin reads the paths of one request as a set and ignores the
 * change kind, and an item's id is the hash of its path, so a moved title is a new item whose
 * subtitles are read afresh, in any order. Read in Jellyfin 10.11.11's source.
 */
final readonly class JellyfinFamilyNotifyClient implements MediaServerNotifyClient
{
    public function __construct(
        private JellyfinFamilyApiClient $apiClient,
        private ResultHandler           $resultHandler,
        /**
         * The open run's watch, which a request that did not answer tells, so the run asks the
         * server nothing more and names it once. Optional for the tests, and the container names it.
         */
        private ?ConnectionRunWatch     $runWatch = null,
    ) {}

    public function types(): array
    {
        return JellyfinFamilySyncService::familyTypes();
    }

    public function asksDifferentlyBesideACopy(): bool
    {
        return false;
    }

    public function atRunEnd(Connection $connection, string $baseUrl, string $key): ?\Closure
    {
        return null;
    }

    public function requests(Connection $connection, string $baseUrl, array $updates): MediaServerRequests
    {
        $method = __METHOD__;
        $updates = array_map(static fn(array $update): array => ['path' => $update['path'], 'type' => $update['type']], $updates);

        return new MediaServerRequests([
            function () use ($baseUrl, $connection, $updates, $method): void {
                $told = $this->apiClient
                    ->notifyLibraryUpdates($baseUrl, $connection->apiKey, $updates)
                    ->log($this->resultHandler, $method);
                $failure = ConnectionFailure::of($told);
                if ($told->isFailure() && $failure !== null) {
                    $this->runWatch?->failed($connection->id, $failure);
                }
            },
        ]);
    }
}
