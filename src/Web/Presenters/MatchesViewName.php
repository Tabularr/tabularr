<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The names of the views of Metadata Matches, which are short terms for the state of what each view
 * lists, defined once in each area's legend, so a name reads alone. The Matches list names a view
 * by its term under its area's name, and every other place names it with the area's short name and
 * a colon, such as "Title: Missing TVDB", because a term such as No Match names a view in two areas.
 *
 * The groups of Episode Matching take their terms from {@see EpisodeOrderGroup::label()}, and the
 * view keys, group values, and addresses never change with a name, so no link breaks.
 */
final class MatchesViewName
{
    /**
     * The name of a view in its own list, such as "Missing TVDB". A view the names do not know is
     * No Match, the view shown in its place.
     *
     * @param string $provider The provider a Missing or Matched view names, such as "TVDB".
     * @param CompareSide|null $side The side of Compare Providers, which names its titles view.
     */
    public static function label(string $view, string $group = '', string $provider = '', ?CompareSide $side = null): string
    {
        if (str_starts_with($view, ReviewMatchesQuery::MISSING_PREFIX)) {
            return 'Missing ' . $provider;
        }
        if (str_starts_with($view, ReviewMatchesQuery::MATCHED_PREFIX)) {
            return 'Matched ' . $provider;
        }

        return match ($view) {
            ReviewMatchesQuery::NOT_FOUND       => 'No Match',
            ReviewMatchesQuery::MOVED           => 'Moved',
            ReviewMatchesQuery::YOURS           => 'Set by You',
            ReviewMatchesQuery::HIDDEN          => 'Hidden',
            ReviewMatchesQuery::ORDERS          => (EpisodeOrderGroup::tryFrom($group) ?? EpisodeOrderGroup::Switch)->label(),
            ReviewMatchesQuery::WRONG           => 'Wrong Episodes',
            ReviewMatchesQuery::WRONG_WAITING   => 'Order Pending',
            ReviewMatchesQuery::COMPARE_TITLES  => 'Only on ' . ($side ?? CompareSide::FIRST)->hasLabel(),
            ReviewMatchesQuery::COMPARE_RECORDS => 'Unlinked Records',
            ReviewMatchesQuery::COMPARE_SEASONS => 'Different Seasons',
            default                             => 'No Match',
        };
    }

    /**
     * The name of a view anywhere outside its own list, with its area's short name and a colon, such
     * as "Episode: Order Found".
     */
    public static function qualified(string $view, string $group = '', string $provider = '', ?CompareSide $side = null): string
    {
        return MatchesArea::ofView($view)->shortName() . ': ' . self::label($view, $group, $provider, $side);
    }

    /** The name of a group of Episode Matching outside its list, such as "Episode: No Match". */
    public static function group(EpisodeOrderGroup $group): string
    {
        return self::qualified(ReviewMatchesQuery::ORDERS, $group->value);
    }

    /**
     * The terms of an area's list, each with what it means, for the legend on the area's page and the
     * manual's map. A term the list repeats per provider or per side, such as Missing TMDB and Missing
     * TVDB, is defined once by its first words.
     *
     * @return list<array{term: string, meaning: string}>
     */
    public static function legend(MatchesArea $area): array
    {
        $entries = match ($area) {
            MatchesArea::Titles => [
                'No Match'        => 'Tabularr could not match the title by itself on a provider it needs. Under With Candidates its search found more than one candidate and you choose the right one, and under No Candidates its search by the folder\'s name found nothing.',
                'Moved'           => 'The title was found again at a new folder after a move.',
                'Missing'         => 'The provider the name ends with has no match for the title yet, whatever the reason.',
                'Matched'         => 'The provider the name ends with has a match for the title.',
                'Set by You'      => 'You confirmed the title\'s match, or marked it as not on a provider.',
                'Hidden'          => 'You hid the title or the file, so it waits for nothing.',
            ],
            MatchesArea::Episodes => [
                EpisodeOrderGroup::Switch->label()     => 'An order of TMDB or of TVDB matches every file of the series at its episode number, but Tabularr numbers the series by another order, or a media server shows a file as the wrong episode.',
                EpisodeOrderGroup::Needs->label()      => 'No order of TMDB or of TVDB matches every file of the series at its episode number.',
                EpisodeOrderGroup::NoEpisodeNumber->label() => 'A file of the series has no episode number in its name, so no episode is matched to it.',
                EpisodeOrderGroup::NotMatched->label() => 'The series has no match on TMDB or on TVDB yet.',
                EpisodeOrderGroup::NotFetched->label() => 'The series\' episodes have not been fetched from TMDB or TVDB yet.',
                EpisodeOrderGroup::NotOnTmdb->label()  => 'The provider the series is matched on lists no episodes for it, or you marked it as not on that provider.',
                EpisodeOrderGroup::Fits->label()       => 'The order Tabularr numbers the series by, of TMDB or of TVDB, matches every file at its episode number, and no media server shows a file outside the specials as the wrong episode.',
                EpisodeOrderGroup::Hidden->label()     => 'You hid the series from its group.',
                EpisodeOrderGroup::Chosen->label()     => 'You set the episode order Tabularr numbers the series by.',
                EpisodeOrderGroup::Changed->label()    => 'Tabularr set the order a media server shows the series in.',
            ],
            MatchesArea::Servers => [
                'Wrong Episodes' => 'A media server shows the file as another episode, or matches it to no episode, and its series waits for nothing under Episode Matching. Order Pending lists the files of a series that waits there.',
                'Order Pending'  => 'A media server shows the file wrong, and its series waits under Episode Matching, so the file often shows right once the series\' order is set.',
            ],
            MatchesArea::Compare => [
                'Only on'           => 'The site the name ends with has the title, and the other site has no record of it.',
                'Unlinked Records'  => 'A record names no record of the other site, or names another one.',
                'Different Seasons' => 'The two sites split the series into seasons in different ways.',
            ],
        };
        $legend = [];
        foreach ($entries as $term => $meaning) {
            $legend[] = ['term' => $term, 'meaning' => $meaning];
        }

        return $legend;
    }
}
