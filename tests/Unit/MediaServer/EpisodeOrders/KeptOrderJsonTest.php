<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\MediaServer\EpisodeOrders\KeptOrderJson;
use App\MediaServer\EpisodeOrders\KeptOrderRead;
use App\MediaServer\EpisodeOrders\KeptOrderSummary;
use App\MediaServer\EpisodeOrders\OrderMarks;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShowOrder;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchState;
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
            '901' => [new ServerEpisode('6101', 0, 3, 'local://6101', 'Episode 3 ünïcode "quoted"')],
        ];
        $marks = new OrderMarks(['1' => 'Alex', 'abc' => 'Sam'], ['5101' => ['1' => new WatchState(true, 2, 1_700_000_100, 0, 7.5, 1_700_000_200)]], [new UnreadWatchAccount('Riley', 'Plex refused the token.', 'r1', true)]);
        $read = new KeptOrderRead('server-a', 1_764_000_000, $shows, $episodes, $marks, '1,abc,r1');

        $back = KeptOrderJson::read('server-a', 1_764_000_000, KeptOrderJson::shows($read->shows), KeptOrderJson::episodes($read->episodes), KeptOrderJson::marks($read->marks), '1,abc,r1');

        self::assertEquals($read, $back);
        self::assertSame($read->fingerprint(), $back?->fingerprint());
    }

    public function testAReadWithoutMarksKeepsNone(): void
    {
        $read = new KeptOrderRead('server-a', 5, [new ServerShow('900', 'plex://show/abc', 'Some Show', 2019, '1', 'Anime', '', [], 'tmdbAiring', null, 4, 'p')], [], null, null);

        self::assertNull(KeptOrderJson::marks(null));
        self::assertEquals($read, KeptOrderJson::read('server-a', 5, KeptOrderJson::shows($read->shows), KeptOrderJson::episodes([]), null, null));
    }

    public function testAStoredTextThatDoesNotReadIsNoRead(): void
    {
        self::assertNull(KeptOrderJson::read('server-a', 5, '{not json', '{}', null, null));
        self::assertNull(KeptOrderJson::read('server-a', 5, '[]', '{}', null, null), 'A read keeps at least one show.');
        self::assertNull(KeptOrderJson::read('server-a', 5, '[{"remoteId": 7}]', '{}', null, null), 'A show without its fields is no show.');
    }

    public function testTheFingerprintFollowsEveryShowAndNotTheirOrder(): void
    {
        $show = static fn(string $id, string $print): ServerShow => new ServerShow($id, 'plex://show/abc', 'Some Show', 2019, '1', 'Anime', '', [], 'tmdbAiring', null, 4, $print);
        $one = new KeptOrderRead('s', 1, [$show('900', 'a'), $show('901', 'b')], [], null, null);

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
