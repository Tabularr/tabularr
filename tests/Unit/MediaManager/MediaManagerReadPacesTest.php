<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use App\MediaManager\MediaManagerPassTiming;
use App\MediaManager\MediaManagerReadPace;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;

/**
 * A Lidarr pass measures its connection's pace in three parts, an artist, an album, and the
 * artist list, and the pace prices a later pass of other counts by the same parts.
 */
final class MediaManagerReadPacesTest extends TestCase
{
    /**
     * Guest 928's scan owed 46 albums of 4 artists and read the artist list, and its Lidarr step
     * took about 0.55 s. Timed as 0.10 s of list and 0.30 s of album reads, the other 0.15 s is
     * the four artists' part, and the pace prices the same pass back at its own time.
     */
    public function testAPassMeasuresAnArtistAnAlbumAndTheListApart(): void
    {
        $clock = new SettableMonotonicClock();
        $timing = new MediaManagerPassTiming($clock->now(...));

        $listStarted = $timing->mark();
        $clock->advance(0.10);
        $timing->artistListRead($listStarted);
        foreach ([12, 12, 11, 11] as $albums) {
            $timing->artistWalked();
            $clock->advance(0.0375);
            $albumsStarted = $timing->mark();
            $clock->advance(0.30 * $albums / 46);
            $timing->albumsRead($albums, $albumsStarted);
        }
        $pace = $timing->pace();

        self::assertNotNull($pace);
        self::assertSame(37_500, $pace->artistMicroseconds);
        self::assertSame(6_522, $pace->albumMicroseconds);
        self::assertSame(100_000, $pace->artistListMicroseconds);
        self::assertEqualsWithDelta(0.55, $pace->seconds(4, 46, true, 1_450_000), 0.001);
        self::assertEqualsWithDelta(0.45, $pace->seconds(4, 46, false, 1_450_000), 0.001, 'A pass that owes no list reads none.');
    }

    /**
     * A pass that walked no artist measures nothing, and one that read no list prices a list a
     * later pass reads at the type's constant, the 1.45 s measured on a Lidarr of thousands of artists.
     */
    public function testAPartNoPassMeasuredKeepsTheConstant(): void
    {
        $clock = new SettableMonotonicClock();
        self::assertNull((new MediaManagerPassTiming($clock->now(...)))->pace());

        $timing = new MediaManagerPassTiming($clock->now(...));
        $timing->artistWalked();
        $albumsStarted = $timing->mark();
        $clock->advance(0.139);
        $timing->albumsRead(1, $albumsStarted);
        $pace = $timing->pace();

        self::assertNotNull($pace);
        self::assertSame(0, $pace->artistListMicroseconds);
        self::assertEqualsWithDelta(0.139 + 1.45, $pace->seconds(1, 1, true, 1_450_000), 0.001);
    }

    /** A type with two connections is priced at the slower of them in each part. */
    public function testTheSlowerConnectionPricesEachPart(): void
    {
        $slower = (new MediaManagerReadPace(10, 300, 0))->slowerOf(new MediaManagerReadPace(20, 100, 5));

        self::assertSame([20, 300, 5], [$slower->artistMicroseconds, $slower->albumMicroseconds, $slower->artistListMicroseconds]);
    }
}
