<?php

declare(strict_types=1);

namespace Tests\Integration\MediaManager\Repositories;

use App\Core\Cache\CacheVersionRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Database\DatabaseEpoch;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\Result;
use App\Library\Identity\MediaIdentityRepository;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\SharedCountsOnTheDatabase;
use Tests\Support\MainDatabaseWrites;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;

/** Pins satellite writes and failure outcomes against the migrated SQLite schema. */
final class MediaManagerSatelliteRepositoryTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use CreatesMigratedJobDatabase;
    use SharedCountsOnTheDatabase;

    private const string NOW = '2026-10-05 10:00:00';
    private const string LATER = '2026-10-05 11:00:00';

    private MediaManagerSatelliteRepository $repository;

    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->db->enableExceptions(false);
        \Tests\Support\RuntimeOwedWorkViews::create($this->db);
        $factory = new SqliteRunnerFactory();
        $this->repository = new MediaManagerSatelliteRepository(
            $this->library,
            $this->logger,
            $factory,
            new VersionedCache(
                new CacheVersionRepository($this->library, $this->logger, $factory),
                $this->logger,
                new DatabaseEpoch($this->directory . '/epoch'),
            ),
            new MediaIdentityRepository($this->library, $this->logger, $factory),
            resultHandler: new \App\Core\Utils\ResultHandler($this->logger),
        );
        $this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES
            (1, 'sonarr', 'Sonarr', 'sonarr'), (2, 'lidarr', 'Lidarr', 'lidarr')");
        $this->db->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES
            (1, '/library/Changed', 'series', '2026-10-05 10:00:00', '2026-10-05 10:00:00'),
            (2, '/library/Changed Extra', 'album', '2026-10-05 10:00:00', '2026-10-05 10:00:00')");
        $this->db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES
            (1, 1, '2026-10-05 10:00:00', '2026-10-05 10:00:00'),
            (2, 2, '2026-10-05 10:00:00', '2026-10-05 10:00:00')");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES
            (1, 1, '/library/Changed/one.mkv', 'one.mkv', 'mkv', 1, 1, '2026-10-05 10:00:00'),
            (2, 2, '/library/Changed Extra/two.flac', 'two.flac', 'flac', 1, 1, '2026-10-05 10:00:00'),
            (3, 1, '/library/Changed/three.mkv', 'three.mkv', 'mkv', 1, 1, '2026-10-05 10:00:00'),
            (4, 1, '/library/Changed/live.mkv', 'live.mkv', 'mkv', 1, 1, '2026-10-05 10:00:00')");
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    /** A repeat episode sync updates only its connection and preserves canonical descriptions. */
    /**
     * A catalog write that gives a linked tag id another name logs one warning naming the
     * connection, the id, and both names. A second write of the same name, a write of the kept
     * name, and a new label here log nothing.
     */
    public function testANewNameForALinkedTagIdWarnsOnce(): void
    {
        $this->db->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at)
            VALUES (1, 'remux', 'Remux', 'remux', '" . self::NOW . "', '" . self::NOW . "')");
        $this->db->exec("INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, created_at, updated_at)
            VALUES (1, 'bidirectional', 1, '1', 'remux', 1, '" . self::NOW . "', '" . self::NOW . "')");
        $warnings = fn(): array => $this->logger->messagesAt(\App\Core\Models\LogLevel::Warning);

        self::assertTrue($this->repository->upsertMediaTags(1, [['id' => 1, 'label' => 'remux']])->isSuccess());
        $this->db->exec("UPDATE tags SET label = 'Remux HQ', label_normalized = 'remux hq' WHERE id = 1");
        self::assertTrue($this->repository->upsertMediaTags(1, [['id' => 1, 'label' => 'remux']])->isSuccess());
        self::assertSame([], $warnings());

        self::assertTrue($this->repository->upsertMediaTags(1, [['id' => 1, 'label' => 'decoy']])->isSuccess());
        self::assertTrue($this->repository->upsertMediaTags(1, [['id' => 1, 'label' => 'decoy'], ['id' => 2, 'label' => 'other']])->isSuccess());

        self::assertSame(
            ['The Remux HQ link to Sonarr stopped sending and pulling, because Sonarr now names tag 1 “decoy” instead of “remux”. Keep the link under the new name or link another connection tag in the tag editor.'],
            $warnings(),
        );
    }

    /**
     * A catalog write that drops a linked tag number while other tags stay logs one warning
     * naming the connection, the number, and the kept name, and a second write logs nothing.
     * A write that empties the catalog holds no link.
     */
    public function testALinkedTagNumberThatLeavesTheCatalogWarnsOnce(): void
    {
        $this->db->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at)
            VALUES (1, 'remux', 'Remux', 'remux', '" . self::NOW . "', '" . self::NOW . "')");
        $this->db->exec("INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, created_at, updated_at)
            VALUES (1, 'bidirectional', 1, '1', 'remux', 1, '" . self::NOW . "', '" . self::NOW . "')");
        $warnings = fn(): array => $this->logger->messagesAt(\App\Core\Models\LogLevel::Warning);
        self::assertTrue($this->repository->upsertMediaTags(1, [['id' => 1, 'label' => 'remux'], ['id' => 2, 'label' => 'other']])->isSuccess());

        self::assertTrue($this->repository->pruneMediaTags(1, ['2'])->isSuccess());
        self::assertTrue($this->repository->pruneMediaTags(1, ['2'])->isSuccess());

        self::assertSame(
            ['The Remux link to Sonarr stopped sending and pulling, because Sonarr no longer has tag 1 “remux”. Link another connection tag in the tag editor, or unlink it there.'],
            $warnings(),
        );
    }

    /**
     * Lidarr reads the album's own edition, so a disc of another release of the album at the same
     * number, made first, is never the disc Lidarr's tracks land on.
     */
    public function testLidarrReadsTheAlbumsOwnEditionOfADisc(): void
    {
        $this->db->exec("INSERT INTO media_volumes (id, media_title_id, number, edition, created_at, updated_at) VALUES
            (7, 2, 1, 'release-deluxe', '" . self::NOW . "', '" . self::NOW . "'),
            (8, 2, 1, '', '" . self::NOW . "', '" . self::NOW . "')");

        self::assertSame(8, $this->repository->findVolumeId(2, 1));
        self::assertSame(8, $this->repository->findOrCreateVolumeId(2, 1, self::NOW));
    }

    public function testEpisodeAndVolumeUpsertsKeepOneRowPerConnection(): void
    {
        $this->repository->upsertEpisode(1, 1, ['season' => 1, 'episode' => 2, 'remote_id' => 101,
            'name' => 'First', 'absolute_number' => 12], self::NOW, true);
        $volume = $this->repository->findVolumeId(1, 1);
        $this->repository->upsertVolume($volume, 1, true, self::NOW);
        $this->repository->upsertEpisode(1, 2, ['season' => 1, 'episode' => 2, 'remote_id' => 201,
            'name' => 'Other'], self::NOW);
        $this->repository->upsertVolume($volume, 2, null, self::NOW);
        $this->repository->upsertEpisode(1, 1, ['season' => 1, 'episode' => 2, 'remote_id' => 102,
            'name' => 'Updated', 'absolute_number' => 13], self::LATER, true);
        $this->repository->upsertVolume($volume, 1, false, self::LATER);

        self::assertSame([
            ['connection_id' => 1, 'service' => 'sonarr', 'remote_id' => '102', 'title' => 'Updated',
                'absolute_number' => 13, 'created_at' => self::NOW, 'updated_at' => self::LATER],
            ['connection_id' => 2, 'service' => 'lidarr', 'remote_id' => '201', 'title' => 'Other',
                'absolute_number' => null, 'created_at' => self::NOW, 'updated_at' => self::NOW],
        ], $this->rows('SELECT connection_id, service, remote_id, title, absolute_number, created_at, updated_at FROM mediamanager_entries ORDER BY connection_id'));
        self::assertSame([
            ['connection_id' => 1, 'service' => 'sonarr', 'monitored' => 0, 'created_at' => self::NOW, 'updated_at' => self::LATER],
            ['connection_id' => 2, 'service' => 'lidarr', 'monitored' => null, 'created_at' => self::NOW, 'updated_at' => self::NOW],
        ], $this->rows('SELECT connection_id, service, monitored, created_at, updated_at FROM mediamanager_volumes ORDER BY connection_id'));
        self::assertSame([['name' => null, 'absolute_number' => 13]], $this->rows('SELECT name, absolute_number FROM media_entries'));
    }

    /** Match-only sync creates neither a season nor an entry when local identity is absent. */
    public function testMatchOnlyEpisodesAndInvalidIdsWriteNothing(): void
    {
        $before = $this->db->querySingle('SELECT total_changes()');
        $this->repository->upsertEpisode(1, 1, ['season' => 9, 'episode' => 1], self::NOW);
        $this->repository->upsertEpisode(1, 1, ['season' => 1], self::NOW, true);
        $this->repository->upsertEpisode(0, 1, ['season' => 1, 'episode' => 1], self::NOW, true);
        $this->repository->upsertEpisode(1, 0, ['season' => 1, 'episode' => 1], self::NOW, true);
        $this->repository->upsertVolume(0, 1, true, self::NOW);
        $this->repository->upsertVolume(1, 0, true, self::NOW);
        self::assertSame($before, $this->db->querySingle('SELECT total_changes()'));

        $this->repository->findOrCreateVolumeId(1, 1, self::NOW);
        $before = $this->db->querySingle('SELECT total_changes()');
        $this->repository->upsertEpisode(1, 1, ['season' => 1, 'episode' => 99], self::NOW);
        self::assertSame($before, $this->db->querySingle('SELECT total_changes()'));
    }

    /** File identity follows its path while remote ids and ownership can change after an import. */
    public function testFileUpsertReplacesRemoteIdentityAndScopesFormatsToItsOwner(): void
    {
        $this->repository->upsertServarrCustomFormats(1, [['id' => 7, 'name' => 'HD']]);
        $this->repository->upsertServarrCustomFormats(2, [['id' => 7, 'name' => 'Music'], ['id' => 8, 'name' => 'Lossless']]);
        $file = $this->repository->findMediaFileIdByPath('/library/Changed/one.mkv')->getValue();
        $this->repository->upsertFile($file, 1, ['remote_file_id' => 101, 'custom_formats' => [7]], self::NOW);
        $this->repository->upsertFile($file, 2, ['remote_file_id' => 202, 'custom_formats' => [8, 7, 8, 999]], self::LATER);

        self::assertSame(
            [['media_file_id' => 1, 'connection_id' => 2, 'service' => 'lidarr',
                'remote_file_id' => '202', 'created_at' => self::NOW, 'updated_at' => self::LATER]],
            $this->rows('SELECT media_file_id, connection_id, service, remote_file_id, created_at, updated_at FROM mediamanager_files'),
        );
        self::assertSame(
            [['name' => 'Lossless', 'position' => 1], ['name' => 'Music', 'position' => 2]],
            $this->rows('SELECT cf.name, link.position FROM mediamanager_file_custom_formats link JOIN mediamanager_custom_formats cf ON cf.id = link.mediamanager_custom_format_id ORDER BY link.position'),
        );

        $this->db->exec("CREATE TRIGGER refuse_format_delete BEFORE DELETE ON mediamanager_file_custom_formats BEGIN SELECT RAISE(ABORT, 'unchanged links'); END");
        $this->repository->upsertFile($file, 2, ['remote_file_id' => 203, 'custom_formats' => [8, 7]], self::LATER);
        self::assertSame('203', $this->db->querySingle('SELECT remote_file_id FROM mediamanager_files'));
        self::assertSame([], array_values(array_filter(
            $this->logger->entries,
            static fn(array $entry): bool => is_string($entry['message']) && str_contains($entry['message'], 'Failed replaceFileCustomFormats'),
        )));
    }

    /** Only albums under the path that hold neither this connection's row nor a probe row count. */
    public function testUnansweredAlbumsCountOnlyAlbumsNoPassAnswered(): void
    {
        $this->db->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES
            (3, '/library/Matched', 'album', '2026-10-05 10:00:00', '2026-10-05 10:00:00'),
            (4, '/library/Probed', 'album', '2026-10-05 10:00:00', '2026-10-05 10:00:00'),
            (5, '/library/Other Lidarr', 'album', '2026-10-05 10:00:00', '2026-10-05 10:00:00'),
            (6, '/libraryX/Outside', 'album', '2026-10-05 10:00:00', '2026-10-05 10:00:00')");
        $this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'lidarr2', 'Lidarr 2', 'lidarr')");
        $this->db->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, created_at, updated_at) VALUES
            (3, 2, 'lidarr', '2026-10-05 10:00:00', '2026-10-05 10:00:00'),
            (5, 3, 'lidarr', '2026-10-05 10:00:00', '2026-10-05 10:00:00')");
        $this->db->exec("INSERT INTO mediamanager_title_absences (media_title_id, probed_at) VALUES (4, '2026-10-05 10:00:00')");

        // Title 2 and title 5 count: 5 is matched only on another connection. Title 1 is a
        // series, and title 6 sits under a sibling folder that shares the prefix.
        self::assertSame(2, $this->repository->countUnansweredAlbumTitles('/library', 2)->getValue());
        self::assertSame(0, $this->repository->countUnansweredAlbumTitles('/library', 0)->getValue());
        self::assertSame(1, $this->repository->countUnansweredAlbumTitles('/libraryX', 2)->getValue());
    }

    /**
     * A scan writes all the time, and the Unplaced Albums warning asks for each Lidarr path's
     * count on every page, so the count is kept while a scan's writes change nothing it reads: a
     * title synced again unchanged, an album probed again, a read owed again, and any other
     * table. A new answer for an album counts it again.
     */
    public function testTheUnansweredAlbumCountIsKeptAcrossTheWritesOfAScan(): void
    {
        $this->db->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES
            (3, '/library/Matched', 'album', '2026-10-05 10:00:00', '2026-10-05 10:00:00'),
            (4, '/library/Probed', 'album', '2026-10-05 10:00:00', '2026-10-05 10:00:00'),
            (5, '/library/Unanswered', 'album', '2026-10-05 10:00:00', '2026-10-05 10:00:00')");
        $this->db->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, created_at, updated_at) VALUES (3, 2, 'lidarr', '2026-10-05 10:00:00', '2026-10-05 10:00:00')");
        $this->db->exec("INSERT INTO mediamanager_title_absences (media_title_id, probed_at) VALUES (4, '2026-10-05 10:00:00')");
        $this->db->exec("INSERT INTO owed_media_manager_reads (title_path, owed_at, reads, read_at) VALUES ('/library/Read', '2026-10-05 10:00:00', 1, '2026-10-05 10:30:00')");
        $logger = $this->logger;
        $memo = $this->sharedCounts($this->library, $logger);
        $reads = 0;
        $count = function () use ($memo, &$reads): int {
            return $memo->remember('albums', function () use (&$reads): Result {
                $reads++;

                return $this->repository->countUnansweredAlbumTitles('/library', 2);
            })->getValue();
        };
        self::assertSame(2, $count());

        $this->db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('elsewhere', '1')");
        $this->db->exec("UPDATE mediamanager_titles SET service = 'lidarr', updated_at = '" . self::LATER . "', remote_updated_at = '" . self::LATER . "'");
        $this->db->exec("INSERT INTO mediamanager_title_absences (media_title_id, probed_at) VALUES (4, '" . self::LATER . "')
            ON CONFLICT(media_title_id) DO UPDATE SET probed_at = excluded.probed_at, held_by_media_title_id = NULL");
        $this->db->exec("UPDATE owed_media_manager_reads SET read_at = '" . self::LATER . "', next_read_at = '" . self::LATER . "'");
        self::assertSame(2, $count());
        self::assertSame(1, $reads, 'No write of the scan changed what the count reads.');

        $this->db->exec("INSERT INTO mediamanager_title_absences (media_title_id, probed_at) VALUES (5, '" . self::LATER . "')");
        self::assertSame(1, $count());
        self::assertSame(2, $reads);
    }

    /** An album still waiting for its first media manager read does not count, and one a read missed does. */
    public function testUnansweredAlbumsLeaveOutAlbumsNoReadHasAskedAbout(): void
    {
        $this->db->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES
            (3, '/library/Waiting', 'album', '2026-10-05 10:00:00', '2026-10-05 10:00:00'),
            (4, '/library/Missed', 'album', '2026-10-05 10:00:00', '2026-10-05 10:00:00')");
        $this->db->exec("INSERT INTO owed_media_manager_reads (title_path, owed_at, reads, read_at) VALUES
            ('/library/Changed Extra', '2026-10-05 10:00:00', 0, NULL),
            ('/library/Waiting', '2026-10-05 10:00:00', 0, NULL),
            ('/library/Missed', '2026-10-05 10:00:00', 1, '2026-10-05 10:30:00')");

        // Titles 2 and 3 wait for their first read, and title 4 was read with no answer.
        self::assertSame(1, $this->repository->countUnansweredAlbumTitles('/library', 2)->getValue());
    }

    /** A read of the library paths' connections that fails is never kept as the answer, so the next read asks the database again. */
    public function testAFailedReadOfTheLibraryPathConnectionsIsNotKept(): void
    {
        $this->db->exec("UPDATE connections SET api_key = 'key', enabled = 1 WHERE id = 1");
        $this->db->exec("INSERT INTO libraries (id, name) VALUES (1, 'TV')");
        $this->db->exec("INSERT INTO library_paths (library_id, path, media_type, media_manager_connection_id) VALUES (1, '/library', 'series', 1)");
        self::assertTrue($this->db->exec('ALTER TABLE library_paths RENAME TO library_paths_away'));

        self::assertTrue($this->repository->getLibraryPathConnections()->isFailure(), 'A read that fails says so, rather than answer that no media manager covers a library.');
        self::assertNull($this->repository->resolveMediaManagerConnectionForPath('/library/Changed'));
        self::assertTrue($this->db->exec('ALTER TABLE library_paths_away RENAME TO library_paths'));

        self::assertSame(['/library'], array_map(static fn($entry): string => $entry->candidatePath, $this->repository->getLibraryPathConnections()->getValue()));
        self::assertSame(1, $this->repository->resolveMediaManagerConnectionForPath('/library/Changed')?->id);
    }

    /**
     * A title folder a task moves, such as one Rename Title Folders to Match Media Manager renames,
     * names the task's run on its Title History row, so the row leads to the run's log, and the
     * write still counts the titles it moved.
     */
    public function testAFolderATaskMovesNamesItsRunInTheTitleHistory(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status, created_at) VALUES (77, 'sync_title_folder_name', 'running', 'now')");

        putenv('TASK_JOB_ID=77');
        try {
            $title = $this->repository->updateTitlePathById(1, '/library/Renamed', self::LATER);
            $albums = $this->repository->updateAlbumTitlePathsUnderFolder('/library', '/moved', self::LATER);
        } finally {
            putenv('TASK_JOB_ID');
        }

        self::assertSame([1, 1], [self::assertSucceeded($title), self::assertSucceeded($albums)]);
        $rows = $this->db->query('SELECT media_title_id, value, actor, job_id FROM media_title_events WHERE action = 1 ORDER BY id');
        self::assertNotFalse($rows);
        $events = [];
        while (($row = $rows->fetchArray(SQLITE3_NUM)) !== false) {
            $events[] = $row;
        }
        self::assertSame([[1, '/library/Changed', 0, 77], [2, '/library/Changed Extra', 0, 77]], $events);
    }

    /** Removed connections are absent from config lookup while their satellite ownership remains explicit. */
    public function testRemovedConnectionDoesNotResolveByConfigKey(): void
    {
        $this->db->exec("UPDATE connections SET deleted_at = '2026-10-05 11:00:00' WHERE id = 1");
        self::assertSame(0, $this->repository->getConnectionIdByConfigKey('sonarr')->getValue());
        self::assertSame(2, $this->repository->getConnectionIdByConfigKey('lidarr')->getValue());
    }

    /** A title path selects its own remote ids rather than an unrelated title with the same external id. */
    public function testTitlePathAndConnectionSelectTheSatelliteIdentity(): void
    {
        $this->db->exec("UPDATE media_titles SET tvdb_id = 900 WHERE id IN (1, 2)");
        $this->db->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id,
            artist_remote_id, musicbrainz_release_group_id, tvdb_id, created_at, updated_at) VALUES
            (1, 1, 'sonarr', '101', NULL, NULL, 800, '2026-10-05 10:00:00', '2026-10-05 10:00:00'),
            (1, 2, 'lidarr', '202', '303', 'release-group', 700, '2026-10-05 10:00:00', '2026-10-05 10:00:00'),
            (2, 1, 'sonarr', '202', NULL, NULL, 700, '2026-10-05 10:00:00', '2026-10-05 10:00:00')");
        self::assertSame(
            ['id' => 1, 'servarr_title_id' => 202, 'servarr_artist_id' => 303,
                'foreign_album_id' => 'release-group', 'connection_id' => 2],
            $this->repository->findTitleByPath(str_replace('/', DIRECTORY_SEPARATOR, '/library/Changed/'), 2)->getValue(),
        );
        self::assertSame(
            ['id' => 1, 'servarr_title_id' => 0, 'servarr_artist_id' => null,
                'foreign_album_id' => null, 'connection_id' => null],
            $this->repository->findTitleByPath('/library/Changed', 99)->getValue(),
        );
    }

    /** Changed-title queries exclude prefix siblings and perform no database writes. */
    public function testChangedTitleScopeWritesNothing(): void
    {
        $before = $this->db->querySingle('SELECT total_changes()');
        self::assertSame([1], array_column($this->repository->findTitlesNeedingSync('/library/Changed'), 'id'));
        self::assertSame($before, $this->db->querySingle('SELECT total_changes()'));
    }

    /** Candidate lookup ignores deleted files, empty candidates and path prefixes. */
    public function testFileCandidatesRequireAnExactLivePath(): void
    {
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-10-05 11:00:00' WHERE id = 2");
        self::assertSame(1, $this->repository->findMediaFileIdAmongPaths(['', '/wrong', '/library/Changed/one.mkv'])->getValue());
        self::assertSame(0, $this->repository->findMediaFileIdAmongPaths(['/library/Changed/one', '/library/Changed Extra/two.flac'])->getValue());
        self::assertSame(0, $this->repository->findMediaFileIdAmongPaths(['', ''])->getValue());
    }

    /** The live files of the asked titles come back with their stored spelling, and retired ones do not. */
    public function testLiveFilesOfTitlesListsOnlyTheirLiveFiles(): void
    {
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-10-05 11:00:00' WHERE id = 3");

        $files = $this->repository->liveFilesOfTitles([1, 0, 1])->getValue();
        usort($files, static fn(array $a, array $b): int => $a['media_file_id'] <=> $b['media_file_id']);

        self::assertSame([
            ['media_file_id' => 1, 'media_title_id' => 1, 'file_path' => '/library/Changed/one.mkv'],
            ['media_file_id' => 4, 'media_title_id' => 1, 'file_path' => '/library/Changed/live.mkv'],
        ], $files);
        self::assertCount(3, $this->repository->liveFilesOfTitles([1, 2])->getValue());
        self::assertSame([], $this->repository->liveFilesOfTitles([0])->getValue());
    }

    /** A title folder answers itself, a live file answers its title's folder, and anything else answers null. */
    public function testTheTitlePathOfAPathIsItsOwnOrItsFilesTitle(): void
    {
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-10-05 11:00:00' WHERE id = 3");

        self::assertSame('/library/Changed', $this->repository->findTitlePathOf('/library/Changed')->getValue());
        self::assertSame('/library/Changed', $this->repository->findTitlePathOf('/library/Changed/one.mkv')->getValue());
        self::assertSame('/library/Changed Extra', $this->repository->findTitlePathOf('/library/Changed Extra/two.flac')->getValue());
        self::assertNull($this->repository->findTitlePathOf('/library/Changed/three.mkv')->getValue());
        self::assertNull($this->repository->findTitlePathOf('/library/Changed/Season 01')->getValue());
        self::assertTrue($this->repository->findTitlePathOf('/library/Changed/one.mkv')->isSuccess());
    }

    /** A title stands at a path only when one is stored there byte for byte. */
    public function testATitleStandsOnlyAtItsOwnStoredPath(): void
    {
        $this->db->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES
            (3, '/library/Pok\u{e9}mon', 'series', '2026-10-05 10:00:00', '2026-10-05 10:00:00')");

        self::assertTrue($this->repository->holdsTitleAmongPaths(['/wrong', '/library/Changed'])->getValue());
        self::assertTrue($this->repository->holdsTitleAmongPaths(["/library/Pok\u{e9}mon"])->getValue());
        self::assertFalse($this->repository->holdsTitleAmongPaths(["/library/Poke\u{301}mon"])->getValue());
        self::assertFalse($this->repository->holdsTitleAmongPaths(['/library/Changed/one.mkv', '/library'])->getValue());
        self::assertFalse($this->repository->holdsTitleAmongPaths(['', ''])->getValue());
    }

    /** A retired file at a path is found, and a live file at that path or a prefix of it is not. */
    public function testRetiredFileCandidatesNameAFileThatLeftThatPath(): void
    {
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-10-05 11:00:00' WHERE id IN (2, 3)");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at) VALUES
            (5, 1, '/library/Changed/one.mkv', 'one.mkv', 'mkv', 1, 1, '2026-10-05 09:00:00', '2026-10-05 09:30:00')");

        self::assertTrue($this->repository->holdsRetiredFileAmongPaths(['/wrong', '/library/Changed/three.mkv'])->getValue());
        self::assertTrue($this->repository->holdsRetiredFileAmongPaths(['/library/Changed Extra/two.flac'])->getValue());
        self::assertFalse($this->repository->holdsRetiredFileAmongPaths(['/library/Changed/one.mkv'])->getValue());
        self::assertFalse($this->repository->holdsRetiredFileAmongPaths(['/library/Changed/three', '/library/Changed/live.mkv'])->getValue());
        self::assertFalse($this->repository->holdsRetiredFileAmongPaths(['', ''])->getValue());
    }

    /** An upsert answers whether it changed the row or its formats, and an identical one writes nothing. */
    public function testFileUpsertAnswersWhetherItChangedTheRow(): void
    {
        $this->repository->upsertServarrCustomFormats(1, [['id' => 7, 'name' => 'HD'], ['id' => 8, 'name' => 'x265']]);
        $file = ['remote_file_id' => 101, 'release_group' => 'Group', 'languages' => ['English'],
            'quality_name' => 'SDTV', 'quality_source' => 'television', 'quality_resolution' => 480, 'custom_formats' => [7]];

        self::assertTrue($this->repository->upsertFile(1, 1, $file, self::NOW));
        self::assertFalse($this->repository->upsertFile(1, 1, $file, self::LATER));
        self::assertSame(self::NOW, $this->db->querySingle('SELECT updated_at FROM mediamanager_files WHERE media_file_id = 1'));

        self::assertTrue($this->repository->upsertFile(1, 1, ['quality_name' => 'Bluray-1080p', 'quality_resolution' => 1080] + $file, self::LATER));
        self::assertSame('Bluray-1080p', $this->db->querySingle('SELECT quality_name FROM mediamanager_files WHERE media_file_id = 1'));
        self::assertSame(self::LATER, $this->db->querySingle('SELECT updated_at FROM mediamanager_files WHERE media_file_id = 1'));

        self::assertTrue($this->repository->upsertFile(1, 1, ['quality_name' => 'Bluray-1080p', 'quality_resolution' => 1080, 'custom_formats' => [8, 7]] + $file, self::LATER));
        self::assertSame([8, 7], $this->repository->findFileByMediaFileId(1)?->customFormats);
        self::assertFalse($this->repository->upsertFile(1, 1, ['quality_name' => 'Bluray-1080p', 'quality_resolution' => 1080, 'custom_formats' => [8, 7]] + $file, self::LATER));
    }

    /** A custom format catalog sent again as it is stored writes no row, with or without its renaming flag. */
    public function testAnUnchangedCustomFormatCatalogWritesNothing(): void
    {
        $this->repository->upsertServarrCustomFormats(1, [['id' => 7, 'name' => 'HD', 'include_when_renaming' => 1], ['id' => 8, 'name' => 'x265']]);

        $writes = MainDatabaseWrites::count($this->library->getDb());
        $this->repository->upsertServarrCustomFormats(1, [['id' => 7, 'name' => 'HD', 'include_when_renaming' => 1], ['id' => 8, 'name' => 'x265']]);
        $this->repository->upsertServarrCustomFormats(1, [['id' => 7, 'name' => 'HD']]);
        self::assertSame([], $writes->byTable(), 'Every media manager sync sends the catalog again, and a format that holds it takes no write.');

        self::assertTrue($this->repository->upsertMediaTags(1, [['id' => 1, 'label' => 'remux']])->isSuccess());
        $writes = MainDatabaseWrites::count($this->library->getDb());
        self::assertTrue($this->repository->upsertMediaTags(1, [['id' => 1, 'label' => 'remux']])->isSuccess());
        self::assertSame([], $writes->byTable(), 'A tag catalog sent again as it is stored writes no row either.');

        $this->repository->upsertServarrCustomFormats(1, [['id' => 7, 'name' => 'HD', 'include_when_renaming' => 0], ['id' => 8, 'name' => 'x265 10bit']]);
        self::assertSame(['mediamanager_custom_formats UPDATE' => 2], array_intersect_key($writes->byTable(), ['mediamanager_custom_formats UPDATE' => 0]));
        self::assertSame(0, $this->db->querySingle('SELECT include_when_renaming FROM mediamanager_custom_formats WHERE remote_id = 7'));
        self::assertSame('x265 10bit', $this->db->querySingle('SELECT name FROM mediamanager_custom_formats WHERE remote_id = 8'));
    }

    /** A carry preserves release metadata and ordered formats without overwriting an existing destination. */
    public function testCarryOverCopiesTheSnapshotOnlyOnce(): void
    {
        $this->repository->upsertServarrCustomFormats(1, [['id' => 7, 'name' => 'HD']]);
        $this->repository->upsertFile(1, 1, ['remote_file_id' => 101, 'release_group' => 'Group',
            'languages' => ['English'], 'custom_formats' => [7]], self::NOW);
        self::assertSame(['success', 1], $this->outcome($this->repository->carryOverFile(1, 3, self::LATER)));
        self::assertSame(
            [['media_file_id' => 3, 'connection_id' => 1, 'service' => 'sonarr',
                'remote_file_id' => '101', 'release_group' => 'Group', 'languages_json' => '["English"]',
                'created_at' => self::LATER, 'updated_at' => self::LATER]],
            $this->rows('SELECT media_file_id, connection_id, service, remote_file_id, release_group, languages_json, created_at, updated_at FROM mediamanager_files WHERE media_file_id = 3'),
        );
        self::assertSame([7], $this->repository->findFileByMediaFileId(3)?->customFormats);
        $before = $this->db->querySingle('SELECT total_changes()');
        $results = [];
        foreach ([[1, 3], [2, 3], [1, 1], [0, 3], [1, 0]] as [$old, $new]) {
            $results[] = $this->outcome($this->repository->carryOverFile($old, $new, self::NOW));
        }
        self::assertSame(array_fill(0, 5, ['success', 0]), $results);
        self::assertSame($before, $this->db->querySingle('SELECT total_changes()'));
    }

    /** Scoped cleanup keeps live files, restored files and prefix siblings with their identity rows. */
    public function testScopedDeletionHonorsTheDirectoryAndFileBoundaries(): void
    {
        foreach ([1, 2, 3, 4] as $id) {
            $this->repository->upsertFile($id, 1, ['remote_file_id' => $id], self::NOW);
        }
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-10-05 11:00:00', deleted_reason = 'missing' WHERE id IN (1, 2)");
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-10-05 11:00:00', deleted_reason = 'restored_from_missing' WHERE id = 3");
        self::assertSame(['success', 1], $this->outcome($this->repository->deleteByScope(['/library/Changed'], [])));
        self::assertSame([['media_file_id' => 2], ['media_file_id' => 3], ['media_file_id' => 4]], $this->rows('SELECT media_file_id FROM mediamanager_files ORDER BY media_file_id'));
        self::assertSame(['success', 1], $this->outcome($this->repository->deleteByScope([], ['/library/Changed Extra/two.flac'])));
        self::assertSame(['success', 0], $this->outcome($this->repository->deleteByScope([], [])));
    }

    /** Batch deletion crosses the 500-id boundary and leaves unlisted satellites intact. */
    public function testBatchAndSingleDeletionReportTheirOwnCounts(): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->repository->upsertFile($id, 1, ['remote_file_id' => $id], self::NOW);
        }
        self::assertSame(['success', 2], $this->outcome($this->repository->deleteByMediaFileIds([1, ...range(1000, 1498), 3])));
        self::assertSame([['media_file_id' => 2]], $this->rows('SELECT media_file_id FROM mediamanager_files'));
        self::assertSame(['success', 1], $this->outcome($this->repository->deleteByMediaFileId(2)));
        self::assertSame(['success', 0], $this->outcome($this->repository->deleteByMediaFileId(2)));
        self::assertSame(['success', 0], $this->outcome($this->repository->deleteByMediaFileIds([])));
    }

    /** Every Result failure preserves the database subtype rather than reporting an empty success. */
    #[DataProvider('failureCases')]
    public function testDatabaseFailuresRemainFailedResults(string $action, string $table, string $operation, string $phase): void
    {
        $this->repository->upsertServarrCustomFormats(1, [['id' => 7, 'name' => 'HD']]);
        $this->repository->upsertFile(1, 1, ['remote_file_id' => 101, 'custom_formats' => [7]], self::NOW);
        $this->outcome($this->repository->upsertMediaTags(1, [['id' => 7, 'label' => 'HD']]));
        $this->db->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, tags_json, created_at, updated_at)
            VALUES (1, 1, 'sonarr', '[7]', '2026-10-05 10:00:00', '2026-10-05 10:00:00')");
        if ($phase === 'prepare') {
            $deniedCodes = $action === 'carryFormats'
                ? [\SQLite3::INSERT]
                : [\SQLite3::READ, \SQLite3::INSERT, \SQLite3::UPDATE, \SQLite3::DELETE];
            $this->db->setAuthorizer(static fn(int $code, ?string $name): int
                => $name === $table && in_array($code, $deniedCodes, true)
                    ? \SQLite3::DENY : \SQLite3::OK);
        } else {
            $this->db->exec('CREATE TRIGGER refuse_write BEFORE ' . $operation . ' ON ' . $table
                . " BEGIN SELECT RAISE(ABORT, 'refused write'); END");
        }
        try {
            $result = $this->invokeResultAction($action);
            self::assertSame(['failure', 'database_failure'], $this->outcome($result));
        } finally {
            $this->db->setAuthorizer(null);
        }
    }

    /**
     * Lists prepare failures and trigger failures for every Result-returning database operation.
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function failureCases(): iterable
    {
        foreach ([
            'connection' => 'connections', 'title' => 'media_titles', 'albums' => 'media_titles',
            'names' => 'mediamanager_custom_formats', 'file' => 'media_files', 'candidates' => 'media_files',
            'titleCandidates' => 'media_files',
            'titleFile' => 'media_files',
            'titleFiles' => 'media_files',
        ] as $action => $table) {
            yield $action . ' prepare' => [$action, $table, '', 'prepare'];
        }
        foreach ([
            'updateTitle' => ['media_titles', 'UPDATE'], 'updateAlbums' => ['media_titles', 'UPDATE'],
            'tags' => ['mediamanager_tags', 'INSERT'], 'pruneTags' => ['mediamanager_tags', 'DELETE'],
            'counts' => ['mediamanager_tags', 'UPDATE'], 'release' => ['mediamanager_files', 'UPDATE'],
            'carry' => ['mediamanager_files', 'INSERT'], 'delete' => ['mediamanager_files', 'DELETE'],
            'batchDelete' => ['mediamanager_files', 'DELETE'], 'scopeDelete' => ['mediamanager_files', 'DELETE'],
            'carryFormats' => ['mediamanager_file_custom_formats', 'INSERT'],
        ] as $action => [$table, $operation]) {
            foreach (['prepare', 'execute'] as $phase) {
                yield $action . ' ' . $phase => [$action, $table, $operation, $phase];
            }
        }
    }

    /**
     * Calls the operation named by a database failure case.
     * @return Result<mixed>
     */
    private function invokeResultAction(string $action): Result
    {
        return match ($action) {
            'connection' => $this->repository->getConnectionIdByConfigKey('sonarr'),
            'title' => $this->repository->findTitleByPath('/library/Changed'),
            'albums' => $this->repository->findAlbumTitlePathsUnderFolder('/library'),
            'names' => $this->repository->listCustomFormatNames(),
            'file' => $this->repository->findMediaFileIdByPath('/library/Changed/one.mkv'),
            'candidates' => $this->repository->findMediaFileIdAmongPaths(['/wrong', '/library/Changed/one.mkv']),
            'titleCandidates' => $this->repository->findTitleIdAmongFilePaths(['/library/Changed/one.mkv']),
            'titleFile' => $this->repository->findTitleIdByFilePath('/library/Changed/one.mkv'),
            'titleFiles' => $this->repository->liveFilesOfTitles([1]),
            'updateTitle' => $this->repository->updateTitlePathById(1, '/new', self::LATER),
            'updateAlbums' => $this->repository->updateAlbumTitlePathsUnderFolder('/library', '/new', self::LATER),
            'tags' => $this->repository->upsertMediaTags(1, [['id' => 8, 'label' => 'New']]),
            'pruneTags' => $this->repository->pruneMediaTags(1, []),
            'counts' => $this->repository->refreshMediaTagTitleCounts(1),
            'release' => $this->repository->refreshReleaseSnapshot(1, 1, 101, [
                'release_group' => null, 'quality_name' => null, 'quality_source' => null,
                'quality_resolution' => null, 'edition' => null,
            ]),
            'carry', 'carryFormats' => $this->repository->carryOverFile(1, 3, self::LATER),
            'delete' => $this->repository->deleteByMediaFileId(1),
            'batchDelete' => $this->repository->deleteByMediaFileIds([1]),
            'scopeDelete' => $this->deleteMissingFile(),
            default => Result::invalidArgumentFailure('Unknown repository test action: ' . $action),
        };
    }

    /**
     * Marks one file missing before asking scoped cleanup to remove its satellite.
     * @return Result<int>
     */
    private function deleteMissingFile(): Result
    {
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-10-05 11:00:00', deleted_reason = 'missing' WHERE id = 1");

        return $this->repository->deleteByScope(['/library/Changed'], []);
    }

    /**
     * Reads independent database state for behavior assertions.
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        $rows = [];
        if ($result === false) {
            self::fail($this->db->lastErrorMsg());
        }
        try {
            while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
                $rows[] = $row;
            }
        } finally {
            $result->finalize();
        }

        return $rows;
    }

    /** Removing a connection keeps its stored file snapshot available for library reads. */
    public function testRemovedConnectionKeepsItsStoredFileSnapshot(): void
    {
        $this->repository->upsertFile(1, 1, ['remote_file_id' => 101], self::NOW);
        $this->db->exec("UPDATE connections SET deleted_at = '2026-10-05 11:00:00' WHERE id = 1");
        $file = $this->repository->findFileByMediaFileId(1);

        self::assertSame([1, 'sonarr', '101'], [$file?->connectionId, $file?->service, $file?->remoteFileId]);
    }
}
