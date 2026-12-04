<?php

declare(strict_types=1);

namespace App\Connections\Plex\ProviderSetup;

use App\Core\Utils\Cast;

/** A metadata agent of a Plex server: providers in an order, the first of which names the items. */
final readonly class PlexMetadataAgent
{
    /**
     * The start of every identifier the app's provider has, whatever install or address made it.
     * Plex gives a library the identifier of its agent's primary provider, so a library whose agent
     * starts with it has the app as its primary provider.
     */
    public const string PROVIDER_PREFIX = 'tv.plex.agents.custom.tabularr.';

    /** Whether an identifier is one the app's provider has, which for a library's agent means the app is its primary provider. */
    public static function isAppProvider(string $identifier): bool
    {
        return str_starts_with($identifier, self::PROVIDER_PREFIX);
    }

    /** @param list<array{item: int, provider: int}> $items in the order Plex asks them */
    public function __construct(
        public int $id,
        public string $title,
        public string $primaryIdentifier,
        public bool $builtIn,
        public array $items,
    ) {}

    /** @param array<array-key, mixed> $row */
    public static function fromRow(array $row): self
    {
        $items = array_values(array_filter(Cast::toList($row['MetadataAgentProviderGroupItem'] ?? null), is_array(...)));
        usort($items, static fn(array $a, array $b): int => Cast::toFloat($a['order'] ?? 0) <=> Cast::toFloat($b['order'] ?? 0));

        return new self(
            Cast::toInt($row['id'] ?? 0),
            Cast::toString($row['title'] ?? ''),
            Cast::toString($row['primaryIdentifier'] ?? ''),
            Cast::toBool($row['builtIn'] ?? false),
            array_map(static fn(array $item): array => [
                'item'     => Cast::toInt($item['id'] ?? 0),
                'provider' => Cast::toInt($item['metadataAgentProviderId'] ?? 0),
            ], $items),
        );
    }

    /** The place of a provider in the order, 0 for the first, or null when it is not in it. */
    public function placeOf(int $providerId): ?int
    {
        return array_find_key($this->items, static fn(array $item): bool => $item['provider'] === $providerId);
    }
}
