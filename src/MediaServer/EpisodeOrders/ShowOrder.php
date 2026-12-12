<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Core\Utils\Json;
use App\MediaServer\Repositories\MediaServerTitleRepository;
use App\MetadataProvider\Models\EpisodeOrder;

/**
 * One episode order a media server offers for a show, under the server's own id and name.
 *
 * @phpstan-import-type MediaServerShowOrder from MediaServerTitleRepository
 */
final readonly class ShowOrder
{
    /**
     * The id a show lists for an order its library names in another way: a Plex library calls
     * TheTVDB's aired order `aired`, and a show that Plex refreshed calls it `tvdbAiring`.
     */
    public const array LIBRARY_ORDERS = [self::LIBRARY_ALTERNATE => 'tvdbAiring'];

    /**
     * The id of the library order Plex names Alternate since it dropped TheTVDB. A show on Library
     * default in such a library follows TheTVDB's aired order, which Plex then names "Deprecated -
     * TheTVDB (Aired)" in the show's own list, and does not choose an order by its files.
     */
    public const string LIBRARY_ALTERNATE = 'aired';

    /**
     * What Plex signed in to plex.tv puts before the name of one of TheTVDB's orders, which it still
     * lists and can still be set to but gets no new data for.
     */
    public const string DEPRECATED_MARK = 'Deprecated - ';

    /**
     * The names of the two orders a library can follow, for a show whose list leaves one out, in
     * Tabularr's words, which say TVDB where Plex says TheTVDB.
     */
    private const array LIBRARY_ORDER_NAMES = ['tmdbAiring' => 'The Movie Database (Aired)', 'tvdbAiring' => 'TVDB (Aired)'];

    /**
     * @param string $name The order's name as the server lists it, with Plex's Deprecated mark
     *                     where Plex puts one, so Tabularr shows an order by the name a person
     *                     sees for it in the server.
     * @param string $tmdb TMDB's order the id names: `aired`, an episode group's id, or '' for
     *                     another provider's, or for one that no answer of the server ties to a
     *                     group.
     * @param bool $stopped Whether the server marks the order Deprecated, as Plex marks TheTVDB's
     *                      orders, which it still lists and can still be set to but gets no new
     *                      data for since {@see \App\Web\Presenters\EpisodeOrderLine::TVDB_LAST_UPDATE_DAY}.
     * @param string $tvdb TheTVDB's order the id names on a server that reads the series from
     *                     TheTVDB, by TheTVDB's season type with `aired` for its official one, such
     *                     as `dvd` or `altdvd`, or '' where it names none. Plex names TheTVDB's
     *                     orders by ids of its own instead, so its orders leave it empty.
     * @param string $tmdbGroup The kind of TMDB episode group the id shows, `dvd` or `absolute`, on a
     *                          server that takes TMDB's group of the type the id names, as Jellyfin
     *                          does, which is known only while TMDB has one group of the kind for
     *                          the series, or '' where the id names no type of group.
     */
    public function __construct(public string $id, public string $name, public string $tmdb = '', public bool $stopped = false, public string $tvdb = '', public string $tmdbGroup = '') {}

    /**
     * An order as a server names it, with `stopped` set where the name carries Plex's Deprecated
     * mark. Plex signed in to plex.tv names such an order "Deprecated - TheTVDB (Aired)", and a list
     * or a read Tabularr kept earlier may hold the name without the mark and the flag set, so every
     * path that makes an order makes it here, and one order has Plex's one name, mark included,
     * everywhere Tabularr shows it.
     */
    public static function of(string $id, string $name, string $tmdb = '', bool $stopped = false, string $tvdb = '', string $tmdbGroup = ''): self
    {
        $id = trim($id);
        $name = trim($name);
        $own = trim((string) preg_replace('/\ADeprecated\s*[-\x{2013}\x{2014}:]\s*/iu', '', $name));
        // The mark is stripped only from a name that holds it, so an order listed without a name is not marked.
        $stopped = $stopped || $own !== $name;
        $own = $own !== '' ? $own : $id;

        return new self($id, $stopped ? self::DEPRECATED_MARK . $own : $own, $tmdb, $stopped, $tvdb, $tmdbGroup);
    }

    /**
     * The order columns of `mediaserver_titles` for a show that a server shows in the order `$id`,
     * '' for its library's, among the orders `$offered` it offers: which of Tabularr's orders the id
     * names, the TMDB episode group it is, the server's id and name for it, and the list. A sync and
     * Set in Plex both keep what they read through this, so one read writes one set of columns.
     *
     * @param list<ShowOrder> $offered
     * @return MediaServerShowOrder
     */
    public static function shownColumns(string $id, array $offered): array
    {
        $id = trim($id);
        $list = self::listJson($offered);
        if ($id === '') {
            return ['episode_order' => null, 'episode_order_group' => null, 'remote_episode_order' => null, 'remote_episode_order_name' => null, 'remote_episode_orders_json' => $list];
        }
        $name = array_find($offered, static fn(self $order): bool => $order->id === $id)->name ?? '';
        $order = match (strtolower($id)) {
            'tmdbairing', 'tvdbairing', 'aired' => EpisodeOrder::Aired,
            'tvdbabsolute', 'absolute'          => EpisodeOrder::Absolute,
            'tvdbdvd', 'dvd'                    => EpisodeOrder::Dvd,
            default                             => EpisodeOrder::Alternate,
        };
        $group = str_starts_with($id, ServerShow::GROUP_PREFIX) ? substr($id, strlen(ServerShow::GROUP_PREFIX)) : '';

        return [
            'episode_order'              => $order->value,
            'episode_order_group'        => $group !== '' ? $group : null,
            'remote_episode_order'       => $id,
            'remote_episode_order_name'  => $name !== '' ? $name : $id,
            'remote_episode_orders_json' => $list,
        ];
    }

    /**
     * The orders as `mediaserver_titles.remote_episode_orders_json` keeps them, which the Episodes
     * area of Metadata Matches compares with the providers' orders, or null for none. A scan and a
     * read of the show for the Set Episode Order dialog both write it, in this one shape for every
     * media server, and `tvdb` and `tmdbGroup` are written only for an order that names one.
     *
     * @param list<self> $orders
     */
    public static function listJson(array $orders): ?string
    {
        return $orders === [] ? null : Json::encodeValue(array_map(
            static fn(self $order): array => ['id' => $order->id, 'name' => $order->name, 'tmdb' => $order->tmdb] + ($order->stopped ? ['stopped' => true] : []) + ($order->tvdb !== '' ? ['tvdb' => $order->tvdb] : []) + ($order->tmdbGroup !== '' ? ['tmdbGroup' => $order->tmdbGroup] : []),
            $orders,
        ));
    }

    /**
     * The name of the order a library's series follow when they set none, as a show of the
     * library names it in the list {@see listJson()} keeps, such as "TheTVDB (Aired)", or '' for an
     * order no list or known name gives.
     *
     * @param string $libraryOrder The library's id of the order, such as `tmdbAiring` or `aired`.
     */
    public static function libraryOrderName(string $libraryOrder, ?string $listJson): string
    {
        $id = self::LIBRARY_ORDERS[$libraryOrder] ?? $libraryOrder;
        foreach (Json::decodeArrayOrEmpty($listJson ?? '') as $one) {
            if (is_array($one) && ($one['id'] ?? null) === $id && is_string($one['name'] ?? null) && trim($one['name']) !== '') {
                return self::of($id, $one['name'], stopped: ($one['stopped'] ?? false) === true)->name;
            }
        }

        return self::LIBRARY_ORDER_NAMES[$id] ?? '';
    }
}
