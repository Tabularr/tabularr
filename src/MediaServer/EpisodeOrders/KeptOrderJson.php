<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchState;

/**
 * The JSON runtime.db keeps a {@see KeptOrderRead} in, its listings, and its summaries. A text that
 * does not read back whole is no read at all, so the dialog reads that series from Plex again
 * rather than draw half of it.
 */
final class KeptOrderJson
{
    /** The fields a kept show must carry, so one missing means the text is not a show. */
    private const array SHOW_FIELDS = ['remoteId', 'guid', 'title', 'libraryId', 'libraryName', 'orderId', 'orders', 'libraryOrderId', 'episodes', 'fingerprint'];

    /** The fields a kept episode must carry. */
    private const array EPISODE_FIELDS = ['remoteId', 'season', 'number', 'guid', 'title'];

    /** @param list<ServerShow> $shows */
    public static function shows(array $shows): string
    {
        return self::encode(array_map(static fn(ServerShow $show): array => [
            'remoteId'       => $show->remoteId,
            'guid'           => $show->guid,
            'title'          => $show->title,
            'year'           => $show->year,
            'libraryId'      => $show->libraryId,
            'libraryName'    => $show->libraryName,
            'orderId'        => $show->orderId,
            'orders'         => array_map(static fn(ShowOrder $order): array => [$order->id, $order->name, $order->tmdb], $show->orders),
            'libraryOrderId' => $show->libraryOrderId,
            'refreshedAt'    => $show->refreshedAt,
            'episodes'       => $show->episodes,
            'fingerprint'    => $show->fingerprint,
        ], $shows));
    }

    /** @param array<array-key, list<ServerEpisode>> $episodes by the server's id of the show */
    public static function episodes(array $episodes): string
    {
        $out = [];
        foreach ($episodes as $remoteId => $list) {
            $out[(string) $remoteId] = self::episodeRows($list);
        }

        return $out === [] ? '{}' : self::encode($out);
    }

    /** @param list<ServerEpisode> $episodes what the metadata service lists for a show in an order */
    public static function listing(array $episodes): string
    {
        return self::encode(self::episodeRows($episodes));
    }

    public static function marks(?OrderMarks $marks): ?string
    {
        if ($marks === null) {
            return null;
        }
        $states = [];
        foreach ($marks->states as $remoteId => $byAccount) {
            foreach ($byAccount as $accountId => $state) {
                $states[(string) $remoteId][(string) $accountId] = [...$state->toArray(), $state->ratedAt];
            }
        }

        return self::encode([
            'names'  => array_map(strval(...), array_combine(array_map(strval(...), array_keys($marks->names)), array_values($marks->names))),
            'states' => $states === [] ? new \stdClass() : $states,
            'unread' => array_map(static fn(UnreadWatchAccount $account): array => [$account->name, $account->reason, $account->id, $account->failed, $account->everyone], $marks->unread),
        ]);
    }

    /** A read from what runtime.db holds, or null when any part does not read back whole. */
    public static function read(string $serverId, int $readAt, string $shows, string $episodes, ?string $marks, ?string $accounts): ?KeptOrderRead
    {
        $showList = [];
        foreach (self::decode($shows) ?? [] as $row) {
            $show = is_array($row) ? self::show($row) : null;
            if ($show === null) {
                return null;
            }
            $showList[] = $show;
        }
        $byShow = self::decode($episodes);
        $marksRead = $marks === null ? null : self::decode($marks);
        if ($showList === [] || $byShow === null || ($marks !== null && $marksRead === null)) {
            return null;
        }
        $episodeLists = [];
        foreach ($byShow as $remoteId => $rows) {
            $list = is_array($rows) ? self::episodeList($rows) : null;
            if ($list === null) {
                return null;
            }
            $episodeLists[(string) $remoteId] = $list;
        }

        return new KeptOrderRead($serverId, $readAt, $showList, $episodeLists, $marksRead === null ? null : self::orderMarks($marksRead), $accounts);
    }

    /** @return list<ServerEpisode>|null a kept listing, or null when it does not read back whole */
    public static function listingOf(string $text): ?array
    {
        $rows = self::decode($text);

        return $rows === null ? null : self::episodeList($rows);
    }

    /** @param array<string, KeptOrderSummary> $summaries by the order the dialog asked for */
    public static function summariesText(array $summaries): string
    {
        return $summaries === [] ? '{}' : self::encode(array_map(static fn(KeptOrderSummary $summary): array => $summary->toArray(), $summaries));
    }

    /** @return array<string, KeptOrderSummary> by the order the dialog asked for, none where the text does not read */
    public static function summaries(string $text): array
    {
        $summaries = [];
        foreach (self::decode($text) ?? [] as $wish => $row) {
            if (is_array($row)) {
                $summaries[(string) $wish] = KeptOrderSummary::fromArray($row);
            }
        }

        return $summaries;
    }

    /**
     * @param list<ServerEpisode> $episodes
     * @return list<array<string, mixed>>
     */
    private static function episodeRows(array $episodes): array
    {
        return array_map(static fn(ServerEpisode $episode): array => [
            'remoteId' => $episode->remoteId,
            'season'   => $episode->season,
            'number'   => $episode->number,
            'guid'     => $episode->guid,
            'title'    => $episode->title,
            'date'     => $episode->date,
            'ids'      => $episode->ids === [] ? new \stdClass() : $episode->ids,
            'paths'    => $episode->paths,
        ], $episodes);
    }

    /**
     * @param array<array-key, mixed> $rows
     * @return list<ServerEpisode>|null
     */
    private static function episodeList(array $rows): ?array
    {
        $list = [];
        foreach ($rows as $row) {
            if (!is_array($row) || array_diff(self::EPISODE_FIELDS, array_keys($row)) !== []) {
                return null;
            }
            $ids = [];
            foreach (Cast::toStringKeyedArray($row['ids'] ?? null) as $scheme => $values) {
                $ids[$scheme] = Cast::toStringList($values);
            }
            $list[] = new ServerEpisode(
                Cast::toString($row['remoteId']),
                Cast::toInt($row['season']),
                Cast::toInt($row['number']),
                Cast::toString($row['guid']),
                Cast::toString($row['title']),
                Cast::toStringOrNull($row['date'] ?? null),
                $ids,
                Cast::toStringList($row['paths'] ?? []),
            );
        }

        return $list;
    }

    /** @param array<array-key, mixed> $row */
    private static function show(array $row): ?ServerShow
    {
        if (array_diff(self::SHOW_FIELDS, array_keys($row)) !== [] || !is_string($row['remoteId']) || !is_array($row['orders'])) {
            return null;
        }
        $orders = [];
        foreach ($row['orders'] as $order) {
            $order = Cast::toList($order);
            $orders[] = new ShowOrder(Cast::toString($order[0] ?? ''), Cast::toString($order[1] ?? ''), Cast::toString($order[2] ?? ''));
        }

        return new ServerShow(
            $row['remoteId'],
            Cast::toString($row['guid']),
            Cast::toString($row['title']),
            Cast::toPositiveIntOrNull($row['year'] ?? null),
            Cast::toString($row['libraryId']),
            Cast::toString($row['libraryName']),
            Cast::toString($row['orderId']),
            $orders,
            Cast::toString($row['libraryOrderId']),
            Cast::toPositiveIntOrNull($row['refreshedAt'] ?? null),
            Cast::toInt($row['episodes']),
            Cast::toString($row['fingerprint']),
        );
    }

    /** @param array<array-key, mixed> $row */
    private static function orderMarks(array $row): OrderMarks
    {
        $names = [];
        foreach (Cast::toStringKeyedArray($row['names'] ?? null, castIntegerKeys: true) as $id => $name) {
            $names[$id] = Cast::toString($name);
        }
        $states = [];
        foreach (Cast::toStringKeyedArray($row['states'] ?? null, castIntegerKeys: true) as $remoteId => $byAccount) {
            foreach (Cast::toStringKeyedArray($byAccount, castIntegerKeys: true) as $accountId => $state) {
                $state = Cast::toList($state);
                $kept = WatchState::fromArray($state);
                $states[$remoteId][$accountId] = new WatchState($kept->watched, $kept->plays, $kept->lastPlayedAt, $kept->positionMs, $kept->rating, Cast::toIntOrNull($state[5] ?? null));
            }
        }
        $unread = array_map(static function (mixed $account): UnreadWatchAccount {
            $account = Cast::toList($account);

            return new UnreadWatchAccount(Cast::toString($account[0] ?? ''), Cast::toString($account[1] ?? ''), Cast::toString($account[2] ?? ''), Cast::toBool($account[3] ?? false), Cast::toBool($account[4] ?? false));
        }, Cast::toList($row['unread'] ?? null));

        return new OrderMarks($names, $states, $unread);
    }

    /** @return array<array-key, mixed>|null */
    private static function decode(string $text): ?array
    {
        $error = null;
        $value = Json::decodeValue($text, $error);

        return $error === null && is_array($value) ? $value : null;
    }

    private static function encode(mixed $value): string
    {
        return Json::encodeValue($value) ?? '[]';
    }
}
