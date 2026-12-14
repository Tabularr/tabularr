<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\TitleYear;
use App\MetadataProvider\Models\EpisodeOrder;

/**
 * One series of Different Seasons in Compare Providers, with its season table, the buttons that
 * open TMDB's episode groups of the series and TheTVDB's seasons of it, and Open in Episode Matching,
 * which opens the series' card there, where its episode order is changed.
 *
 * The table has every season in a column of its own, specials first, and its rows in one order
 * from one series to the next: On Disk, each TMDB order, and TheTVDB's order. The comparison
 * picker of the Episode Matching area marks it in the browser, and starts on the TMDB order that fits best
 * against TheTVDB's order. The order that fits best is the TMDB order Tabularr keeps with the most
 * files at their own number, or the order Tabularr uses for the series when it keeps no other.
 */
final readonly class CompareSeasonsRow
{
    /**
     * @param array<int, int> $onDisk The files of each season.
     * @param array<int, int> $tmdb The episodes of each season in the TMDB order Tabularr uses.
     * @param string $tmdbOrder The name of that order, such as Aired.
     * @param array<int, int> $tvdb The episodes of each season in TheTVDB's order.
     * @param string $tvdbOrder The name of that order.
     * @param list<array{name: string, seasons: array<int, int>, atNumber: ?int}> $orders The other TMDB orders Tabularr keeps, the one with the most files at their number first.
     * @param EpisodeMatchingPlace|null $place Where the series' card stands on Episode Matching, read only for the page on screen.
     */
    public function __construct(
        public int $titleId,
        public string $title,
        public ?int $year,
        public string $poster,
        public string $tmdbId,
        public string $tmdbUrl,
        public string $tvdbId,
        public string $tvdbUrl,
        public string $groupsUrl,
        public string $seasonsUrl,
        public array $onDisk,
        public array $tmdb,
        public string $tmdbOrder,
        public array $tvdb,
        public string $tvdbOrder,
        public array $orders = [],
        public ?EpisodeMatchingPlace $place = null,
    ) {}

    /**
     * The rows in the order Different Seasons lists them: the series in which the most seasons
     * differ first, and series that tie in the order they came in, which is by name.
     *
     * @param list<self> $rows
     * @return list<self>
     */
    public static function ranked(array $rows): array
    {
        $counted = array_map(static fn(self $row): array => [$row, $row->differingSeasons()], $rows);
        // usort keeps rows that compare equal in the order they came in, so ties stay by name.
        usort($counted, static fn(array $a, array $b): int => $b[1] <=> $a[1]);

        return array_column($counted, 0);
    }

    /**
     * How many seasons differ between TheTVDB's order and the TMDB order that fits best, the pair
     * the comparison picker starts on, so the order of the list follows the count the page shows
     * above each table until a person picks another pair. A season differs where the two hold
     * different numbers of episodes, which includes a season only one of them lists, and the
     * specials are left out, as the count above each table leaves them out.
     */
    public function differingSeasons(): int
    {
        $table = $this->seasonTable();
        $cells = [];
        foreach ($table['rows'] as $row) {
            foreach (['tvdb', 'best'] as $key) {
                if (in_array($key, $row['keys'], true)) {
                    $cells[$key] = $row['cells'];
                }
            }
        }
        $differ = 0;
        foreach ($table['seasons'] as $index => $season) {
            if ($season > 0 && ($cells['tvdb'][$index] ?? 0) !== ($cells['best'][$index] ?? 0)) {
                $differ++;
            }
        }

        return $differ;
    }

    /**
     * The same series with the files of each season on disk and the place of its card on Episode
     * Matching, which Different Seasons reads only for the series of the page on screen, after it
     * has ranked every series of the view.
     *
     * @param array<int, int> $onDisk
     */
    public function withOnDisk(array $onDisk, ?EpisodeMatchingPlace $place = null): self
    {
        return new self(
            $this->titleId,
            $this->title,
            $this->year,
            $this->poster,
            $this->tmdbId,
            $this->tmdbUrl,
            $this->tvdbId,
            $this->tvdbUrl,
            $this->groupsUrl,
            $this->seasonsUrl,
            $onDisk,
            $this->tmdb,
            $this->tmdbOrder,
            $this->tvdb,
            $this->tvdbOrder,
            $this->orders,
            $place,
        );
    }

    /** The row with its series' poster, which is read only for the page on screen. */
    public function withPoster(string $poster): self
    {
        return new self(
            $this->titleId,
            $this->title,
            $this->year,
            $poster,
            $this->tmdbId,
            $this->tmdbUrl,
            $this->tvdbId,
            $this->tvdbUrl,
            $this->groupsUrl,
            $this->seasonsUrl,
            $this->onDisk,
            $this->tmdb,
            $this->tmdbOrder,
            $this->tvdb,
            $this->tvdbOrder,
            $this->orders,
            $this->place,
        );
    }

    /** The series with its year, as every row of Metadata Matches names it. */
    public function name(): string
    {
        return TitleYear::name($this->title, $this->year);
    }

    /**
     * The season table in the shape the Episode Matching area's season table draws: every season that a
     * row lists an episode in, specials first as season 0, and each row's episodes in each season,
     * 0 where it lists none. Each row carries the keys the comparison picker names it by: `disk`,
     * `tmdb` for TMDB Aired, `best` for the TMDB order that fits best, and `tvdb` for TheTVDB's.
     * The row of the TMDB order Tabularr uses also carries `used`, which the picker offers no
     * choice for, because Different Seasons lists a series by that order, so a table whose order
     * that fits best agrees with TheTVDB says that the seasons differ only in that one.
     *
     * @return array{seasons: list<int>, rows: list<array{label: string, keys: list<string>, best: bool, cells: list<int>}>}
     */
    public function seasonTable(): array
    {
        $lines = $this->lines();
        $seasons = [];
        foreach ($lines as $line) {
            array_push($seasons, ...array_keys(array_filter($line['seasons'], static fn(int $count): bool => $count > 0)));
        }
        $seasons = array_values(array_unique($seasons));
        sort($seasons);
        $rows = [];
        foreach ($lines as $line) {
            $rows[] = [
                'label' => $line['label'],
                'keys'  => $line['keys'],
                'best'  => in_array('best', $line['keys'], true),
                'cells' => array_map(static fn(int $season): int => $line['seasons'][$season] ?? 0, $seasons),
            ];
        }

        return ['seasons' => $seasons, 'rows' => $rows];
    }

    /**
     * The rows: On Disk, the TMDB order Tabularr uses, each other TMDB order it keeps under a name
     * not shown yet, and TheTVDB's order, each with the picker's keys.
     *
     * @return list<array{label: string, keys: list<string>, seasons: array<int, int>}>
     */
    private function lines(): array
    {
        $tmdb = ['TMDB ' . $this->tmdbOrder => $this->tmdb];
        foreach ($this->orders as $order) {
            $tmdb['TMDB ' . $order['name']] ??= $order['seasons'];
        }
        $best = $this->orders === [] ? 'TMDB ' . $this->tmdbOrder : 'TMDB ' . $this->orders[0]['name'];
        $aired = 'TMDB ' . EpisodeOrder::Aired->label();
        $used = 'TMDB ' . $this->tmdbOrder;
        $lines = [['label' => 'On Disk', 'keys' => ['disk'], 'seasons' => $this->onDisk]];
        foreach ($tmdb as $label => $seasons) {
            $lines[] = ['label' => $label, 'keys' => array_keys(array_filter(['tmdb' => $label === $aired, 'best' => $label === $best, 'used' => $label === $used])), 'seasons' => $seasons];
        }
        $lines[] = ['label' => 'TVDB ' . $this->tvdbOrder, 'keys' => ['tvdb'], 'seasons' => $this->tvdb];

        return $lines;
    }
}
