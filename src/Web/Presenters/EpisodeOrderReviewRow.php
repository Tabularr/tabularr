<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\MetadataProvider\Models\ExternalIdScheme;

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
     * @param bool|null $newestFits Whether the newest episode fits the order in use, null when not counted.
     * @param string $fetchFailure Why the last fetch failed, '' when it did not.
     * @param bool $declined Whether a person marked the series as not on TMDB.
     * @param list<string> $orderFailures Why orders of the series could not be fetched.
     * @param bool $orderRandomized Whether TheTVDB marks the aired order the series uses as randomized,
     *     which sends every match of that order to review, as `EpisodeMapTitle::$orderDoubted` does.
     * @param string $tmdbService The service of TMDB's lines, which parts them from TheTVDB's.
     * @param string $tmdbId The series' TMDB ID, '' when it has none.
     * @param bool $serverReadsHints Whether the media server that offers episode orders for the series reads .plexmatch files.
     * @param list<EpisodeServerShows> $servers What each media server shows of the series.
     * @param string $managedBy The media manager that names the series' files, '' for none.
     * @param string $tvdbUrl The series' page on TheTVDB, '' when it has none.
     * @param string $tvdbId The series' TheTVDB ID, '' when it has none.
     * @param string $tabularrOrder The order Tabularr numbers TMDB's episodes by and where it came
     *                              from, such as "Tabularr: TMDB Aired, from Sonarr", or ''.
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
        public string $tabularrOrder = '',
    ) {}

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

    /** The line over the title, which says what the group asks. */
    public function label(): string
    {
        $best = $this->best();

        return match (true) {
            $this->group === EpisodeOrderGroup::Hidden => 'Hidden',
            $this->group === EpisodeOrderGroup::NotOnTmdb => $this->declined ? 'You marked it as not on TMDB' : 'TMDB lists no episodes',
            $this->group === EpisodeOrderGroup::NotMatched => 'Not matched to TMDB yet',
            $this->group === EpisodeOrderGroup::NotFetched => $this->fetchFailure !== '' ? 'The last fetch from TMDB failed' : 'Not fetched from TMDB yet',
            $this->group === EpisodeOrderGroup::Ended => 'Ended, fits no TMDB order',
            $best?->score === null => 'Not counted yet',
            $best->total() === 0 => 'Only specials on disk',
            $this->group === EpisodeOrderGroup::Switch => 'Fits ' . $best->name() . ($best->offered === EpisodeOrderLine::NOT_OFFERED ? ', which Plex does not offer' : ''),
            $this->group === EpisodeOrderGroup::Fits => 'Fits ' . $best->name(),
            !$this->ordersFetched => 'Other TMDB orders are fetched by the next scan',
            EpisodeOrderWays::fits($best) => 'Fits a TMDB order once ' . ($best->score->toReview() === 1 ? 'one file is checked' : CountFormatter::format($best->score->toReview()) . ' files are checked'),
            default => 'Fits no TMDB order',
        };
    }

    /** @return list<string> */
    public function facts(): array
    {
        $seasons = count(array_filter(array_keys($this->onDisk), static fn(int $season): bool => $season >= 1));
        $episodes = array_sum($this->onDisk);

        return array_values(array_filter([
            ucfirst($this->status),
            CountFormatter::withNoun($seasons, 'season', 'seasons') . ', ' . CountFormatter::withNoun($episodes, 'episode', 'episodes'),
            $this->serverOrder,
            $this->tabularrOrder,
            $this->managedBy === '' ? '' : $this->managedBy . ' manages it',
        ], static fn(string $fact): bool => $fact !== ''));
    }

    /**
     * The marks above the season table. Teal marks the order that fits, and every other mark is
     * neutral, because orange is kept for a media server that shows files as the wrong episode.
     *
     * @return list<array{text: string, tone: BadgeTone}>
     */
    public function badges(): array
    {
        $badges = [];
        foreach ($this->lines as $line) {
            $shown = $line->best || ($line === $this->tvdbLine() && $this->group === EpisodeOrderGroup::Ended);
            if (!$shown || $line->score === null || $line->total() === 0) {
                continue;
            }
            $badges[] = ['text' => $line->sentence() . ' ' . $line->name(), 'tone' => $line->score->fits() ? BadgeTone::Accent : BadgeTone::Neutral];
            if (!$line->best || $this->group !== EpisodeOrderGroup::Needs) {
                continue;
            }
            if ($line->score->other > 0) {
                $badges[] = ['text' => CountFormatter::withNoun($line->score->other, 'has a different number', 'have a different number'), 'tone' => BadgeTone::Neutral];
            }
            if ($line->score->toReview() > 0) {
                $badges[] = ['text' => CountFormatter::withNoun($line->score->toReview(), 'needs a review', 'need a review'), 'tone' => BadgeTone::Neutral];
            }
            if ($line->score->missing > 0) {
                $badges[] = ['text' => CountFormatter::withNoun($line->score->missing, 'is', 'are') . ' not in this order', 'tone' => BadgeTone::Neutral];
            }
        }
        $best = $this->best();
        // Until Plex refreshes a series it lists no TMDB order, so it is said neither to offer nor
        // to lack one, and the way out says to refresh it.
        if ($this->group === EpisodeOrderGroup::Switch && $best !== null) {
            $offered = match ($best->offered) {
                EpisodeOrderLine::OFFERED => ['text' => 'Plex offers this order', 'tone' => BadgeTone::Accent],
                EpisodeOrderLine::NOT_OFFERED => ['text' => 'Plex does not offer this order', 'tone' => BadgeTone::Neutral],
                default => null,
            };
            if ($offered !== null) {
                $badges[] = $offered;
            }
        }
        if ($this->newestDoesNotFit) {
            $badges[] = ['text' => 'The newest episode does not fit', 'tone' => BadgeTone::Accent];
        }

        return $badges;
    }

    /**
     * The line that says why the fetch failed, or why some of TMDB's orders could not be fetched,
     * or ''. What Plex cannot do with the best order is said by the ways out.
     */
    public function note(): string
    {
        if ($this->group === EpisodeOrderGroup::NotFetched) {
            return $this->fetchFailure;
        }

        return $this->orderFailures !== [] && $this->group === EpisodeOrderGroup::Needs ? implode(' ', $this->orderFailures) : '';
    }

    /** The name of a season over its column: Specials for season 0, else its number. */
    public static function seasonName(int $season): string
    {
        return $season === 0 ? 'Specials' : (string) $season;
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
     * Each order row also says how many files it holds at their own numbers as `fit`, `3 of 3`,
     * whether that is every file as `fits`, and whether Plex offers it as `inPlex`: Offered, Not
     * offered, After a refresh, or '' where no Plex offers orders for the series and for
     * TheTVDB's orders, whose last day the view says. The order Plex shows the series in now adds
     * "(Current)" when the series is set to it, or "(Library Default)" when the series follows its
     * library, as `plexNow` says for TheTVDB's row. `service` and `value` name the order for Use
     * and Compare Episodes, `inUse` says Tabularr follows it, `used` says the row is the TMDB order
     * Tabularr numbers the series by, which the table tags Used in Tabularr, and `tvdb` marks
     * TheTVDB's own row.
     *
     * @return array{seasons: list<int>, rows: list<array{label: string, keys: list<string>, best: bool, cells: list<int>, wish: string, fit: string, fits: bool, inPlex: string, plexNow: string, tvdb: bool, inUse: bool, used: bool, service: string, value: string}>}
     */
    public function seasonTable(): array
    {
        $seasons = array_keys($this->onDisk);
        foreach ($this->lines as $line) {
            array_push($seasons, ...array_keys($line->seasons));
        }
        $seasons = array_values(array_unique($seasons));
        sort($seasons);
        $rows = [['label' => 'On Disk', 'keys' => ['disk'], 'best' => false, 'cells' => self::cells($this->onDisk, $seasons), 'wish' => '', 'fit' => '', 'fits' => false, 'inPlex' => '', 'plexNow' => '', 'tvdb' => false, 'inUse' => false, 'used' => false, 'service' => '', 'value' => '']];
        foreach ($this->lines as $line) {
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
                'keys'    => $keys,
                'best'    => $line->best && !$tvdb,
                'cells'   => self::cells($line->seasons, $seasons),
                'wish'    => $this->plexWish($line),
                'fit'     => $tvdb || $line->score === null ? '' : CountFormatter::format($fitting) . ' of ' . CountFormatter::format($line->total()),
                'fits'    => !$tvdb && $line->total() > 0 && $fitting === $line->total(),
                'inPlex'  => $tvdb || $this->serverOrder === '' ? '' : self::offeredWords($line->offered, $line->inPlexNow),
                'plexNow' => $this->serverOrder === '' ? '' : $line->inPlexNow,
                'tvdb'    => $tvdb,
                'inUse'   => $line->inUse,
                'used'    => $line->inUse && !$tvdb,
                'service' => $line->service,
                'value'   => $line->value,
            ];
        }

        return ['seasons' => $seasons, 'rows' => $rows];
    }

    /**
     * What the In Plex column says of a TMDB order, with "(Current)" on the order the series is
     * set to in Plex and "(Library Default)" on its library's order when it follows its library.
     */
    private static function offeredWords(string $offered, string $plexNow = ''): string
    {
        $words = match ($offered) {
            EpisodeOrderLine::OFFERED         => 'Offered',
            EpisodeOrderLine::NOT_OFFERED     => 'Not offered',
            EpisodeOrderLine::OFFERED_UNKNOWN => 'After a refresh',
            default                           => '',
        };

        return $words === '' ? '' : $words . match ($plexNow) {
            EpisodeOrderLine::PLEX_CURRENT => ' (Current)',
            EpisodeOrderLine::PLEX_LIBRARY => ' (Library Default)',
            default                        => '',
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

    /**
     * The line that says which seasons hold the files, when the orders list seasons that hold
     * none, so a long series whose files are in its last seasons says so, or ''.
     */
    public function filesIn(): string
    {
        $withFiles = array_values(array_filter(array_keys(array_filter($this->onDisk)), static fn(int $season): bool => $season >= 1));
        sort($withFiles);
        $listed = [];
        foreach ($this->lines as $line) {
            array_push($listed, ...array_filter(array_keys($line->seasons), static fn(int $season): bool => $season >= 1));
        }
        $listed = array_values(array_unique([...$listed, ...$withFiles]));
        if ($withFiles === [] || count($withFiles) >= count($listed)) {
            return '';
        }
        $first = $withFiles[0];
        $last = $withFiles[count($withFiles) - 1];

        return match (true) {
            count($withFiles) === 1 => 'Your files are in season ' . $first,
            $last - $first + 1 === count($withFiles) => 'Your files are in seasons ' . $first . ' to ' . $last,
            default => 'Your files are in ' . count($withFiles) . ' of the ' . count($listed) . ' seasons',
        };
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
     * The ways out of the series, in the order to try them.
     *
     * @return list<EpisodeOrderWay>
     */
    public function ways(): array
    {
        return EpisodeOrderWays::of($this);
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
