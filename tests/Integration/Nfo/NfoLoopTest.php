<?php

declare(strict_types=1);

namespace Tests\Integration\Nfo;

use App\Core\Utils\RowCast;
use App\Library\Identity\PeopleRepository;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Merge\MergeExplanation;
use App\Library\Owed\OwedWorkLedger;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\Repositories\MetadataProviderSourceIdRepository;
use App\Nfo\Storage\NfoFileRepository;
use App\Nfo\Storage\NfoJoin;
use App\Nfo\Writing\NfoPlanKind;
use App\Nfo\Writing\NfoWriteOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\NfoWriterDatabaseTest;

/**
 * No value supports itself through a file: a media server that reads back what Tabularr wrote gives the
 * merge nothing, and what only that server gave comes from the file until another source gives it.
 */
final class NfoLoopTest extends NfoWriterDatabaseTest
{
    private const string NFO_SHOW = 'tv.plex.agents.nfo.series://show/tvdb_78874';
    private const string NFO_EPISODE = 'tv.plex.agents.nfo.series://episode/tvdb_78874_1_1';

    public function testPlexGivesNothingOfATitleWhoseFileItReadsBack(): void
    {
        $this->plex('plex://show/1');
        $this->merged();
        self::assertSame(['Plex Firefly', 'Out here.'], $this->titleAndTagline());
        $this->write($this->planSeries());
        self::assertSame(['Plex Firefly', 'Out here.'], $this->titleAndTagline(), 'Writing alone changes nothing.');

        // Plex reads the file back, and its next sync stores what it read.
        $this->exec("UPDATE mediaserver_titles SET guid = '" . self::NFO_SHOW . "', title = 'Old Plex Firefly', tagline = 'Old line.'");
        $this->merged();

        self::assertSame(1, $this->rows('SELECT EXISTS (SELECT 1 FROM mediaserver_title_nfo_echoes e WHERE e.server_row_id = mediaserver_titles.id) AS echoes_nfo FROM mediaserver_titles')[0]['echoes_nfo']);
        self::assertSame('Plex Firefly', $this->titleAndTagline()[0], 'A name no source gives is the stored one.');
    }

    /** A value only an echo gave comes from the file, under every source that answers. */
    public function testAValueWhoseLastSourceIsTheFileStaysUntilAnotherAnswers(): void
    {
        $this->sonarr();
        $this->plex('plex://show/1');
        $this->merged();
        $this->write($this->planSeries());
        self::assertSame('plex', $this->rows("SELECT written_sources_json ->> '$.\"\".tagline' AS source FROM nfo_files")[0]['source']);

        $this->exec("UPDATE mediaserver_titles SET guid = '" . self::NFO_SHOW . "', tagline = 'An older line of Plex.'");
        $this->merged();
        self::assertSame('Out here.', $this->titleAndTagline()[1]);
        self::assertSame(['nfo_written', 'servarr'], [$this->explained()->source('tagline'), $this->explained()->source('summary_id')]);

        $plan = $this->planSeries();
        self::assertSame(NfoPlanKind::Same, $plan->kind);
        self::assertSame(['tagline'], $plan->differences()['kept']);
        self::assertSame('plex', $plan->blocks[0]->after['tagline']->source, 'The writer takes nothing from its own file.');

        // Another source answers, and takes its place in the merge, the file, and from then on.
        $this->insert('metadataprovider_titles', ['id' => 7, 'media_title_id' => 1, 'connection_id' => 4, 'service' => 'themoviedb', 'provider_id' => '1437', 'match_kind' => 'source_id', 'tagline' => 'The TMDB line.']);
        $this->merged();
        self::assertSame('The TMDB line.', $this->titleAndTagline()[1]);
        $plan = $this->planSeries();
        self::assertSame(['added' => [], 'changed' => ['tagline'], 'removed' => [], 'kept' => []], $plan->differences());
        self::assertSame('themoviedb', $plan->blocks[0]->after['tagline']->source);
        $this->write($plan);
        $this->merged();
        self::assertSame('The TMDB line.', $this->titleAndTagline()[1]);

        // A provider that answers and holds none takes it away. So does one whose data went at its
        // expiry, because a provider's data may stand only while it is fetched again, and the table
        // keeps none of it either. Another source whose data went keeps its tag.
        $this->exec('UPDATE metadataprovider_titles SET tagline = NULL');
        self::assertSame(['tagline'], $this->planSeries()->differences()['removed']);
        $this->merged();
        self::assertNull($this->titleAndTagline()[1]);
        $this->exec('DELETE FROM metadataprovider_titles');
        $expiring = new NfoWriteOptions(expiring: ['themoviedb']);
        self::assertSame(['tagline'], $this->planSeries($expiring)->differences()['removed']);
        self::assertSame(['tagline'], $this->planSeries(new NfoWriteOptions(expiring: ['tvdb']))->differences()['kept']);
        $this->merged();
        self::assertNull($this->titleAndTagline()[1]);
    }

    /**
     * Sonarr and Plex disagree, the file takes Sonarr's, Plex reads it back, and Sonarr's connection goes.
     * The file's value stands, a second run writes nothing, and the next source that answers takes over.
     */
    public function testRoundsWithARemovedConnectionBetweenThem(): void
    {
        $this->sonarr();
        $this->plex('plex://show/1');
        $this->exec("UPDATE mediaserver_titles SET studio = 'Plex Studio'");
        $studio = fn(): mixed => $this->rows('SELECT studio FROM media_title_details WHERE media_title_id = 1')[0]['studio'] ?? null;
        $this->merged();
        self::assertSame('FOX', $studio());
        $this->write($this->planSeries());
        $this->write($this->planEpisode());

        $this->exec("UPDATE mediaserver_titles SET guid = '" . self::NFO_SHOW . "', studio = 'FOX'");
        $this->merged();
        self::assertSame(['FOX', 'servarr'], [$studio(), $this->explained()->source('studio')]);
        self::assertSame([NfoPlanKind::Same, NfoPlanKind::Same], [$this->planSeries()->kind, $this->planEpisode()->kind]);

        $this->exec('DELETE FROM mediamanager_entries');
        $this->exec('DELETE FROM mediamanager_titles');
        self::value($this->merge()->mergeTitlesAfterSourceRemoval([1]));
        self::assertSame(['FOX', 'nfo_written'], [$studio(), $this->explained()->source('studio')], 'Plex shows what the file says, and nothing else answers.');
        self::assertSame(['Serenity', 'A crew takes any job.'], [$this->rows('SELECT name FROM media_entries WHERE id = 21')[0]['name'], $this->plotOfTitle()], 'Sonarr\'s other values stay through the file.');
        self::assertSame([NfoPlanKind::Same, NfoPlanKind::Same], [$this->planSeries()->kind, $this->planEpisode()->kind], 'A second run writes nothing.');

        $this->insert('metadataprovider_titles', ['id' => 7, 'media_title_id' => 1, 'connection_id' => 4, 'service' => 'themoviedb', 'provider_id' => '1437', 'match_kind' => 'source_id', 'studio' => 'TMDB Studio']);
        $this->merged();
        self::assertSame('TMDB Studio', $studio());
        $plan = $this->planSeries();
        self::assertSame(['studio'], $plan->differences()['changed']);
        $this->write($plan);
        $this->merged();
        self::assertSame(['TMDB Studio', NfoPlanKind::Same], [$studio(), $this->planSeries()->kind]);
    }

    private function plotOfTitle(): mixed
    {
        return $this->rows('SELECT s.value FROM media_title_details d JOIN shared_strings s ON s.id = d.summary_id WHERE d.media_title_id = 1')[0]['value'] ?? null;
    }

    /** A person with Plex alone keeps their whole table once Plex reads the files. */
    public function testPlexAloneKeepsTheWholeTable(): void
    {
        $this->plexAlone();
        $this->merged();
        $before = $this->table();
        $this->writeAll();
        self::assertSame($before, $this->table());

        $this->plexReadsTheFiles();
        $this->merged();

        self::assertSame([1, 1, 1], array_column([...$this->rows('SELECT EXISTS (SELECT 1 FROM mediaserver_title_nfo_echoes e WHERE e.server_row_id = mediaserver_titles.id) AS echoes_nfo FROM mediaserver_titles'), ...$this->rows('SELECT EXISTS (SELECT 1 FROM mediaserver_volume_nfo_echoes e WHERE e.server_row_id = mediaserver_volumes.id) AS echoes_nfo FROM mediaserver_volumes'), ...$this->rows('SELECT EXISTS (SELECT 1 FROM mediaserver_entry_nfo_echoes e WHERE e.server_row_id = mediaserver_entries.id) AS echoes_nfo FROM mediaserver_entries')], 'echoes_nfo'));
        self::assertSame($before, $this->table());
        $own = self::value($this->merge()->fromOwnFiles(1));
        self::assertSame(['title', 'premiered', 'year', 'mpaa', 'genre', 'studio', 'rating:imdb', 'rating:themoviedb', 'rating:tomatometerallcritics', 'rating:tomatometerallaudience', 'plot', 'tagline', 'originaltitle', 'namedseason:1', 'seasonplot:1'], $own['title']);
        self::assertSame([21 => ['title', 'aired', 'plot']], $own['entries']);
        self::assertSame([NfoPlanKind::Same, NfoPlanKind::Same], [$this->planSeries()->kind, $this->planEpisode()->kind]);
        self::assertSame($before, $this->table());

        // Plex's connection is cleared, and a merge of what only Plex gave takes nothing either.
        // The details stay as the app's own files hold them, which are no source, so the title
        // names no source of its details.
        foreach (['mediaserver_titles', 'mediaserver_volumes', 'mediaserver_entries'] as $table) {
            $this->exec('DELETE FROM ' . $table);
        }
        self::value($this->merge()->mergeTitlesAfterSourceRemoval([1]));
        self::assertSame('{"plex":13}', $before['title']['metadata_sources_json']);
        $before['title']['metadata_sources_json'] = null;
        self::assertSame([...$before, 'ids' => [null, null]], $this->table(), 'No id comes from a file.');
    }

    /** @return \Iterator<string, array{bool}> */
    public static function ends(): \Iterator
    {
        yield 'somebody edited it' => [true];
        yield 'it is gone' => [false];
    }

    #[DataProvider('ends')]
    public function testAFileThatIsNoLongerOursGivesNothing(bool $edited): void
    {
        $this->plexAlone();
        $this->merged();
        $this->writeAll();
        $this->plexReadsTheFiles();
        $this->merged();
        foreach ([$this->seriesFile(), $this->episodeFile()] as $path) {
            if ($edited) {
                file_put_contents($path, str_replace('Out here', 'In here', (string) file_get_contents($path)) . '<!-- mine -->');
                continue;
            }
            unlink($path);
        }
        if ($edited) {
            $this->write($this->planSeries());
            $this->write($this->planEpisode());
        } else {
            $files = new NfoFileRepository($this->main, $this->logger, $this->factory);
            $lost = self::value($files->markGone(array_map(RowCast::int(...), array_column($this->rows('SELECT id FROM nfo_files'), 'id')), self::NOW));
            $join = new NfoJoin($this->main, $this->logger, $this->factory, new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)));
            self::value($join->chooseWinnersAfter($lost));
        }
        self::assertSame([['media_title_id' => 1, 'data_went' => 1]], $this->rows('SELECT media_title_id, data_went FROM owed_title_merges'));
        self::value($this->merge()->mergeTitlesAfterSourceRemoval([1]));

        // What Plex reads of a file somebody edited is theirs and counts.
        self::assertSame($edited ? 'Out here.' : null, $this->titleAndTagline()[1]);
        self::assertSame([['name' => $edited ? 'Plex Serenity' : null]], $this->rows('SELECT name FROM media_entries WHERE id = 21'));
    }

    /** A source that answers takes its own value out of the last place, whatever it answers. */
    public function testASourceThatAnswersNothingIsBelieved(): void
    {
        $this->sonarr();
        $this->merged();
        $this->write($this->planSeries());
        $plot = fn(): mixed => $this->rows('SELECT summary_id FROM media_title_details WHERE media_title_id = 1')[0]['summary_id'];
        self::assertNotNull($plot());

        $this->exec('UPDATE mediamanager_titles SET summary_id = NULL');
        $this->merged();
        self::assertNull($plot(), 'Sonarr answered, and has none.');
        self::assertSame(['plot'], $this->planSeries()->differences()['removed']);

        // The connection's data is gone, so it answers nothing, and the file and the table keep it.
        $this->exec('DELETE FROM mediamanager_entries');
        $this->exec('DELETE FROM mediamanager_titles');
        $this->merged();
        self::value($this->merge()->mergeTitlesAfterSourceRemoval([1]));
        self::assertNotNull($plot());
        $plan = $this->planSeries();
        self::assertSame([NfoPlanKind::Same, []], [$plan->kind, $plan->differences()['removed']]);
    }

    /** The people of a title are asked for apart, so a row of it says nothing of them. */
    public function testPeopleStayWhileTheirSourceNamesNobody(): void
    {
        $this->insert('metadataprovider_titles', ['id' => 7, 'media_title_id' => 1, 'connection_id' => 4, 'service' => 'themoviedb', 'provider_id' => '1437', 'match_kind' => 'source_id', 'title' => 'Firefly']);
        $this->credit('actor', 'Ann Actor', 'Ann', 4);
        $this->credit('director', 'Dee Director', connection: 4);
        $this->merged();
        $this->write($this->planSeries());

        $this->exec("DELETE FROM media_title_people WHERE role_kind = 'director'");
        self::assertSame(['director'], $this->planSeries()->differences()['removed'], 'TMDB named others, and no director.');
        $this->exec('DELETE FROM media_title_people');
        self::assertSame([], $this->planSeries()->differences()['removed']);
        self::assertSame(['director', 'actor'], $this->planSeries(new NfoWriteOptions(without: ['themoviedb']))->differences()['removed']);
    }

    /**
     * A credit a media server's sync wrote has that server as its source, so leaving Jellyfin out
     * of a file leaves its cast out, and leaving Plex out keeps it.
     */
    public function testAServerCreditsSourceIsTheServerThatWroteIt(): void
    {
        $this->credit('actor', 'Ann Actor', 'Ann');
        $this->exec('UPDATE media_title_people SET server_connection_id = 3');
        $this->merged();
        $this->write($this->planSeries());

        self::assertSame([], $this->planSeries(new NfoWriteOptions(without: ['plex']))->differences()['removed']);
        self::assertSame(['actor'], $this->planSeries(new NfoWriteOptions(without: ['jellyfin']))->differences()['removed']);
    }

    /** A name the server gave is the stored one once the server is an echo, and its source stays known. */
    public function testTheSourceOfAStoredValueStaysKnown(): void
    {
        $this->plex('plex://show/1');
        $this->insert('mediaserver_entries', ['id' => 1, 'media_entry_id' => 21, 'connection_id' => 2, 'service' => 'plex', 'remote_library_id' => '1', 'remote_id' => 'e', 'guid' => 'plex://episode/1', 'title' => 'Plex Serenity']);
        $this->merged();
        $this->write($this->planSeries());
        $this->write($this->planEpisode());
        $this->exec("UPDATE mediaserver_titles SET guid = '" . self::NFO_SHOW . "'");
        $this->exec("UPDATE mediaserver_entries SET guid = '" . self::NFO_EPISODE . "'");
        $this->merged();
        $plan = $this->planEpisode();
        self::assertSame([NfoPlanKind::Same, 'plex'], [$plan->kind, $plan->blocks[0]->after['title']->source]);
        $this->write($plan);

        // Leaving a provider out leaves what the server gave.
        self::assertSame(NfoPlanKind::Same, $this->planEpisode(1, new NfoWriteOptions(without: ['themoviedb']))->kind);
    }

    /** A file nothing names is written again where a left out provider's value has to leave it. */
    public function testALeftOutProvidersValueLeavesAFileNothingElseNames(): void
    {
        $this->insert('metadataprovider_titles', ['id' => 7, 'media_title_id' => 1, 'connection_id' => 4, 'service' => 'themoviedb', 'provider_id' => '1437', 'match_kind' => 'source_id', 'episodes_fetched_at' => self::NOW]);
        $this->insert('metadataprovider_entries', ['media_title_id' => 1, 'connection_id' => 4, 'service' => 'themoviedb', 'season_number' => 1, 'episode_number' => 1, 'position' => 1, 'provider_id' => '5', 'name' => 'Their name', 'fetched_at' => self::NOW]);
        $this->insert('metadataprovider_entry_matches', ['media_entry_id' => 21, 'service' => 'themoviedb', 'state' => 'sure', 'provider_id' => '5', 'joined' => 1]);
        $this->merged();
        $this->write($this->planEpisode());
        self::assertStringContainsString('Their name', (string) file_get_contents($this->episodeFile()));

        $plan = $this->planEpisode(1, new NfoWriteOptions(without: ['themoviedb']));
        self::assertSame(['title', 'uniqueid:tmdb'], $plan->differences()['removed']);
        $this->write($plan);
        self::assertStringNotContainsString('Their name', (string) file_get_contents($this->episodeFile()));
        self::assertStringNotContainsString('uniqueid', (string) file_get_contents($this->episodeFile()));
    }

    /** A server that answers for itself, and holds no such value, takes the tag along. */
    public function testATagLeavesWithAServerThatAnswersForItself(): void
    {
        $this->sonarr();
        $this->plex('plex://show/1');
        $this->write($this->planSeries());
        $this->exec('UPDATE mediaserver_titles SET tagline = NULL');

        self::assertSame(['tagline'], $this->planSeries()->differences()['removed']);

        $this->exec('DELETE FROM mediaserver_titles');
        self::assertSame(['tagline'], $this->planSeries()->differences()['kept'], 'A server that is gone says nothing.');
    }

    public function testAnotherPlexThatReadsNoFileStillGivesItsValues(): void
    {
        $this->plex('plex://show/1');
        $this->write($this->planSeries());
        $this->exec("UPDATE mediaserver_titles SET guid = '" . self::NFO_SHOW . "'");
        $this->insert('connections', ['id' => 9, 'config_key' => 'plex-2', 'name' => 'Plex 2', 'type' => 'plex']);
        $this->insert('mediaserver_titles', ['id' => 6, 'media_title_id' => 1, 'connection_id' => 9, 'service' => 'plex', 'remote_library_id' => '1', 'remote_id' => 'p2', 'guid' => 'plex://show/1', 'title' => 'Second Firefly', 'tagline' => 'Second line.']);

        $this->merged();

        self::assertSame(['Second Firefly', 'Second line.'], $this->titleAndTagline());
    }

    public function testAnEpisodesFileMakesItsOwnItemAnEcho(): void
    {
        $this->sonarr();
        foreach ([1, 2] as $number) {
            $this->insert('mediaserver_entries', ['id' => $number, 'media_entry_id' => 20 + $number, 'connection_id' => 2, 'service' => 'plex', 'remote_library_id' => '1', 'remote_id' => 'e' . $number, 'guid' => self::NFO_EPISODE, 'title' => 'Plex ' . $number, 'tvdb_id' => 500 + $number]);
        }
        $this->insert('mediaserver_volumes', ['id' => 1, 'media_volume_id' => 11, 'connection_id' => 2, 'service' => 'plex', 'remote_library_id' => '1', 'remote_id' => 's', 'guid' => 'tv.plex.agents.nfo.series://season/tvdb_78874_1', 'title' => 'Season from Plex']);
        $this->exec('DELETE FROM mediamanager_entries');
        $this->merged();
        self::assertSame(['Plex 1', 'Plex 2'], array_column($this->rows('SELECT name FROM media_entries ORDER BY id'), 'name'), 'Somebody else wrote what Plex reads.');

        $this->write($this->planEpisode());
        $this->exec("UPDATE mediaserver_entries SET title = title || ' again'");
        $this->merged();

        self::assertSame(['Plex 1', 'Plex 2 again'], array_column($this->rows('SELECT name FROM media_entries ORDER BY id'), 'name'));
        self::assertSame([1, 0], array_column($this->rows('SELECT EXISTS (SELECT 1 FROM mediaserver_entry_nfo_echoes e WHERE e.server_row_id = mediaserver_entries.id) AS echoes_nfo FROM mediaserver_entries ORDER BY id'), 'echoes_nfo'));
        self::assertSame('Season from Plex', $this->rows('SELECT name FROM media_volumes')[0]['name']);

        // The series' own file makes the season one too, and each episode without a file of its own.
        $this->write($this->planSeries());
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, file_size, file_mtime, content_hash, state_kind, created_at, updated_at) VALUES (90, '/other/x.nfo', 'episode', 1, 1, x'01', 'read', 'n', 'n')");
        $this->insert('nfo_entries', ['nfo_file_id' => 90, 'position' => 1, 'media_entry_id' => 22]);
        $this->merged();
        self::assertSame([1, 0], array_column($this->rows('SELECT EXISTS (SELECT 1 FROM mediaserver_entry_nfo_echoes e WHERE e.server_row_id = mediaserver_entries.id) AS echoes_nfo FROM mediaserver_entries ORDER BY id'), 'echoes_nfo'), 'Somebody else wrote the second episode\'s file.');
        self::assertSame(1, $this->rows('SELECT EXISTS (SELECT 1 FROM mediaserver_volume_nfo_echoes e WHERE e.server_row_id = mediaserver_volumes.id) AS echoes_nfo FROM mediaserver_volumes')[0]['echoes_nfo']);
        $this->exec('UPDATE nfo_files SET deleted_at = 1 WHERE id = 90');
        $this->merged();
        self::assertSame([1, 1], array_column($this->rows('SELECT EXISTS (SELECT 1 FROM mediaserver_entry_nfo_echoes e WHERE e.server_row_id = mediaserver_entries.id) AS echoes_nfo FROM mediaserver_entries ORDER BY id'), 'echoes_nfo'));
    }

    /** @param int|null $reads what the server's library says of its NFO reader */
    #[DataProvider('jellyfinLibraries')]
    public function testAServerThatSaysNothingEchoesTheFileInALibraryThatReadsIt(string $service, ?int $reads, int $echoes): void
    {
        $this->insert('mediaserver_libraries', ['connection_id' => 3, 'service' => $service, 'remote_library_id' => 'lib', 'last_walked_at' => self::NOW, 'reads_nfo' => $reads]);
        $this->insert('mediaserver_titles', ['id' => 5, 'media_title_id' => 1, 'connection_id' => 3, 'service' => $service, 'remote_library_id' => 'lib', 'remote_id' => 'j', 'title' => 'Its Firefly', 'tagline' => 'Its line.']);
        $this->insert('mediaserver_entries', ['id' => 5, 'media_entry_id' => 21, 'connection_id' => 3, 'service' => $service, 'remote_library_id' => 'lib', 'remote_id' => 'je', 'title' => 'Its Serenity']);
        $this->insert('mediaserver_entries', ['id' => 6, 'media_entry_id' => 22, 'connection_id' => 3, 'service' => $service, 'remote_library_id' => 'lib', 'remote_id' => 'jf', 'title' => 'Its Train Job']);
        $this->merged();
        $this->write($this->planSeries());
        $this->write($this->planEpisode());

        $this->merged();

        self::assertSame($echoes, $this->rows('SELECT EXISTS (SELECT 1 FROM mediaserver_title_nfo_echoes e WHERE e.server_row_id = mediaserver_titles.id) AS echoes_nfo FROM mediaserver_titles')[0]['echoes_nfo']);
        self::assertSame([$echoes, 0], array_column($this->rows('SELECT EXISTS (SELECT 1 FROM mediaserver_entry_nfo_echoes e WHERE e.server_row_id = mediaserver_entries.id) AS echoes_nfo FROM mediaserver_entries ORDER BY id'), 'echoes_nfo'), 'An episode with no file of its own takes nothing from the series\'.');
    }

    /** @return \Iterator<string, array{string, int|null, int}> */
    public static function jellyfinLibraries(): \Iterator
    {
        yield 'Jellyfin reads' => ['jellyfin', 1, 1];
        yield 'Jellyfin does not' => ['jellyfin', 0, 0];
        yield 'Jellyfin did not say' => ['jellyfin', null, 1];
        yield 'Emby reads' => ['emby', 1, 1];
        yield 'Emby does not' => ['emby', 0, 0];
    }

    public function testAFileSomebodyChangedIsNoEchoAndAGoneOneStillIs(): void
    {
        $this->plex(self::NFO_SHOW);
        $this->write($this->planSeries());
        $this->merged();
        self::assertSame(1, $this->rows('SELECT EXISTS (SELECT 1 FROM mediaserver_title_nfo_echoes e WHERE e.server_row_id = mediaserver_titles.id) AS echoes_nfo FROM mediaserver_titles')[0]['echoes_nfo']);

        file_put_contents($this->seriesFile(), '<tvshow><title>Mine</title></tvshow>');
        $this->write($this->planSeries());
        $this->merged();
        self::assertSame(0, $this->rows('SELECT EXISTS (SELECT 1 FROM mediaserver_title_nfo_echoes e WHERE e.server_row_id = mediaserver_titles.id) AS echoes_nfo FROM mediaserver_titles')[0]['echoes_nfo'], 'Plex reads what a person wrote.');

        $this->write($this->planSeries(new NfoWriteOptions(replacesOthers: true)));
        $this->exec("UPDATE nfo_files SET deleted_at = 'n', content_hash = NULL");
        $this->merged();
        self::assertSame(1, $this->rows('SELECT EXISTS (SELECT 1 FROM mediaserver_title_nfo_echoes e WHERE e.server_row_id = mediaserver_titles.id) AS echoes_nfo FROM mediaserver_titles')[0]['echoes_nfo'], 'Plex keeps what it read of a file that is gone.');
    }

    public function testAnEchoAnchorsNoProviderAndProvesNoEpisode(): void
    {
        $this->plex(self::NFO_SHOW);
        $this->exec('UPDATE mediaserver_titles SET tvdb_id = 78874');
        $this->insert('mediaserver_entries', ['id' => 1, 'media_entry_id' => 21, 'connection_id' => 2, 'service' => 'plex', 'remote_library_id' => '1', 'remote_id' => 'e', 'guid' => self::NFO_EPISODE, 'title' => 'Plex', 'tvdb_id' => 501]);
        $ids = new MetadataProviderSourceIdRepository($this->main, $this->logger, $this->factory);
        $map = new EpisodeMapRepository($this->main, $this->logger, $this->factory);
        self::assertSame(['plex' => ['tvdb' => '78874']], self::value($ids->sourcesFor([1], ['plex']))[1]->idsBySource);
        self::assertNotSame([], self::value($map->serverIds(1)));

        $this->write($this->planSeries());
        $this->write($this->planEpisode());
        $this->merged();

        self::assertSame([], self::value($ids->sourcesFor([1], ['plex']))[1]->idsBySource);
        self::assertSame([], array_filter(self::value($map->serverIds(1))));
    }

    /** A cast Plex reads back from the file is not written again, and a provider's takes its place. */
    public function testACastReadBackStaysInTheFileUntilAProviderHasOne(): void
    {
        $this->sonarr();
        $this->plex('plex://show/1');
        $this->insert('people', ['id' => 1, 'name' => 'Nathan Fillion']);
        $this->insert('media_title_people', ['media_title_id' => 1, 'person_id' => 1, 'role_kind' => 'actor', 'character_name' => 'Mal']);
        $this->write($this->planSeries());
        $this->exec("UPDATE mediaserver_titles SET guid = '" . self::NFO_SHOW . "'");
        $this->merged();
        $plan = $this->planSeries();
        self::assertSame(['actor', 'tagline'], array_values(array_intersect(['actor', 'tagline'], $plan->differences()['kept'])));
        self::assertSame(NfoPlanKind::Same, $plan->kind);

        $people = new PeopleRepository($this->main, $this->factory, $this->logger);
        self::assertSame([], self::value($people->titleIdsWithOtherCredits([1])), 'A provider may answer for the cast.');
        self::value($people->replaceProviderTitlePeople(1, 4, [], self::NOW));
        self::assertCount(1, $this->rows('SELECT * FROM media_title_people'), 'A provider that names nobody takes no cast away.');
        self::value($people->replaceProviderTitlePeople(1, 4, [['name' => 'Gina Torres', 'role_kind' => 'actor', 'character_name' => 'Zoe', 'provider_person_id' => '1', 'provider_photo_path' => '']], self::NOW));

        $plan = $this->planSeries();
        self::assertSame(['actor'], $plan->differences()['changed']);
        self::assertStringContainsString('Gina Torres', $plan->bytes);
        self::assertStringNotContainsString('Nathan Fillion', $plan->bytes);
    }

    private function plex(string $guid): void
    {
        $this->insert('mediaserver_titles', ['id' => 5, 'media_title_id' => 1, 'connection_id' => 2, 'service' => 'plex', 'remote_library_id' => '1', 'remote_id' => 'p', 'guid' => $guid, 'title' => 'Plex Firefly', 'tagline' => 'Out here.']);
    }

    /** @return array{mixed, mixed} */
    private function titleAndTagline(): array
    {
        $row = $this->rows('SELECT mt.title, d.tagline FROM media_titles mt LEFT JOIN media_title_details d ON d.media_title_id = mt.id WHERE mt.id = 1')[0];

        return [$row['title'], $row['tagline']];
    }

    private function explained(): MergeExplanation
    {
        $explained = self::value($this->merge()->explain(1));
        self::assertInstanceOf(MergeExplanation::class, $explained);

        return $explained;
    }

    /** Everything Plex gives of a series, its season, and an episode, with no other source. */
    private function plexAlone(): void
    {
        $this->insert('mediaserver_titles', [
            'id' => 1, 'media_title_id' => 1, 'connection_id' => 2, 'service' => 'plex', 'remote_library_id' => '1', 'remote_id' => 't', 'guid' => 'plex://show/1',
            'title' => 'Plex Firefly', 'originally_available_at' => '2002-09-20', 'year' => 2002, 'content_rating' => 'TV-14', 'genres_json' => '["Western","Drama"]', 'studio' => 'FOX',
            'rating_imdb' => 9.1, 'rating_tmdb' => 8.3, 'rating_rt_critic' => 77, 'rating_rt_audience' => 96, 'tvdb_id' => 78874, 'tmdb_id' => 1437,
            'summary_id' => $this->summary('A crew takes any job.'), 'tagline' => 'Out here.', 'original_title' => 'Firefly Original',
        ]);
        $this->insert('mediaserver_volumes', ['id' => 1, 'media_volume_id' => 11, 'connection_id' => 2, 'service' => 'plex', 'remote_library_id' => '1', 'remote_id' => 's', 'guid' => 'plex://season/1', 'title' => 'The First', 'summary_id' => $this->summary('All of it.')]);
        $this->insert('mediaserver_entries', ['id' => 1, 'media_entry_id' => 21, 'connection_id' => 2, 'service' => 'plex', 'remote_library_id' => '1', 'remote_id' => 'e', 'guid' => 'plex://episode/1', 'title' => 'Plex Serenity', 'originally_available_at' => '2002-12-20', 'summary_id' => $this->summary('They leave.')]);
    }

    private function writeAll(): void
    {
        $this->write($this->planSeries());
        $this->write($this->planEpisode());
    }

    private function plexReadsTheFiles(): void
    {
        $this->exec("UPDATE mediaserver_titles SET guid = '" . self::NFO_SHOW . "'");
        $this->exec("UPDATE mediaserver_volumes SET guid = 'tv.plex.agents.nfo.series://season/tvdb_78874_1'");
        $this->exec("UPDATE mediaserver_entries SET guid = '" . self::NFO_EPISODE . "'");
    }

    /** @return array{title: array<string, mixed>, volume: array<string, mixed>, entry: array<string, mixed>, ids: list<mixed>} what the table shows of the series, its season, and its episode */
    private function table(): array
    {
        $ids = $this->rows('SELECT tvdb_id, tmdb_id FROM media_titles WHERE id = 1')[0];

        return [
            'title'  => $this->rows('SELECT t.title, t.release_year, d.* FROM media_titles t JOIN media_title_details d ON d.media_title_id = t.id WHERE t.id = 1')[0],
            'volume' => $this->rows('SELECT name, summary_id FROM media_volumes WHERE id = 11')[0],
            'entry'  => $this->rows('SELECT name, release_date, duration, summary_id FROM media_entries WHERE id = 21')[0],
            'ids'    => array_values($ids),
        ];
    }
}
