<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\LibraryTotals;
use PHPUnit\Framework\TestCase;

/** The sums of All Libraries and what its caption says about their age and what they leave out. */
final class LibraryTotalsTest extends TestCase
{
    public function testEachFigureAddsTheLibrariesThatHaveStatistics(): void
    {
        $totals = LibraryTotals::of([
            ['name' => 'Movies', 'stats' => self::stats(10, '2026-11-24T10:00:00+00:00')],
            ['name' => 'Music', 'stats' => null],
            ['name' => 'TV Shows', 'stats' => self::stats(5, '2026-11-24T10:00:00+00:00')],
        ]);

        self::assertSame(
            [3, 2, 15, 30, 45, 60, 75, 90, ['Music']],
            [$totals->libraries, $totals->measured, $totals->titles, $totals->files, $totals->folders, $totals->bytes, $totals->recentFiles, $totals->missingMediaInfo, $totals->unmeasured],
        );
    }

    public function testLibrariesMeasuredTogetherShowOneTime(): void
    {
        self::assertSame('statistics 10:00', self::age([self::stats(1, '2026-11-24T10:00:10+00:00'), self::stats(1, '2026-11-24T10:00:50+00:00')]));
    }

    /** The figures are no newer than the oldest of them, whichever library holds it. */
    public function testLibrariesMeasuredApartShowTheOldestTime(): void
    {
        $older = self::stats(1, '2026-11-24T08:00:00+00:00');
        $newer = self::stats(1, '2026-11-24T10:00:00+00:00');

        self::assertSame('oldest statistics 08:00', self::age([$older, $newer]));
        self::assertSame('oldest statistics 08:00', self::age([$newer, $older]));
    }

    /** A later clock time with an offset can be the older moment, so the moments are compared. */
    public function testAnOffsetDoesNotMakeATimeOlder(): void
    {
        self::assertSame('oldest statistics 09:00', self::age([self::stats(1, '2026-11-24T10:00:00+00:00'), self::stats(1, '2026-11-24T11:00:00+02:00')]));
    }

    public function testSomeStaleLibrariesAreCountedAndAllOfThemAreNot(): void
    {
        $fresh = self::stats(1, '2026-11-24T10:00:00+00:00');
        $stale = self::stats(1, '2026-11-24T10:00:00+00:00', true);

        self::assertSame('statistics 10:00 (1 stale)', self::age([$fresh, $stale]));
        self::assertSame('statistics 10:00 (stale)', self::age([$stale, $stale]));
    }

    public function testLibrariesWithNoStatisticsAreLeftOutByName(): void
    {
        $totals = LibraryTotals::of([
            ['name' => 'Movies', 'stats' => self::stats(1, '2026-11-24T10:00:00+00:00')],
            ['name' => 'Music', 'stats' => null],
            ['name' => 'Kids', 'stats' => null],
        ]);

        self::assertSame('statistics of 1 of 3 libraries, 10:00', $totals->age(self::time(...)));
        self::assertSame('No statistics yet: Music and Kids', $totals->unmeasuredNote());
    }

    public function testALeftOutLibraryKeepsTheOldestTimeAndTheStaleCount(): void
    {
        self::assertSame('statistics of 2 of 3 libraries, oldest 08:00 (1 stale)', self::age([
            self::stats(1, '2026-11-24T08:00:00+00:00', true),
            null,
            self::stats(1, '2026-11-24T10:00:00+00:00'),
        ]));
    }

    public function testNoLibraryWithStatisticsSaysSoOnce(): void
    {
        $totals = LibraryTotals::of([['name' => 'Movies', 'stats' => null]]);

        self::assertSame(0, $totals->measured);
        self::assertSame('no statistics yet', $totals->age(self::time(...)));
        self::assertSame('', $totals->unmeasuredNote());
    }

    public function testEveryLibraryMeasuredLeavesNoNote(): void
    {
        self::assertSame('', LibraryTotals::of([['name' => 'Movies', 'stats' => self::stats(1, '2026-11-24T10:00:00+00:00')]])->unmeasuredNote());
    }

    /** @param list<array{title_count: int, file_count: int, folder_count: int, total_size_bytes: int, recently_added_30d: int, missing_mediainfo_count: int, computed_at: string, stale: bool}|null> $stats */
    private static function age(array $stats): string
    {
        $libraries = array_map(
            static fn(?array $one, int $index): array => ['name' => 'Library ' . $index, 'stats' => $one],
            $stats,
            array_keys($stats),
        );

        return LibraryTotals::of($libraries)->age(self::time(...));
    }

    private static function time(string $computedAt): string
    {
        return gmdate('H:i', (int) strtotime($computedAt));
    }

    /** @return array{title_count: int, file_count: int, folder_count: int, total_size_bytes: int, recently_added_30d: int, missing_mediainfo_count: int, computed_at: string, stale: bool} */
    private static function stats(int $unit, string $computedAt, bool $stale = false): array
    {
        return [
            'title_count' => $unit,
            'file_count' => 2 * $unit,
            'folder_count' => 3 * $unit,
            'total_size_bytes' => 4 * $unit,
            'recently_added_30d' => 5 * $unit,
            'missing_mediainfo_count' => 6 * $unit,
            'computed_at' => $computedAt,
            'stale' => $stale,
        ];
    }
}
