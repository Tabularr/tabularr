<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The groups of Metadata Matches' Episode Matching area, in the order the Matches list shows them: first the
 * three that wait for a person, the one a click finishes before the one that needs a choice and the
 * one that needs a file renamed, then the series that need nothing now, and last Hidden, Set by You,
 * and Set in Plex. A series in No Episode Number, Set by You, or Set in Plex is in its other group
 * too, because each of those lists something about a series rather than the state of its order.
 */
enum EpisodeOrderGroup: string
{
    case Switch = 'switch';
    case Needs = 'needs';
    case NoEpisodeNumber = 'unnumbered';
    case Ended = 'ended';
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

    /** Whether the app holds none of TMDB's episodes of the group's series. */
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
     * episodes of the ones it left out, and Missing TMDB lists a series whose fetch failed. No
     * Episode Number waits for a person too, but its series are each in a stored group as well.
     *
     * @return list<self>
     */
    public static function waiting(): array
    {
        return [self::Switch, self::Needs, self::Ended, self::NotMatched, self::NotOnTmdb];
    }

    public function label(): string
    {
        return match ($this) {
            self::Switch     => 'Order Found',
            self::Needs      => 'No Match',
            self::NoEpisodeNumber => 'No Episode Number',
            self::Ended      => 'Kept on TVDB',
            self::NotMatched => 'Missing TMDB',
            self::NotFetched => 'Not Fetched',
            self::NotOnTmdb  => 'No Episodes',
            self::Fits       => 'Matched',
            self::Hidden     => 'Hidden',
            self::Chosen     => 'Set by You',
            self::Changed    => 'Set in Plex',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Switch     => 'Each series listed here has a TMDB order with every file at the same episode number. Click that order\'s name on a card, and Set in Plex… in its Plex panel sets the order in Plex where Plex offers it.',
            self::Needs      => 'Each series listed here has some files at another episode number in every TMDB order. A media server that numbers it by TMDB shows some of its files as the wrong episode. Click an order\'s name on a card to see what the order would do in Tabularr, on each media server, in your files, and on TMDB.',
            self::NoEpisodeNumber => 'Each series listed here has a file whose name has no episode number, so Tabularr matches the file to no episode. Its card lists each such file with its path. Rename the file with its season and episode, such as S01E03, and Tabularr places it at the next scan.',
            self::Ended      => 'Each series listed here has ended, and Plex shows its files as the right episodes under TVDB\'s order. Every TMDB order numbers some of its files differently, and nothing new will air, so it can stay on TVDB\'s order. Pin to TVDB… sets that order on each series, so a change to the library\'s default order does not reach it.',
            self::NotMatched => 'Each series listed here waits for its TMDB match under Title Matching. Choose its match on Title: Missing TMDB, or add the series on TMDB if it is not there.',
            self::NotFetched => 'Each series listed here is matched to a TMDB series whose episodes are not fetched yet, and a scan fetches them. When the last fetch failed, the row says why, and Title: Missing TMDB lists the series so you can choose another match.',
            self::NotOnTmdb  => 'Each series listed here has no episodes on its TMDB page, or you marked it as not on TMDB. Add the episodes on TMDB, or choose Clear Decision on the Overview tab of the series.',
            self::Fits       => 'Each series listed here shows every file as the right episode in the order its media server uses. Nothing needs to be done.',
            self::Hidden     => 'Each series listed here is one you hid from its group. Unhide a series to list it in its group again.',
            self::Chosen     => 'Each series listed here has an episode order that you set in Tabularr, the newest first. Undo hands the series back to the order Tabularr chooses itself.',
            self::Changed    => 'Each series listed here has an order that Tabularr set in Plex. Undo… sets the order it had before.',
        };
    }
}
