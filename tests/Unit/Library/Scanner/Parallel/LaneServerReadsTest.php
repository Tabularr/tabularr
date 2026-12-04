<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner\Parallel;

use App\Library\Scanner\Parallel\LaneServerReads;
use App\MediaServer\Support\MediaServerSyncStats;
use PHPUnit\Framework\TestCase;

/**
 * What a media server lane read of each connection survives the trip through the lane's summary,
 * so the scan's settle closes a first fill only where the lane read a server library.
 */
final class LaneServerReadsTest extends TestCase
{
    public function testTheReadsOfAPassSurviveTheSummary(): void
    {
        $read = new MediaServerSyncStats();
        $read->noteReadFolders(['/media/tv', '/media/anime']);
        $failed = new MediaServerSyncStats();
        $failed->noteReadFolders([MediaServerSyncStats::EVERY_FOLDER]);
        $failed->incrementPagesFailed();

        $reads = LaneServerReads::fromStats(['plex-1' => $read, 7 => $failed]);
        $carried = LaneServerReads::fromArray(json_decode((string) json_encode($reads->toArray()), true));

        self::assertSame($reads->byConnection, $carried->byConnection);
        self::assertSame(['/media/tv', '/media/anime'], $carried->byConnection['plex-1']['read']);
        self::assertSame(0, $carried->byConnection['plex-1']['pagesFailed']);
        self::assertSame([0, 1], array_column($carried->byConnection, 'pagesFailed'), 'a key that reads as a number stays a config key');
        self::assertSame([['/media/tv', '/media/anime'], [MediaServerSyncStats::EVERY_FOLDER]], array_column($carried->byConnection, 'read'));
    }

    public function testASummaryWithNoReadsOrAMalformedValueCarriesNone(): void
    {
        self::assertSame([], LaneServerReads::fromArray(null)->byConnection);
        self::assertSame([], LaneServerReads::fromArray('servers')->byConnection);
        self::assertSame(
            ['jf' => ['read' => [], 'pagesFailed' => 0, 'failedFolders' => null]],
            LaneServerReads::fromArray(['jf' => ['read' => 'x', 'failedFolders' => 'y'], 'bad' => 3])->byConnection,
        );
    }
}
