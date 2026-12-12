<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\Library\EpisodeGuard\HeldEpisode;
use App\MediaServer\EpisodeOrders\OrderShown;
use App\MediaServer\EpisodeOrders\OrderWaitingFile;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ShownAs;
use PHPUnit\Framework\TestCase;

/**
 * What a read of Jellyfin or Emby after Set Episode Order says of each file. A file the server shows
 * as the episode the order lists at its number leaves the wait, though the server holds it under no
 * GUID of a provider, and only a file the server shows otherwise waits for the follow-up reads,
 * whose last one warns about it (lab guest 1165, 2026-12-11: a false warning for 19-2 S04E01 to S04E08).
 */
final class OrderShownTest extends TestCase
{
    public function testAJellyfinFileWithAnImdbIdAloneDoesNotWait(): void
    {
        $now = new ServerEpisode('jf-1', 4, 1, 'local://jf-1', 'Swimming', '2017-08-07', ['imdb' => ['tt6806392']], byFile: true);
        $planned = self::planned($now);

        self::assertSame(ShownAs::Unknown, $planned->shownNow, 'Jellyfin shows only an IMDb ID, which no proved match names, so the dialog cannot tell.');
        self::assertFalse($planned->changes(), 'The dialog counts no change for it.');
        self::assertSame([], OrderShown::of('Jellyfin', [$planned], [$now])->waiting);
        self::assertTrue(self::waiting($planned)->shownIn($now), 'A follow-up read finds it shown.');
    }

    public function testAnEmbyFileWithNoIdDoesNotWait(): void
    {
        $now = new ServerEpisode('em-1', 4, 1, 'local://em-1', '19-2 (2014) - S04E01 - [AMZN CMv2][WEBDL-1080p][EAC3 2.0][x265] - Swimming -QOQ', byFile: true);
        $planned = self::planned($now);

        self::assertSame([], OrderShown::of('Emby', [$planned], [$now])->waiting);
        self::assertTrue(self::waiting($planned)->shownIn($now));
    }

    public function testAFileTheServerShowsAsAnotherEpisodeStillWaitsAndIsWarnedAbout(): void
    {
        $before = new ServerEpisode('jf-1', 4, 1, 'local://jf-1', 'Swimming', '2017-08-07', ['imdb' => ['tt6806392']], byFile: true);
        $planned = self::planned($before);
        $after = new ServerEpisode('jf-1', 4, 1, 'tvdb://6142002', 'Driveby', '2017-08-14', ['tvdb' => ['6142002'], 'imdb' => ['tt6806406']], byFile: true);

        $shown = OrderShown::of('Jellyfin', [$planned], [$after]);

        self::assertCount(1, $shown->waiting);
        self::assertSame('Jellyfin still shows 1 file elsewhere than its list of this order puts it: S04E01 Swimming', $shown->stillText());
        self::assertFalse(self::waiting($planned)->shownIn($after));
    }

    private static function planned(ServerEpisode $now): PlannedEpisode
    {
        $held = new HeldEpisode('Swimming', ['Swimming'], ['2017-08-07'], ['tvdb' => ['6142001'], 'imdb' => ['tt6806392']], provedIds: ['tvdb' => ['6142001']]);
        $then = new ServerEpisode('', 4, 1, 'tvdb://6142001', 'Swimming', '2017-08-07', ['tvdb' => ['6142001']]);

        return new PlannedEpisode($now, $held, $then, [$now->remoteId], true);
    }

    /** The file as a follow-up keeps it, whichever way the server showed it right after the change. */
    private static function waiting(PlannedEpisode $planned): OrderWaitingFile
    {
        $file = OrderWaitingFile::of($planned);
        self::assertNotNull($file);

        return $file;
    }
}
