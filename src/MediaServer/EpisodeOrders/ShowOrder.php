<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Core\Utils\Json;

/** One episode order a media server offers for a show, under the server's own id and name. */
final readonly class ShowOrder
{
    /**
     * @param string $tmdb TMDB's order the id names: `aired`, an episode group's id, or '' for
     *                     another provider's.
     */
    public function __construct(public string $id, public string $name, public string $tmdb = '') {}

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
            static fn(self $order): array => ['id' => $order->id, 'name' => $order->name, 'tmdb' => $order->tmdb],
            $orders,
        ));
    }
}
