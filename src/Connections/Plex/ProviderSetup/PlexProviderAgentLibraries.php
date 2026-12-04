<?php

declare(strict_types=1);

namespace App\Connections\Plex\ProviderSetup;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;

/**
 * Which libraries of a Plex server have an agent that holds Tabularr's metadata provider.
 *
 * A library lists its agent's primary identifier and, for an agent made of providers, the agent's
 * id. A library whose primary identifier is Tabularr's provider holds it. Any other library with an
 * agent id holds it when the agent lists one of Tabularr's providers among its items, which takes the
 * server's providers and agents, two requests. A server none of whose libraries has an agent made of
 * providers costs no request.
 */
class PlexProviderAgentLibraries
{
    public function __construct(private readonly PlexMetadataAgentClient $client) {}

    /**
     * The keys of the sections that hold the provider, from the sections Plex listed.
     *
     * @param list<array<array-key, mixed>> $sections
     * @return Result<list<string>>
     */
    public function holding(string $baseUrl, #[\SensitiveParameter] string $token, array $sections): Result
    {
        $holding = [];
        $byAgent = [];
        foreach ($sections as $section) {
            $key = Cast::toString($section['key'] ?? '');
            if ($key === '') {
                continue;
            }
            if (PlexMetadataAgent::isAppProvider(Cast::toString($section['agent'] ?? ''))) {
                $holding[] = $key;
                continue;
            }
            $agentId = Cast::toInt($section['metadataAgentProviderGroupId'] ?? 0);
            if ($agentId > 0) {
                $byAgent[$agentId][] = $key;
            }
        }
        if ($byAgent === []) {
            return Result::successWithArray($holding, '', LogLevel::Debug);
        }
        $providers = $this->client->providers($baseUrl, $token);
        if ($providers->isFailure()) {
            return $providers;
        }
        $ours = array_column(array_filter($providers->getValue(), static fn(array $provider): bool => PlexMetadataAgent::isAppProvider($provider['identifier'])), 'id');
        if ($ours === []) {
            return Result::successWithArray($holding, '', LogLevel::Debug);
        }
        $agents = $this->client->agents($baseUrl, $token);
        if ($agents->isFailure()) {
            return $agents;
        }
        foreach ($agents->getValue() as $agent) {
            if (isset($byAgent[$agent->id]) && array_any($ours, static fn(int $provider): bool => $agent->placeOf($provider) !== null)) {
                array_push($holding, ...$byAgent[$agent->id]);
            }
        }

        return Result::successWithArray($holding, '', LogLevel::Debug);
    }
}
