<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Core\Utils\Json;

/** One episode order a media server offers for a show, under the server's own id and name. */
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
     * The names of the two orders a library can follow, for a show whose list leaves one out, in
     * Tabularr's words, which say TVDB where Plex says TheTVDB.
     */
    private const array LIBRARY_ORDER_NAMES = ['tmdbAiring' => 'The Movie Database (Aired)', 'tvdbAiring' => 'TVDB (Aired)'];

    /**
     * @param string $name The order's own name, without the mark a server adds to an order it no
     *                     longer offers, so one order has one name wherever Tabularr shows it.
     * @param string $tmdb TMDB's order the id names: `aired`, an episode group's id, or '' for
     *                     another provider's.
     * @param bool $stopped Whether the server marks the order as one it no longer offers, as Plex
     *                      marks TheTVDB's orders since it dropped TheTVDB.
     */
    public function __construct(public string $id, public string $name, public string $tmdb = '', public bool $stopped = false) {}

    /**
     * An order as a server names it, with the mark a server puts before the name of an order it no
     * longer offers taken out and kept as `stopped` instead. Plex signed in to plex.tv names such an
     * order "Deprecated - TheTVDB (Aired)", and a list or a read Tabularr kept before it took the
     * mark out still holds that name, so every path that makes an order makes it here and one
     * order has one name everywhere.
     */
    public static function of(string $id, string $name, string $tmdb = '', bool $stopped = false): self
    {
        $id = trim($id);
        $name = trim($name);
        $own = trim((string) preg_replace('/\ADeprecated\s*[-\x{2013}\x{2014}:]\s*/iu', '', $name));

        return new self($id, $own !== '' ? $own : $id, $tmdb, $stopped || $own !== $name);
    }

    /**
     * The orders as `mediaserver_titles.remote_episode_orders_json` keeps them, which the Episodes
     * area of Metadata Matches compares with TMDB's orders, or null for none. A scan and a read of the
     * show for the Set Episode Order in Plex dialog both write it, in this one shape.
     *
     * @param list<self> $orders
     */
    public static function listJson(array $orders): ?string
    {
        return $orders === [] ? null : Json::encodeValue(array_map(
            static fn(self $order): array => ['id' => $order->id, 'name' => $order->name, 'tmdb' => $order->tmdb] + ($order->stopped ? ['stopped' => true] : []),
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
                return self::of($id, $one['name'])->name;
            }
        }

        return self::LIBRARY_ORDER_NAMES[$id] ?? '';
    }
}
