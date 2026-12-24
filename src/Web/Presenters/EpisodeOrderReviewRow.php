<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\MetadataProvider\NextEpisode\NextEpisode;

/** One series on Metadata Matches' Episode Matching area. */
final readonly class EpisodeOrderReviewRow
{
    /** The value of TMDB's aired order, which the comparison picker names TMDB Aired. */
    public const string TMDB_AIRED = 'aired:';

    /** The tooltip of the Closest mark in a season table, which says how {@see closestOf()} chooses. */
    /** The space inside a count in a media server's cell, which keeps the number on the line of its word. */
    private const string NBSP = "\u{a0}";

    /** What a media server's cell in the season table says when it shows every file as the right episode. */
    public const string ALL_CORRECT = 'All correct';

    /** What a media server's cell in the season table says while Tabularr holds no read of the episodes it shows. */
    /** What a server's cell says, beside the busy icon, while the server is still applying a new order. */
    public const string UPDATING = 'Updating';

    public const string NOT_READ = 'Not read yet';

    public const string CLOSEST_TOOLTIP = 'The order of TMDB or TVDB with the most episodes at the same episode number. Of orders with as many, Closest is the one Tabularr or the media manager already uses, and then one that every media server holding the series can show.';

    /**
     * @param array<int, int> $onDisk The episodes with a file, by season.
     * @param list<EpisodeOrderLine> $lines Every order of TMDB, then every order of TVDB, each
     *                                     provider's best first, with Closest marked as `best`.
     * @param bool|null $newestFits Whether the newest episode fits the order in use, null when not counted.
     * @param string $fetchFailure Why the last fetch failed, '' when it did not.
     * @param bool $declined Whether a person marked the series as not on TMDB.
     * @param list<string|OrderNamedText> $orderFailures Why orders of the series could not be fetched.
     * @param bool $orderRandomized Whether TheTVDB marks the aired order the series uses as randomized,
     *     which sends each match of that order that only its episode number proves to review, as
     *     `EpisodeMapTitle::$orderDoubted` does.
     * @param string $tmdbService The service of TMDB's lines, which parts them from TheTVDB's.
     * @param string $tmdbId The series' TMDB ID, '' when it has none.
     * @param bool $serverReadsHints Whether the media server that offers episode orders for the series reads .plexmatch files.
     * @param list<EpisodeServerShows> $servers What each media server shows of the series.
     * @param string $managedBy The media manager that names the series' files, '' for none.
     * @param string $tvdbUrl The series' page on TheTVDB, '' when it has none.
     * @param string $tvdbId The series' TheTVDB ID, '' when it has none.
     * @param string $orderSource Where the TMDB order Tabularr numbers the series by came from, in
     *                            the words the tooltip of Tabularr's icon in the Used By column puts
     *                            in parentheses, such as "matches Sonarr", "from Plex", or "your
     *                            choice", or '' when not known.
     * @param bool $canFetchOrders Whether the other orders of TMDB or TVDB were never fetched for the
     *                             series or one failed, which Fetch Other Orders asks for.
     * @param NextEpisode|null $nextEpisode The next episode a media server will not match by its number, or null.
     * @param list<string> $nextEpisodeServers The names of the media server types that show the series, which the warning names.
     * @param list<string> $withoutEpisodeNumber The paths of the series' files whose names hold no episode number, which the card lists.
     * @param list<EpisodeOrderUser> $usedBy The apps that use an order of the series, in the order of their icons.
     * @param string $hintsOrder The Plex order, such as `tmdbAiring`, whose episode numbers a `.plexmatch` Tabularr
     *                           wrote for the series gives its files, '' when Tabularr's file holds no hints.
     * @param string $plexmatchOff Why the last run of Write .plexmatch Files found no line for the series, in
     *                             the words of the run's row, while nothing it planned from changed since,
     *                             which turns the .plexmatch panel's button off, '' to leave it on.
     * @param list<int> $keptReads The connections of the media servers that hold a read of the series Set Episode
     *                             Order in Media Servers kept, whose cells ask for its count, which takes the place
     *                             of the sync's where the kept read is newer.
     * @param int $namedOtherwise The series' files Sonarr manages whose file names give other episode titles than
     *                            Sonarr's titles of the episodes it has them on, so the card warns of them.
     * @param int $toRename The series' files Rename in Sonarr covers, whose names it may change, so
     *                      the card's Sonarr panel, with Open in Sonarr, stands under the order Sonarr uses while any is left.
     * @param string $renameStop Why Rename Files to Episode Order would leave every file of the series
     *                           as it is, in the panel's words, '' where it would rename or was not planned.
     * @param int|null $renameFiles How many files Rename Files to Episode Order would rename, or null
     *                              where the card did not plan the rename.
     * @param int $tvdbByNumberAlone The series' files whose TheTVDB match waits for a person while only
     *                               the file's episode number speaks for it, which the card's line about
     *                               TVDB's random order needs, {@see randomOrderWaits()}.
     * @param list<int> $toChoose The media entries of the series' files that Sonarr does not manage and whose
     *                            match waits for a person, which the card's Choose Episodes button opens
     *                            Choose Episodes on, none where no such file waits.
     * @param int $namedInTabularr The files of a series no media manager manages whose file names give other
     *                             episode titles than the episodes Tabularr has them on, so the card's
     *                             notice counts them and Reorder Files stands beside it.
     * @param list<SeriesRun> $runs The runs that rename files of the series or write or remove its
     *                              `.plexmatch` file and have not ended.
     */
    public function __construct(
        public int $titleId,
        public string $title,
        public ?int $year,
        public string $folder,
        public string $status,
        public EpisodeOrderGroup $group,
        public array $onDisk,
        public array $lines,
        public string $serverOrder,
        public string $poster,
        public string $tmdbUrl,
        public bool $ordersFetched,
        public ?bool $newestFits = null,
        public string $fetchFailure = '',
        public bool $declined = false,
        public array $orderFailures = [],
        public bool $orderRandomized = false,
        public string $tmdbService = '',
        public string $tmdbId = '',
        public bool $serverReadsHints = false,
        public array $servers = [],
        public string $managedBy = '',
        public string $tvdbUrl = '',
        public string $tvdbId = '',
        public string $orderSource = '',
        public bool $canFetchOrders = false,
        public ?NextEpisode $nextEpisode = null,
        public array $nextEpisodeServers = [],
        public array $withoutEpisodeNumber = [],
        public array $usedBy = [],
        public string $hintsOrder = '',
        public string $plexmatchOff = '',
        public array $keptReads = [],
        public int $namedOtherwise = 0,
        public int $toRename = 0,
        public string $renameStop = '',
        public ?int $renameFiles = null,
        public int $tvdbByNumberAlone = 0,
        public array $toChoose = [],
        public int $namedInTabularr = 0,
        public array $runs = [],
    ) {}

    /**
     * The row with the runs of the series that have not ended.
     *
     * @param list<SeriesRun> $runs
     */
    public function withRuns(array $runs): self
    {
        return clone($this, ['runs' => $runs]);
    }

    /** Whether Tabularr reads a media server again after files of the series were renamed, one that gave no answer yet included. */
    public function readsRenamed(): bool
    {
        return array_any($this->servers, static fn(EpisodeServerShows $server): bool => $server->renamed() || $server->unread());
    }

    /** The row with this count of files named for other episodes than the ones Tabularr has them on. */
    public function withNamedInTabularr(int $count): self
    {
        return clone($this, ['namedInTabularr' => $count]);
    }

    /**
     * The series' files whose names hold no episode number, each with its path inside the series'
     * folder, such as `Season 01/The Lonely Pride.mkv`, which the card shows, and its whole path,
     * which the tooltip shows. A path outside the folder is shown whole.
     *
     * @return list<array{shown: string, path: string}>
     */
    public function filesWithoutEpisodeNumber(): array
    {
        $folder = rtrim($this->folder, '/') . '/';

        return array_map(static fn(string $path): array => [
            'shown' => $folder !== '/' && str_starts_with($path, $folder) ? substr($path, strlen($folder)) : $path,
            'path' => $path,
        ], $this->withoutEpisodeNumber);
    }

    /**
     * The warning of the files named for other episodes than the ones Sonarr has them under, or ''
     * when there are none. It holds only the problem: the reason is its tooltip, and Compare Episodes
     * beside it is what to do.
     */
    public function namedOtherwiseWarning(): string
    {
        $manager = $this->managedBy !== '' ? $this->managedBy : 'Sonarr';

        return match ($this->namedOtherwise) {
            0 => '',
            1 => '1 file is named for another episode than the one ' . $manager . ' has it under.',
            default => CountFormatter::format($this->namedOtherwise) . ' files are named for other episodes than the ones ' . $manager . ' has them under.',
        };
    }

    /**
     * The notice of the files of a series no media manager manages that are named for other episodes
     * than the ones Tabularr has them on, worded like the Sonarr warning, or '' when there are none.
     * Reorder Files stands beside it.
     */
    public function namedInTabularrNotice(): string
    {
        return match ($this->namedInTabularr) {
            0 => '',
            1 => '1 file is named for another episode than the one Tabularr has it on.',
            default => CountFormatter::format($this->namedInTabularr) . ' files are named for other episodes than the ones Tabularr has them on.',
        };
    }

    /** Why a file can be named for another episode than the one Tabularr has it on, the notice's tooltip. */
    public function namedInTabularrReason(): string
    {
        return 'A file name gives the title of another episode than the one Tabularr has the file on when TVDB or TMDB reordered or renamed the episodes after the file was named. Reorder Files sets each file to its right episode and renames it.';
    }

    /** Why a file is named for another episode than the one Sonarr has it under, and what fixes it, the warning's tooltip. */
    public function namedOtherwiseReason(): string
    {
        $manager = $this->managedBy !== '' ? $this->managedBy : 'Sonarr';

        return $manager . ' names a file when it imports it and never renames it on its own, so a file name is out of date after TVDB renames or reorders its episodes. Rename in ' . $manager . ' gives each file the file name ' . $manager . ' gives its episode now.';
    }

    /** The sentence under each file whose file name holds no episode number, which says what to do. */
    public static function withoutEpisodeNumberSentence(): string
    {
        return 'Its file name has no episode number. Rename it with its season and episode, such as S01E03.';
    }

    /**
     * The order Tabularr numbers the series by, the line Tabularr's icon in the Used By column stands
     * on, or null where it stands on none. Each provider's line marks the order that provider is set
     * to, so the first such line can be TMDB's while Tabularr numbers the series by TVDB's.
     */
    public function numberingLine(): ?EpisodeOrderLine
    {
        $tabularr = array_find($this->usedBy, static fn(EpisodeOrderUser $user): bool => $user->logo === EpisodeOrderUser::TABULARR);

        return $tabularr?->line === null ? null : $this->lines[$tabularr->line] ?? null;
    }

    /**
     * The sentence that warns of the next episode, where a media server will not match it by the
     * number it airs as, or ''. It names only the servers that show the series in the order
     * Tabularr uses, the order the sentence speaks of, because a server that shows the series in
     * another order numbers the episode by that order and not by this one.
     */
    public function nextEpisodeWarning(DateFormatter $dates): string
    {
        if ($this->nextEpisode === null) {
            return '';
        }
        $tabularr = array_find($this->usedBy, static fn(EpisodeOrderUser $user): bool => $user->logo === EpisodeOrderUser::TABULARR);
        $inThisOrder = [];
        foreach ($this->usedBy as $user) {
            if ($user->kind !== '' && $tabularr?->line !== null && $user->line === $tabularr->line) {
                $inThisOrder[$user->typeLabel] = true;
            }
        }

        return NextEpisodeText::sentence($this->nextEpisode, $dates, array_values(array_filter($this->nextEpisodeServers, static fn(string $type): bool => isset($inThisOrder[$type]))));
    }

    /**
     * Whether files of TVDB's order wait for a person because TVDB marks that order as randomized:
     * the mark is set and some file's TheTVDB match rests on its episode number alone. A file that a
     * name or a date proves is sure on that order too, so the mark alone makes nobody wait.
     */
    public function randomOrderWaits(): bool
    {
        return $this->orderRandomized && $this->tvdbByNumberAlone > 0;
    }

    /**
     * The sentence of the Order tab that names where a person chooses the episodes of the files
     * Sonarr does not manage whose episode Tabularr is not sure of: the Choose Episodes button on the
     * series' card under Episode Matching, because the tab's table opens no dialog.
     */
    public const string WHERE_TO_CHOOSE_ON_THE_CARD = 'The ' . NameMark::OPEN . 'Choose Episodes' . NameMark::CLOSE . ' button on the series\' card under Episode Matching opens those files.';

    /**
     * The line of the Order tab that says why Tabularr is not sure of TVDB's episodes of some of the
     * series' files, and where a person chooses them, or ''.
     */
    public function orderDoubt(): string
    {
        return $this->randomOrderWaits()
            ? self::joinedSentences('TVDB marks the episode order of this series as randomized, so Tabularr is not sure of the episode of ' . $this->unmanagedFile() . ' in TVDB\'s orders when only its episode number matches.', $this->toChoose !== [] ? self::WHERE_TO_CHOOSE_ON_THE_CARD : '')
            : '';
    }

    /**
     * What a sentence about a file Tabularr is not sure of calls it: a file the series' media manager
     * does not manage, such as "a file Sonarr does not manage", because a file Sonarr manages is on
     * the episode Sonarr has it on, or "a file" for a series no media manager names.
     */
    private function unmanagedFile(): string
    {
        return $this->managedBy === '' ? 'a file' : 'a file ' . $this->managedBy . ' does not manage';
    }

    private static function joinedSentences(string ...$sentences): string
    {
        return implode(' ', array_filter($sentences, static fn(string $sentence): bool => $sentence !== ''));
    }

    /** Closest, the order of TMDB or TVDB that {@see closestOf()} chose, or null when none is counted. */
    public function best(): ?EpisodeOrderLine
    {
        return array_find($this->lines, static fn(EpisodeOrderLine $line): bool => $line->best);
    }

    /**
     * The line of Closest among the counted orders of both providers, or null when none is
     * counted. The order with the most files at their own episode number wins, and among orders
     * with as many it is first one that Tabularr or the media manager already uses, then one that
     * every media server holding the series can show, then the one with the fewest files to
     * review or without a match, and then the aired order before an alternate and DVD, and
     * TMDB's before TVDB's. A Plex server can show an order it lists for the series, so Plex
     * decides only for a series a Plex server holds. A Jellyfin or Emby server can show an aired,
     * DVD, or absolute order of the provider it reads the series' episodes from, because its
     * display order names only a kind of order.
     *
     * @param list<EpisodeOrderLine> $lines TMDB's orders first, as the card lists them.
     * @param list<EpisodeOrderUser> $users The apps that use an order of the series, whose `line` is an index of `$lines`.
     */
    public static function closestOf(array $lines, array $users): ?int
    {
        $used = [];
        $servers = [];
        foreach ($users as $user) {
            if ($user->kind !== '') {
                $servers[] = $user;
            } elseif ($user->state === '' && $user->line !== null) {
                $used[$user->line] = true;
            }
        }
        $closest = null;
        $closestRank = null;
        foreach ($lines as $index => $line) {
            if ($line->score === null) {
                continue;
            }
            $rank = [
                -$line->score->same,
                isset($used[$index]) ? 0 : 1,
                array_all($servers, static fn(EpisodeOrderUser $server): bool => self::canShow($server, $index, $line)) ? 0 : 1,
                $line->score->review + $line->score->missing,
                match (explode(':', $line->value, 2)[0]) {
                    'aired'     => 0,
                    'alternate' => 1,
                    'dvd'       => 2,
                    default     => 3,
                },
                $index,
            ];
            if ($closestRank === null || $rank < $closestRank) {
                [$closest, $closestRank] = [$index, $rank];
            }
        }

        return $closest;
    }

    /**
     * Whether a media server can show the series in the order on line `$index`: one its list of
     * orders names, or, on a Jellyfin or Emby server whose list no sync stored yet, an aired, DVD, or
     * absolute order of the provider it reads the series from.
     */
    private static function canShow(EpisodeOrderUser $server, int $index, EpisodeOrderLine $line): bool
    {
        if ($server->kind === EpisodeOrderUser::SHOW_ORDER || $server->listsRead) {
            return in_array($index, $server->lists, true);
        }

        return in_array($line->value, ['aired:', 'dvd:', 'absolute:'], true) && ($server->readsFrom === '' || $server->readsFrom === $line->provider);
    }

    /**
     * The line over the title, the term of the series' group, such as Wrong Order, which the
     * legend of Episode Matching defines.
     */
    public function label(): string
    {
        return $this->group->label();
    }

    /**
     * What the term of the group leaves unsaid about this series, as the first of its facts, such
     * as the order that matches every file or that the next scan fetches its other orders, or ''.
     */
    public function detail(): string
    {
        return (string) $this->detailText();
    }

    /** {@see detail()}, with the name of the order it names kept apart for the view. */
    public function detailText(): OrderNamedText
    {
        $best = $this->counted();
        $fitting = $best === null ? null : $this->fitting($best);

        return OrderNamedText::of(match (true) {
            $this->group === EpisodeOrderGroup::Hidden, $this->group === EpisodeOrderGroup::NotMatched => '',
            $this->group === EpisodeOrderGroup::NotOnTmdb => $this->declined ? 'You marked it as not on TMDB' : '',
            $this->group === EpisodeOrderGroup::NotFetched => $this->fetchFailure !== '' ? 'The last fetch of its episodes failed' : '',
            $best?->score === null => 'Not counted yet',
            $best->total() === 0 => 'Only specials on disk',
            $this->group === EpisodeOrderGroup::Switch => $fitting === null || !$fitting->fitsEvery() ? '' : OrderNamedText::of(OrderNamedText::name($fitting->name()), ' matches every episode'),
            $this->group !== EpisodeOrderGroup::Needs => '',
            !$this->ordersFetched => 'The next scan fetches the other episode orders',
            $best->waitsForAPerson() => OrderNamedText::of(OrderNamedText::name($best->name()), ' matches every episode once ' . (self::toCheck($best) === 1 ? 'one episode is checked' : CountFormatter::format(self::toCheck($best)) . ' episodes are checked')),
            default => '',
        });
    }

    /** The files of an order still to check, by its own count or, where that is stored without them, by its provider's. */
    private static function toCheck(EpisodeOrderLine $line): int
    {
        return max($line->score?->toReview() ?? 0, $line->seriesToReview);
    }

    /** Whether {@see detailText()} names the order that matches every file, which a card's season table shows. */
    private function detailNamesFit(): bool
    {
        $best = $this->counted();

        return $best?->score !== null && $best->total() > 0 && match ($this->group) {
            EpisodeOrderGroup::Switch => $this->fitting($best)?->fitsEvery() === true,
            EpisodeOrderGroup::Needs => $this->ordersFetched && $best->waitsForAPerson(),
            default => false,
        };
    }

    /**
     * The line over the Order tab's season table, which names the group the series is listed in
     * on Episode Matching with the area, such as "Episode: No Match (Wrong Order)", because the tab
     * is outside the Matches list.
     */
    public function standing(): string
    {
        return MatchesViewName::group($this->group);
    }

    /**
     * The No Match page the Order tab's one button opens, with the series found by its TMDB ID,
     * else its TheTVDB ID: Episode: No Match on the series' half while the order Tabularr numbers
     * it by does not have every file, else Media Server: No Match on the half that lists it while a
     * media server shows one of its files as the wrong episode. A series with neither ID is named by
     * its title id, which Media Server: No Match reads. Null where the series needs nothing there.
     *
     * @param EpisodeOrderGroup|null $serverHalf The half of Media Server: No Match that lists the series, or null while no media server shows a file of it wrong.
     * @return array{label: string, url: string, tooltip: string}|null
     */
    public function matchesPlace(?EpisodeOrderGroup $serverHalf): ?array
    {
        $search = match (true) {
            $this->tmdbId !== '' => 'tmdb-' . $this->tmdbId,
            $this->tvdbId !== '' => 'tvdb-' . $this->tvdbId,
            default => '',
        };
        $found = $this->tmdbId !== '' ? 'its TMDB ID' : 'its TVDB ID';
        if ($this->group->offersWays() && $search !== '') {
            $name = MatchesViewName::noMatch(MatchesArea::Episodes);

            return [
                'label'   => 'Open ' . $name,
                'url'     => (new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: $this->group->value, search: $search))->url(),
                'tooltip' => 'Opens ' . $name . NameMark::fromStars(' on the *Metadata Matches* page, with this series found by ') . $found . ', where you choose its episode order',
            ];
        }
        if ($serverHalf === null) {
            return null;
        }
        $name = MatchesViewName::noMatch(MatchesArea::Servers);

        return [
            'label'   => 'Open ' . $name,
            'url'     => ($search === ''
                ? new ReviewMatchesQuery(ReviewMatchesQuery::WRONG, group: $serverHalf->value, titleId: $this->titleId)
                : new ReviewMatchesQuery(ReviewMatchesQuery::WRONG, group: $serverHalf->value, search: $search))->url(),
            'tooltip' => 'Opens ' . $name . NameMark::fromStars(' on the *Metadata Matches* page, with this series') . ($search === '' ? '' : ' found by ' . $found) . ', where you find the order each media server should show it in',
        ];
    }

    /**
     * What the media servers show that the season table has no cell for: each server that shows one
     * of the series' files as the wrong episode or as none, where the order it uses has no row or its
     * column is not drawn, in the words of that server's panel, such as "Plex shows 1 file as the
     * wrong episode", with the key of the server's connection and the name of its type, which the
     * card's line opens the dialog of the files that server shows wrong with. A server Tabularr reads no order of has
     * no key, and its line opens nothing. A server whose only wrong files are specials says so in a
     * sentence of its own, which opens nothing either, because no order puts a special right, and Fix Match
     * or Identify, which that sentence names, has no place in the table.
     *
     * A server still applying the order Set Episode Order set says so and when Tabularr reads the
     * series again, with no count, and its line opens the dialog, which says the same. So does a server
     * that has not listed renamed files of the series yet, or that gave no answer when Tabularr read it
     * for them, whose dialog reads the server itself.
     *
     * @return list<array{text: string, connection: string, type: string, noCount?: bool, renamed?: bool}>
     */
    public function wrongOnServers(): array
    {
        $celled = $this->celledServers();
        $lines = [];
        foreach ($this->servers as $shows) {
            $specials = $shows->wrongSpecialsAlone();
            $server = array_find($this->usedBy, static fn(EpisodeOrderUser $user): bool => $user->kind !== '' && $user->connectionId === $shows->connectionId);
            if ($shows->countsNothing()) {
                // Such a server has no count to give, and a cell of its own says so.
                if (!isset($celled[$shows->connectionId])) {
                    $lines[] = ['text' => $shows->noCountSentence(), 'connection' => $server->connectionKey ?? '', 'type' => $shows->typeLabel !== '' ? $shows->typeLabel : ($server->typeLabel ?? ''), 'noCount' => true, 'renamed' => $shows->renamed() || $shows->unread()];
                }
                continue;
            }
            if (($shows->allCorrect() || isset($celled[$shows->connectionId])) && !$specials) {
                continue;
            }
            $lines[] = [
                'text'       => $shows->name . ' ' . ($specials ? $shows->specialsSentence() : $shows->sentence()),
                'connection' => $specials ? '' : $server->connectionKey ?? '',
                'type'       => $shows->typeLabel !== '' ? $shows->typeLabel : ($server->typeLabel ?? ''),
            ];
        }

        return $lines;
    }

    /**
     * The facts under the series' folder: its status and how many seasons and episodes it has on
     * disk. Which order Plex shows it in and which one Tabularr uses are in the season table, in
     * its Used By column, so the facts leave them out.
     *
     * @return list<string>
     */
    public function facts(): array
    {
        return array_map(strval(...), $this->factTexts());
    }

    /**
     * {@see facts()}, each with the name of an order it names kept apart for the view. Without
     * `$withFit` they leave out the order that matches every file, which an Episode Matching card's
     * season table shows by its count and its Closest tag.
     *
     * @return list<OrderNamedText>
     */
    public function factTexts(bool $withFit = true): array
    {
        $seasons = count(array_filter(array_keys($this->onDisk), static fn(int $season): bool => $season >= 1));
        $episodes = array_sum($this->onDisk);

        return array_values(array_filter([
            $withFit || !$this->detailNamesFit() ? $this->detailText() : OrderNamedText::of(''),
            OrderNamedText::of(ucfirst($this->status)),
            OrderNamedText::of(CountFormatter::withNoun($seasons, 'season', 'seasons') . ', ' . CountFormatter::withNoun($episodes, 'episode', 'episodes')),
        ], static fn(OrderNamedText $fact): bool => (string) $fact !== ''));
    }

    /**
     * The line that says why the fetch failed, or why some of the series' orders could not be
     * fetched, on a card in every view, because every series holds every order its providers offer,
     * or ''. What Plex cannot do with an order is said by the panels of a card open on it.
     */
    public function note(): string
    {
        return (string) $this->noteText();
    }

    /** {@see note()}, with the name of each order it names kept apart for the view. */
    public function noteText(): OrderNamedText
    {
        if ($this->group === EpisodeOrderGroup::NotFetched) {
            return OrderNamedText::of($this->fetchFailure);
        }
        return OrderNamedText::joined(...$this->orderFailures);
    }

    /** The name of a season over its column: Specials for season 0, else its number. */
    public static function seasonName(int $season): string
    {
        return $season === 0 ? 'Specials' : (string) $season;
    }

    /**
     * Whether an app is being moved to an order of the series: Tabularr while it fetches the
     * episodes in the order a person set or took back, or a media server while Tabularr sets its
     * order, so the Order tab draws itself again when a task ends.
     */
    public function waits(): bool
    {
        return array_any($this->usedBy, static fn(EpisodeOrderUser $user): bool => $user->state === EpisodeOrderUser::WAITING);
    }

    /**
     * Every season of the series in a column of its own, specials first as season 0, and the
     * episodes each row lists in each season: On Disk, then each TMDB order, then each of TVDB's.
     * Each row carries the keys the comparison picker names it by, `disk`, `tmdb` for TMDB Aired,
     * `best` for the closest TMDB order, which the picker names Closest TMDB Order, and `tvdb` for
     * TVDB Aired, or for TVDB's one line while it holds no aired order, so the page marks the
     * seasons that differ without asking the server. `best` on a row says it is Closest, which can
     * be an order of either provider. An order Plex can set for the series carries the order Set
     * Episode Order in Plex opens with, so a click on its name chooses it there, and every other
     * row carries ''.
     *
     * On Disk's `fit` says how many files on disk the orders' counts are out of, `3 files`, or ''
     * while no order is counted. Each order row, TheTVDB's included, also says how many files it
     * holds at their own numbers as `fit`, `3 of 3`, or '' while its counts are not stored, whether
     * that is every file as `fits`, and whether Plex offers it as `inPlex`: Offered, Not
     * offered, After a refresh, or '' where no Plex offers orders for the series. One of TVDB's
     * orders that Plex lists says {@see EpisodeOrderLine::NOT_UPDATED} instead of Offered,
     * because Plex still offers it but gets no new data from TVDB. On the row of the order Plex shows,
     * the view puts that word under the server's cell, but not while the cell says Updating, so a
     * change Plex is still applying never reads as one that stalled.
     * `plexColumn` says whether a Plex server shows the series, so the In Plex column stands for a series
     * whose only orders are TheTVDB's as well.
     * `displayServers` names each Jellyfin and Emby server that holds the series, each a column of
     * its own headed by its type, such as In Jellyfin, with its header's `tip`, and each row says in
     * `inDisplay`, in the same order, whether that server offers the row's order: Offered for one
     * Tabularr can set it to, Not offered, or '' while no sync stored the orders it offers. Where
     * more than one Plex server holds the series, each of them leads `displayServers` with a column
     * headed by its name, whose cells say whether it lists the order, Not updated for one of TVDB's,
     * and In Plex is not drawn, because two Plex servers can list different orders.
     * Each media server says what it shows of the series in its own column, on the row of the order
     * it uses, in place of whether it offers that order: Plex in `plexShows`, and each Jellyfin and
     * Emby server in `displayShows`, in the order of `displayServers`, each null on every other row.
     * Such a cell lists its values one to a line, through {@see serverCell()}.
     * `usedBy` lists the apps that use the row's order, in the order of {@see $usedBy}, Tabularr,
     * then the media manager, then the media servers, with no place kept for an app that uses
     * another order, and `elsewhere` lists the apps whose order has no row.
     * `service` and `value` name the order for a click on its name and Compare Episodes, `inUse`
     * says Tabularr follows it, and `tvdb` marks each of TVDB's rows. `label` is the order's whole name, such as "TMDB Aired", and `provider` and
     * `own` are its two parts, "TMDB" and "Aired", which a card's table shows apart so a long name
     * in a right-to-left script is cut at its own end.
     *
     * @return array{seasons: list<int>, rows: list<array{label: string, provider: string, own: string, keys: list<string>, best: bool, cells: list<int>, fit: string, fits: bool, inPlex: string, plexNow: string, inDisplay: list<string>, plexShows: array{values: list<string>, connection: string, type: string, wrong: bool, kept?: bool, applying?: bool, tip?: string}|null, displayShows: list<array{values: list<string>, connection: string, type: string, wrong: bool, kept?: bool, applying?: bool, tip?: string}|null>, usedBy: list<EpisodeOrderUser>, tvdb: bool, inUse: bool, service: string, value: string}>, elsewhere: list<EpisodeOrderUser>, plexColumn: bool, displayServers: list<array{label: string, name: string, tip: string}>}
     */
    public function seasonTable(): array
    {
        $seasons = array_keys($this->onDisk);
        foreach ($this->lines as $line) {
            array_push($seasons, ...array_keys($line->seasons));
        }
        $seasons = array_values(array_unique($seasons));
        sort($seasons);
        $usedBy = fn(?int $index): array => $index === null ? [] : array_values(array_filter($this->usedBy, static fn(EpisodeOrderUser $user): bool => $user->line === $index));
        $display = array_values(array_filter($this->usedBy, static fn(EpisodeOrderUser $user): bool => $user->kind === EpisodeOrderUser::DISPLAY_ORDER));
        // Two Plex servers can list different orders, so with more than one each has a column of its own, before Jellyfin's and Emby's, and no In Plex column speaks for the first alone.
        $apart = $this->plexApart();
        $columned = $apart ? [...array_values(array_filter($this->usedBy, static fn(EpisodeOrderUser $user): bool => $user->kind === EpisodeOrderUser::SHOW_ORDER)), ...$display] : $display;
        $celled = $this->celledServers();
        $rows = [['label' => 'On Disk', 'provider' => '', 'own' => 'On Disk', 'keys' => ['disk'], 'best' => false, 'cells' => self::cells($this->onDisk, $seasons), 'fit' => '', 'fits' => false, 'inPlex' => '', 'plexNow' => '', 'inDisplay' => array_fill(0, count($columned), ''), 'plexShows' => null, 'displayShows' => array_fill(0, count($columned), null), 'usedBy' => $usedBy(null), 'tvdb' => false, 'inUse' => false, 'service' => '', 'value' => '']];
        $tvdbPick = array_find($this->tvdbLines(), static fn(EpisodeOrderLine $line): bool => $line->value === self::TMDB_AIRED) ?? $this->tvdbLine();
        $tmdbBest = $this->best() === null ? null
            : array_find($this->tmdbLines(), static fn(EpisodeOrderLine $line): bool => $line->best)
                ?? array_find($this->tmdbLines(), static fn(EpisodeOrderLine $line): bool => $line->score !== null);
        foreach ($this->lines as $index => $line) {
            $tvdb = $this->isTvdb($line);
            $keys = [];
            if ($line === $tvdbPick) {
                $keys[] = 'tvdb';
            }
            if (!$tvdb && $line->value === self::TMDB_AIRED) {
                $keys[] = 'tmdb';
            }
            if ($line === $tmdbBest) {
                $keys[] = 'best';
            }
            $fitting = $line->score?->fitting() ?? 0;
            $rows[] = [
                'label'   => $line->name(),
                'provider' => $line->provider,
                'own'     => $line->label,
                'keys'    => $keys,
                'best'    => $line->best,
                'cells'   => self::cells($line->seasons, $seasons),
                'fit'     => $line->score === null ? '' : CountFormatter::format($fitting) . ' of ' . CountFormatter::format($line->total()),
                'fits'    => $line->total() > 0 && $fitting === $line->total(),
                'inPlex'  => match (true) {
                    $this->serverOrder === '' || $apart                   => '',
                    $tvdb && $line->offered === EpisodeOrderLine::OFFERED  => EpisodeOrderLine::NOT_UPDATED,
                    default                                                => self::offeredWords($line->offered),
                },
                'plexNow' => $this->serverOrder === '' ? '' : $line->inPlexNow,
                'inDisplay' => array_map(static fn(EpisodeOrderUser $server): string => match (true) {
                    !$server->listsRead                      => '',
                    in_array($index, $server->lists, true)   => $tvdb && $server->kind === EpisodeOrderUser::SHOW_ORDER ? EpisodeOrderLine::NOT_UPDATED : 'Offered',
                    default                                  => 'Not offered',
                }, $columned),
                'plexShows' => $apart || ($plex = array_find($celled, static fn(EpisodeOrderUser $server): bool => $server->kind === EpisodeOrderUser::SHOW_ORDER && $server->line === $index)) === null ? null : $this->serverCell($plex),
                'displayShows' => array_map(fn(EpisodeOrderUser $server): ?array => isset($celled[$server->connectionId]) && $server->line === $index ? $this->serverCell($server) : null, $columned),
                'usedBy'  => $usedBy($index),
                'tvdb'    => $tvdb,
                'inUse'   => $line->inUse,
                'service' => $line->service,
                'value'   => $line->value,
            ];
        }
        // On Disk's cell under Matches on Disk says how many episodes on disk the counts below it
        // are out of, which every order counts against the same episodes, so TVDB's counts answer
        // while no TMDB order is counted. It counts episodes and not files, because a second copy
        // of an episode is not counted and a file of two episodes counts twice.
        $counted = array_find($this->lines, static fn(EpisodeOrderLine $line): bool => $line->best && $line->score !== null)
            ?? array_find($this->tmdbLines(), static fn(EpisodeOrderLine $line): bool => $line->score !== null)
            ?? array_find($this->lines, static fn(EpisodeOrderLine $line): bool => $line->score !== null);
        $rows[0]['fit'] = $counted === null ? '' : CountFormatter::withNoun($counted->total(), 'episode', 'episodes');

        return [
            'seasons'        => $seasons,
            'rows'           => $rows,
            'elsewhere'      => array_values(array_filter($this->usedBy, static fn(EpisodeOrderUser $user): bool => $user->line === null)),
            'plexColumn'     => $this->serverOrder !== '' && !$apart,
            'displayServers' => array_map(static fn(EpisodeOrderUser $server): array => $server->kind === EpisodeOrderUser::SHOW_ORDER
                ? ['label' => 'In ' . $server->name, 'name' => $server->name, 'tip' => 'Whether ' . $server->name . ' lists each order for this series']
                : ['label' => match ($server->typeLabel) {
                    'Jellyfin' => 'In Jellyfin',
                    'Emby'     => 'In Emby',
                    default    => 'In ' . $server->name,
                }, 'name' => $server->name, 'tip' => 'Whether ' . $server->name . ' offers each order under Display order'], $columned),
        ];
    }

    /**
     * Whether more than one Plex server holds the series, so each has a column of its own in the
     * season table and a cell on the row of the order it shows, rather than one In Plex column.
     */
    private function plexApart(): bool
    {
        return $this->serverOrder !== '' && count(array_filter($this->usedBy, static fn(EpisodeOrderUser $user): bool => $user->kind === EpisodeOrderUser::SHOW_ORDER)) > 1;
    }

    /**
     * The media servers that say what they show in a column of the season table, by connection: the
     * first Plex server on each row while the In Plex column stands, and each Jellyfin or Emby server
     * whose offered orders a sync stored, which its own column needs, both only where the order the
     * server uses has a row. Every other server keeps its line in the card's note, through
     * {@see wrongOnServers()}.
     *
     * @return array<int, EpisodeOrderUser>
     */
    private function celledServers(): array
    {
        $celled = [];
        foreach ($this->usedBy as $server) {
            if ($server->line === null || !isset($this->lines[$server->line])) {
                continue;
            }
            $plex = $server->kind === EpisodeOrderUser::SHOW_ORDER && $this->serverOrder !== ''
                && ($this->plexApart() || !array_any($celled, static fn(EpisodeOrderUser $other): bool => $other->kind === EpisodeOrderUser::SHOW_ORDER && $other->line === $server->line));
            if ($plex || ($server->kind === EpisodeOrderUser::DISPLAY_ORDER && $server->listsRead)) {
                $celled[$server->connectionId] = $server;
            }
        }

        return $celled;
    }

    /**
     * What a media server's cell on the row of its order says: how many files it shows as the wrong
     * episode and how many as none, each a value of its own, such as "20 wrong" and "1 missing", which
     * the view puts on lines of their own, with the key
     * of the server's connection and its type, which the cell opens the dialog of the files that server shows wrong
     * with. A server whose only wrong files are specials says how many, which opens nothing, because no
     * order puts a special right. A server that shows every file right says All correct, and one Tabularr
     * holds no read of says Not read yet. Each value holds non-breaking spaces, so a number never
     * stands apart from its word and no value wraps inside itself, except that the specials' value
     * wraps before "wrong", because "1 special wrong" is wider than the column and would otherwise
     * break inside a word. A server that holds a read of the series Set Episode Order kept says
     * `kept`, and its cell asks for the count of that read as the card is drawn, which takes the
     * place of the count a sync stored, or of Not read yet where no sync did, where it is newer.
     *
     * @return array{values: list<string>, connection: string, type: string, wrong: bool, kept?: bool, applying?: bool, unread?: bool, renamed?: bool, tip?: string}
     */
    private function serverCell(EpisodeOrderUser $server): array
    {
        $shows = array_find($this->servers, static fn(EpisodeServerShows $one): bool => $one->connectionId === $server->connectionId);
        $cell = self::shownCell($shows, $server->connectionKey, $server->typeLabel);

        // The cell shows the sync's count until the kept read's arrives, which takes its place only where the kept read is newer.
        return in_array($server->connectionId, $this->keptReads, true) && $server->connectionKey !== '' ? ['connection' => $server->connectionKey, 'kept' => true] + $cell : $cell;
    }

    /**
     * The cell of a media server on the row of the order it shows the series in, from what it shows
     * of the series' files: how many it shows as the wrong episode, how many it has not matched to an
     * episode, how many are missing because it holds no episode of them, and how many it shows as an episode
     * Tabularr cannot tell, each on a line of its own. All correct stands only where it shows every
     * file right, and Not read yet where Tabularr holds no read of the series there. While the
     * server is still applying the order Set Episode Order set, the cell shows the busy icon and
     * Updating in place of any count, its tooltip says that the server is still applying the order and
     * when Tabularr reads the series again, and it opens the dialog, which says the same. The cell
     * looks the same while renamed files of the series are not found on the server yet, and its
     * tooltip says that, while the dialog reads the server and says what it finds. Where the server gave
     * no answer when Tabularr read it for those files, the cell says Not read yet with no busy icon, its
     * tooltip says so and when Tabularr tries again, and it opens the same dialog.
     *
     * @return array{values: list<string>, connection: string, type: string, wrong: bool, applying?: bool, unread?: bool, renamed?: bool, tip?: string}
     */
    public static function shownCell(?EpisodeServerShows $shows, string $connectionKey, string $typeLabel): array
    {
        $plain = static fn(string $value): array => ['values' => [str_replace(' ', self::NBSP, $value)], 'connection' => '', 'type' => '', 'wrong' => false];
        if ($shows === null) {
            return $plain(self::NOT_READ);
        }
        if ($shows->countsNothing()) {
            // The counts are of a read before the change, so the cell shows the busy icon and Updating in place of them, or Not read yet where the server gave no answer, its tooltip says why and until when, and it opens the dialog.
            $unread = $shows->unread();

            return ['values' => [$unread ? str_replace(' ', self::NBSP, self::NOT_READ) : self::UPDATING], 'connection' => $connectionKey, 'type' => $shows->typeLabel !== '' ? $shows->typeLabel : $typeLabel, 'wrong' => false, 'applying' => !$unread, 'unread' => $unread, 'renamed' => $unread || $shows->renamed(), 'tip' => $shows->noCountSentence() . '.'];
        }
        if ($shows->wrongSpecialsAlone()) {
            // The column is narrow, so "wrong" goes to a line of its own rather than break a word.
            return ['values' => [CountFormatter::format($shows->specials) . self::NBSP . CountFormatter::noun($shows->specials, 'special', 'specials') . ' wrong'], 'connection' => '', 'type' => '', 'wrong' => false];
        }
        if ($shows->allCorrect()) {
            return $plain(self::ALL_CORRECT);
        }

        return ['values' => $shows->problemValues(), 'connection' => $connectionKey, 'type' => $shows->typeLabel !== '' ? $shows->typeLabel : $typeLabel, 'wrong' => true];
    }

    /**
     * What the In Plex column says of a TMDB order: whether Plex offers it for the series. Which
     * order Plex shows the series in is the Plex icon's in the Used By column.
     */
    private static function offeredWords(string $offered): string
    {
        return match ($offered) {
            EpisodeOrderLine::OFFERED         => 'Offered',
            EpisodeOrderLine::NOT_OFFERED     => 'Not offered',
            EpisodeOrderLine::OFFERED_UNKNOWN => 'After a refresh',
            default                           => '',
        };
    }

    /** Whether the line is one of TVDB's orders rather than TMDB's. */
    public function isTvdb(EpisodeOrderLine $line): bool
    {
        return $this->tmdbService !== '' && $line->service !== $this->tmdbService;
    }

    /**
     * The TVDB line of the order TVDB's title row holds, which the card marks as in use, else
     * TVDB's first line, or null when the series has none. Every one of TVDB's orders is a line of
     * its own, which {@see isTvdb()} tells apart.
     */
    public function tvdbLine(): ?EpisodeOrderLine
    {
        $lines = $this->tvdbLines();

        return array_find($lines, static fn(EpisodeOrderLine $line): bool => $line->inUse) ?? $lines[0] ?? null;
    }

    /**
     * TVDB's orders of the series, the best first.
     *
     * @return list<EpisodeOrderLine>
     */
    public function tvdbLines(): array
    {
        return array_values(array_filter($this->lines, $this->isTvdb(...)));
    }

    /**
     * TMDB's orders of the series, the best first.
     *
     * @return list<EpisodeOrderLine>
     */
    public function tmdbLines(): array
    {
        return array_values(array_filter($this->lines, fn(EpisodeOrderLine $line): bool => !$this->isTvdb($line)));
    }

    /** Whether a media server that reads .plexmatch files shows the series, which only Plex does. */
    public function plexShows(): bool
    {
        return $this->serverReadsHints || array_any($this->servers, static fn(EpisodeServerShows $server): bool => $server->readsHints);
    }

    /** The Episode Groups section of the series' edit page on TMDB, or '' when the series has no TMDB ID. */
    public function episodeGroupsUrl(): string
    {
        return $this->tmdbId === '' ? '' : 'https://www.themoviedb.org/tv/' . rawurlencode($this->tmdbId) . '/edit?active_nav_item=episode_groups';
    }

    /**
     * The line of the order a card was opened on, named as `service|value` the way a click on the
     * order's name sends it, or null for a card opened on none or an order the series no longer has.
     */
    public function lineOf(string $cardOrder): ?int
    {
        if ($cardOrder === '') {
            return null;
        }
        [$service, $value] = [...explode('|', $cardOrder, 2), ''];

        return array_find_key($this->lines, static fn(EpisodeOrderLine $line): bool => $line->service === $service && $line->value === $value);
    }

    /** The `service|value` a click on the name of the order on line `$index` sends. */
    public function cardOrderOf(int $index): string
    {
        $line = $this->lines[$index] ?? null;

        return $line === null ? '' : $line->service . '|' . $line->value;
    }

    /**
     * The same row with what each media server shows replaced by the count of the read Set Episode
     * Order kept, where one was counted, so the card's cells and panels read that one count, and no
     * cell asks for it again.
     *
     * @param array<int, EpisodeServerShows> $kept By connection.
     */
    public function withKeptShows(array $kept): self
    {
        // A server still applying a new order stays so whichever read counts it.
        foreach ($this->servers as $shows) {
            if ($shows->applying() && isset($kept[$shows->connectionId])) {
                $kept[$shows->connectionId] = $kept[$shows->connectionId]->withApplying($shows->applyingAt);
            }
            // A read the dialog made since the rename counts, unless it found files of the series missing on the server still.
            if ($shows->renamed() && isset($kept[$shows->connectionId]) && $kept[$shows->connectionId]->notHeld > 0) {
                $kept[$shows->connectionId] = $kept[$shows->connectionId]->withRenamed($shows->renamedAt);
            }
        }
        $servers = array_values(array_filter($this->servers, static fn(EpisodeServerShows $shows): bool => !isset($kept[$shows->connectionId])));

        return clone($this, ['servers' => [...$servers, ...array_values($kept)], 'keptReads' => []]);
    }

    /**
     * The same row with what a run of Rename Files to Episode Order would do with the series: why it
     * would leave every file as it is, '' where it would rename, and how many files it would rename.
     */
    public function withRename(string $stop, int $files): self
    {
        return clone($this, ['renameStop' => $stop, 'renameFiles' => $files]);
    }

    /**
     * The panels of the order on line `$card`, one for each place it has to reach.
     *
     * @return list<EpisodeOrderReach>
     */
    public function reaches(int $card, DateFormatter $dates): array
    {
        return EpisodeOrderReaches::of($this, $card, $dates);
    }

    /** Whether the order `$cardOrder` names is the one in use that a panel's button acts for, see {@see EpisodeOrderReaches::isInUseFor()}. */
    public function isInUseFor(EpisodeOrderPanelAction $action, string $cardOrder): bool
    {
        $card = $this->lineOf($cardOrder);

        return $card !== null && EpisodeOrderReaches::isInUseFor($this, $action, $card);
    }

    /**
     * What the card's info callout says of the series that its season table cannot show: that TVDB
     * lists the series in a random order while files of that order wait for it, then what keeps the
     * closest order from fitting, each kind of episode counted apart, or the episodes to review in
     * the order that has every other episode at its number, so every form of it counts episodes. An
     * order that has every episode at its number gets no sentence, because the table shows its count,
     * its Closest tag, and the icon of each app that uses it, and what each media server shows is in
     * that server's column, through {@see seasonTable()}. '' when nothing is left to say.
     */
    public function reason(): OrderNamedText
    {
        $random = $this->randomOrderWaits() ? 'TVDB lists this series in a random order, so Tabularr is not sure of the episode of ' . $this->unmanagedFile() . ' in TVDB\'s orders when only its episode number matches.' : '';
        $best = $this->counted();
        if ($best?->score === null || $best->total() === 0) {
            return OrderNamedText::of($random);
        }

        return OrderNamedText::joined($random, $this->orderReason($best, $best->score));
    }

    /**
     * Whether the card's note, {@see reason()}, already says that files of this order wait for a
     * person: the note says that TVDB lists the series in a random order, {@see randomOrderWaits()},
     * and the order is TVDB's, or the note counts the files to review in this order. The panels
     * under the table then say Not known and nothing more, because a panel never repeats what the
     * note above the table says.
     */
    public function noteSaysFilesWait(EpisodeOrderLine $line): bool
    {
        if ($this->randomOrderWaits() && $this->isTvdb($line)) {
            return true;
        }
        $best = $this->counted();
        if ($best?->score === null || $best->total() === 0) {
            return false;
        }
        $named = $this->fitting($best) ?? $best;

        return $named->service === $line->service && $named->value === $line->value && ($named->score?->toReview() ?? 0) > 0;
    }

    /** {@see reason()} past the random order, for the closest counted order. */
    private function orderReason(EpisodeOrderLine $best, EpisodeOrderScore $score): OrderNamedText
    {
        $fitting = $this->fitting($best);
        if ($fitting === null) {
            $kinds = array_values(array_filter([
                [$score->other, 'is at another number', 'are at another number'],
                [$score->toReview(), 'is to review', 'are to review'],
                [$score->missing, 'is not in this order', 'are not in this order'],
            ], static fn(array $kind): bool => $kind[0] > 0));
            $parts = array_map(static fn(array $kind, int $index): string => ($index === 0 ? CountFormatter::withNoun($kind[0], 'episode', 'episodes') : CountFormatter::format($kind[0])) . ' ' . CountFormatter::noun($kind[0], $kind[1], $kind[2]), $kinds, array_keys($kinds));

            return OrderNamedText::of('No order has every episode at the same episode number. In the closest, ', OrderNamedText::name($best->name()), ', ' . ListWords::joined($parts) . '.');
        }
        $review = $fitting->score?->toReview() ?? 0;
        if ($review > 0) {
            return $review === $fitting->total()
                ? OrderNamedText::of(($review === 1 ? 'The one episode is' : 'All ' . CountFormatter::format($review) . ' episodes are') . ' to review in ', OrderNamedText::name($fitting->name()), '.')
                : OrderNamedText::of(CountFormatter::withNoun($review, 'episode is', 'episodes are') . ' to review in ', OrderNamedText::name($fitting->name()), ', which has every other episode at its number.');
        }

        return OrderNamedText::of('');
    }

    /**
     * The order the facts and the reason measure the series by: the Closest order, else, for a
     * series whose orders hold no Closest mark, such as one with only TVDB's orders, the counted
     * order with the most files at their own episode numbers, or null while none is counted.
     */
    private function counted(): ?EpisodeOrderLine
    {
        $best = $this->best();
        if ($best !== null) {
            return $best;
        }
        $counted = array_values(array_filter($this->lines, static fn(EpisodeOrderLine $line): bool => $line->score !== null));
        usort($counted, static fn(EpisodeOrderLine $a, EpisodeOrderLine $b): int => ($b->score?->fitting() ?? 0) <=> ($a->score?->fitting() ?? 0));

        return $counted[0] ?? null;
    }

    /**
     * The order of either provider that has every file at its own number once the files still to
     * check are checked, `$best` first, or null.
     */
    private function fitting(EpisodeOrderLine $best): ?EpisodeOrderLine
    {
        return $best->fitsOnceChecked() ? $best : array_find($this->lines, static fn(EpisodeOrderLine $line): bool => $line->fitsOnceChecked());
    }

    /**
     * @param array<int, int> $counts The episodes of each season.
     * @param list<int> $seasons
     * @return list<int>
     */
    private static function cells(array $counts, array $seasons): array
    {
        return array_map(static fn(int $season): int => $counts[$season] ?? 0, $seasons);
    }
}
