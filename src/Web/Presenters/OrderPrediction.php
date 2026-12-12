<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\MediaServer\EpisodeOrders\OrderResult;
use App\MediaServer\EpisodeOrders\PlannedEpisode;

/**
 * What a media server would show of a series in an order, counted from the server's own list of that
 * order, which the panel of an Episode Matching card shows before Set in Plex, Set in Jellyfin, or Set
 * in Emby is pressed. Plex shows a series as its metadata service lists the order, and that list can
 * give a file another episode than TMDB's or TVDB's own episodes do, so the count comes from it and
 * not from the provider. The sentence holds only the count, because the Set dialog lists each file.
 */
final class OrderPrediction
{
    /**
     * The sentence of the panel while Tabularr keeps no read of the server's list of the order. A
     * card is a preview, which asks a server nothing, so the panel counts no files until the Set
     * dialog has read the list, which it does when a person opens it with the panel's Set button.
     *
     * @param string $server The name of the server, such as Plex or Living Room.
     */
    public static function notKept(string $server): string
    {
        return 'Tabularr has not read ' . $server . '\'s own list of this order yet.';
    }

    /**
     * The address the panel's sentence is asked for at, GET /partials/title/{id}/set-episode-order/would-show.
     *
     * @param string $connection The key of the server's connection.
     * @param string $wish The order of the panel, as the Set dialog's wish names it.
     * @param string $server The name of the server, such as Plex or Living Room.
     */
    public static function url(int $titleId, string $connection, string $wish, string $server): string
    {
        return '/partials/title/' . $titleId . '/set-episode-order/would-show?' . http_build_query(['connection' => $connection, 'wish' => $wish, 'server' => $server], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * The event the Set dialog sends when it read a series from the server, such as
     * `order-list-read-8-lab-plex`, which the panel's sentence listens for, so it counts from that
     * read at once rather than when the card is drawn again. It names the series and the connection
     * itself, as {@see EpisodeServerShows::readEvent()} does, and set-episode-order.js builds the same
     * name.
     */
    public static function readEvent(int $titleId, string $connection): string
    {
        return 'order-list-read-' . $titleId . '-' . preg_replace('/[^A-Za-z0-9_-]/', '', $connection);
    }

    /**
     * The sentence of the panel. Where Set Episode Order refused the order, such as because the
     * server now matches the series to another show, the panel gives the refusal alone, because it
     * says why. Where Tabularr could not read the server's list, the panel says so, with the server's
     * problem after it where Tabularr has one.
     *
     * @param string $server The name of the server, such as Plex or Living Room.
     */
    public static function sentences(OrderPreview $preview, string $server): string
    {
        $plan = $preview->plan;
        if ($plan === null && $preview->refused && $preview->problem !== '') {
            return $preview->problem;
        }
        if ($plan === null) {
            return 'Tabularr could not read what ' . $server . ' lists in this order.' . ($preview->problem !== '' ? ' ' . $preview->problem : '');
        }
        // Each file once, and a file two libraries show apart is right only where both show it right.
        $total = $plan->files();
        $right = $total - $plan->files(static fn(PlannedEpisode $episode): bool => !in_array($episode->result, [OrderResult::StaysRight, OrderResult::BecomesRight], true));
        $wrong = $plan->notRight();
        $unknown = $total - $right - $wrong;
        if ($total > 0 && $right === 0 && $wrong === 0) {
            return 'Tabularr cannot tell whether ' . $server . ' would show ' . ($total === 1 ? 'the file' : 'the ' . CountFormatter::withNoun($total, 'file', 'files')) . ' as the right episode.';
        }

        return $server . ' would show ' . match (true) {
            $total === 1 && $right === 1 => 'the file',
            $right === $total            => 'all ' . CountFormatter::format($total) . ' files',
            default                      => CountFormatter::format($right) . ' of the ' . CountFormatter::withNoun($total, 'file', 'files'),
        } . ' as the right episode' . ($unknown > 0 ? ', and Tabularr cannot tell for ' . CountFormatter::format($unknown) . ' of them' : '') . '.';
    }
}
