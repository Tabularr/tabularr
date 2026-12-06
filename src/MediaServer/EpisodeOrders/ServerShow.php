<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Core\Utils\TitleYear;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\ExternalIdScheme;

/**
 * One show in one library of a media server, with the orders the server offers for it now.
 *
 * The server keeps an order by GUID, so every item with this GUID follows `orderId`. An empty one
 * follows the item's library.
 */
final readonly class ServerShow
{
    /** The ids every TMDB episode group's begins with. */
    public const string GROUP_PREFIX = 'tmdbGroup-';

    /** The ids of TheTVDB's own orders, by {@see EpisodeOrder} value. */
    private const array TVDB_ORDERS = ['aired' => 'tvdbAiring', 'dvd' => 'tvdbDvd', 'absolute' => 'tvdbAbsolute'];

    /**
     * @param string $remoteId The server's id of the item.
     * @param list<ShowOrder> $orders The orders it offers, without Library Default.
     * @param string $libraryOrderId The order its library follows, as the show itself would name it.
     * @param int|null $refreshedAt When the server last fetched its metadata, as a Unix time.
     * @param string $fingerprint What the server answers cheaply for the item, such as when it last
     *                            fetched its metadata, how many episodes it has, and its order, which
     *                            changes when the server's answer about the show changes. See
     *                            {@see MediaServerShowOrders::fingerprints()}.
     */
    public function __construct(
        public string $remoteId,
        public string $guid,
        public string $title,
        public ?int $year,
        public string $libraryId,
        public string $libraryName,
        public string $orderId,
        public array $orders,
        public string $libraryOrderId,
        public ?int $refreshedAt,
        public int $episodes,
        public string $fingerprint = '',
    ) {}

    /**
     * The id the server gives one of a metadata provider's orders: TMDB's own seasons, a TMDB
     * episode group by its id whatever its kind, or TheTVDB's aired, DVD, or absolute order. ''
     * for an order the server has no id for, such as one of TheTVDB's named alternates.
     */
    public static function orderIdOf(ExternalIdScheme $scheme, EpisodeOrder $order, string $groupId = ''): string
    {
        return match (true) {
            $scheme === ExternalIdScheme::Tmdb && $groupId !== '' => self::GROUP_PREFIX . $groupId,
            $scheme === ExternalIdScheme::Tmdb                    => $order === EpisodeOrder::Aired ? 'tmdbAiring' : '',
            $scheme === ExternalIdScheme::Tvdb                    => self::TVDB_ORDERS[$order->value] ?? '',
            default                                               => '',
        };
    }

    /** The show's id on the server's metadata service, '' for one matched to nothing. */
    public function metadataId(): string
    {
        return preg_match('#\Aplex://show/([0-9a-f]+)\z#', $this->guid, $found) === 1 ? $found[1] : '';
    }

    /** Whether the server takes this order for the show. An empty id, Library Default, always. */
    public function offers(string $orderId): bool
    {
        return $orderId === '' || array_any($this->orders, static fn(ShowOrder $order): bool => $order->id === $orderId);
    }

    /** Whether it offers any order of TMDB beside TMDB's own. */
    public function offersGroups(): bool
    {
        return array_any($this->orders, static fn(ShowOrder $order): bool => str_starts_with($order->id, self::GROUP_PREFIX));
    }

    /** The order its episodes are in, its own or its library's. */
    public function effectiveOrderId(?string $orderId = null): string
    {
        $orderId ??= $this->orderId;

        return $orderId !== '' ? $orderId : $this->libraryOrderId;
    }

    /** The name the server gives an order, its id where the server no longer names it. */
    public function nameOf(string $orderId): string
    {
        return array_find($this->orders, static fn(ShowOrder $order): bool => $order->id === $orderId)->name ?? $orderId;
    }

    /**
     * Whether the server marks the order the show is in as one it no longer offers: the order
     * given, or its own or its library's when none is given.
     */
    public function stoppedOffering(?string $orderId = null): bool
    {
        $id = $this->effectiveOrderId($orderId);

        return array_find($this->orders, static fn(ShowOrder $order): bool => $order->id === $id)->stopped ?? false;
    }

    /** The order as a person reads it, such as "The library's, TheTVDB (Aired)". */
    public function orderText(string $orderId): string
    {
        if ($orderId !== '') {
            return $this->nameOf($orderId);
        }

        return $this->libraryOrderId === '' ? 'The library\'s' : 'The library\'s, ' . $this->nameOf($this->libraryOrderId);
    }

    /**
     * The order with its name first, such as "TheTVDB (Aired), the library's default", so a column
     * that cuts it at its end keeps the part that tells orders apart.
     */
    public function orderNameFirst(string $orderId): string
    {
        if ($orderId !== '') {
            return $this->nameOf($orderId);
        }

        return $this->libraryOrderId === '' ? 'The library\'s default' : $this->nameOf($this->libraryOrderId) . ', the library\'s default';
    }

    /** Whether an order's numbers come from TheTVDB. */
    public static function isTvdb(string $orderId): bool
    {
        return str_starts_with($orderId, 'tvdb') || in_array($orderId, ['aired', 'dvd', 'absolute'], true);
    }

    /** The show's title with its year, such as "Lanternfish (2019)". */
    public function label(): string
    {
        return TitleYear::name($this->title, $this->year);
    }
}
