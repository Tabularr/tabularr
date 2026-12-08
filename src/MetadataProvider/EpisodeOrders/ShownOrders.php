<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeOrders;

use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\ExternalIdScheme;

/**
 * The orders of one provider that the media servers in use show one series in, other than the
 * provider's Aired order, which a pass fetches for every series it covers. A pass fetches them
 * whether or not the files fit Aired, so an Episode Matching card can count the files in the order
 * each server shows, and fetching only these costs one request for each order a server shows.
 *
 * A server names a TheTVDB order by its season type, which Plex gives as its own ids
 * `tvdbDvd` and `tvdbAbsolute` and Jellyfin and Emby as the entry's `tvdb`, and a TMDB order by
 * its episode group's id, or by the kind of group Jellyfin takes.
 */
final readonly class ShownOrders
{
    /** The id that stands for any order of the kind that is an episode group, as Jellyfin names a TMDB group by its kind alone. */
    public const string ANY_GROUP = '*';

    /**
     * @param list<array{order: string, id: string|null}> $orders Each order a server shows: its kind
     *        such as `dvd`, '' when the id alone names it, and the provider's id of it, null for any
     *        order of the kind, or {@see ANY_GROUP} for any episode group of the kind.
     */
    public function __construct(public array $orders) {}

    /**
     * The provider orders one server shows a series in, from the server's id of the order and the
     * entry of its list for that id, or none for an Aired order or one of another provider.
     *
     * @param string $shown The server's id of the order, such as `tvdbAbsolute` or `tmdbGroup-…`.
     * @param string $tmdb The entry's TMDB order, `aired` or an episode group's id.
     * @param string $tvdb The entry's TheTVDB season type, such as `dvd`.
     * @param string $tmdbGroup The kind of TMDB episode group the entry shows, such as `absolute`.
     * @return list<array{order: string, id: string|null}>
     */
    public static function ofServer(ExternalIdScheme $scheme, string $shown, string $tmdb, string $tvdb, string $tmdbGroup): array
    {
        if ($scheme === ExternalIdScheme::Tvdb) {
            $kind = match (strtolower(trim($shown))) {
                'tvdbairing'   => EpisodeOrder::Aired->value,
                'tvdbdvd'      => EpisodeOrder::Dvd->value,
                'tvdbabsolute' => EpisodeOrder::Absolute->value,
                default        => trim($tvdb),
            };

            return $kind === '' || $kind === EpisodeOrder::Aired->value ? [] : [['order' => $kind, 'id' => null]];
        }
        if ($scheme !== ExternalIdScheme::Tmdb) {
            return [];
        }
        $tmdb = trim($tmdb);
        if ($tmdb !== '' && $tmdb !== EpisodeOrder::Aired->value) {
            return [['order' => '', 'id' => $tmdb]];
        }
        $tmdbGroup = trim($tmdbGroup);

        return $tmdb === '' && $tmdbGroup !== '' ? [['order' => $tmdbGroup, 'id' => self::ANY_GROUP]] : [];
    }

    /** Whether a server shows the series in the provider's order of this kind and id. */
    public function shows(string $order, string $id): bool
    {
        return array_any($this->orders, static fn(array $one): bool => ($one['order'] === '' || $one['order'] === $order)
            && match ($one['id']) {
                null           => true,
                self::ANY_GROUP => $id !== '',
                default        => $one['id'] === $id,
            });
    }

    /**
     * Whether an order a server shows is not held yet: no stored order of the series answers for
     * it, and none failed and still waits before it is asked again.
     *
     * @param list<StoredEpisodeOrder> $stored The orders stored of the series for the connection.
     */
    public function lacksAny(array $stored, string $now): bool
    {
        foreach ($this->orders as $one) {
            $single = new self([$one]);
            if (!array_any($stored, static fn(StoredEpisodeOrder $order): bool => $single->shows($order->order->value, $order->orderId) && ($order->answered() || $order->waits($now)))) {
                return true;
            }
        }

        return false;
    }
}
