<?php

declare(strict_types=1);

namespace Tests\Support\Connections\FakeServer;

use App\Connections\Registry\Connection;
use App\MediaServer\Notify\MediaServerNotifyClient;
use App\MediaServer\Notify\MediaServerRequests;

/**
 * Tells `fakeserver` about changed directories by recording them. Each update is one request,
 * so the notifier paces them as it paces a real server's.
 */
final class FakeServerNotifyClient implements MediaServerNotifyClient
{
    /** @var list<array{connection: string, path: string, type: string}> the updates sent, in order */
    public array $sent = [];

    public function types(): array
    {
        return [FakeServerModule::TYPE];
    }

    public function asksDifferentlyBesideACopy(): bool
    {
        return false;
    }

    public function asksForTitleFolders(): bool
    {
        return false;
    }

    public function readsHeldTitles(): bool
    {
        return false;
    }

    public function keepsLeftFolders(): bool
    {
        return false;
    }

    public function listsFilesOfUnmarkedWaitingFolders(Connection $connection, string $baseUrl): ?bool
    {
        return false;
    }

    public function dropLeftFolder(Connection $connection, string $baseUrl, array $itemIds, string $from, string $to): MediaServerRequests
    {
        return new MediaServerRequests([]);
    }

    public function atRunEnd(Connection $connection, string $baseUrl, string $key): ?\Closure
    {
        return null;
    }

    public function requests(Connection $connection, string $baseUrl, array $updates, \App\MediaServer\Notify\MediaServerSender $sender): MediaServerRequests
    {
        $requests = [];
        foreach ($updates as $update) {
            $requests[] = function () use ($connection, $update): null {
                $this->sent[] = ['connection' => $connection->id, 'path' => $update['path'], 'type' => $update['type']->value];

                return null;
            };
        }

        return new MediaServerRequests($requests);
    }
}
