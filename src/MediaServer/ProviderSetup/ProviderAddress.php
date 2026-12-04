<?php

declare(strict_types=1);

namespace App\MediaServer\ProviderSetup;

use App\Core\Net\UrlRedactor;

/**
 * Where a media server asks the app's provider, and the names it knows the provider by.
 *
 * The address answers TV shows, and the same address with {@see MOVIES_PATH} after it is the
 * provider of movies, under the identifier with {@see MOVIES_IDENTIFIER} after it, because Plex
 * refuses a provider of movies and shows behind Plex Series or Plex Movie. Plex Media Server
 * 1.43.3 answered "The secondary provider's metadata types are not compatible with the primary
 * provider in the group" for one on 2026-11-29.
 */
final readonly class ProviderAddress
{
    /** What follows the address of the provider of TV shows in the address of the provider of movies. */
    public const string MOVIES_PATH = '/movies';

    /** What follows the identifier of the provider of TV shows in the identifier of the provider of movies. */
    public const string MOVIES_IDENTIFIER = '.movies';

    /**
     * The name a media server shows for the provider of TV shows, and for the agent Add to Plex makes
     * with it. It starts with Tabularr and never with Plex, so it never reads as one of Plex's own.
     */
    public const string SHOWS_TITLE = 'Tabularr Metadata Provider (TV Shows)';

    /** The name a media server shows for the provider of movies, and for the agent Add to Plex makes with it. */
    public const string MOVIES_TITLE = 'Tabularr Metadata Provider (Movies)';

    /** @param list<string> $formerIdentifiers the names of addresses that were replaced */
    public function __construct(
        #[\SensitiveParameter]
        public string $uri,
        public string $identifier,
        public array $formerIdentifiers,
    ) {}

    /** The provider of movies at this address, with the names of the replaced addresses' providers of movies. */
    public function ofMovies(): self
    {
        return new self(
            $this->uri . self::MOVIES_PATH,
            $this->identifier . self::MOVIES_IDENTIFIER,
            array_map(static fn(string $identifier): string => $identifier . self::MOVIES_IDENTIFIER, $this->formerIdentifiers),
        );
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['uri' => UrlRedactor::redact($this->uri), 'identifier' => $this->identifier];
    }
}
