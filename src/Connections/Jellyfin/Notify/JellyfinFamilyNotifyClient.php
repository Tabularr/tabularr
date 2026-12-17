<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Notify;

use App\Connections\Jellyfin\Services\JellyfinFamilySyncService;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Notify\MediaServerNotifyClient;
use App\MediaServer\Notify\MediaServerRequests;
use App\MediaServer\Notify\MediaServerSender;

/**
 * Tells Jellyfin or Emby that directories changed, with the whole batch in one
 * `/Library/Media/Updated` request.
 *
 * A move needs nothing more. Jellyfin reads the paths of one request as a set and ignores the
 * change kind, and an item's id is the hash of its path, so a moved title is a new item whose
 * subtitles are read afresh, in any order. Read in Jellyfin 10.11.11's source. The request leaves
 * through {@see JellyfinFamilyMediaUpdates}, which keeps out a path that would scan a whole library.
 */
final readonly class JellyfinFamilyNotifyClient implements MediaServerNotifyClient
{
    public function __construct(
        private JellyfinFamilyMediaUpdates $mediaUpdates,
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

    /** Jellyfin and Emby are told each changed folder as it is. */
    public function asksForTitleFolders(): bool
    {
        return false;
    }

    public function atRunEnd(Connection $connection, string $baseUrl, string $key): ?\Closure
    {
        return null;
    }

    public function requests(Connection $connection, string $baseUrl, array $updates, MediaServerSender $sender): MediaServerRequests
    {
        $method = __METHOD__;
        $updates = array_map(static fn(array $update): array => ['path' => $update['path'], 'type' => $update['type']], $updates);
        $kept = $this->mediaUpdates->kept($connection, $baseUrl, $updates, $sender)->log($this->resultHandler, $method);
        if ($kept->isFailure()) {
            return new MediaServerRequests([], [], false);
        }
        $updates = $kept->getValue();
        if ($updates === []) {
            return new MediaServerRequests([]);
        }

        return new MediaServerRequests([
            function () use ($baseUrl, $connection, $updates, $method, $sender): void {
                $told = $this->mediaUpdates
                    ->send($connection, $baseUrl, $updates, $sender)
                    ->log($this->resultHandler, $method);
                $failure = ConnectionFailure::of($told);
                if ($told->isFailure() && $failure !== null) {
                    $this->runWatch?->failed($connection->id, $failure);
                }
            },
        ]);
    }
}
