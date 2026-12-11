<?php

declare(strict_types=1);

namespace App\Connections\Plex\ProviderSetup;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionNameAt;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\SecretPath;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use Throwable;

/**
 * Plex's metadata providers, the agents made of them, and the agent of a library. Measured against
 * Plex 1.43.3. A server older than 1.43.0 has none and answers 404.
 *
 * The provider's address is a query value of some calls and a field of some answers, so every
 * message here goes through {@see SecretPath::redact()}.
 */
class PlexMetadataAgentClient
{
    private const string PROVIDERS = '/media/providers/metadata';
    private const string GROUPS = self::PROVIDERS . '/group';

    /** Plex's media type of a TV show, which /system/agents lists the agents of. */
    private const string SHOW_TYPE = '2';

    /**
     * The logger and the names are optional for the tests that build the client without them, and
     * the container names both, because a failed request writes the one line that names the
     * connection at the address it asked.
     */
    public function __construct(
        private readonly HttpClient $http,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?ConnectionNameAt $names = null,
    ) {}

    /** @return Result<list<array{id: int, identifier: string, uri: string, title: string}>> */
    public function providers(string $baseUrl, #[\SensitiveParameter] string $token): Result
    {
        $container = $this->container('GET', $baseUrl, $token, self::PROVIDERS);

        return $container->isFailure() ? $container : Result::successWithArray(array_map(static fn(array $row): array => [
            'id'         => Cast::toInt($row['id'] ?? 0),
            'identifier' => Cast::toString($row['identifier'] ?? ''),
            'uri'        => Cast::toString($row['uri'] ?? ''),
            'title'      => Cast::toString($row['title'] ?? ''),
        ], self::rows($container->getValue(), 'MetadataAgentProvider')), '', LogLevel::Debug);
    }

    /** @return Result<list<PlexMetadataAgent>> */
    public function agents(string $baseUrl, #[\SensitiveParameter] string $token): Result
    {
        $container = $this->container('GET', $baseUrl, $token, self::GROUPS);

        return $container->isFailure() ? $container : Result::successWithArray(
            array_map(PlexMetadataAgent::fromRow(...), self::rows($container->getValue(), 'MetadataAgentProviderGroup')),
            '',
            LogLevel::Debug,
        );
    }

    /**
     * The names Plex shows for the agents of TV libraries, its old ones among them, by identifier.
     * An agent Plex lists twice keeps the first name, which is the agent's own.
     *
     * @return Result<array<string, string>>
     */
    public function agentNames(string $baseUrl, #[\SensitiveParameter] string $token): Result
    {
        $container = $this->container('GET', $baseUrl, $token, '/system/agents', ['mediaType' => self::SHOW_TYPE]);
        if ($container->isFailure()) {
            return $container;
        }
        $names = [];
        foreach (self::rows($container->getValue(), 'Agent') as $row) {
            $identifier = Cast::toString($row['identifier'] ?? '');
            $names[$identifier] ??= Cast::toString($row['name'] ?? '');
        }

        return Result::successWithArray($names, '', LogLevel::Debug);
    }

    /** @return Result<mixed> */
    public function addProvider(string $baseUrl, #[\SensitiveParameter] string $token, #[\SensitiveParameter] string $uri): Result
    {
        return $this->container('POST', $baseUrl, $token, self::PROVIDERS, ['uri' => $uri]);
    }

    /**
     * Has Plex read a provider's document again from the address it holds, as Plex Web's edit of a
     * provider does. Plex keeps the name a document served when the provider was added, and reads it
     * again neither in a refresh nor after a restart, while this keeps the provider's id and its
     * place in every agent. Adding the same address again is refused, because the identifier exists.
     *
     * @return Result<mixed>
     */
    public function readProviderAgain(string $baseUrl, #[\SensitiveParameter] string $token, int $providerId, #[\SensitiveParameter] string $uri): Result
    {
        return $this->container('PUT', $baseUrl, $token, self::PROVIDERS . '/' . $providerId, ['uri' => $uri]);
    }

    /** @return Result<mixed> */
    public function deleteProvider(string $baseUrl, #[\SensitiveParameter] string $token, int $providerId): Result
    {
        return $this->send('DELETE', $baseUrl, $token, self::PROVIDERS . '/' . $providerId);
    }

    /** @return Result<mixed> */
    public function addAgent(string $baseUrl, #[\SensitiveParameter] string $token, string $title, string $primaryIdentifier): Result
    {
        return $this->container('POST', $baseUrl, $token, self::GROUPS, ['title' => $title, 'primaryIdentifier' => $primaryIdentifier]);
    }

    /**
     * Gives an agent another name in place, so it keeps its id, its providers, and every library on
     * it. Plex Media Server 1.43.5 takes the name only in the query, and refuses a body that holds it.
     *
     * @return Result<string>
     */
    public function renameAgent(string $baseUrl, #[\SensitiveParameter] string $token, int $agentId, string $title): Result
    {
        return $this->send('PUT', $baseUrl, $token, self::GROUPS . '/' . $agentId, ['title' => $title]);
    }

    /**
     * Puts a provider into an agent behind one of its items, or moves it there.
     *
     * @return Result<mixed>
     */
    public function putBehind(string $baseUrl, #[\SensitiveParameter] string $token, int $agentId, int $providerId, int $afterItemId): Result
    {
        return $this->send('PUT', $baseUrl, $token, self::GROUPS . '/' . $agentId . '/items/' . $providerId, ['after' => (string) $afterItemId]);
    }

    /** @return Result<mixed> */
    public function takeOut(string $baseUrl, #[\SensitiveParameter] string $token, int $agentId, int $providerId): Result
    {
        return $this->send('DELETE', $baseUrl, $token, self::GROUPS . '/' . $agentId . '/items/' . $providerId);
    }

    /** @return Result<list<array{key: string, title: string, type: string, agent: string, agent_id: int}>> */
    public function libraries(string $baseUrl, #[\SensitiveParameter] string $token): Result
    {
        $container = $this->container('GET', $baseUrl, $token, '/library/sections');

        return $container->isFailure() ? $container : Result::successWithArray(array_map(static fn(array $row): array => [
            'key'      => Cast::toString($row['key'] ?? ''),
            'title'    => Cast::toString($row['title'] ?? ''),
            'type'     => Cast::toString($row['type'] ?? ''),
            'agent'    => Cast::toString($row['agent'] ?? ''),
            'agent_id' => Cast::toInt($row['metadataAgentProviderGroupId'] ?? 0),
        ], self::rows($container->getValue(), 'Directory')), '', LogLevel::Debug);
    }

    /**
     * Gives a library an agent. The two values alone keep its name, folders, language, and every
     * setting. The agent's id without the identifier is a 400.
     *
     * @return Result<mixed>
     */
    public function setAgent(string $baseUrl, #[\SensitiveParameter] string $token, string $libraryKey, string $identifier, int $agentId): Result
    {
        return $this->send('PUT', $baseUrl, $token, '/library/sections/' . rawurlencode($libraryKey), [
            'agent'                        => $identifier,
            'metadataAgentProviderGroupId' => (string) $agentId,
        ]);
    }

    /**
     * Refresh All Metadata of a library. A scan alone asks no provider about what is there.
     *
     * @return Result<mixed>
     */
    public function refreshAll(string $baseUrl, #[\SensitiveParameter] string $token, string $libraryKey): Result
    {
        return $this->send('GET', $baseUrl, $token, '/library/sections/' . rawurlencode($libraryKey) . '/refresh', ['force' => '1']);
    }

    /**
     * @param array<string, string> $query
     * @return Result<array<array-key, mixed>>
     */
    private function container(string $method, string $baseUrl, #[\SensitiveParameter] string $token, string $path, #[\SensitiveParameter] array $query = []): Result
    {
        $sent = $this->send($method, $baseUrl, $token, $path, $query);
        if ($sent->isFailure()) {
            return $sent;
        }
        $container = Json::decodeObjectOrEmpty($sent->getValue())['MediaContainer'] ?? null;

        return is_array($container)
            ? Result::successWithArray($container, '', LogLevel::Debug)
            : Result::runtimeFailure('Plex answered something other than what was asked for.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<string, string> $query
     * @return Result<string> the answer's body
     */
    private function send(string $method, string $baseUrl, #[\SensitiveParameter] string $token, string $path, #[\SensitiveParameter] array $query = []): Result
    {
        if (trim($token) === '') {
            return Result::invalidArgumentFailure('Missing Plex token.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $url = rtrim($baseUrl, '/') . $path . ($query === [] ? '' : '?' . http_build_query($query));
        try {
            // The one line about a failed request is written below, so the HTTP client writes none.
            $response = $this->http->request($method, $url, ['Accept: application/json', 'X-Plex-Token: ' . $token], null, [
                'connect_timeout' => SettingsRegistry::PLEX_API_CONNECT_TIMEOUT_SECONDS,
                'timeout'         => SettingsRegistry::PLEX_API_FETCH_TIMEOUT_SECONDS,
                'follow_location' => true,
                'log_failure'     => false,
            ]);
        } catch (Throwable $e) {
            return Result::runtimeFailure(
                'Plex could not be asked: ' . SecretPath::redact(UrlRedactor::redactHttpMessage($e->getMessage(), $url, ['X-Plex-Token: ' . $token])),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }
        $status = $response['status'];
        if ($status >= 200 && $status < 300) {
            return Result::successWithString($response['body'], '', LogLevel::Debug);
        }

        $reason = self::reason($response['body'], $url, $token);
        // A server with no metadata providers answers 404 for their list, which is an answer.
        $answers = str_starts_with($path, self::PROVIDERS) ? [404] : [];
        $failure = $this->logger === null ? null : ConnectionFailure::logFor(
            $this->logger,
            $response,
            $this->names?->nameAt(UrlRedactor::redact($url), 'Plex') ?? 'Plex',
            $method,
            $url,
            ['X-Plex-Token: ' . $token],
            LogCategory::forClass(self::class),
            ConnectionFailure::credentialOf('plex'),
            $answers,
        );
        // The line above is the request's one Events row, so the sentence the page shows is logged
        // at debug, and without a logger it keeps its warning.
        $level = $failure !== null ? LogLevel::Debug : LogLevel::Warning;

        return ($status === 404 && str_starts_with($path, self::PROVIDERS)
            ? Result::fileNotFoundFailure('This Plex server has no metadata providers. Plex Media Server 1.43.0 and newer has them.', LogLevel::Notice)
            : Result::runtimeFailure($status === 0 ? 'Plex could not be reached.' : 'Plex answered HTTP ' . $status . '.' . $reason, $level)
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What Plex says of a refusal, in its own words, when it is a plain sentence. The request's token
     * is taken out, because whatever answers at the connection's address may repeat the request.
     */
    private static function reason(string $body, string $url, #[\SensitiveParameter] string $token): string
    {
        $text = trim($body);

        return $text === '' || strlen($text) > 200 || str_contains($text, '<') || str_starts_with($text, '{')
            ? ''
            : ' ' . SecretPath::redact(UrlRedactor::redactHttpMessage($text, $url, ['X-Plex-Token: ' . $token]));
    }

    /**
     * @param array<array-key, mixed> $container
     * @return list<array<array-key, mixed>>
     */
    private static function rows(array $container, string $key): array
    {
        return array_values(array_filter(Cast::toList($container[$key] ?? null), is_array(...)));
    }
}
