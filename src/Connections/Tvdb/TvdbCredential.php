<?php

declare(strict_types=1);

namespace App\Connections\Tvdb;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ProviderProjectKeys;

/**
 * The key a TheTVDB login sends: the connection's own key, else the key this build carries.
 *
 * TheTVDB trades the key for a bearer token at `POST /login`, and every other request carries
 * the token. A key from TheTVDB's free signup logs in without a subscriber PIN, so the
 * connection takes none. {@see keyHash()} names the key in the token store without the key.
 */
final readonly class TvdbCredential
{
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

        return new self(ProviderProjectKeys::theTvdb(), true);
    }

    /** Whether there is no key to send, which is the state of a build that carries none until the user enters one. */
    public function isEmpty(): bool
    {
        return $this->apiKey === '';
    }

    /** A hash that tells one key's token from another's in the token store. */
    public function keyHash(): string
    {
        return hash('sha256', TvdbModule::TYPE . ':' . $this->apiKey);
    }

    /** @return array{apikey: string} */
    public function loginBody(): array
    {
        return ['apikey' => $this->apiKey];
    }
}
