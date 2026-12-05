<?php

declare(strict_types=1);

namespace App\MediaServer\ProviderSetup;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Notify\MediaServerNotifier;
use App\MediaServer\Repositories\MediaServerTitleRepository;

/**
 * The media servers that take a title's text from the Tabularr Metadata Provider, which a person's
 * decision on Metadata Matches reaches through a refresh of the title in each of them.
 *
 * A server takes the text where one of its libraries that holds the title has the provider in its
 * agent, as {@see ProviderAgentLibraries} kept it from the server's last reading. A refresh of the
 * title's folder there is forced, so the server reads its agents again and takes the text the
 * decision's fetch gave the provider, as it would at its own next refresh. It keeps the fields a
 * person locked in the server. See docs/METADATA_PROVIDERS.md "The Tabularr Metadata Provider".
 */
class ProviderTextRefresh
{
    public function __construct(
        private readonly ProviderAgentLibraries $agentLibraries,
        private readonly ConnectionRegistry $connections,
        private readonly MediaServerTitleRepository $titles,
        private readonly MediaServerNotifier $notifier,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Each enabled server whose library with the provider in its agent holds an item of the title,
     * with the TMDB and TheTVDB IDs its items there hold, which say what the server matched.
     *
     * @return list<array{connection: Connection, tmdbIds: list<string>, tvdbIds: list<string>}>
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
                'tmdbIds' => array_values(array_unique(array_filter(array_column($inLibraries, 'tmdbId'), static fn(string $id): bool => $id !== ''))),
                'tvdbIds' => array_values(array_unique(array_filter(array_column($inLibraries, 'tvdbId'), static fn(string $id): bool => $id !== ''))),
            ];
        }

        return $out;
    }

    /**
     * Asks each server of {@see servers()} to read the title's folder again in full, whatever its
     * Scan Requests choice says, because a person's decision asked for it.
     *
     * @return list<string> The names of the servers asked.
     */
    public function refresh(int $mediaTitleId, string $titlePath): array
    {
        $asked = [];
        foreach ($this->servers($mediaTitleId) as $server) {
            if ($this->notifier->refreshTitleFor($server['connection']->id, $titlePath)) {
                $asked[] = $server['connection']->name;
            }
        }

        return $asked;
    }
}
