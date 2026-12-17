<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Repositories;

use App\MediaServer\MediaServerService;
use App\MediaServer\Repositories\MediaServerTitleRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\MediaServerSatelliteDatabase;

/** @phpstan-import-type MediaServerShowOrder from MediaServerTitleRepository */
final class MediaServerTitleRepositoryTest extends TestCase
{
    use AssertsResults;
    use MediaServerSatelliteDatabase;

    private string $now = '2026-07-10 00:00:00';

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
    }

    public function testUpsertTitleRoundTripsArtworkFlagsIncludingUnknown(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex')");
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Movie', '{$this->now}', '{$this->now}')");

        self::assertSucceeded($this->titles()->upsertTitle(1, MediaServerService::from('plex'), 1, ['remote_id' => '99', 'artwork_flags' => 5], $this->now));
        self::assertSame('5', $this->scalar('SELECT artwork_flags FROM mediaserver_titles WHERE remote_id = 99'));

        self::assertSucceeded($this->titles()->upsertTitle(1, MediaServerService::from('plex'), 1, ['remote_id' => '99'], $this->now));
        self::assertSame(
            1,
            $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles WHERE remote_id = 99 AND artwork_flags IS NULL'),
            'An absent claim must round-trip as unknown, not zero.',
        );
    }

    /**
     * A listing carries no preferences, so its write keeps the stored order, and the enrichment
     * of an item that has them writes the order only when it differs.
     */
    public function testAListingKeepsTheStoredEpisodeOrderAndTheEnrichmentWritesAChangedOne(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex')");
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Show', '{$this->now}', '{$this->now}')");
        $plex = MediaServerService::from('plex');
        $order = ['episode_order' => 'alternate', 'episode_order_group' => 'g1', 'remote_episode_order' => 'tmdbGroup-g1', 'remote_episode_order_name' => 'The Movie Database (Seasons)', 'remote_episode_orders_json' => '[{"id":"tmdbGroup-g1"}]'];
        $none = ['episode_order' => null, 'episode_order_group' => null, 'remote_episode_order' => null, 'remote_episode_order_name' => null, 'remote_episode_orders_json' => null];
        $stored = fn(): mixed => $db->querySingle('SELECT episode_order, episode_order_group, remote_episode_order, remote_episode_order_name, remote_episode_orders_json FROM mediaserver_titles', true);

        self::assertSucceeded($this->titles()->upsertTitle(1, $plex, 1, ['remote_id' => '99', 'keeps_episode_order' => true], $this->now));
        self::assertSame($none, $stored());
        $this->enrichOrder($order, '2026-07-11 00:00:00');
        self::assertSame($order, $stored());
        self::assertSucceeded($this->titles()->upsertTitle(1, $plex, 1, ['remote_id' => '99', 'keeps_episode_order' => true], '2026-07-12 00:00:00'));
        $this->enrichOrder(null, '2026-07-12 00:00:00');
        $this->enrichOrder($order, '2026-07-13 00:00:00');
        self::assertSame($order, $stored());
        self::assertSame('2026-07-11 00:00:00', $this->scalar('SELECT updated_at FROM mediaserver_titles'), 'An unchanged order writes nothing.');

        $this->enrichOrder(['remote_episode_order_name' => 'The Movie Database (Parts)'] + $order, '2026-07-14 00:00:00');
        self::assertSame('2026-07-14 00:00:00', $this->scalar('SELECT updated_at FROM mediaserver_titles'));
        self::assertSucceeded($this->titles()->upsertTitle(1, $plex, 1, ['remote_id' => '99', 'keeps_episode_order' => false] + $none, '2026-07-15 00:00:00'));
        self::assertSame($none, $stored(), 'A show back on its library\'s order holds none.');
    }

    /** @param MediaServerShowOrder|null $order */
    private function enrichOrder(?array $order, string $now): void
    {
        $this->titles()->updateTitleEnrichment(1, '99', [
            'rating_imdb' => null, 'rating_tmdb' => null, 'rating_rt_critic' => null, 'rating_rt_audience' => null,
            'genres' => [], 'labels' => [], 'collections' => [],
        ], $now, $order);
    }

    /**
     * A Plex listing carries no Label[], so the walk writes `labels` as null until the
     * enrichment reads them. The stored labels stay, because the tag sync reads them as which
     * titles carry each label, and an empty list would read as every label removed.
     */
    /**
     * m527a: a Plex item matched to another show takes that show's GUID and title at once, but keeps
     * the IDs of the show before until Plex reads the new show's metadata, which a Plex that cannot
     * reach its metadata service never does. Such a write keeps the GUID and the title the IDs came
     * with, so Set Episode Order still sees that the item moved and the title takes no other show's
     * name, and a write with other IDs, or the same title under a new GUID, writes them as usual.
     */
    public function testAPlexItemUnderAnotherGuidAndTitleWithTheIdsBeforeKeepsItsGuidAndTitle(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex')");
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Show', '{$this->now}', '{$this->now}')");
        $plex = MediaServerService::from('plex');
        $ids = ['tmdb_id' => 230372, 'tvdb_id' => 440261, 'imdb_id' => 'tt27688981'];
        $stored = fn(): array => array_values((array) $db->querySingle("SELECT guid, title, tmdb_id FROM mediaserver_titles WHERE remote_id = '99'", true));

        self::assertSucceeded($this->titles()->upsertTitle(1, $plex, 1, ['remote_id' => '99', 'guid' => 'plex://show/aaaa', 'title' => 'Absolute Beginners'] + $ids, $this->now));
        self::assertSucceeded($this->titles()->upsertTitle(1, $plex, 1, ['remote_id' => '99', 'guid' => 'plex://show/bbbb', 'title' => '2 Broke Girls'] + $ids, $this->now));
        self::assertSame(['plex://show/aaaa', 'Absolute Beginners', 230372], $stored(), 'The IDs are the show before\'s, so the GUID and title they came with stay.');
        self::assertSucceeded($this->titles()->upsertTitle(1, $plex, 1, ['remote_id' => '99', 'guid' => 'plex://show/bbbb', 'title' => '2 Broke Girls'] + $ids, $this->now));
        self::assertSame(['plex://show/aaaa', 'Absolute Beginners', 230372], $stored(), 'A later sync keeps them too.');

        self::assertSucceeded($this->titles()->upsertTitle(1, $plex, 1, ['remote_id' => '99', 'guid' => 'plex://show/bbbb', 'title' => '2 Broke Girls', 'tmdb_id' => 39340, 'tvdb_id' => 248741, 'imdb_id' => 'tt1845307'], $this->now));
        self::assertSame(['plex://show/bbbb', '2 Broke Girls', 39340], $stored(), 'Plex read the new show, so its IDs come with its GUID.');

        self::assertSucceeded($this->titles()->upsertTitle(1, $plex, 1, ['remote_id' => '99', 'guid' => 'plex://show/cccc', 'title' => '2 Broke Girls', 'tmdb_id' => 39340, 'tvdb_id' => 248741, 'imdb_id' => 'tt1845307'], $this->now));
        self::assertSame(['plex://show/cccc', '2 Broke Girls', 39340], $stored(), 'A new GUID of the same show under its own title is written.');
    }

    /**
     * A remake often carries its original's title, so a Plex item matched to the remake, or back to
     * the original, keeps its title and changes only its GUID and year until Plex reads the new show.
     * Such a write keeps the GUID and year the IDs came with too, so Set Episode Order still sees the
     * move, and a new GUID under the same title and year is still written.
     */
    public function testAPlexItemMatchedToAShowOfTheSameTitleButAnotherYearKeepsItsGuidAndYear(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex')");
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Shameless', '{$this->now}', '{$this->now}')");
        $plex = MediaServerService::from('plex');
        $ids = ['tmdb_id' => 34307, 'tvdb_id' => 161511, 'imdb_id' => 'tt1586680'];
        $stored = fn(): array => array_values((array) $db->querySingle("SELECT guid, title, year FROM mediaserver_titles WHERE remote_id = '99'", true));

        self::assertSucceeded($this->titles()->upsertTitle(1, $plex, 1, ['remote_id' => '99', 'guid' => 'plex://show/us', 'title' => 'Shameless', 'year' => 2011] + $ids, $this->now));
        self::assertSucceeded($this->titles()->upsertTitle(1, $plex, 1, ['remote_id' => '99', 'guid' => 'plex://show/uk', 'title' => 'Shameless', 'year' => 2004] + $ids, $this->now));
        self::assertSame(['plex://show/us', 'Shameless', 2011], $stored(), 'The IDs are the show before\'s, so the GUID and year they came with stay.');

        self::assertSucceeded($this->titles()->upsertTitle(1, $plex, 1, ['remote_id' => '99', 'guid' => 'plex://show/us2', 'title' => 'Shameless', 'year' => 2011] + $ids, $this->now));
        self::assertSame(['plex://show/us2', 'Shameless', 2011], $stored(), 'A new GUID under the same title and year is written.');
    }

    /**
     * A write that kept the GUID it held says so, and a sync that found the new
     * GUID is the same show writes the new GUID, slug, titles, and year, only over the GUID it kept.
     */
    public function testAKeptGuidIsToldAndTheSameShowsNewGuidIsWrittenOverIt(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex')");
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Some Show', '{$this->now}', '{$this->now}')");
        $plex = MediaServerService::from('plex');
        $ids = ['tmdb_id' => 4545, 'tvdb_id' => 7878];
        $stored = fn(): array => array_values((array) $db->querySingle("SELECT guid, slug, title, title_sort, year FROM mediaserver_titles WHERE remote_id = '99'", true));
        $moved = ['remote_id' => '99', 'guid' => 'plex://show/new', 'slug' => 'some-show-us', 'title' => 'Some Show (US)', 'title_sort' => 'Some Show (US)', 'year' => 2019] + $ids;

        self::assertSucceeded($this->titles()->upsertTitle(1, $plex, 1, ['remote_id' => '99', 'guid' => 'plex://show/old', 'slug' => 'some-show', 'title' => 'Some Show', 'title_sort' => 'Some Show', 'year' => 2018] + $ids, $this->now));
        self::assertSame('', self::assertSucceeded($this->titles()->keptGuid(1, '99', 'plex://show/old')), 'A GUID the write took is not kept.');
        self::assertSucceeded($this->titles()->upsertTitle(1, $plex, 1, $moved, $this->now));
        self::assertSame('plex://show/old', self::assertSucceeded($this->titles()->keptGuid(1, '99', 'plex://show/new')));

        self::assertSame(0, self::assertSucceeded($this->titles()->takeShow(1, '99', 'plex://show/other', $moved, $this->now)), 'Nothing is written over a GUID the row does not hold.');
        self::assertSame(1, self::assertSucceeded($this->titles()->takeShow(1, '99', 'plex://show/old', $moved, $this->now)));
        self::assertSame(['plex://show/new', 'some-show-us', 'Some Show (US)', 'Some Show (US)', 2019], $stored());
        self::assertSame('', self::assertSucceeded($this->titles()->keptGuid(1, '99', 'plex://show/new')));
    }

    /**
     * Review 542, F11: a provider that corrects a show's year, as TMDB does, changes the year Plex
     * shows under the same GUID, so the write takes the new year, and Set Episode Order, which sees a
     * move only in a GUID that changed, still holds the item as the series'.
     */
    public function testAYearCorrectedUnderTheSameGuidIsWrittenAndTheItemStaysTheSeries(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex')");
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Fosters Home', '{$this->now}', '{$this->now}')");
        $plex = MediaServerService::from('plex');
        $ids = ['tmdb_id' => 2729, 'tvdb_id' => 79323, 'imdb_id' => 'tt0419326'];
        $stored = fn(): array => array_values((array) $db->querySingle("SELECT guid, title, year FROM mediaserver_titles WHERE remote_id = '99'", true));

        self::assertSucceeded($this->titles()->upsertTitle(1, $plex, 1, ['remote_id' => '99', 'guid' => 'plex://show/fh', 'title' => 'Foster\'s Home for Imaginary Friends', 'year' => 2005] + $ids, $this->now));
        self::assertSucceeded($this->titles()->upsertTitle(1, $plex, 1, ['remote_id' => '99', 'guid' => 'plex://show/fh', 'title' => 'Foster\'s Home for Imaginary Friends', 'year' => 2004] + $ids, $this->now));
        self::assertSame(['plex://show/fh', 'Foster\'s Home for Imaginary Friends', 2004], $stored());

        $target = new \App\MediaServer\EpisodeOrders\OrderTarget(1, 'Foster\'s Home for Imaginary Friends', ['99'], items: ['p99' => ['guid' => 'plex://show/fh', 'ids' => ['tmdb' => '2729', 'tvdb' => '79323']]]);
        $show = new \App\MediaServer\EpisodeOrders\ServerShow('p99', 'plex://show/fh', 'Foster\'s Home for Imaginary Friends', 2004, '1', 'TV', '', [], '', null, 79, ids: ['tmdb' => '2729', 'tvdb' => '79323']);
        self::assertTrue($target->stillHolds($show));
    }

    public function testNullLabelsKeepTheStoredOnesAndAListReplacesThem(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex')");
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Movie', '{$this->now}', '{$this->now}')");

        self::assertSucceeded($this->titles()->upsertTitle(1, MediaServerService::from('plex'), 1, ['remote_id' => '99', 'labels' => null], $this->now));
        self::assertSame('[]', $this->scalar('SELECT labels_json FROM mediaserver_titles WHERE remote_id = 99'));

        self::assertSucceeded($this->titles()->upsertTitle(1, MediaServerService::from('plex'), 1, ['remote_id' => '99', 'labels' => ['Kids', 'HBO']], $this->now));
        self::assertSucceeded($this->titles()->upsertTitle(1, MediaServerService::from('plex'), 1, ['remote_id' => '99', 'labels' => null], $this->now));
        self::assertSame('["Kids","HBO"]', $this->scalar('SELECT labels_json FROM mediaserver_titles WHERE remote_id = 99'));

        self::assertSucceeded($this->titles()->upsertTitle(1, MediaServerService::from('plex'), 1, ['remote_id' => '99', 'labels' => []], $this->now));
        self::assertSame('[]', $this->scalar('SELECT labels_json FROM mediaserver_titles WHERE remote_id = 99'));
    }

    /**
     * A Plex listing carries no Collection[], so the walk writes `collections` as null until
     * the enrichment reads them. The stored collections stay, so a title does not read as in
     * no collection between the walk and its metadata, or after a metadata batch that failed.
     */
    public function testNullCollectionsKeepTheStoredOnesAndAListReplacesThem(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex')");
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Movie', '{$this->now}', '{$this->now}')");

        self::assertSucceeded($this->titles()->upsertTitle(1, MediaServerService::from('plex'), 1, ['remote_id' => '99', 'collections' => null], $this->now));
        self::assertSame('[]', $this->scalar('SELECT collections_json FROM mediaserver_titles WHERE remote_id = 99'));

        self::assertSucceeded($this->titles()->upsertTitle(1, MediaServerService::from('plex'), 1, ['remote_id' => '99', 'collections' => ['Marvel', 'Pixar']], $this->now));
        self::assertSucceeded($this->titles()->upsertTitle(1, MediaServerService::from('plex'), 1, ['remote_id' => '99', 'collections' => null], $this->now));
        self::assertSame('["Marvel","Pixar"]', $this->scalar('SELECT collections_json FROM mediaserver_titles WHERE remote_id = 99'));

        self::assertSucceeded($this->titles()->upsertTitle(1, MediaServerService::from('plex'), 1, ['remote_id' => '99', 'collections' => []], $this->now));
        self::assertSame('[]', $this->scalar('SELECT collections_json FROM mediaserver_titles WHERE remote_id = 99'));

        self::assertSucceeded($this->titles()->upsertTitle(1, MediaServerService::from('plex'), 1, ['remote_id' => '99', 'collections' => ['Pixar']], $this->now));
        self::assertSucceeded($this->titles()->upsertTitle(1, MediaServerService::from('plex'), 1, ['remote_id' => '99'], $this->now));
        self::assertSame('[]', $this->scalar('SELECT collections_json FROM mediaserver_titles WHERE remote_id = 99'), 'An absent key writes an empty list.');
    }

    /**
     * A Plex listing carries no Rating[] and only the first two genres, so a row written from
     * one keeps its provider ratings and genres and is not written at all when nothing else
     * differs. A write from full metadata takes both, a missing rating included.
     */
    public function testAListingWriteKeepsTheProviderRatingsAndGenresAndFullMetadataReplacesThem(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex')");
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Movie', '{$this->now}', '{$this->now}')");
        $full = ['remote_id' => '99', 'rating_imdb' => 7.4, 'rating_tmdb' => 6.9, 'rating_rt_critic' => 88, 'rating_rt_audience' => 91, 'genres' => ['Drama', 'War', 'History']];
        $listing = ['remote_id' => '99', 'from_listing' => true, 'genres' => ['Drama', 'War']];
        $ratings = 'SELECT rating_imdb, rating_tmdb, rating_rt_critic, rating_rt_audience FROM mediaserver_titles WHERE remote_id = 99';
        self::assertSucceeded($this->titles()->upsertTitle(1, MediaServerService::from('plex'), 1, $full, $this->now));

        $kept = $this->titles()->upsertTitle(1, MediaServerService::from('plex'), 1, $listing, '2026-11-18 00:00:00');

        self::assertSame(0, self::assertSucceeded($kept));
        self::assertSame([7.4, 6.9, 88, 91], array_values((array) $db->querySingle($ratings, true)));
        self::assertSame('["Drama","War","History"]', $this->scalar('SELECT genres_json FROM mediaserver_titles WHERE remote_id = 99'));
        self::assertSame($this->now, $this->scalar('SELECT updated_at FROM mediaserver_titles WHERE remote_id = 99'));

        self::assertSucceeded($this->titles()->upsertTitle(1, MediaServerService::from('plex'), 1, ['remote_id' => '99', 'rating_imdb' => 7.4, 'genres' => ['Drama']], $this->now));
        self::assertSame([7.4, null, null, null], array_values((array) $db->querySingle($ratings, true)));
        self::assertSame('["Drama"]', $this->scalar('SELECT genres_json FROM mediaserver_titles WHERE remote_id = 99'));
    }

    /** Title refreshes retain source metadata and serialize sparse tag arrays as lists. */
    public function testCompleteTitleMetadataSurvivesARefresh(): void
    {
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (91, 'emby-full', 'Emby', 'emby')");
        $this->seedTitleChain(1, '/media/Film', '/media/Film/film.mkv');
        $data = [
            'remote_id' => 'full-title', 'remote_library_id' => 'library', 'library_type' => 'movie',
            'guid' => 'guid', 'slug' => 'slug', 'tmdb_id' => 11, 'tvdb_id' => 12, 'imdb_id' => 'tt13', 'tvmaze_id' => 14,
            'title' => 'Film', 'title_sort' => 'Sort', 'original_title' => 'Original', 'studio' => 'Studio',
            'content_rating' => 'PG', 'year' => 2020, 'originally_available_at' => '2020-01-02',
            'summary' => 'Summary', 'tagline' => 'Tagline', 'rating_critic' => 1.5, 'rating_audience' => 2.5,
            'rating_imdb' => 3.5, 'rating_tmdb' => 4.5, 'rating_rt_critic' => 70, 'rating_rt_audience' => 80,
            'genres' => [4 => 'Drama', 8 => 'Comedy'], 'labels' => [2 => 'Favorite'], 'collections' => [5 => 'Films'],
            'leaf_count' => 10, 'child_count' => 2, 'has_trailer' => true,
            'artist_title' => 'Artist', 'artist_remote_id' => 'artist', 'artwork_flags' => 3,
            'remote_added_at' => '2026-01-01 00:00:00', 'remote_updated_at' => '2026-02-01 00:00:00',
        ];
        $repository = $this->titles();
        self::assertSucceeded($repository->upsertTitle(91, MediaServerService::from('emby'), 1, $data, '2026-03-01 00:00:00'));
        $data['title'] = 'Renamed';
        self::assertSucceeded($repository->upsertTitle(91, MediaServerService::from('emby'), 1, $data, '2026-04-01 00:00:00'));
        $expected = $data;
        unset($expected['genres'], $expected['labels'], $expected['collections']);
        $expected['genres_json'] = '["Drama","Comedy"]';
        $expected['labels_json'] = '["Favorite"]';
        $expected['collections_json'] = '["Films"]';
        $expected['has_trailer'] = 1;
        $expected['media_title_id'] = 1;
        $expected['service'] = 'emby';
        $expected['created_at'] = '2026-03-01 00:00:00';
        $expected['updated_at'] = '2026-04-01 00:00:00';
        $row = $this->db()->querySingle("SELECT *, (SELECT value FROM shared_strings WHERE id = summary_id) AS summary FROM mediaserver_titles WHERE connection_id = 91", true);
        self::assertIsArray($row);
        foreach ($expected as $column => $value) {
            self::assertSame($value, $row[$column], $column);
        }
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles WHERE connection_id = 91'));
    }

    /** Remote identifiers resolve within their service and connection after input normalization. */
    public function testRemoteTitleLookupTrimsInputsAndKeepsOnlyItsServiceAndConnection(): void
    {
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (91, 'emby-lookup', 'Emby', 'emby'), (92, 'other-lookup', 'Other', 'emby')");
        $this->seedTitleChain(1, '/media/Film', '/media/Film/film.mkv');
        self::assertSucceeded($this->titles()->upsertTitle(91, MediaServerService::from('emby'), 1, ['remote_id' => 'known'], $this->now));
        self::assertSucceeded($this->titles()->upsertTitle(92, MediaServerService::from('emby'), 1, ['remote_id' => 'other'], $this->now));
        self::assertSame(['known' => 1], $this->titles()->resolveTitleIdsByRemoteIds(91, MediaServerService::from('emby'), [' ', ' known ', 'known', 'other']));
        self::assertSame([], $this->titles()->resolveTitleIdsByRemoteIds(91, MediaServerService::from('plex'), ['known']));
    }

    /**
     * A title's items on each server come with their library and the IDs the server holds, and a
     * connection that is turned off gives none, because nothing would ask it to refresh the title.
     */
    public function testATitlesItemsComeFromTheConnectionsInUseWithTheirLibraryAndIds(): void
    {
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type, enabled) VALUES (1, 'plex-1', 'Plex', 'plex', 1), (2, 'plex-off', 'Plex Off', 'plex', 0)");
        $this->seedTitleChain(1, '/media/Heat (1995)', '/media/Heat (1995)/heat.mkv');
        self::assertSucceeded($this->titles()->upsertTitle(1, MediaServerService::from('plex'), 1, ['remote_id' => 'a', 'remote_library_id' => '7', 'tmdb_id' => 949, 'tvdb_id' => null], $this->now));
        self::assertSucceeded($this->titles()->upsertTitle(2, MediaServerService::from('plex'), 1, ['remote_id' => 'b', 'remote_library_id' => '9', 'tmdb_id' => 5000, 'tvdb_id' => 81189], $this->now));

        self::assertSame([['connection' => 'plex-1', 'libraryId' => '7', 'remoteId' => 'a', 'tmdbId' => '949', 'tvdbId' => '']], self::assertSucceeded($this->titles()->itemsOfTitle(1)));
    }

    public function testDisplayLabelsSubstituteInvalidUtf8WithoutEmptyingTheList(): void
    {
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex')");
        $this->db()->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Movie', '{$this->now}', '{$this->now}')");
        self::assertSucceeded($this->titles()->upsertTitle(
            1,
            MediaServerService::from('plex'),
            1,
            ['remote_id' => '99', 'labels' => ["bad\xFF", 'Kids']],
            $this->now,
        ));
        self::assertSame("[\"bad\u{FFFD}\",\"Kids\"]", $this->scalar('SELECT labels_json FROM mediaserver_titles WHERE remote_id = 99'));
    }
}
