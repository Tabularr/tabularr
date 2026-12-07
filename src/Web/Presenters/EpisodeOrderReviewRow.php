<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\NextEpisode\NextEpisode;

/** One series on Metadata Matches' Episode Matching area. */
final readonly class EpisodeOrderReviewRow
{
    /** The name Jellyfin's connection type shows, whose servers get a note on where to choose a display order. */
    private const string JELLYFIN = 'Jellyfin';

    /** The value of TMDB's aired order, which the comparison picker names TMDB Aired. */
    public const string TMDB_AIRED = 'aired:';

    /**
     * @param array<int, int> $onDisk The episodes with a file, by season.
     * @param list<EpisodeOrderLine> $lines The best TMDB order, the one in use, and TheTVDB's.
     * @param bool $newestDoesNotFit Whether a continuing series' newest episode does not fit the order in use, which the note says.
     * @param bool|null $newestFits Whether the newest episode fits the order in use, null when not counted.
     * @param string $fetchFailure Why the last fetch failed, '' when it did not.
     * @param bool $declined Whether a person marked the series as not on TMDB.
     * @param list<string|OrderNamedText> $orderFailures Why orders of the series could not be fetched.
     * @param bool $orderRandomized Whether TheTVDB marks the aired order the series uses as randomized,
     *     which sends every match of that order to review, as `EpisodeMapTitle::$orderDoubted` does.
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
     * @param bool $canFetchOrders Whether TMDB holds the series' episodes and its other orders were
     *                             never fetched or one failed, which Fetch Other TMDB Orders asks for.
     * @param NextEpisode|null $nextEpisode The next episode a media server will not match by its number, or null.
     * @param list<string> $nextEpisodeServers The names of the media server types that show the series, which the warning names.
     * @param list<string> $withoutEpisodeNumber The paths of the series' files whose names hold no episode number, which the card lists.
     * @param list<EpisodeOrderUser> $usedBy The apps that use an order of the series, in the order of their icons.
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
        public bool $newestDoesNotFit,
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
    ) {}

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

    /** The sentence under each file whose name holds no episode number, which says what to do. */
    public static function withoutEpisodeNumberSentence(): string
    {
        return 'Its name has no episode number, so rename it with its season and episode, such as S01E03, and Tabularr places it at the next scan.';
    }

    /**
     * The sentence that warns of the next episode, where a media server will not match it by the
     * number it airs as, or ''.
     */
    public function nextEpisodeWarning(DateFormatter $dates): string
    {
        return $this->nextEpisode === null ? '' : NextEpisodeText::sentence($this->nextEpisode, $dates, $this->nextEpisodeServers);
    }

    /** The line that says why TheTVDB's episodes wait for a person, or ''. */
    public function orderDoubt(): string
    {
        return $this->orderRandomized
            ? 'TVDB marks the episode order of this series as randomized, so Tabularr asks you to check each episode before it trusts the order.'
            : '';
    }

    /** The best TMDB order, or null when none is counted. */
    public function best(): ?EpisodeOrderLine
    {
        return array_find($this->lines, static fn(EpisodeOrderLine $line): bool => $line->best);
    }

    /**
     * The line over the title, the term of the series' group, such as Order Found, which the
     * legend of Episode Matching defines.
     */
    public function label(): string
    {
        return $this->group->label();
    }

    /**
     * What the term of the group leaves unsaid about this series, as the first of its facts, such
     * as that the next scan fetches its other TMDB orders, or ''.
     */
    public function detail(): string
    {
        return (string) $this->detailText();
    }

    /** {@see detail()}, with the name of the order it names kept apart for the view. */
    public function detailText(): OrderNamedText
    {
        $best = $this->best();

        return OrderNamedText::of(match (true) {
            $this->group === EpisodeOrderGroup::Hidden, $this->group === EpisodeOrderGroup::NotMatched => '',
            $this->group === EpisodeOrderGroup::NotOnTmdb => $this->declined ? 'You marked it as not on TMDB' : '',
            $this->group === EpisodeOrderGroup::NotFetched => $this->fetchFailure !== '' ? 'The last fetch from TMDB failed' : '',
            $best?->score === null => 'Not counted yet',
            $best->total() === 0 => 'Only specials on disk',
            $this->group === EpisodeOrderGroup::Switch => $best->offered === EpisodeOrderLine::NOT_OFFERED ? OrderNamedText::of('Plex does not offer ', OrderNamedText::name($best->name())) : '',
            $this->group !== EpisodeOrderGroup::Needs => '',
            !$this->ordersFetched => 'The next scan fetches the other TMDB orders',
            $best->fitsEvery() => OrderNamedText::of(OrderNamedText::name($best->name()), ' matches every file once ' . ($best->score->toReview() === 1 ? 'one file is checked' : CountFormatter::format($best->score->toReview()) . ' files are checked')),
            default => '',
        });
    }

    /**
     * The line over the Order tab's season table, which names the group the series is listed in
     * on Episode Matching with the area, such as "Episode: Order Found", because the tab is outside
     * the Matches list.
     */
    public function standing(): string
    {
        return MatchesViewName::group($this->group);
    }

    /**
     * The page of Metadata Matches the Order tab's one button opens, with the series found by its
     * TMDB ID, else its TheTVDB ID: Order Found or No Match while the series waits there, else
     * the view of Media Server Matching that lists its files while a media server shows one of them
     * as the wrong episode, which is Order Pending while the series waits in another
     * group of Episode Matching and Wrong Episodes otherwise. A series with neither ID is named by
     * its title id, which the views of Media Server Matching read. Null where the series needs
     * nothing there.
     *
     * @param bool $showsWrong Whether a media server shows one of the series' files as the wrong episode.
     * @return array{label: string, url: string, tooltip: string}|null
     */
    public function matchesPlace(bool $showsWrong): ?array
    {
        $search = match (true) {
            $this->tmdbId !== '' => 'tmdb-' . $this->tmdbId,
            $this->tvdbId !== '' => 'tvdb-' . $this->tvdbId,
            default => '',
        };
        $found = $this->tmdbId !== '' ? 'its TMDB ID' : 'its TVDB ID';
        if ($this->group->offersWays() && $search !== '') {
            $name = MatchesViewName::group($this->group);

            return [
                'label'   => 'Open ' . $name,
                'url'     => (new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: $this->group->value, search: $search))->url(),
                'tooltip' => 'Opens ' . $name . ' on the Metadata Matches page, with this series found by ' . $found . ', where you choose its episode order',
            ];
        }
        if (!$showsWrong) {
            return null;
        }
        $view = in_array($this->group, EpisodeOrderGroup::waiting(), true) ? ReviewMatchesQuery::WRONG_WAITING : ReviewMatchesQuery::WRONG;
        $name = MatchesViewName::qualified($view);

        return [
            'label'   => 'Open ' . $name,
            'url'     => ($search === '' ? new ReviewMatchesQuery($view, titleId: $this->titleId) : new ReviewMatchesQuery($view, search: $search))->url(),
            'tooltip' => 'Opens ' . $name . ' on the Metadata Matches page, with the files of this series a media server shows as the wrong episode' . ($search === '' ? '' : ', found by ' . $found),
        ];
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
     * {@see facts()}, each with the name of an order it names kept apart for the view.
     *
     * @return list<OrderNamedText>
     */
    public function factTexts(): array
    {
        $seasons = count(array_filter(array_keys($this->onDisk), static fn(int $season): bool => $season >= 1));
        $episodes = array_sum($this->onDisk);

        return array_values(array_filter([
            $this->detailText(),
            OrderNamedText::of(ucfirst($this->status)),
            OrderNamedText::of(CountFormatter::withNoun($seasons, 'season', 'seasons') . ', ' . CountFormatter::withNoun($episodes, 'episode', 'episodes')),
        ], static fn(OrderNamedText $fact): bool => (string) $fact !== ''));
    }

    /**
     * The line that says why the fetch failed, or why some of TMDB's orders could not be fetched,
     * and that a continuing series' newest episode does not fit the order in use, or ''. What Plex
     * cannot do with an order is said by the panels of a card open on it.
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
        $sentences = $this->orderFailures !== [] && $this->group === EpisodeOrderGroup::Needs ? $this->orderFailures : [];
        if ($this->newestDoesNotFit) {
            $sentences[] = 'The newest episode of this series has another episode number in the episode order Tabularr uses.';
        }

        return OrderNamedText::joined(...$sentences);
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
     * episodes each row lists in each season: On Disk, then each TMDB order, then TheTVDB's. Each
     * row carries the keys the comparison picker names it by, `disk`, `tmdb` for TMDB Aired, `best`
     * for the TMDB order that fits best, and `tvdb`, so the page marks the seasons that differ
     * without asking the server. An order Plex can set for the series carries the order Set
     * Episode Order in Plex opens with, so a click on its name chooses it there, and every other
     * row carries ''.
     *
     * On Disk's `fit` says how many files on disk the orders' counts are out of, `3 files`, or ''
     * while no order is counted. Each order row, TheTVDB's included, also says how many files it
     * holds at their own numbers as `fit`, `3 of 3`, or '' while its counts are not stored, whether
     * that is every file as `fits`, and whether Plex offers it as `inPlex`: Offered, Not
     * offered, After a refresh, or '' where no Plex offers orders for the series and for
     * TheTVDB's orders, whose words the view gives from the day Plex stopped offering them.
     * `usedBy` holds one slot for each app that uses an order of the series, in the order of
     * {@see $usedBy}, with the app's icon where it uses the row's order and null where it does not,
     * so the icons line up across the rows, and `elsewhere` lists the apps whose order has no row.
     * `service` and `value` name the order for a click on its name and Compare Episodes, `inUse`
     * says Tabularr follows it, and `tvdb` marks TheTVDB's own row. `label` is the order's whole name, such as "TMDB Aired", and `provider` and
     * `own` are its two parts, "TMDB" and "Aired", which a card's table shows apart so a long name
     * in a right-to-left script is cut at its own end.
     *
     * @return array{seasons: list<int>, rows: list<array{label: string, provider: string, own: string, keys: list<string>, best: bool, cells: list<int>, wish: string, fit: string, fits: bool, inPlex: string, plexNow: string, usedBy: list<EpisodeOrderUser|null>, tvdb: bool, inUse: bool, service: string, value: string}>, elsewhere: list<EpisodeOrderUser>}
     */
    public function seasonTable(): array
    {
        $seasons = array_keys($this->onDisk);
        foreach ($this->lines as $line) {
            array_push($seasons, ...array_keys($line->seasons));
        }
        $seasons = array_values(array_unique($seasons));
        sort($seasons);
        // An app whose order has no row keeps no slot, because no row could show its icon.
        $slots = array_values(array_filter($this->usedBy, static fn(EpisodeOrderUser $user): bool => $user->line !== null));
        $usedBy = static fn(?int $index): array => array_map(static fn(EpisodeOrderUser $user): ?EpisodeOrderUser => $index !== null && $user->line === $index ? $user : null, $slots);
        $rows = [['label' => 'On Disk', 'provider' => '', 'own' => 'On Disk', 'keys' => ['disk'], 'best' => false, 'cells' => self::cells($this->onDisk, $seasons), 'wish' => '', 'fit' => '', 'fits' => false, 'inPlex' => '', 'plexNow' => '', 'usedBy' => $usedBy(null), 'tvdb' => false, 'inUse' => false, 'service' => '', 'value' => '']];
        foreach ($this->lines as $index => $line) {
            $keys = [];
            if ($line === $this->tvdbLine()) {
                $keys[] = 'tvdb';
            } else {
                if ($line->value === self::TMDB_AIRED) {
                    $keys[] = 'tmdb';
                }
                if ($line->best) {
                    $keys[] = 'best';
                }
            }
            $tvdb = $line === $this->tvdbLine();
            $fitting = $line->score?->fitting() ?? 0;
            $rows[] = [
                'label'   => $line->name(),
                'provider' => $line->provider,
                'own'     => $line->label,
                'keys'    => $keys,
                'best'    => $line->best && !$tvdb,
                'cells'   => self::cells($line->seasons, $seasons),
                'wish'    => $this->plexWish($line),
                'fit'     => $line->score === null ? '' : CountFormatter::format($fitting) . ' of ' . CountFormatter::format($line->total()),
                'fits'    => $line->total() > 0 && $fitting === $line->total(),
                'inPlex'  => $tvdb || $this->serverOrder === '' ? '' : self::offeredWords($line->offered),
                'plexNow' => $this->serverOrder === '' ? '' : $line->inPlexNow,
                'usedBy'  => $usedBy($index),
                'tvdb'    => $tvdb,
                'inUse'   => $line->inUse,
                'service' => $line->service,
                'value'   => $line->value,
            ];
        }
        // On Disk's cell under Same Number as on Disk says how many files the counts below it are
        // out of, which every order counts against the same files on disk, so TheTVDB's counts
        // answer while no TMDB order is counted.
        $counted = array_find($this->lines, fn(EpisodeOrderLine $line): bool => $line->best && $line !== $this->tvdbLine() && $line->score !== null)
            ?? array_find($this->lines, fn(EpisodeOrderLine $line): bool => $line !== $this->tvdbLine() && $line->score !== null)
            ?? array_find($this->lines, static fn(EpisodeOrderLine $line): bool => $line->score !== null);
        $rows[0]['fit'] = $counted === null ? '' : CountFormatter::withNoun($counted->total(), 'file', 'files');

        return ['seasons' => $seasons, 'rows' => $rows, 'elsewhere' => array_values(array_filter($this->usedBy, static fn(EpisodeOrderUser $user): bool => $user->line === null))];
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

    /**
     * Why a series ready to switch should switch when every Plex server shows each of its files
     * as the right episode, which leaves a person asking why the card asks anything, or ''. Plex
     * stopped offering TVDB's orders on {@see EpisodeOrderLine::OFFERED_UNTIL_DAY}.
     */
    public function switchReason(DateFormatter $dates): string
    {
        $plex = array_filter($this->servers, static fn(EpisodeServerShows $server): bool => $server->readsHints);
        if ($this->group !== EpisodeOrderGroup::Switch || $plex === [] || array_any($plex, static fn(EpisodeServerShows $server): bool => $server->wrong() > 0)) {
            return '';
        }

        return 'Plex stopped offering TVDB\'s orders ' . $dates->onDay(EpisodeOrderLine::OFFERED_UNTIL_DAY) . ', so set this series to a TMDB order while Plex still shows every file as the right episode.';
    }

    /**
     * The order Set Episode Order in Plex opens with to set a line's order, '' where the series is
     * in no Plex that offers orders or Plex does not list the order for it.
     */
    private function plexWish(EpisodeOrderLine $line): string
    {
        if ($this->serverOrder === '' || $line->offered === EpisodeOrderLine::NOT_OFFERED) {
            return '';
        }

        return $line->plexWish($line === $this->tvdbLine() ? ExternalIdScheme::Tvdb : ExternalIdScheme::Tmdb);
    }

    /** TheTVDB's line, the last one, or null when the series has none. */
    public function tvdbLine(): ?EpisodeOrderLine
    {
        $last = $this->lines[count($this->lines) - 1] ?? null;

        return $last !== null && $this->tmdbService !== '' && $last->service !== $this->tmdbService ? $last : null;
    }

    /**
     * TMDB's orders of the series, the best first.
     *
     * @return list<EpisodeOrderLine>
     */
    public function tmdbLines(): array
    {
        return array_values(array_filter($this->lines, fn(EpisodeOrderLine $line): bool => $line !== $this->tvdbLine()));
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
     * The line under what each media server shows, which says where a person chooses the order
     * a server numbers the series by, when a server Tabularr cannot set shows files wrong, or ''.
     * Jellyfin's metadata editor names the field Display order and its menu item Edit metadata,
     * as jellyfin-web's strings do, and Tabularr reads no such field, so it says where to look.
     */
    public function serverNote(): string
    {
        $jellyfin = array_any($this->servers, static fn(EpisodeServerShows $server): bool => $server->typeLabel === self::JELLYFIN && $server->wrong() > 0);

        return $jellyfin
            ? 'Jellyfin numbers the episodes of a series by the display order of the series. To change it, open the series in Jellyfin, choose Edit metadata in its menu, and choose the order under Display order.'
            : '';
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
     * The panels of the order on line `$card`, one for each place it has to reach.
     *
     * @return list<EpisodeOrderReach>
     */
    public function reaches(int $card, DateFormatter $dates, ?string $today = null): array
    {
        return EpisodeOrderReaches::of($this, $card, $dates, $today);
    }

    /**
     * What a closed card says where the panels of an order would stand: the order that has every
     * file at the same episode number, the closest TMDB order first, and whether the series then
     * shows right in Tabularr and on every media server, or that no order does and how close the
     * closest comes. '' while no order is counted.
     */
    public function finding(): OrderNamedText
    {
        $best = $this->best();
        if ($best?->score === null || $best->total() === 0) {
            return OrderNamedText::of('');
        }
        $fitting = $best->fitsEvery() ? $best : array_find($this->lines, static fn(EpisodeOrderLine $line): bool => $line->fitsEvery());
        if ($fitting === null) {
            return OrderNamedText::of('No order has every file at the same episode number, and the closest, ', OrderNamedText::name($best->name()), ', has ' . CountFormatter::format($best->score->fitting()) . ' of the ' . CountFormatter::format($best->total()) . '.');
        }
        $total = $fitting->total();
        $all = $total === 1 ? ' has the file at the same episode number' : ' has all ' . CountFormatter::format($total) . ' files at the same episode number';

        return OrderNamedText::of(OrderNamedText::name($fitting->name()), $all . match (true) {
            !$this->showsRight() => '.',
            $this->servers === [] => ', and the series shows right in Tabularr.',
            default => ', and the series shows right in Tabularr and on every media server.',
        });
    }

    /**
     * Whether Tabularr numbers the series by an order that has every file at its own number and no
     * media server shows a file as the wrong episode.
     */
    private function showsRight(): bool
    {
        $tabularr = array_find($this->usedBy, static fn(EpisodeOrderUser $user): bool => $user->logo === EpisodeOrderUser::TABULARR);
        $line = $tabularr === null || $tabularr->state !== '' || $tabularr->line === null ? null : $this->lines[$tabularr->line] ?? null;

        return $line !== null && $line->fitsEvery() && array_all($this->servers, static fn(EpisodeServerShows $server): bool => $server->wrong() === 0);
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
