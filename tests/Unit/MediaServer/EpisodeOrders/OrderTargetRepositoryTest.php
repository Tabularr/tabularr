<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\Connections\Jellyfin\Support\JellyfinFamilyItemMapper;
use App\Connections\Plex\Support\PlexItemMapper;
use App\Connections\Registry\Connection;
use App\Core\Utils\RowCast;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShowOrder;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use Tests\Support\EpisodeOrderDatabaseTest;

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
        self::assertSame('Tabularr cannot tell which episodes Jellyfin shows in DVD for this series, because it holds no order of TMDB or TVDB that DVD names.', $guids('dvd'), 'Two DVD groups: which one Jellyfin shows is not known.');
    }

    private bool $providers = false;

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

    private function orderServer(): \App\MediaServer\EpisodeOrders\OrderServer
    {
        $server = $this->orderServers()->create($this->connection());
        self::assertNotNull($server);

        return $server;
    }
}
