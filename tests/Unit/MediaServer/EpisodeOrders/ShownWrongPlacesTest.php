<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\MediaServer\EpisodeOrders\OrderTarget;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use Tests\Support\EpisodeOrderDatabaseTest;

/**
 * EPISODE-MATCHING-WRONG-FILE-DIALOG: where a media server shows a file as the wrong episode, the
 * number at which the server's own listing of the order it shows has the episode the file holds,
 * which a `.plexmatch` line tells Plex. The listing is Plex's, so two episodes Plex lists the other
 * way round from TMDB come back at Plex's numbers.
 */
final class ShownWrongPlacesTest extends EpisodeOrderDatabaseTest
{
    public function testEachFileShownWrongGetsTheNumberTheServersListingHasItsEpisodeAt(): void
    {
        foreach ([2010 => 'T3', 2020 => 'T4'] as $entry => $id) {
            $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, joined, created_at, updated_at)
                VALUES ({$entry}, 'themoviedb', 'sure', '{$id}', '[\"{$id}\"]', 1, '" . self::NOW . "', '" . self::NOW . "')");
        }
        $this->exec("UPDATE mediamanager_entries SET release_date = CASE title WHEN 'Three' THEN '2020-01-03' WHEN 'Four' THEN '2020-03-04' END");
        // Plex lists Four at S02E01 and Three at S02E02, the other way round from TMDB.
        $this->orders->titles = ['plex://a' => 'One', 'plex://b' => 'Two', 'plex://c' => 'Four', 'plex://e' => 'Three'];
        $this->orders->lists['tmdbAiring'] = ['S01E01' => 'plex://a', 'S01E02' => 'plex://b', 'S02E01' => 'plex://c', 'S02E02' => 'plex://e'];
        $this->orders->shown['900'] = [
            new ServerEpisode('5101', 1, 1, 'plex://a', 'One', paths: ['/data/Some Show/S01E01.mkv']),
            new ServerEpisode('5102', 1, 2, 'plex://b', 'Two', paths: ['/data/Some Show/S01E02.mkv']),
            new ServerEpisode('5201', 2, 1, 'plex://c', 'Four', '2020-03-04', ['tmdb' => ['T4']], paths: ['/data/Some Show/S02E01.mkv']),
            new ServerEpisode('5202', 2, 2, 'plex://e', 'Three', '2020-01-03', ids: ['tmdb' => ['T3']], paths: ['/data/Some Show/S02E02.mkv']),
        ];
        $server = $this->orderServers()->create($this->connection());
        self::assertNotNull($server);
        $target = new OrderTarget(1, 'Some Show', ['900']);
        $shows = self::assertSucceeded($this->planner()->shows($server, $target));

        $places = self::assertSucceeded($this->planner()->shownWrongPlaces($server, $target, $shows));

        self::assertSame(['/tv/Some Show/S02E01.mkv' => [2, 2], '/tv/Some Show/S02E02.mkv' => [2, 1]], $places, 'Each file gets the number Plex lists its episode at, in the local path the mapping gives.');
    }

    public function testAFileWhoseEpisodeTheListingHoldsAtNoNumberGetsNone(): void
    {
        $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, joined, created_at, updated_at)
            VALUES (2010, 'themoviedb', 'sure', 'T3', '[\"T3\"]', 1, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("UPDATE mediamanager_entries SET release_date = '2020-01-03' WHERE title = 'Three'");
        $this->orders->titles = ['plex://c' => 'Four'];
        $this->orders->shown['900'] = [new ServerEpisode('5201', 2, 1, 'plex://c', 'Four', '2020-03-04', ids: ['tmdb' => ['T4']], paths: ['/data/Some Show/S02E01.mkv'])];
        $server = $this->orderServers()->create($this->connection());
        self::assertNotNull($server);
        $target = new OrderTarget(1, 'Some Show', ['900']);

        self::assertSame([], self::assertSucceeded($this->planner()->shownWrongPlaces($server, $target, self::assertSucceeded($this->planner()->shows($server, $target)))));
    }

    protected function providerTitles(): MetadataProviderTitlesRegistry
    {
        $tmdb = self::createStub(MetadataProviderTitles::class);
        $tmdb->method('idScheme')->willReturn(ExternalIdScheme::Tmdb);

        return new MetadataProviderTitlesRegistry(['themoviedb' => $tmdb]);
    }
}
