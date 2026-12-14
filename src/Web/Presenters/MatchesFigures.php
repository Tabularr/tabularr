<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * Every count the Metadata Matches overview and the Matches list draw, read once for one page by
 * {@see \App\Web\Services\MatchesOverview}. Each count is of the whole library, whatever type or
 * search a view shows, because the list and the overview count what waits, not what is on screen.
 *
 * A provider's Missing counts are split by whether the title's kind needs that provider: a movie
 * missing from TheTVDB under the default settings needs nothing, so it is counted apart and never
 * waits. A provider's Matched count waits for nothing either, so the overview and the top bar
 * leave it out, and only the Matches list shows it.
 */
final readonly class MatchesFigures
{
    /**
     * @param bool $matchingOn Whether Match Titles by Name is on.
     * @param bool $episodesOn Whether TMDB or TVDB is usable, one of which Episode Matching needs.
     * @param bool $serversOn Whether a media server that holds series is on and read.
     * @param int $serversConnected The media server connections that are turned on, read or not, so
     *        a server whose series Tabularr has not read yet is told from no server at all.
     * @param int $toDecide The titles the half of No Match with candidates lists.
     * @param array<string, int> $notFound The titles the half of No Match with no candidates lists, keyed by the provider's label.
     * @param int $moved The pairs Moved lists.
     * @param int $hidden The titles and the files Hidden lists.
     * @param list<array{service: string, label: string, count: int, needed: int, unneeded: array<string, int>, fetchFailed: int}> $missing
     *        Each usable provider: the titles its Missing view lists, how many of them are of a kind
     *        that needs it, how many of each kind that does not need it, keyed by `movie` or
     *        `series`, and how many wait for an answer from it.
     * @param int $titles The movies and series of the library.
     * @param int $lacking The movies and series that lack a match their kind needs.
     * @param array<string, int> $orderGroups How many series each group of Episode Matching holds, keyed by group, none while Episode Matching is off.
     * @param array<string, int> $serverGroups How many series each half of Media Server: No Match holds, keyed by `switch` for Wrong Order and `needs` for No Perfect Match.
     * @param int $wrongFiles The files the media servers show as the wrong episode, or as none, in all.
     * @param list<array{name: string, shown: int, wrong: int}> $servers Each media server, with the episodes it shows and the files it shows wrong.
     * @param CompareFigures|null $compare The counts of Compare Providers, or null while TMDB or TheTVDB is off.
     * @param list<array{service: string, label: string, count: int}> $matched Each usable provider with the movies and series its Matched view lists.
     * @param int $yours The title matches a person decided, which Set by You lists.
     * @param bool $tmdbOn Whether TMDB is usable, which Title Matching says when it is not.
     * @param bool $plexConnected Whether a Plex connection is turned on, which the overview's line about moving Plex libraries needs.
     * @param string $serversNeeded What Media Server Matching needs while no media server is connected, as {@see \App\Config\Registry\ProviderAvailability::unmetSentence()} says it, or ''.
     */
    public function __construct(
        public bool $matchingOn = true,
        public bool $episodesOn = true,
        public bool $serversOn = true,
        public int $serversConnected = 0,
        public int $toDecide = 0,
        public array $notFound = [],
        public int $moved = 0,
        public int $hidden = 0,
        public array $missing = [],
        public int $titles = 0,
        public int $lacking = 0,
        public array $orderGroups = [],
        public array $serverGroups = [],
        public int $wrongFiles = 0,
        public array $servers = [],
        public ?CompareFigures $compare = null,
        public array $matched = [],
        public int $yours = 0,
        public bool $tmdbOn = true,
        public bool $plexConnected = false,
        public string $serversNeeded = '',
    ) {}

    /** The titles No Match lists: those with candidates and those with none. */
    public function noMatch(): int
    {
        return $this->toDecide + array_sum($this->notFound);
    }

    /** The series a group of Episode Matching holds. */
    public function group(EpisodeOrderGroup $group): int
    {
        return $this->orderGroups[$group->value] ?? 0;
    }

    /** The series a half of Media Server: No Match holds. */
    public function serverGroup(EpisodeOrderGroup $half): int
    {
        return $this->serverGroups[$half->value] ?? 0;
    }

    /** The series Episode: No Match holds, both halves. */
    public function episodeNoMatch(): int
    {
        return $this->group(EpisodeOrderGroup::Switch) + $this->group(EpisodeOrderGroup::Needs);
    }

    /** The series Media Server: No Match holds, both halves. */
    public function serverNoMatch(): int
    {
        return $this->serverGroup(EpisodeOrderGroup::Switch) + $this->serverGroup(EpisodeOrderGroup::Needs);
    }
}
