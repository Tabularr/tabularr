<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\Config\Registry\ProviderAvailability;
use App\Connections\Jellyfin\Support\JellyfinFamilyItemMapper;
use App\Connections\Plex\Support\PlexItemMapper;
use App\Connections\Registry\Connection;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\RowCast;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlan;
use App\MediaServer\EpisodeOrders\OrderServer;
use App\MediaServer\EpisodeOrders\OrderWish;
use App\MediaServer\EpisodeOrders\OrderWishKind;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShowOrder;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderFetch;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use Tests\Support\Database\EpisodeMapRows;
use Tests\Support\EpisodeOrderDatabaseTest;
use Tests\Support\StubConnectionRegistry;

/**
 * The orders a media server offers for a show, as Tabularr keeps them for the Episode Matching area of
 * Metadata Matches.
 */
final class OrderTargetRepositoryTest extends EpisodeOrderDatabaseTest
{
    /** 7Seeds' orders as the lab's Plex 1.43.3 answered them before Plex refreshed the show, without TMDB's groups. */
    private const string BEFORE_THE_REFRESH = ':Library default|tmdbAiring:The Movie Database (Aired)|tvdbAiring:TheTVDB (Aired)|tvdbDvd:TheTVDB (DVD)|tvdbAbsolute:TheTVDB (Absolute)';

    /** The same show after the refresh, with TMDB's group Netflix Parts (out/baseline-731-tmdb-aired.json.gz). */
    private const string AFTER_THE_REFRESH = self::BEFORE_THE_REFRESH . '|tmdbGroup-638e16530e64af00deabedd4:The Movie Database (Netflix Parts)';

    /**
     * A scan stored the list before Plex refreshed the show, and a plain scan never reads it again,
     * so the Episode Matching area said that Plex does not offer Netflix Parts while the dialog, which asks
     * Plex, listed it. Reading the show for the dialog keeps the list it read, in the shape a scan writes.
     */
    public function testReadingAShowKeepsTheOrdersPlexOffersNow(): void
    {
        $stale = PlexItemMapper::episodeOrder(self::item(self::BEFORE_THE_REFRESH))['remote_episode_orders_json'] ?? null;
        $this->exec("UPDATE mediaserver_titles SET remote_episode_orders_json = '" . $stale . "' WHERE remote_id = '900'");
        $this->orders->offered = self::offered(self::AFTER_THE_REFRESH);
        $target = $this->targets()->targets($this->connection(), [1])->getValue()[0];

        self::assertTrue($this->planner()->shows($this->orderServer(), $target)->isSuccess());

        self::assertSame(
            PlexItemMapper::episodeOrder(self::item(self::AFTER_THE_REFRESH))['remote_episode_orders_json'] ?? null,
            $this->stored(),
            'The list is the one a Scan & Update writes.',
        );
        self::assertStringContainsString('"tmdb":"638e16530e64af00deabedd4"', (string) $this->stored());
    }

    public function testAShowThatListsNoOrderKeepsTheStoredList(): void
    {
        $this->exec("UPDATE mediaserver_titles SET remote_episode_orders_json = '[]' WHERE remote_id = '900'");
        $this->orders->offered = [];
        $target = $this->targets()->targets($this->connection(), [1])->getValue()[0];

        self::assertTrue($this->targets()->storeOffered($this->connection(), $this->planner()->shows($this->orderServer(), $target)->getValue())->isSuccess());

        self::assertSame('[]', $this->stored(), 'An answer without Preferences says nothing, as for a scan.');
    }

    /**
     * K2 and K5: what a Jellyfin file becomes in an order is read from the order of TMDB or TVDB that
     * Tabularr stores, Aired by TMDB's own seasons, and DVD or Absolute by TMDB's group of that kind
     * while TMDB has one, because Jellyfin shows TMDB's group of the type it names (lab, 2026-12-07).
     */
    public function testAJellyfinOrderIsListedFromTheProvidersOrderItNames(): void
    {
        $this->providers = true;
        $now = self::NOW;
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb-1', 'TMDB', 'themoviedb'), (5, 'jellyfin-1', 'Den', 'jellyfin')");
        $order = fn(string $kind, string $group, string $id): bool => $this->db->exec("INSERT INTO metadataprovider_episode_orders (media_title_id, connection_id, service, episode_order, order_id, name, seasons_json, at_number, at_another, needs_review, without_match, fetched_at, created_at, updated_at, members_json)
            VALUES (1, 3, 'themoviedb', '{$kind}', '{$group}', 'Order {$id}', '{\"1\":1}', 1, 0, 0, 0, '{$now}', '{$now}', '{$now}', '[[1,1,null,\"{$id}\",\"Episode {$id}\",null]]')");
        self::assertTrue($order('aired', '', 'e1'));
        self::assertTrue($order('dvd', 'd1', 'e2'));
        $jellyfin = new Connection('jellyfin-1', 'Den', 'jellyfin', true, '127.0.0.1', 8096, false, '', 'key', '');
        $show = new ServerShow('j1', 'j1', 'Some Show', 2019, 'lib', 'Series', '', JellyfinFamilyItemMapper::offeredOrders(false), '', null, 1, numbersByFile: true);
        $guids = function (string $orderId) use ($jellyfin, $show): array|string {
            $listed = $this->targets()->listing($jellyfin, 1, $show, $orderId);
            if ($listed->isFailure()) {
                return $listed->getMessage();
            }

            return array_map(static fn(ServerEpisode $episode): string => $episode->guid, $listed->getValue());
        };

        self::assertSame(['tmdb://e1'], $guids(''));
        self::assertSame(['tmdb://e2'], $guids('dvd'), 'The one DVD group of TMDB.');

        self::assertTrue($order('dvd', 'd2', 'e3'));
        self::assertSame('TMDB has more than one DVD order for this series, so Tabularr cannot tell which of them Jellyfin shows. Choose another order.', $guids('dvd'), 'Two DVD groups: which one Jellyfin shows is not known.');
    }

    /**
     * A stored order that lists an episode without its title, as a TVDB order did in the lab, takes
     * the episode title Tabularr holds for that episode of the provider, so the dialog's Will Show
     * column of a Jellyfin or Emby server writes episode titles, as Plex's does.
     * An episode whose title no one gives keeps none, so the column writes its number, as Plex's
     * column does for an episode Plex lists without a title.
     */
    public function testAStoredOrderWithoutEpisodeTitlesTakesTheTitlesTabularrHolds(): void
    {
        $this->providers = true;
        $now = self::NOW;
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb-1', 'TMDB', 'themoviedb'), (5, 'jellyfin-1', 'Den', 'jellyfin')");
        $this->exec("INSERT INTO metadataprovider_episode_orders (media_title_id, connection_id, service, episode_order, order_id, name, seasons_json, at_number, at_another, needs_review, without_match, fetched_at, created_at, updated_at, members_json)
            VALUES (1, 3, 'themoviedb', 'dvd', 'd1', 'DVD', '{\"1\":2}', 2, 0, 0, 0, '{$now}', '{$now}', '{$now}', '[[1,1,null,\"e1\",\"\",null],[1,2,null,\"e2\",\"\",null]]')");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, episode_order, episodes_fetched_at, created_at, updated_at) VALUES
            (1, 3, 'themoviedb', '30', 'source_id', '{$now}', 'aired', '{$now}', '{$now}', '{$now}')");
        $this->exec(EpisodeMapRows::set(['episodes_fit' => 1], 'media_title_id = 1 AND connection_id = 3'));
        $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, position, provider_id, name, air_date, fetched_at, created_at, updated_at) VALUES
            (1, 3, 'themoviedb', 1, 1, 0, 'e1', 'Pilot', '2015-01-16', '{$now}', '{$now}', '{$now}')");
        $jellyfin = new Connection('jellyfin-1', 'Den', 'jellyfin', true, '127.0.0.1', 8096, false, '', 'key', '');
        $show = new ServerShow('j1', 'j1', 'Some Show', 2019, 'lib', 'Series', '', JellyfinFamilyItemMapper::offeredOrders(false), '', null, 1, numbersByFile: true);

        $listed = $this->targets()->listing($jellyfin, 1, $show, 'dvd');

        self::assertTrue($listed->isSuccess(), $listed->getMessage());
        self::assertSame(['Pilot', 'S01E02'], array_map(static fn(ServerEpisode $episode): string => $episode->shownName(), $listed->getValue()));
    }

    /**
     * EPISODE-MATCHING-DIALOG-ROWS 1: a series whose files all fit a provider's Aired order has no
     * stored order of it, because the orders are fetched only for a series that does not fit, so the
     * Aired listing comes from that provider's episodes Tabularr holds in Aired, with no remote read.
     * The listing follows the provider the server reads the series from, and episodes held in another
     * order list nothing.
     */
    public function testAnAiredOrderWithNoStoredOrderIsListedFromTheEpisodesTabularrHolds(): void
    {
        $jellyfin = $this->readFrom(5, 'jellyfin', 'tvdb_id');
        $now = self::NOW;
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, episode_order, episodes_fetched_at, created_at, updated_at) VALUES
            (1, 3, 'themoviedb', '30', 'source_id', '{$now}', 'aired', '{$now}', '{$now}', '{$now}'),
            (1, 4, 'thetvdb', '20', 'source_id', '{$now}', 'aired', '{$now}', '{$now}', '{$now}')");
        $this->exec(EpisodeMapRows::set(['episodes_fit' => 1], 'media_title_id = 1 AND connection_id IN (3, 4)'));
        $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, position, provider_id, name, air_date, fetched_at, created_at, updated_at) VALUES
            (1, 4, 'thetvdb', 1, 2, 0, 'v2', 'Second', '2020-01-08', '{$now}', '{$now}', '{$now}'),
            (1, 4, 'thetvdb', 1, 1, 0, 'v1', 'First', '2020-01-01', '{$now}', '{$now}', '{$now}'),
            (1, 3, 'themoviedb', 1, 1, 0, 'm1', 'First', '2020-01-01', '{$now}', '{$now}', '{$now}')");
        $show = new ServerShow('j1', 'j1', 'Some Show', 2019, 'lib', 'Series', '', JellyfinFamilyItemMapper::offeredOrders(false), '', null, 1, numbersByFile: true);
        $listed = function (Connection $server, ServerShow $show, string $orderId): array|string {
            $read = $this->targets()->listing($server, 1, $show, $orderId);
            if ($read->isFailure()) {
                return $read->getMessage();
            }

            return array_map(static fn(ServerEpisode $one): string => $one->season . 'x' . $one->number . ' ' . $one->guid . ' ' . $one->title, $read->getValue());
        };

        self::assertSame(['1x1 tvdb://v1 First', '1x2 tvdb://v2 Second'], $listed($jellyfin, $show, ''), 'Jellyfin reads the series from TVDB.');
        self::assertSame(NameMark::fromStars('Tabularr has no list of the episodes in TVDB\'s DVD order for this series, so it cannot tell which episode Jellyfin shows for each file in that order. Turn on TVDB on the *Connections* page of *Settings*, so Tabularr can fetch the list.'), $listed($jellyfin, $show, 'dvd'), 'Only Aired is held.');

        $this->exec("UPDATE mediaserver_entries SET tvdb_id = NULL, tmdb_id = 99 WHERE media_entry_id = 9001");
        self::assertSame(['1x1 tmdb://m1 First'], $listed($jellyfin, $show, ''), 'Read from TMDB, the listing is TMDB\'s.');

        $this->exec("UPDATE metadataprovider_titles SET episode_order = 'dvd' WHERE service = 'themoviedb'");
        self::assertSame(NameMark::fromStars('Tabularr has no list of the episodes in TMDB\'s Aired order for this series, so it cannot tell which episode Jellyfin shows for each file in that order. Turn on TMDB on the *Connections* page of *Settings*, so Tabularr can fetch the list.'), $listed($jellyfin, $show, ''), 'The episodes held are in another order.');

        // 491-REVIEW-OWNER-BATCH m491e item 4: with TMDB on, its other orders were fetched and this one is not among them, so no fetch helps.
        $this->usable = ['themoviedb'];
        $this->providers = true;
        self::assertSame('Tabularr has no list of the episodes in TMDB\'s Aired order for this series, so it cannot tell which episode Jellyfin shows for each file in that order. Choose another order.', $listed($jellyfin, $show, ''), 'TMDB is on.');
    }

    /**
     * Jellyfin reads this series' episodes from TVDB, so the best fit is the TVDB order that fits
     * best, by the ID Jellyfin gives it, even though a TMDB order is counted, and before any TVDB
     * order is counted the refusal names TVDB and Jellyfin.
     */
    public function testAJellyfinSeriesReadFromTvdbIsOfferedTheTvdbOrderThatFitsBest(): void
    {
        $jellyfin = $this->readFrom(5, 'jellyfin', 'tvdb_id');
        $this->counted('themoviedb', 'aired', '', 9);
        $show = new ServerShow('j1', 'j1', 'Some Show', 2019, 'lib', 'Series', '', JellyfinFamilyItemMapper::offeredOrders(false), '', null, 1, numbersByFile: true);

        self::assertSame('No TVDB order is counted yet, and Jellyfin reads this series from TVDB.', $this->best($jellyfin, $show));

        $this->counted('thetvdb', 'aired', '', 2);
        $this->counted('thetvdb', 'dvd', '', 3);
        self::assertSame('dvd', $this->best($jellyfin, $show), 'Jellyfin shows TVDB\'s DVD order under DVD.');

        $this->counted('thetvdb', 'alternate', 'altdvd', 4);
        self::assertSame('altdvd', $this->best($jellyfin, $show), 'One of TVDB\'s alternate orders, which Jellyfin names by its season type.');
    }

    /**
     * Emby reads this series' episodes from TMDB, so the best fit is TMDB's, though a TVDB order
     * that Emby also offers has more files at their own number.
     */
    public function testAnEmbySeriesReadFromTmdbIsOfferedTheTmdbOrderThatFitsBest(): void
    {
        $emby = $this->readFrom(6, 'emby', 'tmdb_id');
        $this->counted('thetvdb', 'dvd', '', 9);
        $show = new ServerShow('e1', 'e1', 'Some Show', 2019, 'lib', 'Series', '', JellyfinFamilyItemMapper::offeredOrders(true), '', null, 1, numbersByFile: true);

        self::assertSame('No TMDB order is counted yet, and Emby reads this series from TMDB.', $this->best($emby, $show));

        $this->counted('themoviedb', 'aired', '', 3);
        $target = $this->targets()->targets($emby, [1])->getValue()[0];
        self::assertSame(['aired', ExternalIdScheme::Tmdb], [$target->bestOrder, $target->provider()]);
        self::assertSame('', $this->best($emby, $show), 'Emby\'s Aired, which is TMDB\'s aired order for a series Emby reads from TMDB, and not Emby\'s DVD.');
    }

    /** A Jellyfin whose library reads its episodes from TMDB gives them TVDB IDs alone, and the library says that it is TMDB. */
    public function testAJellyfinLibraryThatReadsTmdbIsReadFromTmdbThoughItsEpisodesHoldTvdbIdsAlone(): void
    {
        $jellyfin = $this->readFrom(5, 'jellyfin', 'tvdb_id');
        self::assertSame(ExternalIdScheme::Tvdb, $this->targets()->providerOf($jellyfin, 1)->getValue());

        $this->exec("UPDATE mediaserver_titles SET remote_library_id = 'lib' WHERE connection_id = 5");
        $this->exec("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, title, library_type, last_walked_at, episode_order, created_at, updated_at) VALUES (5, 'jellyfin', 'lib', 'Series', 'tvshows', '" . self::NOW . "', 'tmdb', '" . self::NOW . "', '" . self::NOW . "')");
        self::assertSame(ExternalIdScheme::Tmdb, $this->targets()->providerOf($jellyfin, 1)->getValue());
    }

    /**
     * A library with both sources on gives its episodes the IDs of both, and the source it puts first is
     * the one whose orders it follows. Where TVDB comes first and none of the episodes holds one of its IDs, TVDB did not know the series, and TMDB answered.
     */
    public function testALibraryThatUsesBothSourcesIsReadFromTheOneItPutsFirst(): void
    {
        $emby = $this->readFrom(6, 'emby', 'tmdb_id');
        $this->exec("UPDATE mediaserver_titles SET remote_library_id = 'lib' WHERE connection_id = 6");
        $this->exec("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, title, library_type, last_walked_at, episode_order, created_at, updated_at) VALUES (6, 'emby', 'lib', 'Series', 'tvshows', '" . self::NOW . "', 'tvdb', '" . self::NOW . "', '" . self::NOW . "')");
        self::assertSame(ExternalIdScheme::Tmdb, $this->targets()->providerOf($emby, 1)->getValue());

        $this->exec('UPDATE mediaserver_entries SET tvdb_id = 9000 + id WHERE connection_id = 6');
        self::assertSame(ExternalIdScheme::Tvdb, $this->targets()->providerOf($emby, 1)->getValue());

        $this->exec("UPDATE mediaserver_libraries SET episode_order = 'tmdb' WHERE connection_id = 6");
        self::assertSame(ExternalIdScheme::Tmdb, $this->targets()->providerOf($emby, 1)->getValue());
    }

    /** Jellyfin's DVD shows TMDB's DVD group, so it is the best fit where that group is, and none is while TMDB has two. */
    public function testAJellyfinSeriesReadFromTmdbIsOfferedTmdbsOnlyGroupOfItsKindThatFitsBest(): void
    {
        $jellyfin = $this->readFrom(5, 'jellyfin', 'tmdb_id');
        $show = new ServerShow('j1', 'j1', 'Some Show', 2019, 'lib', 'Series', '', JellyfinFamilyItemMapper::offeredOrders(false), '', null, 1, numbersByFile: true);
        $this->counted('themoviedb', 'aired', '', 1);
        $this->counted('themoviedb', 'dvd', '6463b4890f3655011907aac2', 14);

        self::assertSame('dvd', $this->best($jellyfin, $show));

        $this->counted('themoviedb', 'dvd', '6463b4890f3655011907aac3', 2);
        self::assertSame('Jellyfin does not offer the TMDB order with the most files of this series at their own episode numbers.', $this->best($jellyfin, $show), 'Nothing says which of the two Jellyfin shows.');
    }

    /** Plex reads this series' episodes from TMDB, so the best fit is TMDB's order by Plex's ID for it. */
    public function testAPlexSeriesIsOfferedTheTmdbOrderThatFitsBest(): void
    {
        $plex = $this->readFrom(2, 'plex', 'tmdb_id');
        $this->counted('thetvdb', 'aired', '', 9);
        $show = new ServerShow('900', $this->orders->guid, 'Some Show', 2019, 'lib', 'TV Shows', '', self::offered(self::AFTER_THE_REFRESH), 'tmdbAiring', null, 1);

        self::assertSame('No TMDB order is counted yet, and Plex reads this series from TMDB.', $this->best($plex, $show));

        $this->counted('themoviedb', 'aired', '', 2);
        $this->counted('themoviedb', 'alternate', '638e16530e64af00deabedd4', 3);
        self::assertSame('tmdbGroup-638e16530e64af00deabedd4', $this->best($plex, $show));
    }

    /**
     * Jellyfin and Emby list no order, so Set Episode Order counts their files from the provider's
     * order, and the copy Tabularr stores can be old or hold a part of the order. A plan for the
     * dialog's read of the server or for a run fetches the order again first, and counts from what
     * the provider lists now, while a plan drawn from what the dialog kept fetches nothing (lab guest
     * 1159, 2026-12-11: the stored TVDB DVD order of 19-2 held season 4 alone).
     */
    public function testAPlanOnAServerThatNumbersByFileCountsFromAFreshCopyOfTheProvidersOrder(): void
    {
        $this->byFileSeries();
        // Sonarr manages none of these files, so Tabularr is sure of no episode a match does not prove.
        $this->exec('DELETE FROM mediamanager_files');
        $asked = [];
        $fetch = self::createStub(EpisodeOrderFetch::class);
        $fetch->method('fetch')->willReturnCallback(function (int $titleId, mixed $notRead = null, ?ExternalIdScheme $only = null) use (&$asked): Result {
            $asked[] = [$titleId, $only];
            $this->exec("UPDATE metadataprovider_episode_orders SET members_json = '[[1,1,null,\"v1\",\"One\",null],[1,2,null,\"v2\",\"Two\",null]]'");

            return Result::successWithArray(['TVDB']);
        });
        $this->providerOrders = $fetch;

        $kept = $this->dvdPlan(fresh: false);
        self::assertSame([], $asked, 'A plan drawn from what the dialog kept asks the provider nothing.');
        self::assertSame(['S01E02', 'S02E01', 'S02E02'], self::unlistedFiles($kept));

        $fresh = $this->dvdPlan(fresh: true);
        self::assertSame([[1, ExternalIdScheme::Tvdb]], $asked, 'The provider the server reads the series from is asked once.');
        self::assertSame('tvdb://v2', $fresh->of()[1]->then?->guid, 'S01E02 is counted from the order TVDB lists now.');
        self::assertSame(['S02E01', 'S02E02'], self::unlistedFiles($fresh));
        self::assertSame("Tabularr cannot tell where 2 files go in TVDB's DVD order, because TVDB lists no episode for them in that order."
            . NameMark::fromStars(" Tabularr cannot check whether 2 files show the right episode in TVDB's DVD order, because Tabularr is not sure which episode they hold. The *Choose Episodes* button on the series' card under Episode Matching opens such files."), $fresh->unlistedText(), 'The two listed files have no match, so no ID was compared for them.');
    }

    /** An order Tabularr could not fetch again tells no file's place, whatever an older copy says, and says why. */
    public function testAPlanWhoseOrderCouldNotBeFetchedAgainTellsNoFilesPlace(): void
    {
        $this->byFileSeries();
        $fetch = self::createStub(EpisodeOrderFetch::class);
        $fetch->method('fetch')->willReturn(Result::dependencyFailure('TVDB did not answer.'));
        $this->providerOrders = $fetch;

        $plan = $this->dvdPlan(fresh: true);

        self::assertSame(['S01E01', 'S01E02', 'S02E01', 'S02E02'], self::unlistedFiles($plan));
        self::assertSame("Tabularr cannot tell where 4 files go in TVDB's DVD order, because Tabularr could not fetch that order from TVDB. TVDB did not answer.", $plan->unlistedText());
    }

    /**
     * 519 16 FRESH-FETCH-BLAMES-THE-WRONG-PROVIDER: where no episode of the server names TMDB or TVDB,
     * Tabularr does not know which provider the server reads the series from, so it fetches the orders
     * of both, and the note named the provider the series is counted from beside the error of the
     * other (lab guest 1166, 2026-12-11: "could not fetch that order from TMDB. TVDB could not be
     * reached"). It names the provider whose error it shows.
     */
    public function testAPlanThatCannotTellWhichProviderTheServerReadsFromNamesTheProviderThatFailed(): void
    {
        $this->byFileSeries('imdb_id');
        $this->counted('themoviedb', 'dvd', '', 1);
        $asked = [];
        $fetch = self::createStub(EpisodeOrderFetch::class);
        $fetch->method('fetch')->willReturnCallback(static function (int $titleId, mixed $notRead = null, ?ExternalIdScheme $only = null) use (&$asked): Result {
            $asked[] = $only;

            return $only === ExternalIdScheme::Tmdb ? Result::successWithArray(['TMDB']) : Result::dependencyFailure('TVDB did not answer.');
        });
        $this->providerOrders = $fetch;

        $plan = $this->dvdPlan(fresh: true);

        self::assertSame(
            "Tabularr cannot tell where 4 files go in TMDB's DVD order, because Tabularr does not know whether the server reads this series from TMDB or TVDB, and could not fetch the orders from TVDB. TVDB did not answer.",
            $plan->unlistedText(),
        );
        self::assertSame([ExternalIdScheme::Tmdb, ExternalIdScheme::Tvdb], $asked, 'Each provider is asked on its own, so a failure is known to be its own.');
    }

    /** The series on a server that numbers each file by its name, read from TVDB, whose stored DVD order lists S01E01 alone. */
    private function byFileSeries(string $idColumn = 'tvdb_id'): void
    {
        $this->readFrom(2, 'plex', $idColumn);
        $this->orders->numbersByFile = true;
        $this->orders->offered = JellyfinFamilyItemMapper::offeredOrders(false);
        $now = self::NOW;
        $this->exec("INSERT INTO metadataprovider_episode_orders (media_title_id, connection_id, service, episode_order, order_id, name, seasons_json, at_number, at_another, needs_review, without_match, fetched_at, created_at, updated_at, members_json)
            VALUES (1, 4, 'thetvdb', 'dvd', '', 'DVD', '{\"1\":1}', 1, 0, 0, 0, '{$now}', '{$now}', '{$now}', '[[1,1,null,\"v1\",\"One\",null]]')");
    }

    private function dvdPlan(bool $fresh): EpisodeOrderPlan
    {
        $target = $this->targets()->targets($this->connection(), [1])->getValue()[0];
        $shows = $this->planner()->shows($this->orderServer(), $target);
        self::assertTrue($shows->isSuccess(), $shows->getMessage());
        $plan = $this->planner()->plan($this->orderServer(), $target, $shows->getValue(), 'dvd', $fresh);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());

        return $plan->getValue();
    }

    /** @return list<string> the files of the plan Tabularr cannot tell the place of, by number */
    private static function unlistedFiles(EpisodeOrderPlan $plan): array
    {
        return array_values(array_map(static fn(PlannedEpisode $episode): string => $episode->now->code(), array_filter($plan->all(), static fn(PlannedEpisode $episode): bool => $episode->unlisted)));
    }

    /**
     * A series of a media server whose episodes hold an ID of one provider, with the providers
     * TMDB as connection 3 and TVDB as connection 4.
     *
     * @param string $idColumn `tmdb_id` or `tvdb_id`, the provider the server reads the series from.
     */
    private function readFrom(int $connectionId, string $type, string $idColumn): Connection
    {
        $this->providers = true;
        $now = self::NOW;
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb-1', 'TMDB', 'themoviedb'), (4, 'tvdb-1', 'TVDB', 'thetvdb')");
        if ($type !== 'plex') {
            $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES ({$connectionId}, '{$type}-1', 'Den', '{$type}')");
            $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, created_at, updated_at) VALUES (1, {$connectionId}, '{$type}', 's1', 's1', '{$now}', '{$now}')");
        }
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (9001, 11, 1, 99, '{$now}', '{$now}')");
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_id, {$idColumn}, created_at, updated_at) VALUES (9001, {$connectionId}, '{$type}', 'e9001', 1234, '{$now}', '{$now}')");

        return $type === 'plex' ? $this->connection() : new Connection($type . '-1', 'Den', $type, true, '127.0.0.1', 8096, false, '', 'key', '');
    }

    /** An order of TMDB or TVDB that Tabularr counted for the series, with `$atNumber` files at their own number. */
    private function counted(string $service, string $kind, string $orderId, int $atNumber): void
    {
        $now = self::NOW;
        $connectionId = $service === 'themoviedb' ? 3 : 4;
        $this->exec("INSERT INTO metadataprovider_episode_orders (media_title_id, connection_id, service, episode_order, order_id, name, seasons_json, at_number, at_another, needs_review, without_match, fetched_at, created_at, updated_at, members_json)
            VALUES (1, {$connectionId}, '{$service}', '{$kind}', '{$orderId}', 'Order', '{\"1\":1}', {$atNumber}, 0, 0, 0, '{$now}', '{$now}', '{$now}', '[]')");
    }

    /** The order the best fit sets on the server, or why it sets none. */
    private function best(Connection $connection, ServerShow $show): string
    {
        $target = $this->targets()->targets($connection, [1])->getValue()[0];
        $wish = OrderWish::of(OrderWishKind::Best->value);
        self::assertNotNull($wish);
        $resolved = $this->planner()->resolve($target, [$show], $wish, null, false, OrderServer::labelOf($connection));

        return $resolved->isSuccess() ? $resolved->getValue() : $resolved->getMessage();
    }

    private bool $providers = false;

    /** @var list<string> The provider connections that can be used, by their type. */
    private array $usable = [];

    #[\Override]
    protected function providerAvailability(): ProviderAvailability
    {
        return StubConnectionRegistry::withTypes(...$this->usable)->providers();
    }

    #[\Override]
    protected function providerTitles(): MetadataProviderTitlesRegistry
    {
        if (!$this->providers) {
            return parent::providerTitles();
        }
        $tmdb = self::createStub(MetadataProviderTitles::class);
        $tmdb->method('idScheme')->willReturn(ExternalIdScheme::Tmdb);
        $tvdb = self::createStub(MetadataProviderTitles::class);
        $tvdb->method('idScheme')->willReturn(ExternalIdScheme::Tvdb);

        return new MetadataProviderTitlesRegistry(['themoviedb' => $tmdb, 'thetvdb' => $tvdb]);
    }

    private function stored(): ?string
    {
        return RowCast::nullableString($this->main->getDb()->querySingle("SELECT remote_episode_orders_json FROM mediaserver_titles WHERE remote_id = '900'"));
    }

    /** @return array<string, mixed> a show as `/library/metadata/{key}?includePreferences=1` answers it */
    private static function item(string $orders): array
    {
        return ['type' => 'show', 'Preferences' => ['Setting' => [['id' => 'showOrdering', 'value' => '', 'enumValues' => $orders]]]];
    }

    /** @return list<ShowOrder> the orders as the adapter reads them from the same answer */
    private static function offered(string $orders): array
    {
        $offered = [];
        foreach (explode('|', $orders) as $choice) {
            [$id, $name] = explode(':', $choice, 2);
            if ($id !== '') {
                $offered[] = new ShowOrder($id, $name, PlexItemMapper::tmdbOrder($id));
            }
        }

        return $offered;
    }

    private function orderServer(): OrderServer
    {
        $server = $this->orderServers()->create($this->connection());
        self::assertNotNull($server);

        return $server;
    }
}
