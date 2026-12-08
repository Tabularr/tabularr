<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\MediaServer\EpisodeOrders\OrderResult;
use App\MediaServer\EpisodeOrders\OrderWaitingFile;
use App\MediaServer\EpisodeOrders\PlannedEpisode;

/**
 * What a media server would show of a series in an order, counted from the server's own list of that
 * order, which the panel of an Episode Matching card shows before Set in Plex, Set in Jellyfin, or Set
 * in Emby is pressed. Plex shows a series as its metadata service lists the order, and that list can
 * give a file another episode than TMDB's or TVDB's own episodes do, so the count comes from it and
 * not from the provider, and each file it would still show wrong is named.
 */
final class OrderPrediction
{
    /** The most files the sentence names, before it counts the rest. */
    private const int NAMED = 5;

    /**
     * The sentence of the panel while Tabularr keeps no read of the server's list of the order. A
     * card is a preview, which asks a server nothing, so the panel counts no files until the Set
     * dialog has read the list, which it does when a person opens it.
     *
     * @param string $server The name of the server, such as Plex or Living Room.
     * @param string $type The name of the server's type, such as Plex or Jellyfin, which names its Set button.
     */
    public static function notKept(string $server, string $type): string
    {
        return 'Tabularr has not read ' . $server . '\'s own list of this order yet, so it counts no files here. Set in ' . ($type !== '' ? $type : 'Plex') . ' reads the list and shows what ' . $server . ' would show.';
    }

    /**
     * The sentences of the panel, or a sentence that says why the server's list could not be read.
     *
     * @param string $server The name of the server, such as Plex or Living Room.
     */
    public static function sentences(OrderPreview $preview, string $server): string
    {
        $plan = $preview->plan;
        if ($plan === null) {
            return 'Tabularr could not read what ' . $server . ' lists in this order. ' . ($preview->problem !== '' ? $preview->problem : 'Set in ' . $preview->server . ' reads it again when you press it.');
        }
        $all = $plan->all();
        $total = count($all);
        $right = count(array_filter($all, static fn(PlannedEpisode $episode): bool => in_array($episode->result, [OrderResult::StaysRight, OrderResult::BecomesRight], true)));
        $wrong = array_values(array_filter($all, static fn(PlannedEpisode $episode): bool => $episode->result->notRight()));
        $unknown = $total - $right - count($wrong);
        $first = $server . ' would show ' . match (true) {
            $total === 1 && $right === 1 => 'the file',
            $right === $total            => 'all ' . CountFormatter::format($total) . ' files',
            default                      => CountFormatter::format($right) . ' of the ' . CountFormatter::withNoun($total, 'file', 'files'),
        } . ' as the right episode in its own list of this order' . ($unknown > 0 ? ', and nothing tells for ' . CountFormatter::format($unknown) . ' of them' : '') . '.';
        if ($wrong === []) {
            return $first;
        }
        $labels = array_map(OrderWaitingFile::labelOf(...), $wrong);
        $named = array_slice($labels, 0, self::NAMED);
        $more = count($labels) - count($named);

        return $first . ' It would show ' . CountFormatter::withNoun(count($wrong), 'file', 'files') . ' as another episode or as none: '
            . ListWords::joined($more > 0 ? [...$named, CountFormatter::format($more) . ' more'] : $named) . '.';
    }
}
