<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\NameMark;

/**
 * The groups of Metadata Matches' Episode Matching area, in the order the Matches list shows them: first the
 * three that wait for a person, then the series that need nothing now, and last Hidden, Set by You,
 * and Set in Media Servers. Wrong Order and No Perfect Match are the two halves of one page, Episode:
 * No Match, the series whose order in Tabularr lacks a file at its episode number, with a switch
 * between the half where another order has every file, which a click finishes, and the half where
 * no order has. A series in No Episode Number, Set by You, or Set in Media Servers is in its other
 * group too, because each of those lists something about a series rather than the state of its order.
 *
 * Media Server: No Match uses the two halves too, Wrong Order and No Perfect Match, for what each
 * media server shows, which {@see \App\Web\Services\MediaServerOrderAnswer} decides.
 */
enum EpisodeOrderGroup: string
{
    case Switch = 'switch';
    case Needs = 'needs';
    case NoEpisodeNumber = 'unnumbered';
    case NotMatched = 'unmatched';
    case NotFetched = 'unfetched';
    case NotOnTmdb = 'not';
    case Fits = 'fits';
    case Hidden = 'hidden';
    case Chosen = 'chosen';
    case Changed = 'changed';

    /** Whether the view lists the group only while it holds a series. */
    public function whileFilled(): bool
    {
        return $this === self::NotMatched || $this === self::NotFetched || $this === self::NoEpisodeNumber || $this === self::Hidden || $this === self::Chosen || $this === self::Changed;
    }

    /**
     * Whether each series of the group is in the group the stored grouping gives it, which counts
     * it once among all series. No Episode Number, Set by You, and Set in Plex list series that are
     * each in a stored group too, so a sum over the groups leaves them out.
     */
    public function isStored(): bool
    {
        return !$this->listsWhatWasSet() && $this !== self::NoEpisodeNumber;
    }

    /**
     * Whether the view lists what a person did rather than a group of the stored groups: Set in
     * Tabularr and Set in Plex, whose series are each in a group of their own too.
     */
    public function listsWhatWasSet(): bool
    {
        return $this === self::Chosen || $this === self::Changed;
    }

    /** Whether the app holds none of the episodes of the group's series from any metadata provider. */
    public function withoutEpisodes(): bool
    {
        return $this === self::NotOnTmdb || $this === self::NotMatched || $this === self::NotFetched;
    }

    /** Whether each series of the group needs a person, which the line over its card marks. */
    public function offersWays(): bool
    {
        return $this === self::Switch || $this === self::Needs;
    }

    /**
     * The stored groups that wait for a person, which the view's count adds up. The app fetches the
     * episodes of the ones it left out, and Title Matching lists a series whose fetch failed. No
     * Episode Number waits for a person too, but its series are each in a stored group as well.
     *
     * @return list<self>
     */
    public static function waiting(): array
    {
        return [self::Switch, self::Needs, self::NotMatched, self::NotOnTmdb];
    }

    public function label(): string
    {
        return match ($this) {
            self::Switch     => 'Wrong Order',
            self::Needs      => 'No Perfect Match',
            self::NoEpisodeNumber => 'No Episode Number',
            self::NotMatched => 'Missing a Match',
            self::NotFetched => 'Not Fetched',
            self::NotOnTmdb  => 'No Episodes',
            self::Fits       => 'Matched',
            self::Hidden     => 'Hidden',
            self::Chosen     => 'Set by You',
            self::Changed    => 'Set in Media Servers',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Switch     => 'Each series listed here has an order, of TMDB or of TVDB, with every episode at the same episode number, but Tabularr numbers it by another order. Click that order\'s name on a card to see what the order would do in Tabularr, on each media server, and in your files.',
            self::Needs      => 'Each series listed here has some episodes at another episode number in every order of TMDB and of TVDB. Click an order\'s name on a card to see what the order would do in Tabularr, on each media server, in your files, and on its provider.',
            self::NoEpisodeNumber => 'Each series listed here has a file whose name has no episode number and that Sonarr has on no episode, so Tabularr matches the file to no episode. Its card lists each such file with its path. Rename the file with its season and episode, such as S01E03, and Tabularr places it at the next scan.',
            self::NotMatched => NameMark::fromStars('Each series listed here has no match on TMDB or on TVDB, so Tabularr holds none of its episodes. Choose its match under *Title Matching*, or add the series to TMDB or TVDB if neither has it.'),
            self::NotFetched => 'Each series listed here is matched on TMDB or on TVDB, but its episodes are not fetched yet, and a scan fetches them. When the last fetch failed, the row says why, and Title Matching lists the series so you can choose another match.',
            self::NotOnTmdb  => 'Each series listed here has no episodes on the page of its match on TMDB or on TVDB, or you marked it as not on the provider. Add the episodes on the provider, or choose Clear Decision on the Overview tab of the series.',
            self::Fits       => 'Each series listed here has every episode at the same episode number in the order Tabularr numbers it by, of TMDB or of TVDB, so nothing needs to be done in Tabularr. What each media server shows is under Media Server Matching.',
            self::Hidden     => 'Each series listed here is one you hid from its group. Unhide a series to list it in its group again.',
            self::Chosen     => 'Each series listed here has an episode order that you set in Tabularr, the newest first. Undo hands the series back to the order Tabularr chooses itself.',
            self::Changed    => 'Each series listed here has an order that Tabularr set on a media server, which its row names. Undo… sets the order it had before on that server.',
        };
    }
}
