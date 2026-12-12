<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\MediaServer\EpisodeOrders\KeptOrderJson;
use App\MediaServer\EpisodeOrders\KeptOrderRead;
use App\MediaServer\EpisodeOrders\KeptOrderSummary;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShowOrder;
use PHPUnit\Framework\TestCase;

/**
 * What the Set Episode Order in Plex dialog keeps of a read comes back as it was read, so a kept
 * read draws the same row as the read did, and a stored text that does not read is no read at all.
 */
final class KeptOrderJsonTest extends TestCase
{
    public function testAReadComesBackAsItWasKept(): void
    {
        $shows = [
            new ServerShow('900', 'plex://show/abc', 'Some Show', 2019, '1', 'Anime', 'tvdbDvd', [new ShowOrder('tmdbAiring', 'The Movie Database', 'aired'), new ShowOrder('tmdbGroup-62e3', 'Intended Order', '62e3')], 'tvdbAiring', 1_700_000_000, 4, 'print-900'),
            new ServerShow('901', 'plex://show/abc', 'Some Show', null, '2', 'Anime 4K', '', [], '', null, 0, 'print-901'),
        ];
        $episodes = [
            '900' => [new ServerEpisode('5101', 1, 1, 'plex://a', 'Pilot', '2019-01-02', ['tvdb' => ['11', '12']], ['/data/Some Show/S01E01.mkv', '/data/Some Show/S01E01.part2.mkv'])],
            '901' => [new ServerEpisode('6101', 0, 3, 'local://6101', 'Episode 3 ünïcode "quoted"'), new ServerEpisode('jf-1', 4, 1, 'local://jf-1', 'Swimming', null, ['imdb' => ['tt6806392']], [], true)],
        ];
        $read = new KeptOrderRead('server-a', 1_764_000_000, $shows, $episodes);

        $back = KeptOrderJson::read('server-a', 1_764_000_000, KeptOrderJson::shows($read->shows), KeptOrderJson::episodes($read->episodes));

        self::assertEquals($read, $back);
        self::assertSame($read->fingerprint(), $back?->fingerprint());
    }

    /**
     * A read kept with Plex's mark in an order's name and no stopped flag comes back with Plex's name
     * and the flag, whether the show lists the library's order under the library's id `aired`, as a
     * show Plex scanned and did not refresh does, or under `tvdbAiring`, as a refreshed show does, so
     * Order Now reads "Deprecated - TheTVDB (Aired), the library's default" with "Not updated"
     * under it.
     */
    public function testAnOrderKeptWithPlexsMarkComesBackWithPlexsNameAndTheMark(): void
    {
        foreach (['aired', 'tvdbAiring'] as $listedAs) {
            $kept = '[{"remoteId":"900","guid":"plex://show/abc","title":"Some Show","year":2019,"libraryId":"1","libraryName":"Anime","orderId":"",'
                . '"orders":[["tmdbAiring","The Movie Database (Aired)","aired",false],["' . $listedAs . '","Deprecated - TheTVDB (Aired)","",false]],'
                . '"libraryOrderId":"' . $listedAs . '","refreshedAt":null,"episodes":4,"fingerprint":"print-900"}]';

            $show = KeptOrderJson::read('server-a', 5, $kept, '{}')->shows[0] ?? null;

            self::assertInstanceOf(ServerShow::class, $show, $listedAs);
            self::assertSame('Deprecated - TheTVDB (Aired), the library\'s default', $show->orderNameFirst(''), $listedAs);
            self::assertTrue($show->noLongerUpdated(''), $listedAs);
            self::assertSame(['The Movie Database (Aired)', false], [$show->orders[0]->name, $show->orders[0]->stopped], $listedAs);
        }
    }

    public function testAReadWithoutEpisodesKeepsItsShows(): void
    {
        $read = new KeptOrderRead('server-a', 5, [new ServerShow('900', 'plex://show/abc', 'Some Show', 2019, '1', 'Anime', '', [], 'tmdbAiring', null, 4, 'p')], []);

        self::assertEquals($read, KeptOrderJson::read('server-a', 5, KeptOrderJson::shows($read->shows), KeptOrderJson::episodes([])));
    }

    public function testAStoredTextThatDoesNotReadIsNoRead(): void
    {
        self::assertNull(KeptOrderJson::read('server-a', 5, '{not json', '{}'));
        self::assertNull(KeptOrderJson::read('server-a', 5, '[]', '{}'), 'A read keeps at least one show.');
        self::assertNull(KeptOrderJson::read('server-a', 5, '[{"remoteId": 7}]', '{}'), 'A show without its fields is no show.');
    }

    public function testTheFingerprintFollowsEveryShowAndNotTheirOrder(): void
    {
        $show = static fn(string $id, string $print): ServerShow => new ServerShow($id, 'plex://show/abc', 'Some Show', 2019, '1', 'Anime', '', [], 'tmdbAiring', null, 4, $print);
        $one = new KeptOrderRead('s', 1, [$show('900', 'a'), $show('901', 'b')], []);

        self::assertSame($one->fingerprint(), KeptOrderRead::fingerprintOf(['901' => 'b', '900' => 'a']));
        self::assertNotSame($one->fingerprint(), KeptOrderRead::fingerprintOf(['900' => 'a', '901' => 'c']), 'A changed show changes it.');
        self::assertNotSame($one->fingerprint(), KeptOrderRead::fingerprintOf(['900' => 'a']), 'A show gone changes it.');
        self::assertSame(['900', '901'], $one->remoteIds());
    }

    public function testASummaryComesBackAsItWasKept(): void
    {
        $summary = new KeptOrderSummary('order:tvdbDvd', 3, 2, true, false);

        self::assertEquals(['best' => $summary], KeptOrderJson::summaries(KeptOrderJson::summariesText(['best' => $summary])));
        self::assertSame([], KeptOrderJson::summaries('nonsense'));
    }
}
