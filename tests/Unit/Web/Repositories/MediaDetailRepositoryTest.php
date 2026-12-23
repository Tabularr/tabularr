<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Web\Repositories\MediaDetailRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\SeedsMediaTableRows;

/**
 * The reads of {@see MediaDetailRepository}: the file detail panel and the title lookups.
 *
 * These queries are the ones a hand-written fixture table cannot stand in for. They join
 * `media_files` to `media_items` to `media_titles` to `mediamanager_titles` and every media-server
 * satellite, and the mapping they return is 60-odd keys wide with per-key casts. So the
 * database here is built by the real {@see CurrentSchema}, and every assertion is about a
 * value that traveled through the actual SQL.
 *
 * Sibling files cover the other classes the media table reads through:
 * `MediaDetailRepositoryPathScopeTest` the folder-existence probes, `FileHistoryRepositoryTest`
 * the lineage walk, `MediaTableRepositoryLoadTest` the table loads, and
 * `MediaRowEnrichmentRepositoryTest` the multi-track batches.
 */
final class MediaDetailRepositoryTest extends TestCase
{
    use SeedsMediaTableRows;

    private SqliteConnection $db;
    private MediaDetailRepository $repository;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));

        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);

        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();

        $this->repository = new MediaDetailRepository(new \App\Core\Utils\SystemMonotonicClock(), $mainDatabase, $logger, new SqliteRunnerFactory());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTitleAndFileDetailsCountOnlyTheActors(): void
    {
        $this->seedTitle(1, 'Movie', '/movies/Movie');
        $this->seedFile(100, 1, '/movies/Movie/movie.mkv');
        self::assertSame(0, $this->successArray($this->repository->fetchTitleById(1))['cast_count']);
        self::assertSame(0, $this->successArray($this->repository->fetchDetailByMediaFileId(100))['cast_count']);
        self::assertTrue($this->db->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES (1, 'Person', '2026-10-03 00:00:00', '2026-10-03 00:00:00')"));
        self::assertTrue($this->db->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at) VALUES (1, 1, 'director', '2026-10-03 00:00:00', '2026-10-03 00:00:00')"));
        self::assertSame(0, $this->successArray($this->repository->fetchTitleById(1))['cast_count']);
        self::assertTrue($this->db->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at) VALUES (1, 1, 'actor', '2026-10-03 00:00:00', '2026-10-03 00:00:00')"));
        self::assertSame(1, $this->successArray($this->repository->fetchTitleById(1))['cast_count']);
        self::assertSame(1, $this->successArray($this->repository->fetchDetailByMediaFileId(100))['cast_count']);
    }

    /**
     * The media panel counts the cast of the title's main provider: the source a person chose to
     * go first for the title, then the provider Metadata Priority ranks first, then the lower
     * connection of that provider. Each step changes which connection's cast is counted, so a
     * read that picked another connection counts another number of actors. SQLite 3.50 and
     * earlier refused the read that picked the connection, and the panel said "Failed to load media panel."
     */
    public function testTheMediaPanelCountsTheCastOfTheTitlesMainProvider(): void
    {
        $now = '2026-12-12 00:00:00';
        $this->seedTitle(1, 'Movie', '/movies/Movie');
        $this->seedFile(100, 1, '/movies/Movie/movie.mkv');
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type, enabled) VALUES (2, 'tvdb', 'TheTVDB', 'thetvdb', 1), (5, 'tmdb-a', 'TMDB A', 'themoviedb', 1), (9, 'tmdb-b', 'TMDB B', 'themoviedb', 1)"));
        self::assertTrue($this->db->exec("DELETE FROM app_settings WHERE setting_key = 'metadata.source_precedence'"));
        self::assertTrue($this->db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('metadata.source_precedence', '[\"themoviedb\",\"thetvdb\"]')"));
        $person = 0;
        foreach ([2 => 2, 5 => 1, 9 => 3] as $connection => $actors) {
            for ($n = 0; $n < $actors; $n++) {
                $person++;
                self::assertTrue($this->db->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES ({$person}, 'Person {$person}', '{$now}', '{$now}')"));
                self::assertTrue($this->db->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at, provider_connection_id) VALUES (1, {$person}, 'actor', '{$now}', '{$now}', {$connection})"));
            }
        }
        $castCount = fn(): mixed => $this->successArray($this->repository->fetchDetailByMediaFileId(100))['cast_count'];

        self::assertSame(1, $castCount(), 'Metadata Priority ranks TMDB first, and the lower TMDB connection, 5, is the main provider.');
        self::assertTrue($this->db->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, chosen_at) VALUES (1, 'thetvdb', '{$now}')"));
        self::assertSame(2, $castCount(), 'The source chosen to go first for the title outranks Metadata Priority.');
        self::assertTrue($this->db->exec('DELETE FROM media_title_metadata_choices'));
        self::assertTrue($this->db->exec('UPDATE connections SET enabled = 0 WHERE id = 5'));
        self::assertSame(3, $castCount(), 'With TMDB connection 5 off, TMDB connection 9 is the main provider.');
    }

    // fetchDetailByMediaFileId

    public function testTheDetailPanelReportsAMissingFileRatherThanAnEmptyRow(): void
    {
        $result = $this->repository->fetchDetailByMediaFileId(4242);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('4242', $result->getMessage());
    }

    public function testTheDetailPanelCarriesTheFileItsContainerAndItsResolution(): void
    {
        $this->seedTitle(1, 'The Feature', '/media/movies/The Feature (1999)');
        $this->seedFile(100, 1, '/media/movies/The Feature (1999)/feature.mkv');
        $this->seedGeneral(100, format: 'Matroska', duration: 7200.5);
        $this->seedVideo(100, codecId: 'V_MPEGH/ISO/HEVC', width: 3840, height: 2160);

        $detail = $this->successArray($this->repository->fetchDetailByMediaFileId(100));

        self::assertSame(100, $detail['id']);
        self::assertSame('feature.mkv', $detail['filename']);
        self::assertSame('/media/movies/The Feature (1999)/feature.mkv', $detail['file_path']);
        self::assertSame('/media/movies/The Feature (1999)', $detail['folder_path']);
        self::assertSame('mkv', $detail['file_extension']);
        self::assertSame('Matroska', $detail['container']);
        self::assertSame('V_MPEGH/ISO/HEVC', $detail['video_codec']);
        self::assertSame('3840x2160', $detail['resolution']);
        self::assertSame(7200.5, $detail['duration']);
        self::assertSame('The Feature', $detail['title']);
        self::assertSame(1, $detail['media_title_id']);
    }

    /**
     * The file's Added is File Added: a media server's date when one holds the file, then its
     * modified time, and nothing for a placeholder before 1990. Never the app's `created_at`,
     * which dates the database rather than the library.
     */
    public function testTheFileIsDatedByItsServerThenItsModifiedTime(): void
    {
        $this->seedTitle(1, 'The Feature', '/media/movies/The Feature (1999)');
        $this->seedFile(100, 1, '/media/movies/The Feature (1999)/feature.mkv');

        self::assertNull($this->successArray($this->repository->fetchDetailByMediaFileId(100))['added_at']);

        self::assertTrue($this->db->exec('UPDATE media_files SET file_mtime = 1700000000 WHERE id = 100'));
        self::assertSame(1700000000, $this->successArray($this->repository->fetchDetailByMediaFileId(100))['added_at']);

        $this->insert('media_file_server_added_dates', ['media_file_id' => 100, 'added_at' => 1600000000]);
        self::assertSame(1600000000, $this->successArray($this->repository->fetchDetailByMediaFileId(100))['added_at']);
    }

    /** The title and its episode show the summaries the merge picked, before any source's own. */
    public function testTheMergedSummariesAreTheOnesShown(): void
    {
        $now = '2026-11-24 00:00:00';
        $this->insert('shared_strings', ['id' => 900, 'kind' => 2, 'hash' => 1, 'value' => 'The merged title.']);
        $this->insert('shared_strings', ['id' => 901, 'kind' => 2, 'hash' => 2, 'value' => 'The merged episode.']);
        $this->insert('shared_strings', ['id' => 902, 'kind' => 2, 'hash' => 3, 'value' => 'The server episode.']);
        $this->seedTitle(1, 'The Show', '/media/shows/The Show', ['summary_id' => 900]);
        $this->seedFile(100, 1, '/media/shows/The Show/S01E01.mkv');
        $this->insert('connections', ['id' => 1, 'config_key' => 'plex-1', 'name' => 'Plex', 'type' => 'plex']);
        $this->insert('media_volumes', ['id' => 10, 'media_title_id' => 1, 'number' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('media_entries', ['id' => 20, 'media_volume_id' => 10, 'media_title_id' => 1, 'number' => 1, 'summary_id' => 901, 'created_at' => $now, 'updated_at' => $now]);
        $itemId = (int) $this->db->querySingle('SELECT media_item_id FROM media_files WHERE id = 100');
        $this->insert('media_entry_items', ['media_entry_id' => 20, 'media_item_id' => $itemId, 'media_title_id' => 1, 'position' => 1, 'created_at' => $now]);
        $this->insert('mediaserver_entries', ['media_entry_id' => 20, 'connection_id' => 1, 'service' => 'plex', 'remote_id' => '8', 'summary_id' => 902, 'created_at' => $now, 'updated_at' => $now]);

        $detail = $this->successArray($this->repository->fetchDetailByMediaFileId(100));
        self::assertSame('The merged title.', $detail['summary']);
        self::assertIsArray($detail['entries']);
        self::assertIsArray($detail['entries'][0]);
        self::assertSame('The merged episode.', $detail['entries'][0]['summary']);
        self::assertSame('The merged title.', $this->successArray($this->repository->fetchTitleById(1))['summary']);

        $this->db->exec('UPDATE media_entries SET summary_id = NULL');
        $entries = $this->successArray($this->repository->fetchDetailByMediaFileId(100))['entries'];
        self::assertIsArray($entries);
        self::assertIsArray($entries[0]);
        self::assertSame('The server episode.', $entries[0]['summary'], 'Until a merge has filled it.');
    }

    /** The band's Metadata line reads the sources the merge stored, which both the title's and a file's details carry. */
    public function testBothDetailsCarryTheSourcesOfTheTitlesDetails(): void
    {
        $this->seedTitle(1, 'The Movie', '/media/movies/The Movie', ['metadata_sources_json' => '{"radarr":14,"themoviedb":6}']);
        $this->seedFile(100, 1, '/media/movies/The Movie/The Movie.mkv');

        self::assertSame('{"radarr":14,"themoviedb":6}', $this->successArray($this->repository->fetchTitleById(1))['metadata_sources_json']);
        self::assertSame('{"radarr":14,"themoviedb":6}', $this->successArray($this->repository->fetchDetailByMediaFileId(100))['metadata_sources_json']);
    }

    /** Each episode of the file carries the ids each server sends for it, from the row the media table shows. */
    public function testEachEpisodeCarriesTheIdsItsMediaServersSend(): void
    {
        $this->seedTitle(1, 'The Show', '/media/shows/The Show');
        $this->seedFile(100, 1, '/media/shows/The Show/S01E01.mkv');
        $now = '2026-11-23 00:00:00';
        foreach ([[1, 'plex-1', 'plex'], [2, 'emby-2', 'emby']] as [$id, $key, $type]) {
            $this->insert('connections', ['id' => $id, 'config_key' => $key, 'name' => $key, 'type' => $type]);
        }
        $this->insert('media_volumes', ['id' => 10, 'media_title_id' => 1, 'number' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('media_entries', ['id' => 20, 'media_volume_id' => 10, 'media_title_id' => 1, 'number' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $itemId = (int) $this->db->querySingle('SELECT media_item_id FROM media_files WHERE id = 100');
        $this->insert('media_entry_items', ['media_entry_id' => 20, 'media_item_id' => $itemId, 'media_title_id' => 1, 'position' => 1, 'created_at' => $now]);
        foreach ([[1, 'plex', '8', 101, 202, 'tt303'], [1, 'plex', '9', 111, 212, 'tt313'], [2, 'emby', 'e', null, 222, null]] as [$connection, $service, $remote, $tmdb, $tvdb, $imdb]) {
            $this->insert('mediaserver_entries', ['media_entry_id' => 20, 'connection_id' => $connection, 'service' => $service, 'remote_id' => $remote, 'tmdb_id' => $tmdb, 'tvdb_id' => $tvdb, 'imdb_id' => $imdb, 'created_at' => $now, 'updated_at' => $now]);
        }

        $entries = $this->successArray($this->repository->fetchDetailByMediaFileId(100))['entries'];

        self::assertIsArray($entries);
        self::assertCount(1, $entries);
        self::assertIsArray($entries[0]);
        self::assertSame([
            'plex'     => ['tvdb_id' => 202, 'tmdb_id' => 101, 'imdb_id' => 'tt303'],
            'jellyfin' => ['tvdb_id' => null, 'tmdb_id' => null, 'imdb_id' => ''],
            'emby'     => ['tvdb_id' => 222, 'tmdb_id' => null, 'imdb_id' => ''],
        ], $entries[0]['server_ids']);
    }

    /**
     * Every one of these is a dash rather than an empty string, because the detail panel
     * prints the value straight into a definition list. A blank there reads as a rendering
     * fault rather than as "this file has never been probed".
     */
    /**
     * The codec column reads `codec_id` first and falls back to `format`. Some containers
     * record only one of the two, so a file probed by the same mediainfo build can arrive
     * with either. Dropping the fallback showed a dash for files that plainly have a codec.
     */
    public function testTheVideoCodecFallsBackToTheFormatWhenThereIsNoCodecId(): void
    {
        $this->seedTitle(1, 'The Feature', '/media/movies/The Feature (1999)');
        $this->seedFile(100, 1, '/media/movies/The Feature (1999)/feature.mkv');
        $this->insert('mediainfo_video_tracks', [
            'media_file_id' => 100,
            'stream_order' => 0,
            'format' => 'AVC',
        ]);

        self::assertSame(
            'AVC',
            $this->successArray($this->repository->fetchDetailByMediaFileId(100))['video_codec'],
        );
    }

    public function testAnUnprobedFileReportsDashesInsteadOfBlanks(): void
    {
        $this->seedTitle(1, 'The Feature', '/media/movies/The Feature (1999)');
        $this->seedFile(100, 1, '/media/movies/The Feature (1999)/feature.mkv');

        $detail = $this->successArray($this->repository->fetchDetailByMediaFileId(100));

        self::assertSame('-', $detail['container']);
        self::assertSame('-', $detail['video_codec']);
        self::assertSame('-', $detail['resolution']);
        self::assertSame(0.0, $detail['duration']);
    }

    /**
     * A file whose title row has no title falls back to the filename. Left blank, the
     * detail header of a file the scanner has seen but Servarr has not identified was an
     * empty bar.
     */
    public function testAFileWithNoTitleTextFallsBackToItsFilename(): void
    {
        $this->seedTitle(1, '', '/media/movies/Unknown');
        $this->seedFile(100, 1, '/media/movies/Unknown/mystery.mkv');

        self::assertSame(
            'mystery.mkv',
            $this->successArray($this->repository->fetchDetailByMediaFileId(100))['title'],
        );
    }

    public function testTheDetailPanelCarriesTheMediaManagerChipPayload(): void
    {
        $this->seedTitle(1, 'The Feature', '/media/movies/The Feature (1999)');
        $this->seedFile(100, 1, '/media/movies/The Feature (1999)/feature.mkv');
        $this->seedConnection(3, 'Radarr HD', 'Radarr');
        $this->seedServarrTitle(1, connectionId: 3, extra: [
            'title' => 'The Feature',
            'title_sort' => 'Feature, The',
            'monitored' => 1,
            'quality_profile' => 'HD-1080p',
            'rating_imdb' => 7.4,
            'rating_metacritic' => 68,
        ]);

        $servarr = $this->nested(
            $this->successArray($this->repository->fetchDetailByMediaFileId(100)),
            'media_manager_details',
        );

        self::assertSame('Radarr HD', $servarr['connection_name']);
        self::assertSame('radarr', $servarr['type'], 'The type is lower-cased for the chip icon.');
        self::assertSame('The Feature', $servarr['title']);
        self::assertSame('Feature, The', $servarr['sort_title']);
        self::assertTrue($servarr['monitored']);
        self::assertSame('HD-1080p', $servarr['quality_profile']);
        self::assertSame(7.4, $servarr['rating_imdb']);
        self::assertSame(68, $servarr['rating_metacritic']);
    }

    /**
     * `monitored` is a tri-state: on, off, and "no Servarr row at all". Collapsed to a
     * boolean, an unlinked title reads as explicitly unmonitored and the chip offers to
     * turn monitoring on for something Servarr has never heard of.
     */
    public function testMonitoredStaysNullWhenNoServarrRowExists(): void
    {
        $this->seedTitle(1, 'The Feature', '/media/movies/The Feature (1999)');
        $this->seedFile(100, 1, '/media/movies/The Feature (1999)/feature.mkv');

        $servarr = $this->nested(
            $this->successArray($this->repository->fetchDetailByMediaFileId(100)),
            'media_manager_details',
        );

        self::assertNull($servarr['monitored']);
        self::assertNull($servarr['title_id']);
        self::assertSame('', $servarr['connection_name']);
    }

    public function testAnExplicitlyUnmonitoredTitleIsFalseRatherThanNull(): void
    {
        $this->seedTitle(1, 'The Feature', '/media/movies/The Feature (1999)');
        $this->seedFile(100, 1, '/media/movies/The Feature (1999)/feature.mkv');
        $this->seedConnection(3, 'Radarr HD', 'radarr');
        $this->seedServarrTitle(1, connectionId: 3, extra: ['monitored' => 0]);

        self::assertFalse($this->nested(
            $this->successArray($this->repository->fetchDetailByMediaFileId(100)),
            'media_manager_details',
        )['monitored']);
    }

    public function testTheDetailPanelCarriesTheMusicTagsAndTheirMusicbrainzIds(): void
    {
        $this->seedTitle(1, 'Album One', '/media/music/Artist/Album One', extra: [
            'musicbrainz_artist_id' => 'mb-artist',
            'musicbrainz_release_group_id' => 'mb-rg',
            'musicbrainz_release_id' => 'mb-release',
        ]);
        $this->seedFile(100, 1, '/media/music/Artist/Album One/01 Track.flac');
        $this->seedMusic(100, [
            'album' => 'Album One',
            'album_performer' => 'The Artist',
            'track_title' => 'Opening',
            'track_position' => 1,
            'track_position_total' => 12,
            'part_position' => 1,
            'label' => 'Some Label',
            'genre' => 'Jazz',
            'musicbrainz_recording_id' => 'mb-recording',
            'musicbrainz_work_id' => 'mb-work',
        ]);

        $detail = $this->successArray($this->repository->fetchDetailByMediaFileId(100));

        self::assertSame('Album One', $detail['album']);
        self::assertSame('The Artist', $detail['album_performer']);
        self::assertSame('Opening', $detail['track_title']);
        self::assertSame(1, $detail['track_position']);
        self::assertSame(12, $detail['track_total']);
        self::assertSame('Some Label', $detail['music_label']);
        self::assertSame('Jazz', $detail['music_genre']);
        self::assertSame([
            'artist' => 'mb-artist',
            'release_group' => 'mb-rg',
            'release' => 'mb-release',
            'recording' => 'mb-recording',
            'work' => 'mb-work',
        ], $detail['musicbrainz_ids']);
    }

    /**
     * The detail query answers `media_type` from the item's own episode linkage. 'episode'
     * when the item is a member of an entry, 'unknown' when it is a plain item, and 'other'
     * when the file has no item at all. The title-grain lookups deliberately do NOT do this
     * (they return the placeholder and let MediaRowEnricher resolve it from the library
     * config), so the two must not be assumed to agree.
     */
    public function testTheDetailMediaTypeComesFromTheItemsEpisodeLinkage(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(100, 1, '/media/tv/The Show/S01E01.mkv');
        $this->seedFile(101, 1, '/media/tv/The Show/S01E02.mkv');
        $this->linkEpisode(10);

        self::assertSame(
            'episode',
            $this->successArray($this->repository->fetchDetailByMediaFileId(100))['media_type'],
        );

        // fetchTitleById is the placeholder side of the same pair.
        self::assertSame('unknown', $this->successArray($this->repository->fetchTitleById(1))['media_type']);
    }

    // fetchTitleById

    public function testAZeroTitleIdIsRefusedBeforeAnyQueryRuns(): void
    {
        $result = $this->repository->fetchTitleById(0);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('title_id must be > 0', $result->getMessage());
    }

    public function testAnUnknownTitleIdIsReportedAsNotFound(): void
    {
        self::assertTrue($this->repository->fetchTitleById(4242)->isFailure());
    }

    public function testATitleCarriesItsIdentifiersAndItsLiveFileCount(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show', extra: [
            'release_year' => 2019,
            'status' => 'continuing',
            'tvdb_id' => 12345,
            'tmdb_id' => 999,
            'imdb_id' => 'tt0000001',
            'original_language' => 'en',
            'kind' => 'series',
            'duration' => 1800.0,
        ]);
        $this->seedFile(100, 1, '/media/tv/The Show/S01E01.mkv');
        $this->seedFile(101, 1, '/media/tv/The Show/S01E02.mkv');
        $this->seedFile(102, 1, '/media/tv/The Show/S01E03.mkv', deletedAt: '2026-08-01 00:00:00');

        $title = $this->successArray($this->repository->fetchTitleById(1));

        self::assertSame(1, $title['id']);
        self::assertSame('The Show', $title['title']);
        self::assertSame('/media/tv/The Show', $title['title_path']);
        self::assertSame('/media/tv/The Show', $title['folder_path']);
        self::assertSame('', $title['file_path'], 'A title is a folder, so it has no file path.');
        self::assertSame(2, $title['file_count'], 'A soft-deleted file is not a live file.');
        self::assertSame('2019', $title['release_year']);
        self::assertSame('continuing', $title['status']);
        self::assertSame('12345', $title['tvdb_id']);
        self::assertSame('999', $title['tmdb_id']);
        self::assertSame('tt0000001', $title['imdb_id']);
        self::assertSame('en', $title['original_language']);
        self::assertSame('series', $title['kind']);
        self::assertSame(1800.0, $title['duration']);
    }

    public function testATitleShowsTheIdItsProviderRowStandsOnOnceTheManagersIdsConfirmIt(): void
    {
        $now = '2026-11-21 00:00:00';
        $this->seedTitle(1, 'My Treasure', '/media/tv/My Treasure', extra: ['tvdb_id' => 274308, 'tmdb_id' => 12549, 'kind' => 'series']);
        $this->seedTitle(2, 'Other Show', '/media/tv/Other Show', extra: ['tvdb_id' => 300000, 'tmdb_id' => 40000, 'kind' => 'series']);
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr'), (3, 'tmdb-3', 'TMDB', 'themoviedb')"));
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, tvdb_id, tmdb_id, created_at, updated_at) VALUES (1, 1, 'sonarr', 274308, 12549, '{$now}', '{$now}'), (2, 1, 'sonarr', 300000, 40000, '{$now}', '{$now}')"));
        self::assertTrue($this->db->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, match_source, tmdb_id, tvdb_id, fetched_at, created_at, updated_at)
            VALUES (1, 3, 'themoviedb', '125493', 'source_id', 'plex', 125493, 274308, '{$now}', '{$now}', '{$now}'),
                   (2, 3, 'themoviedb', '41000', 'source_id', 'plex', 41000, 999, '{$now}', '{$now}', '{$now}')"));

        $confirmed = $this->successArray($this->repository->fetchTitleById(1));
        $contradicted = $this->successArray($this->repository->fetchTitleById(2));

        self::assertSame('125493', $confirmed['tmdb_id'], 'Sonarr\'s TheTVDB id confirms the record the provider stands on.');
        self::assertSame('274308', $confirmed['tvdb_id']);
        self::assertSame('40000', $contradicted['tmdb_id'], 'A record the manager does not confirm leaves the manager\'s id.');
        self::assertSame(12549, $this->db->querySingle('SELECT tmdb_id FROM media_titles WHERE id = 1'), 'The stored column keeps the manager\'s id.');
    }

    /**
     * The Sources tab and the overview of each provider show the row the merge reads, of the lowest
     * connection that is on, so a lower TMDB connection that is off does not show its text over the
     * newer one. A provider whose every connection is off still shows its lowest row there.
     */
    public function testEachProvidersDetailsComeFromItsLowestConnectionThatIsOn(): void
    {
        $now = '2026-11-30 00:00:00';
        $this->seedTitle(1, 'My Treasure', '/media/tv/My Treasure', extra: ['kind' => 'series']);
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type, enabled) VALUES (3, 'tmdb-old', 'TMDB Old', 'themoviedb', 0), (5, 'tmdb-new', 'TMDB New', 'themoviedb', 1), (7, 'tvdb-off', 'TheTVDB Off', 'thetvdb', 0)"));
        self::assertTrue($this->db->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, match_source, title, fetched_at, created_at, updated_at)
            VALUES (1, 3, 'themoviedb', '1', 'source_id', 'plex', 'Old Text', '{$now}', '{$now}', '{$now}'),
                   (1, 5, 'themoviedb', '1', 'source_id', 'plex', 'New Text', '{$now}', '{$now}', '{$now}'),
                   (1, 7, 'thetvdb', '2', 'source_id', 'plex', 'Off Text', '{$now}', '{$now}', '{$now}')"));

        $details = $this->repository->fetchMetadataProviderDetails(1);

        self::assertTrue($details->isSuccess(), $details->getMessage());
        $shown = [];
        foreach ($details->getValue() as $row) {
            self::assertIsArray($row);
            $shown[\App\Core\Utils\RowCast::string($row['service'] ?? null)] = [\App\Core\Utils\RowCast::int($row['connection_id'] ?? null), $row['title'] ?? null];
        }
        self::assertSame([5, 'New Text'], $shown['themoviedb'], 'The newer TMDB connection that is on shows, not the lower one that is off.');
        self::assertSame([7, 'Off Text'], $shown['thetvdb'], 'A provider whose every connection is off still shows its lowest row.');
    }

    /**
     * The numeric identifiers are strings on the way out because the detail panel builds
     * external links from them, and a title with no tvdb id has to produce no link rather
     * than a link to "0".
     */
    public function testMissingIdentifiersComeBackEmptyRatherThanZero(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');

        $title = $this->successArray($this->repository->fetchTitleById(1));

        self::assertSame('', $title['tvdb_id']);
        self::assertSame('', $title['tmdb_id']);
        self::assertSame('', $title['release_year']);
        self::assertNull($title['duration']);
        self::assertNull($title['servarr_title_id']);
        self::assertNull($title['connection_id']);
    }

    /**
     * The album's disc count is the number of distinct part positions across its LIVE
     * files. Counting the soft-deleted ones turned a 1-disc album into a 2-disc one after
     * a re-rip replaced its files.
     */
    public function testTheDiscCountIgnoresSoftDeletedTracks(): void
    {
        $this->seedTitle(1, 'Album One', '/media/music/Artist/Album One');
        $this->seedFile(100, 1, '/media/music/Artist/Album One/d1t1.flac');
        $this->seedFile(101, 1, '/media/music/Artist/Album One/d2t1.flac');
        $this->seedFile(102, 1, '/media/music/Artist/Album One/d3t1.flac', deletedAt: '2026-08-01 00:00:00');
        $this->seedMusic(100, ['part_position' => 1]);
        $this->seedMusic(101, ['part_position' => 2]);
        $this->seedMusic(102, ['part_position' => 3]);

        self::assertSame(2, $this->successArray($this->repository->fetchTitleById(1))['disc_total']);
    }

    public function testSeriesCountsDistinctEpisodesAndSeasonsWithLiveFiles(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show', ['kind' => 'series']);
        $this->seedFile(100, 1, '/media/tv/The Show/S01E01-E02.mkv');
        $this->insert('media_files', ['id' => 102, 'media_item_id' => 10, 'file_path' => '/media/tv/The Show/S01E01-E02.mp4', 'filename' => 'S01E01-E02.mp4', 'file_extension' => 'mp4', 'file_size' => 1024, 'file_mtime' => 1, 'created_at' => '2026-08-31 00:00:00']);
        $this->insert('media_items', ['id' => 11, 'media_title_id' => 1, 'kind' => 'media', 'created_at' => '2026-08-31 00:00:00', 'updated_at' => '2026-08-31 00:00:00']);
        $this->insert('media_files', ['id' => 101, 'media_item_id' => 11, 'file_path' => '/media/tv/The Show/S02E01.mkv', 'filename' => 'S02E01.mkv', 'file_extension' => 'mkv', 'file_size' => 1024, 'file_mtime' => 1, 'created_at' => '2026-08-31 00:00:00', 'deleted_at' => '2026-09-01 00:00:00']);
        foreach ([1, 2] as $season) {
            $this->insert('media_volumes', ['id' => $season, 'media_title_id' => 1, 'number' => $season, 'created_at' => '2026-08-31 00:00:00', 'updated_at' => '2026-08-31 00:00:00']);
        }
        foreach ([[1, 1, 1, 10, 1], [2, 1, 2, 10, 2], [3, 2, 1, 11, 1]] as [$id, $volume, $number, $item, $position]) {
            $this->insert('media_entries', ['id' => $id, 'media_volume_id' => $volume, 'media_title_id' => 1, 'number' => $number, 'created_at' => '2026-08-31 00:00:00', 'updated_at' => '2026-08-31 00:00:00']);
            $this->insert('media_entry_items', ['media_entry_id' => $id, 'media_item_id' => $item, 'media_title_id' => 1, 'position' => $position, 'created_at' => '2026-08-31 00:00:00']);
        }

        $title = $this->successArray($this->repository->fetchTitleById(1));
        self::assertSame(1, $title['season_count']);
        self::assertSame(2, $title['episode_count']);
        self::assertSame(2, $title['file_count']);

        $file = $this->successArray($this->repository->fetchDetailByMediaFileId(100));
        self::assertSame(1, $file['season_count']);
        self::assertSame(2, $file['episode_count']);
    }

    /**
     * A subtitle that names no video holds its episode for its History, and it is no episode on the
     * disk, so the title counts the episodes and seasons its files count, by ID and by folder.
     */
    public function testASubtitleAloneIsNoEpisodeOfTheTitle(): void
    {
        $now = '2026-08-31 00:00:00';
        $this->seedTitle(1, 'The Show', '/media/tv/The Show', ['kind' => 'series']);
        $this->seedFile(100, 1, '/media/tv/The Show/S01E01.mkv');
        $this->linkEpisode(10);
        $this->insert('media_volumes', ['id' => 2, 'media_title_id' => 1, 'number' => 2, 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('media_entries', ['id' => 2, 'media_volume_id' => 2, 'media_title_id' => 1, 'number' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('media_items', ['id' => 11, 'media_title_id' => 1, 'kind' => 'companion', 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('media_entry_items', ['media_entry_id' => 2, 'media_item_id' => 11, 'media_title_id' => 1, 'position' => 1, 'created_at' => $now]);
        $this->insert('media_files', ['id' => 101, 'media_item_id' => 11, 'file_path' => '/media/tv/The Show/S02E01.en.srt', 'filename' => 'S02E01.en.srt', 'file_extension' => 'srt', 'file_size' => 10, 'file_mtime' => 1, 'created_at' => $now]);

        $byFile = $this->successArray($this->repository->fetchDetailByMediaFileId(100));
        self::assertSame([1, 1], [$byFile['season_count'], $byFile['episode_count']]);
        $byId = $this->successArray($this->repository->fetchTitleById(1));
        self::assertSame([1, 1, 2], [$byId['season_count'], $byId['episode_count'], $byId['file_count']]);
        $byPath = $this->nested($this->successArray($this->repository->fetchTitleByPath('/media/tv/The Show')), '0');
        self::assertSame([1, 1, 2], [$byPath['season_count'], $byPath['episode_count'], $byPath['file_count']]);
    }

    // fetchTitleByPath

    public function testAnEmptyTitlePathLookupIsASuccessfulEmptyList(): void
    {
        $result = $this->repository->fetchTitleByPath('   ');

        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue());
        // The query would return nothing for '' too; the message is what distinguishes
        // "we did not ask" from "we asked and there was nothing".
        self::assertStringContainsString('Empty title path lookup', $result->getMessage());
    }

    public function testATitlePathLookupNormalizesTheSeparatorsItWasGiven(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(100, 1, '/media/tv/The Show/S01E01.mkv');

        $items = $this->successArray($this->repository->fetchTitleByPath('/media/tv/The Show/'));

        self::assertCount(1, $items);
        $first = $this->nested($items, '0');
        self::assertSame(1, $first['id']);
        self::assertSame(1, $first['file_count']);
    }

    /**
     * The lookup returns a LIST, and the schema will only ever put one row in it:
     * `media_titles.title_path` is UNIQUE, so two titles cannot share a folder. Pinned from
     * both ends. A path with a title yields exactly one item, and a path with none yields
     * an empty list rather than a failure, because "no title here yet" is the ordinary
     * state of a folder the scanner has walked but Servarr has not identified.
     */
    public function testAPathResolvesToAtMostOneTitleAndAnUnknownPathToNone(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');

        $found = $this->successArray($this->repository->fetchTitleByPath('/media/tv/The Show'));
        self::assertCount(1, $found);
        self::assertSame('The Show', $this->nested($found, '0')['title']);

        $missing = $this->repository->fetchTitleByPath('/media/tv/Never Scanned');
        self::assertTrue($missing->isSuccess());
        self::assertSame([], $missing->getValue());
    }

    // Helpers

    private function seedVideo(int $fileId, string $codecId, int $width, int $height): void
    {
        $this->insert('mediainfo_video_tracks', [
            'media_file_id' => $fileId,
            'stream_order' => 0,
            'codec_id' => $codecId,
            'width' => $width,
            'height' => $height,
        ]);
    }

    /** Make the item a member of an entry, which is what makes its files episodes. */
    private function linkEpisode(int $itemId): void
    {
        $this->insert('media_volumes', [
            'id' => 1,
            'media_title_id' => 1,
            'number' => 1,
            'created_at' => '2026-08-31 00:00:00',
            'updated_at' => '2026-08-31 00:00:00',
        ]);
        $this->insert('media_entries', [
            'id' => 1,
            'media_volume_id' => 1,
            'media_title_id' => 1,
            'number' => 1,
            'created_at' => '2026-08-31 00:00:00',
            'updated_at' => '2026-08-31 00:00:00',
        ]);
        $this->insert('media_entry_items', [
            'media_entry_id' => 1,
            'media_item_id' => $itemId,
            'media_title_id' => 1,
            'position' => 1,
            'created_at' => '2026-08-31 00:00:00',
        ]);
    }

    /** @param array<string, mixed> $columns */
    private function seedMusic(int $fileId, array $columns): void
    {
        $this->insert('mediainfo_music_tags', ['media_file_id' => $fileId] + $columns);
    }

    private function seedConnection(int $id, string $name, string $type): void
    {
        $this->insert('connections', [
            'id' => $id,
            'config_key' => 'conn-' . $id,
            'name' => $name,
            'type' => $type,
        ]);
    }

    /** @param array<string, mixed> $extra */
    private function seedServarrTitle(int $titleId, int $connectionId, array $extra = []): void
    {
        $this->insert('mediamanager_titles', [
            'media_title_id' => $titleId,
            'connection_id' => $connectionId,
            'service' => 'radarr',
            'remote_id' => '77',
            'created_at' => '2026-08-31 00:00:00',
            'updated_at' => '2026-08-31 00:00:00',
        ] + $extra);
    }

    /**
     * A provider row's Details reach the detail panel as the lists its table cells show, in the
     * provider's order, and a field the row holds nothing in or its provider never fills, such as
     * TMDB's official site, is left out. Another connection's Details stay out of the row's lists.
     */
    public function testAProviderRowsDetailsAreItsListsInTheProvidersOrder(): void
    {
        $this->seedTitle(1, 'Movie', '/movies/Movie', ['kind' => 'movie']);
        $this->seedConnection(30, 'TMDB', 'themoviedb');
        $this->seedConnection(31, 'TMDB Two', 'themoviedb');
        foreach ([30, 31] as $connection) {
            $this->insert('metadataprovider_titles', [
                'id' => $connection, 'media_title_id' => 1, 'connection_id' => $connection, 'service' => 'themoviedb',
                'provider_id' => '550', 'match_kind' => 'source_id', 'created_at' => '2026-11-29 00:00:00', 'updated_at' => '2026-11-29 00:00:00',
            ]);
        }
        foreach ([1 => 'Twist', 2 => 'Insomnia', 3 => 'Other Connection'] as $id => $name) {
            $this->insert('metadataprovider_keywords', ['id' => $id, 'service' => 'themoviedb', 'provider_keyword_id' => (string) $id, 'name' => $name]);
        }
        $this->insert('metadataprovider_title_keywords', ['media_title_id' => 1, 'connection_id' => 30, 'keyword_id' => 2, 'position' => 0]);
        $this->insert('metadataprovider_title_keywords', ['media_title_id' => 1, 'connection_id' => 30, 'keyword_id' => 1, 'position' => 1]);
        $this->insert('metadataprovider_title_keywords', ['media_title_id' => 1, 'connection_id' => 31, 'keyword_id' => 3, 'position' => 0]);
        $this->insert('metadataprovider_links', ['provider_title_id' => 30, 'facebook' => 'https://facebook.com/fightclub', 'official_site' => 'https://example.com/fight-club']);
        $this->insert('metadataprovider_releases', ['provider_title_id' => 30, 'position' => 0, 'country' => 'US', 'release_date' => '1999-10-15']);

        $items = $this->successArray($this->repository->fetchMetadataProviderDetailItems(30, 'themoviedb'));

        self::assertSame([
            'keywords' => ['Insomnia', 'Twist'],
            'releases' => ['1999-10-15, US'],
            'facebook' => ['https://facebook.com/fightclub'],
        ], $items);
        self::assertSame(['keywords' => ['Other Connection']], $this->successArray($this->repository->fetchMetadataProviderDetailItems(31, 'themoviedb')));
        self::assertSame([], $this->successArray($this->repository->fetchMetadataProviderDetailItems(99, 'themoviedb')), 'a row that is gone holds none');
    }

    /** Every server's tooltip fields travel through the live title and file queries. */
    public function testAllMediaServerDetailsReachBothPublicPayloads(): void
    {
        $this->seedTitle(1, 'Movie', '/movies/Movie', ['kind' => 'movie']);
        $this->seedFile(100, 1, '/movies/Movie/movie.mkv');
        $expected = [];
        foreach (\App\MediaServer\MediaServerService::cases() as $index => $service) {
            $connectionId = $index + 1;
            $this->seedConnection($connectionId, $service->label(), $service->value);
            $details = [
                'service' => $service->value, 'label' => $service->label(),
                'connection_id' => $connectionId, 'connection_in_use' => true, 'remote_id' => 'item-' . $service->value,
                'section_title' => $service->value . ' library', 'section_type' => 'movie',
                'guid' => 'guid-' . $service->value, 'title' => 'Remote ' . $service->value,
                'title_sort' => 'Sort ' . $service->value, 'original_title' => 'Original ' . $service->value,
                'artist_title' => 'Artist ' . $service->value, 'studio' => 'Studio ' . $service->value,
                'content_rating' => 'PG', 'year' => 2020, 'originally_available_at' => '2020-02-03',
                'summary' => 'Summary ' . $service->value, 'tagline' => 'Tagline ' . $service->value,
                'rating_critic' => 1.5, 'rating_audience' => 2.5, 'rating_imdb' => 3.5, 'rating_tmdb' => 4.5,
                'rating_rt_critic' => 51, 'rating_rt_audience' => 61,
                'genres' => '["Drama"]', 'labels' => '["Favorite"]', 'collections' => '["Collection"]',
                'leaf_count' => 4, 'child_count' => 2, 'has_trailer' => true, 'episode_order' => 'The Movie Database (Seasons)',
                'added_at' => '2026-09-01 01:02:03', 'updated_at' => '2026-10-01 04:05:06',
            ];
            $satellite = $details;
            foreach (['service', 'label', 'connection_in_use', 'section_title', 'section_type', 'added_at', 'updated_at', 'genres', 'labels', 'collections', 'episode_order'] as $key) {
                unset($satellite[$key]);
            }
            $this->insert('mediaserver_titles', $satellite + [
                'media_title_id' => 1, 'service' => $service->value, 'remote_library_id' => 'library',
                // The artwork route reads a server's artwork flags itself, so the detail block leaves them out.
                'artwork_flags' => 7, 'library_type' => 'movie', 'has_trailer' => 1, 'episode_order' => 'alternate', 'remote_episode_order_name' => $details['episode_order'],
                'genres_json' => $details['genres'], 'labels_json' => $details['labels'], 'collections_json' => $details['collections'],
                'remote_added_at' => $details['added_at'], 'remote_updated_at' => $details['updated_at'],
                'created_at' => '2026-10-10 00:00:00', 'updated_at' => '2026-10-10 00:00:00',
            ]);
            $this->insert('mediaserver_libraries', [
                'connection_id' => $connectionId, 'service' => $service->value, 'remote_library_id' => 'library',
                'title' => $details['section_title'], 'library_type' => 'movie',
                'last_walked_at' => '2026-10-10 00:00:00', 'created_at' => '2026-10-10 00:00:00', 'updated_at' => '2026-10-10 00:00:00',
            ]);
            $expected[$service->value . '_details'] = $details;
        }
        foreach ([$this->repository->fetchTitleById(1), $this->repository->fetchDetailByMediaFileId(100)] as $result) {
            $payload = $this->successArray($result);
            foreach ($expected as $key => $details) {
                self::assertSame($details, $this->nested($payload, $key));
            }
        }
        self::assertTrue($this->db->exec('UPDATE mediaserver_titles SET has_trailer = 0'));
        $withoutTrailer = $this->successArray($this->repository->fetchTitleById(1));
        foreach (array_keys($expected) as $key) {
            self::assertFalse($this->nested($withoutTrailer, $key)['has_trailer']);
        }
        self::assertTrue($this->db->exec('UPDATE mediaserver_titles SET has_trailer = NULL'));
        $unknownTrailer = $this->successArray($this->repository->fetchTitleById(1));
        foreach (array_keys($expected) as $key) {
            self::assertNull($this->nested($unknownTrailer, $key)['has_trailer']);
        }
    }

    /** Path lookups carry populated title facts and preserve nullable source coordinates. */
    public function testPathLookupCarriesTitleFactsAndSourceCoordinates(): void
    {
        $this->seedTitle(1, 'Album', '/music/Album', [
            'kind' => 'album', 'release_year' => 2022, 'status' => 'released',
            'tvdb_id' => 11, 'tmdb_id' => 22, 'imdb_id' => 'tt33', 'original_language' => 'en', 'duration' => 100.5,
        ]);
        $this->seedFile(100, 1, '/music/Album/01.flac');
        $this->seedConnection(1, 'Radarr', 'radarr');
        $this->seedServarrTitle(1, 1, ['studio' => 'Remote studio', 'tags_json' => '[4]', 'artwork_flags' => 9, 'musicbrainz_release_group_id' => 'album-123', 'slug' => 'album-slug']);
        $rows = $this->successArray($this->repository->fetchTitleByPath('/music/Album/'));
        self::assertCount(1, $rows);
        $title = $rows[0];
        self::assertSame([
            'id' => 1, 'title' => 'Album', 'title_path' => '/music/Album', 'folder_path' => '/music/Album',
            'file_path' => '', 'file_count' => 1, 'season_count' => 0, 'episode_count' => 0,
            'kind' => 'album', 'release_year' => '2022', 'status' => 'released', 'tvdb_id' => '11',
            'tmdb_id' => '22', 'imdb_id' => 'tt33', 'title_slug' => 'album-slug', 'duration' => 100.5,
            'original_language' => 'en', 'servarr_title_id' => 77, 'lidarr_album_id' => 'album-123',
            'mediamanager_tags' => '[4]', 'studio' => 'Remote studio', 'connection_id' => 1,
            'media_type' => 'unknown',
        ], $title);
        self::assertSame(['exists' => false], $this->successArray($this->repository->pathExistsInDatabase('   ')));
    }


    /** Movie details carry zero series counts and preserve nonzero file facts. */
    public function testMovieFileCountsAndTimestamps(): void
    {
        $this->seedTitle(1, 'Movie', '/movies/Movie', ['kind' => 'movie']);
        $this->seedFile(100, 1, '/movies/Movie/movie.mkv');
        self::assertTrue($this->db->exec("UPDATE media_files SET file_size = 789, file_mtime = 123456, created_at = '2026-10-01 12:34:56' WHERE id = 100"));
        $result = $this->repository->fetchDetailByMediaFileId(100);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $row = $result->getValue();
        self::assertSame([0, 0, 789, 123456, '2026-10-01 12:34:56', 0], [
            $row['season_count'], $row['episode_count'], $row['file_size'], $row['file_mtime'], $row['created_at'], $row['disc_total'],
        ]);
    }

    /**
     * The path bar's crumb of a title names the title, so a title whose name another title has
     * names its folder there instead, as two copies of one series in one library folder read the
     * same otherwise. Each title stores the search key of its name, as every writer of a title does.
     */
    public function testATitlePlaceNamesItsFolderWhenAnotherTitleHasItsName(): void
    {
        $this->seedTitle(1, 'The Office (US)', '/tv/FOREIGN/The Office (US) (2005) (Spanish) {tvdb-73244}', ['kind' => 'series', 'title_normalized' => 'the office (us)']);
        $this->seedTitle(2, 'The Office (US)', '/tv/FOREIGN/The Office (US) (2005) {tvdb-73244}', ['kind' => 'series', 'title_normalized' => 'the office (us)']);
        $this->seedTitle(3, 'The Office (AU)', '/tv/Shows/The Office (AU) (2024)', ['kind' => 'series', 'title_normalized' => 'the office (au)']);

        self::assertSame(
            ['id' => 1, 'name' => 'The Office (US)', 'path' => '/tv/FOREIGN/The Office (US) (2005) (Spanish) {tvdb-73244}', 'crumb' => 'The Office (US) (2005) (Spanish) {tvdb-73244}'],
            $this->successArray($this->repository->fetchTitlePlace(1)),
        );
        self::assertSame('The Office (US) (2005) {tvdb-73244}', $this->successArray($this->repository->fetchTitlePlace(2))['crumb'] ?? null);
        self::assertSame('The Office (AU)', $this->successArray($this->repository->fetchTitlePlace(3))['crumb'] ?? null, 'A title whose name no other title has keeps its name.');
    }

    /**
     * A title with no title of its own is named by its artist, so another such title of the same
     * artist shares its name, and a title whose name differs only in letter case or accents shares
     * it too, as the top search compares the names of its rows, while punctuation keeps two names apart.
     */
    public function testATitlePlaceComparesArtistNamesAndIgnoresLetterCase(): void
    {
        $this->seedTitle(1, '', '/music/Queen/Live', ['kind' => 'album', 'artist' => 'Queen', 'title_normalized' => '']);
        $this->seedTitle(2, '', '/music/Queen/Studio', ['kind' => 'album', 'artist' => 'Queen', 'title_normalized' => '']);
        $this->seedTitle(3, 'Crush', '/movies/Crush (2022)', ['kind' => 'movie', 'title_normalized' => 'crush']);
        $this->seedTitle(4, 'CRUSH', '/movies/CRUSH', ['kind' => 'movie', 'title_normalized' => 'crush']);

        $this->seedTitle(5, 'Up!', '/movies/Up! (2009)', ['kind' => 'movie', 'title_normalized' => 'up!']);
        $this->seedTitle(6, 'Up', '/movies/Up (2009)', ['kind' => 'movie', 'title_normalized' => 'up']);

        self::assertSame('Live', $this->successArray($this->repository->fetchTitlePlace(1))['crumb'] ?? null);
        self::assertSame('Crush (2022)', $this->successArray($this->repository->fetchTitlePlace(3))['crumb'] ?? null);
        self::assertSame('Up', $this->successArray($this->repository->fetchTitlePlace(6))['crumb'] ?? null);
    }

    /**
     * Two titles read alike in the path bar only when they are of one kind and one year, as two
     * copies of one title are, so a title whose name another kind or another year has keeps its
     * name: the movie Zodiac (2007) is not named by its folder because an album named Zodiac exists.
     */
    public function testATitlePlaceNamesItsFolderOnlyForATitleOfTheSameKindAndYear(): void
    {
        $this->seedTitle(1, 'Zodiac', '/movies/Zodiac (2007) {tmdb-1949}', ['kind' => 'movie', 'release_year' => 2007, 'title_normalized' => 'zodiac']);
        $this->seedTitle(2, 'Zodiac', '/music/Artist/Zodiac (2007)', ['kind' => 'album', 'release_year' => 2007, 'title_normalized' => 'zodiac']);
        $this->seedTitle(3, 'Zodiac', '/movies/Zodiac (1999)', ['kind' => 'movie', 'release_year' => 1999, 'title_normalized' => 'zodiac']);
        $this->seedTitle(4, '', '/music/Queen/Live', ['kind' => 'album', 'artist' => 'Queen', 'release_year' => 1986, 'title_normalized' => '']);
        $this->seedTitle(5, '', '/music/Queen/Studio', ['kind' => 'album', 'artist' => 'Queen', 'release_year' => 1975, 'title_normalized' => '']);
        $this->seedTitle(6, 'Heat', '/movies/Heat (Original)', ['kind' => 'movie', 'title_normalized' => 'heat']);
        $this->seedTitle(7, 'HEAT', '/movies/HEAT (Dub)', ['kind' => 'movie', 'title_normalized' => 'heat']);
        $this->seedTitle(8, 'Heat', '/movies/Heat (1995)', ['kind' => 'movie', 'release_year' => 1995, 'title_normalized' => 'heat']);

        self::assertSame('Zodiac', $this->successArray($this->repository->fetchTitlePlace(1))['crumb'] ?? null, 'An album of the name and year is another kind.');
        self::assertSame('Zodiac', $this->successArray($this->repository->fetchTitlePlace(3))['crumb'] ?? null, 'A movie of the name from another year is another movie.');
        self::assertSame('Queen', $this->successArray($this->repository->fetchTitlePlace(4))['crumb'] ?? null, 'Two albums of one artist from two years read apart.');
        self::assertSame('Heat (Original)', $this->successArray($this->repository->fetchTitlePlace(6))['crumb'] ?? null, 'Two titles with no year read alike.');
        self::assertSame('Heat', $this->successArray($this->repository->fetchTitlePlace(8))['crumb'] ?? null, 'A title with a year and one with none read apart.');
    }

    /**
     * An album's crumb follows its artist's crumb, which already tells apart two albums of one name
     * by two artists, so an album names its folder only when another album of the same artist has
     * its name and year, the artist's names compared without letter case or accents as the album
     * names are. On the database copy 109 of 535 album crumbs named their folder for an album of
     * another artist, such as SAVAGE MODE II by 21 Savage beside 21 Savage & Metro Boomin's.
     */
    public function testAnAlbumNamesItsFolderOnlyBesideAnAlbumOfTheSameArtist(): void
    {
        $this->seedTitle(1, 'SAVAGE MODE II', '/music/21 Savage/SAVAGE MODE II (2020)', ['kind' => 'album', 'artist' => '21 Savage', 'release_year' => 2020, 'title_normalized' => 'savage mode ii']);
        $this->seedTitle(2, 'SAVAGE MODE II', '/music/21 Savage & Metro Boomin/SAVAGE MODE II (2020)', ['kind' => 'album', 'artist' => '21 Savage & Metro Boomin', 'release_year' => 2020, 'title_normalized' => 'savage mode ii']);
        $this->seedTitle(3, 'Greatest Hits', '/music/Beyoncé/Greatest Hits (2010)', ['kind' => 'album', 'artist' => 'Beyoncé', 'release_year' => 2010, 'title_normalized' => 'greatest hits']);
        $this->seedTitle(4, 'Greatest Hits', '/music/BEYONCE/Greatest Hits (2010) [Deluxe]', ['kind' => 'album', 'artist' => 'BEYONCE', 'release_year' => 2010, 'title_normalized' => 'greatest hits']);
        $this->seedTitle(5, 'Greatest Hits', '/music/Queen/Greatest Hits (2010)', ['kind' => 'album', 'artist' => 'Queen', 'release_year' => 2010, 'title_normalized' => 'greatest hits']);

        self::assertSame('SAVAGE MODE II', $this->successArray($this->repository->fetchTitlePlace(1))['crumb'] ?? null, 'An album of another artist is told apart by the artist crumb.');
        self::assertSame('SAVAGE MODE II', $this->successArray($this->repository->fetchTitlePlace(2))['crumb'] ?? null);
        self::assertSame('Greatest Hits (2010)', $this->successArray($this->repository->fetchTitlePlace(3))['crumb'] ?? null, 'The same artist, spelled with other letter case and accents, has an album of the name and year.');
        self::assertSame('Greatest Hits (2010) [Deluxe]', $this->successArray($this->repository->fetchTitlePlace(4))['crumb'] ?? null);
        self::assertSame('Greatest Hits', $this->successArray($this->repository->fetchTitlePlace(5))['crumb'] ?? null, 'Queen has one Greatest Hits of 2010.');
    }

    /**
     * The year compared is the one a person sees, so two titles with no year of their own whose
     * provider matches give them two years read apart, and one whose match gives it the other's
     * year reads alike.
     */
    public function testATitlePlaceComparesTheYearAPersonSees(): void
    {
        $now = '2026-12-18 00:00:00';
        $this->seedTitle(1, 'Solaris', '/movies/Solaris (A)', ['kind' => 'movie', 'title_normalized' => 'solaris']);
        $this->seedTitle(2, 'Solaris', '/movies/Solaris (B)', ['kind' => 'movie', 'title_normalized' => 'solaris']);
        $this->seedTitle(3, 'Solaris', '/movies/Solaris (C)', ['kind' => 'movie', 'release_year' => 2002, 'title_normalized' => 'solaris']);
        $this->seedConnection(3, 'TMDB', 'themoviedb');
        self::assertTrue($this->db->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, match_source, year, fetched_at, created_at, updated_at)
            VALUES (1, 3, 'themoviedb', '593', 'source_id', 'plex', 1972, '{$now}', '{$now}', '{$now}'),
                   (2, 3, 'themoviedb', '2103', 'source_id', 'plex', 2002, '{$now}', '{$now}', '{$now}')"));

        self::assertSame('Solaris', $this->successArray($this->repository->fetchTitlePlace(1))['crumb'] ?? null, 'Its match gives it 1972, which no other Solaris shows.');
        self::assertSame('Solaris (B)', $this->successArray($this->repository->fetchTitlePlace(2))['crumb'] ?? null, 'Its match gives it 2002, the year of title 3.');
        self::assertSame('Solaris (C)', $this->successArray($this->repository->fetchTitlePlace(3))['crumb'] ?? null);
    }
}
