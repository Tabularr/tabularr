<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * One title's seasons and episodes to write for one connection, or the failure that replaced
 * them. `$list` is null when the fetch failed, and `$fellBack` records that the resolved order was
 * not offered and Aired was fetched instead. `$language` is what the list was asked in, and `$ownKey`
 * whether the connection's own key answered rather than the build's. `$recheck` says the write comes
 * from a recheck, which writes nothing when the stored rows already hold the list, fetch times
 * included.
 *
 * @phpstan-type OfferedOrders list<MetadataProviderEpisodeOrder>
 */
final readonly class MetadataProviderEpisodeWrite
{
    /** @param list<MetadataProviderEpisodeOrder> $offered */
    public function __construct(
        public int $mediaTitleId,
        public int $connectionId,
        public string $service,
        public ResolvedEpisodeOrder $resolved,
        public array $offered,
        public ?MetadataProviderEpisodeList $list,
        public string $language,
        public bool $ownKey,
        public bool $fellBack = false,
        public ?string $failure = null,
        public bool $recheck = false,
    ) {}
}
