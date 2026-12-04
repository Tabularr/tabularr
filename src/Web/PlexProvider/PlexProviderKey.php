<?php

declare(strict_types=1);

namespace App\Web\PlexProvider;

use App\Core\Net\SecretPath;
use App\Core\Net\UrlRedactor;

/**
 * The secret part of the provider's address, and what is made from it.
 *
 * `$signingKey` signs the keys Plex keeps of a series and its episodes, and stays when the address
 * is replaced. `$replaced` lists the hash and the identifier of each address given before.
 */
final readonly class PlexProviderKey
{
    /** What every identifier of the provider starts with. Plex takes only this namespace. */
    public const string IDENTIFIER_PREFIX = 'tv.plex.agents.custom.tabularr.';

    /** The hex digits of a signature in a key. */
    private const int SIGNATURE_LENGTH = 20;

    /** @param list<array{hash: string, identifier: string}> $replaced */
    public function __construct(
        #[\SensitiveParameter]
        public string $secret,
        #[\SensitiveParameter]
        private string $signingKey,
        public array $replaced = [],
    ) {}

    /** The path of the address, its secret part included. */
    public function path(): string
    {
        return SecretPath::PREFIX . '/' . $this->secret;
    }

    /**
     * The provider's name to Plex. It differs by address, because Plex keeps asking the address it
     * first learned for an identifier until it restarts.
     */
    public function identifier(): string
    {
        return self::IDENTIFIER_PREFIX . substr(hash_hmac('sha256', 'identifier ' . SecretPath::hash($this->secret), $this->signingKey), 0, 12);
    }

    /** @return list<string> the identifiers of the addresses given before */
    public function formerIdentifiers(): array
    {
        return array_column($this->replaced, 'identifier');
    }

    public function sign(string $text): string
    {
        return substr(hash_hmac('sha256', $text, $this->signingKey), 0, self::SIGNATURE_LENGTH);
    }

    public function signs(string $text, string $signature): bool
    {
        return hash_equals($this->sign($text), $signature);
    }

    public function signingKey(): string
    {
        return $this->signingKey;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['secret' => UrlRedactor::PLACEHOLDER, 'identifier' => $this->identifier()];
    }
}
