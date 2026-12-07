<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Web\Config\Icon;

/**
 * The ways out of a series on Metadata Matches' Episode Matching area, in the order to try them: use the
 * TMDB order that fits and set it in Plex, write .plexmatch files, add an order on TMDB, and
 * rename the files. Each way's state and reason come from what the row already holds, so drawing
 * them asks nothing more of the database.
 */
final class EpisodeOrderWays
{
    /** How many seasons a sentence names one by one before it gives only their count. */
    private const int NAMED_SEASONS = 4;

    /** The mark of a way the series does not need, because a TMDB order fits. */
    public const string NOT_NEEDED = 'Not needed';

    /** The mark of a way Tabularr does not offer for the series. */
    public const string NOT_OFFERED = 'Not offered';

    /** The sentence of a way a TMDB order that fits makes unneeded. */
    private const string ORDER_FITS = 'A TMDB order already has every file at the same episode number.';

    /**
     * The four ways, or none for a group with nothing to do or a series not counted yet.
     *
     * @return list<EpisodeOrderWay>
     */
    public static function of(EpisodeOrderReviewRow $row): array
    {
        $best = $row->best();
        if (!$row->group->offersWays() || $best?->score === null || $best->total() === 0) {
            return [];
        }
        $use = self::useOrder($row, $best);

        return [$use, self::plexmatch($row, $best, $use), self::addOrder($row, $best), self::rename($row, $best)];
    }

    /** Whether the best order holds every file at its own number, now or once the reviews are checked. */
    public static function fits(EpisodeOrderLine $best): bool
    {
        return $best->score !== null && $best->total() > 0 && $best->score->other === 0 && $best->score->missing === 0;
    }

    private static function useOrder(EpisodeOrderReviewRow $row, EpisodeOrderLine $best): EpisodeOrderWay
    {
        $score = $best->score;
        $total = $best->total();
        if ($score === null || !self::fits($best)) {
            return new EpisodeOrderWay(Icon::EpisodeWayUseOrder, 'Set a TMDB Order With Every File at the Same Episode Number', ['Every TMDB order numbers some of this series\' files differently.', self::closest($row, $best)], EpisodeOrderWayState::Out);
        }
        $review = $score->toReview();
        // Set in Plex is there where a media server offers TMDB's orders for the series, which
        // the row's server order names.
        $plex = $row->serverOrder !== '';
        $sentences = [OrderNamedText::of(OrderNamedText::name($best->name()), ' has ' . ($review === 0 ? self::all($total) : CountFormatter::format($score->fitting()) . ' of the ' . CountFormatter::withNoun($total, 'file', 'files')) . ' at the same episode number.')];
        if ($plex) {
            $sentences = [...$sentences, ...self::asWellNotOffered($row, $best)];
        }
        if ($review > 0) {
            $sentences[] = $review === 1 ? 'Check the last file in Compare Episodes.' : 'Check the other ' . CountFormatter::format($review) . ' files in Compare Episodes.';
        }
        $use = $best->inUse ? [] : [EpisodeOrderWayAction::UseOrder];
        if (!$plex) {
            $sentences[] = 'Set in Tabularr makes Tabularr number TMDB\'s episodes by it, so your files take their episode names and dates from it.';

            return new EpisodeOrderWay(Icon::EpisodeWayUseOrder, 'Set Episode Order in Tabularr', $sentences, EpisodeOrderWayState::Best, $use, order: $best->name());
        }
        $name = 'Set Episode Order in Tabularr and Plex';
        if ($best->offered === EpisodeOrderLine::NOT_OFFERED) {
            $sentences[] = 'Plex does not list this order for the series, so Set in Plex cannot set it.';
            $sentences[] = $best->inUse
                ? 'Tabularr numbers TMDB\'s episodes by it already, so your files take their episode names and dates from it.'
                : 'Set in Tabularr still makes Tabularr number TMDB\'s episodes by it, so your files take their episode names and dates from it.';

            return new EpisodeOrderWay(Icon::EpisodeWayUseOrder, $name, $sentences, EpisodeOrderWayState::Out, $use, order: $best->name());
        }
        $sentences[] = $best->offered === EpisodeOrderLine::OFFERED_UNKNOWN
            ? 'Plex lists TMDB\'s orders for a series only after it refreshes the series, so refresh it in Plex and sync to see whether Plex offers this one.'
            : 'Plex then shows every file as the right episode.';

        return new EpisodeOrderWay(Icon::EpisodeWayUseOrder, $name, $sentences, EpisodeOrderWayState::Best, [...$use, EpisodeOrderWayAction::SetInPlex], order: $best->name());
    }

    private static function plexmatch(EpisodeOrderReviewRow $row, EpisodeOrderLine $best, EpisodeOrderWay $use): EpisodeOrderWay
    {
        $name = 'Write .plexmatch Files';
        if (!$row->plexShows()) {
            return new EpisodeOrderWay(Icon::EpisodeWayPlexmatch, $name, ['Only Plex reads these hints, and no Plex server shows this series.'], EpisodeOrderWayState::Out, mark: self::NOT_OFFERED);
        }
        if ($use->state === EpisodeOrderWayState::Best) {
            // The hints still help while Plex stays on another order, so the button stays.
            return new EpisodeOrderWay(Icon::EpisodeWayPlexmatch, $name, [
                OrderNamedText::of('Plex shows the right episodes once it uses ', OrderNamedText::name($best->name()), ', so the hints would change nothing.'),
                'They still help while Plex stays on another order.',
            ], EpisodeOrderWayState::Out, [EpisodeOrderWayAction::WritePlexmatch], self::NOT_NEEDED);
        }
        $total = $best->total();
        $sure = $best->score === null ? 0 : $best->score->fitting() + $best->score->other;
        if ($sure === 0) {
            return new EpisodeOrderWay(Icon::EpisodeWayPlexmatch, $name, ['Tabularr is not sure of the episode in any file yet, so the hints would hold nothing.', 'Check the files in Compare Episodes first.'], EpisodeOrderWayState::Out);
        }
        $sentences = [$sure === $total
            ? ($total === 1 ? 'Tabularr is sure of the episode in the file.' : 'Tabularr is sure of the episode in each of the ' . CountFormatter::format($total) . ' files.')
            : 'Tabularr is sure of the episode in ' . CountFormatter::format($sure) . ' of the ' . CountFormatter::format($total) . ' files, and the hints cover only those.'];
        $sentences[] = 'The hints tell Plex the right episode, whatever order Plex uses.';
        if (self::fits($best)) {
            $sentences[] = OrderNamedText::of('They are the way out while Plex does not offer ', OrderNamedText::name($best->name()), '.');
        }
        $others = array_values(array_unique(array_map(
            static fn(EpisodeServerShows $server): string => $server->name,
            array_filter($row->servers, static fn(EpisodeServerShows $server): bool => !$server->readsHints),
        )));
        if ($others !== []) {
            $sentences[] = ListWords::joined($others) . (count($others) === 1 ? ' does' : ' do') . ' not read these hints.';
        }
        // The button writes at one click, so the way says where the files are taken out again.
        $sentences[] = 'The Remove button beside the .plexmatch line on the series\' Order tab takes them out again.';

        return new EpisodeOrderWay(Icon::EpisodeWayPlexmatch, $name, $sentences, EpisodeOrderWayState::Best, [EpisodeOrderWayAction::WritePlexmatch]);
    }

    private static function addOrder(EpisodeOrderReviewRow $row, EpisodeOrderLine $best): EpisodeOrderWay
    {
        $name = 'Add an order on TMDB';
        $actions = $row->episodeGroupsUrl() === '' ? [] : [EpisodeOrderWayAction::EpisodeGroups];
        if (self::fits($best)) {
            return new EpisodeOrderWay(Icon::EpisodeWayAddOrder, $name, [self::ORDER_FITS], EpisodeOrderWayState::Out, $actions, self::NOT_NEEDED);
        }
        $tvdb = $row->tvdbLine();
        $next = 'The next scan then offers it here as an order.';
        if ($tvdb === null) {
            return new EpisodeOrderWay(Icon::EpisodeWayAddOrder, $name, ['Add an episode group on TMDB whose seasons have your files at the same episode number.', $next], EpisodeOrderWayState::Open, $actions);
        }
        $differ = self::differingSeasons($best, $tvdb);
        if ($differ === []) {
            $score = $best->score;
            $sentences = $score !== null && $score->other > 0
                ? ['Correct the numbers of the ' . CountFormatter::withNoun($score->other, 'episode', 'episodes') . ' on TMDB that Compare Episodes lists.', OrderNamedText::of(OrderNamedText::name($best->name()), ' then has every file at the same episode number.')]
                : [OrderNamedText::of('Add the episodes that ', OrderNamedText::name($best->name()), ' does not list on TMDB.'), OrderNamedText::of(OrderNamedText::name($best->name()), ' then has every file at the same episode number.')];

            return new EpisodeOrderWay(Icon::EpisodeWayAddOrder, $name, $sentences, EpisodeOrderWayState::Open, $actions);
        }
        $count = count($differ);
        $sentences = [OrderNamedText::of(OrderNamedText::name($best->name()), ' counts ' . match (true) {
            $count === 1 => 'season ' . $differ[0],
            $count <= self::NAMED_SEASONS => 'seasons ' . ListWords::joined(array_map(strval(...), $differ)),
            default => CountFormatter::format($count) . ' seasons',
        } . ' differently from TVDB.')];
        $files = array_sum(array_map(static fn(int $season): int => $row->onDisk[$season] ?? 0, $differ));
        if ($files > 0) {
            $sentences[] = match ($count) {
                1 => 'That season holds ',
                2 => 'Those two seasons hold ',
                default => 'Those seasons hold ',
            } . CountFormatter::format($files) . ' of your files.';
        }
        $sentences[] = 'Add an episode group on TMDB with the seasons of TVDB.';
        $sentences[] = $next;

        return new EpisodeOrderWay(Icon::EpisodeWayAddOrder, $name, $sentences, EpisodeOrderWayState::Open, $actions);
    }

    private static function rename(EpisodeOrderReviewRow $row, EpisodeOrderLine $best): EpisodeOrderWay
    {
        $name = 'Rename Files to Episode Order';
        if ($row->managedBy !== '') {
            return new EpisodeOrderWay(Icon::EpisodeWayRename, $name, [
                $row->managedBy . ' manages this series, so it would rename the files back to the numbers of TVDB.',
            ], EpisodeOrderWayState::Out, mark: self::NOT_OFFERED);
        }
        if (self::fits($best)) {
            return new EpisodeOrderWay(Icon::EpisodeWayRename, $name, [self::ORDER_FITS], EpisodeOrderWayState::Out, mark: self::NOT_NEEDED);
        }
        $inUse = array_find($row->lines, static fn(EpisodeOrderLine $line): bool => $line->inUse && $line->service === $best->service);
        $offered = 'Offered, because no media manager manages this series, so a rename lasts.';
        if ($inUse === null) {
            return new EpisodeOrderWay(Icon::EpisodeWayRename, $name, [$offered, 'Set a TMDB order in Tabularr first, because a rename gives the files the numbers of the order Tabularr uses for the series.'], EpisodeOrderWayState::Open);
        }
        $sentences = [$offered];
        $other = $inUse->score->other ?? 0;
        $sentences[] = $other > 0
            ? OrderNamedText::of('It gives ' . CountFormatter::withNoun($other, 'file', 'files') . ' the numbers of ', OrderNamedText::name($inUse->name()), ', the order Tabularr uses for this series.')
            : OrderNamedText::of('It gives the files the numbers of ', OrderNamedText::name($inUse->name()), ', the order Tabularr uses for this series.');
        if ($inUse !== $best) {
            $sentences[] = OrderNamedText::of('Set ', OrderNamedText::name($best->name()), ' in Tabularr first to rename to the closest order instead.');
        }
        $sentences[] = 'Every media server then shows the files as the right episodes.';

        return new EpisodeOrderWay(Icon::EpisodeWayRename, $name, $sentences, EpisodeOrderWayState::Open, [EpisodeOrderWayAction::Rename]);
    }

    /**
     * The sentence that names the TMDB orders that fit as well as the best one but that Plex does
     * not offer, which Tabularr ranks after it, or none. A person may still want one of them in
     * Tabularr, so it says where to pick one.
     *
     * @return list<OrderNamedText>
     */
    private static function asWellNotOffered(EpisodeOrderReviewRow $row, EpisodeOrderLine $best): array
    {
        $same = static fn(EpisodeOrderLine $line): bool => $line->score !== null && $best->score !== null
            && $line->score->fitting() === $best->score->fitting() && $line->score->other === $best->score->other
            && $line->score->toReview() === $best->score->toReview() && $line->score->missing === $best->score->missing;
        $names = array_map(
            static fn(EpisodeOrderLine $line): string => $line->name(),
            array_values(array_filter($row->tmdbLines(), static fn(EpisodeOrderLine $line): bool => $line !== $best && $line->offered === EpisodeOrderLine::NOT_OFFERED && $same($line))),
        );

        return match (count($names)) {
            0 => [],
            1 => [OrderNamedText::of(OrderNamedText::names($names), ' has every file at the same episode number as well, but Plex does not offer it. Click its name in the table to set it in Tabularr instead.')],
            default => [OrderNamedText::of(OrderNamedText::names($names), ' have every file at the same episode number as well, but Plex does not offer them. Click a name in the table to set one of them in Tabularr instead.')],
        };
    }

    /** The sentence that says how close the best order comes, when none fits. */
    private static function closest(EpisodeOrderReviewRow $row, EpisodeOrderLine $best): OrderNamedText
    {
        $tvdb = $row->tvdbLine();
        $other = $best->score->other ?? 0;
        if ($tvdb !== null && $other > 0 && self::differingSeasons($best, $tvdb) === []) {
            return OrderNamedText::of(OrderNamedText::name($best->name()), ' has the same seasons as TVDB, but numbers ' . CountFormatter::withNoun($other, 'episode', 'episodes') . ' inside them differently, and Compare Episodes lists them.');
        }
        $fitting = CountFormatter::format($best->score?->fitting() ?? 0) . ' of the ' . CountFormatter::withNoun($best->total(), 'file', 'files');

        return count($row->tmdbLines()) === 1
            ? OrderNamedText::of(OrderNamedText::name($best->name()), ', the only TMDB order, has ' . $fitting . ' at the same episode number.')
            : OrderNamedText::of('The closest one, ', OrderNamedText::name($best->name()), ', has ' . $fitting . ' at the same episode number.');
    }

    /**
     * The seasons, specials left out, whose episodes two orders count differently.
     *
     * @return list<int>
     */
    private static function differingSeasons(EpisodeOrderLine $a, EpisodeOrderLine $b): array
    {
        $seasons = array_values(array_unique([...array_keys($a->seasons), ...array_keys($b->seasons)]));
        sort($seasons);

        return array_values(array_filter($seasons, static fn(int $season): bool => $season >= 1 && ($a->seasons[$season] ?? 0) !== ($b->seasons[$season] ?? 0)));
    }

    private static function all(int $total): string
    {
        return $total === 1 ? 'the file' : 'all ' . CountFormatter::format($total) . ' files';
    }
}
