<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Http\HttpClient;
use App\MediaServer\ProviderSetup\ProviderAddress;
use PHPUnit\Framework\MockObject\Stub;

/**
 * The part of a Plex server that holds metadata providers, agents, and libraries, in the shapes
 * measured on 1.43.3 and 1.43.5.
 */
final class FakePlexAgentServer
{
    public const string TOKEN = 'plex-token';

    /** @var list<string> every request, as "METHOD path?query" */
    public array $requests = [];

    /** @var list<mixed> The `log_failure` option of each request, true where the client left it out. */
    public array $logFailureOptions = [];

    /**
     * A provider without a title is listed under the name its address serves now, as Plex lists one it
     * added or read again since the app's provider took that name.
     *
     * @var array<int, array{identifier: string, uri: string, title?: string}>
     */
    public array $providers = [1 => ['identifier' => 'tv.plex.agents.movie', 'uri' => 'provider://x'], 2 => ['identifier' => 'tv.plex.agents.series', 'uri' => 'provider://x']];

    /** @var array<int, array{title: string, primary: string, builtIn: bool, items: list<array{id: int, provider: int, order: float}>}> */
    public array $agents = [
        1 => ['title' => 'Plex Movie', 'primary' => 'tv.plex.agents.movie', 'builtIn' => true, 'items' => [['id' => 1, 'provider' => 1, 'order' => 1000.0]]],
        2 => ['title' => 'Plex Series', 'primary' => 'tv.plex.agents.series', 'builtIn' => true, 'items' => [['id' => 2, 'provider' => 2, 'order' => 1000.0]]],
    ];

    /** @var array<int, array{title: string, type: string, agent: string, agentId: int}> */
    public array $libraries = [
        1 => ['title' => 'Movies', 'type' => 'movie', 'agent' => 'tv.plex.agents.movie', 'agentId' => 1],
        2 => ['title' => 'TV', 'type' => 'show', 'agent' => 'tv.plex.agents.series', 'agentId' => 2],
        3 => ['title' => 'Anime', 'type' => 'show', 'agent' => 'tv.plex.agents.series', 'agentId' => 2],
        4 => ['title' => 'Old', 'type' => 'show', 'agent' => 'com.plexapp.agents.thetvdb', 'agentId' => 0],
    ];

    /** @var array<string, string> what /system/agents names each agent, Plex's old ones among them, as 1.43.3 answers */
    public array $agentNames = [
        'com.plexapp.agents.none'       => 'Personal Media Shows',
        'com.plexapp.agents.thetvdb'    => 'TheTVDB',
        'com.plexapp.agents.themoviedb' => 'The Movie Database',
        'tv.plex.agents.series'         => 'Plex Series',
    ];

    /** @var list<string> the libraries that were refreshed */
    public array $refreshed = [];

    public string $identifierOfTheAddress = 'tv.plex.agents.custom.tabularr.aaaaaaaaaaaa';

    /** @var array<string, array{int, string}> an answer in place of the server's own, by the start of a request */
    public array $answers = [];

    /** Whether a provider put behind another lands in front of it, which no server did. */
    public bool $putsFirst = false;

    /** Whether the server answers a rename of an agent 400, as one before 1.43.5 may. */
    public bool $refusesRenames = false;

    /** Whether a library says it took an agent and did not. */
    public bool $forgetsLibraries = false;

    private int $next = 10;

    /** The name the app's provider at an address serves, which Plex reads when it adds the provider or reads it again. */
    private static function servedTitle(string $uri): string
    {
        return str_ends_with($uri, '/movies') ? ProviderAddress::MOVIES_TITLE : ProviderAddress::SHOWS_TITLE;
    }

    /** Whether a provider answers for movies, as Plex Movie and the app's face for movies do. */
    private static function movies(string $identifier): bool
    {
        return $identifier === 'tv.plex.agents.movie' || str_ends_with($identifier, '.movies');
    }

    /** @param Stub&HttpClient $http */
    public function serve(Stub $http): void
    {
        $answer = function (string $method, string $url): array {
            [$status, $body] = $this->answer($method, $url);
            // A status of 0 is a server nothing answers for, which refuses the connection.
            $refused = $status === 0;

            return [
                'ok' => $status >= 200 && $status < 300,
                'status' => $status,
                'body' => is_string($body) ? $body : json_encode(['MediaContainer' => $body], JSON_THROW_ON_ERROR),
                'headers' => [],
                'error' => $refused ? 'Failed to connect to plex port 32400: Connection refused' : null,
                'errno' => $refused ? CURLE_COULDNT_CONNECT : 0,
            ];
        };
        $http->method('request')->willReturnCallback(function (string $method, string $url, array $headers = [], mixed $body = null, array $options = []) use ($answer): array {
            $this->logFailureOptions[] = $options['log_failure'] ?? true;

            return $answer($method, $url);
        });
        $http->method('get')->willReturnCallback(static fn(string $url): array => $answer('GET', $url));
    }

    /** @return array{int, array<string, mixed>|string} */
    private function answer(string $method, string $url): array
    {
        $parts = parse_url($url);
        $path = $parts['path'] ?? '';
        parse_str($parts['query'] ?? '', $query);
        $query = array_map(static fn(mixed $value): string => is_string($value) ? $value : '', $query);
        $this->requests[] = $method . ' ' . $path . (isset($parts['query']) ? '?' . urldecode($parts['query']) : '');
        foreach ($this->answers as $start => $answer) {
            if (str_starts_with($method . ' ' . $path, $start)) {
                return $answer;
            }
        }
        if ($path === '/system/agents') {
            return [200, ['Agent' => array_map(static fn(string $identifier, string $name): array => ['identifier' => $identifier, 'name' => $name], array_keys($this->agentNames), $this->agentNames)]];
        }
        if ($path === '/identity') {
            return [200, ['machineIdentifier' => 'attic']];
        }
        if ($path === '/media/providers/metadata') {
            if ($method === 'POST') {
                // The app's provider answers its own identifier, and its face for movies, at the same
                // address with /movies after it, answers that identifier with .movies after it.
                $uri = $query['uri'] ?? '';
                $this->providers[$this->next++] = ['identifier' => $this->identifierOfTheAddress . (str_ends_with($uri, '/movies') ? '.movies' : ''), 'uri' => $uri, 'title' => self::servedTitle($uri)];
            }

            return [200, ['MetadataAgentProvider' => array_map(
                static fn(int $id, array $row): array => ['id' => $id] + $row + ['title' => str_starts_with($row['identifier'], 'tv.plex.agents.custom.') ? self::servedTitle($row['uri']) : $row['identifier']],
                array_keys($this->providers),
                $this->providers,
            )]];
        }
        if (preg_match('~\A/media/providers/metadata/(\d+)\z~', $path, $m) === 1 && $method === 'PUT') {
            // Plex Media Server 1.43.5 on guest 682, given the address it already held, read the
            // provider's document again and took its new name in place, under the same id and in
            // every agent that held it, as Plex Web's edit of a provider does.
            if (!isset($this->providers[(int) $m[1]]) || ($query['uri'] ?? '') === '') {
                return [400, '<html><head><title>Bad Request</title></head></html>'];
            }
            $this->providers[(int) $m[1]] = ['uri' => $query['uri'], 'title' => self::servedTitle($query['uri'])] + $this->providers[(int) $m[1]];

            return [200, ['MetadataAgentProvider' => [['id' => (int) $m[1]] + $this->providers[(int) $m[1]]]]];
        }
        if (preg_match('~\A/media/providers/metadata/(\d+)\z~', $path, $m) === 1) {
            $used = array_any($this->agents, static fn(array $agent): bool => in_array((int) $m[1], array_column($agent['items'], 'provider'), true));
            if ($used) {
                return [409, 'The provider is in use and cannot be deleted.'];
            }
            unset($this->providers[(int) $m[1]]);

            return [200, ''];
        }
        if ($path === '/media/providers/metadata/group') {
            if ($method === 'POST') {
                $primary = array_find_key($this->providers, static fn(array $row): bool => $row['identifier'] === $query['primaryIdentifier']);
                $this->agents[$this->next++] = ['title' => $query['title'], 'primary' => $query['primaryIdentifier'], 'builtIn' => false, 'items' => [['id' => $this->next++, 'provider' => (int) $primary, 'order' => 1000.0]]];
            }

            return [200, ['MetadataAgentProviderGroup' => array_map(static fn(int $id, array $agent): array => [
                'id' => $id, 'title' => $agent['title'], 'primaryIdentifier' => $agent['primary'],
                'MetadataAgentProviderGroupItem' => array_map(static fn(array $item): array => ['id' => $item['id'], 'metadataAgentProviderId' => $item['provider'], 'order' => $item['order']], $agent['items']),
            ] + ($agent['builtIn'] ? ['builtIn' => true] : []), array_keys($this->agents), $this->agents)]];
        }
        if (preg_match('~\A/media/providers/metadata/group/(\d+)\z~', $path, $m) === 1 && $method === 'PUT') {
            // Plex Media Server 1.43.5 on guest 659 renamed an agent in place with a title in the
            // query, kept its id, its providers, and its libraries, and answered a body with no query 400.
            if ($this->refusesRenames || !isset($this->agents[(int) $m[1]], $query['title']) || $query['title'] === '') {
                return [400, ''];
            }
            $this->agents[(int) $m[1]]['title'] = $query['title'];

            return [200, ''];
        }
        if (preg_match('~\A/media/providers/metadata/group/(\d+)/items/(\d+)\z~', $path, $m) === 1) {
            if ($method === 'PUT' && self::movies($this->providers[(int) $m[2]]['identifier'] ?? '') !== self::movies($this->agents[(int) $m[1]]['primary'])) {
                // Plex Media Server 1.43.3 on guest 623 refused a provider of movies and shows behind Plex Series so.
                return [400, ['error' => "The secondary provider's metadata types are not compatible with the primary provider in the group."]];
            }
            $items = array_values(array_filter($this->agents[(int) $m[1]]['items'], static fn(array $item): bool => $item['provider'] !== (int) $m[2]));
            if ($method === 'PUT') {
                $after = array_find($items, static fn(array $item): bool => $item['id'] === (int) ($query['after'] ?? 0));
                // An item goes halfway between the one it is put behind and the next one, so it never ties with either.
                // A provider the agent does not hold yet goes to the end whatever the request names, as Plex
                // Media Server 1.43.3 puts it, and only a second request moves it.
                $held = count($items) < count($this->agents[(int) $m[1]]['items']);
                $behind = $held ? ($after['order'] ?? 0.0) : max([0.0, ...array_column($items, 'order')]);
                $later = array_filter(array_column($items, 'order'), static fn(float $order): bool => $order > $behind);
                $items[] = ['id' => $this->next++, 'provider' => (int) $m[2], 'order' => $this->putsFirst ? 1.0 : ($later === [] ? $behind + 1000.0 : ($behind + min($later)) / 2)];
            }
            $this->agents[(int) $m[1]]['items'] = $items;

            return [200, []];
        }
        if ($path === '/library/sections') {
            return [200, ['Directory' => array_map(static fn(int $key, array $row): array => [
                'key' => (string) $key, 'title' => $row['title'], 'type' => $row['type'], 'agent' => $row['agent'], 'metadataAgentProviderGroupId' => $row['agentId'],
            ], array_keys($this->libraries), $this->libraries)]];
        }
        if (preg_match('~\A/library/sections/(\w+)\z~', $path, $m) === 1 && $method === 'PUT') {
            if (!isset($query['agent'], $query['metadataAgentProviderGroupId'])) {
                return [400, '<html><head><title>Bad Request</title></head></html>'];
            }
            $library = $this->libraries[(int) $m[1]] ?? null;
            if ($library !== null && !$this->forgetsLibraries) {
                $this->libraries[(int) $m[1]] = ['agent' => $query['agent'], 'agentId' => (int) $query['metadataAgentProviderGroupId']] + $library;
            }

            return [200, ''];
        }
        if (preg_match('~\A/library/sections/(\w+)/refresh\z~', $path, $m) === 1) {
            $this->refreshed[] = $m[1] . (($query['force'] ?? '') === '1' ? ' all' : '');

            return [200, ''];
        }
        if (preg_match('~\A/library/sections/(\w+)/all\z~', $path, $m) === 1) {
            return [200, ['totalSize' => 41 + (int) $m[1], 'Metadata' => []]];
        }

        return [404, ''];
    }
}
