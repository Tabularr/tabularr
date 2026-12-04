<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\Cast;
use App\Core\Utils\DateFormatter;
use App\Web\Presenters\LibraryGrowth;
use PHPUnit\Framework\TestCase;

/**
 * The library band's growth charts, at a fixed instant: Wednesday 2026-10-28 12:00 UTC, whose
 * week starts on Monday 2026-10-26 and whose twelve months start at November 2025.
 */
final class LibraryGrowthTest extends TestCase
{
    private const string NOW = '2026-10-28 12:00:00 UTC';

    private const array WEEKS = [
        '2025-12-29' => [4, 4, 400],
        '2026-08-03' => [5, 5, 500],
        '2026-10-19' => [1, 1, 100],
        '2026-10-26' => [2, 3, 300],
    ];

    private const array MONTHS = [
        '2022-01' => [7, 0, 0],
        '2024-03' => [10, 20, 2000],
        '2025-12' => [2, 2, 200],
        '2026-01' => [2, 2, 200],
        '2026-08' => [5, 5, 500],
        '2026-10' => [3, 4, 400],
    ];

    /** @param array{0: string, 1: string} $titleNoun */
    private function growth(?int $libraryId = null, array $titleNoun = ['title', 'titles']): LibraryGrowth
    {
        return new LibraryGrowth(
            self::WEEKS,
            self::MONTHS,
            (int) strtotime(self::NOW),
            $libraryId,
            static fn(int $bytes): string => $bytes . ' B',
            new DateFormatter(DateFormatter::FORMAT_ISO, 'America/Los_Angeles'),
            $titleNoun,
        );
    }

    /**
     * The rules of a link's temporary filter.
     *
     * @return list<array<string, mixed>>
     */
    private static function rules(string $href): array
    {
        parse_str(Cast::toString(parse_url($href, PHP_URL_QUERY)), $query);
        $rules = json_decode(Cast::toString($query['temp_filters'] ?? ''), true);
        self::assertIsArray($rules);

        /** @var list<array<string, mixed>> $rules */
        return $rules;
    }

    public function testMonthlyBarsCoverTwelveMonthsWithTheRunningOneLast(): void
    {
        $bars = $this->growth()->addedBars('titles', 'month');

        self::assertCount(12, $bars);
        self::assertSame('Nov 2025', $bars[0]['label']);
        self::assertSame(
            [0, 2, 2, 0, 0, 0, 0, 0, 0, 5, 0, 3],
            array_column($bars, 'value'),
        );
        self::assertSame('Oct 2026', $bars[11]['label']);
        self::assertSame('3 titles', $bars[11]['text']);
        self::assertSame([false, false, false, false, false, false, false, false, false, false, false, true], array_column($bars, 'current'));
        // A period with nothing in it links nowhere, since its table would be empty.
        self::assertSame('', $bars[0]['href']);
    }

    /** A bar filters the table to exactly its UTC period, by Title Added or by File Added. */
    public function testABarLinksToItsPeriodByTheMeasuresDate(): void
    {
        $titles = $this->growth(4)->addedBars('titles', 'month')[11];
        self::assertSame([
            ['source' => 'title', 'field' => 'added_at', 'operator' => 'gte', 'values' => ['2026-10-01 00:00 UTC']],
            ['source' => 'title', 'field' => 'added_at', 'operator' => 'lt', 'values' => ['2026-11-01 00:00 UTC']],
        ], self::rules($titles['href']));
        self::assertStringContainsString('library_ids=4', $titles['href']);

        $storage = $this->growth()->addedBars('size', 'month')[11];
        self::assertSame('400 B', $storage['text']);
        self::assertSame(['calc_file', 'calc_file'], array_column(self::rules($storage['href']), 'source'));
    }

    public function testWeeklyBarsStartOnMondays(): void
    {
        $bars = $this->growth()->addedBars('files', 'week');

        self::assertSame('Week of Aug 10', $bars[0]['label']);
        self::assertSame('Week of Oct 19', $bars[10]['label']);
        self::assertSame(1, $bars[10]['value']);
        self::assertSame('3 files', $bars[11]['text']);
        self::assertSame([
            ['source' => 'calc_file', 'field' => 'added_at', 'operator' => 'gte', 'values' => ['2026-10-26 00:00 UTC']],
            ['source' => 'calc_file', 'field' => 'added_at', 'operator' => 'lt', 'values' => ['2026-11-02 00:00 UTC']],
        ], self::rules($bars[11]['href']));
    }

    /** A year sums its months. */
    public function testYearlyBarsSumTheirMonths(): void
    {
        $bars = $this->growth()->addedBars('titles', 'year');

        self::assertSame('2015', $bars[0]['label']);
        self::assertSame(['2022' => 7, '2024' => 10, '2025' => 2, '2026' => 10], array_filter(
            array_combine(array_column($bars, 'label'), array_column($bars, 'value')),
            static fn(int $value): bool => $value > 0,
        ));
    }

    /** The running total starts from everything dated before the range. */
    public function testHistoryRunsATotalFromBeforeItsRange(): void
    {
        $points = $this->growth()->historyPoints('titles', 'three_years');

        self::assertCount(37, $points);
        self::assertSame(['label' => 'Oct 2023', 'value' => 7, 'text' => '7 titles'], $points[0]);
        self::assertSame(17, $points[5]['value']);
        self::assertSame('Oct 2026', $points[36]['label']);
        self::assertSame(29, $points[36]['value']);
    }

    /** A range reaches back no further than the first dated period. */
    public function testHistoryStartsAtTheFirstDatedPeriod(): void
    {
        $all = $this->growth()->historyPoints('titles', 'all');
        self::assertSame('Jan 2022', $all[0]['label']);
        self::assertSame(29, $all[count($all) - 1]['value']);

        $year = $this->growth()->historyPoints('files', 'year');
        self::assertSame('Week of Dec 29', $year[0]['label']);
        self::assertSame(4, $year[0]['value']);
        self::assertSame(13, $year[count($year) - 1]['value']);
    }

    /** The busiest months lead by titles, and the later month leads a tie. */
    public function testBusiestMonthsLeadByTitlesAndTheLaterOnATie(): void
    {
        $busiest = $this->growth()->busiestMonths(10);

        self::assertSame(['Mar 2024', 'Jan 2022', 'Aug 2026', 'Oct 2026', 'Jan 2026', 'Dec 2025'], array_column($busiest, 'label'));
        self::assertSame('10 titles · 2000 B', $busiest[0]['text']);
        self::assertSame(['2024-03-01 00:00 UTC'], self::rules($busiest[0]['href'])[0]['values']);
        self::assertCount(2, $this->growth()->busiestMonths(2));
    }

    /** What each library added over the twelve months, most first, linked to its own table. */
    public function testLibraryAdditionsCoverTheTwelveMonths(): void
    {
        $rows = $this->growth()->libraryAdditions([
            ['library_id' => 1, 'months' => ['2024-03' => [10, 0, 0], '2026-10' => [3, 3, 400]]],
            ['library_id' => 2, 'months' => ['2026-08' => [5, 5, 500]]],
            ['library_id' => 3, 'months' => ['2020-01' => [1, 1, 100]]],
        ], [1 => 'Movies', 2 => 'Series', 3 => 'Music']);

        self::assertSame(['Series', 'Movies'], array_column($rows, 'label'));
        self::assertSame([5, 3], array_column($rows, 'count'));
        self::assertSame(['500 B', '400 B'], array_column($rows, 'note'));
        self::assertSame([2, 1], array_column($rows, 'library_id'));
        self::assertSame([['source' => 'title', 'field' => 'added_at', 'operator' => 'gte', 'values' => ['2025-11-01 00:00 UTC']]], $rows[0]['rules'] ?? null);
    }

    public function testAMusicLibraryCountsAlbums(): void
    {
        $growth = $this->growth(null, ['album', 'albums']);

        self::assertSame('Albums', $growth->measures()->label('titles'));
        self::assertSame('1 album', $growth->measures()->text('titles', 1));
        self::assertSame('Storage', $growth->measures()->label('size'));
    }

    /** The chart shows one period's bars, the running one in gold, and names the range's total. */
    public function testTheAddedChartMarksTheRunningPeriodAndNamesTheTotal(): void
    {
        $html = $this->growth()->addedChartHtml('titles', 'month', false);

        self::assertStringContainsString('data-growth-chart="titles:month" hidden', $html);
        self::assertSame(1, substr_count($html, 'is-now'));
        self::assertSame(4, substr_count($html, '<a class="growth-chart__column"'));
        self::assertStringContainsString('12 titles in the range', $html);
        self::assertStringContainsString('<span class="growth-chart__axis-end">Oct 2026<b>3 titles</b></span>', $html);
        self::assertStringContainsString('data-chart-tip="Aug 2026 · 5 titles"', $html);
    }

    /** The line names its top over the plot and its floor beside it, and a column per point carries its tip. */
    public function testTheHistoryChartNamesItsScaleAndEachPoint(): void
    {
        $html = $this->growth()->historyChartHtml('titles', 'three_years', true);

        self::assertStringNotContainsString(' hidden', $html);
        self::assertSame(37, substr_count($html, 'class="growth-chart__hit"'));
        self::assertStringContainsString('<span class="growth-chart__scale">29 titles</span>', $html);
        // The floor sits a fifth of the span under the lowest point: 7 - (29 - 7) / 5.
        self::assertStringContainsString('<span class="growth-chart__ticks">2 titles</span>', $html);
        self::assertStringContainsString('<span class="growth-chart__axis-end">Oct 2026<b>29 titles</b></span>', $html);
    }

    public function testNoDatedBucketsDrawNothing(): void
    {
        $growth = LibraryGrowth::fromStats([], (int) strtotime(self::NOW), null, static fn(int $bytes): string => '', new DateFormatter());

        self::assertFalse($growth->hasData());
        self::assertSame([], $growth->historyPoints('titles', 'all'));
        self::assertSame([], $growth->busiestMonths(3));
    }
}
