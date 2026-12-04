<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\CompareSeasonsRow;
use PHPUnit\Framework\TestCase;

/**
 * The season table of Different Seasons, in the shape the Episode Matching area's season table draws: every
 * season in a column of its own, the rows in one order, and each row named by the keys of the
 * comparison picker, so the picker marks where the TMDB order that fits best differs from TheTVDB's.
 */
final class CompareSeasonsRowTest extends TestCase
{
    public function testEverySeasonHasAColumnAndTheRowsKeepOneOrder(): void
    {
        $table = self::row(
            disk: [1 => 25, 2 => 25, 3 => 28],
            tmdb: [0 => 20, 1 => 26, 2 => 24, 3 => 31],
            tvdb: [0 => 21, 1 => 25, 2 => 25, 3 => 29],
        )->seasonTable();

        self::assertSame([0, 1, 2, 3], $table['seasons']);
        self::assertSame(['On Disk', 'TMDB Aired', 'TVDB Aired'], array_column($table['rows'], 'label'));
        self::assertSame([['disk'], ['tmdb', 'best', 'used'], ['tvdb']], array_column($table['rows'], 'keys'), 'With no other order kept, the order Tabularr uses is the one that fits best.');
        self::assertSame([false, true, false], array_column($table['rows'], 'best'));
        self::assertSame([0, 25, 25, 28], $table['rows'][0]['cells'], 'A season with no files counts none.');
        self::assertSame([20, 26, 24, 31], $table['rows'][1]['cells']);
    }

    public function testTheKeptOrderWithMostFilesAtTheirNumberFitsBest(): void
    {
        $table = self::row(
            disk: [1 => 12, 2 => 12],
            tmdb: [1 => 24],
            tvdb: [1 => 12, 2 => 13],
            orders: [['name' => 'Seasons', 'seasons' => [1 => 12, 2 => 12], 'atNumber' => 24], ['name' => 'Aired', 'seasons' => [1 => 23], 'atNumber' => 12]],
        )->seasonTable();

        self::assertSame(['On Disk', 'TMDB Aired', 'TMDB Seasons', 'TVDB Aired'], array_column($table['rows'], 'label'), 'The order Tabularr uses comes first, and a kept order of the same name is not listed twice.');
        self::assertSame([['disk'], ['tmdb', 'used'], ['best'], ['tvdb']], array_column($table['rows'], 'keys'));
        self::assertSame([24, 0], $table['rows'][1]['cells'], 'The seasons Tabularr keeps for the order it uses win over a kept copy of it.');
        self::assertSame([1, 2], $table['seasons'], 'A season no row lists an episode in has no column.');
    }

    /**
     * The row of the TMDB order Tabularr uses answers to `used` whatever its name, because
     * Different Seasons lists a series by that order, and a table whose order that fits best
     * agrees with TheTVDB names it to say why the series is listed.
     */
    public function testTheOrderTabularrUsesAnswersToItsOwnKey(): void
    {
        $table = self::row(
            disk: [1 => 12, 2 => 12],
            tmdb: [1 => 24],
            tvdb: [1 => 12, 2 => 12],
            orders: [['name' => 'Seasons', 'seasons' => [1 => 12, 2 => 12], 'atNumber' => 24]],
            tmdbOrder: 'DVD',
        )->seasonTable();

        self::assertSame(['On Disk', 'TMDB DVD', 'TMDB Seasons', 'TVDB Aired'], array_column($table['rows'], 'label'));
        self::assertSame([['disk'], ['used'], ['best'], ['tvdb']], array_column($table['rows'], 'keys'));
    }

    /**
     * The figure that orders Different Seasons is the count the page shows above a table before
     * a person changes the comparison picker: the seasons in which TheTVDB's order and the TMDB
     * order that fits best hold different numbers of episodes, where a season only one of them
     * lists differs too, and the specials are left out.
     */
    public function testTheSeasonsThatDifferAreCountedAgainstTheTmdbOrderThatFitsBest(): void
    {
        self::assertSame(3, self::row(disk: [], tmdb: [0 => 20, 1 => 26, 2 => 24, 3 => 31], tvdb: [0 => 21, 1 => 25, 2 => 25, 3 => 29])->differingSeasons());
        self::assertSame(2, self::row(disk: [], tmdb: [1 => 20], tvdb: [1 => 10, 2 => 10])->differingSeasons(), 'A season only TVDB lists differs.');
        self::assertSame(0, self::row(disk: [1 => 9, 3 => 4], tmdb: [1 => 9], tvdb: [1 => 9])->differingSeasons(), 'A season only On Disk holds is not a difference between the two sites.');
        self::assertSame(
            1,
            self::row(disk: [], tmdb: [1 => 24], tvdb: [1 => 12, 2 => 13], orders: [['name' => 'Seasons', 'seasons' => [1 => 12, 2 => 12], 'atNumber' => 24]])->differingSeasons(),
            'A kept order with more files at their number fits best, so the count is against it and not against the order Tabularr uses.',
        );
    }

    /**
     * The series in which the most seasons differ come first, and series that tie keep the order
     * they came in, which is by name.
     */
    public function testRankedPutsTheSeriesWithTheMostSeasonsThatDifferFirstAndKeepsTiesInTheirOrder(): void
    {
        $rows = [
            self::row(disk: [], tmdb: [1 => 10, 2 => 11], tvdb: [1 => 10, 2 => 10], id: 1),
            self::row(disk: [], tmdb: [1 => 12, 2 => 8, 3 => 11], tvdb: [1 => 10, 2 => 10, 3 => 10], id: 2),
            self::row(disk: [], tmdb: [1 => 20], tvdb: [1 => 10, 2 => 10], id: 3),
            self::row(disk: [], tmdb: [1 => 5, 2 => 6, 3 => 4], tvdb: [1 => 5, 2 => 5, 3 => 5], id: 4),
            self::row(disk: [], tmdb: [0 => 9, 1 => 10, 2 => 11], tvdb: [0 => 3, 1 => 10, 2 => 10], id: 5),
        ];

        self::assertSame([2, 3, 4, 1, 5], array_map(static fn(CompareSeasonsRow $row): int => $row->titleId, CompareSeasonsRow::ranked($rows)));
    }

    public function testWithOnDiskKeepsEverythingElse(): void
    {
        $row = self::row(disk: [], tmdb: [1 => 24], tvdb: [1 => 12, 2 => 12], id: 7)->withOnDisk([1 => 12, 2 => 11]);

        self::assertSame(7, $row->titleId);
        self::assertSame([1 => 12, 2 => 11], $row->onDisk);
        self::assertSame([24, 0], $row->seasonTable()['rows'][1]['cells']);
    }

    /**
     * @param array<int, int> $disk
     * @param array<int, int> $tmdb
     * @param array<int, int> $tvdb
     * @param list<array{name: string, seasons: array<int, int>, atNumber: ?int}> $orders
     */
    private static function row(array $disk, array $tmdb, array $tvdb, array $orders = [], int $id = 1, string $tmdbOrder = 'Aired'): CompareSeasonsRow
    {
        return new CompareSeasonsRow($id, 'Elena of Avalor', 2016, '', '1', '', '2', '', '', '', $disk, $tmdb, $tmdbOrder, $tvdb, 'Aired', $orders);
    }
}
