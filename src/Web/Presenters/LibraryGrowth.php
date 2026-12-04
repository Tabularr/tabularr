<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\Cast;
use App\Core\Utils\DateFormatter;

/**
 * The library band's growth charts, from the weekly and monthly buckets of the statistics
 * payload: Overview's Added chart, History's running total and its busiest months.
 *
 * Every period is a calendar period cut in UTC, as the statistics cut them, and every bar
 * links to the table filtered to that period by Title Added or File Added, so a bar's count
 * and the table agree. A measure is titles, files or storage, the bucket's three slots.
 * The newest period is still running, and the Added chart draws it in gold.
 *
 * @phpstan-type Counts array{0: int, 1: int, 2: int}
 * @phpstan-type Bar array{label: string, value: int, text: string, href: string, current: bool}
 * @phpstan-type Point array{label: string, value: int, text: string}
 * @phpstan-type Row array{label: string, count: int, note?: string, rules?: list<array{source: string, field: string, operator: string, values: list<string|int>}>, library_id?: int, tip?: string}
 */
final class LibraryGrowth
{
    public const array PERIODS = ['week', 'month', 'year'];

    /** History's ranges, each with the step its points take. */
    public const array RANGES = ['year' => 'week', 'three_years' => 'month', 'all' => 'month'];

    /** How many periods the Added chart shows. */
    public const int BARS = 12;

    private readonly \DateTimeImmutable $today;

    private readonly GrowthMeasures $measures;

    /** @var array<string, Counts> */
    private readonly array $years;

    /**
     * @param array<string, Counts> $weeks keyed by the Monday that starts the week
     * @param array<string, Counts> $months keyed `YYYY-MM`
     * @param \Closure(int): string $formatBytes
     * @param array{0: string, 1: string} $titleNoun a title's noun, singular and plural
     */
    public function __construct(
        private readonly array $weeks,
        private readonly array $months,
        int $now,
        private readonly ?int $libraryId,
        private readonly \Closure $formatBytes,
        private readonly DateFormatter $dates,
        array $titleNoun = GrowthMeasures::TITLES,
    ) {
        $this->measures = new GrowthMeasures($formatBytes, $titleNoun);
        $this->today = (new \DateTimeImmutable('@' . $now))->setTime(0, 0);
        $years = [];
        foreach ($months as $month => $counts) {
            $year = substr($month, 0, 4);
            $years[$year] ??= [0, 0, 0];
            foreach ([0, 1, 2] as $slot) {
                $years[$year][$slot] += $counts[$slot];
            }
        }
        $this->years = $years;
    }

    /**
     * The presenter over a statistics payload's `growth_weeks` and `growth_months`.
     *
     * @param array<string, mixed> $stats
     * @param \Closure(int): string $formatBytes
     * @param array{0: string, 1: string} $titleNoun
     */
    public static function fromStats(array $stats, int $now, ?int $libraryId, \Closure $formatBytes, DateFormatter $dates, array $titleNoun = GrowthMeasures::TITLES): self
    {
        return new self(self::buckets($stats['growth_weeks'] ?? null), self::buckets($stats['growth_months'] ?? null), $now, $libraryId, $formatBytes, $dates, $titleNoun);
    }

    /**
     * A payload's growth map, each bucket read as its three counts.
     *
     * @return array<string, Counts>
     */
    public static function buckets(mixed $map): array
    {
        $buckets = [];
        foreach (is_array($map) ? $map : [] as $key => $counts) {
            $counts = is_array($counts) ? $counts : [];
            $buckets[(string) $key] = [Cast::toInt($counts[0] ?? 0), Cast::toInt($counts[1] ?? 0), Cast::toInt($counts[2] ?? 0)];
        }
        ksort($buckets);

        return $buckets;
    }

    /** Whether any title or file is dated, which is when the charts have something to draw. */
    public function hasData(): bool
    {
        return $this->months !== [] || $this->weeks !== [];
    }

    /** The measures the charts switch between, with the library's noun for a title. */
    public function measures(): GrowthMeasures
    {
        return $this->measures;
    }

    /**
     * The Added chart's bars, the last {@see BARS} periods oldest first, the last one running.
     *
     * @return non-empty-list<Bar>
     */
    public function addedBars(string $measure, string $period): array
    {
        $slot = GrowthMeasures::SLOTS[$measure] ?? 0;
        $bars = [];
        $start = $this->periodStart($period, $this->today);
        for ($back = self::BARS - 1; $back >= 0; $back--) {
            $from = $this->step($start, $period, -$back);
            $until = $this->step($from, $period, 1);
            $value = $this->bucket($period, $from)[$slot];
            $label = $this->dates->calendarPeriod($from->getTimestamp(), $period);
            $bars[] = [
                'label'   => $label,
                'value'   => $value,
                'text'    => $this->measures->text($measure, $value),
                'href'    => $value > 0
                    ? LibraryStatsFilterLinks::href(LibraryStatsFilterLinks::addedRules($slot > 0, $from->getTimestamp(), $until->getTimestamp()), $this->libraryId)
                    : '',
                'current' => $back === 0,
            ];
        }

        return $bars;
    }

    /** The Added chart for one measure and period, whose columns link to the table. */
    public function addedChartHtml(string $measure, string $period, bool $shown): string
    {
        return GrowthChart::columnsHtml(
            $this->addedBars($measure, $period),
            fn(int $value): string => $this->measures->text($measure, $value),
            $measure . ':' . $period,
            $shown,
        );
    }

    /**
     * History's running total of one measure over a range, one point per period, each the
     * total of everything dated up to that period's end. A range reaches back no further
     * than the first dated period.
     *
     * @return list<Point>
     */
    public function historyPoints(string $measure, string $range): array
    {
        $slot = GrowthMeasures::SLOTS[$measure] ?? 0;
        $step = self::RANGES[$range] ?? 'month';
        $buckets = $step === 'week' ? $this->weeks : $this->months;
        if ($buckets === []) {
            return [];
        }
        $current = $this->periodStart($step, $this->today);
        $first = $this->periodStart($step, new \DateTimeImmutable((string) array_key_first($buckets) . ($step === 'week' ? '' : '-01') . ' UTC'));
        $from = match ($range) {
            'year' => $this->step($current, 'week', -52),
            'three_years' => $this->step($current, 'month', -36),
            default => $first,
        };
        if ($from < $first) {
            $from = $first;
        }
        $fromKey = $this->key($step, $from);
        $running = 0;
        foreach ($buckets as $key => $counts) {
            if ($key < $fromKey) {
                $running += $counts[$slot];
            }
        }
        $points = [];
        for ($at = $from; $at <= $current; $at = $this->step($at, $step, 1)) {
            $running += $this->bucket($step, $at)[$slot];
            $points[] = [
                'label' => $this->dates->calendarPeriod($at->getTimestamp(), $step),
                'value' => $running,
                'text'  => $this->measures->text($measure, $running),
            ];
        }

        return $points;
    }

    /** History's chart for one measure and range. */
    public function historyChartHtml(string $measure, string $range, bool $shown): string
    {
        return GrowthChart::lineHtml(
            $this->historyPoints($measure, $range),
            fn(int $value): string => $this->measures->text($measure, $value),
            $this->measures->label($measure),
            $measure . ':' . $range,
            $shown,
        );
    }

    /**
     * The months that added the most titles, most first and the later one on a tie, each
     * with its titles and storage and a link to the table filtered to it.
     *
     * @return list<array{label: string, text: string, href: string}>
     */
    public function busiestMonths(int $limit): array
    {
        $months = array_filter($this->months, static fn(array $counts): bool => $counts[0] > 0);
        uksort($months, static fn(string $a, string $b): int => [$months[$b][0], $b] <=> [$months[$a][0], $a]);
        $busiest = [];
        foreach (array_slice($months, 0, $limit, true) as $month => $counts) {
            $from = new \DateTimeImmutable($month . '-01 UTC');
            $busiest[] = [
                'label' => $this->dates->calendarPeriod($from->getTimestamp(), 'month'),
                'text'  => $this->measures->text('titles', $counts[0]) . ' · ' . ($this->formatBytes)($counts[2]),
                'href'  => LibraryStatsFilterLinks::href(LibraryStatsFilterLinks::addedRules(false, $from->getTimestamp(), $this->step($from, 'month', 1)->getTimestamp()), $this->libraryId),
            ];
        }

        return $busiest;
    }

    /** The start of the Added chart's monthly range, the first of the month {@see BARS} - 1 months back. */
    public function monthsWindowStart(): int
    {
        return $this->step($this->periodStart('month', $this->today), 'month', -(self::BARS - 1))->getTimestamp();
    }

    /**
     * What each library added over the Added chart's monthly range, as bar rows of titles
     * with their storage, most first. A row links to its library's table filtered to the
     * range. A library that added nothing is left out.
     *
     * @param list<array{library_id: int, months: array<string, Counts>}> $libraries
     * @param array<int, string> $names
     * @return list<Row>
     */
    public function libraryAdditions(array $libraries, array $names): array
    {
        $since = $this->monthsWindowStart();
        $sinceKey = (new \DateTimeImmutable('@' . $since))->format('Y-m');
        $rows = [];
        foreach ($libraries as $library) {
            $titles = 0;
            $bytes = 0;
            foreach ($library['months'] as $month => $counts) {
                if ($month >= $sinceKey) {
                    $titles += $counts[0];
                    $bytes += $counts[2];
                }
            }
            if ($titles <= 0) {
                continue;
            }
            $name = $names[$library['library_id']] ?? 'Library ' . $library['library_id'];
            $rows[] = [
                'label'      => $name,
                'count'      => $titles,
                'note'       => ($this->formatBytes)($bytes),
                'rules'      => LibraryStatsFilterLinks::addedRules(false, $since),
                'library_id' => $library['library_id'],
                'tip'        => 'Show the titles ' . $name . ' added in the last ' . self::BARS . ' months',
            ];
        }
        usort($rows, static fn(array $a, array $b): int => $b['count'] <=> $a['count']);

        return $rows;
    }

    /**
     * The bucket of a period that starts at `$at`, zero when nothing was dated in it.
     *
     * @return Counts
     */
    private function bucket(string $period, \DateTimeImmutable $at): array
    {
        return match ($period) {
            'week' => $this->weeks[$at->format('Y-m-d')] ?? [0, 0, 0],
            'year' => $this->years[$at->format('Y')] ?? [0, 0, 0],
            default => $this->months[$at->format('Y-m')] ?? [0, 0, 0],
        };
    }

    private function key(string $period, \DateTimeImmutable $at): string
    {
        return match ($period) {
            'week' => $at->format('Y-m-d'),
            'year' => $at->format('Y'),
            default => $at->format('Y-m'),
        };
    }

    /** The start of the period holding a day: its Monday, the first of its month or of its year. */
    private function periodStart(string $period, \DateTimeImmutable $day): \DateTimeImmutable
    {
        $day = $day->setTime(0, 0);

        return match ($period) {
            'week' => $day->modify('-' . ((int) $day->format('N') - 1) . ' days'),
            'year' => $day->setDate((int) $day->format('Y'), 1, 1),
            default => $day->setDate((int) $day->format('Y'), (int) $day->format('n'), 1),
        };
    }

    private function step(\DateTimeImmutable $start, string $period, int $count): \DateTimeImmutable
    {
        $unit = match ($period) {
            'week' => 'weeks',
            'year' => 'years',
            default => 'months',
        };

        return $start->modify(sprintf('%+d %s', $count, $unit));
    }
}
