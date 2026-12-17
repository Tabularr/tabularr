<?php

declare(strict_types=1);

namespace App\MediaServer\ProviderSetup;

use App\Connections\Registry\ConnectionRegistry;
use App\Core\Utils\ResultHandler;

/**
 * A person's decision on Metadata Matches reaches the media servers that take the title's text
 * from the Tabularr Metadata Provider through a metadata refresh of that title's own items in each
 * of them, once the scan the decision queued has fetched it.
 *
 * {@see ProviderTextServers} names the servers and their items. Each item is refreshed by its own
 * ID on the server, so the server asks its agents again for the one title the person confirmed and
 * for nothing else: never a library scan of a folder with `force=1`, and never a metadata refresh of
 * a whole library. The server keeps the fields a person locked in it. See docs/METADATA_PROVIDERS.md
 * "The Tabularr Metadata Provider".
 */
class ProviderTextRefresh
{
    public function __construct(
        private readonly ProviderTextServers $servers,
        private readonly MediaServerProviderSetups $setups,
        private readonly ConnectionRegistry $connections,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Asks each server of {@see ProviderTextServers::servers()} for a metadata refresh of the
     * title's items there, whatever its Scan Requests choice says, because a person's decision
     * asked for it.
     *
     * @return list<string> The names of the servers asked.
     */
    public function refresh(int $mediaTitleId): array
    {
        $asked = [];
        foreach ($this->servers->servers($mediaTitleId) as $server) {
            $setup = $this->setups->forType($server['connection']->type);
            if ($setup === null || $server['remoteIds'] === []) {
                continue;
            }
            $refreshed = $setup->refreshItems($server['connection'], $this->connections->buildConnectionBaseUrl($server['connection']), $server['remoteIds'])
                ->log($this->resultHandler, __METHOD__);
            if ($refreshed->isSuccess() && $refreshed->getValue() > 0) {
                $asked[] = $server['connection']->name;
            }
        }

        return $asked;
    }
}
