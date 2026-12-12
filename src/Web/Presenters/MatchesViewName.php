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
 * view keys, group values, and addresses never change with a name, so no link breaks. In Episode
 * Matching and in Media Server Matching one page, No Match, holds what waits for a person, with a
 * switch inside it between its two halves, Wrong Order and No Perfect Match, so the Matches list
 * names that page {@see NO_MATCH} and a card or the Order tab names the half the series is in.
 */
final class MatchesViewName
{
    /** The name of the page of an area that holds what waits for a person. */
    public const string NO_MATCH = 'No Match';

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
            ReviewMatchesQuery::WRONG           => self::NO_MATCH,
            ReviewMatchesQuery::COMPARE_TITLES  => 'Only on ' . ($side ?? CompareSide::FIRST)->hasLabel(),
            ReviewMatchesQuery::COMPARE_RECORDS => 'Unlinked Records',
            ReviewMatchesQuery::COMPARE_SEASONS => 'Different Seasons',
            default                             => 'No Match',
        };
    }

    /**
     * The name of a view anywhere outside its own list, with its area's short name and a colon, such
     * as "Title: Missing TVDB". A half of an area's No Match page is named with its page first, such
     * as "Episode: No Match (Wrong Order)", because the half is a part of that page and the Matches
     * list names only the page.
     */
    public static function qualified(string $view, string $group = '', string $provider = '', ?CompareSide $side = null): string
    {
        $area = MatchesArea::ofView($view);
        $half = $view === ReviewMatchesQuery::ORDERS || $view === ReviewMatchesQuery::WRONG ? EpisodeOrderGroup::tryFrom($group) : null;
        if ($half !== null && $half->offersWays()) {
            return self::half($area, $half);
        }

        return $area->shortName() . ': ' . self::label($view, $group, $provider, $side);
    }

    /**
     * The name of a group of Episode Matching outside its list, such as "Episode: Matched", or "Episode:
     * No Match (Wrong Order)" for a half of Episode: No Match.
     */
    public static function group(EpisodeOrderGroup $group): string
    {
        return self::qualified(ReviewMatchesQuery::ORDERS, $group->value);
    }

    /**
     * The name of a half of an area's No Match page outside the Matches list, such as "Media Server:
     * No Match (No Perfect Match)", which the card that moved, the Order tab, and the message of Set
     * Episode Order write alike.
     */
    public static function half(MatchesArea $area, EpisodeOrderGroup $half): string
    {
        return self::noMatch($area) . ' (' . $half->label() . ')';
    }

    /**
     * The name of an area's No Match page outside the Matches list, "Episode: No Match" or "Media
     * Server: No Match", which a button that opens the page names.
     */
    public static function noMatch(MatchesArea $area): string
    {
        return $area->shortName() . ': ' . self::NO_MATCH;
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
                self::NO_MATCH                          => 'The order Tabularr numbers the series by does not match every file of the series at its episode number. The page has two halves, Wrong Order and No Perfect Match.',
                EpisodeOrderGroup::Switch->label()     => 'Another order of TMDB or of TVDB matches every file of the series at its episode number.',
                EpisodeOrderGroup::Needs->label()      => 'No order of TMDB or of TVDB matches every file of the series at its episode number.',
                EpisodeOrderGroup::NoEpisodeNumber->label() => 'A file of the series has no episode number in its name, so no episode is matched to it.',
                EpisodeOrderGroup::NotMatched->label() => 'The series has no match on TMDB or on TVDB yet.',
                EpisodeOrderGroup::NotFetched->label() => 'The series\' episodes have not been fetched from TMDB or TVDB yet.',
                EpisodeOrderGroup::NotOnTmdb->label()  => 'The provider the series is matched on lists no episodes for it, or you marked it as not on that provider.',
                EpisodeOrderGroup::Fits->label()       => 'The order Tabularr numbers the series by, of TMDB or of TVDB, matches every file at its episode number, whatever a media server shows.',
                EpisodeOrderGroup::Hidden->label()     => 'You hid the series from its group.',
                EpisodeOrderGroup::Chosen->label()     => 'You set the episode order Tabularr numbers the series by.',
                EpisodeOrderGroup::Changed->label()    => 'Tabularr set the order a media server shows the series in.',
            ],
            MatchesArea::Servers => [
                self::NO_MATCH                      => 'A media server shows some files of the series as the wrong episode, or as no episode. The page has two halves, Wrong Order and No Perfect Match.',
                EpisodeOrderGroup::Switch->label() => 'The server shows the series in an order that does not match every file, and it offers another order that matches every file.',
                EpisodeOrderGroup::Needs->label()  => 'The order the server shows the series in matches every file already, no order the server offers matches every file, the server shows only specials wrong, or Tabularr has not read which order the server shows the series in yet.',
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
