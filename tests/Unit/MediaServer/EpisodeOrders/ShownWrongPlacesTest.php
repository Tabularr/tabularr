<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\Library\EpisodeGuard\HeldEpisodeRepository;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\Library\Factories\EpisodeParserFactory;
use App\Library\Factories\LibraryOptionsFactory;
use App\MediaServer\EpisodeOrders\OrderTarget;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\Plexmatch\PlexmatchLibrary;
use App\MediaServer\Plexmatch\PlexmatchPlace;
use App\MediaServer\Plexmatch\PlexmatchSeries;
use App\MediaServer\Plexmatch\PlexmatchSeriesRepository;
use App\MediaServer\Plexmatch\PlexmatchShow;
use App\MediaServer\Plexmatch\PlexmatchShownWrong;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use Tests\Support\EpisodeOrderDatabaseTest;
use Tests\Support\FakePlexmatchReader;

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

        self::assertSame(['/tv/Some Show/S02E01.mkv' => null], self::assertSucceeded($this->planner()->shownWrongPlaces($server, $target, self::assertSucceeded($this->planner()->shows($server, $target)))));
    }

    protected function providerTitles(): MetadataProviderTitlesRegistry
    {
        $tmdb = self::createStub(MetadataProviderTitles::class);
        $tmdb->method('idScheme')->willReturn(ExternalIdScheme::Tmdb);

        return new MetadataProviderTitlesRegistry(['themoviedb' => $tmdb]);
    }

    /**
     * 519 15: Write .plexmatch Files plans from what the last sync stored, the number at which Plex
     * lists each file and the episode it shows there, so it asks Plex for no listing. Plex lists
     * Four at S02E01 and Three at S02E02, the other way round from TMDB, and shows each file as the
     * other, so each file gets the number its own episode stands at.
     */
    public function testWritePlexmatchFilesPlansFromTheNumbersTheSyncStored(): void
    {
        $this->storeSwappedSeason('tmdbAiring');

        $places = self::assertSucceeded($this->shownWrong()->places($this->series(), [$this->place('tmdbAiring')]));

        self::assertSame(['S02E01.mkv' => [2, 2], 'S02E02.mkv' => [2, 1]], $places);
        self::assertSame([], $this->orders->reads, 'Plex is asked for nothing.');
    }

    /**
     * 519 15: a sync that stored the series in another order than Plex shows it in now, as right
     * after a change Tabularr has not read back, says nothing of the numbers, so the run reads Plex's
     * own listing of the order Plex shows now.
     */
    public function testANumberStoredInAnotherOrderIsReadFromPlexAgain(): void
    {
        $this->storeSwappedSeason('tvdbDvd');

        self::assertSucceeded($this->shownWrong()->places($this->series(), [$this->place('tmdbAiring')]));

        self::assertContains('shows', $this->orders->reads);
    }

    /**
     * Plex plays two files as versions of one episode, as of two named by the one day both their episodes
     * aired, and only the second is wrong there. No file shows its episode, so the sync stored no number of
     * it, and the run reads Plex's own listing, which has it (lab guest 1346, 2026-12-15, Frasier S11E24).
     */
    public function testAFilePlexMergedWithAnotherGetsTheNumberOfItsOwnEpisode(): void
    {
        $this->storeSwappedSeason('tmdbAiring');
        $now = self::NOW;
        $this->exec("DELETE FROM mediaserver_entries WHERE media_entry_id = 2020");
        $this->exec("UPDATE mediaserver_entries SET guid = 'plex://c', title = 'Three', originally_available_at = '2020-01-03', tmdb_id = 33, shown_episode = NULL, shown_episode_since = NULL WHERE media_entry_id = 2010");
        $this->exec("UPDATE mediaserver_files SET remote_id = (SELECT remote_id FROM mediaserver_entries WHERE media_entry_id = 2010) WHERE media_file_id = (SELECT id FROM media_files WHERE file_path = '/tv/Some Show/S02E02.mkv')");
        $this->orders->titles = ['plex://a' => 'One', 'plex://b' => 'Two', 'plex://c' => 'Three', 'plex://e' => 'Four'];
        $this->orders->lists['tmdbAiring'] = ['S01E01' => 'plex://a', 'S01E02' => 'plex://b', 'S02E01' => 'plex://c', 'S02E02' => 'plex://e'];
        $this->orders->shown['900'] = [new ServerEpisode('5201', 2, 1, 'plex://c', 'Three', '2020-01-03', ['tmdb' => ['33']], paths: ['/data/Some Show/S02E01.mkv', '/data/Some Show/S02E02.mkv'])];

        $places = self::assertSucceeded($this->shownWrong()->places($this->series(['plex-1' => 1]), [$this->place('tmdbAiring')]));

        self::assertSame(['S02E02.mkv' => [2, 2]], $places, 'The file Plex shows right beside it gets no line.');
        self::assertContains('shows', $this->orders->reads);
    }

    /** The rows of the swapped season as a sync of Plex stores them, in the order given. */
    private function storeSwappedSeason(string $order): void
    {
        $now = self::NOW;
        foreach ([2010 => '33', 2020 => '44'] as $entry => $id) {
            $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, joined, created_at, updated_at)
                VALUES ({$entry}, 'themoviedb', 'sure', '{$id}', '[\"{$id}\"]', 1, '{$now}', '{$now}')");
        }
        $this->exec("UPDATE mediamanager_entries SET release_date = CASE title WHEN 'Three' THEN '2020-01-03' WHEN 'Four' THEN '2020-03-04' END");
        $this->exec("UPDATE mediaserver_titles SET remote_episode_order = '{$order}' WHERE remote_id = '900'");
        $this->exec("UPDATE mediaserver_entries SET volume_number = 1, entry_number = 1, guid = 'plex://a', title = 'One' WHERE media_entry_id = 1010");
        $this->exec("UPDATE mediaserver_entries SET volume_number = 1, entry_number = 2, guid = 'plex://b', title = 'Two' WHERE media_entry_id = 1020");
        $this->exec("UPDATE mediaserver_entries SET volume_number = 2, entry_number = 1, guid = 'plex://c', title = 'Four', originally_available_at = '2020-03-04', tmdb_id = 44, shown_episode = 'another', shown_episode_since = '{$now}' WHERE media_entry_id = 2010");
        $this->exec("UPDATE mediaserver_entries SET volume_number = 2, entry_number = 2, guid = 'plex://e', title = 'Three', originally_available_at = '2020-01-03', tmdb_id = 33, shown_episode = 'another', shown_episode_since = '{$now}' WHERE media_entry_id = 2020");
    }

    private function shownWrong(): PlexmatchShownWrong
    {
        return new PlexmatchShownWrong(
            $this->orderServers(),
            $this->targets(),
            $this->planner(),
            new PlexmatchSeriesRepository($this->main, $this->logger, $this->factory, self::createStub(EpisodeParserFactory::class), self::createStub(LibraryOptionsFactory::class), new ShownEpisodeRepository($this->main, $this->logger, $this->factory, $this->providerTitles())),
            new HeldEpisodeRepository($this->main, $this->logger, $this->factory, $this->providerTitles()),
        );
    }

    /** @param array<string, int> $shownWrong */
    private function series(array $shownWrong = ['plex-1' => 2]): PlexmatchSeries
    {
        return new PlexmatchSeries(1, 'Some Show', '/tv/Some Show', true, true, true, false, $shownWrong);
    }

    private function place(string $order): PlexmatchPlace
    {
        return new PlexmatchPlace($this->connection(), 'http://plex', new FakePlexmatchReader('/tv/Some Show', '/data/Some Show'), new PlexmatchLibrary('1', 'TV', false, 'tmdbAiring'), new PlexmatchShow('900', '1', $order, []), $order, $order, $order === 'tmdbAiring' ? 'aired' : '');
    }
}
