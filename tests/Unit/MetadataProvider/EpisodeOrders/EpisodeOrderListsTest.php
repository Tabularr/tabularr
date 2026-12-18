<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeOrders;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Owed\OwedWorkLedger;
use App\MetadataProvider\EpisodeMap\EpisodeMapBuilder;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderAsk;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderLists;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderRepository;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderUpkeep;
use App\MetadataProvider\EpisodeOrders\StoredEpisodeOrder;
use App\MetadataProvider\MetadataProviderEpisodes;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderSyncContext;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderEpisode;
use App\MetadataProvider\Models\MetadataProviderEpisodeList;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\MetadataProvider\Models\MetadataProviderTitle;
use App\MetadataProvider\Repositories\MetadataProviderOwedFetchRepository;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * A series whose files do not fit the Aired order has every order fetched and scored, and one that
 * fits is never asked about.
 *
 * Two files in two seasons of one, where TMDB airs both in one season and a group splits them.
 */
final class EpisodeOrderListsTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-24 12:00:00';

    /** @var list<string> The orders asked for. */
    private array $asked = [];

    private ?MetadataProviderFailure $failure = null;

    private bool $empty = false;

    private bool $whole = true;

    /** Whether an order other than Aired lists an episode Aired does not, as TVDB's DVD order of 12 Monkeys does. */
    private bool $onlyInOrder = false;

    /** @var list<MetadataProviderEpisodeOrder>|null What the record offers, null for both orders. */
    private ?array $offered = null;

    /** The provider the series' episodes and orders come from, TMDB unless a test moves them to TVDB. */
    private string $service = 'themoviedb';

    private int $connectionId = 3;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach (RuntimeSchema::metadataProviderOwedFetchStatements() as $sql) {
            $this->exec($sql);
        }
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr'), (3, 'tmdb-3', 'TMDB', 'themoviedb')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Some Show', '/tv/Some Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        foreach ([1 => 'The Amber Gate', 2 => 'Salt and Copper'] as $season => $name) {
            $id = $season * 100 + 1;
            $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1{$season}, 1, {$season}, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$id}, 1{$season}, 1, 1, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$id}, 1, 'entry', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$id}, {$id}, 1, 1, '" . self::NOW . "')");
            $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                VALUES ({$id}, {$id}, '/tv/Some Show/S0{$season}E01.mkv', 'S0{$season}E01.mkv', 'mkv', 1, 1, '" . self::NOW . "')");
            $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, title, release_date, created_at, updated_at) VALUES ({$id}, 1, 'sonarr', '{$name}', '2024-0{$season}-01', '" . self::NOW . "', '" . self::NOW . "')");
        }
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, episode_order, episode_order_request, episodes_fetched_at, created_at, updated_at)
            VALUES (1, 3, 'themoviedb', '10', 'source_id', '" . self::NOW . "', 'aired', 'aired', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        foreach ([[1, '41', 'The Amber Gate', '2024-01-01'], [2, '42', 'Salt and Copper', '2024-02-01']] as [$number, $id, $name, $date]) {
            $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, air_date, fetched_at, created_at, updated_at)
                VALUES (1, 3, 'themoviedb', 1, {$number}, '{$id}', '{$name}', '{$date}', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
    }

    public function testEveryOrderIsFetchedAndScoredAndTheBestComesFirst(): void
    {
        $this->rebuild();
        self::assertSame([['media_title_id' => 1]], $this->rows('SELECT media_title_id FROM "runtime"."metadataprovider_owed_fetches"'), 'The map owes the series a fetch.');
        $this->pass();

        self::assertSame(['aired:', 'alternate:g1'], $this->asked);
        $orders = $this->stored();
        self::assertSame(['alternate:g1', 'aired:'], array_map(static fn(StoredEpisodeOrder $order): string => $order->value(), $orders));
        self::assertTrue($orders[0]->score?->fits());
        self::assertSame([1, 1], [$orders[1]->score?->same, $orders[1]->score?->other]);
        self::assertSame([1 => 1, 2 => 1], $orders[0]->seasons);
        self::assertFalse($orders[1]->score?->newestFits);
    }

    /**
     * TVDB's pass fetches, keeps, and scores every order of a series whose files do not fit TVDB's
     * Aired order, as TMDB's pass does, and the map owes TVDB's connection that fetch.
     */
    public function testTheTvdbPassFetchesAndScoresEveryOrderOfASeriesThatDoesNotFitItsAiredOrder(): void
    {
        $this->onTvdb();
        $this->rebuild();
        self::assertSame([['connection_id' => 4, 'media_title_id' => 1]], $this->rows('SELECT connection_id, media_title_id FROM "runtime"."metadataprovider_owed_fetches"'), 'The map owes TVDB the fetch.');
        $this->pass();

        self::assertSame(['aired:', 'alternate:g1'], $this->asked);
        $orders = $this->stored();
        self::assertSame(['alternate:g1', 'aired:'], array_map(static fn(StoredEpisodeOrder $order): string => $order->value(), $orders));
        self::assertSame(['thetvdb', 'thetvdb'], array_map(static fn(StoredEpisodeOrder $order): string => $order->service, $orders));
        self::assertTrue($orders[0]->score?->fits(), "TVDB's orders are scored through TVDB's matches.");
        self::assertSame([1, 1], [$orders[1]->score?->same, $orders[1]->score?->other]);
        self::assertNotNull($this->rows('SELECT episode_lists_fetched_at FROM metadataprovider_titles')[0]['episode_lists_fetched_at']);
        self::assertSame(2, $this->orders()->deleteFetchedBefore('2099-01-01 00:00:00')->getValue(), "The 180 days reach TVDB's orders too.");
    }

    /**
     * 519 21 WILL-SHOW-CODE-WITHOUT-A-TITLE: an order other than Aired is stored with the places of
     * its episodes alone, and their titles come from the provider's episodes Tabularr holds. An
     * episode only that order lists, such as the one TheTVDB's DVD order of 12 Monkeys numbers
     * S04E10 (8799175), had no title anywhere, so Will Show wrote "S04E10". Its title is kept in the
     * order, and the titles held elsewhere are not stored twice.
     */
    public function testAnEpisodeOnlyAnOrderListsKeepsItsTitleInTheOrder(): void
    {
        $this->onTvdb();
        $this->onlyInOrder = true;
        $this->rebuild();
        $this->pass();

        $members = $this->rows("SELECT members_json FROM metadataprovider_episode_orders WHERE order_id = 'g1'")[0]['members_json'] ?? '';
        self::assertSame('[[1,1,null,"41"],[2,1,null,"42"],[2,2,null,"43","The Beginning","2024-03-01"]]', $members);
    }

    public function testASeriesWhoseOrdersWereFetchedIsNotOwedAgainAndAChangedMapScoresThemAgain(): void
    {
        $this->rebuild();
        $this->pass();
        $this->exec('DELETE FROM "runtime"."metadataprovider_owed_fetches"');

        $this->exec("UPDATE mediamanager_entries SET title = 'Another Show Entirely', release_date = '2030-01-01' WHERE media_entry_id = 201");
        $this->rebuild();

        self::assertSame([], $this->rows('SELECT media_title_id FROM "runtime"."metadataprovider_owed_fetches"'));
        self::assertFalse($this->stored()[0]->score?->fits(), 'S02E01 is no episode TMDB lists any more.');
    }

    /**
     * A series whose files fit Aired is asked once for every other order, because every series
     * holds every order, and not for Aired, whose episodes are the provider's episodes. A later
     * pass asks for nothing, though an order answered with no episodes is not stored.
     */
    public function testASeriesThatFitsIsAskedOnceForEveryOrderButAired(): void
    {
        $this->exec("UPDATE metadataprovider_entries SET season_number = 2, episode_number = 1 WHERE provider_id = '42'");
        $this->offered = [
            new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired'),
            new MetadataProviderEpisodeOrder(EpisodeOrder::Alternate, 'Seasons', 'g1'),
            new MetadataProviderEpisodeOrder(EpisodeOrder::Dvd, 'Empty', 'g2'),
        ];
        $this->empty = true;
        $this->rebuild();
        $this->pass();

        self::assertSame(['alternate:g1', 'dvd:g2'], $this->asked);
        self::assertSame([], $this->rows('SELECT media_title_id FROM "runtime"."metadataprovider_owed_fetches"'));
        $this->pass(EpisodeOrderAsk::Missing);
        self::assertSame(['alternate:g1', 'dvd:g2'], $this->asked, 'The orders were fetched, so nothing is asked again.');
    }

    /**
     * A series whose files fit TVDB's Aired order still has the order a media server shows it in
     * fetched and counted, and only that one, as Plex showed Cowboy Bebop in TheTVDB (Absolute) while
     * the card had no row for it. The series' lists stay unfetched, because DVD was not asked.
     */
    public function testAPassFetchesTheOrderAServerShowsASeriesInThoughItsFilesFitAired(): void
    {
        $this->onTvdb();
        $this->exec("UPDATE metadataprovider_entries SET season_number = 2, episode_number = 1 WHERE provider_id = '42'");
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (5, 'plex-5', 'Plex', 'plex')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_episode_order, remote_episode_orders_json, created_at, updated_at)
            VALUES (1, 5, 'plex', 'tvdbAbsolute', '[{\"id\":\"tvdbAiring\",\"name\":\"TheTVDB (Aired)\",\"tmdb\":\"\"},{\"id\":\"tvdbAbsolute\",\"name\":\"TheTVDB (Absolute)\",\"tmdb\":\"\"}]', '" . self::NOW . "', '" . self::NOW . "')");
        $this->offered = [
            new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired'),
            new MetadataProviderEpisodeOrder(EpisodeOrder::Dvd, 'DVD'),
            new MetadataProviderEpisodeOrder(EpisodeOrder::Absolute, 'Absolute'),
        ];
        $this->rebuild();
        $context = new MetadataProviderSyncContext(new Connection('thetvdb-4', 'Provider', 'thetvdb', true, '', 443, true, '', '', ''), 4, new MetadataProviderLocale('en-US', 'US'), [], self::NOW);
        $lists = new EpisodeOrderLists($this->orders(), $this->upkeep(), $this->builder(), $this->titles(), new ResultHandler($this->logger));

        // The orders were fetched before Plex showed the series in Absolute, and DVD is held.
        $this->exec("UPDATE metadataprovider_titles SET episode_lists_fetched_at = '" . self::NOW . "'");
        $this->exec("INSERT INTO metadataprovider_episode_orders (media_title_id, connection_id, service, episode_order, order_id, name, members_json, seasons_json, fetched_at, created_at, updated_at)
            VALUES (1, 4, 'thetvdb', 'dvd', '', 'DVD', '[]', '{\"1\":2}', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");

        self::assertSame([1 => true], $lists->due($context, [1]), 'The pass asks about the series, though its stored answer is current.');
        $this->pass(EpisodeOrderAsk::Missing);

        self::assertSame(['absolute:'], $this->asked, 'Only the order the series lacks is asked for, the one Plex shows.');
        self::assertSame(['absolute:', 'dvd:'], $this->sortedStored(), 'Aired is not stored a second time.');
        self::assertSame([], $lists->due($context, [1]), 'A held order is not asked for again.');

        $this->exec("UPDATE connections SET enabled = 0 WHERE id = 5");
        $this->exec('DELETE FROM metadataprovider_episode_orders');
        self::assertSame([], $lists->due($context, [1]), 'A server that is off shows nothing.');
    }

    /**
     * Fetch Other Orders pages through the series of a connection whose orders were never fetched,
     * and a series whose orders were fetched, or whose record never answered, is not in a page.
     */
    public function testTheSeriesWithoutOrdersArePagedForFetchOtherOrders(): void
    {
        foreach ([2 => 'Two', 3 => 'Three', 4 => 'Four'] as $titleId => $name) {
            $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$titleId}, '{$name}', '/tv/{$name}', 'series', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, created_at, updated_at)
                VALUES ({$titleId}, 3, 'themoviedb', '{$titleId}0', 'source_id', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
        $this->exec("UPDATE metadataprovider_titles SET episode_lists_fetched_at = '" . self::NOW . "' WHERE media_title_id = 3");
        $this->exec('UPDATE metadataprovider_titles SET fetched_at = NULL WHERE media_title_id = 4');

        self::assertSame([1 => '10', 2 => '20'], $this->orders()->seriesWithoutLists(3, 0, 50)->getValue());
        self::assertSame([1 => '10'], $this->orders()->seriesWithoutLists(3, 0, 1)->getValue());
        self::assertSame([2 => '20'], $this->orders()->seriesWithoutLists(3, 1, 50)->getValue());
        self::assertSame(2, $this->orders()->countSeriesWithoutLists(3)->getValue());
        self::assertSame([], $this->orders()->seriesWithoutLists(4, 0, 50)->getValue(), 'Another connection has none.');
    }

    /**
     * m498b item 1: a series that has had no answer yet still waits. Its orders were never kept,
     * because the provider did not answer or the run ended first, or one of its orders failed and
     * waits to be asked again. Fetch Other Orders pages a series whose failed order is due again,
     * counts every series that still waits, and lets one go whose order failed as often as
     * Tabularr asks, or whose record the provider says it does not hold.
     */
    public function testASeriesThatHadNoAnswerYetWaitsAndIsPagedOnceItsFailedOrderIsDue(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'Two', '/tv/Two', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, episode_lists_fetched_at, created_at, updated_at)
            VALUES (2, 3, 'themoviedb', '20', 'source_id', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO metadataprovider_episode_orders (media_title_id, connection_id, service, episode_order, order_id, name, members_json, seasons_json, failure, failures, next_try_at, fetched_at, created_at, updated_at)
            VALUES (2, 3, 'themoviedb', 'absolute', 'g9', 'Absolute from Aired', '[]', '{}', 'TMDB did not answer in time.', 1, datetime('now', '+2 hours'), '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $orders = $this->orders();

        self::assertSame([1 => '10'], $orders->seriesWithoutLists(3, 0, 50)->getValue(), 'The failed order waits, so its series is not paged yet.');
        self::assertSame(2, $orders->countSeriesAwaitingAnswers(3)->getValue(), 'Both series still wait for an answer.');

        $this->exec("UPDATE metadataprovider_episode_orders SET next_try_at = datetime('now', '-1 minute')");
        self::assertSame([1 => '10', 2 => '20'], $orders->seriesWithoutLists(3, 0, 50)->getValue(), 'The wait is over, so the series is paged again.');
        self::assertSame(2, $orders->countSeriesWithoutLists(3)->getValue());

        $this->exec('UPDATE metadataprovider_episode_orders SET failures = ' . SettingsRegistry::METADATA_PROVIDER_OWED_FETCH_FAILURE_LIMIT);
        self::assertSame([1 => '10'], $orders->seriesWithoutLists(3, 0, 50)->getValue(), 'An order that failed as often as Tabularr asks is asked no more.');
        self::assertSame(1, $orders->countSeriesAwaitingAnswers(3)->getValue());

        self::assertTrue($orders->markRecordGone(1, 3)->isSuccess());
        self::assertSame(0, $orders->countSeriesAwaitingAnswers(3)->getValue(), 'A provider that holds no such series has answered.');
        self::assertSame([], $orders->seriesWithoutLists(3, 0, 50)->getValue());
    }

    public function testAnOrderTheProviderNoLongerHoldsGoesWithTheRestKept(): void
    {
        $this->rebuild();
        $this->pass();
        $this->failure = MetadataProviderFailure::NotFound;
        $this->pass(EpisodeOrderAsk::Every);

        self::assertSame(['aired:'], array_map(static fn(StoredEpisodeOrder $order): string => $order->value(), $this->stored()));
        self::assertSame([], $this->failed());
    }

    /** One order's failure keeps the others, and what it answered before. */
    public function testAnOrderThatFailsKeepsWhatAnsweredAndWaitsLongerEachTime(): void
    {
        $this->rebuild();
        $this->failure = MetadataProviderFailure::BadAnswer;
        self::assertSame([], $this->pass());

        self::assertSame(['aired:'], array_map(static fn(StoredEpisodeOrder $order): string => $order->value(), $this->stored()), 'One that never answered is no order to compare.');
        self::assertNotNull($this->rows('SELECT episode_lists_fetched_at FROM metadataprovider_titles')[0]['episode_lists_fetched_at']);
        self::assertSame([['alternate:g1', 'No such order.', 1]], $this->failed());
        self::assertSame(1, $this->waitHours());

        foreach ([2 => 4, 3 => 16] as $failures => $hours) {
            self::assertSame([], $this->asksAgain(), 'It waits.');
            $this->waitOver();
            self::assertSame(['alternate:g1'], $this->asksAgain(), 'Only the order that failed is asked for.');
            self::assertSame([['alternate:g1', 'No such order.', $failures]], $this->failed());
            self::assertSame($hours, $this->waitHours());
        }
        $this->waitOver();
        self::assertSame(['alternate:g1'], $this->asksAgain());
        $this->waitOver();
        self::assertSame([], $this->asksAgain(), 'Four failures are the limit.');

        $this->asked = [];
        $this->failure = null;
        $this->pass(EpisodeOrderAsk::Missing);
        self::assertSame([], $this->asked, 'A pass that fetched the series again asks for no order it holds, and leaves the one that failed too.');
        $this->asked = [];
        $this->pass(EpisodeOrderAsk::Every);
        self::assertSame(['aired:', 'alternate:g1'], $this->asked, 'A person and Scan & Update do not wait.');
        self::assertSame([], $this->failed());
        self::assertCount(2, $this->stored());
    }

    /** A wait farther ahead than any a failure sets was set while the clock ran ahead, and the order is asked for again now. */
    public function testAWaitFartherAheadThanAnyIsOverAfterTheClockIsSetBack(): void
    {
        $this->rebuild();
        $this->failure = MetadataProviderFailure::BadAnswer;
        $this->pass();
        self::assertSame([], $this->asksAgain(), 'It waits.');

        $this->exec("UPDATE metadataprovider_episode_orders SET next_try_at = datetime('now', '+1 year') WHERE failure IS NOT NULL");

        self::assertSame(['alternate:g1'], $this->asksAgain());
    }

    public function testAFailureAndAnEmptyAnswerKeepTheOrderStoredBefore(): void
    {
        $this->rebuild();
        $this->pass();
        $before = $this->rows("SELECT members_json, at_number, fetched_at FROM metadataprovider_episode_orders WHERE order_id = 'g1'");

        $this->failure = MetadataProviderFailure::BadAnswer;
        $this->pass(EpisodeOrderAsk::Every);
        self::assertSame($before, $this->rows("SELECT members_json, at_number, fetched_at FROM metadataprovider_episode_orders WHERE order_id = 'g1'"));
        self::assertCount(2, $this->stored(), 'It is shown with what it held.');

        $this->failure = null;
        $this->empty = true;
        $this->pass(EpisodeOrderAsk::Every);
        self::assertSame($before, $this->rows("SELECT members_json, at_number, fetched_at FROM metadataprovider_episode_orders WHERE order_id = 'g1'"), 'No episodes are no answer.');
    }

    public function testAPassThatEndsKeepsWhatAnsweredAndAsksForTheRestLater(): void
    {
        $this->rebuild();
        $this->failure = MetadataProviderFailure::PassEnded;
        self::assertSame([1], $this->pass());

        self::assertCount(1, $this->stored());
        self::assertSame([], $this->failed(), 'An order that was not asked for did not fail.');
        self::assertNull($this->rows('SELECT episode_lists_fetched_at FROM metadataprovider_titles')[0]['episode_lists_fetched_at']);

        $this->failure = null;
        self::assertSame(['alternate:g1'], $this->asksAgain());
        self::assertCount(2, $this->stored());
    }

    /** TMDB's record of a series can come without its list of groups. */
    public function testARecordThatLeavesItsOrdersOutTakesNoneAway(): void
    {
        $this->rebuild();
        $this->pass();
        $this->offered = [new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired')];
        $this->whole = false;
        $this->pass();
        self::assertCount(2, $this->stored());

        $this->whole = true;
        $this->pass();
        self::assertSame(['aired:'], array_map(static fn(StoredEpisodeOrder $order): string => $order->value(), $this->stored()), 'A record that lists them says which went.');
    }

    /**
     * What a pass over a series whose stored answer is current asks for.
     *
     * @return list<string>
     */
    private function asksAgain(): array
    {
        $this->asked = [];
        $due = $this->orders()->due([1], 3);
        self::assertTrue($due->isSuccess(), $due->getMessage());
        self::assertSame($due->getValue() !== [] && $this->rows('SELECT 1 FROM metadataprovider_episode_orders WHERE failure IS NOT NULL') !== [] ? [1] : [], $this->orders()->retriesDue(3)->getValue());
        if ($due->getValue() !== []) {
            $this->pass(EpisodeOrderAsk::Missing);
        }

        return $this->asked;
    }

    private function waitOver(): void
    {
        $this->exec("UPDATE metadataprovider_episode_orders SET next_try_at = '2000-01-01 00:00:00' WHERE failure IS NOT NULL");
    }

    private function waitHours(): int
    {
        return RowCast::int($this->rows('SELECT CAST(round((julianday(next_try_at) - julianday(updated_at)) * 24) AS INTEGER) AS hours FROM metadataprovider_episode_orders WHERE failure IS NOT NULL')[0]['hours']);
    }

    /** @return list<array{0: string, 1: string, 2: int}> */
    private function failed(): array
    {
        $read = $this->orders()->failedOf([1], 'themoviedb');
        self::assertTrue($read->isSuccess(), $read->getMessage());

        return array_map(static fn(StoredEpisodeOrder $order): array => [$order->value(), $order->failure, $order->failures], $read->getValue());
    }

    public function testOfOrdersThatFitEquallyTheOnePlexOffersComesFirst(): void
    {
        $this->rebuild();
        $this->pass();
        $this->exec('UPDATE metadataprovider_episode_orders SET at_number = 2, at_another = 0, needs_review = 0, without_match = 0');

        self::assertSame(['aired:', 'alternate:g1'], array_map(static fn(StoredEpisodeOrder $order): string => $order->value(), $this->stored()), 'With no media server the aired order wins the tie.');

        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (5, 'plex-5', 'Plex', 'plex')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_episode_orders_json, created_at, updated_at)
            VALUES (1, 5, 'plex', '[{\"id\":\"tmdbGroup:g1\",\"name\":\"Seasons\",\"tmdb\":\"g1\"}]', '" . self::NOW . "', '" . self::NOW . "')");
        $orders = $this->stored();

        self::assertSame(['alternate:g1', 'aired:'], array_map(static fn(StoredEpisodeOrder $order): string => $order->value(), $orders), 'The order Plex offers wins the tie.');
        self::assertSame([true, false], [$orders[0]->offeredByServer, $orders[1]->offeredByServer]);
        $sorted = [$orders[1], $orders[0]];
        usort($sorted, StoredEpisodeOrder::byFit(...));
        self::assertSame('alternate:g1', $sorted[0]->value(), 'The sort of counted orders keeps the same rule.');
    }

    /**
     * Of orders with as many files at their own number, the one Plex offers comes first even when
     * another has fewer files without a match, and the stored list and the counted sort agree.
     */
    public function testAmongOrdersWithAsManyFilesAtTheirNumberTheOnePlexOffersComesBeforeFewerMissingFiles(): void
    {
        $this->rebuild();
        $this->pass();
        $this->exec("UPDATE metadataprovider_episode_orders SET at_number = 1, at_another = 0, needs_review = 0, without_match = CASE order_id WHEN 'g1' THEN 0 ELSE 1 END");
        self::assertSame(['alternate:g1', 'aired:'], array_map(static fn(StoredEpisodeOrder $order): string => $order->value(), $this->stored()), 'Without a server the fewer missing files win.');

        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (5, 'plex-5', 'Plex', 'plex')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_episode_orders_json, created_at, updated_at)
            VALUES (1, 5, 'plex', '[{\"id\":\"tmdbAiring\",\"name\":\"The Movie Database (Aired)\",\"tmdb\":\"aired\"}]', '" . self::NOW . "', '" . self::NOW . "')");
        $orders = $this->stored();

        self::assertSame(['aired:', 'alternate:g1'], array_map(static fn(StoredEpisodeOrder $order): string => $order->value(), $orders));
        $sorted = [$orders[1], $orders[0]];
        usort($sorted, StoredEpisodeOrder::byFit(...));
        self::assertSame('aired:', $sorted[0]->value(), 'The sort of counted orders keeps the same rule.');
    }

    /** Plex offers one of TVDB's orders by its TVDB id, so TMDB's Aired in Plex's list says nothing of TVDB's. */
    public function testPlexOffersATvdbOrderOnlyByItsTvdbId(): void
    {
        $this->onTvdb();
        $this->rebuild();
        $this->pass();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (5, 'plex-5', 'Plex', 'plex')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_episode_orders_json, created_at, updated_at)
            VALUES (1, 5, 'plex', '[{\"id\":\"tmdbAiring\",\"name\":\"The Movie Database (Aired)\",\"tmdb\":\"aired\"}]', '" . self::NOW . "', '" . self::NOW . "')");
        $offered = fn(): array => array_map(static fn(StoredEpisodeOrder $order): bool => $order->offeredByServer, $this->orders()->ordersOf([1], 'thetvdb', scheme: ExternalIdScheme::Tvdb)->getValue());

        self::assertSame([false, false], $offered());

        $this->exec("UPDATE mediaserver_titles SET remote_episode_orders_json = '[{\"id\":\"tvdbAiring\",\"name\":\"TheTVDB (Aired)\",\"tmdb\":\"\"}]'");
        self::assertSame([false, true], $offered(), 'The g1 alternate has no Plex id, and TVDB Aired is tvdbAiring.');

        // K5: Jellyfin and Emby list a TVDB order by its season type in the entry's `tvdb`.
        $this->exec("UPDATE mediaserver_titles SET service = 'jellyfin', remote_episode_orders_json = '[{\"id\":\"\",\"name\":\"Aired\",\"tmdb\":\"aired\",\"tvdb\":\"aired\"}]'");
        self::assertSame([false, true], $offered(), 'Jellyfin\'s Aired is TVDB\'s Aired for a series it reads from TVDB.');
    }

    public function testOldOrdersAreDeleted(): void
    {
        $this->rebuild();
        $this->pass();
        $deleted = $this->orders()->deleteFetchedBefore('2099-01-01 00:00:00');

        self::assertTrue($deleted->isSuccess(), $deleted->getMessage());
        self::assertSame(2, $deleted->getValue());
        self::assertSame([], $this->stored());
    }

    /** @return list<string> The stored orders by value, sorted. */
    private function sortedStored(): array
    {
        $values = array_map(static fn(StoredEpisodeOrder $order): string => $order->value(), $this->stored());
        sort($values);

        return $values;
    }

    /** @return list<StoredEpisodeOrder> */
    private function stored(): array
    {
        $read = $this->orders()->ordersOf([1], $this->service);
        self::assertTrue($read->isSuccess(), $read->getMessage());

        return $read->getValue();
    }

    /** Moves the series' episodes from TMDB to TVDB's connection 4. */
    private function onTvdb(): void
    {
        $this->service = 'thetvdb';
        $this->connectionId = 4;
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (4, 'tvdb-4', 'TVDB', 'thetvdb')");
        foreach (['metadataprovider_titles', 'metadataprovider_entries'] as $table) {
            $this->exec("UPDATE {$table} SET connection_id = 4, service = 'thetvdb'");
        }
    }

    /** @return list<int> */
    private function pass(EpisodeOrderAsk $ask = EpisodeOrderAsk::Missing): array
    {
        $service = self::createStub(MetadataProviderEpisodes::class);
        $service->method('episodes')->willReturnCallback(function (Connection $connection, array $requests): array {
            $out = [];
            foreach ($requests as $request) {
                self::assertIsArray($request);
                $order = $request['order'] ?? null;
                self::assertInstanceOf(MetadataProviderEpisodeOrder::class, $order);
                $this->asked[] = $order->order->value . ':' . $order->id;
                $out[] = $order->id !== '' && $this->failure !== null
                    ? Result::invalidArgumentFailure('No such order.', reason: $this->failure)
                    : Result::successWithObject(new MetadataProviderEpisodeList($order, [], $order->id !== '' && $this->empty ? [] : [
                        new MetadataProviderEpisode(1, 1, null, '41', 'The Amber Gate', '2024-01-01', null),
                        new MetadataProviderEpisode($order->id === '' ? 1 : 2, $order->id === '' ? 2 : 1, null, '42', 'Salt and Copper', '2024-02-01', null),
                        ...($order->id !== '' && $this->onlyInOrder ? [new MetadataProviderEpisode(2, 2, null, '43', 'The Beginning', '2024-03-01', null)] : []),
                    ]));
            }

            return $out;
        });
        $context = new MetadataProviderSyncContext(new Connection($this->service . '-' . $this->connectionId, 'Provider', $this->service, true, '', 443, true, '', '', ''), $this->connectionId, new MetadataProviderLocale('en-US', 'US'), [], self::NOW);
        $title = new MetadataProviderTitle('10', MediaKind::Series, 'Some Show', 'Some Show', 2024, 'en', episodeOrders: $this->offered ?? [
            new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired'),
            new MetadataProviderEpisodeOrder(EpisodeOrder::Alternate, 'Seasons', 'g1'),
        ], seasonNumbers: [1], episodeOrdersWhole: $this->whole);

        return (new EpisodeOrderLists($this->orders(), $this->upkeep(), $this->builder(), $this->titles(), new ResultHandler($this->logger)))->fetchForPass($context, $service, [['titleId' => 1, 'title' => $title]], [1 => $ask]);
    }

    private function rebuild(): void
    {
        $rebuilt = $this->builder()->rebuild([1]);
        self::assertTrue($rebuilt->isSuccess(), $rebuilt->getMessage());
    }

    private function builder(): EpisodeMapBuilder
    {
        return new EpisodeMapBuilder(new EpisodeMapRepository($this->main, $this->logger, $this->factory), $this->upkeep());
    }

    private function upkeep(): EpisodeOrderUpkeep
    {
        return new EpisodeOrderUpkeep(
            $this->orders(),
            new EpisodeMapRepository($this->main, $this->logger, $this->factory),
            new MetadataProviderOwedFetchRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)),
            $this->titles(),
        );
    }

    private function orders(): EpisodeOrderRepository
    {
        return new EpisodeOrderRepository($this->main, $this->logger, $this->factory);
    }

    private function titles(): MetadataProviderTitlesRegistry
    {
        $tmdb = self::createStub(MetadataProviderTitles::class);
        $tmdb->method('idScheme')->willReturn(ExternalIdScheme::Tmdb);
        $tvdb = self::createStub(MetadataProviderTitles::class);
        $tvdb->method('idScheme')->willReturn(ExternalIdScheme::Tvdb);

        return new MetadataProviderTitlesRegistry(['themoviedb' => $tmdb, 'thetvdb' => $tvdb]);
    }
}
