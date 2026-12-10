<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\Library\EpisodeGuard\HeldEpisode;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlan;
use App\MediaServer\EpisodeOrders\EpisodeOrderRunner;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShowOrder;
use PHPUnit\Framework\TestCase;

/**
 * 491-REVIEW-OWNER-BATCH m491e item 1: a series in two Plex libraries over one folder, as Foster's
 * Home for Imaginary Friends is in Series KIDS and TV Shows, counts each file once, so the counts
 * agree with the list's filters, which show one library at a time. Libraries that hold files of
 * their own are counted apart, each under its library's name.
 */
final class EpisodeOrderPlanTest extends TestCase
{
    public function testTwoLibrariesOverTheSameFilesCountEachFileOnce(): void
    {
        $plan = self::plan([
            '900' => [self::file('1', '/tv/Show/S01E01.mkv', 'A', 'A', 'A'), self::file('2', '/tv/Show/S01E02.mkv', 'B', 'X', 'B'), self::file('3', '/tv/Show/S01E03.mkv', 'C', 'X', 'C')],
            '901' => [self::file('11', '/tv/Show/S01E01.mkv', 'A', 'A', 'A'), self::file('12', '/tv/Show/S01E02.mkv', 'B', 'X', 'B'), self::file('13', '/tv/Show/S01E03.mkv', 'C', 'X', 'C')],
        ]);

        self::assertSame(['' => ['stays_right' => 1, 'becomes_right' => 2]], $plan->countsByLibrary());
        self::assertSame(3, $plan->files());
        self::assertSame('1 stays right, 2 become right.', EpisodeOrderRunner::countsText($plan));
    }

    public function testLibrariesThatHoldFilesOfTheirOwnAreCountedEachUnderItsName(): void
    {
        $plan = self::plan([
            '900' => [self::file('1', '/tv/Show/S01E01.mkv', 'A', 'A', 'A'), self::file('2', '/tv/Show/S01E02.mkv', 'B', 'X', 'B')],
            '901' => [self::file('11', '/kids/Show/S01E01.mkv', 'A', 'X', 'A')],
        ]);

        self::assertSame(['Library 1' => ['stays_right' => 1, 'becomes_right' => 1], 'Library 2' => ['becomes_right' => 1]], $plan->countsByLibrary());
        self::assertSame(3, $plan->files());
        self::assertSame('In Library 1, 1 stays right, 1 becomes right. In Library 2, 1 becomes right.', EpisodeOrderRunner::countsText($plan));
    }

    public function testOneFileThatEndsApartInTwoLibrariesIsCountedInEach(): void
    {
        $plan = self::plan([
            '900' => [self::file('1', '/tv/Show/S01E01.mkv', 'A', 'A', 'A')],
            '901' => [self::file('11', '/tv/Show/S01E01.mkv', 'A', 'X', 'A')],
        ]);

        self::assertSame(['Library 1' => ['stays_right' => 1], 'Library 2' => ['becomes_right' => 1]], $plan->countsByLibrary());
        self::assertSame(1, $plan->files(), 'It is one file.');
    }

    public function testTheFilesNotRightAreCountedOnce(): void
    {
        $plan = self::plan([
            '900' => [self::file('1', '/tv/Show/S01E01.mkv', 'A', 'A', 'B'), self::file('2', '/tv/Show/S01E02.mkv', 'B', 'B', 'B')],
            '901' => [self::file('11', '/tv/Show/S01E01.mkv', 'A', 'A', 'B'), self::file('12', '/tv/Show/S01E02.mkv', 'B', 'B', 'B')],
        ]);

        self::assertSame(1, $plan->notRight());
    }

    /** @param array<array-key, list<PlannedEpisode>> $episodes */
    private static function plan(array $episodes): EpisodeOrderPlan
    {
        return new EpisodeOrderPlan(1, [self::show('900', '1'), self::show('901', '2')], 'tvdbDvd', $episodes);
    }

    /** A file at $path that holds $holds, which the server shows as $now and would show as $then. */
    private static function file(string $id, string $path, string $holds, string $now, string $then): PlannedEpisode
    {
        $names = ['A' => 'Deep Water', 'B' => 'Home Port', 'C' => 'Landfall', 'X' => 'Something Else'];

        return new PlannedEpisode(
            new ServerEpisode($id, 1, (int) $id, 'plex://' . $now, $names[$now], '2019-01-0' . (ord($now) % 9 + 1), ['tmdb' => [$now]], [$path]),
            new HeldEpisode($names[$holds], [$names[$holds]], ['2021-06-01'], ['tmdb' => [$holds]]),
            new ServerEpisode('', 1, (int) $id, 'plex://' . $then, $names[$then], '2019-01-0' . (ord($then) % 9 + 1), ['tmdb' => [$then]]),
            [$id],
        );
    }

    private static function show(string $remoteId, string $library): ServerShow
    {
        return new ServerShow($remoteId, 'plex://show/5d9c', 'Some Show', 2019, $library, 'Library ' . $library, '', [new ShowOrder('tvdbDvd', 'TheTVDB (DVD)')], 'tmdbAiring', null, 3);
    }
}
