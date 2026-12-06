<?php

declare(strict_types=1);

namespace App\MediaServer\ProviderSetup;

use App\MediaServer\Notify\MediaServerNotifier;

/**
 * A person's decision on Metadata Matches reaches the media servers that take the title's text
 * from the Tabularr Metadata Provider through a refresh of the title in each of them, once the
 * scan the decision queued has fetched it.
 *
 * {@see ProviderTextServers} names the servers. A refresh of the title's folder there is forced,
 * so the server reads its agents again and takes the text the decision's fetch gave the provider,
 * as it would at its own next refresh. It keeps the fields a person locked in the server. See
 * docs/METADATA_PROVIDERS.md "The Tabularr Metadata Provider".
 */
class ProviderTextRefresh
{
    public function __construct(
        private readonly ProviderTextServers $servers,
        private readonly MediaServerNotifier $notifier,
    ) {}

    /**
     * Asks each server of {@see ProviderTextServers::servers()} to read the title's folder again in
     * full, whatever its Scan Requests choice says, because a person's decision asked for it.
     *
     * @return list<string> The names of the servers asked.
     */
    public function refresh(int $mediaTitleId, string $titlePath): array
    {
        $asked = [];
        foreach ($this->servers->servers($mediaTitleId) as $server) {
            if ($this->notifier->refreshTitleFor($server['connection']->id, $titlePath)) {
                $asked[] = $server['connection']->name;
            }
        }

        return $asked;
    }
}
