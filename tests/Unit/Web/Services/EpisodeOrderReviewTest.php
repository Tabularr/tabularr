<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\Registry\ProviderAvailability;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Core\Database\Changes\SharedCounts;
use App\Core\Database\Migration\Steps\V282EpisodeOrderGroups;
use App\Core\Database\Migration\Steps\V310EpisodeOrderGroupRules;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\TitleSearch;
use App\Core\Models\Result;
use App\Core\TitlePage;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\Library\MetadataChoices\TitleMetadataChoiceRepository;
use App\Library\Owed\OwedWorkLedger;
use App\MediaServer\EpisodeOrders\OrderChangeRepository;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MetadataProvider\EpisodeMap\EpisodeMapBuilder;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeMap\EpisodeMatchState;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderFit;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderGroupDuty;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderGrouping;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderGroupStore;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderLists;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderRepository;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderUpkeep;
use App\MetadataProvider\MetadataProviderEpisodesRegistry;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\EpisodeOrderSource;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderAnchor;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\MetadataProvider\Models\MetadataProviderMatchKind;
use App\MetadataProvider\Models\MetadataProviderTitle;
use App\MetadataProvider\Models\MetadataProviderTitleWrite;
use App\MetadataProvider\Models\ResolvedEpisodeOrder;
use App\MetadataProvider\Repositories\MetadataProviderOwedFetchRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Presenters\EpisodeCompareRow;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderReach;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeOrderUser;
use App\Web\Presenters\EpisodeServerShows;
use App\Web\Presenters\ReorderFilesDialog;
use App\Web\Presenters\ReorderFilesFile;
use App\Web\Presenters\ViewEscape;
use App\Web\Repositories\EpisodeOrderReviewRepository;
use App\Web\Services\EpisodeOrderPick;
use App\Web\Services\EpisodeOrderReview;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Database\EpisodeMapOnTheProviderRow;
use Tests\Support\Database\EpisodeMapRows;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\MetadataProvider\FakeMetadataProviderEpisodes;
use Tests\Support\MetadataProvider\FakeMetadataProviderTitles;
use Tests\Support\OwedTablesBeforeTheLedger;
use Tests\Support\StubConnectionRegistry;

/**
 * The Episode Matching area over a real schema: which group each series is in, what a row and the
 * side by side list hold, and what a person's answer changes.
 *
 * Every series has S01E01 and S02E01 on disk. TMDB's own list is one season of two, so S02E01
 * stands at S01E02 there, unless the series is said to fit.
 */
final class EpisodeOrderReviewTest extends LibraryMutationDatabaseTest
{
    use \Tests\Support\Database\SharedCountsOnTheDatabase;
    use \Tests\Support\Artwork\ProvidersOnlyArtwork;
    use \Tests\Support\Temp\CreatesTemporaryDirectories;

    /** The artwork authority the review asks, which the test of the posters replaces. */
    private ?\App\Web\Services\TitleArtworkUrls $artwork = null;

    private const string NOW = '2026-11-24 12:00:00';

    private const string TMDB = 'themoviedb';

    private FakeMetadataProviderTitles $tmdb;

    private FakeMetadataProviderEpisodes $episodes;

    private FakeMetadataProviderTitles $tvdbTitles;

    private FakeMetadataProviderEpisodes $tvdbEpisodes;

    /** Whether a TVDB connection is on that Fetch Other Orders can ask. */
    private bool $tvdbOn = false;

    /** Whether a TMDB connection is on. */
    private bool $tmdbOn = true;
    private ?\App\Web\Services\SeriesRuns $runs = null;
    private ?\App\MediaServer\Sync\RenamedSeriesReads $renamedReads = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmdb = new FakeMetadataProviderTitles();
        $this->episodes = new FakeMetadataProviderEpisodes();
        $this->tvdbTitles = new FakeMetadataProviderTitles();
        $this->tvdbTitles->scheme = ExternalIdScheme::Tvdb;
        $this->tvdbEpisodes = new FakeMetadataProviderEpisodes();
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach ([...\App\Core\Database\Schema\RuntimeSchema::plexmatchNoLineStatements(), ...\App\Core\Database\Schema\RuntimeSchema::episodeOrderReadStatements(), ...\App\Core\Database\Schema\RuntimeSchema::orderFollowUpStatements()] as $sql) {
            $this->exec($sql);
        }
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr'), (2, 'plex-2', 'Plex', 'plex'), (3, 'tmdb-3', 'TMDB', 'themoviedb'), (4, 'tvdb-4', 'TVDB', 'thetvdb')");
    }

    /** On an install whose only artwork source is TMDB, every poster of an Episode Matching card answers an image. */
    public function testEveryPosterOfTheCardsAnswersAnImageOnAProvidersOnlyInstall(): void
    {
        $this->series(1, fits: 0);
        $this->series(2, fits: 1);
        self::holdProviderImages($this->db, [1, 2]);
        $this->artwork = $this->providersOnlyArtwork($this->main, $this->createTemporaryDirectory('order-posters'));

        $cards = [...$this->review()->page(EpisodeOrderGroup::Needs, -1, 0)->getValue(), ...$this->review()->page(EpisodeOrderGroup::Fits, -1, 0)->getValue()];

        self::assertCount(2, $cards);
        $this->assertEveryAddressAnswersAnImage(array_map(static fn(EpisodeOrderReviewRow $row): string => $row->poster, $cards));
    }

    public function testEachSeriesIsInTheFirstGroupWhoseRuleItMeets(): void
    {
        $this->series(1, fits: 0);
        $this->series(2, fits: 1);
        $this->series(3, fits: 0, status: 'ended');
        $this->plex(3);
        $this->series(4, fits: 0, status: 'ended');
        $this->series(5, fits: 0);
        $this->order(5, 'g1', same: 2);
        $this->series(6, fits: 0);
        $this->order(6, 'g1', same: 2);
        $this->plex(6, group: 'g1');
        $this->series(7, fits: null, matched: false);
        $this->series(8, fits: null);
        $this->series(9, fits: 0);
        self::assertTrue($this->review()->setHidden(9, true)->isSuccess());
        $this->series(10, fits: 0);
        $this->order(10, 'g1', same: 1, review: 1);
        $this->series(11, fits: null);
        $this->exec("UPDATE metadataprovider_titles SET episodes_fetched_at = NULL, failure = 'TMDB holds nothing at /tv/110.' WHERE media_title_id = 11");
        $this->series(12, fits: null);
        $this->exec('DELETE FROM metadataprovider_entries WHERE media_title_id = 12');
        $this->series(13, fits: null, matched: false);
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, not_on_provider_at, not_on_provider_folder) VALUES (13, 'themoviedb', '" . self::NOW . "', 'Series 13')");

        self::assertSame(
            ['switch' => 3, 'needs' => 3, 'unnumbered' => 0, 'unmatched' => 1, 'unfetched' => 1, 'not' => 2, 'fits' => 1, 'hidden' => 1, 'chosen' => 0, 'changed' => 0],
            $this->review()->counts()->getValue(),
            'Series 8 is not counted yet, so it is in none.',
        );
        self::assertSame([1, 10, 4], $this->titles(EpisodeOrderGroup::Needs), 'An order that needs a review does not fit, and an ended series fits no order either.');
        self::assertSame([3, 5, 6], $this->titles(EpisodeOrderGroup::Switch), "TVDB's order fits series 3 and 6 and TMDB's g1 fits series 5 and 6, but Tabularr numbers each by TMDB's Aired order.");
        self::assertSame([3, 5, 6], $this->review()->titleIds(EpisodeOrderGroup::Switch)->getValue());
        self::assertSame([7], $this->titles(EpisodeOrderGroup::NotMatched));
        self::assertSame([11], $this->titles(EpisodeOrderGroup::NotFetched));
        self::assertSame([12, 13], $this->titles(EpisodeOrderGroup::NotOnTmdb), 'TMDB lists no episodes, or a person said so.');
        self::assertSame([['No Episodes', ''], ['No Episodes', 'You marked it as not on TMDB']], array_map(static fn(EpisodeOrderReviewRow $row): array => [$row->label(), $row->detail()], $this->review()->page(EpisodeOrderGroup::NotOnTmdb, -1, 0)->getValue()));
        self::assertSame('Missing a Match', $this->review()->page(EpisodeOrderGroup::NotMatched, -1, 0)->getValue()[0]->label());
        $unfetched = $this->review()->page(EpisodeOrderGroup::NotFetched, -1, 0)->getValue()[0];
        self::assertSame(['Not Fetched', 'The last fetch of its episodes failed', 'TMDB holds nothing at /tv/110.'], [$unfetched->label(), $unfetched->detail(), $unfetched->note()]);
        $this->exec("UPDATE metadataprovider_titles SET failure = NULL WHERE media_title_id = 11");
        $unfetched = $this->review()->page(EpisodeOrderGroup::NotFetched, -1, 0)->getValue()[0];
        self::assertSame(['Not Fetched', '', ''], [$unfetched->label(), $unfetched->detail(), $unfetched->note()]);
        self::assertSame([2], $this->titles(EpisodeOrderGroup::Fits));

        self::assertTrue($this->review()->setHidden(9, false)->isSuccess());
        self::assertSame([1, 10, 4, 9], $this->titles(EpisodeOrderGroup::Needs));
    }

    /**
     * A series is Matched when the order Tabularr numbers it by, TMDB's or TVDB's, has every file at
     * its episode number, whatever a media server shows. It is under Wrong Order when an order of
     * either provider has every file there but Tabularr numbers it by another order, and in the other
     * half of No Match only when no order of either provider has.
     */
    public function testTheOrdersOfEveryProviderDecideTheGroup(): void
    {
        $this->series(1, fits: 0);
        $this->tvdb(1, fits: 1, source: 'media_manager');
        $this->series(2, fits: 0);
        $this->tvdb(2, fits: 0);
        $this->tvdbOrder(2, 'dvd', same: 2);
        $this->series(3, fits: 0);
        $this->tvdb(3, fits: 0);
        $this->tvdbOrder(3, 'dvd', same: 1, other: 1);
        $this->series(4, fits: 0);
        $this->exec("UPDATE metadataprovider_titles SET episode_order_source = 'user' WHERE media_title_id = 4 AND service = 'themoviedb'");
        $this->tvdb(4, fits: 1);
        $this->series(5, fits: 1);
        $this->jellyfin(5, wrong: true);
        $this->series(6, fits: 1);
        $this->jellyfin(6);
        $this->series(7, fits: 0);
        $this->tvdb(7, fits: 1);

        self::assertSame([1, 5, 6], $this->titles(EpisodeOrderGroup::Fits), "Tabularr numbers series 1 by TVDB's order, which Sonarr uses and which has every file at its number, and Jellyfin's wrong file of series 5 is Media Server Matching's question.");
        self::assertSame([2, 4, 7], $this->titles(EpisodeOrderGroup::Switch), "TVDB's DVD order fits series 2, a person numbers series 4 by a TMDB order that does not fit while TVDB's does, and TVDB's order fits series 7 while Tabularr numbers it by TMDB's.");
        self::assertSame([3], $this->titles(EpisodeOrderGroup::Needs), 'No order of either provider has every file of series 3 at its number.');
    }

    /**
     * Episode Matching judges Tabularr alone: a series whose order in Tabularr has every file at its
     * episode number is Matched whatever a media server shows, Plex, Jellyfin, and a special alike,
     * and only a series whose order in Tabularr lacks a file waits under Episode: No Match.
     */
    public function testEpisodeMatchingJudgesTheOrderTabularrNumbersBy(): void
    {
        $now = self::NOW;
        $this->series(1, fits: 1);
        $this->jellyfin(1, wrong: true);
        $this->series(2, fits: 0);
        $this->tvdb(2, fits: 1, source: 'media_manager');
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, tvdb_id, shown_episode, created_at, updated_at) VALUES (2101, 2, 'plex', '7', 'e2', 7, 'another', '{$now}', '{$now}')");
        $this->series(3, fits: 1);
        $this->jellyfin(3, wrong: true);
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (9003, 3, 0, '{$now}', '{$now}')");
        $this->exec('UPDATE media_entries SET media_volume_id = 9003 WHERE id = 3101');
        $this->series(4, fits: 0);
        $this->order(4, 'g1', same: 2);
        $this->jellyfin(4);

        self::assertSame([1, 2, 3], $this->titles(EpisodeOrderGroup::Fits), 'Jellyfin and Plex show a file of series 1, 2, and 3 wrong, but the order Tabularr numbers each by has every file.');
        self::assertSame([4], $this->titles(EpisodeOrderGroup::Switch), 'TMDB g1 has every file of series 4, and Tabularr numbers it by TMDB Aired.');
    }

    /**
     * An ended series that Tabularr numbers by TVDB's order, which fits its files, is Matched on Plex,
     * on Jellyfin, and on no server alike, so no group of its own keeps a series on TVDB's order.
     */
    public function testAnEndedSeriesThatTvdbsOrderFitsIsMatchedOnEveryServer(): void
    {
        $this->series(1, fits: 0, status: 'ended');
        $this->plex(1);
        $this->exec("UPDATE metadataprovider_titles SET episode_order_source = 'media_manager' WHERE service = 'thetvdb'");
        $this->series(2, fits: 0, status: 'ended');
        $this->tvdb(2, fits: 1, source: 'media_manager');
        $this->jellyfin(2);
        $this->series(3, fits: 0, status: 'ended');
        $this->tvdb(3, fits: 1, source: 'media_manager');

        self::assertSame([1, 2, 3], $this->titles(EpisodeOrderGroup::Fits));
    }

    /**
     * Matched follows the order Tabularr numbers the series by and what every media server shows,
     * not the order Plex is set to: a series on Jellyfin alone is Matched on TMDB's DVD order, and a
     * series Plex is set to an order that fits is not Matched while Plex shows a file wrong or while
     * Tabularr numbers it by another order.
     */
    public function testMatchedFollowsTheOrderTabularrUsesAndWhatEveryServerShows(): void
    {
        $this->series(1, fits: 1);
        $this->exec("UPDATE metadataprovider_titles SET episode_order = 'dvd', episode_order_request = 'dvd' WHERE media_title_id = 1");
        $this->jellyfin(1);
        $this->series(2, fits: 0);
        $this->order(2, 'g1', same: 2);
        $this->plex(2, group: 'g1');
        $this->exec("UPDATE mediaserver_entries SET shown_episode = 'another' WHERE media_entry_id = 2101");
        $this->series(3, fits: 0);
        $this->order(3, 'g1', same: 2);
        $this->plex(3, group: 'g1');

        self::assertSame([1], $this->titles(EpisodeOrderGroup::Fits));
        self::assertSame([2, 3], $this->titles(EpisodeOrderGroup::Switch));
    }

    /**
     * A series with TVDB's episodes and none of TMDB's gets its card on TVDB's orders, and Missing a
     * Match, Not Fetched, and No Episodes ask about every provider: a series waits for TVDB's fetch,
     * TVDB lists no episodes of it, a person marked it as not on TVDB, or neither provider matched it.
     */
    public function testASeriesWithTvdbsEpisodesAloneGetsItsCardOnTvdbsOrders(): void
    {
        $this->series(1, fits: null, matched: false);
        $this->tvdb(1, fits: 0);
        $this->series(2, fits: null, matched: false);
        $this->tvdb(2, fits: 1);
        $this->series(3, fits: null, matched: false);
        $this->tvdb(3, fits: null, fetched: false);
        $this->series(4, fits: null, matched: false);
        $this->tvdb(4, fits: null, episodes: false);
        $this->series(5, fits: null, matched: false);
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, not_on_provider_at, not_on_provider_folder) VALUES (5, 'thetvdb', '" . self::NOW . "', 'Series 5')");
        $this->series(6, fits: null, matched: false);
        $this->series(7, fits: null, matched: false);
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, not_on_provider_at, not_on_provider_folder) VALUES (7, 'themoviedb', '" . self::NOW . "', 'Series 7')");
        $this->tvdb(7, fits: 1);

        self::assertSame([1], $this->titles(EpisodeOrderGroup::Needs));
        self::assertSame([2, 7], $this->titles(EpisodeOrderGroup::Fits), 'A series not on TMDB is Matched on TVDB.');
        self::assertSame([3], $this->titles(EpisodeOrderGroup::NotFetched));
        self::assertSame([4, 5], $this->titles(EpisodeOrderGroup::NotOnTmdb));
        self::assertSame([6], $this->titles(EpisodeOrderGroup::NotMatched));
    }

    /**
     * A series matched on TVDB alone can be hidden: a hide on TVDB's row of a person's choices
     * hides it as one on TMDB's does, Hide for This Series hides it, and Unhide clears the hide of
     * every provider.
     */
    public function testASeriesMatchedOnTvdbAloneCanBeHiddenAndShownAgain(): void
    {
        $this->series(1, fits: null, matched: false);
        $this->tvdb(1, fits: 0);
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, episode_orders_hidden_at) VALUES (1, 'thetvdb', '" . self::NOW . "')");
        $this->series(2, fits: null, matched: false);
        $this->tvdb(2, fits: 0);

        self::assertSame([1], $this->titles(EpisodeOrderGroup::Hidden));
        self::assertTrue($this->review()->setHidden(2, true)->isSuccess());
        self::assertSame([1, 2], $this->titles(EpisodeOrderGroup::Hidden));
        self::assertTrue($this->review()->setHidden(1, false)->isSuccess());
        self::assertTrue($this->review()->setHidden(2, false)->isSuccess());
        self::assertSame([1, 2], $this->titles(EpisodeOrderGroup::Needs));
        self::assertSame([], $this->rows('SELECT media_title_id FROM metadataprovider_title_choices WHERE episode_orders_hidden_at IS NOT NULL'));
    }

    /**
     * The text of each group that says what a series' order is speaks of matching with every
     * provider and every media server, never of TMDB alone or of Plex.
     */
    public function testEveryGroupDescribesMatchingForEveryProviderAndServer(): void
    {
        foreach ([EpisodeOrderGroup::Switch, EpisodeOrderGroup::Needs, EpisodeOrderGroup::Fits, EpisodeOrderGroup::NotMatched, EpisodeOrderGroup::NotFetched, EpisodeOrderGroup::NotOnTmdb] as $group) {
            $text = $group->description();
            self::assertStringNotContainsString('Plex', $text, $group->name);
            if (str_contains($text, 'TMDB')) {
                self::assertStringContainsString('TVDB', $text, $group->name . ' names TMDB without TVDB.');
            }
            self::assertStringNotContainsString('Missing TMDB', $text, $group->name);
        }
        self::assertNotSame('Missing TMDB', EpisodeOrderGroup::NotMatched->label(), 'The group holds a series with no match on any provider.');
    }

    /**
     * Each kind of write that can move a series marks it as owed in its own transaction, the next
     * read counts and lists it in its new group before anything stored it, and once the owed
     * series are stored, the stored group of every series equals a full regrouping of the library.
     */
    public function testEveryWriteThatMovesASeriesMarksItAndTheStoredGroupsFollow(): void
    {
        $this->series(1, fits: 0);
        $this->series(2, fits: 0);
        $this->series(3, fits: 0, status: 'ended');
        $this->plex(3);
        $this->series(5, fits: null, matched: false);
        $this->settled();
        $last = $this->review()->counts()->getValue();
        self::assertSame(['switch' => 1, 'needs' => 2, 'unmatched' => 1], array_filter($last));
        $now = self::NOW;

        $writes = [
            'a series hidden (metadataprovider_title_choices)' => [[1], fn(): bool => $this->review()->setHidden(1, true)->isSuccess()],
            'a series shown again' => [[1], fn(): bool => $this->review()->setHidden(1, false)->isSuccess()],
            'a count that fits (metadataprovider_episode_map_titles)' => [[2], fn(): bool => $this->db->exec(EpisodeMapRows::set(['episodes_fit' => 1, 'episodes_at_number' => 2, 'episodes_at_another' => 0], "media_title_id = 2 AND service = 'themoviedb'"))],
            'another order that fits (metadataprovider_episode_orders)' => [[1], fn(): bool => $this->exists(fn() => $this->order(1, 'g1', same: 2))],
            'the order counted again with a file it lacks' => [[1], fn(): bool => $this->db->exec('UPDATE metadataprovider_episode_orders SET without_match = 1 WHERE media_title_id = 1')],
            "TMDB's episodes gone (metadataprovider_entries)" => [[1], fn(): bool => $this->db->exec('DELETE FROM metadataprovider_entries WHERE media_title_id = 1')],
            'an episode fetched again (metadataprovider_entries)' => [[1], fn(): bool => $this->db->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, fetched_at, created_at, updated_at)
                VALUES (1, 3, 'themoviedb', 1, 1, '41', 'The Amber Gate', '{$now}', '{$now}', '{$now}')")],
            "TVDB's order comes from Sonarr, so Tabularr numbers the series by it (metadataprovider_titles)" => [[3], fn(): bool => $this->db->exec("UPDATE metadataprovider_titles SET episode_order_source = 'media_manager' WHERE media_title_id = 3 AND service = 'thetvdb'")],
            'Plex shows a wrong episode (mediaserver_entries), which Episode Matching does not judge' => [[], fn(): bool => $this->db->exec("UPDATE mediaserver_entries SET shown_episode = 'another' WHERE connection_id = 2")],
            'Plex turned off (connections)' => [[], fn(): bool => $this->db->exec('UPDATE connections SET enabled = 0 WHERE id = 2')],
            'Plex turned on again, where it still shows the wrong episode' => [[], fn(): bool => $this->db->exec('UPDATE connections SET enabled = 1 WHERE id = 2')],
            'a person hides the wrong episode from Media Server Matching' => [[], fn(): bool => $this->db->exec("UPDATE mediaserver_entries SET shown_episode_hidden_at = '{$now}' WHERE connection_id = 2")],
            "a person numbers the series by TMDB's order, which does not fit" => [[3], fn(): bool => $this->db->exec("UPDATE metadataprovider_titles SET episode_order_source = 'user' WHERE media_title_id = 3 AND service = 'themoviedb'")],
            'a match chosen (metadataprovider_titles)' => [[5], fn(): bool => $this->db->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, created_at, updated_at) VALUES (5, 3, 'themoviedb', '50', 'user', '{$now}', '{$now}')")],
            'the files of a series deleted (media_files)' => [[2], fn(): bool => $this->db->exec("UPDATE media_files SET deleted_at = '{$now}' WHERE media_item_id IN (SELECT id FROM media_items WHERE media_title_id = 2)")],
            'a new file of that series, which a scan adds as a new row (media_files)' => [[2], fn(): bool => $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (9001, 2101, '/tv/Series 2/again.mkv', 'again.mkv', 'mkv', 1, 1, '{$now}')")],
            'an item moved to another series (media_items)' => [[2, 1], fn(): bool => $this->db->exec('UPDATE media_items SET media_title_id = 1 WHERE media_title_id = 2')],
            'a new series (media_titles)' => [[4], fn(): bool => $this->exists(fn() => $this->series(4, fits: 0))],
            'a series is a movie now (media_titles)' => [[], fn(): bool => $this->db->exec("UPDATE media_titles SET kind = 'movie' WHERE id = 4")],
        ];
        foreach ($writes as $write => [$moved, $run]) {
            self::assertTrue($run(), $write);
            $snapshot = $this->store()->snapshot()->getValue();
            self::assertTrue($snapshot->complete, $write);
            foreach ($moved as $titleId) {
                self::assertArrayHasKey($titleId, $snapshot->live, $write . ': series ' . $titleId . ' is owed a new grouping.');
            }
            $counts = $this->review()->counts()->getValue();
            self::assertSame($this->fullCounts(), array_filter(array_diff_key($counts, ['changed' => 0])), $write . ': the next read counts every series in its group now.');
            foreach (EpisodeOrderGroup::cases() as $group) {
                if ($group !== EpisodeOrderGroup::Changed) {
                    self::assertSame(array_keys(array_filter($this->fullGroups(), static fn(string $in): bool => $in === $group->value)), $this->titles($group), $write . ': the next read lists ' . $group->value . ' as a full grouping does.');
                }
            }
            $this->settled();
            self::assertSame($this->fullGroups(), $this->storedGroups(), $write . ': the stored groups equal a full grouping.');
            self::assertSame($counts, $this->review()->counts()->getValue(), $write . ': the stored counts equal the counts read before they were stored.');
            if ($moved !== []) {
                self::assertNotSame($last, $counts, $write . ': the write moved a series, so the test proves the counts followed it.');
            }
            $last = $counts;
        }
    }

    /** A fetch that writes the same answer with a new time moves no series and marks none. */
    public function testAFetchThatWritesOnlyNewTimesMarksNoSeries(): void
    {
        $this->series(1, fits: 0);
        $this->settled();
        $later = '2026-11-25 08:00:00';
        $this->exec("UPDATE metadataprovider_titles SET fetched_at = '{$later}', episodes_fetched_at = '{$later}', episode_lists_fetched_at = '{$later}', updated_at = '{$later}' WHERE media_title_id = 1");
        $this->exec("UPDATE metadataprovider_entries SET fetched_at = '{$later}', updated_at = '{$later}' WHERE media_title_id = 1");
        $this->exec("UPDATE media_files SET file_mtime = 2 WHERE media_item_id IN (SELECT id FROM media_items WHERE media_title_id = 1)");

        self::assertSame([], $this->rows('SELECT media_title_id FROM cache_episode_order_groups WHERE owed = 1'));
    }

    /**
     * While more series are owed than a read works out, as after a connection was turned off, a
     * read counts and lists the groups stored last, and once the background runner stored them it
     * shows the new ones. A TVDB connection that is turned off holds no order any more.
     */
    public function testWhileMoreSeriesAreOwedThanAReadWorksOutItShowsTheStoredGroups(): void
    {
        for ($id = 1; $id <= SettingsRegistry::EPISODE_ORDER_GROUPS_READ_SERIES + 1; $id++) {
            $this->series($id, fits: 0, status: 'ended');
            $this->tvdb($id, fits: 1, source: 'media_manager');
        }
        $this->settled();
        $before = $this->review()->counts()->getValue();
        self::assertSame(SettingsRegistry::EPISODE_ORDER_GROUPS_READ_SERIES + 1, $before['fits']);

        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 4');

        self::assertFalse($this->store()->snapshot()->getValue()->complete);
        self::assertSame($before, $this->review()->counts()->getValue(), 'The read shows the groups stored last.');
        self::assertCount($before['fits'], $this->review()->page(EpisodeOrderGroup::Fits, -1, 0)->getValue(), 'The list of a group holds the series its count counts.');
        self::assertCount(0, $this->review()->page(EpisodeOrderGroup::Needs, -1, 0)->getValue(), 'A group the stored groups name no series in lists none.');
        $duty = new EpisodeOrderGroupDuty($this->store(), new class implements MonotonicClock {
            public function now(): float
            {
                return 0.0;
            }
        }, new ResultHandler($this->logger));
        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame(['needs' => SettingsRegistry::EPISODE_ORDER_GROUPS_READ_SERIES + 1], array_filter(array_diff_key($this->review()->counts()->getValue(), ['changed' => 0])));
        self::assertSame($this->fullGroups(), $this->storedGroups());
    }

    /**
     * A pass of the background runner stores the owed series one batch at a time and pauses
     * after each batch but the last, as long as the batch took and never longer than 100 ms, so a
     * page or a scan that waits to write takes the database between two batches. Without the
     * pause, every series turned owed at once, as turning a connection on or off does, held each
     * write of a page until the last batch.
     */
    public function testAPassPausesBetweenItsBatchesSoAWaitingWriteGetsIn(): void
    {
        for ($id = 1; $id <= SettingsRegistry::EPISODE_ORDER_GROUPS_SETTLE_BATCH + 1; $id++) {
            $this->series($id, fits: 0);
        }
        $time = 0.0;
        $clock = new class ($time) implements MonotonicClock {
            public function __construct(private float &$time) {}

            public function now(): float
            {
                return $this->time += 0.02;
            }
        };
        $pauses = [];
        $duty = new EpisodeOrderGroupDuty($this->store(), $clock, new ResultHandler($this->logger), static function (int $microseconds) use (&$pauses): void {
            $pauses[] = $microseconds;
        });

        self::assertTrue($duty->tick()->isSuccess());

        self::assertCount(1, $pauses, 'One pause, between the two batches.');
        self::assertGreaterThan(0, $pauses[0]);
        self::assertLessThanOrEqual(100_000, $pauses[0]);
        self::assertSame($this->fullGroups(), $this->storedGroups());
    }

    /** The step of the upgrade stores the group a full grouping gives each series, and marks the files it read. */
    public function testTheUpgradeStoresTheGroupOfEverySeries(): void
    {
        $this->series(1, fits: 0);
        $this->series(2, fits: 1);
        $this->series(3, fits: 0, status: 'ended');
        $this->plex(3);
        $this->series(4, fits: null, matched: false);
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (9, 'Series 9', '/tv/Series 9', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec('DROP TABLE cache_episode_order_groups');
        $this->exec('DROP TABLE cache_episode_order_group_marks');
        // V282 reads the episode map's counts on the provider row, where they were before V373 moved
        // them to their own table, so the step meets them there and they leave the row once it ran.
        EpisodeMapOnTheProviderRow::main($this->db);
        foreach (array_keys(EpisodeMapOnTheProviderRow::COLUMNS) as $column) {
            $this->exec("UPDATE metadataprovider_titles SET {$column} = (SELECT m.{$column} FROM metadataprovider_episode_map_titles m WHERE m.provider_title_id = metadataprovider_titles.id)");
        }

        $applied = (new V282EpisodeOrderGroups())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger);
        foreach (array_keys(EpisodeMapOnTheProviderRow::COLUMNS) as $column) {
            $this->exec("ALTER TABLE metadataprovider_titles DROP COLUMN {$column}");
        }

        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        self::assertSame([1 => 'needs', 2 => 'fits', 3 => 'ended', 4 => 'unmatched'], $this->storedGroups(), 'The step groups by the rules it shipped with.');
        self::assertSame([['media_title_id' => 9, 'review_group' => null, 'owed' => 0]], $this->rows('SELECT media_title_id, review_group, owed FROM cache_episode_order_groups WHERE review_group IS NULL'));
        self::assertSame([['last_id' => 4201]], $this->rows("SELECT last_id FROM cache_episode_order_group_marks WHERE source = 'media_files'"));
        self::assertSame([], $this->rows('SELECT media_title_id FROM cache_episode_order_groups WHERE owed = 1'));

        // V310 owed its merges in the table V363 later moved into the owed work ledger.
        OwedTablesBeforeTheLedger::create($this->db);
        $regrouped = (new V310EpisodeOrderGroupRules())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger);

        self::assertTrue($regrouped->isSuccess(), $regrouped->getMessage());
        self::assertSame([1, 2, 3, 4, 9], array_map(static fn(array $row): int => RowCast::int($row['media_title_id'] ?? null), $this->rows('SELECT media_title_id FROM cache_episode_order_groups WHERE owed = 1 ORDER BY media_title_id')), 'The rules changed, so every series is owed a new grouping.');
        $this->settled();
        self::assertSame($this->fullGroups(), $this->storedGroups(), "Once stored, series 3, which TVDB's order fits, is under Wrong Order.");
        self::assertSame('switch', $this->storedGroups()[3] ?? null);
    }

    /**
     * One write of each kind that can move a series, each to a single table, and the series it
     * must mark as owed: a series can be marked by no other write, so a trigger that is missing
     * fails its row. Once stored, every series' group equals a full grouping.
     *
     * @return array<string, array{0: string, 1: list<int>}>
     */
    public static function eachWrite(): array
    {
        $now = self::NOW;

        return [
            'a series added' => ["INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (7, 'Series 7', '/tv/Series 7', 'series', '{$now}', '{$now}')", [7]],
            'a series renamed, which moves it in its group' => ["UPDATE media_titles SET title = 'Another Name' WHERE id = 1", [1]],
            'a status added' => ["INSERT INTO media_title_details (media_title_id, status) VALUES (3, 'ended')", [3]],
            'a status changed' => ["UPDATE media_title_details SET status = 'continuing' WHERE media_title_id = 1", [1]],
            'a status removed' => ['DELETE FROM media_title_details WHERE media_title_id = 2', [2]],
            'a provider row added' => ["INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, created_at, updated_at) VALUES (3, 3, 'themoviedb', '30', 'user', '{$now}', '{$now}')", [3]],
            'a provider row counted again' => [EpisodeMapRows::set(['episodes_fit' => 1], "media_title_id = 2 AND service = 'themoviedb'"), [2]],
            "a provider row's order set by a person" => ["UPDATE metadataprovider_titles SET episode_order_source = 'user' WHERE media_title_id = 2 AND service = 'themoviedb'", [2]],
            'a provider row removed' => ["DELETE FROM metadataprovider_titles WHERE media_title_id = 2 AND service = 'themoviedb'", [2]],
            'an episode added' => ["INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, fetched_at, created_at, updated_at) VALUES (2, 3, 'themoviedb', 1, 3, '43', 'Landfall', '{$now}', '{$now}', '{$now}')", [2]],
            'the episodes moved to another connection' => ['UPDATE metadataprovider_entries SET connection_id = 4 WHERE media_title_id = 2', [2]],
            'the episodes removed' => ['DELETE FROM metadataprovider_entries WHERE media_title_id = 2', [2]],
            'an order added' => ["INSERT INTO metadataprovider_episode_orders (media_title_id, connection_id, service, episode_order, order_id, name, seasons_json, at_number, at_another, needs_review, without_match, fetched_at, created_at, updated_at, members_json) VALUES (2, 3, 'themoviedb', 'alternate', 'g2', 'g2', '{}', 2, 0, 0, 0, '{$now}', '{$now}', '{$now}', '[]')", [2]],
            'an order counted again' => ['UPDATE metadataprovider_episode_orders SET at_another = 1 WHERE media_title_id = 1', [1]],
            'an order removed' => ['DELETE FROM metadataprovider_episode_orders WHERE media_title_id = 1', [1]],
            "a person's choice added" => ["INSERT INTO metadataprovider_title_choices (media_title_id, service, episode_orders_hidden_at) VALUES (2, 'themoviedb', '{$now}')", [2]],
            "a person's choice changed" => ["UPDATE metadataprovider_title_choices SET not_on_provider_at = '{$now}' WHERE media_title_id = 1", [1]],
            "a person's choice removed" => ['DELETE FROM metadataprovider_title_choices WHERE media_title_id = 1', [1]],
            'a media server title added' => ["INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, remote_episode_orders_json, created_at, updated_at) VALUES (2, 2, 'plex', '7', 'r2', '[]', '{$now}', '{$now}')", [2]],
            'a media server title set to another order, as Set in Plex leaves it' => ["UPDATE mediaserver_titles SET episode_order_group = 'g1' WHERE media_title_id = 1", [1]],
            'a media server title removed' => ['DELETE FROM mediaserver_titles WHERE media_title_id = 1', [1]],
            'a media server episode added' => ["INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, tvdb_id, created_at, updated_at) VALUES (2101, 2, 'plex', '7', 'e2', 7, '{$now}', '{$now}')", [2]],
            'a media server episode shown wrong' => ["UPDATE mediaserver_entries SET shown_episode = 'another' WHERE media_entry_id = 1101", [1]],
            'a media server episode shown wrong hidden by a person' => ["UPDATE mediaserver_entries SET shown_episode_hidden_at = '{$now}' WHERE media_entry_id = 1101", [1]],
            'a media server episode removed' => ['DELETE FROM mediaserver_entries WHERE media_entry_id = 1101', [1]],
            'an entry moved to another series' => ['UPDATE media_entries SET media_title_id = 1 WHERE id = 2101', [2, 1]],
            'an entry removed' => ['DELETE FROM media_entries WHERE id = 1101', [1]],
            'an item moved to another series' => ['UPDATE media_items SET media_title_id = 1 WHERE id = 2101', [2, 1]],
            'an item removed' => ['DELETE FROM media_items WHERE media_title_id = 2', [2]],
            'a file gone' => ["UPDATE media_files SET deleted_at = '{$now}' WHERE media_item_id IN (2101, 2201)", [2]],
            'a file removed' => ['DELETE FROM media_files WHERE media_item_id IN (2101, 2201)', [2]],
            'a first file of a series added' => ["INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (9001, 3101, '/tv/Series 3/a.mkv', 'a.mkv', 'mkv', 1, 1, '{$now}')", [3]],
            'a connection added' => ["INSERT INTO connections (id, config_key, name, type) VALUES (10, 'plex-10', 'Plex', 'plex')", [1, 2, 3]],
            'a connection whose episodes wait to be read again' => ["UPDATE connections SET episodes_unread_since = '{$now}' WHERE id = 2", [1, 2, 3]],
            'a connection removed' => ['DELETE FROM connections WHERE id = 9', [1, 2, 3]],
        ];
    }

    /** @param list<int> $marked */
    #[DataProvider('eachWrite')]
    public function testEachWriteMarksTheSeriesItCanMove(string $write, array $marked): void
    {
        $now = self::NOW;
        $this->series(1, fits: 0, status: 'ended');
        $this->plex(1);
        $this->order(1, 'g1', same: 1);
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service) VALUES (1, 'themoviedb')");
        $this->series(2, fits: 0);
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (3, 'Series 3', '/tv/Series 3', 'series', '{$now}', '{$now}')");
        // Series 3 has an episode line and no file yet.
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (3101, 3, 'media', '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (3100, 3, 1, '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (3101, 3100, 3, 1, '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (3101, 3101, 3, 1, '{$now}')");
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (9, 'plex-9', 'Plex', 'plex')");
        $this->settled();
        $this->exec('PRAGMA foreign_keys = OFF');

        $this->exec($write);

        $snapshot = $this->store()->snapshot()->getValue();
        self::assertTrue($snapshot->complete);
        self::assertSame($marked, array_values(array_intersect($marked, array_keys($snapshot->live))), 'The write marks the series it can move.');
        self::assertSame($this->fullCounts(), array_filter(array_diff_key($this->review()->counts()->getValue(), ['changed' => 0])), 'The next read counts every series in its group now.');
        $this->settled();
        self::assertSame($this->fullGroups(), $this->storedGroups(), 'The stored groups equal a full grouping.');
    }

    /** A series that is deleted leaves the stored groups with its row. */
    public function testADeletedSeriesLeavesTheStoredGroups(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (9, 'Series 9', '/tv/Series 9', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->settled();
        self::assertCount(1, $this->rows('SELECT 1 FROM cache_episode_order_groups WHERE media_title_id = 9'));

        $this->exec('DELETE FROM media_titles WHERE id = 9');

        self::assertSame([], $this->rows('SELECT 1 FROM cache_episode_order_groups WHERE media_title_id = 9'));
    }

    /** Stores the groups of every owed series, as the background runner does. */
    private function settled(): void
    {
        do {
            $stored = $this->store()->settle();
            self::assertTrue($stored->isSuccess(), $stored->getMessage());
        } while ($stored->getValue() > 0);
    }

    private function store(): EpisodeOrderGroupStore
    {
        return new EpisodeOrderGroupStore($this->main, $this->logger, $this->factory, $this->providers());
    }

    /**
     * The group of every series by a full grouping of the library, the slow answer the stored
     * groups are held against, by title and then ID.
     *
     * @return array<int, string>
     */
    private function fullGroups(): array
    {
        $statement = $this->db->prepare('SELECT id, grp FROM (' . EpisodeOrderGrouping::sql() . ') ORDER BY title COLLATE NOCASE, id');
        self::assertNotFalse($statement);
        foreach (EpisodeOrderGrouping::bindings(self::TMDB, 'thetvdb') as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $result = $statement->execute();
        self::assertNotFalse($result);
        $groups = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $groups[RowCast::int($row['id'] ?? null)] = RowCast::string($row['grp'] ?? null);
        }
        $statement->close();

        return $groups;
    }

    /** @return array<string, int> How many series a full grouping puts in each group that holds any. */
    private function fullCounts(): array
    {
        $counts = array_count_values($this->fullGroups());
        $ordered = [];
        foreach (EpisodeOrderGroup::cases() as $group) {
            if (($counts[$group->value] ?? 0) > 0) {
                $ordered[$group->value] = $counts[$group->value];
            }
        }

        return $ordered;
    }

    /** @return array<int, string> The stored group of every series in one, by title and then ID. */
    private function storedGroups(): array
    {
        $groups = [];
        foreach ($this->rows('SELECT media_title_id, review_group FROM cache_episode_order_groups WHERE review_group IS NOT NULL ORDER BY sort_title, media_title_id') as $row) {
            $groups[RowCast::int($row['media_title_id'] ?? null)] = RowCast::string($row['review_group'] ?? null);
        }

        return $groups;
    }

    /** The orders are asked for in the language a person chose for the series, as its episodes are. */
    public function testASeriesOrdersAreFetchedInItsChosenLanguage(): void
    {
        $this->series(1, fits: 0);
        $this->series(2, fits: 0);
        $this->exec("INSERT INTO media_title_metadata_choices (media_title_id, provider_language, chosen_at) VALUES (1, 'es-MX', '" . self::NOW . "')");
        $this->exec("UPDATE metadataprovider_titles SET provider_id = '50' WHERE service = '" . self::TMDB . "'");

        self::assertTrue($this->review()->fetchOrders(1)->isFailure(), 'TMDB holds no such series here.');
        self::assertSame('es-MX', $this->tmdb->locale?->language);

        self::assertTrue($this->review()->fetchOrders(2)->isFailure());
        self::assertSame('en-US', $this->tmdb->locale?->language);
    }

    /**
     * An ended series is grouped as any other: whether it has ended, which order Plex is set to,
     * whether Plex holds its episodes, and what Plex shows change nothing.
     */
    public function testAnEndedSeriesIsGroupedAsAnyOtherByWhatFitsAndWhatServersShow(): void
    {
        $this->series(1, fits: 0, status: 'ended');
        $this->plex(1);
        $this->series(2, fits: 0, status: 'ended');
        $this->plex(2, order: 'tmdbAiring');
        $this->series(4, fits: 0, status: 'ended');
        $this->plex(4);
        $this->exec(EpisodeMapRows::set(['episodes_fit' => 0], 'media_title_id = 4 AND connection_id = 4'));
        $this->series(5, fits: 0, status: 'ended');
        $this->plex(5);
        $this->exec('DELETE FROM mediaserver_entries WHERE media_entry_id = 5101');
        $this->exec("UPDATE metadataprovider_titles SET episode_order_source = 'media_manager' WHERE service = 'thetvdb'");
        self::assertSame([1, 2, 5], $this->titles(EpisodeOrderGroup::Fits), "Tabularr numbers series 1, 2, and 5 by TVDB's order, which Sonarr uses and which fits, and Plex shows no file of them wrong.");
        self::assertSame([4], $this->titles(EpisodeOrderGroup::Needs), 'No order fits series 4.');

        $this->exec("UPDATE mediaserver_entries SET shown_episode = 'another' WHERE media_entry_id = 1101");
        self::assertSame([1, 2, 5], $this->titles(EpisodeOrderGroup::Fits), 'A file Plex shows wrong is Media Server Matching\'s question.');
    }

    /**
     * Media Server Matching asks only what each media server shows: a series is in Media Server: No
     * Match while a server shows a file of a kind that is on as the wrong episode, hidden files left
     * out, whatever Episode Matching says of it. It is under Wrong Order when such a server shows the
     * series in an order that lacks files and offers another that has every file, as the card's
     * column of that server says Offered, and in the other half when the order the server shows
     * already has every file, when no order it offers has, or when its only wrong files are specials.
     */
    public function testMediaServerMatchingSplitsTheSeriesByWhetherAnOrderTheServerOffersHasEveryFile(): void
    {
        $now = self::NOW;
        $kinds = [\App\Library\EpisodeGuard\ShownEpisodeKind::Another];
        $this->series(1, fits: 0);
        $this->order(1, 'g1', same: 2);
        $this->plex(1, offers: '[{"id":"tmdbAiring","name":"The Movie Database (Aired)","tmdb":"aired"},{"id":"tmdbGroup-g1","name":"g1","tmdb":"g1"}]');
        $this->series(2, fits: 1);
        $this->plex(2, order: 'tmdbAiring', offers: '[{"id":"tmdbAiring","name":"The Movie Database (Aired)","tmdb":"aired"},{"id":"tvdbAiring","name":"TheTVDB (Aired)","tmdb":"","stopped":true}]');
        $this->series(3, fits: 0);
        $this->tvdb(3, fits: 1, source: 'media_manager');
        $this->jellyfin(3, wrong: true);
        $this->exec("UPDATE mediaserver_titles SET episode_order = 'dvd', remote_episode_order = 'dvd', remote_episode_orders_json = '" . V310EpisodeOrderGroupRules::JELLYFIN_ORDERS . "' WHERE media_title_id = 3");
        $this->series(4, fits: 0);
        $this->order(4, 'g1', same: 2);
        $this->jellyfin(4, wrong: true);
        $this->exec("UPDATE mediaserver_titles SET remote_episode_orders_json = '" . V310EpisodeOrderGroupRules::JELLYFIN_ORDERS . "' WHERE media_title_id = 4");
        $this->series(5, fits: 0);
        $this->order(5, 'g1', same: 2);
        $this->plex(5, offers: '[{"id":"tmdbGroup-g1","name":"g1","tmdb":"g1"}]');
        $this->series(6, fits: 0);
        $this->order(6, 'g1', same: 2);
        $this->plex(6, offers: '[{"id":"tmdbGroup-g1","name":"g1","tmdb":"g1"}]');
        $this->series(7, fits: 0);
        $this->order(7, 'g1', same: 2);
        $this->plex(7, offers: '[{"id":"tmdbGroup-g1","name":"g1","tmdb":"g1"}]');
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (9007, 7, 0, '{$now}', '{$now}')");
        $this->exec('UPDATE media_entries SET media_volume_id = 9007 WHERE id = 7101');
        $this->exec("UPDATE mediaserver_entries SET shown_episode = 'another' WHERE media_entry_id IN (1101, 2101, 5101, 7101)");
        $this->exec("UPDATE mediaserver_entries SET shown_episode = 'unmatched' WHERE media_entry_id = 6101");
        $this->exec("UPDATE mediaserver_entries SET shown_episode_hidden_at = '{$now}' WHERE media_entry_id = 5101");
        $this->exec("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, title, library_type, last_walked_at, episode_order, created_at, updated_at) VALUES (2, 'plex', '7', 'Series', 'show', '{$now}', 'tmdbAiring', '{$now}', '{$now}')");

        $groups = $this->review()->serverGroups($kinds)->getValue();
        ksort($groups);

        self::assertSame([1 => 'switch', 2 => 'needs', 3 => 'switch', 4 => 'needs', 7 => 'needs'], $groups, implode(' ', [
            'Plex offers TMDB g1, which has every file of series 1, and shows it in its library\'s order, TMDB Aired.',
            'Plex shows series 2 in TMDB Aired, which has every file already, so no other order it offers is the answer.',
            'Jellyfin reads series 3 from TVDB and shows it in DVD, and TVDB Aired has every file and Jellyfin offers it.',
            'Jellyfin offers none of TMDB\'s episode groups by their own ids, so TMDB g1 is no answer for series 4.',
            'A person hid the wrong file of series 5, the kind of series 6\'s file is off, and series 7 shows only a special wrong.',
        ]));
        self::assertSame([1, 4, 5, 6, 7], $this->titles(EpisodeOrderGroup::Switch), 'Episode Matching judges Tabularr alone: TMDB g1 has every file of each, and Tabularr numbers them by TMDB Aired, whatever the servers show.');
    }

    /**
     * The Matches list counts the halves of Media Server: No Match on every page of Metadata
     * Matches, so the halves are stored for every worker, which needs every column their read
     * takes to have a change count, and a change to the order a Plex library shows moves them.
     */
    public function testTheHalvesOfMediaServerNoMatchAreKeptUntilATableTheyReadChanges(): void
    {
        $kinds = [\App\Library\EpisodeGuard\ShownEpisodeKind::Another];
        $this->series(1, fits: 0);
        $this->order(1, 'g1', same: 2);
        $this->plex(1, offers: '[{"id":"tmdbAiring","name":"The Movie Database (Aired)","tmdb":"aired"},{"id":"tmdbGroup-g1","name":"g1","tmdb":"g1"}]');
        $this->exec("UPDATE mediaserver_entries SET shown_episode = 'another' WHERE media_entry_id = 1101");
        $now = self::NOW;
        $this->exec("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, last_walked_at, created_at, updated_at, episode_order) VALUES (2, 'plex', '7', '{$now}', '{$now}', '{$now}', 'tmdbAiring')");

        self::assertSame([1 => 'switch'], $this->review()->serverGroups($kinds)->getValue());
        self::assertSame([['count_key' => 'server-order-groups-by-library:another']], $this->rows("SELECT count_key FROM runtime.cache_shared_counts WHERE count_key LIKE 'server-order-groups-by-library:%'"), 'The halves are stored for every worker.');

        $this->exec("UPDATE mediaserver_libraries SET episode_order = 'tmdbGroup-g1'");
        self::assertSame([1 => 'needs'], $this->review()->serverGroups($kinds)->getValue(), 'A Plex library set to TMDB g1 shows series 1 in an order that has every file already.');
    }

    /**
     * A Plex server that holds a series in two libraries is judged by both: the series follows each
     * library's default, and the library whose default lacks files shows those files wrong, so the
     * series is under Wrong Order while the server offers TMDB g1, which has every file, and the card
     * names the order of that library.
     */
    public function testAServerThatHoldsASeriesInTwoLibrariesIsJudgedByEach(): void
    {
        $now = self::NOW;
        $kinds = [\App\Library\EpisodeGuard\ShownEpisodeKind::Another];
        $this->series(1, fits: 0);
        $this->order(1, 'g1', same: 2);
        $offers = '[{"id":"tmdbAiring","name":"The Movie Database (Aired)","tmdb":"aired"},{"id":"tmdbGroup-g1","name":"The Movie Database (g1)","tmdb":"g1"}]';
        $this->plex(1, offers: $offers);
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, remote_episode_orders_json, created_at, updated_at) VALUES (1, 2, 'plex', '8', 'r1-4k', '{$offers}', '{$now}', '{$now}')");
        $this->exec("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, title, library_type, last_walked_at, episode_order, created_at, updated_at) VALUES
            (2, 'plex', '7', 'Series', 'show', '{$now}', 'tmdbGroup-g1', '{$now}', '{$now}'), (2, 'plex', '8', 'Series 4K', 'show', '{$now}', 'tmdbAiring', '{$now}', '{$now}')");
        $this->exec("UPDATE mediaserver_entries SET shown_episode = 'another' WHERE media_entry_id = 1101");

        self::assertSame([1 => 'switch'], $this->review()->serverGroups($kinds)->getValue(), 'Series 4K shows the series in TMDB Aired, which lacks a file.');
        self::assertSame('Plex shows this series in TMDB Aired, its library\'s default, because the series sets no order of its own.', $this->userOf('plex')[2] ?? null, 'The card names the library the half is judged by.');

        $this->exec("UPDATE mediaserver_libraries SET episode_order = 'tmdbGroup-g1'");
        self::assertSame([1 => 'needs'], $this->review()->serverGroups($kinds)->getValue(), 'Both libraries show TMDB g1, which has every file.');
    }

    /**
     * A Plex show on its library's default order, whose library Tabularr has not read the order of,
     * shows an order that is not known, so it is no reason for Wrong Order, and the card says that the
     * order is not read yet.
     */
    public function testAPlexOrderNotReadYetPutsNoSeriesUnderWrongOrder(): void
    {
        $now = self::NOW;
        $kinds = [\App\Library\EpisodeGuard\ShownEpisodeKind::Another];
        $this->series(1, fits: 0);
        $this->order(1, 'g1', same: 2);
        $this->plex(1, offers: '[{"id":"tmdbAiring","name":"The Movie Database (Aired)","tmdb":"aired"},{"id":"tmdbGroup-g1","name":"The Movie Database (g1)","tmdb":"g1"}]');
        $this->exec("UPDATE mediaserver_entries SET shown_episode = 'another' WHERE media_entry_id = 1101");

        self::assertSame([1 => 'needs'], $this->review()->serverGroups($kinds)->getValue());
        self::assertSame([null, '', 'Plex shows this series in its library\'s default order, which Tabularr has not read yet.'], $this->userOf('plex'));

        $this->exec("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, title, library_type, last_walked_at, episode_order, created_at, updated_at) VALUES (2, 'plex', '7', 'Series', 'show', '{$now}', 'tmdbAiring', '{$now}', '{$now}')");
        self::assertSame([1 => 'switch'], $this->review()->serverGroups($kinds)->getValue(), 'Once read, TMDB Aired lacks a file and Plex offers TMDB g1.');
    }

    public function testTheSeriesWhoseFilesAPickedOrderLacksAreNamed(): void
    {
        $this->series(1, fits: 0);
        $this->order(1, 'g1', same: 1);
        $this->series(2, fits: 0);
        $this->order(2, 'g1', same: 2);
        $this->series(3, fits: 0);
        $this->exec('UPDATE metadataprovider_episode_orders SET without_match = 1 WHERE media_title_id = 1');
        $pick = static fn(string $service): EpisodeOrderPick => new EpisodeOrderPick($service, new MetadataProviderEpisodeOrder(EpisodeOrder::Alternate, 'g1', 'g1'));

        self::assertSame([1], $this->review()->lacking([1 => $pick(self::TMDB), 2 => $pick(self::TMDB), 3 => $pick(self::TMDB)])->getValue());
        self::assertSame([], $this->review()->lacking([1 => $pick('thetvdb')])->getValue(), "TVDB's other orders are not stored.");
        self::assertSame([], $this->review()->lacking([])->getValue());
    }

    public function testASeriesOfNoFileIsInNoGroup(): void
    {
        $this->series(1, fits: 0);
        $this->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "'");

        self::assertSame([], array_filter($this->review()->counts()->getValue()));
        self::assertSame([], $this->review()->linesFor(1)->getValue());
        self::assertTrue($this->review()->compare(1, self::TMDB, 'aired:')->isInvalidArgumentFailure());
    }

    public function testARowHoldsTheBestOrderTheOneInUseAndWhetherPlexOffersIt(): void
    {
        $this->series(1, fits: 0);
        $this->order(1, 'g1', same: 2);
        $this->order(1, '', same: 1, other: 1);
        $this->plex(1, offers: '[{"id":"tmdbAiring","name":"The Movie Database (Aired)","tmdb":"aired"}]');
        $this->exec(EpisodeMapRows::set(['episodes_fit' => 0, 'episodes_at_number' => 1, 'episodes_at_another' => 1, 'episodes_at_special' => 1], "media_title_id = 1 AND service = 'thetvdb'"));

        $row = $this->review()->page(EpisodeOrderGroup::Switch, 20, 0)->getValue()[0];
        self::assertInstanceOf(EpisodeOrderReviewRow::class, $row);
        self::assertSame(['alternate:g1', 'aired:', 'aired:'], array_map(static fn(EpisodeOrderLine $line): string => $line->value, $row->lines));
        self::assertSame('1 at another number, which is a special', $row->lines[2]->elsewhere(), 'The stored count of TVDB specials reaches the card.');
        self::assertSame('g1', $row->best()?->label);
        self::assertSame(EpisodeOrderLine::NOT_OFFERED, $row->best()->offered);
        self::assertSame(EpisodeOrderLine::OFFERED, $row->lines[1]->offered);
        self::assertTrue($row->lines[1]->inUse);
        self::assertSame(['Wrong Order', 'TMDB g1 matches every episode'], [$row->label(), $row->detail()]);
        self::assertSame('', $row->note(), 'The panel says what Plex cannot do.');
        self::assertStringContainsString('does not list this order', array_find($row->reaches(0, new DateFormatter()), static fn(EpisodeOrderReach $panel): bool => $panel->name === 'Plex')->why ?? '');
        self::assertSame([1, 2], $row->seasonTable()['seasons']);
        self::assertSame([1, 1], $row->seasonTable()['rows'][0]['cells']);
        self::assertSame([['disk'], ['best'], ['tmdb'], ['tvdb']], array_column($row->seasonTable()['rows'], 'keys'), 'Every TMDB order is a row, and TVDB is the last.');

        $this->exec("UPDATE mediaserver_titles SET remote_episode_orders_json = '[{\"id\":\"aired\",\"name\":\"Aired\",\"tmdb\":\"\"}]'");
        $row = $this->review()->page(EpisodeOrderGroup::Switch, 20, 0)->getValue()[0];
        self::assertSame(EpisodeOrderLine::OFFERED_UNKNOWN, $row->best()?->offered, 'A show Plex has not refreshed lists no TMDB order, which is no answer.');
        self::assertSame(EpisodeOrderLine::OFFERED, $row->lines[2]->offered, 'A show Plex has not refreshed names TVDB\'s aired order by its library\'s id.');
    }

    /**
     * 496-PLEX-TVDB-ORDERS-STAY-SETTABLE: whether Tabularr can set one of TVDB's orders in Plex
     * comes from the orders Plex lists for the series, its Deprecated ones included, so TVDB's row
     * is Offered while Plex lists it and Not offered once Plex lists it no longer.
     */
    public function testATvdbOrderIsOfferedWhilePlexListsIt(): void
    {
        $this->series(1, fits: 0);
        $this->order(1, 'g1', same: 2);
        $this->order(1, '', same: 1, other: 1);
        $this->plex(1, offers: '[{"id":"tmdbAiring","name":"The Movie Database (Aired)","tmdb":"aired"},{"id":"tvdbAiring","name":"TheTVDB (Aired)","tmdb":"","stopped":true}]');
        $this->exec(EpisodeMapRows::set(['episodes_fit' => 0, 'episodes_at_number' => 1, 'episodes_at_another' => 1], "media_title_id = 1 AND service = 'thetvdb'"));

        $tvdb = static fn(EpisodeOrderReviewRow $row): ?EpisodeOrderLine => array_find($row->lines, static fn(EpisodeOrderLine $line): bool => $line->service === 'thetvdb');
        $row = $this->review()->page(EpisodeOrderGroup::Switch, 20, 0)->getValue()[0];
        self::assertSame(EpisodeOrderLine::OFFERED, $tvdb($row)?->offered);
        self::assertSame(EpisodeOrderLine::NOT_UPDATED, array_find($row->seasonTable()['rows'], static fn(array $one): bool => $one['tvdb'])['inPlex'] ?? null);

        $this->exec("UPDATE mediaserver_titles SET remote_episode_orders_json = '[{\"id\":\"tmdbAiring\",\"name\":\"The Movie Database (Aired)\",\"tmdb\":\"aired\"}]'");
        $row = $this->review()->page(EpisodeOrderGroup::Switch, 20, 0)->getValue()[0];
        self::assertSame(EpisodeOrderLine::NOT_OFFERED, $tvdb($row)?->offered, 'Plex lists it no longer, so it cannot be set.');
    }

    /**
     * A series that sets no order in Plex follows its library's, which the card names as the Set
     * Episode Order in Plex dialog does, from the show's own list of names, once the library's order
     * is known.
     */
    public function testARowNamesTheOrderOfTheLibraryASeriesFollows(): void
    {
        $this->series(1, fits: 0);
        $this->order(1, 'g1', same: 2);
        $this->plex(1, offers: '[{"id":"tmdbAiring","name":"The Movie Database (Aired)","tmdb":"aired"},{"id":"tvdbAiring","name":"TheTVDB (Aired)","tmdb":""}]');
        $serverOrder = fn(): string => $this->review()->rowFor(1)->getValue()->serverOrder ?? 'no row';

        self::assertSame("Plex: the library's default order", $serverOrder(), 'Nothing is known of the library yet.');

        $this->exec("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, title, library_type, last_walked_at, episode_order, created_at, updated_at)
            VALUES (2, 'plex', '7', 'Series', 'show', '" . self::NOW . "', 'aired', '" . self::NOW . "', '" . self::NOW . "')");
        self::assertSame(NameMark::fromStars('Plex: the library\'s default, Alternate, which is *TVDB Aired*'), $serverOrder(), 'Plex names the library\'s `aired` Alternate, and a show on it follows TheTVDB\'s aired order.');

        $this->exec("UPDATE mediaserver_libraries SET episode_order = 'tmdbAiring'");
        self::assertSame("Plex: the library's default, The Movie Database (Aired)", $serverOrder());
    }

    /**
     * The In Plex column says which order the series is set to in Plex, or which its library sets
     * when it follows its library, and the Used in Tabularr tag of the order Tabularr numbers the
     * series by says where it came from.
     */
    /** The Plex panel warns of the hints Tabularr wrote, so the row names their order, and an emptied file holds none. */
    public function testARowNamesTheOrderOfTheHintsTabularrWrote(): void
    {
        $this->series(1, fits: 0);
        $this->order(1, '', same: 1, other: 1);
        $row = fn(): EpisodeOrderReviewRow => $this->review()->rowFor(1)->getValue() ?? self::fail('no row');
        self::assertSame('', $row()->hintsOrder);

        $records = new \App\MediaServer\Plexmatch\PlexmatchRepository($this->main, $this->logger, $this->factory);
        $written = new \App\MediaServer\Plexmatch\PlexmatchRecord('/plexmatch/Some Show', 1, \App\MediaServer\Plexmatch\PlexmatchState::Written, 'abc', [], 'tmdbAiring');
        self::assertTrue($records->save($written)->isSuccess());
        self::assertSame('tmdbAiring', $row()->hintsOrder);

        self::assertTrue($records->save(new \App\MediaServer\Plexmatch\PlexmatchRecord('/plexmatch/Some Show', 1, \App\MediaServer\Plexmatch\PlexmatchState::Emptied, 'def', [], 'tmdbAiring'))->isSuccess());
        self::assertSame('', $row()->hintsOrder, 'An emptied file gives no file an episode.');
    }

    /**
     * m519g: a run of Write .plexmatch Files that found no line turns the card's button off with the
     * run's reason, in the words of the run's row, until a sync of the Plex connection changes what
     * Plex shows of the series.
     */
    public function testARowSaysWhyTheLastRunFoundNoLineUntilPlexShowsTheSeriesOtherwise(): void
    {
        $this->series(1, fits: 0);
        $this->order(1, '', same: 1, other: 1);
        $this->plex(1, 'tmdbAiring');
        $row = fn(): EpisodeOrderReviewRow => $this->review()->rowFor(1)->getValue() ?? self::fail('no row');
        self::assertSame('', $row()->plexmatchOff);

        $noLines = new \App\MediaServer\Plexmatch\PlexmatchNoLineRepository($this->main, $this->logger, $this->factory);
        self::assertTrue($noLines->remember(1, ['plex-2'], \App\MediaServer\Plexmatch\PlexmatchNoLine::Unsure, 'The Movie Database (Aired)')->isSuccess());
        self::assertSame('No .plexmatch file was written. Each file that is not right by its file name has no sure episode in The Movie Database (Aired).', $row()->plexmatchOff);
        foreach ([\App\MediaServer\Plexmatch\PlexmatchNoLine::Taken, \App\MediaServer\Plexmatch\PlexmatchNoLine::TakenShownRight] as $taken) {
            self::assertTrue($noLines->remember(1, ['plex-2'], $taken, 'The Movie Database (Aired)')->isSuccess());
            self::assertSame('No .plexmatch file was written, because each line would give a file an episode number that another file already has.', $row()->plexmatchOff, 'm519j item 4: the tooltip says the run\'s sentence and ends with a period.');
        }

        $this->exec("UPDATE mediaserver_entries SET shown_episode = 'another'");
        self::assertSame('', $row()->plexmatchOff, 'A sync changed what Plex shows of the series, so a run may find a line now.');
    }

    /**
     * m519i: a row names each server whose series Set Episode Order read and kept while no sync
     * stored the series' episodes there, so its cell counts from that read rather than say Not read
     * yet. A server a sync counted is left out, because its own count stands.
     */
    public function testARowNamesTheServersWhoseOnlyReadOfTheSeriesIsTheDialogs(): void
    {
        $this->series(1, fits: 0);
        $this->order(1, '', same: 1, other: 1);
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES (1, 2, 'plex', '7', 'r1', '" . self::NOW . "', '" . self::NOW . "')");
        $row = fn(): EpisodeOrderReviewRow => $this->review()->rowFor(1)->getValue() ?? self::fail('no row');
        self::assertSame([], $row()->keptReads);

        $this->exec("INSERT INTO runtime.mediaserver_order_reads (connection_id, media_title_id, server_id, fingerprint, remote_ids, read_at, shows_json, episodes_json) VALUES (2, 1, 's', 'f', 'r1', 1, '[]', '{}')");
        self::assertSame([2], $row()->keptReads);

        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES (1101, 2, 'plex', '7', 'e1', '" . self::NOW . "', '" . self::NOW . "')");
        self::assertSame([2], $row()->keptReads, 'm519j item 2: a sync counted the series there too, and the cell still asks for the kept read\'s count, which stands where the kept read is newer.');
    }

    /**
     * The planner's item 6 of round 2 (owner, 2026-12-12): while a server does not show the order Set
     * Episode Order set yet, its series' card says that the server is still applying the order and when
     * Tabularr reads it again, and gives no wrong, not matched, missing, or not known count, because the server is
     * moving the files. Once the server shows the same files otherwise at two reads in a row, or the
     * follow-up ends, the count is the read's own again.
     */
    public function testAServerStillApplyingANewOrderGivesNoCount(): void
    {
        $this->series(1, fits: 0);
        $this->order(1, '', same: 1, other: 1);
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES (1, 2, 'plex', '7', 'r1', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, shown_episode, created_at, updated_at) VALUES (1101, 2, 'plex', '7', 'e1', 'another', '" . self::NOW . "', '" . self::NOW . "')");
        $row = fn(): EpisodeOrderReviewRow => $this->review()->rowFor(1)->getValue() ?? self::fail('no row');
        $plex = static fn(EpisodeOrderReviewRow $row): ?EpisodeServerShows => array_find($row->servers, static fn(EpisodeServerShows $shows): bool => $shows->connectionId === 2);
        self::assertFalse($plex($row())?->applying() ?? true, 'Plex shows the series in its order.');

        $this->exec("INSERT INTO runtime.mediaserver_order_follow_ups (connection_id, media_title_id, server_id, guid, set_at, reads, next_read_at, waiting_json, outcome_rest, outcome_kind)
            VALUES (2, 1, 's', 'plex://show/1', '2999-12-12 17:44:10', 0, '2999-12-12 17:45:10', '[]', '', '')");
        $shows = $plex($row()) ?? self::fail('no Plex count');
        self::assertTrue($shows->applying());
        self::assertSame('at 5:45 PM', $shows->applyingAt, 'The time of the next read, in the zone of the app\'s dates.');
        // While Set Episode Order reads the series soon after its change, it holds the first owed read
        // past the minute, and the card names the run's own next read (569 6).
        $this->exec("UPDATE runtime.mediaserver_order_follow_ups SET set_at = '2999-12-12 17:50:00', next_read_at = '2999-12-12 17:51:30'");
        self::assertSame('at 5:50 PM', ($plex($row()) ?? self::fail('no Plex count'))->applyingAt, 'The run reads the series 5 seconds after its change.');
        $this->exec("UPDATE runtime.mediaserver_order_follow_ups SET set_at = '2999-12-12 17:44:10', next_read_at = '2999-12-12 17:45:10'");
        $cell = EpisodeOrderReviewRow::shownCell($shows, 'plex-2', 'Plex');
        self::assertSame(['Updating'], $cell['values'], 'The busy icon and Updating stand in place of any count (owner, m561c).');
        self::assertSame('Plex is still applying the new order. Tabularr reads this series again at 5:45 PM.', $cell['tip'] ?? '');
        self::assertFalse($cell['wrong'], 'No count is shown, so nothing is marked wrong.');
        self::assertTrue($cell['applying'] ?? false);
        self::assertSame('plex-2', $cell['connection'], 'The cell opens the dialog, which says the same.');

        $this->exec('UPDATE runtime.mediaserver_order_follow_ups SET waiting_json = \'{"files":[],"stopped":true}\'');
        $stopped = $plex($row());
        self::assertNotNull($stopped);
        self::assertFalse($stopped->applying(), 'Plex showed the same files otherwise at two reads in a row, so the card counts them while the later reads still look.');

        $this->exec('DELETE FROM runtime.mediaserver_order_follow_ups');
        $done = $plex($row());
        self::assertNotNull($done);
        self::assertFalse($done->applying(), 'A read found Plex done, so the count is the read\'s own.');
    }

    /**
     * A follow-up read whose time has passed, because Finish Media Server Reads waits behind other work
     * or its queue is paused, says the read comes when the task runs, and never a time of day that is
     * already over, which would say a read that did not happen.
     */
    public function testAFollowUpReadWhoseTimeHasPassedNamesNoTime(): void
    {
        $this->series(1, fits: 0);
        $this->order(1, '', same: 1, other: 1);
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES (1, 2, 'plex', '7', 'r1', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, shown_episode, created_at, updated_at) VALUES (1101, 2, 'plex', '7', 'e1', 'another', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO runtime.mediaserver_order_follow_ups (connection_id, media_title_id, server_id, guid, set_at, reads, next_read_at, waiting_json, outcome_rest, outcome_kind)
            VALUES (2, 1, 's', 'plex://show/1', '" . self::NOW . "', 0, '2026-01-01 17:45:10', '[]', '', '')");
        $shows = array_find($this->review()->rowFor(1)->getValue()->servers ?? [], static fn(EpisodeServerShows $shows): bool => $shows->connectionId === 2) ?? self::fail('no Plex count');

        self::assertSame(NameMark::fromStars('Plex is still applying the new order. Tabularr reads this series again when *Finish Media Server Reads* runs.'), EpisodeOrderReviewRow::shownCell($shows, 'plex-2', 'Plex')['tip'] ?? '');
    }

    public function testARowSaysWhichOrderPlexShowsAndWhichTabularrUses(): void
    {
        $this->series(1, fits: 0);
        $this->order(1, 'g1', same: 2);
        $this->order(1, '', same: 1, other: 1);
        $this->plex(1, offers: '[{"id":"tmdbAiring","name":"The Movie Database (Aired)","tmdb":"aired"},{"id":"tmdbGroup-g1","name":"The Movie Database (g1)","tmdb":"g1"}]');
        $this->exec("UPDATE metadataprovider_titles SET episode_order_source = 'media_manager' WHERE service = 'themoviedb'");
        $this->exec("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, title, library_type, last_walked_at, episode_order, created_at, updated_at)
            VALUES (2, 'plex', '7', 'Series', 'show', '" . self::NOW . "', 'tmdbAiring', '" . self::NOW . "', '" . self::NOW . "')");
        $row = fn(): EpisodeOrderReviewRow => $this->review()->rowFor(1)->getValue() ?? self::fail('no row');

        self::assertSame(['', EpisodeOrderLine::PLEX_LIBRARY, ''], array_map(static fn(EpisodeOrderLine $line): string => $line->inPlexNow, $row()->lines));
        self::assertSame("Plex: the library's default, The Movie Database (Aired)", $row()->serverOrder);
        self::assertSame('from the media manager', $row()->orderSource, 'The order of the media manager is the TVDB order of that kind, so Tabularr numbers the series by TVDB Aired, and no media manager names the files here, so its name is not known.');

        $this->exec("UPDATE metadataprovider_titles SET episode_order_source = 'media_server' WHERE service = 'themoviedb'");
        self::assertSame('matches Plex', $row()->orderSource, 'Plex named only the kind of order the series is in.');
        $this->exec("UPDATE metadataprovider_titles SET episode_order_request = 'id:g1' WHERE service = 'themoviedb'");
        self::assertSame('from Plex', $row()->orderSource, 'Plex named this TMDB episode group by its id.');
        $this->exec("UPDATE metadataprovider_titles SET episode_order_fell_back = 1 WHERE service = 'themoviedb'");
        self::assertSame('', $row()->orderSource, 'TMDB did not offer the group Plex named, so the order in use came from elsewhere.');
        $this->exec("UPDATE metadataprovider_titles SET episode_order_source = 'nfo_file', episode_order_request = 'aired', episode_order_fell_back = 0 WHERE service = 'themoviedb'");
        self::assertSame('matches the NFO file', $row()->orderSource);
        $this->exec("UPDATE metadataprovider_titles SET episode_order_source = 'library' WHERE service = 'themoviedb'");
        self::assertSame("the library's default", $row()->orderSource);

        $this->exec("UPDATE mediaserver_titles SET remote_episode_order = 'tmdbGroup-g1', episode_order_group = 'g1'");
        $this->exec("UPDATE metadataprovider_titles SET episode_order_source = 'user' WHERE service = 'themoviedb'");
        self::assertSame([EpisodeOrderLine::PLEX_CURRENT, '', ''], array_map(static fn(EpisodeOrderLine $line): string => $line->inPlexNow, $row()->lines));
        self::assertSame('your choice', $row()->orderSource);

        $this->exec("UPDATE mediaserver_titles SET remote_episode_order = 'tvdbAiring', episode_order_group = NULL");
        self::assertSame(['', '', EpisodeOrderLine::PLEX_CURRENT], array_map(static fn(EpisodeOrderLine $line): string => $line->inPlexNow, $row()->lines), 'TheTVDB\'s row is the one Plex shows.');

        $this->exec("UPDATE mediaserver_titles SET remote_episode_order = NULL");
        $this->exec("UPDATE mediaserver_libraries SET episode_order = 'aired'");
        self::assertSame(['', '', EpisodeOrderLine::PLEX_LIBRARY], array_map(static fn(EpisodeOrderLine $line): string => $line->inPlexNow, $row()->lines), 'Alternate is TheTVDB\'s aired order.');
    }

    /**
     * 496-PLEX-TVDB-ORDERS-STAY-SETTABLE 4: each icon of the Used By column links to the series in
     * its app: Tabularr's to the series' page, Sonarr's to its series page by the slug, and each
     * media server's to its page of the series by the id it holds, built as Metadata Matches builds
     * its Open in links, and an app with no address to link to stays a plain icon.
     */
    public function testEachAppsIconLinksToTheSeriesInThatApp(): void
    {
        $now = self::NOW;
        $this->series(1, fits: 0);
        $this->order(1, 'g1', same: 2);
        $this->order(1, '', same: 1, other: 1);
        $this->plex(1, offers: '[{"id":"tmdbAiring","name":"The Movie Database (Aired)","tmdb":"aired"}]');
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, title, slug, episode_order, episode_order_name, created_at, updated_at) VALUES (1, 1, 'sonarr', '7', 'Series 1', 'series-1', 'official', 'Aired Order', '{$now}', '{$now}')");
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (5, 'jellyfin-5', 'Living Room', 'jellyfin')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES (1, 5, 'jellyfin', 'j', 'none', '{$now}', '{$now}')");
        $links = fn(): array => array_map(static fn(EpisodeOrderUser $user): array => [$user->logo, $user->url, $user->opens], $this->card(1)->usedBy);

        self::assertSame([
            [EpisodeOrderUser::TABULARR, TitlePage::path(1, 'Series 1'), 'Tabularr'],
            ['sonarr', 'http://sonarr.test/series/series-1', 'Sonarr'],
            ['jellyfin', '', ''],
            ['plex', 'http://plex.test/item/r1', 'Plex'],
        ], $links(), 'Jellyfin gives no address for the series, so its icon links nowhere.');

        $sonarr = array_find($this->card(1)->usedBy, static fn(EpisodeOrderUser $user): bool => $user->logo === 'sonarr');
        self::assertNotNull($sonarr);
        $html = $sonarr->usedByHtml();
        self::assertStringContainsString('href="http://sonarr.test/series/series-1" target="_blank" rel="noreferrer noopener"', $html);
        self::assertStringContainsString('data-tooltip="' . ViewEscape::escape($sonarr->why . ' Click to open this series in Sonarr.') . '"', $html, 'The tooltip keeps why and adds where the click goes.');
        $tabularr = array_find($this->card(1)->usedBy, static fn(EpisodeOrderUser $user): bool => $user->logo === EpisodeOrderUser::TABULARR);
        self::assertNotNull($tabularr);
        self::assertStringNotContainsString('target=', $tabularr->usedByHtml(), 'Tabularr\'s page opens in place, as the card\'s title does.');
        self::assertStringNotContainsString('<a ', $tabularr->usedByHtml(false), 'On the series\' own page Tabularr\'s icon opens nothing.');
    }

    /**
     * OWNER-ORDER-USED-BY-ICONS: each app that uses an order of the series puts its icon on that
     * order's row, Tabularr first, then Sonarr, then each media server by its name, and its tooltip
     * says why. Tabularr's says where its order came from, in the words the Used in Tabularr tag
     * gave. An order the table has no row for is named as such.
     */
    public function testEachAppsIconStandsOnTheOrderItUses(): void
    {
        $now = self::NOW;
        $this->series(1, fits: 0);
        $this->order(1, 'g1', same: 2);
        $this->order(1, '', same: 1, other: 1);
        $this->plex(1, offers: '[{"id":"tmdbAiring","name":"The Movie Database (Aired)","tmdb":"aired"},{"id":"tmdbGroup-g1","name":"The Movie Database (g1)","tmdb":"g1"}]');
        $this->exec("UPDATE metadataprovider_titles SET episode_order_source = 'media_manager' WHERE service = 'themoviedb'");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, title, episode_order, episode_order_name, created_at, updated_at) VALUES (1, 1, 'sonarr', '7', 'Series 1', 'official', 'Aired Order', '{$now}', '{$now}')");
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (5, 'jellyfin-5', 'Jellyfin', 'jellyfin')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES (1, 5, 'jellyfin', 'j', 'j1', '{$now}', '{$now}')");
        $users = fn(): array => array_map(static fn(EpisodeOrderUser $user): array => [$user->logo, $user->line, $user->why], $this->card(1)->usedBy);

        self::assertSame([
            [EpisodeOrderUser::TABULARR, 2, 'Tabularr numbers this series by TVDB Aired (from Sonarr).'],
            ['sonarr', 2, 'Sonarr numbers the files of this series in TVDB Aired, the episode order the series has in Sonarr.'],
            ['jellyfin', 1, 'Jellyfin shows this series in the aired order, its default, because the series sets no display order of its own.'],
            ['plex', null, 'Plex shows this series in its library\'s default order, which Tabularr has not read yet.'],
        ], $users());

        // OWNER-ORDER-CARD-ONE-ORDER 5: a server whose episodes of the series carry TheTVDB's IDs and
        // no TMDB ID reads them from TheTVDB, so its aired order is TheTVDB's, not TMDB's.
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, tvdb_id, created_at, updated_at) VALUES (1101, 5, 'jellyfin', 'j', 'je1', 7, '{$now}', '{$now}')");
        self::assertSame([2, 'Jellyfin shows this series in the aired order, its default, because the series sets no display order of its own, and Jellyfin reads its episodes from TVDB.'], array_slice($users()[2], 1));
        // Jellyfin's TMDB source gives an episode its TVDB ID and no TMDB ID, so the library's own source says which provider it is (lab, 2026-12-23).
        $this->exec("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, title, library_type, last_walked_at, episode_order, created_at, updated_at) VALUES (5, 'jellyfin', 'j', 'Series', 'tvshows', '{$now}', 'tmdb', '{$now}', '{$now}')");
        self::assertSame([1, 'Jellyfin shows this series in the aired order, its default, because the series sets no display order of its own, and Jellyfin reads its episodes from TMDB.'], array_slice($users()[2], 1));
        $this->exec("UPDATE mediaserver_libraries SET episode_order = 'tvdb' WHERE connection_id = 5");
        self::assertSame([2], array_slice($users()[2], 1, 1), 'A library that reads TVDB first is as it was.');
        // With both sources on, the episodes hold the IDs of both, and the one the library puts first is the one it follows.
        $this->exec("UPDATE mediaserver_entries SET tmdb_id = 9 WHERE connection_id = 5");
        self::assertSame([2, 'Jellyfin shows this series in the aired order, its default, because the series sets no display order of its own, and Jellyfin reads its episodes from TVDB.'], array_slice($users()[2], 1));
        $this->exec("UPDATE mediaserver_libraries SET episode_order = NULL WHERE connection_id = 5");
        self::assertSame([1, 'Jellyfin shows this series in the aired order, its default, because the series sets no display order of its own, and Jellyfin reads its episodes from TMDB.'], array_slice($users()[2], 1), 'No listing has said it.');
        $this->exec("DELETE FROM mediaserver_entries WHERE connection_id = 5");

        $this->exec("UPDATE mediaserver_titles SET remote_episode_order = 'tmdbGroup-g1', episode_order_group = 'g1' WHERE connection_id = 2");
        self::assertSame([0, 'Plex shows this series in TMDB g1, the order the series is set to.'], array_slice($users()[3], 1));

        $this->exec("UPDATE mediaserver_titles SET remote_episode_order = NULL, episode_order_group = NULL WHERE connection_id = 2");
        $this->exec("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, title, library_type, last_walked_at, episode_order, created_at, updated_at)
            VALUES (2, 'plex', '7', 'Series', 'show', '{$now}', 'aired', '{$now}', '{$now}')");
        self::assertSame([2, 'Plex shows this series in TVDB Aired, its library\'s default, because the series sets no order of its own.'], array_slice($users()[3], 1), 'Plex names a library\'s `aired` Alternate, which is TheTVDB\'s aired order.');

        $this->exec("UPDATE mediamanager_titles SET episode_order = 'dvd', episode_order_name = 'DVD Order'");
        $this->exec("UPDATE mediaserver_titles SET episode_order = 'alternate', remote_episode_order = 'storyArc', remote_episode_order_name = 'Story Arc' WHERE connection_id = 5");
        self::assertSame([
            [null, 'Sonarr numbers the files of this series in TVDB DVD Order, the episode order the series has in Sonarr, which this table has no row for.'],
            [null, 'Jellyfin shows this series in its Story Arc order, the display order the series sets, which this table has no row for.'],
        ], [array_slice($users()[1], 1), array_slice($users()[2], 1)]);

        // Sonarr 4 answers no order, because it numbers every series in TVDB's aired order, the only one it knows.
        $this->exec("UPDATE mediamanager_titles SET episode_order = NULL, episode_order_name = NULL");
        self::assertSame([2, 'Sonarr numbers the files of this series in TVDB Aired, the episode order the series has in Sonarr.'], array_slice($users()[1], 1));

        // A series Sonarr let go keeps only what Sonarr's lookup knows of it, without Sonarr's id for it, and Sonarr uses no order of it.
        $this->exec("UPDATE mediamanager_titles SET remote_id = NULL");
        self::assertSame([EpisodeOrderUser::TABULARR, 'jellyfin', 'plex'], array_column($users(), 0));
    }

    /**
     * K5: Jellyfin's DVD and Absolute show TMDB's group of that kind, which is known only while TMDB
     * has a single group of the kind for the series, so only then does the card offer Set in
     * Jellyfin on that group. Emby's are not offered on a group, because what it shows is not known.
     */
    public function testJellyfinIsSetToATmdbGroupOnlyWhileItIsTheOneGroupOfItsKind(): void
    {
        $now = self::NOW;
        $this->series(1, fits: 0);
        $this->order(1, '', same: 1, other: 1);
        $dvd = static fn(string $group): string => "INSERT INTO metadataprovider_episode_orders (media_title_id, connection_id, service, episode_order, order_id, name, seasons_json, at_number, at_another, needs_review, without_match, fetched_at, created_at, updated_at, members_json)
            VALUES (1, 3, 'themoviedb', 'dvd', '{$group}', 'Disc {$group}', '{\"1\":1,\"2\":1}', 2, 0, 0, 0, '{$now}', '{$now}', '{$now}', '[]')";
        $this->exec($dvd('d1'));
        $this->plex(1);
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (5, 'jellyfin-5', 'Den', 'jellyfin')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, remote_episode_orders_json, created_at, updated_at)
            VALUES (1, 5, 'jellyfin', 'j', 'j1', '" . V310EpisodeOrderGroupRules::JELLYFIN_ORDERS . "', '{$now}', '{$now}')");
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, tmdb_id, created_at, updated_at) VALUES (1101, 5, 'jellyfin', 'j', 'je1', 9, '{$now}', '{$now}')");
        $wishes = function (): array {
            $card = $this->card(1);
            $den = array_find($card->usedBy, static fn(EpisodeOrderUser $user): bool => $user->name === 'Den');
            self::assertNotNull($den);
            $out = [];
            foreach ($den->wishes as $index => $wish) {
                $out[$card->lines[$index]->value] = $wish;
            }
            ksort($out);

            return $out;
        };

        self::assertSame(['aired:' => 'library', 'dvd:d1' => 'order:dvd'], $wishes());

        // After a Set in Jellyfin to DVD, the icon stands on the group the Set was offered on, not on another row of the kind.
        $this->exec($dvd(''));
        $this->exec("UPDATE mediaserver_titles SET episode_order = 'dvd', remote_episode_order = 'dvd', remote_episode_order_name = 'DVD' WHERE connection_id = 5");
        $card = $this->card(1);
        $den = array_find($card->usedBy, static fn(EpisodeOrderUser $user): bool => $user->name === 'Den');
        self::assertNotNull($den);
        self::assertSame('dvd:d1', $card->lines[$den->line ?? -1]->value ?? null, 'Jellyfin\'s DVD shows TMDB\'s one DVD group, where Set in Jellyfin was offered.');
        $this->exec("DELETE FROM metadataprovider_episode_orders WHERE order_id = '' AND episode_order = 'dvd'");
        $this->exec("UPDATE mediaserver_titles SET episode_order = NULL, remote_episode_order = NULL, remote_episode_order_name = NULL WHERE connection_id = 5");

        $this->exec($dvd('d2'));
        self::assertSame(['aired:' => 'library'], $wishes(), 'Two DVD groups: which one Jellyfin shows is not known.');
    }

    /**
     * A series that only a Jellyfin server holds has no In Plex column and no Plex line, even
     * though Jellyfin stores the list of orders it offers as Plex does, because the server line and
     * the In Plex column read only a server that offers a list of orders to choose from.
     */
    public function testASeriesOnlyJellyfinHoldsHasNoPlexColumnOrPlexLine(): void
    {
        $now = self::NOW;
        $this->series(1, fits: 0);
        $this->order(1, '', same: 1, other: 1);
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (5, 'jellyfin-5', 'Den', 'jellyfin')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, remote_episode_orders_json, created_at, updated_at)
            VALUES (1, 5, 'jellyfin', 'j', 'j1', '" . V310EpisodeOrderGroupRules::JELLYFIN_ORDERS . "', '{$now}', '{$now}')");
        $card = $this->card(1);
        $table = $card->seasonTable();

        self::assertSame('', $card->serverOrder, 'No Plex line names the order a Plex server shows.');
        self::assertSame([''], array_values(array_unique(array_column($table['rows'], 'inPlex'))), 'No row fills the In Plex column.');
        self::assertSame(['Den'], array_column($table['displayServers'], 'name'), 'Jellyfin has its own column.');
    }

    /**
     * OWNER-ORDER-MARKS-LAG-SET: a Set in Tabularr moves Tabularr's icon to the chosen order the
     * moment it is saved, with a spinner in its place until the episodes are fetched, a failed fetch
     * puts the failure's mark there, and Undo waits the same way on the order it goes back to.
     */
    public function testSetInTabularrMovesTheTabularrIconAtOnceAndWaitsThereForTheFetch(): void
    {
        $this->series(1, fits: 0);
        $this->order(1, 'g1', same: 2);
        $this->order(1, '', same: 1, other: 1);
        $this->exec("UPDATE metadataprovider_titles SET episode_order_source = 'default' WHERE service = 'themoviedb'");
        $tabularr = fn(): ?array => $this->userOf(EpisodeOrderUser::TABULARR);

        self::assertSame([1, '', 'Tabularr numbers this series by TMDB Aired (the default).'], $tabularr());

        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, episode_order, episode_order_group, episode_order_name, episode_order_chosen_at)
            VALUES (1, 'themoviedb', 'alternate', 'g1', 'g1', '2026-11-24 12:05:00')");
        self::assertSame([0, EpisodeOrderUser::WAITING, 'Tabularr fetches the episodes of this series in TMDB g1 (your choice), and numbers the series by that order once the fetch has finished.'], $tabularr(), 'The icon moves to the chosen order the moment the choice is saved.');

        $this->exec("UPDATE metadataprovider_titles SET episode_order = NULL, episode_order_name = NULL, episode_order_request = NULL, episode_order_source = 'user',
                episodes_failure = 'TMDB did not answer.', updated_at = '2026-11-24 12:06:00' WHERE service = 'themoviedb'");
        self::assertSame([0, EpisodeOrderUser::FAILED, 'Tabularr could not fetch the episodes of this series in TMDB g1: TMDB did not answer.'], $tabularr());

        $this->exec("UPDATE metadataprovider_title_choices SET episode_order_chosen_at = '2026-11-24 12:07:00'");
        self::assertSame(EpisodeOrderUser::WAITING, $this->userOf(EpisodeOrderUser::TABULARR)[1] ?? null, 'A choice saved again after the failure waits for its own fetch.');

        $this->exec("UPDATE metadataprovider_titles SET episode_order = 'alternate', episode_order_name = 'g1', episode_order_request = 'id:g1', episodes_failure = NULL WHERE service = 'themoviedb'");
        self::assertSame([0, '', 'Tabularr numbers this series by TMDB g1 (your choice).'], $tabularr());

        $this->exec('DELETE FROM metadataprovider_title_choices');
        self::assertSame([1, EpisodeOrderUser::WAITING, 'Tabularr fetches the episodes of this series in TMDB Aired (the default), and numbers the series by that order once the fetch has finished.'], $tabularr(), 'Undo waits on the order it goes back to.');
    }

    /**
     * OWNER-ORDER-MARKS-LAG-SET: a Set in Plex that waits in the queue or runs puts a spinner on
     * the order Plex is being set to, a run that failed puts the failure's mark there until Plex
     * shows that order, and a preview, which changes nothing, is no wait.
     */
    public function testSetInPlexWaitsOnTheOrderPlexIsBeingSetTo(): void
    {
        $now = self::NOW;
        $this->series(1, fits: 0);
        $this->order(1, 'g1', same: 2);
        $this->order(1, '', same: 1, other: 1);
        $this->plex(1, offers: '[{"id":"tmdbAiring","name":"The Movie Database (Aired)","tmdb":"aired"},{"id":"tmdbGroup-g1","name":"The Movie Database (g1)","tmdb":"g1"}]');
        $this->exec("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, title, library_type, last_walked_at, episode_order, created_at, updated_at)
            VALUES (2, 'plex', '7', 'Series', 'show', '{$now}', 'tmdbAiring', '{$now}', '{$now}')");
        $plex = fn(): ?array => $this->userOf('plex');
        $run = function (string $status, bool $dryRun, string $error = ''): void {
            $options = '{"connection_ids":["2"],"series":["1=order:tmdbGroup-g1"],"dry_run":' . ($dryRun ? 'true' : 'false') . '}';
            $this->exec("INSERT INTO jobs (task_key, status, options_json, error_message) VALUES ('79e7bc1a', '{$status}', '{$options}', " . ($error === '' ? 'NULL' : "'{$error}'") . ')');
        };

        self::assertSame([1, '', 'Plex shows this series in TMDB Aired, its library\'s default, because the series sets no order of its own.'], $plex());

        $run('completed', dryRun: true);
        self::assertSame('', $this->userOf('plex')[1] ?? null, 'A preview changes nothing in Plex.');

        $run('queued', dryRun: false);
        self::assertSame([0, EpisodeOrderUser::WAITING, 'Plex is being set to show this series in TMDB g1, and shows it in TMDB Aired until the change has finished.'], $plex());

        $this->exec("UPDATE jobs SET status = 'failed', error_message = 'Plex did not answer.' WHERE status = 'queued'");
        self::assertSame([0, EpisodeOrderUser::FAILED, 'Plex could not be set to show this series in TMDB g1, so it still shows it in TMDB Aired: Plex did not answer.'], $plex());

        $this->exec("UPDATE mediaserver_titles SET remote_episode_order = 'tmdbGroup-g1', episode_order_group = 'g1'");
        self::assertSame([0, '', 'Plex shows this series in TMDB g1, the order the series is set to.'], $plex(), 'Once Plex shows the order, the failure is over.');
    }

    public function testTheSideBySideListHoldsEachFileAndTheEpisodesNoFileIsSureOf(): void
    {
        $this->mapped();

        $compared = $this->review()->compare(1, self::TMDB, 'aired:')->getValue();
        self::assertSame(['Series 1', self::TMDB, 'TMDB', 'aired:', false], [$compared['title'], $compared['service'], $compared['provider'], $compared['value'], $compared['answered']]);
        self::assertSame(
            [['S01E01', 'S01E01', EpisodeOrderFit::Same], ['S02E01', 'S01E02', EpisodeOrderFit::Other], ['S02E02', '', EpisodeOrderFit::Missing]],
            array_map(static fn(EpisodeCompareRow $row): array => [$row->number, $row->orderNumber, $row->fit], $compared['rows']),
        );
        self::assertSame(['auto', 'none', '41'], array_column($compared['rows'][0]->options, 'value'), 'A sure match can be wrong.');
        self::assertSame('auto', $compared['rows'][0]->chosen);
        self::assertSame(['auto', 'none'], array_column($compared['rows'][2]->options, 'value'));
        self::assertSame([['value' => '43', 'label' => 'S01E03 Landfall']], $compared['free']);
        self::assertSame(
            [['value' => '41', 'label' => 'S01E01 The Amber Gate (S01E01)'], ['value' => '42', 'label' => 'S01E02 Salt and Copper (S02E01)']],
            $compared['held'],
            'The episode a sure match holds wrongly is offered too.',
        );
        self::assertSame('The Amber Gate', $compared['rows'][0]->name, "A file goes by Sonarr's name.");

        $this->exec("UPDATE metadataprovider_entry_matches SET proofs_json = '[\"Name\",\"Sonarr Differs\"]' WHERE media_entry_id = 1101");
        $this->exec("UPDATE media_files SET filename = 'Series 1 - S01E01 - [WEBDL-1080p] - The Salt Road -GROUP.mkv' WHERE id = 1101");
        $row = $this->review()->compare(1, self::TMDB, 'aired:')->getValue()['rows'][0];
        self::assertSame(['The Salt Road', ''], [$row->name, $row->date], "Where the file's own name names another episode than Sonarr's, the file goes by its own name.");
    }

    /**
     * A file named for another episode than the one Sonarr has it
     * under, which no person decided yet, offers first the two episodes it can be, the one its name
     * gives and Sonarr's, each under its heading, and a Play button for the file, so a person can
     * watch it and decide in the same dialog. A file Sonarr agrees with offers neither.
     */
    public function testAFileNamedOtherwiseThanSonarrOffersBothEpisodesAndCanBePlayed(): void
    {
        $this->mapped();
        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'review', provider_id = '42', provider_ids_json = '[\"42\"]', proofs_json = '[\"Name\",\"Sonarr Differs\"]' WHERE media_entry_id = 1101");
        $this->exec("UPDATE media_files SET filename = 'Series 1 - S01E01 - [WEBDL-1080p] - Salt and Copper -GROUP.mkv' WHERE id = 1101");

        $rows = $this->review()->compare(1, self::TMDB, 'aired:')->getValue()['rows'];

        self::assertTrue($rows[0]->named);
        self::assertSame(
            [['value' => '42', 'label' => 'S01E02 Salt and Copper', 'group' => "By the File's Name"], ['value' => '41', 'label' => 'S01E01 The Amber Gate', 'group' => "By Sonarr's Episode"]],
            array_values(array_filter($rows[0]->options, static fn(array $option): bool => isset($option['group']))),
        );
        self::assertSame(['fileId' => 1101, 'extension' => 'mkv', 'fileName' => 'Series 1 - S01E01 - [WEBDL-1080p] - Salt and Copper -GROUP.mkv'], $rows[0]->play);
        self::assertFalse($rows[1]->named);
        self::assertNull($rows[1]->play, 'Only a file named otherwise than Sonarr has a Play button.');
    }

    /**
     * 678 2 A-SECOND-COPY-HIDES-BEHIND-THE-FIRST-ON-A-CARD: each further copy of an episode's file has
     * a row of its own right under the episode's row, with the title its own file name gives and the episode's match,
     * and chooses nothing. A copy named for another episode is under Named Otherwise and sends the
     * episode to review, and a subtitle beside the file is no copy.
     */
    public function testEachCopyOfAnEpisodesFileHasARowOfItsOwnUnderTheEpisodesRow(): void
    {
        $this->mapped();
        $now = self::NOW;
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES
            (5101, 1101, '/tv/Series 1/Series 1 - S01E01 - Salt and Copper.mkv', 'Series 1 - S01E01 - Salt and Copper.mkv', 'mkv', 1, 1, '{$now}'),
            (5102, 1101, '/tv/Series 1/Series 1 - S01E01 - The Amber Gate.mp4', 'Series 1 - S01E01 - The Amber Gate.mp4', 'mp4', 1, 1, '{$now}'),
            (5103, 1101, '/tv/Series 1/Series 1 - S01E01.en.srt', 'Series 1 - S01E01.en.srt', 'srt', 1, 1, '{$now}')");
        self::assertTrue($this->builder()->rebuild([1])->isSuccess());

        $rows = $this->review()->compare(1, self::TMDB, 'aired:')->getValue()['rows'];

        self::assertSame(
            [
                ['S01E01', 'The Amber Gate', false, false, EpisodeMatchState::Review],
                ['S01E01', 'Salt and Copper', true, true, EpisodeMatchState::Review],
                ['S01E01', 'The Amber Gate', true, false, EpisodeMatchState::Review],
                ['S02E01', 'Salt and Copper', false, false, EpisodeMatchState::Sure],
                ['S02E02', 'S2E2.mkv', false, false, EpisodeMatchState::None],
            ],
            array_map(static fn(EpisodeCompareRow $row): array => [$row->number, $row->name, $row->copy, $row->namedOtherwise, $row->state], $rows),
        );
        self::assertSame(['Series 1 - S01E01 - Salt and Copper.mkv', 'Series 1 - S01E01 - The Amber Gate.mp4'], [$rows[1]->fileName, $rows[2]->fileName], 'Decision 681 1 B: a copy goes by the title its file name gives, and its whole file name is kept for the tooltip.');
        self::assertSame([EpisodeOrderFit::Review, EpisodeOrderFit::Review], [$rows[1]->filter(), $rows[2]->filter()], 'A copy is under its episode\'s filter.');
        self::assertSame([], $rows[1]->options, 'The episode\'s own row chooses for every file of it.');

        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'person', proofs_json = NULL WHERE media_entry_id = 1101");
        $rows = $this->review()->compare(1, self::TMDB, 'aired:')->getValue()['rows'];
        self::assertSame([EpisodeMatchState::Person, false], [$rows[1]->state, $rows[1]->namedOtherwise], 'A copy of an episode a person answered leaves Named Otherwise, as an answered file does.');
    }

    /**
     * Two orders number the files alike where each file's episode has one season and episode number in
     * both. Where one file's episode stands at another number, or is in one of them only, they do not, so
     * nothing promises that a rename to the one puts the files right in the other.
     */
    public function testTwoOrdersNumberTheFilesAlikeOnlyWhereEveryFileHasOneNumberInBoth(): void
    {
        $this->mapped();
        $this->order(1, 'g1', same: 2);
        $this->exec("UPDATE metadataprovider_episode_orders SET members_json = '[[1,1,null,\"41\"],[1,2,null,\"42\"]]' WHERE order_id = 'g1'");
        $line = fn(string $value): EpisodeOrderLine => array_find($this->review()->linesFor(1)->getValue(), static fn(EpisodeOrderLine $line): bool => $line->value === $value) ?? self::fail('No order ' . $value);
        $tmdb = $line('aired:');

        self::assertTrue($this->review()->numberedAlike(1, $tmdb, $line('alternate:g1')), 'The third file is in neither.');
        $this->exec("UPDATE metadataprovider_episode_orders SET members_json = '[[1,1,null,\"41\"],[2,1,null,\"42\"]]' WHERE order_id = 'g1'");
        self::assertFalse($this->review()->numberedAlike(1, $tmdb, $line('alternate:g1')), 'The second file stands at S02E01 in the other.');
        $this->exec("UPDATE metadataprovider_episode_orders SET members_json = '[[1,1,null,\"41\"]]' WHERE order_id = 'g1'");
        self::assertFalse($this->review()->numberedAlike(1, $tmdb, $line('alternate:g1')), 'The second file is in one of them only.');
        self::assertFalse($this->review()->numberedAlike(1, $tmdb, new EpisodeOrderLine(self::TMDB, 'TMDB', 'Gone', 'alternate:gone', [], null, false)), 'An order that cannot be read is alike to none.');
    }

    /**
     * A file Sonarr has no record of goes by the title its file name holds, where it went by its
     * whole file name, and a file name that holds no title still names the file.
     */
    public function testAFileSonarrHasNoRecordOfGoesByTheTitleItsNameHolds(): void
    {
        $this->mapped();
        $this->exec('DELETE FROM mediamanager_entries');
        $this->exec("UPDATE media_files SET filename = 'Series 1 - S01E01 - [WEBDL-1080p] - The Salt Road -GROUP.mkv' WHERE id = 1101");
        $this->exec("UPDATE media_files SET filename = 'Series 1 - S02E01.mkv' WHERE id = 1201");

        $rows = $this->review()->compare(1, self::TMDB, 'aired:')->getValue()['rows'];

        self::assertSame([['The Salt Road', ''], ['Series 1 - S02E01.mkv', '']], [[$rows[0]->name, $rows[0]->date], [$rows[1]->name, $rows[1]->date]]);
    }

    /**
     * Each menu of Compare Episodes names an episode by its number and its name, and a name that
     * reads right to left keeps its own direction, so "4K" at the end of a Hebrew name and "12" at
     * the end of an Arabic one stay at its end instead of moving to the number or the holder.
     */
    public function testEveryEpisodeAMenuOffersKeepsTheDirectionOfItsName(): void
    {
        $this->mapped();
        $this->exec("UPDATE metadataprovider_entries SET name = 'סרטים בעברית 4K' WHERE provider_id = '41'");
        $this->exec("UPDATE metadataprovider_entries SET name = 'الحلقة الثالثة 12' WHERE provider_id = '43'");

        $compared = $this->review()->compare(1, self::TMDB, 'aired:')->getValue();

        self::assertSame([['value' => '43', 'label' => "S01E03 \u{2068}الحلقة الثالثة 12\u{2069}"]], $compared['free']);
        self::assertSame("S01E01 \u{2068}סרטים בעברית 4K\u{2069} (S01E01)", $compared['held'][0]['label']);
        self::assertSame("S01E01 \u{2068}סרטים בעברית 4K\u{2069}", $compared['rows'][0]->options[2]['label'], 'A file\'s own list offers its match the same way.');
        self::assertSame('S01E02 Salt and Copper (S02E01)', $compared['held'][1]['label'], 'A name that reads left to right needs no marks.');
    }

    /**
     * Compare Episodes starts blank: asked for no order, or for an order the series does not have,
     * it lists every order of the series and no file, and chooses no order for the person, neither
     * the closest nor the one Tabularr uses. It carries nothing that sets an order.
     */
    public function testCompareEpisodesAskedForNoOrderChoosesNone(): void
    {
        $this->mapped();

        foreach ([['', ''], [self::TMDB, ''], [self::TMDB, 'gone:']] as [$service, $order]) {
            $compared = $this->review()->compare(1, $service, $order);
            self::assertTrue($compared->isSuccess(), $compared->getMessage());
            $value = $compared->getValue();
            self::assertSame(['Series 1', '', '', '', [], [], [], false], [$value['title'], $value['service'], $value['provider'], $value['value'], $value['rows'], $value['free'], $value['held'], $value['answered']], $service . '|' . $order);
            self::assertNotSame([], $value['lines'], 'The box lists every order to choose from.');
        }
        $chosen = $this->review()->compare(1, self::TMDB, 'aired:')->getValue();
        self::assertSame([self::TMDB, 'aired:'], [$chosen['service'], $chosen['value']]);
        self::assertSame([], array_intersect(['usedInTabularr', 'servers', 'usedBy'], array_keys($chosen)), 'Compare Episodes carries nothing that sets an order.');
    }

    /** The stored counts are of the last merge, and the list is of now, so both are counted from the same episodes. */
    public function testTheOrderListCountsTheEpisodesOfTheRows(): void
    {
        $this->mapped();
        $this->order(1, '', same: 3);
        $this->order(1, 'g1', same: 1);
        $this->exec("UPDATE metadataprovider_episode_orders SET members_json = '[[1,1,null,\"41\"],[1,2,null,\"42\"],[1,3,null,\"43\"]]' WHERE order_id = ''");
        $this->exec("UPDATE metadataprovider_episode_orders SET members_json = '[[1,1,null,\"41\"],[2,1,null,\"42\"]]' WHERE order_id = 'g1'");
        $agree = function (string $value, string $sentence): void {
            $compared = $this->review()->compare(1, self::TMDB, $value)->getValue();
            $rows = array_count_values(array_map(static fn(EpisodeCompareRow $row): string => $row->fit->value ?? 'special', $compared['rows']));
            $line = array_find($compared['lines'], static fn(EpisodeOrderLine $line): bool => $line->value === $value);
            self::assertInstanceOf(EpisodeOrderLine::class, $line);
            $parts = [];
            foreach ($line->parts() as $part) {
                $parts[$part['fit']->value] = $part['files'];
            }
            self::assertEquals($rows, $parts, $value);
            self::assertSame($sentence, $line->sentence());
        };
        $agree('aired:', '1 of 3 at the same episode number, 1 at another number');
        $agree('alternate:g1', '2 of 3 at the same episode number');
        self::assertSame(['alternate:g1', 'aired:'], array_map(static fn(EpisodeOrderLine $line): string => $line->value, $this->review()->linesFor(1)->getValue()), 'The best fit of now comes first.');
        self::assertTrue($this->review()->linesFor(1)->getValue()[0]->best);

        $this->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "' WHERE id = 1202");
        $agree('alternate:g1', 'All 2 at the same episode number');

        $this->exec('DELETE FROM metadataprovider_entry_matches');
        $agree('aired:', '0 of 2 at the same episode number');
    }

    /** TheTVDB's one order is read from its own list. */
    public function testTheOrderOfTheStoredEpisodesCountsTheRowsToo(): void
    {
        $this->mapped();
        $this->exec(EpisodeMapRows::set(['episodes_at_number' => 3, 'episodes_at_another' => 0, 'episodes_without_match' => 0, 'episodes_to_review' => 0]));

        $compared = $this->review()->compare(1, self::TMDB, 'aired:')->getValue();

        self::assertSame('1 of 3 at the same episode number, 1 at another number', $compared['lines'][0]->sentence());
    }

    /** A provider that holds no episodes any longer leaves no match, so its orders hold no count of one. */
    public function testOrdersLoseTheirCountsWithTheMatchesTheyCameFrom(): void
    {
        $this->mapped();
        $this->order(1, '', same: 3);
        $this->exec("UPDATE metadataprovider_episode_orders SET score_key = 'read'");
        $this->series(2, fits: 1);
        $this->order(2, '', same: 2);
        $this->exec("UPDATE metadataprovider_episode_orders SET score_key = 'read'");
        $this->exec('UPDATE metadataprovider_titles SET episodes_fetched_at = NULL WHERE media_title_id = 1');
        $this->exec(EpisodeMapRows::set(['episodes_fit' => null, 'episodes_at_number' => null, 'episode_map_key' => null], 'media_title_id = 1'));
        self::assertTrue($this->builder()->rebuild([1])->isSuccess());

        self::assertSame([], $this->rows('SELECT id FROM metadataprovider_entry_matches WHERE media_entry_id < 2000'));
        self::assertSame(
            [['at_number' => null, 'at_another' => null, 'needs_review' => null, 'without_match' => null, 'newest_fits' => null, 'score_key' => null], ['at_number' => 2, 'at_another' => 0, 'needs_review' => 0, 'without_match' => 0, 'newest_fits' => null, 'score_key' => 'read']],
            $this->rows('SELECT at_number, at_another, needs_review, without_match, newest_fits, score_key FROM metadataprovider_episode_orders ORDER BY media_title_id'),
        );
    }

    public function testAnAnswerIsKeptUntilItIsTakenBackAndOnlyOneTheProviderListsIsTaken(): void
    {
        $this->mapped();
        $review = $this->review();

        self::assertTrue($review->answer(1, 1202, self::TMDB, ['999'])->isInvalidArgumentFailure());
        self::assertTrue($review->answer(1, 1202, 'sonarr', ['none'])->isInvalidArgumentFailure(), 'A service that is no provider keeps nothing.');
        self::assertTrue($review->answer(1, 1202, self::TMDB, ['43'])->isSuccess());
        $row = $review->compare(1, self::TMDB, 'aired:')->getValue()['rows'][2];
        self::assertSame([EpisodeMatchState::Person, 'S01E03', '43'], [$row->state, $row->orderNumber, $row->chosen]);
        self::assertTrue($review->compare(1, self::TMDB, 'aired:')->getValue()['answered']);

        self::assertTrue($review->answer(1, 1202, self::TMDB, ['none'])->isSuccess());
        self::assertSame('none', $review->compare(1, self::TMDB, 'aired:')->getValue()['rows'][2]->chosen);

        self::assertTrue($review->answer(1, 1202, self::TMDB, ['auto'])->isSuccess());
        $compared = $review->compare(1, self::TMDB, 'aired:')->getValue();
        self::assertSame([EpisodeMatchState::None, false], [$compared['rows'][2]->state, $compared['answered']]);

        self::assertTrue($review->answer(1, 1202, self::TMDB, ['43'])->isSuccess());
        self::assertTrue($review->clearAnswers(1, self::TMDB)->isSuccess());
        self::assertFalse($review->compare(1, self::TMDB, 'aired:')->getValue()['answered']);
    }

    /**
     * A file Sonarr manages is on the episode Sonarr has it on, so Choose Episodes takes no answer for
     * it and its match stays, while the card's Choose Episodes button opens only the files Sonarr does
     * not manage that wait for a person.
     */
    public function testAFileSonarrManagesTakesNoAnswerAndTheCardOffersToChooseOnlyTheOthers(): void
    {
        $this->mapped();
        $this->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES (1201, 1, 'sonarr', '1201', '" . self::NOW . "', '" . self::NOW . "')");
        $review = $this->review();
        $before = $this->rows("SELECT state, provider_id FROM metadataprovider_entry_matches WHERE media_entry_id = 1201 AND service = '" . self::TMDB . "'");

        $refused = $review->answer(1, 1201, self::TMDB, ['43']);

        self::assertTrue($refused->isInvalidArgumentFailure());
        self::assertSame('Sonarr manages this file, so it holds the episode Sonarr has it on, and nothing was changed.', $refused->getMessage());
        self::assertSame($before, $this->rows("SELECT state, provider_id FROM metadataprovider_entry_matches WHERE media_entry_id = 1201 AND service = '" . self::TMDB . "'"));
        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'review' WHERE media_entry_id IN (1201, 1202) AND service = '" . self::TMDB . "'");
        self::assertSame([1202], (self::assertSucceeded($this->review()->rowFor(1)) ?? self::fail('no row'))->toChoose, 'The card opens Choose Episodes on the file Sonarr does not manage.');
        self::assertTrue($review->answer(1, 1202, self::TMDB, ['43'])->isSuccess(), 'Sonarr does not manage S02E02.');
    }

    /**
     * The card of a series no media manager manages counts the files whose names give the title of
     * another episode than the one Tabularr has them on, in the order Tabularr numbers the series by,
     * by the comparison the Sonarr warning makes: a file named for another episode counts, and a file
     * whose name gives no title, or whose episode Tabularr is not sure of, does not.
     */
    public function testTheCardCountsTheFilesNamedForOtherEpisodesThanTabularrHasThemOn(): void
    {
        $this->mapped();
        $count = fn(): int => (self::assertSucceeded($this->review()->rowFor(1)) ?? self::fail('no row'))->namedInTabularr;
        self::assertSame(0, $count(), 'S1E1.mkv gives no title');

        $this->exec("UPDATE media_files SET filename = 'Series 1 - S01E01 - Salt and Copper.mkv' WHERE id = 1101");
        $this->exec("UPDATE media_files SET filename = 'Series 1 - S02E01 - Salt and Copper.mkv' WHERE id = 1201");
        $this->exec("UPDATE media_files SET filename = 'Series 1 - S02E02 - The Amber Gate.mkv' WHERE id = 1202");
        self::assertSame(1, $count(), 'S01E01 is named for S01E02, S02E01 agrees, and Tabularr is not sure of S02E02');
    }

    /**
     * A series no media manager manages, numbered by TMDB, whose episode titles Tabularr takes from
     * TheTVDB, which ranks first: Rename from Template names a file with the title Tabularr gives its
     * episode, so that file is named for its own episode, and the card's notice and Reorder Files leave
     * it out alike, while a file named with another episode's title counts in both.
     */
    public function testAFileNamedWithTheTitleTabularrGivesItsEpisodeIsNamedForNoOther(): void
    {
        $this->mapped();
        $entryOf = static fn(int $fileId): string => '(SELECT mei.media_entry_id FROM media_entry_items mei JOIN media_files mf ON mf.media_item_id = mei.media_item_id WHERE mf.id = ' . $fileId . ')';
        $this->exec("UPDATE media_files SET filename = 'Series 1 - S01E01 - The Lighthouse.mkv' WHERE id = 1101");
        $this->exec("UPDATE media_files SET filename = 'Series 1 - S02E01 - Landfall.mkv' WHERE id = 1201");
        $counted = function (): array {
            $notice = (self::assertSucceeded($this->review()->rowFor(1)) ?? self::fail('no row'))->namedInTabularr;
            $choices = self::assertSucceeded($this->review()->reorderChoices(1)) ?? self::fail('no choices');
            $dialog = new ReorderFilesDialog(ReorderFilesDialog::TABULARR, array_map(
                static fn(array $file): ReorderFilesFile => new ReorderFilesFile($file['entryId'], $file['fileName'], $file['now'], $file['now'], entryId: $file['entryId'], title: $file['title']),
                $choices['files'],
            ), $choices['episodes']);

            return [$notice, array_map(static fn(ReorderFilesFile $file): string => $file->fileName, $dialog->namedOtherwise())];
        };
        self::assertSame([2, ['Series 1 - S01E01 - The Lighthouse.mkv', 'Series 1 - S02E01 - Landfall.mkv']], $counted(), 'Each name gives another title than its episode\'s in TMDB Aired.');

        $this->exec("UPDATE media_entries SET name = 'The Lighthouse' WHERE id = " . $entryOf(1101));
        self::assertSame([1, ['Series 1 - S02E01 - Landfall.mkv']], $counted(), 'S01E01 gives the title Tabularr gives it, and S02E01 still gives S01E03\'s.');
    }

    public function testASureMatchIsChangedAndTheFileThatHeldTheEpisodeIsMatchedAgain(): void
    {
        $this->mapped();
        $review = $this->review();
        self::assertSame(EpisodeMatchState::Sure, $review->compare(1, self::TMDB, 'aired:')->getValue()['rows'][0]->state);

        self::assertTrue($review->answer(1, 1101, self::TMDB, ['42'])->isSuccess());

        $rows = $review->compare(1, self::TMDB, 'aired:')->getValue()['rows'];
        self::assertSame([EpisodeMatchState::Person, 'S01E02', '42'], [$rows[0]->state, $rows[0]->orderNumber, $rows[0]->chosen]);
        self::assertNotSame('S01E02', $rows[1]->orderNumber, 'One episode is one file.');
        self::assertNotSame(EpisodeMatchState::Person, $rows[1]->state);

        self::assertTrue($review->answer(1, 1201, self::TMDB, ['41'])->isSuccess());
        $rows = $review->compare(1, self::TMDB, 'aired:')->getValue()['rows'];
        self::assertSame(['S01E02', 'S01E01'], [$rows[0]->orderNumber, $rows[1]->orderNumber], 'Two files change places.');

        self::assertTrue($review->clearAnswers(1, self::TMDB)->isSuccess());
        $rows = $review->compare(1, self::TMDB, 'aired:')->getValue()['rows'];
        self::assertSame(['S01E01', 'S01E02'], [$rows[0]->orderNumber, $rows[1]->orderNumber]);
        self::assertSame([EpisodeMatchState::Sure, EpisodeMatchState::Sure], [$rows[0]->state, $rows[1]->state]);
    }

    public function testAnAnswerTheOrderDoesNotListStaysChosen(): void
    {
        $this->mapped();
        self::assertTrue($this->review()->answer(1, 1202, self::TMDB, ['43'])->isSuccess());
        $this->exec("DELETE FROM metadataprovider_entries WHERE provider_id = '43'");

        $row = $this->review()->compare(1, self::TMDB, 'aired:')->getValue()['rows'][2];
        self::assertSame('43', $row->chosen);
        self::assertContains(['value' => '43', 'label' => 'Not in This Order'], $row->options);
    }

    /**
     * A file that holds two episodes, which its media manager does not name, so its name is the
     * provider's, is answered with both, and the matcher, a purge of the
     * provider's rows, and a rematch to the same record keep both, as they keep an answer of one.
     * A rematch to another record takes both back, as it takes back one.
     */
    public function testAnAnswerOfTwoEpisodesIsKeptThroughTheMatcherAPurgeAndARematch(): void
    {
        $this->mapped();
        $this->exec('DELETE FROM mediamanager_entries WHERE media_entry_id = 1101');
        $review = $this->review();

        self::assertTrue($review->answer(1, 1101, self::TMDB, ['42', '41', '41'])->isSuccess());

        $both = ['state' => 'person', 'provider_id' => '41', 'provider_ids_json' => '["41","42"]', 'joined' => 1];
        self::assertSame([$both], $this->answerOf(1101), 'The two are kept in the order the provider lists them, each once.');
        $row = $review->compare(1, self::TMDB, 'aired:')->getValue()['rows'][0];
        self::assertSame([EpisodeMatchState::Person, 'S01E01, S01E02', '41', ['42']], [$row->state, $row->orderNumber, $row->chosen, array_column($row->further, 'value')]);
        self::assertSame('The Amber Gate / Salt and Copper', $this->entryName(1101));

        $this->exec("UPDATE mediamanager_entries SET title = 'Salt and Copper, Renamed' WHERE media_entry_id = 1201");
        self::assertTrue($this->builder()->rebuild([1])->isSuccess());
        self::assertSame([$both], $this->answerOf(1101), 'The matcher keeps both.');
        self::assertNotSame('42', $this->answerOf(1201)[0]['provider_id'] ?? null, 'The second episode is the answered file\'s, so no other file takes it.');

        self::assertTrue($this->providerRows()->purgeConnection(3)->isSuccess());
        $this->merge();
        self::assertSame([$both], $this->answerOf(1101), 'A purge of the provider\'s rows keeps both.');

        $this->rematch('10');
        $this->merge();
        self::assertSame([$both], $this->answerOf(1101), 'A rematch to the same record keeps both.');
        self::assertSame('The Amber Gate / Salt and Copper', $this->entryName(1101));
        $row = $review->compare(1, self::TMDB, 'aired:')->getValue()['rows'][0];
        self::assertSame(['S01E01, S01E02', '41', ['42']], [$row->orderNumber, $row->chosen, array_column($row->further, 'value')]);

        $this->rematch('20');
        self::assertSame('none', $this->answerOf(1101)[0]['state'] ?? null, 'A rematch to another record takes both back.');
    }

    /**
     * A two-episode answer whose second episode the provider no longer lists keeps it, joins the
     * first, and offers the second as one the order does not list, so another choice of the first
     * keeps it. The episode joins again when the provider lists it again.
     */
    public function testAnAnswerKeepsItsSecondEpisodeWhenTheProviderNoLongerListsIt(): void
    {
        $this->mapped();
        $this->exec('DELETE FROM mediamanager_entries WHERE media_entry_id = 1101');
        $review = $this->review();
        self::assertTrue($review->answer(1, 1101, self::TMDB, ['41', '42'])->isSuccess());

        $this->exec("DELETE FROM metadataprovider_entries WHERE provider_id = '42'");
        $this->merge();

        self::assertSame([['state' => 'person', 'provider_id' => '41', 'provider_ids_json' => '["41","42"]', 'joined' => 1]], $this->answerOf(1101));
        self::assertSame('The Amber Gate', $this->entryName(1101), 'The episode the provider lists gives its text.');
        $row = $review->compare(1, self::TMDB, 'aired:')->getValue()['rows'][0];
        self::assertSame(['S01E01', '41', [['value' => '42', 'label' => 'Not in This Order']]], [$row->orderNumber, $row->chosen, $row->further]);
        self::assertTrue($review->answer(1, 1101, self::TMDB, ['41', '999'])->isInvalidArgumentFailure(), 'An episode the provider does not list is one the answer held already, or none.');
        self::assertTrue($review->answer(1, 1101, self::TMDB, [])->isInvalidArgumentFailure(), 'An answer of nothing changes nothing.');
        self::assertSame('["41","42"]', $this->answerOf(1101)[0]['provider_ids_json'] ?? null);

        self::assertTrue($review->answer(1, 1101, self::TMDB, ['43', '42'])->isSuccess());
        self::assertSame([['state' => 'person', 'provider_id' => '43', 'provider_ids_json' => '["43","42"]', 'joined' => 1]], $this->answerOf(1101), 'An episode no longer listed stays after those listed.');

        $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, air_date, fetched_at, created_at, updated_at)
            VALUES (1, 3, 'themoviedb', 1, 2, '42', 'Salt and Copper', '2024-02-01', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->merge();
        self::assertSame('Landfall / Salt and Copper', $this->entryName(1101));
        self::assertSame(['S01E03, S01E02', '43', ['42']], (static fn(EpisodeCompareRow $row): array => [$row->orderNumber, $row->chosen, array_column($row->further, 'value')])($review->compare(1, self::TMDB, 'aired:')->getValue()['rows'][0]));
    }

    public function testFilesToReviewAreNoFilesWithADifferentNumber(): void
    {
        $this->series(1, fits: 0);
        $this->exec('UPDATE metadataprovider_titles SET episode_lists_fetched_at = NULL');
        $this->exec(EpisodeMapRows::set(['episodes_at_another' => 0, 'episodes_to_review' => 1]));

        foreach ([[1101, 'sure', '41'], [1201, 'review', '42']] as [$entry, $state, $episode]) {
            $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, proofs_json, created_at, updated_at) VALUES ({$entry}, 'themoviedb', '{$state}', '{$episode}', '[]', '" . self::NOW . "', '" . self::NOW . "')");
        }
        $line = $this->review()->linesFor(1)->getValue()[0];
        self::assertSame(['1 same', '1 to review'], array_column($line->parts(), 'text'));
        self::assertSame(1, $this->review()->page(EpisodeOrderGroup::Needs, 20, 0)->getValue()[0]->best()?->score?->toReview(), 'The row counts one file to review.');

        $this->exec('UPDATE metadataprovider_titles SET episode_lists_fetched_at = NULL');
        $this->exec(EpisodeMapRows::set(['episodes_to_review' => null]));
        self::assertSame('Not counted yet', $this->review()->page(EpisodeOrderGroup::Needs, 20, 0)->getValue()[0]->detail(), 'An update left it to the next merge.');
        self::assertSame('1 of 2 at the same episode number', $this->review()->linesFor(1)->getValue()[0]->sentence(), 'The list of one series is counted now.');
    }

    /** A person asks at once, keeps what answered, and reads why the rest did not. */
    public function testAPersonFetchesWhatWaitsAndReadsWhyAnOrderFailed(): void
    {
        $this->series(1, fits: 0);
        $this->tmdb->titles['series:10'] = new \App\MetadataProvider\Models\MetadataProviderTitle('10', MediaKind::Series, 'Series 1', 'Series 1', 2024, 'en', episodeOrders: [
            new \App\MetadataProvider\Models\MetadataProviderEpisodeOrder(\App\MetadataProvider\Models\EpisodeOrder::Aired, 'Aired'),
            new \App\MetadataProvider\Models\MetadataProviderEpisodeOrder(\App\MetadataProvider\Models\EpisodeOrder::Alternate, 'Seasons', 'g1'),
        ], seasonNumbers: [1]);
        $this->episodes->episodes['10|aired|'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'The Amber Gate')];
        $this->episodes->failures['10|alternate|g1'] = MetadataProviderFailure::BadAnswer;

        self::assertTrue($this->review()->fetchOrders(1)->isSuccess());
        self::assertSame(['aired:'], array_map(static fn(EpisodeOrderLine $line): string => $line->value, $this->review()->linesFor(1)->getValue()));
        self::assertSame(['TMDB Seasons could not be fetched: The fake provider answered BadAnswer. A scan asks again after a wait.'], array_map(strval(...), $this->card(1)->orderFailures));
        self::assertStringStartsWith('<span class="order-name">TMDB Seasons</span> could not be fetched:', $this->card(1)->noteText()->namedHtml(), 'The order it names is its own element.');
        self::assertTrue($this->card(1)->canFetchOrders, 'A person can ask again.');
        self::assertStringContainsString('TMDB Seasons could not be fetched', $this->review()->page(EpisodeOrderGroup::Needs, 20, 0)->getValue()[0]->note());

        $this->exec("UPDATE metadataprovider_episode_orders SET failures = 4, next_try_at = '2199-01-01 00:00:00' WHERE failure IS NOT NULL");
        self::assertSame([NameMark::fromStars('TMDB Seasons could not be fetched: The fake provider answered BadAnswer. It failed 4 times, so a scan no longer asks for it. *Scan & Update* and *Fetch Other Orders* do.')], array_map(strval(...), $this->card(1)->orderFailures));
        unset($this->episodes->failures['10|alternate|g1']);
        $this->episodes->episodes['10|alternate|g1'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'The Amber Gate')];
        self::assertTrue($this->review()->fetchOrders(1)->isSuccess());
        self::assertSame([], $this->card(1)->orderFailures);
        self::assertFalse($this->card(1)->canFetchOrders);

        $this->episodes->failures['10|aired|'] = MetadataProviderFailure::KeyRefused;
        self::assertTrue($this->review()->fetchOrders(1)->isFailure(), 'A refused key ends the fetch.');
        self::assertCount(2, $this->rows('SELECT id FROM metadataprovider_episode_orders WHERE failure IS NULL'));
    }

    /**
     * Fetch Other Orders asks TVDB for every order of the series as well as TMDB, keeps and counts
     * what each answers, and the card then lists TVDB's orders as it lists TMDB's.
     */
    public function testFetchOtherOrdersAsksTmdbAndTvdbAndTheCardListsWhatTvdbAnswered(): void
    {
        $this->tvdbOn = true;
        // Each provider's orders are kept under its own connection, which the stub registry names by its type.
        $this->exec('UPDATE connections SET config_key = type WHERE id IN (3, 4)');
        $this->series(1, fits: 0);
        $this->tvdb(1, fits: 0);
        $this->tmdb->titles['series:10'] = new MetadataProviderTitle('10', MediaKind::Series, 'Series 1', 'Series 1', 2024, 'en', episodeOrders: [new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired')], seasonNumbers: [1]);
        $this->tvdbTitles->titles['series:11'] = new MetadataProviderTitle('11', MediaKind::Series, 'Series 1', 'Series 1', 2024, 'en', episodeOrders: [
            new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired'),
            new MetadataProviderEpisodeOrder(EpisodeOrder::Dvd, 'DVD'),
        ], seasonNumbers: [1, 2]);
        $this->episodes->episodes['10|aired|'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'The Amber Gate')];
        $this->tvdbEpisodes->episodes['11|aired|'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'Episode 71')];
        $this->tvdbEpisodes->episodes['11|dvd|'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'Episode 71'), FakeMetadataProviderEpisodes::episode(2, 1, 'Episode 72')];

        $fetched = $this->review()->fetchOrders(1);
        self::assertTrue($fetched->isSuccess(), $fetched->getMessage());
        self::assertSame(['11|aired|', '11|dvd|'], $this->tvdbEpisodes->asked);
        self::assertSame([['thetvdb', 'aired'], ['thetvdb', 'dvd'], ['themoviedb', 'aired']], array_map(
            static fn(array $row): array => [$row['service'], $row['episode_order']],
            $this->rows('SELECT service, episode_order FROM metadataprovider_episode_orders ORDER BY service DESC, episode_order'),
        ));
        self::assertSame(['TMDB Aired', 'TVDB Aired', 'TVDB DVD'], array_map(static fn(EpisodeOrderLine $line): string => $line->name(), $this->review()->linesFor(1)->getValue()), "Every order TVDB answered is a line after TMDB's, and with as many files at their number the aired order comes first.");
    }

    /**
     * Fetch Other Orders leaves the card of a series whose providers offer only the Aired order its
     * files fit, because that order is not stored a second time and nothing is left to ask for.
     */
    public function testFetchOtherOrdersLeavesTheCardOfASeriesWhoseProvidersOfferOnlyTheAiredOrderItFits(): void
    {
        $this->tvdbOn = true;
        $this->exec('UPDATE connections SET config_key = type WHERE id IN (3, 4)');
        $this->series(1, fits: 1);
        $this->tvdb(1, fits: 1);
        $this->tmdb->titles['series:10'] = new MetadataProviderTitle('10', MediaKind::Series, 'Series 1', 'Series 1', 2024, 'en', episodeOrders: [new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired')], seasonNumbers: [1]);
        $this->tvdbTitles->titles['series:11'] = new MetadataProviderTitle('11', MediaKind::Series, 'Series 1', 'Series 1', 2024, 'en', episodeOrders: [new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired')], seasonNumbers: [1]);
        self::assertTrue($this->card(1)->canFetchOrders, 'Before the fetch, Tabularr does not hold the orders.');

        $fetched = $this->review()->fetchOrders(1);

        self::assertTrue($fetched->isSuccess(), $fetched->getMessage());
        self::assertSame([], $this->rows('SELECT service, episode_order FROM metadataprovider_episode_orders'), 'An Aired order the files fit is not stored twice.');
        self::assertFalse($this->card(1)->canFetchOrders);
    }

    /**
     * The Aired order of a series whose files fit it is not stored a second time, so a card whose
     * provider holds other orders still lists that Aired order first, read from the provider's title
     * row, and the card still says the series fits it.
     */
    public function testTheCardListsTheAiredOrderItsFilesFitBesideTheOtherOrdersOfEachProvider(): void
    {
        $this->series(1, fits: 1);
        $this->order(1, 'g1', same: 1, other: 1);
        $this->tvdb(1, fits: 1);
        $this->tvdbOrder(1, 'dvd', same: 1, other: 1);

        $row = $this->card(1);

        self::assertSame(['TMDB Aired', 'TMDB g1', 'TVDB Aired', 'TVDB dvd'], array_map(static fn(EpisodeOrderLine $line): string => $line->name(), $row->lines));
        self::assertSame([true, false, true, false], array_map(static fn(EpisodeOrderLine $line): bool => $line->inUse, $row->lines));
        self::assertSame('TMDB Aired', $row->best()?->name());
    }

    /**
     * The card lists every stored order of TVDB after TMDB's, each named with its provider, and
     * reads TVDB's single line from its title row while no order of TVDB is stored. Closest is the
     * order of either provider with the most files at their own number, and the comparison picker
     * keeps TVDB Aired on TVDB's aired order and Closest TMDB Order on TMDB's closest.
     */
    public function testTheCardListsEveryStoredTvdbOrderAndClosestComesFromEitherProvider(): void
    {
        $this->series(1, fits: 0);
        $this->order(1, '', same: 1, other: 1);
        $this->order(1, 'g1', same: 1, other: 1);
        $this->tvdb(1, fits: 0);

        $row = $this->card(1);
        self::assertSame(['TMDB Aired', 'TMDB g1', 'TVDB Aired'], array_map(static fn(EpisodeOrderLine $line): string => $line->name(), $row->lines), 'TVDB\'s line comes from its title row while no order of it is stored.');
        self::assertSame('TMDB Aired', $row->best()?->name());

        $this->tvdbOrder(1, 'aired', same: 1, other: 1);
        $this->tvdbOrder(1, 'dvd', same: 2);
        $row = $this->card(1);
        self::assertSame(['TMDB Aired', 'TMDB g1', 'TVDB dvd', 'TVDB aired'], array_map(static fn(EpisodeOrderLine $line): string => $line->name(), $row->lines));
        self::assertSame(['themoviedb', 'themoviedb', 'thetvdb', 'thetvdb'], array_map(static fn(EpisodeOrderLine $line): string => $line->service, $row->lines));
        self::assertSame('TVDB dvd', $row->best()?->name(), 'Closest is the order of either provider with the most files at their number.');
        self::assertSame([true, true], [$row->isTvdb($row->lines[2]), $row->isTvdb($row->lines[3])]);
        self::assertSame($row->lines[3], $row->tvdbLine(), 'The TVDB line of the order TVDB\'s title row holds.');
        $table = $row->seasonTable();
        self::assertSame([['disk'], ['tmdb', 'best'], [], [], ['tvdb']], array_column($table['rows'], 'keys'));
        self::assertSame([false, false, false, true, false], array_column($table['rows'], 'best'));
        self::assertSame([false, false, false, true, true], array_column($table['rows'], 'tvdb'));
    }

    /** The dialog says the answer failed, so nothing of it may stay. */
    public function testAnAnswerWhoseMergeFailsIsNotKept(): void
    {
        $this->mapped();
        $matches = fn(): array => $this->rows('SELECT media_entry_id, state, provider_id, provider_ids_json, proofs_json, joined FROM metadataprovider_entry_matches ORDER BY media_entry_id');
        $this->exec('DELETE FROM metadataprovider_entry_matches WHERE media_entry_id = 1202');
        $before = $matches();
        $this->exec("CREATE TRIGGER refuse BEFORE UPDATE OF episode_map_key ON metadataprovider_episode_map_titles BEGIN SELECT RAISE(ABORT, 'refused'); END");
        $this->exec("CREATE TRIGGER refuse_insert BEFORE INSERT ON metadataprovider_episode_map_titles BEGIN SELECT RAISE(ABORT, 'refused'); END");

        self::assertTrue($this->review()->answer(1, 1101, self::TMDB, ['43'])->isFailure());
        self::assertSame($before, $matches(), 'A sure match stands.');
        self::assertTrue($this->review()->answer(1, 1202, self::TMDB, ['43'])->isFailure());
        self::assertSame($before, $matches(), 'An entry with no match has none.');

        $this->exec('DROP TRIGGER refuse');
        $this->exec('DROP TRIGGER refuse_insert');
        self::assertTrue($this->review()->answer(1, 1101, self::TMDB, ['43'])->isSuccess());
        $answered = $matches();
        $this->exec("CREATE TRIGGER refuse BEFORE UPDATE OF episode_map_key ON metadataprovider_episode_map_titles BEGIN SELECT RAISE(ABORT, 'refused'); END");
        $this->exec("CREATE TRIGGER refuse_insert BEFORE INSERT ON metadataprovider_episode_map_titles BEGIN SELECT RAISE(ABORT, 'refused'); END");
        self::assertTrue($this->review()->clearAnswers(1, self::TMDB)->isFailure());
        self::assertSame($answered, $matches(), 'The answers stand.');
    }

    /**
     * Reorder Files keeps its answers together with the rename it queues, so a queue that fails, or an
     * answer that fails after another was kept, leaves every match as it was, and a queue that
     * succeeds keeps them all.
     */
    public function testAnswersKeptTogetherWithAStepThatFailsAreAllTakenBack(): void
    {
        $this->mapped();
        $matches = fn(): array => $this->rows('SELECT media_entry_id, state, provider_id, provider_ids_json, proofs_json, joined FROM metadataprovider_entry_matches ORDER BY media_entry_id');
        $before = $matches();
        $review = $this->review();

        $refused = $review->answerTogether(1, self::TMDB, [1101 => ['43'], 1202 => ['43']], static fn(): Result => Result::invalidArgumentFailure('The queue refused the rename.'));
        self::assertSame('The queue refused the rename.', $refused->getMessage());
        self::assertSame($before, $matches(), 'a queue that fails keeps no answer');

        $halfway = $review->answerTogether(1, self::TMDB, [1101 => ['43'], 1202 => ['999']], static fn(): Result => Result::success());
        self::assertTrue($halfway->isInvalidArgumentFailure());
        self::assertSame($before, $matches(), 'an answer that fails takes back the one kept before it');

        $queued = $review->answerTogether(1, self::TMDB, [1101 => ['43'], 1202 => ['43']], static fn(): Result => Result::success('Queued.'));
        self::assertTrue($queued->isSuccess());
        self::assertSame([EpisodeMatchState::Person->value, EpisodeMatchState::Person->value], array_column($this->rows("SELECT state FROM metadataprovider_entry_matches WHERE media_entry_id IN (1101, 1202) AND service = 'themoviedb' ORDER BY media_entry_id"), 'state'));
    }

    /** No count holds a special, so such a series fits with nothing to say of it. */
    public function testASeriesOfSpecialsAloneSaysSo(): void
    {
        $this->series(1, fits: 1);
        $this->exec(EpisodeMapRows::set(['episodes_at_number' => 0]));
        $this->exec('UPDATE media_volumes SET number = 0 WHERE number = 1');
        $this->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "' WHERE id = 1201");

        $row = $this->review()->page(EpisodeOrderGroup::Fits, 20, 0)->getValue()[0];
        self::assertSame('Only specials on disk', $row->detail());
        self::assertSame('Only specials on disk', $this->review()->linesFor(1)->getValue()[0]->sentence());
    }

    /** The lowest connection may hold no episodes while another of the provider does, as the map reads it. */
    public function testTheConnectionThatHoldsEpisodesIsTheOneRead(): void
    {
        $this->series(1, fits: 0);
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (9, 'tmdb-9', 'TMDB Two', 'themoviedb')");
        $this->exec('UPDATE metadataprovider_titles SET connection_id = 9');
        $this->exec('UPDATE metadataprovider_entries SET connection_id = 9');
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, created_at, updated_at) VALUES (1, 3, 'themoviedb', '10', 'source_id', '" . self::NOW . "', '" . self::NOW . "')");

        self::assertSame([1], $this->titles(EpisodeOrderGroup::Needs));
    }

    public function testAnEntryOfAnotherSeriesIsNeverAnswered(): void
    {
        $this->mapped();
        $this->series(2, fits: 0);

        self::assertTrue($this->review()->answer(1, 2101, self::TMDB, ['43'])->isInvalidArgumentFailure());

        self::assertSame([], $this->rows('SELECT id FROM metadataprovider_entry_matches WHERE media_entry_id = 2101'));
    }

    /** @return list<array<string, mixed>> The entry's match on TMDB, as it is stored. */
    private function answerOf(int $entryId): array
    {
        return $this->rows("SELECT state, provider_id, provider_ids_json, joined FROM metadataprovider_entry_matches WHERE media_entry_id = {$entryId} AND service = 'themoviedb'");
    }

    private function entryName(int $entryId): ?string
    {
        $name = $this->rows("SELECT name FROM media_entries WHERE id = {$entryId}")[0]['name'] ?? null;

        return is_string($name) ? $name : null;
    }

    private function providerRows(): MetadataProviderTitleRepository
    {
        return new MetadataProviderTitleRepository($this->main, $this->logger, $this->factory, new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)));
    }

    /**
     * Series 1 is matched to a TMDB record by the provider pass, and the episodes of the record it
     * had are written back, as a fetch of that record writes them.
     */
    private function rematch(string $record): void
    {
        $saved = $this->providerRows()->saveMany([new MetadataProviderTitleWrite(
            1,
            3,
            self::TMDB,
            new MetadataProviderAnchor($record, MetadataProviderMatchKind::SourceId, 'sonarr', ExternalIdScheme::Tmdb),
            $record,
            new MetadataProviderTitle($record, MediaKind::Series, 'Series 1', 'Series 1', 2024, 'en'),
            new MetadataProviderLocale('en-US', 'US'),
            false,
        )]);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        foreach ([[1, '41', 'The Amber Gate', '2024-01-01'], [2, '42', 'Salt and Copper', '2024-02-01'], [3, '43', 'Landfall', '2024-09-09']] as [$number, $episodeId, $name, $date]) {
            $this->exec("INSERT OR IGNORE INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, air_date, fetched_at, created_at, updated_at)
                VALUES (1, 3, 'themoviedb', 1, {$number}, '{$episodeId}', '{$name}', '{$date}', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
        $this->exec("UPDATE metadataprovider_titles SET episode_order = 'aired', episode_order_request = 'aired', episodes_fetched_at = '" . self::NOW . "' WHERE media_title_id = 1 AND connection_id = 3");
    }

    private function merge(): void
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $handler = new ResultHandler($this->logger);
        $merged = (new MetadataMergeService($this->main, $this->factory, new MetadataSourcePrecedence($settings, $handler), $handler, $this->logger, episodeMap: $this->builder()))->mergeTitles([1]);
        self::assertTrue($merged->isSuccess(), $merged->getMessage());
    }

    /** A series with S01E01, S02E01, and S02E02, whose map is built. */
    private function mapped(): void
    {
        $this->series(1, fits: 0);
        $this->file(1, 2, 2, '', null);
        $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, air_date, fetched_at, created_at, updated_at)
            VALUES (1, 3, 'themoviedb', 1, 3, '43', 'Landfall', '2024-09-09', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        self::assertTrue($this->builder()->rebuild([1])->isSuccess());
    }

    /**
     * TheTVDB's mark sends each match of its aired order that only the file's episode number proves
     * to review, and the row says so while such a file waits, while an order other than the aired one
     * keeps its matches and the row says nothing of the mark.
     */
    public function testARowSaysThatTheTvdbMarksTheOrderAsRandomized(): void
    {
        $this->series(1, fits: 0);
        $this->plex(1);
        $this->exec('UPDATE metadataprovider_titles SET order_randomized = 1 WHERE connection_id = 4');
        $this->exec(EpisodeMapRows::set(['episodes_at_number' => 0, 'episodes_to_review' => 2, 'episodes_fit' => 0], 'connection_id = 4'));
        $this->tvdbMatch(1101, 'review', '["Number"]');
        $this->tvdbMatch(1201, 'review', '["Server ID","Number"]');
        // The two files wait for a person and no media manager lists them, so the line names the card's Choose Episodes button, which opens them.
        $line = 'TVDB marks the episode order of this series as randomized, so Tabularr is not sure of the episode of a file in TVDB\'s orders when only its episode number matches. ' . EpisodeOrderReviewRow::WHERE_TO_CHOOSE_ON_THE_CARD;

        $row = $this->review()->page(EpisodeOrderGroup::Needs, 20, 0)->getValue()[0];
        self::assertSame([$line, 2], [$row->orderDoubt(), $row->tvdbByNumberAlone]);
        self::assertStringStartsWith('TVDB lists this series in a random order', (string) $row->reason());

        $this->exec("UPDATE metadataprovider_titles SET episode_order = 'dvd' WHERE connection_id = 4");
        self::assertSame('', $this->review()->page(EpisodeOrderGroup::Needs, 20, 0)->getValue()[0]->orderDoubt());
        $this->exec("UPDATE metadataprovider_titles SET episode_order = NULL, order_randomized = 0 WHERE connection_id = 4");
        self::assertSame('', $this->review()->page(EpisodeOrderGroup::Needs, 20, 0)->getValue()[0]->orderDoubt());
        $this->exec("UPDATE metadataprovider_titles SET order_randomized = 1 WHERE connection_id = 4");
        self::assertSame($line, $this->review()->page(EpisodeOrderGroup::Needs, 20, 0)->getValue()[0]->orderDoubt(), 'An order that is not set is the aired order.');
    }

    /**
     * A file whose TheTVDB match a name or a date proves is sure on a randomized order too, and so is
     * a review that one of them backs, so with no file known by its number alone the card says
     * nothing of the mark, above the table or below it.
     */
    public function testARowSaysNothingOfTheMarkWhileNoFileIsKnownByItsNumberAlone(): void
    {
        $this->series(1, fits: 0);
        $this->plex(1);
        $this->exec('UPDATE metadataprovider_titles SET order_randomized = 1 WHERE connection_id = 4');
        $this->tvdbMatch(1101, 'sure', '["Server ID","Name","Date","Place","Number"]');
        $this->tvdbMatch(1201, 'review', '["Similar Name","Number"]');

        $row = $this->review()->rowFor(1)->getValue();
        self::assertNotNull($row);
        self::assertSame(['', 0], [$row->orderDoubt(), $row->tvdbByNumberAlone]);
        self::assertStringNotContainsString('random order', (string) $row->reason());

        $this->exec("UPDATE metadataprovider_entry_matches SET proofs_json = '[\"Number\",\"Conflict\"]' WHERE media_entry_id = 1201");
        self::assertSame(0, $this->review()->rowFor(1)->getValue()?->tvdbByNumberAlone, 'A number something contradicts is no number that speaks for the file.');
    }

    private function tvdbMatch(int $entry, string $state, string $proofs): void
    {
        $now = self::NOW;
        $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, proofs_json, joined, created_at, updated_at)
            VALUES ({$entry}, 'thetvdb', '{$state}', '{$entry}', '[\"{$entry}\"]', '{$proofs}', 1, '{$now}', '{$now}')");
    }

    /**
     * A file a scan placed on no episode, because its name holds no episode number, is listed on
     * its series' card with its path, and the series under No Episode Number while it stays in its
     * own group too. A file whose name holds a number that names no episode is not, because its
     * name has a number. Renamed with its episode, the file leaves the list.
     */
    public function testAFileWithNoEpisodeNumberInItsNameIsListedOnItsSeriesCard(): void
    {
        $this->series(1, fits: 1);
        $this->series(2, fits: 1);
        $this->series(3, fits: 1);
        $this->unplaced(1, 'Season 01/The Lonely Pride.mkv');
        $this->unplaced(2, 'Season 08/Series 2 - S08E00 - Season 8 Special.mkv');
        $this->settled();

        self::assertSame(1, $this->review()->counts()->getValue()[EpisodeOrderGroup::NoEpisodeNumber->value] ?? null, 'Only the name without a number counts.');
        self::assertSame(1, $this->review()->counts(whatWasSet: false)->getValue()[EpisodeOrderGroup::NoEpisodeNumber->value] ?? null, 'The top bar counts it, because it waits for a person.');
        self::assertSame([1], $this->titles(EpisodeOrderGroup::NoEpisodeNumber));
        self::assertSame([1], $this->review()->titleIds(EpisodeOrderGroup::NoEpisodeNumber)->getValue());
        self::assertSame(1, $this->review()->searchedCount(EpisodeOrderGroup::NoEpisodeNumber, TitleSearch::of('Series 1') ?? self::fail('No search.'))->getValue());
        self::assertSame(0, $this->review()->searchedCount(EpisodeOrderGroup::NoEpisodeNumber, TitleSearch::of('Series 3') ?? self::fail('No search.'))->getValue());
        self::assertSame([1, 2, 3], $this->titles(EpisodeOrderGroup::Fits), 'Each series stays in its own group.');
        $card = $this->card(1);
        self::assertSame('Matched', $card->label());
        self::assertSame([['shown' => 'Season 01/The Lonely Pride.mkv', 'path' => '/tv/Series 1/Season 01/The Lonely Pride.mkv']], $card->filesWithoutEpisodeNumber());
        self::assertSame([], $this->card(2)->filesWithoutEpisodeNumber());

        $this->exec("UPDATE media_files SET file_path = '/tv/Series 1/Season 01/S01E03.mkv', filename = 'S01E03.mkv' WHERE id = 1900");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (1103, 1100, 1, 3, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (1103, 1900, 1, 1, '" . self::NOW . "')");
        self::assertSame(0, $this->review()->counts()->getValue()[EpisodeOrderGroup::NoEpisodeNumber->value] ?? null, 'A file placed on its episode leaves the list.');
        self::assertSame([], $this->card(1)->filesWithoutEpisodeNumber());
    }

    private function series(int $id, ?int $fits, string $status = 'continuing', bool $matched = true): void
    {
        $now = self::NOW;
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$id}, 'Series {$id}', '/tv/Series {$id}', 'series', '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_title_details (media_title_id, status) VALUES ({$id}, '{$status}')");
        $this->file($id, 1, 1, 'The Amber Gate', '2024-01-01');
        $this->file($id, 2, 1, 'Salt and Copper', '2024-02-01');
        if (!$matched) {
            return;
        }
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, episode_order, episode_order_request, episodes_fetched_at, episode_lists_fetched_at, created_at, updated_at)
            VALUES ({$id}, 3, 'themoviedb', '{$id}0', 'source_id', '{$now}', 'aired', 'aired', '{$now}', '{$now}', '{$now}', '{$now}')");
        $this->exec(EpisodeMapRows::set(self::mapCounts($fits), "media_title_id = {$id} AND connection_id = 3"));
        foreach ([[1, '41', 'The Amber Gate', '2024-01-01'], [2, '42', 'Salt and Copper', '2024-02-01']] as [$number, $episodeId, $name, $date]) {
            $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, air_date, fetched_at, created_at, updated_at)
                VALUES ({$id}, 3, 'themoviedb', 1, {$number}, '{$episodeId}', '{$name}', '{$date}', '{$now}', '{$now}', '{$now}')");
        }
    }

    private function file(int $title, int $season, int $number, string $name, ?string $date): void
    {
        $now = self::NOW;
        $volume = $title * 1000 + $season * 100;
        $entry = $volume + $number;
        $this->exec("INSERT OR IGNORE INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES ({$volume}, {$title}, {$season}, '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$entry}, {$volume}, {$title}, {$number}, '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$entry}, {$title}, 'media', '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$entry}, {$entry}, {$title}, 1, '{$now}')");
        $path = "/tv/Series {$title}/S{$season}E{$number}.mkv";
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$entry}, {$entry}, '{$path}', 'S{$season}E{$number}.mkv', 'mkv', 1, 1, '{$now}')");
        if ($name !== '') {
            $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, title, release_date, created_at, updated_at) VALUES ({$entry}, 1, 'sonarr', '{$name}', '{$date}', '{$now}', '{$now}')");
        }
    }

    /** A video of the series that a scan gave an item of its own, because it read no episode from the name. */
    private function unplaced(int $title, string $relative): void
    {
        $now = self::NOW;
        $id = $title * 1000 + 900;
        $path = "/tv/Series {$title}/{$relative}";
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$id}, {$title}, 'media', '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$id}, {$id}, '{$path}', '" . basename($relative) . "', 'mkv', 1, 1, '{$now}')");
    }

    /**
     * TheTVDB's row of a series on connection 4, in its Aired order: `$fits` as {@see series()}
     * takes it, its episodes listed unless `$episodes` is false, and fetched unless `$fetched` is
     * false. `$source` is where its order came from, `user` for a person's.
     */
    /** A series matched on TVDB alone whose fetch failed says why, as one matched on TMDB does. */
    public function testATvdbFetchThatFailedSaysWhyInNotFetched(): void
    {
        $this->series(1, fits: null, matched: false);
        $this->tvdb(1, fits: null, fetched: false);
        $this->exec("UPDATE metadataprovider_titles SET failure = 'TVDB holds nothing at /series/11.' WHERE media_title_id = 1");

        $row = $this->review()->page(EpisodeOrderGroup::NotFetched, -1, 0)->getValue()[0] ?? self::fail('Series 1 is not in Not Fetched.');
        self::assertSame(['The last fetch of its episodes failed', 'TVDB holds nothing at /series/11.'], [$row->detail(), $row->note()]);
    }

    private function tvdb(int $title, ?int $fits, bool $episodes = true, bool $fetched = true, string $source = 'default'): void
    {
        $now = self::NOW;
        $fetchedAt = $fetched ? "'{$now}'" : 'NULL';
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, episode_order, episode_order_request, episode_order_source, episodes_fetched_at, created_at, updated_at)
            VALUES ({$title}, 4, 'thetvdb', '{$title}1', 'source_id', '{$now}', 'aired', 'aired', '{$source}', {$fetchedAt}, '{$now}', '{$now}')");
        $this->exec(EpisodeMapRows::set(self::mapCounts($fits), "media_title_id = {$title} AND connection_id = 4"));
        if (!$episodes || !$fetched) {
            return;
        }
        foreach ([[1, 1, '71'], [2, 1, '72']] as [$season, $number, $episodeId]) {
            $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, fetched_at, created_at, updated_at)
                VALUES ({$title}, 4, 'thetvdb', {$season}, {$number}, '{$episodeId}', 'Episode {$episodeId}', '{$now}', '{$now}', '{$now}')");
        }
    }

    /**
     * The episode map's counts of a provider row as {@see series()} takes `$fits`: all of them NULL
     * when it is null, both files at their number when it is 1, and one at another number when it is 0.
     *
     * @return array<string, int|null>
     */
    private static function mapCounts(?int $fits): array
    {
        $values = $fits === null ? [null, null, null, null, null] : ($fits === 1 ? [2, 0, 0, 0, 1] : [1, 1, 0, 0, 0]);

        return array_combine(['episodes_at_number', 'episodes_at_another', 'episodes_without_match', 'episodes_to_review', 'episodes_fit'], $values);
    }

    /** One of TheTVDB's orders of a series besides the one its row is in, as the orders TMDB offers are stored. */
    private function tvdbOrder(int $title, string $order, int $same, int $other = 0): void
    {
        $now = self::NOW;
        $this->exec("INSERT INTO metadataprovider_episode_orders (media_title_id, connection_id, service, episode_order, order_id, name, seasons_json, at_number, at_another, needs_review, without_match, fetched_at, created_at, updated_at, members_json)
            VALUES ({$title}, 4, 'thetvdb', '{$order}', '', '{$order}', '{\"1\":1,\"2\":1}', {$same}, {$other}, 0, 0, '{$now}', '{$now}', '{$now}', '[]')");
    }

    /** A Jellyfin server, connection 5, that holds the series and shows its S01E01 wrong when `$wrong` is true. */
    private function jellyfin(int $title, bool $wrong = false): void
    {
        $now = self::NOW;
        $this->exec("INSERT OR IGNORE INTO connections (id, config_key, name, type) VALUES (5, 'jellyfin-5', 'Jellyfin', 'jellyfin')");
        $entry = $title * 1000 + 101;
        $shown = $wrong ? "'another'" : 'NULL';
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES ({$title}, 5, 'jellyfin', 'j', 'jr{$title}', '{$now}', '{$now}')");
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, tvdb_id, shown_episode, created_at, updated_at) VALUES ({$entry}, 5, 'jellyfin', 'j', 'je{$title}', 7, {$shown}, '{$now}', '{$now}')");
    }

    private function order(int $title, string $group, int $same, int $other = 0, int $review = 0): void
    {
        $now = self::NOW;
        $order = $group === '' ? 'aired' : 'alternate';
        $name = $group === '' ? 'Aired' : $group;
        $this->exec("INSERT INTO metadataprovider_episode_orders (media_title_id, connection_id, service, episode_order, order_id, name, seasons_json, at_number, at_another, needs_review, without_match, fetched_at, created_at, updated_at, members_json)
            VALUES ({$title}, 3, 'themoviedb', '{$order}', '{$group}', '{$name}', '{\"1\":1,\"2\":1}', {$same}, {$other}, {$review}, 0, '{$now}', '{$now}', '{$now}', '[]')");
    }

    private function plex(int $title, string $order = '', string $group = '', string $offers = '[]'): void
    {
        $now = self::NOW;
        $groupSql = $group === '' ? 'NULL' : "'{$group}'";
        $orderSql = $order === '' ? 'NULL' : "'{$order}'";
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, episode_order, episode_order_request, episodes_fetched_at, created_at, updated_at)
            VALUES ({$title}, 4, 'thetvdb', '{$title}1', 'source_id', '{$now}', 'aired', 'aired', '{$now}', '{$now}', '{$now}')");
        $this->exec(EpisodeMapRows::set(self::mapCounts(1), "media_title_id = {$title} AND connection_id = 4"));
        $entry = $title * 1000 + 101;
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, tvdb_id, created_at, updated_at) VALUES ({$entry}, 2, 'plex', '7', 'e{$title}', 7, '{$now}', '{$now}')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, episode_order_group, remote_episode_order, remote_episode_orders_json, created_at, updated_at)
            VALUES ({$title}, 2, 'plex', '7', 'r{$title}', {$groupSql}, {$orderSql}, '{$offers}', '{$now}', '{$now}')");
    }

    /** @return list<int> */
    private function titles(EpisodeOrderGroup $group): array
    {
        $page = $this->review()->page($group, -1, 0);
        self::assertTrue($page->isSuccess(), $page->getMessage());

        return array_map(static fn(EpisodeOrderReviewRow $row): int => $row->titleId, $page->getValue());
    }

    /**
     * EPISODE-MATCHING-CARD-FOLLOWS-A-RENAME: a server owed a read of renamed files says Updating with
     * when it is read again, in the cell and in the series' line of the warning, and names the run that
     * still renames them. While that run works its reads are not recorded, so the read follows the run.
     */
    public function testAServerOwedAReadOfRenamedFilesSaysUpdatingInPlaceOfItsCount(): void
    {
        $this->series(1, 1);
        $this->plex(1, 'tmdbAiring');
        $this->jellyfin(1, wrong: true);
        $this->runs = self::createStub(\App\Web\Services\SeriesRuns::class);
        $this->runs->method('of')->willReturn([1 => [new \App\Web\Presenters\SeriesRun(41, 'Rename Files in Media Manager', false)]]);
        $this->runs->method('renamingSince')->willReturn([1 => self::NOW]);
        $this->renamedReads = self::createStub(\App\MediaServer\Sync\RenamedSeriesReads::class);
        $this->renamedReads->method('nextReads')->willReturn([1 => [5 => time() + 60]]);
        $this->renamedReads->method('duringRuns')->willReturnCallback(static fn(array $since): array => $since === [] ? [] : [1 => [2]]);

        $row = $this->card(1);
        $shown = [];
        foreach ($row->servers as $server) {
            $shown[$server->connectionId] = $server;
        }

        self::assertSame([41], array_map(static fn(\App\Web\Presenters\SeriesRun $run): int => $run->jobId, $row->runs));
        self::assertTrue($row->readsRenamed());
        self::assertTrue($shown[2]->renamed());
        self::assertSame('Files of this series were renamed, and Tabularr has not found them in Plex yet. Tabularr reads this series again after the run that renames them ends', $shown[2]->noCountSentence());
        $cell = EpisodeOrderReviewRow::shownCell($shown[5], 'jellyfin-5', 'Jellyfin');
        self::assertSame([EpisodeOrderReviewRow::UPDATING], $cell['values']);
        self::assertTrue($cell['renamed'] ?? false);
        self::assertFalse($cell['wrong']);
        self::assertMatchesRegularExpression('~^Files of this series were renamed, and Tabularr has not found them in Jellyfin yet\. Tabularr reads this series again at \d+:\d\d [AP]M\.$~', $cell['tip'] ?? '');
        foreach ($row->wrongOnServers() as $line) {
            self::assertStringNotContainsString('wrong episode', $line['text'], 'The warning gives no count the cell does not.');
        }
    }

    /**
     * A-SERVER-THAT-IS-OFF-IS-NOT-SHOWN-WITH-MISSING-FILES-AFTER-A-RENAME: a server that gave no answer
     * after files of the series were renamed says Not read yet with why and when Tabularr tries again,
     * in the cell and in the series' line of the warning, and counts no file, because the count it holds
     * knew the old file names. A read the dialog made after the rename counts, and one from before it
     * does not. While a read of another renamed file is about to run, the cell says Updating.
     */
    public function testAServerThatGaveNoAnswerAfterARenameSaysNotReadYetInPlaceOfItsCount(): void
    {
        $this->series(1, 1);
        $this->plex(1, 'tmdbAiring');
        $this->jellyfin(1, wrong: true);
        $renamed = time() - 90;
        $this->renamedReads = self::createStub(\App\MediaServer\Sync\RenamedSeriesReads::class);
        $this->renamedReads->method('unanswered')->willReturn([1 => [5 => ['at' => time() + 300, 'renamed' => $renamed]]]);

        $row = $this->card(1);
        $jellyfin = array_find($row->servers, static fn(\App\Web\Presenters\EpisodeServerShows $shows): bool => $shows->connectionId === 5);
        self::assertNotNull($jellyfin);
        self::assertTrue($row->readsRenamed(), 'The card is drawn again when the server answers.');
        $cell = EpisodeOrderReviewRow::shownCell($jellyfin, 'jellyfin-5', 'Jellyfin');
        self::assertSame(["Not\u{a0}read\u{a0}yet"], $cell['values']);
        self::assertSame([false, false, true, true, 'jellyfin-5'], [$cell['wrong'], $cell['applying'] ?? null, $cell['unread'] ?? null, $cell['renamed'] ?? null, $cell['connection']]);
        self::assertMatchesRegularExpression('~^Files of this series were renamed, and Tabularr could not read Jellyfin after that\. Tabularr tries again at \d+:\d\d [AP]M\.$~', $cell['tip'] ?? '');
        $lines = implode(' ', array_column($row->wrongOnServers(), 'text'));
        self::assertStringContainsString('Tabularr could not read Jellyfin after that', $lines);
        self::assertStringNotContainsString('wrong episode', $lines);
        self::assertStringNotContainsString('holds no episode', $lines);

        // NOT-READ-YET-STAYS-UNTIL-THE-SERVER-ANSWERS: once Tabularr stopped asking the server, no time is given.
        $sentence = 'Files of this series were renamed, and Tabularr could not read Jellyfin after that';
        $ended = EpisodeOrderReviewRow::shownCell($jellyfin->withUnread(''), 'jellyfin-5', 'Jellyfin');
        self::assertSame([["Not\u{a0}read\u{a0}yet"], $sentence . '.', true], [$ended['values'], $ended['tip'] ?? '', $ended['unread'] ?? null]);
        self::assertSame($sentence, $jellyfin->withUnread('')->noCountSentence());

        $review = $this->review();
        self::assertNull($review->unansweredReadAt(1, 5, $renamed + 1), 'A read from after the rename counts.');
        self::assertStringStartsWith('at ', $review->unansweredReadAt(1, 5, $renamed - 1) ?? '');
        self::assertNull($review->unansweredReadAt(1, 2, $renamed - 1), 'Plex answered.');

        $updating = EpisodeOrderReviewRow::shownCell($jellyfin->withRenamed('at 10:42 AM'), 'jellyfin-5', 'Jellyfin');
        self::assertSame([EpisodeOrderReviewRow::UPDATING], $updating['values']);
        self::assertFalse($updating['unread'] ?? true);
    }

    /** Runs a fixture step that returns nothing, for a chain of writes. */
    private function exists(\Closure $step): bool
    {
        $step();

        return true;
    }

    private function providers(): MetadataProviderTitlesRegistry
    {
        return new MetadataProviderTitlesRegistry([self::TMDB => $this->tmdb, 'thetvdb' => $this->tvdbTitles]);
    }

    /** @phpstan-impure */
    private function review(?SharedCounts $memo = null): EpisodeOrderReview
    {
        $handler = new ResultHandler($this->logger);
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturn('en-US');
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $providers = $this->providers();
        $orders = new EpisodeOrderRepository($this->main, $this->logger, $this->factory);
        $map = new EpisodeMapRepository($this->main, $this->logger, $this->factory);
        $upkeep = new EpisodeOrderUpkeep($orders, $map, new MetadataProviderOwedFetchRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)), $providers);
        $lists = new EpisodeOrderLists($orders, $upkeep, $this->builder(), $providers, $handler);
        $episodes = new MetadataProviderEpisodesRegistry([self::TMDB => $this->episodes, 'thetvdb' => $this->tvdbEpisodes]);
        $availability = new ProviderAvailability(StubConnectionRegistry::of([...($this->tmdbOn ? [StubConnectionRegistry::connection(self::TMDB)] : []), ...($this->tvdbOn ? [StubConnectionRegistry::connection('thetvdb')] : [])]));
        $connections = new ConnectionRepository($this->main, $this->factory, $this->logger, self::createStub(ConnectionTypeChangePurge::class), self::createStub(ConnectionDataClearRepository::class));
        $choices = new MetadataChoiceResolver(new TitleMetadataChoiceRepository($this->main, $this->logger, $this->factory), $config, new \App\Library\MetadataChoices\LibraryPathChoices(\Tests\Support\Config\FixedLibraryRegistry::of([])));

        return new EpisodeOrderReview(
            new EpisodeOrderReviewRepository($this->main, $this->logger, $this->factory, new EpisodeOrderGroupStore($this->main, $this->logger, $this->factory, $providers), $memo ?? $this->sharedCounts($this->main, $this->logger), new TaskRegistry()),
            $orders,
            $map,
            new MetadataMergeService($this->main, $this->factory, new MetadataSourcePrecedence($settings, $handler), $handler, $this->logger, episodeMap: $this->builder()),
            $providers,
            new OrderChangeRepository($this->main, $this->logger, $this->factory),
            $availability,
            $this->artwork ?? \Tests\Support\Web\TitleArtworkUrlsFactory::over($this->main, self::createStub(\App\Connections\Registry\ConnectionRegistry::class)),
            $handler,
            new \App\Web\Services\WrongEpisodeReview(
                new \App\Library\EpisodeGuard\ShownEpisodeRepository($this->main, $this->logger, $this->factory, $providers),
                self::createStub(\App\Web\Services\MediaRowEnricher::class),
                $config,
                $this->sharedCounts($this->main, $this->logger),
            ),
            new \App\MetadataProvider\EpisodeRename\EpisodeRenameRepository($this->main, $this->factory, $this->logger),
            new \App\MediaServer\Plexmatch\PlexmatchReaders([]),
            new \App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository($this->main, $this->logger, $this->factory),
            self::noNextEpisode(),
            new \App\MetadataProvider\EpisodeOrders\EpisodeOrderFetch($orders, $lists, $upkeep, $providers, $episodes, $availability, $connections, $choices),
            new \App\Library\Scanner\MediaKindEntryParsers(new \App\Library\Scanner\SeriesEntryParser(
                new \App\Library\Factories\EpisodeParserFactory($this->logger),
                self::createStub(\App\Library\Factories\LibraryOptionsFactory::class),
                self::createStub(\App\Config\Registry\LibraryRegistry::class),
                self::createStub(\App\Library\Paths\TitlePathResolver::class),
                $this->logger,
            )),
            new \App\MediaServer\EpisodeOrders\MediaServerShowOrdersRegistry(['plex' => self::createStub(\App\MediaServer\EpisodeOrders\MediaServerShowOrders::class)]),
            new \App\MetadataProvider\EpisodeOrderChain(
                new \App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository($this->main, $this->logger, $this->factory),
                new \App\MetadataProvider\Repositories\MetadataProviderSourceIdRepository($this->main, $this->logger, $this->factory),
                \Tests\Support\Config\FixedLibraryRegistry::of([]),
                $providers,
                new \App\MetadataProvider\EpisodeOrders\EpisodeOrderRepository($this->main, $this->logger, $this->factory),
            ),
            new \App\Tasks\Execution\TaskRegistry(),
            new \App\MediaServer\Plexmatch\PlexmatchRepository($this->main, $this->logger, $this->factory),
            $this->links(),
            new \App\MediaServer\Plexmatch\PlexmatchNoLineRepository($this->main, $this->logger, $this->factory),
            new \App\MediaServer\EpisodeOrders\KeptOrderRepository($this->main, $this->logger, $this->factory),
            new \App\MediaServer\EpisodeOrders\OrderFollowUpRepository($this->main, $this->logger, $this->factory),
            new \App\Core\Utils\DateFormatterFactory($config, new \App\Config\Automatic\AutomaticSettings()),
            $this->runs ?? self::createStub(\App\Web\Services\SeriesRuns::class),
            $this->renamedReads ?? self::createStub(\App\MediaServer\Sync\RenamedSeriesReads::class),
        );
    }

    /**
     * Addresses as the connections' web addresses give them: a media manager's series page by its
     * slug, and a media server's page of the series by its id, with none for a server whose id is
     * `none`, as one with no web address gives none.
     */
    private function links(): \App\Web\Services\MediaRowEnricher
    {
        $links = self::createStub(\App\Web\Services\MediaRowEnricher::class);
        $links->method('buildMediaManagerLink')->willReturnCallback(static fn(?int $connectionId, string $slug): array => ['label' => '', 'type' => '', 'url' => 'http://sonarr.test/series/' . $slug, 'available' => $slug !== '', 'in_use' => true]);
        $links->method('buildMediaServerLink')->willReturnCallback(static fn(\App\MediaServer\MediaServerService $service, ?int $connectionId, string $remoteId): array => ['label' => '', 'type' => '', 'url' => 'http://' . $service->value . '.test/item/' . $remoteId, 'available' => $remoteId !== 'none', 'in_use' => true]);

        return $links;
    }

    /**
     * Where the card of series 1 puts an app's icon now, its state, and its tooltip, or null when
     * the app uses no order of the series.
     *
     * @phpstan-impure
     * @return array{int|null, string, string}|null
     */
    private function userOf(string $logo): ?array
    {
        $user = array_find($this->card(1)->usedBy, static fn(EpisodeOrderUser $user): bool => $user->logo === $logo);

        return $user === null ? null : [$user->line, $user->state, $user->why];
    }

    /** The series as its card shows it now. */
    private function card(int $titleId): EpisodeOrderReviewRow
    {
        $row = $this->review()->rowFor($titleId)->getValue();
        self::assertInstanceOf(EpisodeOrderReviewRow::class, $row);

        return $row;
    }

    /** A warning of the next episode that warns of nothing, for the tests that read none. */
    private static function noNextEpisode(): \App\Web\Services\NextEpisodeWarning
    {
        $next = self::createStub(\App\Web\Services\NextEpisodeWarning::class);
        $next->method('episodesOf')->willReturn(Result::successWithArray([]));

        return $next;
    }

    public function testChangedInPlexListsWhatTheAppSetAndLeavesWhatPlexWasGivenSince(): void
    {
        $this->exec("INSERT OR IGNORE INTO connections (id, config_key, name, type) VALUES (70, 'plex-70', 'Plex', 'plex')");
        $changes = new OrderChangeRepository($this->main, $this->logger, $this->factory);
        foreach ([1 => 'plex://show/a', 4 => 'plex://show/b'] as $titleId => $guid) {
            $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, remote_episode_order, created_at, updated_at) VALUES ({$titleId}, 70, 'plex', '70{$titleId}', '{$guid}', 'tvdbAiring', '2020-01-01 00:00:00', '2020-01-01 00:00:00')");
            self::assertTrue($changes->record(70, 'server-a', new ServerShow('70' . $titleId, $guid, 'Show', null, '1', 'TV', '', [], 'tmdbAiring', null, 1), 'tvdbDvd')->isSuccess());
        }
        self::assertSame(2, $this->review()->counts()->getValue()['changed']);
        self::assertEqualsCanonicalizing([1, 4], $this->review()->titleIds(EpisodeOrderGroup::Changed)->getValue(), 'A row the sync has not written since says nothing about the order now.');

        $this->exec("UPDATE mediaserver_titles SET updated_at = '2099-01-01 00:00:00' WHERE remote_id = '704'");

        self::assertSame([1], $this->review()->titleIds(EpisodeOrderGroup::Changed)->getValue());
        self::assertCount(2, $this->review()->changes(20, 0)->getValue());
    }

    public function testTheCountsOfWhatCanWaitLeaveOutWhatWasSetSoTheTopBarRunsNeitherCount(): void
    {
        $this->exec("INSERT OR IGNORE INTO connections (id, config_key, name, type) VALUES (70, 'plex-70', 'Plex', 'plex')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, remote_episode_order, created_at, updated_at) VALUES (1, 70, 'plex', '701', 'plex://show/a', 'tvdbAiring', '2020-01-01 00:00:00', '2020-01-01 00:00:00')");
        $changes = new OrderChangeRepository($this->main, $this->logger, $this->factory);
        self::assertTrue($changes->record(70, 'server-a', new ServerShow('701', 'plex://show/a', 'Show', null, '1', 'TV', '', [], 'tmdbAiring', null, 1), 'tvdbDvd')->isSuccess());

        $all = $this->review()->counts();
        $waiting = $this->review()->counts(null, whatWasSet: false);

        self::assertTrue($all->isSuccess(), $all->getMessage());
        self::assertTrue($waiting->isSuccess(), $waiting->getMessage());
        self::assertSame(1, $all->getValue()[EpisodeOrderGroup::Changed->value]);
        self::assertArrayHasKey(EpisodeOrderGroup::Chosen->value, $all->getValue());
        self::assertSame(array_diff_key($all->getValue(), [EpisodeOrderGroup::Changed->value => 0, EpisodeOrderGroup::Chosen->value => 0]), $waiting->getValue());
    }

    /**
     * A search keeps the series of a group whose name, year, or folder name holds its text, and
     * counts them, and Set in Plex keeps the shows whose name or title holds it.
     */
    /**
     * Each series' group is kept until the database changes, so a page of a group reads only the
     * series it shows. Sorting every series of a large library into its group again on each page
     * cost about 0.2 s, and a page of 25 series costs a few milliseconds.
     */
    public function testAPageOfAGroupReadsOnlyTheSeriesItShows(): void
    {
        foreach (range(1, 6) as $id) {
            $this->series($id, fits: 0);
        }
        $this->series(7, fits: 1);
        $review = $this->review($this->sharedCounts($this->main, $this->logger));
        [$counts, $countedBy] = $this->db->recordingStatements(static fn(): Result => $review->counts());
        self::assertSame(6, $counts->getValue()['needs']);

        // The memo notes the statement of a kept value in every recording that runs, as if it ran,
        // so what the counts ran is left out and the rest is what the page read itself.
        [$page, $texts] = $this->db->recordingStatements(static fn(): Result => $review->page(EpisodeOrderGroup::Needs, 2, 2));

        self::assertSame([3, 4], array_map(static fn(EpisodeOrderReviewRow $row): int => $row->titleId, $page->getValue()));
        $wholeLibrary = array_values(array_filter(array_diff($texts, $countedBy), static fn(string $sql): bool => str_contains($sql, 'FROM media_titles mt') && !str_contains($sql, 'mt.id IN (')));
        self::assertSame([], $wholeLibrary, 'No statement of the page reads every series of the library again.');
        $searched = $review->page(EpisodeOrderGroup::Needs, 2, 0, self::search('series 5'));
        self::assertSame([5], array_map(static fn(EpisodeOrderReviewRow $row): int => $row->titleId, $searched->getValue()), 'A search narrows the kept series.');
    }

    public function testASearchKeepsTheSeriesOfAGroupThatHoldItsText(): void
    {
        foreach ([1, 4, 10, 12] as $id) {
            $this->series($id, fits: 0);
        }
        $this->exec("UPDATE media_titles SET release_year = 2004 WHERE id = 4");
        $this->exec("UPDATE media_titles SET title_path = '/tv/Kept Folder' WHERE id = 12");
        $search = self::search(...);
        $ids = fn(string $text): array => array_map(static fn(EpisodeOrderReviewRow $row): int => $row->titleId, $this->review()->page(EpisodeOrderGroup::Needs, -1, 0, $search($text))->getValue());

        self::assertSame([1, 10, 12], $ids('series 1'), 'Series 1, Series 10, and Series 12 hold the text in their names.');
        self::assertSame([4], $ids('2004'));
        self::assertSame([12], $ids('kept'));
        self::assertSame([], $ids('tv'), 'The folder name is the last part of the path alone.');
        self::assertSame(3, $this->review()->searchedCount(EpisodeOrderGroup::Needs, $search('series 1'))->getValue());
        self::assertSame(0, $this->review()->searchedCount(EpisodeOrderGroup::Fits, $search('series 1'))->getValue());
        self::assertSame(4, $this->review()->counts()->getValue()['needs'], 'The group keeps its whole count.');

        $this->exec("INSERT OR IGNORE INTO connections (id, config_key, name, type) VALUES (70, 'plex-70', 'Plex', 'plex')");
        $changes = new OrderChangeRepository($this->main, $this->logger, $this->factory);
        foreach ([1 => ['plex://show/a', 'Show Called Alpha'], 4 => ['plex://show/b', 'Show Called Beta']] as $titleId => [$guid, $name]) {
            $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, remote_episode_order, created_at, updated_at) VALUES ({$titleId}, 70, 'plex', '70{$titleId}', '{$guid}', 'tvdbAiring', '2020-01-01 00:00:00', '2020-01-01 00:00:00')");
            self::assertTrue($changes->record(70, 'server-a', new ServerShow('70' . $titleId, $guid, $name, null, '1', 'TV', '', [], 'tmdbAiring', null, 1), 'tvdbDvd')->isSuccess());
        }

        self::assertSame(['Show Called Beta'], array_map(static fn($change): string => $change->title, $this->review()->changes(20, 0, $search('beta'))->getValue()), 'The show\'s name as the server gave it.');
        self::assertSame(['Show Called Beta'], array_map(static fn($change): string => $change->title, $this->review()->changes(20, 0, $search('2004'))->getValue()), 'The year of its title.');
        self::assertSame(1, $this->review()->searchedCount(EpisodeOrderGroup::Changed, $search('alpha'))->getValue());
        self::assertSame(2, $this->review()->searchedCount(EpisodeOrderGroup::Changed, $search('show called'))->getValue());
        self::assertSame(['Show Called Beta'], array_map(static fn($change): string => $change->title, $this->review()->changes(20, 0, $search('called 2004'))->getValue()), 'One word in the show\'s name and one in its title\'s year.');
        self::assertSame(0, $this->review()->searchedCount(EpisodeOrderGroup::Changed, $search('100%'))->getValue());
    }

    private static function search(string $text): TitleSearch
    {
        $search = TitleSearch::of($text);
        self::assertNotNull($search);

        return $search;
    }

    private function builder(): EpisodeMapBuilder
    {
        return new EpisodeMapBuilder(new EpisodeMapRepository($this->main, $this->logger, $this->factory));
    }

    /**
     * Episode Matching is on while TMDB or TVDB has a usable connection, because it compares the
     * orders of each provider that is on, and off only while neither has one.
     */
    public function testEpisodeMatchingIsOnWhileEitherProviderIsUsable(): void
    {
        $states = [];
        foreach ([[true, false], [false, true], [true, true], [false, false]] as [$this->tmdbOn, $this->tvdbOn]) {
            $states[] = $this->review()->available();
        }

        self::assertSame([true, true, true, false], $states, 'TMDB alone, TVDB alone, both, and neither.');
    }

    /**
     * Tabularr's icon in the Used By column stands on the order Tabularr numbers the series by,
     * TVDB's where the order came from Sonarr, which numbers the files in TVDB's order, and TMDB's
     * where a person chose it. The tooltip names the order and where it came from.
     */
    public function testTabularrsIconStandsOnTheOrderItNumbersTheSeriesByOfEitherProvider(): void
    {
        $tmdb = new EpisodeOrderLine(self::TMDB, 'TMDB', 'Aired', 'aired:', [1 => 2], null, true);
        $tvdb = new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 1, 2 => 1], null, true);
        $row = [
            'id' => 1, 'episode_order' => 'aired', 'episode_order_request' => 'aired', 'episode_order_source' => 'media_manager', 'episode_order_fell_back' => 0,
            'tvdb_order' => 'aired', 'tvdb_order_request' => 'aired', 'tvdb_order_source' => 'media_manager', 'tvdb_order_fell_back' => 0, 'numbered_by_tvdb' => 1,
        ];
        $sonarr = $this->tabularrOn($row, [$tmdb, $tvdb]);

        self::assertNotNull($sonarr);
        self::assertSame([1, 'Tabularr numbers this series by TVDB Aired (from Sonarr).'], [$sonarr->line, $sonarr->why]);

        $chosen = $this->tabularrOn(['episode_order_source' => 'user', 'numbered_by_tvdb' => 0] + $row, [$tmdb, $tvdb]);

        self::assertNotNull($chosen);
        self::assertSame([0, 'Tabularr numbers this series by TMDB Aired (your choice).'], [$chosen->line, $chosen->why]);
    }

    /**
     * A TheTVDB order a person set with Set in Tabularr puts Tabularr's spinner on its row until
     * TheTVDB's episodes are fetched in it and TMDB's rows no longer hold the TMDB order the person
     * set before, because Tabularr numbers the series by TMDB's order until then, and the icon then
     * stands on it.
     */
    public function testATvdbOrderAPersonSetWaitsForItsFetchAndThenTabularrNumbersBy(): void
    {
        $tmdb = new EpisodeOrderLine(self::TMDB, 'TMDB', 'Aired', 'aired:', [1 => 2], null, true);
        $dvd = new EpisodeOrderLine('thetvdb', 'TVDB', 'DVD', 'dvd:', [1 => 2], null, false);
        $wanted = ['thetvdb' => new ResolvedEpisodeOrder(EpisodeOrder::Dvd, EpisodeOrderSource::User), self::TMDB => new ResolvedEpisodeOrder(EpisodeOrder::Aired, EpisodeOrderSource::MediaManager)];
        $row = [
            'id' => 1, 'episode_order' => 'aired', 'episode_order_request' => 'aired', 'episode_order_source' => 'user', 'episode_order_fell_back' => 0,
            'tvdb_order' => 'aired', 'tvdb_order_request' => 'aired', 'tvdb_order_source' => 'media_manager', 'tvdb_order_fell_back' => 0, 'numbered_by_tvdb' => 0,
        ];

        $fetching = $this->tabularrOn($row, [$tmdb, $dvd], $wanted);
        self::assertNotNull($fetching);
        self::assertSame([1, EpisodeOrderUser::WAITING, 'Tabularr fetches the episodes of this series in TVDB DVD (your choice), and numbers the series by that order once the fetch has finished.'], [$fetching->line, $fetching->state, $fetching->why]);

        $behind = $this->tabularrOn(['tvdb_order' => 'dvd', 'tvdb_order_request' => 'dvd', 'tvdb_order_source' => 'user'] + $row, [$tmdb, $dvd], $wanted);
        self::assertSame([1, EpisodeOrderUser::WAITING], [$behind?->line, $behind?->state], 'TMDB\'s rows still hold the order the person set before.');

        $failed = $this->tabularrOn(['tvdb_order_request' => null, 'fetch_failure' => 'TheTVDB answered 500.'] + $row, [$tmdb, $dvd], $wanted);
        self::assertSame([1, EpisodeOrderUser::FAILED, 'Tabularr could not fetch the episodes of this series in TVDB DVD: TheTVDB answered 500.'], [$failed?->line, $failed?->state, $failed?->why]);

        $numbered = $this->tabularrOn(['episode_order_source' => 'media_manager', 'tvdb_order' => 'dvd', 'tvdb_order_request' => 'dvd', 'tvdb_order_source' => 'user', 'numbered_by_tvdb' => 1] + $row, [$tmdb, new EpisodeOrderLine('thetvdb', 'TVDB', 'DVD', 'dvd:', [1 => 2], null, true)], $wanted);
        self::assertSame([1, '', 'Tabularr numbers this series by TVDB DVD (your choice).'], [$numbered?->line, $numbered?->state, $numbered?->why]);

        // An Undo to the default leaves TMDB's rows in the order the person set until TMDB is fetched again, and Sonarr's order then decides.
        $aired = new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 2], null, false);
        $default = [self::TMDB => new ResolvedEpisodeOrder(EpisodeOrder::Aired, EpisodeOrderSource::MediaManager), 'thetvdb' => new ResolvedEpisodeOrder(EpisodeOrder::Aired, EpisodeOrderSource::MediaManager)];
        $undone = $this->tabularrOn(['episode_order' => 'dvd', 'episode_order_request' => 'dvd'] + $row, [$tmdb, $aired], $default);
        self::assertSame([1, EpisodeOrderUser::WAITING], [$undone?->line, $undone?->state], 'The spinner stands on TVDB Aired, which Tabularr numbers the series by once TMDB is fetched again.');
    }

    /**
     * Tabularr's icon among the apps a card's Used By column names for this row of the grouping
     * and these orders, for a series whose files Sonarr names.
     *
     * @param array<string, mixed> $row
     * @param list<EpisodeOrderLine> $lines
     * @param array<string, ResolvedEpisodeOrder> $wanted The order of each provider the chain resolves now, by provider type.
     */
    private function tabularrOn(array $row, array $lines, array $wanted = []): ?EpisodeOrderUser
    {
        $source = (new \ReflectionMethod(EpisodeOrderReview::class, 'orderSource'))->invoke(null, $row, 'Sonarr');
        $users = (new \ReflectionMethod(EpisodeOrderReview::class, 'users'))->invoke($this->review(), $row, $lines, [], RowCast::string($source), $wanted, 'Sonarr');
        self::assertIsArray($users);

        return array_find($users, static fn(mixed $user): bool => $user instanceof EpisodeOrderUser && $user->logo === EpisodeOrderUser::TABULARR);
    }
}
