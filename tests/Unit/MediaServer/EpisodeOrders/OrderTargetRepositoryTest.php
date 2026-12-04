<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\Connections\Plex\Support\PlexItemMapper;
use App\Core\Utils\RowCast;
use App\MediaServer\EpisodeOrders\ShowOrder;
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
