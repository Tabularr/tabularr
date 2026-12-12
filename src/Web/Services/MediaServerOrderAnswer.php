<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\Json;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShowOrder;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\Web\Presenters\EpisodeOrderGroup;

/**
 * Which half of Media Server: No Match a series is in, from the orders of TMDB and TVDB that have
 * every file of the series at its episode number and from each media server that shows a file of
 * the series as the wrong episode.
 *
 * A series is under Wrong Order, {@see EpisodeOrderGroup::Switch}, when one such server shows it in
 * an order that lacks files and offers another order that has every file, because setting that order
 * on the server is the answer, which the server's panel on the card offers. It is in the other half,
 * {@see EpisodeOrderGroup::Needs}, when the order every such server shows already has every file,
 * when no order a server offers has, or when a server shows only specials wrong, because no order
 * counts a special.
 *
 * A server that holds the series in two libraries is judged by each, and it shows the series in an
 * order that lacks files when one of its libraries does, because the files that library shows are
 * wrong whatever the other shows. Plex keeps one order for a series on the whole server, so setting
 * an order it offers in one library sets it in every library, and an order one library offers is
 * offered by the server. A Plex show that sets no order of its own follows its library's default,
 * and while Tabularr has not read that default, the order it shows is not known: it is neither an
 * order that lacks files nor one that has them, so it puts the series under Wrong Order only when
 * another library of the server, or another server, does. The card names the order of the library
 * the half is judged by, which {@see judgedRow()} picks.
 *
 * A server offers an order as the card's column of that server says Offered, which
 * {@see EpisodeOrderReview} works out for each row of the season table: Plex by the ids its list of
 * orders names, TMDB's by the `tmdb` of each entry and TVDB's by Plex's own id of it or the id of
 * the library order that follows it, and Jellyfin and Emby by the display orders they list under
 * "Display order", of the provider they read the series' episodes from, where TMDB's DVD or Absolute
 * group counts only while TMDB has one group of that kind for the series.
 */
final class MediaServerOrderAnswer
{
    /**
     * The half of a series, `switch` or `needs`.
     *
     * @param list<array{provider: string, kind: string, group: string}> $fitting Each order that has every file at its episode number, `provider` `tmdb` or `tvdb`, `kind` an {@see EpisodeOrder} value, and `group` TMDB's id of an episode group or ''.
     * @param list<array{connectionId: int, service: string, own: string, kind: string, library: string, list: string, readsFrom: string, regular: bool}> $servers Each item of a media server that shows a file of the series as the wrong episode, one for each library that holds the series, with whether one of those files is no special.
     * @param array<string, int> $tmdbGroups How many episode groups TMDB has for the series of each kind, keyed by kind.
     * @param list<string> $orderListServers The media server types that show a series in an order chosen from a list, such as Plex.
     */
    public static function group(array $fitting, array $servers, array $tmdbGroups, array $orderListServers): string
    {
        $byServer = [];
        foreach ($servers as $server) {
            $byServer[$server['connectionId']][] = $server;
        }
        foreach ($byServer as $items) {
            if (!$items[0]['regular']) {
                continue;
            }
            $lacking = false;
            $offered = false;
            foreach ($items as $item) {
                $lacking = $lacking || self::showsFitting($item, $fitting, $tmdbGroups, $orderListServers) === false;
                $offered = $offered || self::offersFitting($item, $fitting, $tmdbGroups, $orderListServers);
            }
            if ($lacking && $offered) {
                return EpisodeOrderGroup::Switch->value;
            }
        }

        return EpisodeOrderGroup::Needs->value;
    }

    /**
     * Which of one server's items of a series the half is judged by, as an index of `$items`: the
     * first whose library shows an order that lacks files, else the first whose order is not known,
     * else the first.
     *
     * @param non-empty-list<array{service: string, own: string, kind: string, library: string, list: string, readsFrom: string}> $items
     * @param list<array{provider: string, kind: string, group: string}> $fitting
     * @param array<string, int> $tmdbGroups
     * @param list<string> $orderListServers
     */
    public static function judgedRow(array $items, array $fitting, array $tmdbGroups, array $orderListServers): int
    {
        $shows = array_map(static fn(array $item): ?bool => self::showsFitting($item, $fitting, $tmdbGroups, $orderListServers), $items);

        return array_find_key($shows, static fn(?bool $one): bool => $one === false) ?? array_find_key($shows, static fn(?bool $one): bool => $one === null) ?? 0;
    }

    /**
     * Whether the item shows the series in an order that has every file, or null when Tabularr has
     * not read the order it shows, as for a Plex show on its library's default order before a read
     * of the library stored it.
     *
     * @param array{service: string, own: string, kind: string, library: string, list: string, readsFrom: string} $item
     * @param list<array{provider: string, kind: string, group: string}> $fitting
     * @param array<string, int> $tmdbGroups
     * @param list<string> $orderListServers
     */
    private static function showsFitting(array $item, array $fitting, array $tmdbGroups, array $orderListServers): ?bool
    {
        $byList = in_array($item['service'], $orderListServers, true);
        if ($byList && self::plexShown($item) === '') {
            return null;
        }

        return array_any($fitting, static fn(array $order): bool => $byList ? self::plexShows($item, $order) : self::displayShows($item, $order, $tmdbGroups));
    }

    /**
     * Whether the item offers an order that has every file, as the card's column of its server says
     * Offered.
     *
     * @param array{service: string, own: string, kind: string, library: string, list: string, readsFrom: string} $item
     * @param list<array{provider: string, kind: string, group: string}> $fitting
     * @param array<string, int> $tmdbGroups
     * @param list<string> $orderListServers
     */
    private static function offersFitting(array $item, array $fitting, array $tmdbGroups, array $orderListServers): bool
    {
        $byList = in_array($item['service'], $orderListServers, true);
        $listed = Json::decodeArrayOrEmpty($item['list']);

        return array_any($fitting, static fn(array $order): bool => $byList ? self::plexOffers($listed, $order) : self::displayOffers($item, $listed, $order, $tmdbGroups));
    }

    /**
     * Whether Plex lists the order for the series, as the In Plex column says Offered.
     *
     * @param array<array-key, mixed> $listed
     * @param array{provider: string, kind: string, group: string} $order
     */
    private static function plexOffers(array $listed, array $order): bool
    {
        if ($order['provider'] === 'tmdb') {
            $key = $order['group'] !== '' ? $order['group'] : $order['kind'];

            return array_any($listed, static fn(mixed $one): bool => is_array($one) && ($one['tmdb'] ?? null) === $key && $key !== '');
        }
        $id = self::plexId($order);
        $ids = [$id, ...array_keys(ShowOrder::LIBRARY_ORDERS, $id, true)];

        return $id !== '' && array_any($listed, static fn(mixed $one): bool => is_array($one) && in_array($one['id'] ?? null, $ids, true));
    }

    /**
     * Whether Plex shows the series in the order: the one the show is set to, or its library's.
     *
     * @param array{service: string, own: string, kind: string, library: string, list: string, readsFrom: string} $server
     * @param array{provider: string, kind: string, group: string} $order
     */
    private static function plexShows(array $server, array $order): bool
    {
        $shown = self::plexShown($server);

        return $shown !== '' && $shown === self::plexId($order);
    }

    /**
     * Plex's id of the order a Plex item shows: the one the show is set to, else its library's, or ''
     * while neither is known.
     *
     * @param array{service: string, own: string, kind: string, library: string, list: string, readsFrom: string} $server
     */
    private static function plexShown(array $server): string
    {
        return $server['own'] !== '' ? $server['own'] : (ShowOrder::LIBRARY_ORDERS[$server['library']] ?? $server['library']);
    }

    /**
     * Whether a Jellyfin or Emby server lists the order under Display order, of the provider it reads
     * the series' episodes from.
     *
     * @param array{service: string, own: string, kind: string, library: string, list: string, readsFrom: string} $server
     * @param array<array-key, mixed> $listed
     * @param array{provider: string, kind: string, group: string} $order
     * @param array<string, int> $tmdbGroups
     */
    private static function displayOffers(array $server, array $listed, array $order, array $tmdbGroups): bool
    {
        if (!self::readsFrom($server, $order)) {
            return false;
        }
        [$field, $key] = match (true) {
            $order['provider'] === 'tmdb' && $order['group'] === '' => ['tmdb', $order['kind'] === EpisodeOrder::Aired->value ? EpisodeOrder::Aired->value : ''],
            $order['provider'] === 'tmdb'                          => ['tmdbGroup', self::onlyGroupOfItsKind($order['kind'], $tmdbGroups) ? $order['kind'] : ''],
            default                                                 => ['tvdb', $order['group'] !== '' ? $order['group'] : $order['kind']],
        };

        return $key !== '' && array_any($listed, static fn(mixed $one): bool => is_array($one) && ($one[$field] ?? null) === $key);
    }

    /**
     * Whether a Jellyfin or Emby server shows the series in the order: the display order the series
     * sets, or the aired order when it sets none, of the provider it reads the episodes from.
     *
     * @param array{service: string, own: string, kind: string, library: string, list: string, readsFrom: string} $server
     * @param array{provider: string, kind: string, group: string} $order
     * @param array<string, int> $tmdbGroups
     */
    private static function displayShows(array $server, array $order, array $tmdbGroups): bool
    {
        $kind = (EpisodeOrder::tryFrom($server['kind']) ?? EpisodeOrder::Aired)->value;

        return self::readsFrom($server, $order) && $order['kind'] === $kind
            && ($order['provider'] === 'tvdb' || $order['group'] === '' || self::onlyGroupOfItsKind($kind, $tmdbGroups));
    }

    /**
     * Whether the server reads the series' episodes from the order's provider, or from neither as far
     * as the IDs on its episodes say.
     *
     * @param array{service: string, own: string, kind: string, library: string, list: string, readsFrom: string} $server
     * @param array{provider: string, kind: string, group: string} $order
     */
    private static function readsFrom(array $server, array $order): bool
    {
        return $server['readsFrom'] === '' || strcasecmp($server['readsFrom'], $order['provider']) === 0;
    }

    /** @param array<string, int> $tmdbGroups */
    private static function onlyGroupOfItsKind(string $kind, array $tmdbGroups): bool
    {
        return in_array($kind, [EpisodeOrder::Dvd->value, EpisodeOrder::Absolute->value], true) && ($tmdbGroups[$kind] ?? 0) === 1;
    }

    /**
     * Plex's id of an order, such as `tmdbGroup-<id>` or `tvdbAiring`, or '' for one Plex has no id of.
     *
     * @param array{provider: string, kind: string, group: string} $order
     */
    private static function plexId(array $order): string
    {
        $kind = EpisodeOrder::tryFrom($order['kind']);

        return $kind === null ? '' : ServerShow::orderIdOf($order['provider'] === 'tmdb' ? ExternalIdScheme::Tmdb : ExternalIdScheme::Tvdb, $kind, $order['provider'] === 'tmdb' ? $order['group'] : '');
    }
}
