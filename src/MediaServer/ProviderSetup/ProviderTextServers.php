<?php

declare(strict_types=1);

namespace App\MediaServer\ProviderSetup;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Repositories\MediaServerTitleRepository;

/**
 * The media servers that take a title's text from the Tabularr Metadata Provider, with what each
 * matched the title to. Metadata Matches reads them while a person waits for the notice after
 * Confirm, and {@see ProviderTextRefresh} asks them to refresh the title once the scan the decision
 * queued has fetched it.
 *
 * A server takes the text where one of its libraries that holds the title has the provider in its
 * agent, as {@see ProviderAgentLibraries} kept it from the server's last reading. The read is apart
 * from the refresh, so the request reaches only the one query of
 * {@see MediaServerTitleRepository::itemsOfTitle()}, and none of the notifier's.
 */
class ProviderTextServers
{
    public function __construct(
        private readonly ProviderAgentLibraries $agentLibraries,
        private readonly ConnectionRegistry $connections,
        private readonly MediaServerTitleRepository $titles,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Each enabled server whose library with the provider in its agent holds an item of the title,
     * with the server's own ids of those items, and the TMDB and TheTVDB IDs they hold, which say
     * what the server matched.
     *
     * @return list<array{connection: Connection, remoteIds: list<string>, tmdbIds: list<string>, tvdbIds: list<string>}>
     */
    public function servers(int $mediaTitleId): array
    {
        $held = $this->agentLibraries->held();
        if ($held === []) {
            return [];
        }
        $items = $this->titles->itemsOfTitle($mediaTitleId)->log($this->resultHandler, __METHOD__);
        if ($items->isFailure() || $items->getValue() === []) {
            return [];
        }
        $out = [];
        foreach ($held as $connectionKey => $libraryIds) {
            $connection = $this->connections->getConnection($connectionKey);
            if ($connection === null || !$connection->enabled) {
                continue;
            }
            $inLibraries = array_filter($items->getValue(), static fn(array $item): bool => $item['connection'] === $connectionKey && in_array($item['libraryId'], $libraryIds, true));
            if ($inLibraries === []) {
                continue;
            }
            $out[] = [
                'connection' => $connection,
                'remoteIds' => array_values(array_unique(array_filter(array_column($inLibraries, 'remoteId'), static fn(string $id): bool => $id !== ''))),
                'tmdbIds' => array_values(array_unique(array_filter(array_column($inLibraries, 'tmdbId'), static fn(string $id): bool => $id !== ''))),
                'tvdbIds' => array_values(array_unique(array_filter(array_column($inLibraries, 'tvdbId'), static fn(string $id): bool => $id !== ''))),
            ];
        }

        return $out;
    }
}
