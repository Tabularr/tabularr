<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\Config\SettingsRegistry;
use App\Core\Database\Schema\RuntimeSchema;
use App\MediaServer\EpisodeOrders\KeptOrderRead;
use App\MediaServer\EpisodeOrders\KeptOrderRepository;
use App\MediaServer\EpisodeOrders\KeptOrderSummary;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShowOrder;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * runtime.db keeps one read per series and connection, a new read replaces the one before with its
 * summaries, a read of the same time adds to it, a listing counts only when it is as new as its
 * series, and a read past the keep limit is removed when another is kept.
 */
final class KeptOrderRepositoryTest extends LibraryMutationDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        (new RuntimeSchema())->ensure($this->db);
    }

    public function testAReadIsKeptAndFoundPerConnection(): void
    {
        $kept = $this->repository();
        self::assertNull($kept->find(2, 7)->getValue());

        self::assertTrue($kept->keep(2, 7, $this->read(1_000))->isSuccess());

        self::assertEquals($this->read(1_000), $kept->find(2, 7)->getValue());
        self::assertNull($kept->find(3, 7)->getValue(), 'Another connection keeps its own.');
        $state = $kept->states(2, [7, 8])->getValue();
        self::assertSame([7], array_keys($state));
        self::assertSame(['900', '901'], $state[7]->remoteIds);
        self::assertSame($this->read(1_000)->fingerprint(), $state[7]->fingerprint);
    }

    public function testANewReadReplacesTheSummariesAndTheSameReadKeepsThem(): void
    {
        $kept = $this->repository();
        $kept->keep(2, 7, $this->read(1_000))->getValue();
        $summary = new KeptOrderSummary('order:tvdbDvd', 2, 1, true, false);
        self::assertTrue($kept->summarize(2, 7, 1_000, 'best', $summary)->isSuccess());
        self::assertTrue($kept->summarize(2, 7, 999, 'library', $summary)->isSuccess(), 'A summary of an older read is dropped.');

        $kept->keep(2, 7, $this->read(1_000))->getValue();
        self::assertEquals(['best' => $summary], $kept->states(2, [7])->getValue()[7]->summaries, 'The same read adds and keeps its summaries.');

        $kept->keep(2, 7, $this->read(2_000))->getValue();
        self::assertSame([], $kept->states(2, [7])->getValue()[7]->summaries, 'A new read starts without them.');
    }

    public function testAListingCountsOnlyWhenItIsAsNewAsItsSeries(): void
    {
        $kept = $this->repository();
        $list = [new ServerEpisode('', 1, 1, 'plex://a', 'One')];
        $kept->keepListing(2, 'abc', 'tvdbDvd', 1_000, $list)->getValue();

        self::assertEquals($list, $kept->listing(2, 'abc', 'tvdbDvd', 1_000)->getValue());
        self::assertSame([], $kept->listing(2, 'abc', 'tvdbDvd', 1_001)->getValue(), 'A listing older than its series is not used.');
        self::assertSame([], $kept->listing(2, 'abc', 'tmdbAiring', 0)->getValue());
    }

    public function testForgettingASeriesAndTheKeepLimit(): void
    {
        $kept = $this->repository();
        $kept->keep(2, 7, $this->read(1_000))->getValue();
        $kept->keep(2, 8, $this->read(1_000))->getValue();
        $kept->keepListing(2, 'abc', 'tvdbDvd', 1_000, [new ServerEpisode('', 1, 1, 'plex://a', 'One')])->getValue();

        self::assertSame(1, $kept->forget(2, [7, 99])->getValue());
        self::assertNull($kept->find(2, 7)->getValue());

        $kept->keep(2, 9, $this->read(1_000 + SettingsRegistry::EPISODE_ORDER_READ_KEEP_SECONDS + 1))->getValue();
        self::assertNull($kept->find(2, 8)->getValue(), 'A read past the keep limit goes when another is kept.');
        self::assertSame([], $kept->listing(2, 'abc', 'tvdbDvd', 0)->getValue());
        self::assertNotNull($kept->find(2, 9)->getValue());
    }

    /**
     * The paths of the files each kept read of a connection holds, by series, which a sync compares
     * with the paths it sees, so a read of the old file names is forgotten after a rename.
     */
    public function testThePathsEachKeptReadHolds(): void
    {
        $kept = $this->repository();
        $kept->keep(2, 7, $this->read(1_000))->getValue();
        $kept->keep(3, 8, $this->read(1_000))->getValue();

        self::assertSame([7 => ['/data/a.mkv']], $kept->keptPaths(2)->getValue());
        self::assertSame([], $kept->keptPaths(4)->getValue());
    }

    /**
     * A rename forgets the kept reads of the series of the files it renamed, on every connection,
     * and keeps those of other series.
     */
    public function testForgettingTheSeriesOfFilesOnEveryConnection(): void
    {
        $this->seedTrack(7);
        $this->seedTrack(8);
        $kept = $this->repository();
        $kept->keep(2, 7, $this->read(1_000))->getValue();
        $kept->keep(3, 7, $this->read(1_000))->getValue();
        $kept->keep(2, 8, $this->read(1_000))->getValue();

        self::assertSame(2, $kept->forgetSeriesOf([7, 99])->getValue());
        self::assertNull($kept->find(2, 7)->getValue());
        self::assertNull($kept->find(3, 7)->getValue());
        self::assertNotNull($kept->find(2, 8)->getValue());
        self::assertSame(0, $kept->forgetSeriesOf([])->getValue());
    }

    public function testARowThatDoesNotReadBackIsNoRead(): void
    {
        $kept = $this->repository();
        $kept->keep(2, 7, $this->read(1_000))->getValue();
        $this->exec("UPDATE runtime.mediaserver_order_reads SET shows_json = '{broken'");

        self::assertNull($kept->find(2, 7)->getValue());
    }

    /**
     * A read of a series from Plex names the order each of its libraries follows, so it stores
     * that order as a full Plex pass does, in Plex's own id for the library: a show that offers
     * TheTVDB's aired order as `tvdbAiring` follows a library set to Alternate, `aired`. A first
     * scan reads no library setting, so on a new install this is often the first that names it.
     */
    public function testAReadStoresTheOrderEachLibraryFollows(): void
    {
        self::assertNotFalse($this->db->exec("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, title, library_type, last_walked_at, created_at, updated_at)
            VALUES (2, 'plex', '12', 'Anime Dual', 'show', '', '2026-12-05', '2026-12-05'), (2, 'plex', '13', 'Anime', 'show', '', '2026-12-05', '2026-12-05'), (3, 'plex', '12', 'Other', 'show', '', '2026-12-05', '2026-12-05')"));
        $alternate = new ServerShow('900', 'plex://show/abc', 'Ranma', 1989, '12', 'Anime Dual', '', [new ShowOrder('tmdbAiring', 'The Movie Database'), new ShowOrder('tvdbAiring', 'Deprecated - TheTVDB (Aired)')], 'tvdbAiring', null, 161, 'a');
        $tmdb = new ServerShow('901', 'plex://show/abc', 'Ranma', 1989, '13', 'Anime', '', [new ShowOrder('tmdbAiring', 'The Movie Database')], 'tmdbAiring', null, 161, 'b');

        $this->repository()->keep(2, 7, new KeptOrderRead('server-a', 1_000, [$alternate, $tmdb], []))->getValue();

        $stored = [];
        $rows = $this->db->query('SELECT connection_id, remote_library_id, episode_order FROM mediaserver_libraries ORDER BY connection_id, remote_library_id');
        while ($rows !== false && ($row = $rows->fetchArray(SQLITE3_NUM)) !== false) {
            $stored[] = $row;
        }
        self::assertSame([[2, '12', 'aired'], [2, '13', 'tmdbAiring'], [3, '12', null]], $stored);
    }

    private function read(int $at): KeptOrderRead
    {
        $show = static fn(string $id): ServerShow => new ServerShow($id, 'plex://show/abc', 'Some Show', 2019, '1', 'Anime', '', [], 'tmdbAiring', null, 4, 'print-' . $id);

        return new KeptOrderRead('server-a', $at, [$show('900'), $show('901')], ['900' => [new ServerEpisode('5101', 1, 1, 'plex://a', 'One', paths: ['/data/a.mkv'])]]);
    }

    private function repository(): KeptOrderRepository
    {
        return new KeptOrderRepository($this->main, $this->logger, $this->factory);
    }
}
