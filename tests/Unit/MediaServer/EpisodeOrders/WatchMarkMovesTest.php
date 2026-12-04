<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\WatchMarkMoves;
use PHPUnit\Framework\TestCase;

/** Where Plex carries the watch marks of a show in an order change. */
final class WatchMarkMovesTest extends TestCase
{
    public function testAGuidThatALaterSeasonStillHoldsCarriesBothMarksAlong(): void
    {
        // Samurai Jack to TheTVDB's order, as Plex 1.43.3 did it: S03E11's mark went to S04E04.
        $origins = WatchMarkMoves::origins(
            [self::episode('a', 3, 11, 'x'), self::episode('b', 4, 4, 'y')],
            ['a' => 'y', 'b' => 'z'],
        );

        self::assertSame(['a' => [], 'b' => ['b', 'a']], $origins);
    }

    public function testEpisodesThatTradePlacesInOneSeasonKeepTheirMarks(): void
    {
        $origins = WatchMarkMoves::origins(
            [self::episode('a', 1, 1, 'x'), self::episode('b', 1, 2, 'y'), self::episode('c', 2, 1, 'z')],
            ['a' => 'y', 'b' => 'x', 'c' => 'z'],
        );

        self::assertSame(['a' => ['a'], 'b' => ['b'], 'c' => ['c']], $origins);
    }

    public function testAGuidAnEarlierSeasonGaveUpIsFree(): void
    {
        $origins = WatchMarkMoves::origins(
            [self::episode('a', 1, 1, 'x'), self::episode('b', 2, 1, 'y')],
            ['a' => 'w', 'b' => 'x'],
        );

        self::assertSame(['a' => ['a'], 'b' => ['b']], $origins);
    }

    public function testAnEpisodeThatBecomesUnmatchedKeepsItsMark(): void
    {
        self::assertSame(['7' => ['7']], WatchMarkMoves::origins([self::episode('7', 1, 1, 'x')], ['7' => 'local://7']));
    }

    private static function episode(string $id, int $season, int $number, string $guid): ServerEpisode
    {
        return new ServerEpisode($id, $season, $number, $guid, '');
    }
}
