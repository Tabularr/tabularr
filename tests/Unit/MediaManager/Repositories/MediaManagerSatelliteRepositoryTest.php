<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Repositories;

use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SharedStrings;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\TitleTags\Remote\RemoteAutoTagRule;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use PHPUnit\Framework\TestCase;

final class MediaManagerSatelliteRepositoryTest extends TestCase
{
    /** Catalog writes skip invalid rows, trim names and preserve multiple retained ids. */
    public function testCatalogInputsTrimNamesSkipInvalidRowsAndKeepSeveralIds(): void
    {
        $db = $this->createTagCatalogDb();
        $repository = $this->createRepository($db);
        $written = $repository->upsertMediaTags(1, [
            ['label' => 'missing id'], ['id' => 0, 'label' => 'zero'],
            ['id' => 7, 'label' => '  HD  '], ['id' => 8, 'label' => ' '], ['id' => 9, 'label' => 'SD'],
        ]);
        self::assertTrue($written->isSuccess());
        self::assertSame(2, $written->getValue());
        self::assertSame('HD', $db->querySingle("SELECT name FROM mediamanager_tags WHERE remote_tag_id = '7'"));
        self::assertSame(2, $db->querySingle('SELECT COUNT(*) FROM mediamanager_tags'));
        $pruned = $repository->pruneMediaTags(1, ['7', '9']);
        self::assertTrue($pruned->isSuccess());
        self::assertSame(0, $pruned->getValue());
        self::assertSame(2, $db->querySingle('SELECT COUNT(*) FROM mediamanager_tags'));

        $db = $this->createCustomFormatDb();
        $repository = $this->createRepository($db);
        $repository->upsertServarrCustomFormats(1, [
            ['id' => 0, 'name' => 'zero'], ['id' => -1, 'name' => 'negative'],
            ['id' => 7, 'name' => '  HD  '], ['id' => 8, 'name' => ' '], ['id' => 9, 'name' => 'SD'],
        ]);
        self::assertSame(2, $db->querySingle('SELECT COUNT(*) FROM mediamanager_custom_formats'));
        self::assertSame('HD', $db->querySingle('SELECT name FROM mediamanager_custom_formats WHERE remote_id = 7'));
        $repository->pruneServarrCustomFormats(1, [7, 9]);
        self::assertSame(2, $db->querySingle('SELECT COUNT(*) FROM mediamanager_custom_formats'));
    }

    /** Episode snapshots preserve music identifiers, release data and their observation time. */
    public function testEpisodeSnapshotKeepsMusicFieldsDurationAndObservationTime(): void
    {
        $db = $this->createInMemoryDb();
        $this->createEpisodeTables($db);
        $this->insertMediaTitle($db, ['id' => 1, 'title_path' => '/library/Album']);
        $repository = $this->createRepository($db);
        $repository->upsertEpisode(1, 1, [
            'season' => 1, 'episode' => 2, 'remote_id' => 7, 'name' => 'Track',
            'air_date' => '2026-10-10', 'duration' => 125.5, 'monitored' => true,
            'musicbrainz_track_id' => 'track-id', 'musicbrainz_recording_id' => 'recording-id', 'explicit' => true,
        ], '2026-10-10 10:00:00', true);
        self::assertSame([
            'release_date' => '2026-10-10', 'duration' => 125.5, 'monitored' => 1,
            'musicbrainz_track_id' => 'track-id', 'musicbrainz_recording_id' => 'recording-id',
            'explicit' => 1, 'remote_updated_at' => '2026-10-10 10:00:00',
        ], $db->querySingle('SELECT release_date, duration, monitored, musicbrainz_track_id, musicbrainz_recording_id, explicit, remote_updated_at FROM mediamanager_entries', true));
        self::assertSame(2, $db->querySingle('SELECT number FROM media_entries'));
    }

    /**
     * A repeat read that answers the same values writes neither the entry nor the season row,
     * so a plain scan keeps their stamps. A changed value writes the row and moves both stamps.
     */
    public function testAnEntryOrSeasonRowWhoseValuesAreUnchangedIsNotWritten(): void
    {
        $db = $this->createInMemoryDb();
        $this->createEpisodeTables($db);
        $this->insertMediaTitle($db, ['id' => 1, 'title_path' => '/library/Show']);
        $repository = $this->createRepository($db);
        $episode = ['season' => 1, 'episode' => 2, 'remote_id' => 7, 'name' => 'Pilot', 'monitored' => true, 'summary' => 'Text'];
        $repository->upsertEpisode(1, 1, $episode, '2026-11-01 00:00:00', true);
        $volumeId = RowCast::int($db->querySingle('SELECT id FROM media_volumes'));
        $repository->upsertVolume($volumeId, 1, true, '2026-11-01 00:00:00');

        $repository->upsertEpisode(1, 1, $episode, '2026-11-02 00:00:00', true);
        $repository->upsertVolume($volumeId, 1, true, '2026-11-02 00:00:00');

        $stamps = "SELECT (SELECT remote_updated_at || '|' || updated_at FROM mediamanager_entries) || '|' || (SELECT updated_at FROM mediamanager_volumes)";
        self::assertSame('2026-11-01 00:00:00|2026-11-01 00:00:00|2026-11-01 00:00:00', $db->querySingle($stamps));

        $repository->upsertEpisode(1, 1, ['monitored' => false] + $episode, '2026-11-03 00:00:00', true);
        $repository->upsertVolume($volumeId, 1, false, '2026-11-03 00:00:00');

        self::assertSame('2026-11-03 00:00:00|2026-11-03 00:00:00|2026-11-03 00:00:00', $db->querySingle($stamps));
        self::assertSame([0, 0], [
            $db->querySingle('SELECT monitored FROM mediamanager_entries'),
            $db->querySingle('SELECT monitored FROM mediamanager_volumes'),
        ]);
    }

    /**
     * An episode keeps Sonarr's own season and episode numbers, and a season keeps its number and
     * Sonarr's figures of it. A read that answers the same figures writes nothing, so a plain scan
     * keeps the row's stamp, and a changed figure writes the row.
     */
    public function testASeasonKeepsSonarrsNumbersAndFiguresAndWritesOnlyAChange(): void
    {
        $db = $this->createInMemoryDb();
        $this->createEpisodeTables($db);
        $this->insertMediaTitle($db, ['id' => 1, 'title_path' => '/library/Show']);
        $repository = $this->createRepository($db);
        $repository->upsertEpisode(1, 1, ['season' => 2, 'episode' => 5, 'remote_id' => 7, 'name' => 'Five'], '2026-12-01 00:00:00', true);
        $volumeId = RowCast::int($db->querySingle('SELECT id FROM media_volumes'));
        $figures = ['volume_number' => 2, 'episode_file_count' => 4, 'total_episode_count' => 10, 'size_on_disk' => 5_000_000_000];

        self::assertTrue($repository->upsertVolume($volumeId, 1, true, '2026-12-01 00:00:00', $figures));
        self::assertFalse($repository->upsertVolume($volumeId, 1, true, '2026-12-02 00:00:00', $figures), 'The same figures write nothing.');
        self::assertTrue($repository->upsertVolume($volumeId, 1, true, '2026-12-03 00:00:00', ['episode_file_count' => 5] + $figures));

        self::assertSame(
            ['volume_number' => 2, 'episode_file_count' => 5, 'total_episode_count' => 10, 'size_on_disk' => 5_000_000_000, 'updated_at' => '2026-12-03 00:00:00'],
            $db->querySingle('SELECT volume_number, episode_file_count, total_episode_count, size_on_disk, updated_at FROM mediamanager_volumes', true),
        );
        self::assertSame(['volume_number' => 2, 'entry_number' => 5], $db->querySingle('SELECT volume_number, entry_number FROM mediamanager_entries', true));
    }

    /**
     * 311's Transistor shape: Lidarr's release numbers the album one off from the local tags,
     * so its track 1 is the file on local track 2. The lookup names each file's own entry by
     * the remote file id, a track row lands there, and the album's sweep drops the row a
     * number join left on a neighbor.
     */
    public function testTrackRowsFollowTheFileLidarrLinksAndTheSweepDropsANeighborsRow(): void
    {
        $db = $this->createInMemoryDb();
        $this->createEpisodeTables($db);
        $this->createFileChainTables($db);
        $this->createServarrFilesTable($db);
        $db->exec('CREATE TABLE media_entry_items (media_entry_id INTEGER, media_item_id INTEGER, media_title_id INTEGER, position INTEGER)');
        $this->insertMediaTitle($db, ['id' => 1, 'title_path' => '/music/311/Transistor (1997)']);
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number) VALUES (1, 1, 1)");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number) VALUES (2, 1, 1, 2), (3, 1, 1, 3), (4, 1, 1, 4)");
        $db->exec("INSERT INTO media_items (id, media_title_id) VALUES (20, 1), (30, 1)");
        $db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position) VALUES (2, 20, 1, 1), (3, 30, 1, 1)");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path) VALUES (200, 20, '/music/311/Transistor (1997)/02 - Transistor.flac'), (300, 30, '/music/311/Transistor (1997)/03 - Prisoner.flac')");
        $db->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES (200, 1, 'lidarr', '900', 'x', 'x'), (300, 1, 'lidarr', '901', 'x', 'x')");
        $db->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, title) VALUES (4, 1, 'lidarr', 'Galaxy')");
        $repository = $this->createRepository($db);

        $entries = $repository->trackEntryIdsByRemoteFileId(1, 1);
        self::assertSame(['900' => 2, '901' => 3], $entries);
        self::assertSame([], $repository->trackEntryIdsByRemoteFileId(1, 2), 'Another connection links no file here.');

        self::assertSame(1, $repository->upsertTrack(2, 1, ['remote_id' => 1, 'name' => 'Transistor'], '2026-11-17 00:00:00'));
        self::assertSame(1, $repository->upsertTrack(3, 1, ['remote_id' => 2, 'name' => 'Prisoner'], '2026-11-17 00:00:00'));
        self::assertSame(0, $repository->upsertTrack(3, 1, ['remote_id' => 2, 'name' => 'Prisoner'], '2026-11-18 00:00:00'), 'The row already holds this track.');
        self::assertSame(1, $repository->deleteTrackRowsExcept(1, 1, [2, 3]));
        self::assertSame(0, $repository->deleteTrackRowsExcept(1, 1, [2, 3]));

        self::assertSame('2:Transistor,3:Prisoner', $db->querySingle("SELECT group_concat(media_entry_id || ':' || title, ',') FROM (SELECT * FROM mediamanager_entries ORDER BY media_entry_id)"));
    }

    /** File snapshots preserve release fields and default the custom format score to zero. */
    public function testFileSnapshotStoresEveryReleaseFieldAndDefaultScore(): void
    {
        $db = $this->createInMemoryDb();
        $this->createServarrFilesTable($db);
        $repository = $this->createRepository($db);
        $repository->upsertFile(1, 1, [
            'remote_file_id' => 7, 'remote_added_at' => '2026-10-10 09:00:00',
            'quality_name' => 'Bluray-1080p', 'quality_source' => 'bluray',
            'quality_resolution' => 1080, 'quality_cutoff_not_met' => true,
        ], '2026-10-10 10:00:00');
        $file = $repository->findFileByMediaFileId(1);
        self::assertNotNull($file);
        self::assertSame('2026-10-10 09:00:00', $file->remoteAddedAt);
        self::assertSame('Bluray-1080p', $file->qualityName);
        self::assertSame('bluray', $file->qualitySource);
        self::assertSame(1080, $file->qualityResolution);
        self::assertTrue($file->qualityCutoffNotMet);
        self::assertSame(0, $file->customFormatScore);
        self::assertSame(1, $repository->carryOverFile(1, 2, '2026-10-10 11:00:00')->getValue());
    }

    /** Album lookup selects direct children within the complete folder boundary. */
    public function testAlbumLookupRequiresTheFolderSeparatorAndDirectChildren(): void
    {
        $db = $this->createInMemoryDb();
        foreach (['/library/Artist/Album', '/library/Artist/Album/Nested', '/library/Artist Extra/Album'] as $i => $path) {
            $this->insertMediaTitle($db, ['id' => $i + 1, 'title_path' => $path]);
        }
        $db->exec("UPDATE media_titles SET kind = 'album'");
        $result = $this->createRepository($db)->findAlbumTitlePathsUnderFolder('/library/Artist/');
        self::assertTrue($result->isSuccess());
        self::assertSame(['/library/Artist/Album'], $result->getValue());
    }

    public function testReleaseRefreshCannotOverwriteAChangedRemoteFileOrConnectionMatch(): void
    {
        $db = $this->createInMemoryDb();
        $this->createServarrFilesTable($db);
        $repository = $this->createRepository($db);
        $repository->upsertFile(1, 1, ['remote_file_id' => '101', 'release_group' => 'OLD', 'languages' => ['Japanese'],
            'custom_format_score' => 900], '2026-10-03 10:00:00');
        $data = ['release_group' => null, 'quality_name' => 'WEBDL-1080p', 'quality_source' => 'web',
            'quality_resolution' => 1080, 'edition' => 'Extended'];
        self::assertSame(0, $repository->refreshReleaseSnapshot(1, 2, 101, $data)->getValue());
        self::assertSame(0, $repository->refreshReleaseSnapshot(1, 1, 102, $data)->getValue());
        $old = $repository->findFileByMediaFileId(1);
        self::assertNotNull($old);
        self::assertSame('OLD', $old->releaseGroup);
        self::assertSame(1, $repository->refreshReleaseSnapshot(1, 1, 101, $data)->getValue());
        $fresh = $repository->findFileByMediaFileId(1);
        self::assertNotNull($fresh);
        self::assertNull($fresh->releaseGroup);
        self::assertSame('WEBDL-1080p', $fresh->qualityName);
        self::assertSame('Extended', $fresh->edition);
        self::assertSame(['Japanese'], $fresh->languages);
        self::assertSame(900, $fresh->customFormatScore);
    }
    public function testFindAllTitlesIncludesServarrIdForDiffComparisons(): void
    {
        $db = $this->createInMemoryDb();
        $this->insertMediaTitle($db, [
            'id'                 => 101,
            'title_path'         => '/media/Series/Example Show (2024) {tvdb-123456}',
            'connection_id'      => 1,
            'servarr_title_id'   => 777,
            'title'              => 'Example Show',
            'media_manager_updated_at' => '2026-05-27T00:00:00Z',
        ]);
        $db->exec('UPDATE media_titles SET tvdb_id = 999, tmdb_id = 998, imdb_id = \'tt-canonical\' WHERE id = 101');
        $db->exec('UPDATE mediamanager_titles SET tvdb_id = 123, tmdb_id = 456, imdb_id = \'tt-source\' WHERE media_title_id = 101');

        $repository = $this->createRepository($db);

        $rows = $repository->findAllTitles(null);
        /** @var array<int, array{connection_id: int, id: int, title_path: string, remote_updated_at: ?string, tvdb_id: mixed, tmdb_id: mixed, imdb_id: mixed}> $rows */

        self::assertCount(1, $rows);
        $this->assertRequiredSyncFieldsPresent($rows[0], 'findAllTitles()');
        self::assertSame(1, (int) $rows[0]['connection_id']);
        self::assertSame(123, RowCast::int($rows[0]['tvdb_id']));
        self::assertSame(456, RowCast::int($rows[0]['tmdb_id']));
        self::assertSame('tt-source', RowCast::string($rows[0]['imdb_id']));
    }

    /**
     * The scan hands over the titles it changed, and a synced title is one of them as often
     * as a new one. The paths are titles, so a title below one or beside it with a longer
     * name is not selected.
     */
    public function testFindTitlesAtPathsSelectsExactlyThoseTitlesWhateverTheyHold(): void
    {
        $db = $this->createInMemoryDb();
        $this->insertMediaTitle($db, ['id' => 301, 'title_path' => '/media/Series/Show (2020)', 'title' => 'Show']);
        $this->insertMediaTitle($db, [
            'id'                       => 302,
            'title_path'               => '/media/Series/Synced (2021)',
            'connection_id'            => 3,
            'servarr_title_id'         => 77,
            'title'                    => 'Synced',
            'media_manager_updated_at' => '2026-05-27T00:00:00Z',
        ]);
        $this->insertMediaTitle($db, ['id' => 303, 'title_path' => '/media/Series/Show (2020)/Extras', 'title' => 'Below']);
        $this->insertMediaTitle($db, ['id' => 304, 'title_path' => '/media/Series/Show (2020) Remastered', 'title' => 'Beside']);

        $rows = $this->createRepository($db)->findTitlesAtPaths(['/media/Series/Show (2020)', '/media/Series/Synced (2021)', '/media/Series/Gone']);

        $ids = array_map(static fn(array $row): int => $row['id'], $rows);
        sort($ids);
        self::assertSame([301, 302], $ids);
        foreach ($rows as $row) {
            $this->assertRequiredSyncFieldsPresent($row, 'findTitlesAtPaths()');
        }
    }

    public function testFindTitlesNeedingSyncReturnsOnlyTitlesWithoutASatellite(): void
    {
        $db = $this->createInMemoryDb();
        // Needs sync: no mediamanager_titles row yet.
        $this->insertMediaTitle($db, [
            'id'         => 201,
            'title_path' => '/media/Series/Needs Sync (2024) {tvdb-222222}',
            'title'      => 'Needs Sync',
        ]);
        // Already synced: has a satellite → must be excluded.
        $this->insertMediaTitle($db, [
            'id'                 => 202,
            'title_path'         => '/media/Series/Already Synced (2024) {tvdb-999999}',
            'connection_id'      => 3,
            'servarr_title_id'   => 888,
            'title'              => 'Already Synced',
            'media_manager_updated_at' => '2026-05-27T00:00:00Z',
        ]);

        $repository = $this->createRepository($db);

        $rows = $repository->findTitlesNeedingSync(null);
        /** @var array<int, array{connection_id: int|null, id: int, title_path: string, remote_updated_at: ?string}> $rows */

        self::assertCount(1, $rows);
        self::assertSame(201, $rows[0]['id']);
        // The shape still carries the servarr keys (from the LEFT JOIN), NULL when unsynced.
        $this->assertRequiredSyncFieldsPresent($rows[0], 'findTitlesNeedingSync()');
        self::assertNull($rows[0]['remote_updated_at']);
    }

    /**
     * A title whose last sync did not complete keeps its satellite row but loses its
     * freshness stamp ({@see \App\MediaManager\Repositories\MediaManagerTitleRepository::markTitleSyncIncomplete()}).
     * Quick sync has to pick it up again. Selecting on "no satellite row" alone left
     * such a title looking synced forever, with its episodes/tracks/files missing, until
     * someone ran a manual Force Update.
     */
    // The recovery scope (V58)
    //
    public function testFindTitlesNeedingSyncAlsoReturnsTitlesWhoseLastSyncWasIncomplete(): void
    {
        $db = $this->createInMemoryDb();
        // Synced cleanly. Carries a stamp, so it is done.
        $this->insertMediaTitle($db, [
            'id'                 => 401,
            'title_path'         => '/media/Series/Complete (2024) {tvdb-111111}',
            'connection_id'      => 3,
            'servarr_title_id'   => 777,
            'title'              => 'Complete',
            'media_manager_updated_at' => '2026-05-27T00:00:00Z',
        ]);
        // Synced, then a component fetch failed and withdrew the stamp.
        $this->insertMediaTitle($db, [
            'id'                 => 402,
            'title_path'         => '/media/Series/Incomplete (2024) {tvdb-222222}',
            'connection_id'      => 3,
            'servarr_title_id'   => 888,
            'title'              => 'Incomplete',
            'media_manager_updated_at' => null,
        ]);

        $rows = $this->createRepository($db)->findTitlesNeedingSync(null);

        self::assertCount(1, $rows, 'Only the incomplete title is queued for a retry.');
        self::assertSame(402, $rows[0]['id']);
    }

    /**
     * The stamp is withdrawn on the satellite row of whichever CONNECTION failed, but the
     * query's `st` join resolves only the WINNING row (lowest connection_id). A title
     * decorated by two connections whose higher-id one failed therefore still shows a fresh
     * winning stamp. So the incomplete test has to span every satellite row of the title,
     * not just `st`, or that title is never retried.
     */
    public function testFindTitlesNeedingSyncSeesAnIncompleteNonWinningConnectionRow(): void
    {
        $db = $this->createInMemoryDb();

        // Title 501: connection 2 (the winner) synced cleanly, connection 7 did not.
        $this->insertMediaTitle($db, [
            'id'                 => 501,
            'title_path'         => '/media/Series/Two Connections (2024) {tvdb-555555}',
            'connection_id'      => 2,
            'servarr_title_id'   => 111,
            'title'              => 'Two Connections',
            'media_manager_updated_at' => '2026-05-27T00:00:00Z',
        ]);
        $this->insertSatelliteRow($db, 501, connectionId: 7, servarrUpdatedAt: null);

        // Title 502: both connections complete. Must stay out.
        $this->insertMediaTitle($db, [
            'id'                 => 502,
            'title_path'         => '/media/Series/Both Complete (2024) {tvdb-666666}',
            'connection_id'      => 2,
            'servarr_title_id'   => 222,
            'title'              => 'Both Complete',
            'media_manager_updated_at' => '2026-05-27T00:00:00Z',
        ]);
        $this->insertSatelliteRow($db, 502, connectionId: 7, servarrUpdatedAt: '2026-05-27T00:00:00Z');

        $rows = $this->createRepository($db)->findTitlesNeedingSync(null);

        self::assertCount(1, $rows, 'Only the title with an incomplete connection is queued.');
        self::assertSame(501, $rows[0]['id']);
    }

    /** Adds a second `mediamanager_titles` row for a title that already has one. */
    private function insertSatelliteRow(SqliteConnection $db, int $mediaTitleId, int $connectionId, ?string $servarrUpdatedAt): void
    {
        $stmt = $db->prepare(
            'INSERT INTO mediamanager_titles (media_title_id, connection_id, remote_id, title, tags_json, remote_updated_at, service)
             VALUES (:mt, :conn, NULL, \'\', \'[]\', :sua, \'sonarr\')',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':mt', $mediaTitleId, SQLITE3_INTEGER);
        $stmt->bindValue(':conn', $connectionId, SQLITE3_INTEGER);
        if ($servarrUpdatedAt === null) {
            $stmt->bindValue(':sua', null, SQLITE3_NULL);
        } else {
            $stmt->bindValue(':sua', $servarrUpdatedAt, SQLITE3_TEXT);
        }
        self::assertNotFalse($stmt->execute());
    }

    /** A work folder never resolves to a Servarr connection, even one its path row names. */
    public function testAWorkFolderPathResolvesNoServarrConnection(): void
    {
        $db = $this->createInMemoryDb();
        $db->exec("CREATE TABLE IF NOT EXISTS libraries (id INTEGER PRIMARY KEY, kind TEXT NOT NULL DEFAULT 'library')");
        $db->exec(
            'CREATE TABLE IF NOT EXISTS library_paths (id INTEGER PRIMARY KEY, library_id INTEGER NOT NULL, path TEXT NOT NULL,
                media_type TEXT, media_manager_connection_id INTEGER, deleted_at TEXT)',
        );
        self::assertTrue($db->exec('DROP TABLE connections'));
        $db->exec(
            "CREATE TABLE connections (id INTEGER PRIMARY KEY, config_key TEXT, name TEXT, type TEXT, address TEXT,
                port INTEGER, ssl INTEGER, base_url TEXT, api_key TEXT, enabled INTEGER, deleted_at TEXT)",
        );
        $db->exec("INSERT INTO connections VALUES (5, 'sonarr', 'Sonarr', 'sonarr', 'localhost', 8989, 0, '', 'key', 1, NULL)");
        $db->exec("INSERT INTO libraries VALUES (1, 'library'), (2, 'work_folder')");
        $db->exec("INSERT INTO library_paths VALUES (1, 1, '/media/Series', 'series', 5, NULL), (2, 2, '/downloads', 'unknown', 5, NULL)");

        $repository = $this->createRepository($db);

        self::assertSame(5, $repository->resolveMediaManagerConnectionForPath('/media/Series/Show')?->id);
        self::assertNull($repository->resolveMediaManagerConnectionForPath('/downloads/Show'));
        $db->exec("INSERT INTO library_paths VALUES (3, 1, '/media/Movies', 'movie', 5, NULL)");
        self::assertCount(2, $repository->getLibraryPathConnections()->getValue());
        self::assertSame(5, $repository->resolveMediaManagerConnectionForPath('/media/Movies/Film')?->id);
        self::assertNull($repository->resolveMediaManagerConnectionForPath('/media/Movies Extra/Film'));
    }

    public function testFindTitleByPathResolvesServarrTitleId(): void
    {
        $db = $this->createInMemoryDb();
        $this->insertMediaTitle($db, [
            'id'               => 301,
            'title_path'       => '/media/Series/Path Lookup Show (2024) {tvdb-333333}',
            'connection_id'    => 5,
            'servarr_title_id' => 999,
            'title'            => 'Path Lookup Show',
        ]);

        $repository = $this->createRepository($db);

        $result = $repository->findTitleByPath('/media/Series/Path Lookup Show (2024) {tvdb-333333}');
        self::assertTrue($result->isSuccess());
        $title = $result->getValue();
        self::assertNotNull($title);
        self::assertSame(301, $title['id']);
        self::assertSame(999, $title['servarr_title_id']);
        self::assertSame(5, $title['connection_id']);
    }

    /**
     * Scoped to one connection, because the caller may be about to DELETE this id.
     *
     * Unscoped, the `mediamanager_titles` row is whichever connection synced the title first
     * (`ORDER BY connection_id LIMIT 1`). Servarr ids are per-instance, so on the common
     * two-*arr setup (HD + 4K) that id is a perfectly valid id belonging to a *different*
     * title on the instance the caller actually resolved. Harmless for a read, and a
     * wrong title removed for a delete. A title synced only elsewhere must read as "not
     * synced here" instead, which is the answer that makes the caller do nothing.
     */
    public function testFindTitleByPathCanBeScopedToOneConnection(): void
    {
        $db = $this->createInMemoryDb();
        $path = '/media/Series/Two Instances Show (2024) {tvdb-555555}';
        $this->insertMediaTitle($db, [
            'id'               => 401,
            'title_path'       => $path,
            'connection_id'    => 5,
            'servarr_title_id' => 999,
            'title'            => 'Two Instances Show',
        ]);
        $db->exec(
            'INSERT INTO mediamanager_titles (media_title_id, connection_id, remote_id, title, tags_json, service)
             VALUES (401, 9, 777, \'Two Instances Show\', \'[]\', \'sonarr\')',
        );

        $repository = $this->createRepository($db);

        $scopedToNine = $repository->findTitleByPath($path, 9)->getValue();
        self::assertNotNull($scopedToNine);
        self::assertSame(777, $scopedToNine['servarr_title_id'], 'Connection 9 owns id 777, not 999.');
        self::assertSame(9, $scopedToNine['connection_id']);

        $scopedToFive = $repository->findTitleByPath($path, 5)->getValue();
        self::assertNotNull($scopedToFive);
        self::assertSame(999, $scopedToFive['servarr_title_id']);

        // The title exists, but not on connection 42. The row still comes back (the
        // media_titles match is real) with no servarr id, which every caller reads as
        // "never synced" and, for the removal, means "send nothing".
        $scopedToStranger = $repository->findTitleByPath($path, 42)->getValue();
        self::assertNotNull($scopedToStranger);
        self::assertSame(401, $scopedToStranger['id']);
        self::assertSame(0, $scopedToStranger['servarr_title_id']);

        // Unscoped keeps first-connection-wins, so the existing readers are unchanged.
        $unscoped = $repository->findTitleByPath($path)->getValue();
        self::assertNotNull($unscoped);
        self::assertSame(999, $unscoped['servarr_title_id']);
    }

    public function testFindTitleByPathNormalizesBackslashesAndTrailingSlash(): void
    {
        $db = $this->createInMemoryDb();
        $this->insertMediaTitle($db, [
            'id'         => 302,
            'title_path' => 'D:/media/Series/Slash Show (2024) {tvdb-444444}',
            'title'      => 'Slash Show',
        ]);

        $repository = $this->createRepository($db);

        $result = $repository->findTitleByPath('D:\\media\\Series\\Slash Show (2024) {tvdb-444444}\\');
        self::assertTrue($result->isSuccess());
        self::assertNotNull($result->getValue());
    }

    public function testFindTitleByPathReturnsNullWhenNoTitleMatches(): void
    {
        $db = $this->createInMemoryDb();
        $repository = $this->createRepository($db);

        $result = $repository->findTitleByPath('/media/Series/Does Not Exist (2024)');
        self::assertTrue($result->isSuccess());
        self::assertNull($result->getValue());
    }

    public function testUpdateTitlePathByIdWritesNewPath(): void
    {
        $db = $this->createInMemoryDb();
        $this->insertMediaTitle($db, [
            'id'         => 401,
            'title_path' => '/media/Series/Old Name (2024) {tvdb-555555}',
            'title'      => 'Old Name',
        ]);

        $repository = $this->createRepository($db);

        $result = $repository->updateTitlePathById(401, '/media/Series/New Name (2024) {tvdb-555555}', '2026-07-04T00:00:00Z');
        self::assertTrue($result->isSuccess());
        self::assertSame(1, $result->getValue());

        $queryResult = $db->query('SELECT title_path FROM media_titles WHERE id = 401');
        self::assertNotFalse($queryResult);
        $row = $queryResult->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);
        self::assertSame('/media/Series/New Name (2024) {tvdb-555555}', $row['title_path']);
    }

    public function testArtistFolderQueriesAndRerootsOnlyItsDirectAlbumTitles(): void
    {
        $db = $this->createInMemoryDb();
        $db->exec(
            "INSERT INTO media_titles (id, title_path, title, kind, updated_at) VALUES
                (501, '/Music/Artist/Album One', 'Album One', 'album', 'old'),
                (502, '/Music/Artist/Album Two', 'Album Two', 'album', 'old'),
                (503, '/Music/Artist/Album Two/Bonus', 'Bonus', 'album', 'old'),
                (504, '/Music/Other/Album', 'Other', 'album', 'old'),
                (505, '/Music/Artist/Video', 'Video', 'movie', 'old')",
        );
        $repository = $this->createRepository($db);

        $children = $repository->findAlbumTitlePathsUnderFolder('/Music/Artist');

        self::assertTrue($children->isSuccess());
        self::assertSame(
            ['/Music/Artist/Album One', '/Music/Artist/Album Two'],
            $children->getValue(),
        );

        $updated = $repository->updateAlbumTitlePathsUnderFolder(
            '/Music/Artist',
            '/Music/New Artist',
            '2026-08-29 12:00:00',
        );

        self::assertTrue($updated->isSuccess());
        self::assertSame(3, $updated->getValue(), 'all descendant album title paths move');
        self::assertSame(
            '/Music/New Artist/Album One',
            $db->querySingle('SELECT title_path FROM media_titles WHERE id = 501'),
        );
        self::assertSame(
            '/Music/Other/Album',
            $db->querySingle('SELECT title_path FROM media_titles WHERE id = 504'),
        );
        self::assertSame(
            '/Music/Artist/Video',
            $db->querySingle('SELECT title_path FROM media_titles WHERE id = 505'),
        );
    }

    /** An album whose new folder another title holds keeps its path, and the other albums of the artist move. */
    public function testOneAlbumWhoseNewFolderIsTakenDoesNotKeepTheOthers(): void
    {
        $db = $this->createInMemoryDb();
        $db->exec('CREATE UNIQUE INDEX idx_media_titles_title_path ON media_titles(title_path)');
        $db->exec(
            "INSERT INTO media_titles (id, title_path, title, kind, updated_at) VALUES
                (501, '/Music/Artist/Album One', 'Album One', 'album', 'old'),
                (502, '/Music/Artist/Album Two', 'Album Two', 'album', 'old'),
                (503, '/Music/New Artist/Album One', 'Album One', 'album', 'old')",
        );
        $repository = $this->createRepository($db);

        $moved = $repository->updateAlbumTitlePathsUnderFolder('/Music/Artist', '/Music/New Artist', '2026-12-20 12:00:00');

        self::assertTrue($moved->isSuccess(), $moved->getMessage());
        self::assertSame(1, $moved->getValue());
        self::assertSame(['/Music/Artist/Album One'], $repository->findAlbumTitlePathsUnderFolder('/Music/Artist')->getValue());
        self::assertSame('/Music/New Artist/Album Two', $db->querySingle('SELECT title_path FROM media_titles WHERE id = 502'));
    }

    public function testCarryOverFileCopiesMetadataToNewMediaFileId(): void
    {
        $db = $this->createInMemoryDb();
        $this->createServarrFilesTable($db);
        $this->insertServarrFile($db, 10, servarrFileId: 555, qualityName: 'WEBDL-1080p');

        $repository = $this->createRepository($db);

        // A rename minted media_file 20 for the same content; carry the metadata across.
        $result = $repository->carryOverFile(10, 20, '2026-07-07T00:00:00Z');
        self::assertTrue($result->isSuccess());
        self::assertSame(1, $result->getValue());

        $carried = $repository->findFileByMediaFileId(20);
        self::assertNotNull($carried);
        self::assertSame('555', $carried->remoteFileId);
        self::assertSame('WEBDL-1080p', $carried->qualityName);
        self::assertSame([2, 1], $carried->customFormats, 'the custom formats ride along in their order');
        self::assertSame('2026-07-07T00:00:00Z', $carried->createdAt);
        // The source row is left intact (the old media_file row is soft-deleted elsewhere).
        self::assertNotNull($repository->findFileByMediaFileId(10));
    }

    public function testCarryOverFileIsNoOpWhenSourceHasNoRow(): void
    {
        $db = $this->createInMemoryDb();
        $this->createServarrFilesTable($db);

        $repository = $this->createRepository($db);

        $result = $repository->carryOverFile(10, 20, '2026-07-07T00:00:00Z');
        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
        self::assertNull($repository->findFileByMediaFileId(20));
    }

    public function testCarryOverFileDoesNotOverwriteExistingDestination(): void
    {
        $db = $this->createInMemoryDb();
        $this->createServarrFilesTable($db);
        $this->insertServarrFile($db, 10, servarrFileId: 555, qualityName: 'WEBDL-1080p');
        $this->insertServarrFile($db, 20, servarrFileId: 999, qualityName: 'Bluray-2160p');

        $repository = $this->createRepository($db);

        $result = $repository->carryOverFile(10, 20, '2026-07-07T00:00:00Z');
        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());

        // Destination is untouched. The fresher row wins, self-healing is preserved.
        $existing = $repository->findFileByMediaFileId(20);
        self::assertNotNull($existing);
        self::assertSame('999', $existing->remoteFileId);
    }

    public function testCarryOverFileRejectsEqualOrInvalidIds(): void
    {
        $db = $this->createInMemoryDb();
        $this->createServarrFilesTable($db);
        $this->insertServarrFile($db, 10, servarrFileId: 555, qualityName: 'WEBDL-1080p');

        $repository = $this->createRepository($db);

        self::assertSame(0, $repository->carryOverFile(10, 10, '2026-07-07T00:00:00Z')->getValue());
        self::assertSame(0, $repository->carryOverFile(0, 20, '2026-07-07T00:00:00Z')->getValue());
        self::assertSame(0, $repository->carryOverFile(10, 0, '2026-07-07T00:00:00Z')->getValue());
    }

    public function testUpsertFileRecordsItsConnectionAndService(): void
    {
        $db = $this->createInMemoryDb();
        $this->createServarrFilesTable($db);
        $db->exec("UPDATE connections SET type = 'radarr' WHERE id = 3");
        $repository = $this->createRepository($db);

        $repository->upsertFile(10, 3, ['remote_file_id' => '555'], '2026-07-07T00:00:00Z');

        $row = $repository->findFileByMediaFileId(10);
        self::assertNotNull($row);
        self::assertSame(3, $row->connectionId);
        self::assertSame('radarr', $row->service);
        self::assertSame('555', $row->remoteFileId);
    }

    public function testUpsertFileStoresTheCustomFormatsInTheirOrder(): void
    {
        $db = $this->createInMemoryDb();
        $this->createServarrFilesTable($db);
        $repository = $this->createRepository($db);

        $repository->upsertFile(10, 1, ['remote_file_id' => '555', 'custom_formats' => [3, 1]], '2026-07-07T00:00:00Z');
        $row = $repository->findFileByMediaFileId(10);
        self::assertNotNull($row);
        self::assertSame([3, 1], $row->customFormats);

        // A re-sync replaces the list, and an id the catalog does not hold is skipped.
        $repository->upsertFile(10, 1, ['remote_file_id' => '555', 'custom_formats' => [2, 99]], '2026-07-08T00:00:00Z');
        $updated = $repository->findFileByMediaFileId(10);
        self::assertNotNull($updated);
        self::assertSame([2], $updated->customFormats);
        self::assertSame(1, (int) $db->querySingle('SELECT COUNT(*) FROM mediamanager_file_custom_formats'));

        $repository->upsertFile(10, 1, ['remote_file_id' => '555'], '2026-07-09T00:00:00Z');
        $cleared = $repository->findFileByMediaFileId(10);
        self::assertNotNull($cleared);
        self::assertSame([], $cleared->customFormats);
    }

    /** A re-sync that brings the same list, in the same order, deletes and inserts nothing. */
    public function testUpsertFileLeavesAnUnchangedCustomFormatListAlone(): void
    {
        $db = $this->createInMemoryDb();
        $this->createServarrFilesTable($db);
        $repository = $this->createRepository($db);
        $repository->upsertFile(10, 1, ['remote_file_id' => '555', 'custom_formats' => [3, 1]], '2026-07-07T00:00:00Z');
        $db->exec('CREATE TABLE deleted_links (n INTEGER)');
        $db->exec('CREATE TRIGGER count_deleted_links AFTER DELETE ON mediamanager_file_custom_formats BEGIN INSERT INTO deleted_links VALUES (1); END');

        $repository->upsertFile(10, 1, ['remote_file_id' => '555', 'custom_formats' => [3, 1]], '2026-07-08T00:00:00Z');
        self::assertSame(0, (int) $db->querySingle('SELECT COUNT(*) FROM deleted_links'));

        $repository->upsertFile(10, 1, ['remote_file_id' => '555', 'custom_formats' => [1, 3]], '2026-07-09T00:00:00Z');
        self::assertSame(2, (int) $db->querySingle('SELECT COUNT(*) FROM deleted_links'), 'a new order is a new list');
        $row = $repository->findFileByMediaFileId(10);
        self::assertNotNull($row);
        self::assertSame([1, 3], $row->customFormats);
    }

    public function testUpsertFilePersistsEdition(): void
    {
        $db = $this->createInMemoryDb();
        $this->createServarrFilesTable($db);
        $repository = $this->createRepository($db);

        // The edition (e.g. Radarr's "Director's Cut") must round-trip. The previous
        // INSERT dropped the column entirely, leaving mediamanager_files.edition always NULL.
        $repository->upsertFile(10, 1, [
            'remote_file_id' => '555',
            'edition'         => "Director's Cut",
        ], '2026-07-07T00:00:00Z');

        $row = $repository->findFileByMediaFileId(10);
        self::assertNotNull($row);
        self::assertSame("Director's Cut", $row->edition);
        // The row's own primary key, not the media_file_id: the table's first column is
        // `id AUTOINCREMENT`, so a hydrated record carries the id the insert minted.
        self::assertSame(1, $row->id);
        self::assertSame(10, $row->mediaFileId);

        // A re-sync with a changed edition overwrites it (ON CONFLICT DO UPDATE).
        $repository->upsertFile(10, 1, [
            'remote_file_id' => '555',
            'edition'         => 'Extended Cut',
        ], '2026-07-08T00:00:00Z');
        $updated = $repository->findFileByMediaFileId(10);
        self::assertNotNull($updated);
        self::assertSame('Extended Cut', $updated->edition);
    }

    public function testCarryOverFileCarriesEdition(): void
    {
        $db = $this->createInMemoryDb();
        $this->createServarrFilesTable($db);
        $repository = $this->createRepository($db);
        $repository->upsertFile(10, 1, ['remote_file_id' => '555', 'edition' => 'Unrated'], '2026-07-07T00:00:00Z');

        // A rename mints media_file 20; the edition must ride along with the rest.
        $result = $repository->carryOverFile(10, 20, '2026-07-08T00:00:00Z');
        self::assertTrue($result->isSuccess());
        self::assertSame(1, $result->getValue());

        $carried = $repository->findFileByMediaFileId(20);
        self::assertNotNull($carried);
        self::assertSame('Unrated', $carried->edition);
    }

    public function testUpsertEpisodeWritesMonitoredAbsoluteNumberAndSummary(): void
    {
        $db = $this->createInMemoryDb();
        $this->createEpisodeTables($db);
        $db->exec("INSERT INTO media_titles (id, title_path, title) VALUES (1, '/lib/Show', 'Show')");
        // The canonical ordinals exist because the scan found a file for S01E03.
        // upsertEpisode decorates them, it never mints them (see the match-only tests below).
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 1, 'n', 'n')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (88, 10, 1, 3, 'n', 'n')");

        $this->createRepository($db)->upsertEpisode(1, 2, [
            'remote_id' => 55, 'season' => 1, 'episode' => 3,
            'name' => 'Pilot', 'duration' => 2520.0, 'air_date' => '2024-01-01',
            'monitored' => true, 'absolute_number' => 12, 'summary' => 'An episode.', 'remote_file_id' => 2026,
        ], '2026-07-10 00:00:00');

        $res = $db->query('SELECT monitored, absolute_number, remote_file_id, (SELECT value FROM shared_strings WHERE id = summary_id) AS summary FROM mediamanager_entries');
        self::assertNotFalse($res);
        $row = $res->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);
        self::assertSame(1, $row['monitored']);
        self::assertSame(12, $row['absolute_number']);
        self::assertSame(2026, $row['remote_file_id'], 'The record of the file Sonarr has on the episode, which places a file Sonarr manages (567 1).');
        self::assertSame('An episode.', $row['summary']);
        self::assertNull(
            $db->querySingle('SELECT absolute_number FROM media_entries WHERE id = 88'),
            'the match-only Lidarr path must not copy track ordinals onto canonical episodes',
        );
    }

    public function testUpsertVolumeAndFindVolumeId(): void
    {
        $db = $this->createInMemoryDb();
        $this->createEpisodeTables($db);
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 1, 'n', 'n')");

        $repo = $this->createRepository($db);
        // findVolumeId returns the existing volume and 0 for a season with no canonical volume.
        self::assertSame(10, $repo->findVolumeId(1, 1));
        self::assertSame(0, $repo->findVolumeId(1, 99));

        $repo->upsertVolume(10, 2, true, '2026-07-10 00:00:00');
        $res = $db->query('SELECT monitored FROM mediamanager_volumes WHERE media_volume_id = 10 AND connection_id = 2');
        self::assertNotFalse($res);
        $row = $res->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);
        self::assertSame(1, $row['monitored']);
    }

    // Match-only is the DEFAULT: no identity for a file we don't have
    //
    // Sonarr opts into creation with $createIdentity (covered further below); every
    // other caller, music above all, keeps the behavior asserted here. A Lidarr
    // discography would otherwise mint an entry for every track of every album an
    // artist ever released.

    /**
     * upsertEpisode find-or-create of both the volume and the entry for EVERY
     * caller minted a media_entries row for every episode/track the API
     * reported. Tens of thousands of phantom series entries and 876 music ones, none reachable from
     * any file. Both halves are asserted: no canonical row appears, and no satellite
     * row is written against a canonical row that does not exist.
     */
    public function testUpsertEpisodeCreatesNoCanonicalVolumeOrEntry(): void
    {
        $db = $this->createInMemoryDb();
        $this->createEpisodeTables($db);
        $db->exec("INSERT INTO media_titles (id, title_path, title) VALUES (1, '/lib/Show', 'Show')");

        $this->createRepository($db)->upsertEpisode(1, 2, [
            'remote_id' => 55, 'season' => 1, 'episode' => 3, 'name' => 'Unowned',
        ], '2026-07-10 00:00:00');

        self::assertSame(0, (int) $db->querySingle('SELECT COUNT(*) FROM media_volumes'), 'no phantom volume');
        self::assertSame(0, (int) $db->querySingle('SELECT COUNT(*) FROM media_entries'), 'no phantom entry');
        self::assertSame(0, (int) $db->querySingle('SELECT COUNT(*) FROM mediamanager_entries'), 'nothing to decorate');
    }

    /**
     * The volume half specifically: a season whose volume exists but whose episode entry
     * does not must still create nothing. (Mutating findEntryId back to a creator makes
     * this fail while the test above still passes, so both are needed.)
     */
    public function testUpsertEpisodeCreatesNoEntryWhenOnlyTheVolumeExists(): void
    {
        $db = $this->createInMemoryDb();
        $this->createEpisodeTables($db);
        $db->exec("INSERT INTO media_titles (id, title_path, title) VALUES (1, '/lib/Show', 'Show')");
        // We own S01E01, so the volume exists, but not E09.
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 1, 'n', 'n')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (88, 10, 1, 1, 'n', 'n')");

        $this->createRepository($db)->upsertEpisode(1, 2, [
            'remote_id' => 99, 'season' => 1, 'episode' => 9, 'name' => 'Unowned',
        ], '2026-07-10 00:00:00');

        self::assertSame(1, (int) $db->querySingle('SELECT COUNT(*) FROM media_entries'), 'the unowned episode minted nothing');
        self::assertSame(0, (int) $db->querySingle('SELECT COUNT(*) FROM mediamanager_entries'));
    }

    /** An existing entry is still decorated. The fix must not break the normal path. */
    public function testUpsertEpisodeDecoratesAnEntryWeAlreadyHold(): void
    {
        $db = $this->createInMemoryDb();
        $this->createEpisodeTables($db);
        $db->exec("INSERT INTO media_titles (id, title_path, title) VALUES (1, '/lib/Show', 'Show')");
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 4, 'n', 'n')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (88, 10, 1, 5, 'n', 'n')");

        $this->createRepository($db)->upsertEpisode(1, 2, [
            'remote_id' => 55, 'season' => 4, 'episode' => 5, 'name' => 'Owned',
        ], '2026-07-10 00:00:00');

        $row = $db->query('SELECT media_entry_id, title FROM mediamanager_entries');
        self::assertNotFalse($row);
        $satellite = $row->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($satellite);
        self::assertSame(88, $satellite['media_entry_id']);
        self::assertSame('Owned', $satellite['title']);
        self::assertSame(1, (int) $db->querySingle('SELECT COUNT(*) FROM media_entries'), 'no duplicate entry');
    }

    // $createIdentity: Sonarr may mint identity for an episode with no file
    //
    // This is what makes "Entries Missing" / "Completion %" mean anything: they are
    // title_entries − title_filled, so while media_entries could only hold entries that
    // had files, every title read 0 missing and 100% complete.

    public function testUpsertEpisodeCreatesVolumeAndEntryWhenIdentityCreationIsAllowed(): void
    {
        $db = $this->createInMemoryDb();
        $this->createEpisodeTables($db);
        $db->exec("INSERT INTO media_titles (id, title_path, title) VALUES (1, '/lib/Show', 'Show')");

        $this->createRepository($db)->upsertEpisode(1, 2, [
            'remote_id' => 55, 'season' => 2, 'episode' => 7, 'name' => 'Unaired',
            'air_date' => '2027-01-01T00:00:00Z', 'monitored' => true,
            'absolute_number' => 107,
        ], '2026-07-10 00:00:00', true);

        self::assertSame(1, (int) $db->querySingle('SELECT COUNT(*) FROM media_volumes'));
        self::assertSame(2, (int) $db->querySingle('SELECT number FROM media_volumes'));
        self::assertSame(1, (int) $db->querySingle('SELECT COUNT(*) FROM media_entries'));
        self::assertSame(7, (int) $db->querySingle('SELECT number FROM media_entries'));
        self::assertSame(107, (int) $db->querySingle('SELECT absolute_number FROM media_entries'));

        // The satellite decorates the entry it just created.
        $satellite = $db->querySingle('SELECT title FROM mediamanager_entries', true);
        self::assertIsArray($satellite);
        self::assertSame('Unaired', $satellite['title']);
    }

    public function testSonarrAbsoluteNumberOverwritesFilenameValueAndClearsInvalidValue(): void
    {
        $db = $this->createInMemoryDb();
        $this->createEpisodeTables($db);
        $db->exec("INSERT INTO media_titles (id, title_path, title) VALUES (1, '/lib/Show', 'Show')");
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 1, 'n', 'n')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, absolute_number, created_at, updated_at) VALUES (88, 10, 1, 3, 999, 'n', 'n')");
        $repository = $this->createRepository($db);

        $repository->upsertEpisode(1, 2, [
            'remote_id' => 55,
            'season' => 1,
            'episode' => 3,
            'absolute_number' => 12,
        ], '2026-07-10 00:00:00', true);
        self::assertSame(12, (int) $db->querySingle('SELECT absolute_number FROM media_entries WHERE id = 88'));

        $repository->upsertEpisode(1, 2, [
            'remote_id' => 55,
            'season' => 1,
            'episode' => 3,
            'absolute_number' => 0,
        ], '2026-07-11 00:00:00', true);
        self::assertNull($db->querySingle('SELECT absolute_number FROM media_entries WHERE id = 88'));
    }

    /**
     * A file-less entry stays file-less: creation touches the volume/entry ordinals and
     * nothing below them. An item would claim the episode has a file.
     */
    public function testCreatedEntryIsNotLinkedToAnyItem(): void
    {
        $db = $this->createInMemoryDb();
        $this->createEpisodeTables($db);
        $db->exec('CREATE TABLE media_entry_items (id INTEGER PRIMARY KEY AUTOINCREMENT, media_title_id INTEGER, media_entry_id INTEGER, media_item_id INTEGER, position INTEGER)');
        $db->exec("INSERT INTO media_titles (id, title_path, title) VALUES (1, '/lib/Show', 'Show')");

        $this->createRepository($db)->upsertEpisode(1, 2, [
            'remote_id' => 55, 'season' => 1, 'episode' => 1, 'name' => 'Unaired',
        ], '2026-07-10 00:00:00', true);

        self::assertSame(1, (int) $db->querySingle('SELECT COUNT(*) FROM media_entries'));
        self::assertSame(0, (int) $db->querySingle('SELECT COUNT(*) FROM media_entry_items'));
    }

    /** Re-syncing the same series must decorate, never duplicate. */
    public function testUpsertEpisodeWithIdentityCreationIsIdempotent(): void
    {
        $db = $this->createInMemoryDb();
        $this->createEpisodeTables($db);
        $db->exec("INSERT INTO media_titles (id, title_path, title) VALUES (1, '/lib/Show', 'Show')");
        $repository = $this->createRepository($db);

        $payload = ['remote_id' => 55, 'season' => 2, 'episode' => 7, 'name' => 'First'];
        $repository->upsertEpisode(1, 2, $payload, '2026-07-10 00:00:00', true);
        $repository->upsertEpisode(1, 2, ['remote_id' => 55, 'season' => 2, 'episode' => 7, 'name' => 'Renamed'], '2026-07-11 00:00:00', true);

        self::assertSame(1, (int) $db->querySingle('SELECT COUNT(*) FROM media_volumes'));
        self::assertSame(1, (int) $db->querySingle('SELECT COUNT(*) FROM media_entries'));
        self::assertSame(1, (int) $db->querySingle('SELECT COUNT(*) FROM mediamanager_entries'));
        self::assertSame('Renamed', $db->querySingle('SELECT title FROM mediamanager_entries'));
    }

    /**
     * A newly created entry must reuse the volume an owned episode already established,
     * not start a parallel one. The season is shared between what we hold and what we
     * don't.
     */
    public function testCreatedEntryJoinsTheExistingVolumeForItsSeason(): void
    {
        $db = $this->createInMemoryDb();
        $this->createEpisodeTables($db);
        $db->exec("INSERT INTO media_titles (id, title_path, title) VALUES (1, '/lib/Show', 'Show')");
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 1, 'n', 'n')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (88, 10, 1, 1, 'n', 'n')");

        $this->createRepository($db)->upsertEpisode(1, 2, [
            'remote_id' => 99, 'season' => 1, 'episode' => 9, 'name' => 'Not downloaded',
        ], '2026-07-10 00:00:00', true);

        self::assertSame(1, (int) $db->querySingle('SELECT COUNT(*) FROM media_volumes'), 'no parallel volume for the same season');
        self::assertSame(2, (int) $db->querySingle('SELECT COUNT(*) FROM media_entries'));
        self::assertSame(10, (int) $db->querySingle('SELECT media_volume_id FROM media_entries WHERE number = 9'));
    }

    /**
     * findOrCreateVolumeId backs the seasons sync, which must be able to record
     * `monitored` for a season Sonarr announced but that holds no episodes at all.
     */
    public function testFindOrCreateVolumeIdCreatesAnEmptySeason(): void
    {
        $db = $this->createInMemoryDb();
        $this->createEpisodeTables($db);
        $db->exec("INSERT INTO media_titles (id, title_path, title) VALUES (1, '/lib/Show', 'Show')");
        $repository = $this->createRepository($db);

        $created = $repository->findOrCreateVolumeId(1, 5, '2026-07-10 00:00:00');
        self::assertGreaterThan(0, $created);
        self::assertSame($created, $repository->findOrCreateVolumeId(1, 5, '2026-07-10 00:00:00'), 'second call reuses');
        self::assertSame(1, (int) $db->querySingle('SELECT COUNT(*) FROM media_volumes'));
    }

    private function createEpisodeTables(SqliteConnection $db): void
    {
        $db->exec('CREATE TABLE media_volumes (id INTEGER PRIMARY KEY AUTOINCREMENT, media_title_id INTEGER, number INTEGER, name TEXT, created_at TEXT, updated_at TEXT, edition TEXT NOT NULL DEFAULT \'\', UNIQUE(media_title_id, edition, number))');
        $db->exec('CREATE TABLE media_entries (id INTEGER PRIMARY KEY AUTOINCREMENT, media_volume_id INTEGER, media_title_id INTEGER, number INTEGER, absolute_number INTEGER, name TEXT, duration REAL, release_date TEXT, created_at TEXT, updated_at TEXT, UNIQUE(media_volume_id, number))');
        $db->exec('CREATE TABLE mediamanager_entries (id INTEGER PRIMARY KEY AUTOINCREMENT, media_entry_id INTEGER, connection_id INTEGER, service TEXT NOT NULL, remote_id TEXT, title TEXT, release_date TEXT, duration REAL, monitored INTEGER, absolute_number INTEGER, summary_id INTEGER, explicit INTEGER, musicbrainz_track_id TEXT, musicbrainz_recording_id TEXT, remote_updated_at TEXT, created_at TEXT, updated_at TEXT, volume_number INTEGER, entry_number INTEGER, remote_file_id INTEGER, UNIQUE(media_entry_id, connection_id))');
        $db->exec('CREATE TABLE mediamanager_volumes (id INTEGER PRIMARY KEY AUTOINCREMENT, media_volume_id INTEGER, connection_id INTEGER, service TEXT NOT NULL, monitored INTEGER, created_at TEXT, updated_at TEXT, volume_number INTEGER, episode_file_count INTEGER, total_episode_count INTEGER, size_on_disk INTEGER, UNIQUE(media_volume_id, connection_id))');
        foreach (SharedStrings::DDL as $sql) {
            $db->exec($sql);
        }
    }

    /**
     * The `mediamanager_files` table exactly as {@see \App\Core\Database\Schema\CurrentSchema}
     * builds it, column order included.
     *
     * Three details are required rather than cosmetic:
     *
     * - `id` is the primary key, so `media_file_id` uniqueness comes from
     * `idx_mediamanager_files_media_file_id` instead. That index is what
     * {@see \App\MediaManager\Repositories\MediaManagerSatelliteRepository::upsertFile()}'s
     * `ON CONFLICT(media_file_id)` resolves against in production; a fixture that made
     * `media_file_id` the primary key satisfied the upsert for the wrong reason.
     * - The column order is the order `SELECT *` returns, which
     * {@see \App\MediaManager\Models\MediaManagerFileRecord::toArray()} mirrors for the diagnostic
     * XML dump.
     * - The rows this fixture holds have no `media_files` parent, so the foreign key is
     * inert: SQLite enforces one only under `PRAGMA foreign_keys = ON`, which this
     * in-memory connection does not set. It is declared anyway so the fixture cannot
     * drift from the schema it is standing in for.
     */
    private function createServarrFilesTable(SqliteConnection $db): void
    {
        $db->exec(
            'CREATE TABLE mediamanager_files (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_file_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                remote_file_id TEXT NOT NULL,
                remote_added_at TEXT,
                release_group TEXT,
                languages_json TEXT,
                quality_name TEXT,
                quality_source TEXT,
                quality_resolution INTEGER,
                custom_format_score INTEGER,
                quality_cutoff_not_met INTEGER NOT NULL DEFAULT 0,
                edition TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY(media_file_id) REFERENCES media_files(id)
            )',
        );
        $db->exec('CREATE UNIQUE INDEX idx_mediamanager_files_media_file_id ON mediamanager_files(media_file_id)');
        $db->exec(
            'CREATE TABLE mediamanager_custom_formats (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                connection_id INTEGER NOT NULL,
                remote_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                include_when_renaming INTEGER NOT NULL DEFAULT 0,
                UNIQUE(connection_id, remote_id)
            )',
        );
        $db->exec(
            'CREATE TABLE mediamanager_file_custom_formats (
                mediamanager_file_id INTEGER NOT NULL,
                mediamanager_custom_format_id INTEGER NOT NULL,
                position INTEGER NOT NULL,
                PRIMARY KEY (mediamanager_file_id, mediamanager_custom_format_id)
            )',
        );
        // Connection 1 knows the formats 1, 2 and 3.
        $db->exec("INSERT INTO mediamanager_custom_formats (connection_id, remote_id, name) VALUES (1, 1, 'x265'), (1, 2, 'HDR'), (1, 3, 'AMZN')");
    }

    private function insertServarrFile(SqliteConnection $db, int $mediaFileId, int $servarrFileId, string $qualityName): void
    {
        $stmt = $db->prepare(
            'INSERT INTO mediamanager_files
                (media_file_id, remote_file_id, remote_added_at, release_group, languages_json,
                 quality_name, quality_source, quality_resolution,
                 custom_format_score, quality_cutoff_not_met, created_at, updated_at, connection_id, service)
             VALUES
                (:media_file_id, :servarr_file_id, :date_added, :release_group, :languages,
                 :quality_name, :quality_source, :quality_resolution,
                 :custom_format_score, :quality_cutoff_not_met, :created_at, :updated_at, 1, \'sonarr\')',
        );
        self::assertNotFalse($stmt, 'Failed to prepare insertServarrFile statement');

        $stmt->bindValue(':media_file_id', $mediaFileId, SQLITE3_INTEGER);
        $stmt->bindValue(':servarr_file_id', $servarrFileId, SQLITE3_INTEGER);
        $stmt->bindValue(':date_added', '2026-01-01T00:00:00Z', SQLITE3_TEXT);
        $stmt->bindValue(':release_group', 'GRP', SQLITE3_TEXT);
        $stmt->bindValue(':languages', '["English"]', SQLITE3_TEXT);
        $stmt->bindValue(':quality_name', $qualityName, SQLITE3_TEXT);
        $stmt->bindValue(':quality_source', 'web', SQLITE3_TEXT);
        $stmt->bindValue(':quality_resolution', 1080, SQLITE3_INTEGER);
        $stmt->bindValue(':custom_format_score', 25, SQLITE3_INTEGER);
        $stmt->bindValue(':quality_cutoff_not_met', 0, SQLITE3_INTEGER);
        $stmt->bindValue(':created_at', '2026-01-01T00:00:00Z', SQLITE3_TEXT);
        $stmt->bindValue(':updated_at', '2026-01-01T00:00:00Z', SQLITE3_TEXT);

        $result = $stmt->execute();
        self::assertNotFalse($result);
        // The file holds the formats 2 and 1, in that order.
        $db->exec('INSERT INTO mediamanager_file_custom_formats (mediamanager_file_id, mediamanager_custom_format_id, position)
            SELECT id, 2, 1 FROM mediamanager_files WHERE media_file_id = ' . $mediaFileId . '
            UNION ALL SELECT id, 1, 2 FROM mediamanager_files WHERE media_file_id = ' . $mediaFileId);
    }

    public function testFindMusicArtistFoldersReturnsAlbumParentsOnly(): void
    {
        $db = $this->createInMemoryDb();
        // Two albums by one artist plus a credited-artist folder. The distinct *parents*
        // are what the Lidarr probe orders itself by, not the album folders.
        $db->exec("INSERT INTO media_titles (id, title_path, kind) VALUES
            (1, '/media/Music/A\$AP Ferg/Trap Lord (2013)', 'album'),
            (2, '/media/Music/A\$AP Ferg/Always Strive (2016)', 'album'),
            (3, '/media/Music/A\$AP Ferg feat. Future/Single (2016)', 'album'),
            (4, '/media/Movies/Example (2020)', 'movie'),
            (5, '/media/Series/Show (2021)', 'series'),
            (6, '/media/Unknown/Thing', NULL)");

        $folders = $this->createRepository($db)->findMusicArtistFolders();

        self::assertSame(
            ['/media/Music/A$AP Ferg', '/media/Music/A$AP Ferg feat. Future'],
            array_keys($folders),
            'album parents only, deduplicated; movies, series and untyped rows excluded',
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function assertRequiredSyncFieldsPresent(array $row, string $queryLabel): void
    {
        $requiredFields = [
            // Query identity/scope fields
            'id',
            'title_path',
            'remote_updated_at',
            // Fields used by ServarrSyncService::titleDataHasChanged()/getChangedTitleDiffs()
            'connection_id',
            'remote_id',
            'tags',
            'title',
            'release_date',
            'release_year',
            'original_language',
            'status',
            'duration',
            'tvdb_id',
            'tmdb_id',
            'imdb_id',
            'slug',
            'certification',
            'genres',
            // Local (file-tag) identity the Lidarr artist resolver matches on when the
            // folder name cannot be matched to a Lidarr artist path.
            'musicbrainz_artist_id',
            // The release group id the resolver's release group tier asks Lidarr by.
            'musicbrainz_release_group_id',
        ];

        foreach ($requiredFields as $field) {
            self::assertArrayHasKey(
                $field,
                $row,
                $queryLabel . ' must include "' . $field . '" for Servarr sync diff checks.',
            );
        }
    }

    // The album↔title join is EXACT path equality

    /**
     * The join of the whole Lidarr sync, and the one shape this codebase
     * keeps getting wrong: a path that merely shares a prefix with a tracked file must not
     * match it.
     *
     * `syncLidarrArtists()` groups trackfiles by `albumId` and pins each group to a local
     * `media_title` through this method. Album folder names drift, file paths do not. A
     * join that widened to a prefix would file `.../01 Track.flac.bak`, `.../01 Track.flacX`
     * or a sibling directory's file under the wrong album, and the wrong album's metadata
     * is invisible: every column still fills, just with another record's values.
     *
     * The same family as PathNormalizer's `pathsOverlap()` and PathMapper's separator
     * test. A silent prefix miss, arrived at from the matching side.
     */
    public function testFindTitleIdAmongFilePathsMatchesWholePathsOnly(): void
    {
        $db = $this->createInMemoryDb();
        $this->createFileChainTables($db);
        $this->insertMediaTitle($db, ['id' => 100, 'title_path' => '/music/M2M/Shades of Purple']);
        $this->insertMediaTitle($db, ['id' => 200, 'title_path' => '/music/M2M/Shades of Purple Deluxe']);
        $db->exec("INSERT INTO media_items (id, media_title_id) VALUES (1, 100), (2, 200)");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, deleted_at) VALUES (1, 1, '/music/M2M/Shades of Purple/01 Track.flac', NULL)");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, deleted_at) VALUES (2, 2, '/music/M2M/Shades of Purple Deluxe/01 Track.flac', NULL)");
        $repository = $this->createRepository($db);

        self::assertSame(
            100,
            $repository->findTitleIdAmongFilePaths(['/music/M2M/Shades of Purple/01 Track.flac'])->getValue(),
            'the whole path resolves to its own title',
        );
        // A proper prefix of a stored path.
        self::assertSame(0, $repository->findTitleIdAmongFilePaths(['/music/M2M/Shades of Purple/01 Track'])->getValue());
        // A stored path that is a proper prefix of the candidate.
        self::assertSame(0, $repository->findTitleIdAmongFilePaths(['/music/M2M/Shades of Purple/01 Track.flac.bak'])->getValue());
        // The directory alone. The shape a folder-name join would have used.
        self::assertSame(0, $repository->findTitleIdAmongFilePaths(['/music/M2M/Shades of Purple'])->getValue());
        // A sibling album whose folder name starts with the first one's.
        self::assertSame(
            200,
            $repository->findTitleIdAmongFilePaths(['/music/M2M/Shades of Purple Deluxe/01 Track.flac'])->getValue(),
            'the longer sibling resolves to itself, never to the album it is prefixed by',
        );
    }

    /**
     * The candidate list is what path mapping produces, and only ONE of its entries is
     * ever the real local path. A blank entry must not be asked about, and a soft-deleted
     * file must not answer.
     */
    public function testFindTitleIdAmongFilePathsDropsBlanksAndIgnoresDeletedFiles(): void
    {
        $db = $this->createInMemoryDb();
        $this->createFileChainTables($db);
        $this->insertMediaTitle($db, ['id' => 100, 'title_path' => '/music/M2M/Shades of Purple']);
        $this->insertMediaTitle($db, ['id' => 200, 'title_path' => '/music/M2M/The Big Room']);
        $db->exec("INSERT INTO media_items (id, media_title_id) VALUES (1, 100), (2, 200)");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, deleted_at) VALUES (1, 1, '/music/M2M/Shades of Purple/01 Track.flac', NULL)");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, deleted_at) VALUES (2, 2, '/music/M2M/The Big Room/01 Other.flac', '2026-01-01 00:00:00')");
        $repository = $this->createRepository($db);

        self::assertSame(
            100,
            $repository->findTitleIdAmongFilePaths(['', '/music/M2M/Shades of Purple/01 Track.flac', ''])->getValue(),
            'the blanks a mapper produced are dropped, and the real candidate still answers',
        );
        self::assertSame(
            0,
            $repository->findTitleIdAmongFilePaths(['/music/M2M/The Big Room/01 Other.flac'])->getValue(),
            'a soft-deleted file is not a live match',
        );

        $empty = $repository->findTitleIdAmongFilePaths(['', '']);
        self::assertSame(0, $empty->getValue());
        self::assertStringContainsString('No candidate paths', $empty->getMessage());
    }

    /** The tags' album artist ids come from live files only, one row per distinct value. */
    public function testTagAlbumArtistIdsAreReadFromTheLiveFilesOfEachTitle(): void
    {
        $db = $this->createInMemoryDb();
        $this->createFileChainTables($db);
        $db->exec('CREATE TABLE mediainfo_music_tags (media_file_id INTEGER PRIMARY KEY, musicbrainz_album_artist_id TEXT)');
        $db->exec('INSERT INTO media_items (id, media_title_id) VALUES (1, 100), (2, 200), (3, 300)');
        $db->exec(
            "INSERT INTO media_files (id, media_item_id, file_path, deleted_at) VALUES
             (1, 1, '/a/1.flac', NULL), (2, 1, '/a/2.flac', NULL), (3, 1, '/a/3.flac', NULL),
             (4, 2, '/b/1.flac', '2026-01-01 00:00:00'), (5, 3, '/c/1.flac', NULL)",
        );
        $db->exec(
            "INSERT INTO mediainfo_music_tags (media_file_id, musicbrainz_album_artist_id) VALUES
             (1, 'aaa'), (2, 'aaa'), (3, 'bbb / ccc'), (4, 'ddd'), (5, '')",
        );

        $ids = $this->createRepository($db)->findTagAlbumArtistIds([100, 200, 300, 0]);
        foreach ($ids as $titleId => $values) {
            sort($values);
            $ids[$titleId] = $values;
        }

        self::assertSame([100 => ['aaa', 'bbb / ccc']], $ids, 'a deleted file and a blank tag nominate nothing');
        self::assertSame([], $this->createRepository($db)->findTagAlbumArtistIds([]));
    }

    public function testUpsertCustomFormatsInsertsThenUpdatesNameAndFlag(): void
    {
        $db = $this->createCustomFormatDb();
        $repository = $this->createRepository($db);

        $repository->upsertServarrCustomFormats(1, [
            ['id' => 10, 'name' => 'AMZN', 'include_when_renaming' => 1],
        ]);
        self::assertSame(
            ['name' => 'AMZN', 'include_when_renaming' => 1],
            $this->customFormatRow($db, 10, 1),
        );

        $repository->upsertServarrCustomFormats(1, [
            ['id' => 10, 'name' => 'Amazon', 'include_when_renaming' => 0],
        ]);
        self::assertSame(
            ['name' => 'Amazon', 'include_when_renaming' => 0],
            $this->customFormatRow($db, 10, 1),
        );
    }

    public function testUpsertCustomFormatsWithoutTheFlagLeavesTheStoredFlagAlone(): void
    {
        $db = $this->createCustomFormatDb();
        $repository = $this->createRepository($db);

        $repository->upsertServarrCustomFormats(1, [
            ['id' => 10, 'name' => 'AMZN', 'include_when_renaming' => 1],
        ]);
        $repository->upsertServarrCustomFormats(1, [
            ['id' => 10, 'name' => 'AMZN'],
        ]);

        self::assertSame(
            ['name' => 'AMZN', 'include_when_renaming' => 1],
            $this->customFormatRow($db, 10, 1),
        );
    }

    public function testUpsertCustomFormatsWithoutTheFlagInsertsANewRowAtZero(): void
    {
        $db = $this->createCustomFormatDb();
        $repository = $this->createRepository($db);

        $repository->upsertServarrCustomFormats(1, [
            ['id' => 10, 'name' => 'AMZN'],
        ]);

        self::assertSame(
            ['name' => 'AMZN', 'include_when_renaming' => 0],
            $this->customFormatRow($db, 10, 1),
        );
    }

    public function testPruneCustomFormatsDeletesOnlyTheIdsThisConnectionNoLongerLists(): void
    {
        $db = $this->createCustomFormatDb();
        $repository = $this->createRepository($db);
        $repository->upsertServarrCustomFormats(1, [
            ['id' => 10, 'name' => 'AMZN'],
            ['id' => 11, 'name' => 'NF'],
        ]);
        $repository->upsertServarrCustomFormats(2, [['id' => 11, 'name' => 'NF']]);

        $repository->pruneServarrCustomFormats(1, [10]);

        self::assertSame(['name' => 'AMZN', 'include_when_renaming' => 0], $this->customFormatRow($db, 10, 1));
        self::assertSame(0, (int) $db->querySingle('SELECT COUNT(*) FROM mediamanager_custom_formats WHERE connection_id = 1 AND remote_id = 11'));
        self::assertSame(['name' => 'NF', 'include_when_renaming' => 0], $this->customFormatRow($db, 11, 2), 'another connection keeps its copy');

        $repository->pruneServarrCustomFormats(1, []);
        self::assertSame(0, (int) $db->querySingle('SELECT COUNT(*) FROM mediamanager_custom_formats WHERE connection_id = 1'), 'an empty catalog empties the connection');
    }

    /**
     * Two Sonarr instances both use tag id 5, for different tags. Each counts the titles of
     * its own connection, and a recount that finds nothing new writes nothing.
     */
    public function testATagCountsTheTitlesOfItsOwnConnection(): void
    {
        $db = $this->createTagCatalogDb();
        $db->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, tags_json) VALUES
            (10, 1, 'sonarr', '101', '[5,7]'), (11, 1, 'sonarr', '102', '[5]'), (12, 1, 'sonarr', '103', 'not json'),
            (10, 2, 'sonarr', '201', '[5]')");
        $repository = $this->createRepository($db);
        self::assertTrue($repository->upsertMediaTags(1, [['id' => 5, 'label' => 'anime'], ['id' => 7, 'label' => 'kids'], ['id' => 9, 'label' => 'unused']])->isSuccess());
        self::assertTrue($repository->upsertMediaTags(2, [['id' => 5, 'label' => 'uhd'], ['id' => 6, 'label' => 'other']])->isSuccess());

        $counted = $repository->refreshMediaTagTitleCounts(1);

        self::assertTrue($counted->isSuccess(), $counted->getMessage());
        self::assertSame(2, $counted->getValue());
        self::assertSame('1:5=2,1:7=1,1:9=0,2:5=0,2:6=0', $this->tagCounts($db));
        self::assertSame(0, $repository->refreshMediaTagTitleCounts(1)->getValue());

        self::assertTrue($repository->refreshMediaTagTitleCounts(2)->isSuccess());
        self::assertSame('1:5=2,1:7=1,1:9=0,2:5=1,2:6=0', $this->tagCounts($db));
    }

    /** The catalog write counts what it wrote and fails, naming the tag, when a write fails. */
    public function testATagCatalogWriteIsAResult(): void
    {
        $db = $this->createTagCatalogDb();
        $repository = $this->createRepository($db);

        $written = $repository->upsertMediaTags(1, [['id' => 5, 'label' => 'anime'], ['id' => 0, 'label' => 'no id'], ['id' => 7, 'label' => '']]);
        self::assertTrue($written->isSuccess(), $written->getMessage());
        self::assertSame(1, $written->getValue());

        $db->exec("CREATE TRIGGER refuse_tags BEFORE INSERT ON mediamanager_tags BEGIN SELECT RAISE(ABORT, 'refused'); END");
        $refused = $repository->upsertMediaTags(1, [['id' => 8, 'label' => 'kids']]);
        self::assertTrue($refused->isFailure());
        self::assertStringContainsString('kids', $refused->getMessage());
    }

    /** A prune keeps what the app still answers with, and never touches another connection. */
    public function testATagPruneDropsOnlyTheConnectionsUnlistedTags(): void
    {
        $db = $this->createTagCatalogDb();
        $repository = $this->createRepository($db);
        self::assertTrue($repository->upsertMediaTags(1, [['id' => 5, 'label' => 'anime'], ['id' => 7, 'label' => 'gone']])->isSuccess());
        self::assertTrue($repository->upsertMediaTags(2, [['id' => 7, 'label' => 'kept']])->isSuccess());

        $pruned = $repository->pruneMediaTags(1, ['5']);

        self::assertTrue($pruned->isSuccess(), $pruned->getMessage());
        self::assertSame(1, $pruned->getValue());
        self::assertSame('1:5=0,2:7=0', $this->tagCounts($db));

        self::assertTrue($repository->pruneMediaTags(1, [])->isSuccess());
        self::assertSame('2:7=0', $this->tagCounts($db), 'an empty catalog empties the connection');
    }

    /**
     * Roles are written only where they change, an empty set is stored as an object, and a
     * tag the connection does not hold writes nothing.
     */
    public function testTagRolesAreWrittenOnlyWhereTheyChange(): void
    {
        $db = $this->createDescribedTagDb();
        $repository = $this->createRepository($db);
        self::assertTrue($repository->upsertMediaTags(1, [['id' => 5, 'label' => 'anime'], ['id' => 7, 'label' => 'kids']])->isSuccess());
        self::assertTrue($repository->upsertMediaTags(2, [['id' => 5, 'label' => 'uhd']])->isSuccess());
        $roles = ['5' => ['release_profile' => [['id' => 1, 'name' => 'No x265'], ['id' => 2, 'name' => '']], 'indexer' => [['id' => 3, 'name' => 'Indexer']]], '7' => [], '99' => ['indexer' => [['id' => 4, 'name' => 'Missing']]]];

        $first = $repository->writeMediaTagRoles(1, $roles);
        $second = $repository->writeMediaTagRoles(1, $roles);

        self::assertSame([true, 1, true, 0], [$first->isSuccess(), $first->getValue(), $second->isSuccess(), $second->getValue()]);
        self::assertSame(
            '1:5={"release_profile":[{"id":1,"name":"No x265"},{"id":2,"name":""}],"indexer":[{"id":3,"name":"Indexer"}]},1:7={},2:5={}',
            $db->querySingle("SELECT group_concat(connection_id || ':' || remote_tag_id || '=' || roles_json, ',')
                                FROM (SELECT * FROM mediamanager_tags ORDER BY connection_id, remote_tag_id)"),
        );
    }

    /** A connection's stored rules become the given list, and another connection's stay. */
    public function testAutoTagRulesAreReplacedPerConnection(): void
    {
        $db = $this->createDescribedTagDb();
        $repository = $this->createRepository($db);
        $kept = new RemoteAutoTagRule(1, 'NOT X265', true, [5]);

        self::assertSame(2, $repository->replaceAutoTagRules(1, [$kept, new RemoteAutoTagRule(2, 'Gone', false, [])])->getValue());
        self::assertSame(1, $repository->replaceAutoTagRules(2, [$kept])->getValue());
        self::assertSame(2, $repository->replaceAutoTagRules(1, [$kept, new RemoteAutoTagRule(3, 'Kids', false, [5, 7])])->getValue());
        self::assertSame(1, $repository->replaceAutoTagRules(1, [new RemoteAutoTagRule(1, 'NOT X265', false, [5]), new RemoteAutoTagRule(3, 'Kids', false, [5, 7])])->getValue());
        self::assertSame(
            '1:1 NOT X265 0 [5],1:3 Kids 0 [5,7],2:1 NOT X265 1 [5]',
            $db->querySingle("SELECT group_concat(connection_id || ':' || remote_rule_id || ' ' || name || ' ' || remove_automatically || ' ' || tag_ids_json, ',')
                                FROM (SELECT * FROM mediamanager_auto_tag_rules ORDER BY connection_id, remote_rule_id)"),
        );

        self::assertSame(2, $repository->replaceAutoTagRules(1, [])->getValue());
        self::assertSame(1, $db->querySingle('SELECT COUNT(*) FROM mediamanager_auto_tag_rules'));
    }

    /** The rules naming a tag come back by name, on their own connection, removing ones when asked. */
    public function testAutoTagRuleNamesNameTheRulesHoldingATag(): void
    {
        $db = $this->createDescribedTagDb();
        $repository = $this->createRepository($db);
        self::assertTrue($repository->replaceAutoTagRules(1, [
            new RemoteAutoTagRule(1, 'Strict anime', true, [44, 45]),
            new RemoteAutoTagRule(2, 'Anime titles', false, [44]),
            new RemoteAutoTagRule(3, 'Other', true, [445]),
        ])->isSuccess());
        self::assertTrue($repository->replaceAutoTagRules(2, [new RemoteAutoTagRule(1, 'Elsewhere', true, [44])])->isSuccess());

        self::assertSame(['Anime titles', 'Strict anime'], $repository->autoTagRuleNames(1, '44', false)->getValue());
        self::assertSame(['Strict anime'], $repository->autoTagRuleNames(1, '44', true)->getValue());
        self::assertSame([], $repository->autoTagRuleNames(1, '9', false)->getValue());
    }

    /** Any stored rule of a connection counts, whatever tag it holds. */
    public function testAutoTagRulesAreFoundOnTheirOwnConnection(): void
    {
        $repository = $this->createRepository($this->createDescribedTagDb());
        self::assertTrue($repository->replaceAutoTagRules(1, [new RemoteAutoTagRule(1, 'Anime titles', false, [44])])->isSuccess());

        self::assertTrue($repository->hasAutoTagRules(1)->getValue());
        self::assertFalse($repository->hasAutoTagRules(2)->getValue());
    }

    /**
     * A changed file the service cannot list, such as a copy of a track another listed file
     * holds, owes its title no read, and a file a rescan could list does.
     */
    public function testFindTitlesWithUnlistedFilesSkipsAFileTheServiceCannotList(): void
    {
        $db = $this->createInMemoryDb();
        $db->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER)');
        $db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, media_item_id INTEGER, file_path TEXT, file_extension TEXT, deleted_at TEXT, filename TEXT)');
        $db->exec('CREATE TABLE mediamanager_files (media_file_id INTEGER, connection_id INTEGER)');
        $db->exec('CREATE TABLE media_entries (id INTEGER PRIMARY KEY, media_title_id INTEGER)');
        $db->exec('CREATE TABLE media_entry_items (media_entry_id INTEGER, media_item_id INTEGER)');
        $db->exec('CREATE TABLE mediamanager_entries (media_entry_id INTEGER, connection_id INTEGER)');
        $db->exec('ALTER TABLE mediamanager_title_absences ADD COLUMN held_by_media_title_id INTEGER');
        $db->exec('ALTER TABLE connections ADD COLUMN config_key TEXT');
        $db->exec("UPDATE connections SET type = 'lidarr', config_key = 'lidarr' WHERE id = 1");
        $this->insertMediaTitle($db, ['id' => 1, 'title_path' => '/music/311/Music (1993)']);
        $this->insertMediaTitle($db, ['id' => 2, 'title_path' => '/music/311/Grassroots (1994)']);
        $db->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id) VALUES (1, 1, 'lidarr', '7'), (2, 1, 'lidarr', '8')");
        $db->exec('INSERT INTO media_items VALUES (1, 1), (2, 1), (3, 2)');
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, file_extension, deleted_at) VALUES (1, 1, '/music/311/Music (1993)/01 Welcome.flac', 'flac', NULL),
            (2, 2, '/music/311/Music (1993)/01 Welcome (copy).flac', 'flac', NULL),
            (3, 3, '/music/311/Grassroots (1994)/01 Lucid.flac', 'flac', NULL)");
        $db->exec('INSERT INTO media_entries VALUES (101, 1), (201, 2)');
        $db->exec('INSERT INTO media_entry_items VALUES (101, 1), (101, 2), (201, 3)');
        $db->exec('INSERT INTO mediamanager_entries VALUES (101, 1), (201, 1)');
        $db->exec('INSERT INTO mediamanager_files VALUES (1, 1)');

        self::assertSame(
            [['title_path' => '/music/311/Grassroots (1994)', 'config_key' => 'lidarr']],
            $this->createRepository($db)->findTitlesWithUnlistedFiles([2, 3], ['lidarr'])->getValue(),
            'the copy repeats the track file 1 holds, and file 3 sits on a track Lidarr lists',
        );
    }

    /** The production satellite tables, with connections 1 to 60 as Sonarr. */
    private function createDescribedTagDb(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, type TEXT NOT NULL)');
        $db->exec("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 60)
            INSERT INTO connections (id, type) SELECT i, 'sonarr' FROM n");
        foreach (CurrentSchema::mediaManagerStatements() as $sql) {
            self::assertTrue($db->exec($sql), $db->lastErrorMsg());
        }

        return $db;
    }

    private function createTagCatalogDb(): SqliteConnection
    {
        $db = $this->createInMemoryDb();
        $db->exec(
            'CREATE TABLE mediamanager_tags (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                remote_tag_id TEXT NOT NULL,
                name TEXT NOT NULL,
                title_count INTEGER NOT NULL DEFAULT 0,
                UNIQUE(connection_id, remote_tag_id)
            )',
        );

        return $db;
    }

    private function tagCounts(SqliteConnection $db): string
    {
        $value = $db->querySingle(
            "SELECT group_concat(connection_id || ':' || remote_tag_id || '=' || title_count, ',')
               FROM (SELECT * FROM mediamanager_tags ORDER BY connection_id, remote_tag_id)",
        );

        return is_string($value) ? $value : '';
    }

    /**
     * The canonical chain the path join walks: `media_files` → `media_items` →
     * `media_titles.id`.
     */
    private function createFileChainTables(SqliteConnection $db): void
    {
        $db->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY AUTOINCREMENT, media_title_id INTEGER)');
        $db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY AUTOINCREMENT, media_item_id INTEGER, file_path TEXT, deleted_at TEXT)');
    }

    private function createRepository(SqliteConnection $db): MediaManagerSatelliteRepository
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);

        $logger = self::createStub(LoggerInterface::class);

        // Bypass the versioned cache: run the loader every time.
        $cache = self::createStub(VersionedCache::class);
        $cache->method('get')->willReturnCallback(
            static fn(string $ns, string $key, callable $loader): mixed => $loader(),
        );

        return new MediaManagerSatelliteRepository(
            $mainDatabase,
            $logger,
            new SqliteRunnerFactory(),
            $cache,
            new MediaIdentityRepository($mainDatabase, $logger, new SqliteRunnerFactory()),
            resultHandler: new \App\Core\Utils\ResultHandler($logger),
        );
    }

    private function createInMemoryDb(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        // Canonical media_titles (source-neutral, with no servarr columns).
        $db->exec(
            'CREATE TABLE media_titles (
                id INTEGER PRIMARY KEY,
                title_path TEXT,
                title TEXT,
                title_normalized TEXT,
                release_date TEXT,
                release_year INTEGER,
                original_language TEXT,
                status TEXT,
                duration REAL,
                tvdb_id INTEGER,
                tmdb_id INTEGER,
                imdb_id TEXT,
                certification TEXT,
                genres TEXT,
                kind TEXT,
                musicbrainz_artist_id TEXT,
                musicbrainz_release_group_id TEXT,
                updated_at TEXT
            )',
        );
        // The Title History, which a folder write names its cause on. No trigger writes it here.
        $db->exec('CREATE TABLE media_title_events (id INTEGER PRIMARY KEY, actor INTEGER NOT NULL DEFAULT 0, job_id INTEGER, part_of INTEGER)');
        // Servarr satellite: one row per (media_title, connection).
        $db->exec(
            'CREATE TABLE mediamanager_titles (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                remote_id TEXT,
                artist_remote_id TEXT,
                musicbrainz_release_group_id TEXT,
                title TEXT, slug TEXT, status TEXT, year INTEGER, release_date TEXT,
                duration REAL, tvdb_id INTEGER, tmdb_id INTEGER, imdb_id TEXT, tvmaze_id INTEGER,
                certification TEXT, genres_json TEXT, tags_json TEXT, original_language TEXT,
                remote_updated_at TEXT,
                UNIQUE(media_title_id, connection_id)
            )',
        );
        // Every connection id the tests use, so a writer's `service` subquery answers.
        $db->exec("CREATE TABLE connections (id INTEGER PRIMARY KEY, type TEXT NOT NULL,
            api_key TEXT NOT NULL DEFAULT '', enabled INTEGER NOT NULL DEFAULT 1, deleted_at TEXT)");
        $db->exec("CREATE TABLE libraries (id INTEGER PRIMARY KEY, kind TEXT NOT NULL DEFAULT 'library')");
        $db->exec('CREATE TABLE library_paths (id INTEGER PRIMARY KEY, library_id INTEGER NOT NULL, path TEXT NOT NULL,
            media_type TEXT, media_manager_connection_id INTEGER, deleted_at TEXT)');
        $db->exec("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 60)
            INSERT INTO connections (id, type) SELECT i, 'sonarr' FROM n");
        // "Probed, and Servarr has no such item" (V58). The fact that lets the recovery
        // sweep ask about never-probed titles only.
        $db->exec(
            'CREATE TABLE mediamanager_title_absences (
                media_title_id INTEGER PRIMARY KEY,
                probed_at TEXT NOT NULL
            )',
        );

        return $db;
    }

    private function createCustomFormatDb(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        $db->exec(
            'CREATE TABLE mediamanager_custom_formats (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                connection_id INTEGER NOT NULL,
                remote_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                include_when_renaming INTEGER NOT NULL DEFAULT 0,
                UNIQUE(connection_id, remote_id)
            )',
        );

        return $db;
    }

    /**
     * @return array{name: string, include_when_renaming: int}
     */
    private function customFormatRow(SqliteConnection $db, int $id, int $connectionId): array
    {
        $stmt = $db->prepare(
            'SELECT name, include_when_renaming FROM mediamanager_custom_formats
             WHERE remote_id = :id AND connection_id = :conn',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':conn', $connectionId, SQLITE3_INTEGER);
        $result = $stmt->execute();
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);

        return [
            'name' => RowCast::string($row['name'] ?? null),
            'include_when_renaming' => RowCast::int($row['include_when_renaming'] ?? null),
        ];
    }

    /**
     * Seeds a canonical title, and, when connection_id is given, its mediamanager_titles
     * satellite row (where the servarr_title_id / media_manager_updated_at now live).
     *
     * @param array{id: int, title_path: string, connection_id?: int, servarr_title_id?: int, title?: string, media_manager_updated_at?: string|null} $row
     */
    private function insertMediaTitle(SqliteConnection $db, array $row): void
    {
        $stmt = $db->prepare(
            'INSERT INTO media_titles (id, title_path, title) VALUES (:id, :title_path, :title)',
        );
        self::assertNotFalse($stmt, 'Failed to prepare insertMediaTitle statement');
        $stmt->bindValue(':id', (int) $row['id'], SQLITE3_INTEGER);
        $stmt->bindValue(':title_path', (string) $row['title_path'], SQLITE3_TEXT);
        $stmt->bindValue(':title', (string) ($row['title'] ?? ''), SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());

        if (!isset($row['connection_id'])) {
            return;
        }

        $sat = $db->prepare(
            'INSERT INTO mediamanager_titles (media_title_id, connection_id, remote_id, title, tags_json, remote_updated_at, service)
             VALUES (:mt, :conn, :stid, :title, \'[]\', :sua, \'sonarr\')',
        );
        self::assertNotFalse($sat);
        $sat->bindValue(':mt', (int) $row['id'], SQLITE3_INTEGER);
        $sat->bindValue(':conn', (int) $row['connection_id'], SQLITE3_INTEGER);
        $sat->bindValue(':stid', isset($row['servarr_title_id']) ? (int) $row['servarr_title_id'] : null, isset($row['servarr_title_id']) ? SQLITE3_INTEGER : SQLITE3_NULL);
        $sat->bindValue(':title', (string) ($row['title'] ?? ''), SQLITE3_TEXT);
        if (($row['media_manager_updated_at'] ?? null) === null) {
            $sat->bindValue(':sua', null, SQLITE3_NULL);
        } else {
            $sat->bindValue(':sua', (string) $row['media_manager_updated_at'], SQLITE3_TEXT);
        }
        self::assertNotFalse($sat->execute());
    }
}
