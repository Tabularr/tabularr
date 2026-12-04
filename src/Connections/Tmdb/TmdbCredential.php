<?php

declare(strict_types=1);

namespace App\Connections\Tmdb;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ProviderProjectKeys;

/**
 * The key a TMDB request sends: the connection's own key, else the key this build carries.
 *
 * TMDB issues two forms, and both reach every v3 endpoint. A read access token is a JWT and
 * travels as a bearer header. A v3 API key travels as the `api_key` query parameter, which
 * `UrlRedactor` removes from every logged URL.
 */
final readonly class TmdbCredential
{
    private const string JWT_PATTERN = '/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/';

    private function __construct(
        #[\SensitiveParameter]
        private string $apiKey,
        public bool $isProjectKey,
    ) {}

    /** The credential for a connection's stored or typed key, which wins over the build's key when filled. */
    public static function forConnectionKey(#[\SensitiveParameter] string $apiKey): self
    {
        $own = trim($apiKey);
        if ($own !== '' && $own !== Connection::PLACEHOLDER_API_KEY) {
            return new self($own, false);
        }

        return new self(ProviderProjectKeys::theMovieDb(), true);
    }

    /** Whether there is no key to send, which is the state of a build that carries none until the user enters one. */
    public function isEmpty(): bool
    {
        return $this->apiKey === '';
    }

    /**
     * The URL of a v3 path with its query and, for a v3 API key, the key.
     *
     * @param array<string, string> $query
     * @param string $baseUrl TMDB's v3 base, which a contract test points at its recordings.
     */
    public function url(string $path, array $query = [], string $baseUrl = TmdbModule::BASE_URL): string
    {
        if (!$this->isReadAccessToken() && $this->apiKey !== '') {
            $query['api_key'] = $this->apiKey;
        }

        return $baseUrl . $path . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }

    /** @return list<string> */
    public function headers(): array
    {
        $headers = ['Accept: application/json'];
        if ($this->isReadAccessToken()) {
            $headers[] = 'Authorization: Bearer ' . $this->apiKey;
        }

        return $headers;
    }

    private function isReadAccessToken(): bool
    {
        return preg_match(self::JWT_PATTERN, $this->apiKey) === 1;
    }
}
