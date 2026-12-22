<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Core\Utils\TitleYear;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\ExternalIdScheme;

/**
 * One show in one library of a media server, with the orders the server offers for it now.
 *
 * Plex keeps an order by GUID, so every item with this GUID follows `orderId`, and an empty one
 * follows the item's library. Jellyfin and Emby keep an order on the item itself, so their GUID is
 * the item's id, and an empty one is the server's Aired order, which `orders` lists under the id ''
 * by the name the server gives it.
 */
final readonly class ServerShow
{
    /** The ids every TMDB episode group's begins with. */
    public const string GROUP_PREFIX = 'tmdbGroup-';

    /** The ids of TheTVDB's own orders, by {@see EpisodeOrder} value. */
    private const array TVDB_ORDERS = ['aired' => 'tvdbAiring', 'dvd' => 'tvdbDvd', 'absolute' => 'tvdbAbsolute'];

    /** What {@see nameOf()} calls a TMDB episode group no one names. */
    public const string UNNAMED_GROUP = 'TMDB Episode Group';

    /** What {@see nameOf()} calls an order that neither the server nor Tabularr names. */
    public const string UNNAMED_ORDER = 'Unnamed Order';

    /**
     * @param string $remoteId The server's id of the item.
     * @param list<ShowOrder> $orders The orders it offers, without Library Default, and on Jellyfin
     *                               and Emby with the order an empty id gives.
     * @param string $libraryOrderId The order its library follows, as the show itself would name it.
     * @param int|null $refreshedAt When the server last fetched its metadata, as a Unix time.
     * @param string $fingerprint What the server answers cheaply for the item, such as when it last
     *                            fetched its metadata, how many episodes it has, and its order, which
     *                            changes when the server's answer about the show changes. See
     *                            {@see MediaServerShowOrders::fingerprints()}.
     * @param bool $numbersByFile Whether the server takes each episode's season and number from its
     *                            file, as Jellyfin and Emby do. An order then changes which of the
     *                            provider's episodes a file's number names, and what the order lists
     *                            comes from the provider's order Tabularr stores rather than from the
     *                            server.
     * @param bool $matchedByServer Whether such a server holds an ID of a provider for the series,
     *                              which one it matched to nothing has none of. Plex says it by
     *                              its GUID instead.
     * @param bool $marksFollowEpisode Whether the server keeps a watched mark on the episode a file
     *                                 shows rather than on the file, so a change of order can move it
     *                                 to another file, as Plex and Emby do. Jellyfin keeps it on the
     *                                 file.
     * @param array<string, string> $knownNames The names Tabularr holds for orders by the server's id,
     *                                          such as a TMDB episode group's, which {@see nameOf()}
     *                                          uses where the server lists no name for the order.
     * @param array<string, string> $ids The IDs of TMDB and TheTVDB the server holds for the item now,
     *                                   by {@see ExternalIdScheme} value, which tell whether it is
     *                                   still matched to the series Tabularr holds it under.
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
        public bool $numbersByFile = false,
        public bool $matchedByServer = true,
        public bool $marksFollowEpisode = true,
        public array $knownNames = [],
        public array $ids = [],
    ) {}

    /**
     * The show with the names Tabularr holds for orders, by the server's id, such as the name of a
     * TMDB episode group a card's season table shows.
     *
     * @param array<string, string> $names
     */
    public function withKnownNames(array $names): self
    {
        return clone($this, ['knownNames' => $names]);
    }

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

    /** The show's id on Plex's metadata service, '' for one matched to nothing or held by another server. */
    public function metadataId(): string
    {
        return preg_match('#\Aplex://show/([0-9a-f]+)\z#', $this->guid, $found) === 1 ? $found[1] : '';
    }

    /** Whether the server matched the show to a provider's series, without which it has no order to set. */
    public function matched(): bool
    {
        return $this->numbersByFile ? $this->matchedByServer : $this->metadataId() !== '';
    }

    /**
     * The key a listing of the show in an order is kept under: its id on Plex's metadata service,
     * or on a server that has none, its own GUID, so two shows never share a listing.
     */
    public function listingKey(): string
    {
        return $this->numbersByFile ? $this->guid : $this->metadataId();
    }

    /** The order the server lists under the id '' by a name of its own, as Jellyfin lists Aired, or null. */
    public function unsetOrder(): ?ShowOrder
    {
        return array_find($this->orders, static fn(ShowOrder $order): bool => $order->id === '');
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

    /**
     * The name the server gives an order. Where the server lists the order without a name, or no
     * longer lists it, as Plex lists no order for a show it matched to nothing, the order takes the
     * name Tabularr holds for it, or the name a card's season table gives its kind, such as "TMDB
     * Aired", so a person never reads the server's id for it, such as `tmdbAiring`.
     */
    public function nameOf(string $orderId): string
    {
        $listed = array_find($this->orders, static fn(ShowOrder $order): bool => $order->id === $orderId);
        if ($listed !== null && $listed->name !== '' && $listed->name !== $orderId) {
            return $listed->name;
        }

        return $this->knownNames[$orderId] ?? self::kindNameOf($orderId);
    }

    /**
     * The name a card's season table gives the kind of order an id names, which a place that holds
     * no read of the server names an order by: TMDB's or TheTVDB's own
     * order by its provider and kind, such as "TVDB DVD", a kind of order Jellyfin or Emby names by
     * its kind alone, such as "DVD", {@see UNNAMED_GROUP} for a TMDB episode group, and
     * {@see UNNAMED_ORDER} for any other.
     */
    public static function kindNameOf(string $orderId): string
    {
        $tvdb = array_search($orderId, self::TVDB_ORDERS, true);

        return match (true) {
            $orderId === 'tmdbAiring'                       => ExternalIdScheme::Tmdb->label() . ' ' . EpisodeOrder::Aired->label(),
            is_string($tvdb)                                => ExternalIdScheme::Tvdb->label() . ' ' . EpisodeOrder::from($tvdb)->label(),
            str_starts_with($orderId, self::GROUP_PREFIX)   => self::UNNAMED_GROUP,
            EpisodeOrder::tryFrom(strtolower($orderId)) !== null => EpisodeOrder::from(strtolower($orderId))->label(),
            default                                         => self::UNNAMED_ORDER,
        };
    }

    /**
     * Whether the server gets no new data for an order: the order given, or its own or its
     * library's when none is given. That is one of Plex's TheTVDB orders, whose ID starts with
     * `tvdb`, because Plex gets no new data from TheTVDB whether it names the order "Deprecated -
     * TheTVDB (Aired)", as it does for a show it shows in one of them, or "TheTVDB (Aired)", as it does
     * for a show it shows in The Movie Database's order, and an order any server marks
     * Deprecated. Jellyfin and Emby name TheTVDB's orders without the prefix and read TheTVDB
     * themselves, so theirs still get new data.
     */
    public function noLongerUpdated(?string $orderId = null): bool
    {
        $id = $this->effectiveOrderId($orderId);

        return str_starts_with($id, 'tvdb') || (array_find($this->orders, static fn(ShowOrder $order): bool => $order->id === $id)->stopped ?? false);
    }

    /** The order as a person reads it, such as "The library's, TheTVDB (Aired)". */
    public function orderText(string $orderId): string
    {
        if ($orderId !== '' || $this->unsetOrder() !== null) {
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
        if ($orderId !== '' || $this->unsetOrder() !== null) {
            return $this->nameOf($orderId);
        }

        return $this->libraryOrderId === '' ? 'The library\'s default' : $this->nameOf($this->libraryOrderId) . ', the library\'s default';
    }

    /**
     * The order's name alone, such as "TheTVDB (Aired)", for a place that says on a line of its own
     * that the library's default names it. Library Default where the library's order is not known,
     * as the New Order menu names it.
     */
    public function orderName(string $orderId): string
    {
        if ($orderId !== '' || $this->unsetOrder() !== null) {
            return $this->nameOf($orderId);
        }

        return $this->libraryOrderId === '' ? 'Library Default' : $this->nameOf($this->libraryOrderId);
    }

    /** Whether {@see self::orderName()} names the library's default order by that order's own name. */
    public function namedByLibrary(string $orderId): bool
    {
        return $orderId === '' && $this->unsetOrder() === null && $this->libraryOrderId !== '';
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
