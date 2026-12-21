<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Libraries\Location;

use App\Config\AppDataRoot;
use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Writing\ConfigJsonStore;
use App\Config\Writing\LibrariesAndConnectionsCopy;
use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Connections\Registry\StoredLibrariesAndConnections;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Libraries\Location\MediaLocationFileCheck;
use App\Library\Libraries\Location\MediaLocationMove;
use App\Library\Libraries\Location\MediaLocationMoveJournal;
use App\Library\Libraries\Location\MediaLocationMover;
use App\Library\Libraries\Location\MediaLocationMoveRepository;
use App\Library\Libraries\Location\MediaLocationSettingChange;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\MigrationStates;
use Tests\Support\Tasks\StoredRuns;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** A media location move against a migrated database, a real config.json and real files. */
final class MediaLocationMoverTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private const string OLD = '/srv/library/media';

    private string $tempDir;
    private string $newRoot;
    private string $configPath;
    private SqliteConnection $db;
    private MainDatabase $main;
    private LoggerInterface $logger;
    private VersionedCache $cache;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('media-location-move');
        $this->newRoot = PathNormalizer::normalize($this->tempDir . '/new');
        $this->configPath = $this->tempDir . '/config.json';
        $this->logger = self::createStub(LoggerInterface::class);
        $this->cache = self::createStub(VersionedCache::class);
        $this->cache->method('bump')->willReturn(Result::success());
        $this->db = new SqliteConnection($this->tempDir . '/tabularr.db');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn($this->tempDir . '/tabularr.db');
        $this->main = $main;
        (new SchemaMigrator(new SystemMonotonicClock(), $main, $this->logger, new RuntimeDatabase($this->logger, $this->tempDir), new CacheSchema($this->logger), MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();

        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testMovesEveryStoreAndConfigJsonInPlace(): void
    {
        $idsBefore = $this->column('SELECT id FROM media_files ORDER BY id');

        $report = self::assertSucceeded($this->mover()->move($this->move(self::OLD, $this->newRoot)));

        $new = $this->newRoot;
        self::assertSame(3, $report['preview']->sampled);
        self::assertSame(3, $report['preview']->sampleMatches);
        self::assertSame(4, $report['rows']['media_files.file_path']);
        self::assertSame(2, $report['settings']);
        self::assertSame($idsBefore, $this->column('SELECT id FROM media_files ORDER BY id'));
        self::assertSame([
            $new . '/Music/Artist/01.mp3',
            $new . '/Music/Artist/02.mp3',
            $new . '/Music/Artist/03.mp3',
            $new . '/Music/Artist/gone.mp3',
            '/srv/library/media2/Other/x.mkv',
        ], $this->column('SELECT file_path FROM media_files ORDER BY id'));
        self::assertSame([$new . '/Music/Artist', '/srv/library/media2/Other'], $this->column('SELECT title_path FROM media_titles ORDER BY id'));
        self::assertSame([$new . '/Trash/gone.mp3'], $this->column('SELECT trashed_path FROM media_file_trash_entries'));
        self::assertSame([
            [$new . '/Trash/gone.lrc', $new . '/Music/Artist/gone.mp3', $new . '/Music/Artist/gone.lrc', $new . '/Music'],
            ['/srv/trash/x.srt', '/srv/library/media2/Other/x.mkv', null, null],
        ], $this->rows('SELECT trash_path, source_path, original_path, library_root FROM task_trash_copies ORDER BY id'));
        self::assertSame([$new . '/Music', '/srv/library/media2/Other', $new . '/Retired'], $this->column('SELECT path FROM library_paths ORDER BY id'));
        self::assertSame('["' . $new . '/Music","/elsewhere"]', $this->column("SELECT target_paths_json FROM schedules WHERE schedule_name = 'Nightly'")[0]);
        self::assertSame('{"output_dir":"' . $new . '/Music/out","count":1}', $this->column("SELECT options_json FROM task_presets WHERE preset_name = 'Out'")[0]);
        self::assertSame([$new . '/Music/Artist'], $this->column('SELECT folder_path FROM runtime.mediamanager_artist_folders'));
        self::assertSame([[$new . '/Music/Artist/01.mp3', 'old']], $this->rows('SELECT path, payload_json FROM runtime.cache_mkvmerge_entries'));
        self::assertSame(['/srv/elsewhere'], $this->column('SELECT path FROM runtime.directory_write_probes'));
        self::assertSame([
            ['path_nav_recent_paths', '[{"path":"' . $new . '/Music/Artist","at":1}]'],
            ['theme', 'dark'],
            ['track_preset_builder.sample_file', $new . '/Music/Artist/01.mp3'],
        ], $this->rows("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ('path_nav_recent_paths', 'theme', 'track_preset_builder.sample_file') ORDER BY setting_key"));

        self::assertSame(['[{"remote":"' . self::OLD . '","local":"' . $new . '"}]'], $this->column("SELECT json_extract(settings_json, '$.path_mappings') FROM connections WHERE config_key = 'sonarr_main'"));
        $config = Json::decodeObjectOrEmpty((string) file_get_contents($this->configPath));
        self::assertSame(['X:' => '/srv/library/downloads'], self::at($config, 'path_mappings', 'client_mounts'));
        self::assertArrayNotHasKey('libraries', $config, 'The database holds the libraries.');
        self::assertNotSame('', $this->column("SELECT setting_value FROM app_settings WHERE setting_key = 'media_location.committed_move'")[0] ?? '', 'The move recorded its commit.');
    }

    /**
     * A schedule's options, a tag group's filter and an API token's mappings move too, and a
     * rewritten JSON value keeps the parts the move does not touch: an empty object, a zero
     * fraction, and the backslash and trailing slash of a regular expression.
     */
    /**
     * A move of one title folder, as Shorten the Title Folder makes when Sonarr or Radarr renamed it,
     * keeps the title's ID and its files' IDs at the new folder and carries the names the task kept,
     * and a title whose folder only starts with the same name stays where it is.
     */
    public function testATitleFolderMoveKeepsTheTitleAndItsFilesAndLeavesALookAlikeFolder(): void
    {
        $this->db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (3, '" . self::OLD . "/Music/Artist Two', '2026-10-27 00:00:00', '2026-10-27 00:00:00')");
        $this->insertFile(self::OLD . '/Music/Artist Two/01.mp3', 1, 1, false);
        $this->db->exec("INSERT INTO media_file_shortened_names (file_path, shortened_from, shortened_at) VALUES ('" . self::OLD . "/Music/Artist/01.mp3', 'One.mp3', '2026-12-05 10:00:00')");
        $idsBefore = $this->column("SELECT id FROM media_files WHERE file_path LIKE '%/Artist/%' ORDER BY id");

        self::assertSucceeded($this->repository()->rewrite($this->move(self::OLD . '/Music/Artist', self::OLD . '/Music/Art...')));

        self::assertSame([self::OLD . '/Music/Art...', self::OLD . '/Music/Artist Two'], $this->column('SELECT title_path FROM media_titles WHERE id IN (1, 3) ORDER BY id'));
        self::assertSame($idsBefore, $this->column("SELECT id FROM media_files WHERE file_path LIKE '%/Art.../%' ORDER BY id"), 'every file keeps its id at the new folder');
        self::assertSame([self::OLD . '/Music/Artist Two/01.mp3'], $this->column("SELECT file_path FROM media_files WHERE file_path LIKE '%/Artist%'"));
        self::assertSame([self::OLD . '/Music/Art.../01.mp3'], $this->column('SELECT file_path FROM media_file_shortened_names'));
    }

    /**
     * A title folder a run moves names that run on its Title History row, the run a move of a media
     * location is given first and the run of the process otherwise, so the row leads to the run's log,
     * and a move outside a run names none.
     */
    public function testATitleFolderMoveNamesItsRunOnTheTitleHistory(): void
    {
        putenv('TASK_JOB_ID=71');
        try {
            self::assertSucceeded($this->repository()->rewrite($this->move(self::OLD . '/Music/Artist', self::OLD . '/Music/Art...')));
            self::assertSucceeded($this->repository()->rewrite($this->move(self::OLD . '/Music/Art...', self::OLD . '/Music/Artist'), 72));
        } finally {
            putenv('TASK_JOB_ID');
        }
        self::assertSucceeded($this->repository()->rewrite($this->move(self::OLD . '/Music/Artist', self::OLD . '/Music/Art...')));

        self::assertSame(
            [[self::OLD . '/Music/Artist', 0, 71], [self::OLD . '/Music/Art...', 0, 72], [self::OLD . '/Music/Artist', 0, null]],
            $this->rows('SELECT value, actor, job_id FROM media_title_events WHERE media_title_id = 1 ORDER BY id'),
        );
    }

    public function testJsonValuesMoveWithTheirOtherPartsKept(): void
    {
        $old = self::OLD;
        $this->insertRow('schedules', ['schedule_name' => 'Extract', 'task_key' => 'bb3ab062', 'next_due_at' => '2026-10-28 00:00:00', 'options_json' => '{"destination_folder":"' . $old . '/Extracted","limits":{}}']);
        $this->insertRow('task_presets', ['preset_name' => 'Regex', 'task_key' => 'bb3ab062', 'options_json' => '{"include_paths":["' . $old . '/Music/.*\\\\.mp3$","' . $old . '/Music/"],"ratio":1.0,"sort":{}}']);
        $this->insertRow('tag_groups', ['name' => 'Music', 'name_normalized' => 'music', 'join_filters_json' => '{"rules":[{"field":"file_path","values":["' . $old . '/Music"]}]}', 'created_at' => '2026-10-27', 'updated_at' => '2026-10-27']);
        $this->insertRow('api_tokens', ['label' => 'Servarr', 'token' => 'a', 'path_mappings_json' => '[{"remote":"/data/music","local":"' . $old . '/Music"}]']);
        $this->insertRow('api_tokens', ['label' => 'Desktop', 'token' => 'b', 'path_mappings_json' => '[{"remote":"' . $this->newRoot . '","local":"' . $old . '"}]']);
        $this->insertRow('app_settings', ['setting_key' => 'layout', 'setting_value' => '{"paths":["' . $old . '/Music"],"widths":{}}', 'created_at' => '2026-10-27', 'updated_at' => '2026-10-27']);
        $new = $this->newRoot;

        $preview = self::assertSucceeded($this->mover()->preview($this->move($old, $new)));
        $sentences = array_map(static fn(MediaLocationSettingChange $change): string => $change->sentence(), $preview->configChanges);
        self::assertContains('The API token Servarr maps /data/music to ' . $new . '/Music instead of ' . $old . '/Music.', $sentences);
        self::assertContains('The API token Desktop drops its path mapping from ' . $new . ', which now translates nothing.', $sentences);

        $report = self::assertSucceeded($this->mover()->move($this->move($old, $new)));

        self::assertSame(2, $report['rows']['api_tokens.path_mappings_json']);
        self::assertSame('{"destination_folder":"' . $new . '/Extracted","limits":{}}', $this->column("SELECT options_json FROM schedules WHERE schedule_name = 'Extract'")[0]);
        self::assertSame('{"include_paths":["' . $new . '/Music/.*\\\\.mp3$","' . $new . '/Music/"],"ratio":1.0,"sort":{}}', $this->column("SELECT options_json FROM task_presets WHERE preset_name = 'Regex'")[0]);
        self::assertSame('{"rules":[{"field":"file_path","values":["' . $new . '/Music"]}]}', $this->column("SELECT join_filters_json FROM tag_groups WHERE name = 'Music'")[0]);
        self::assertSame(['[{"remote":"/data/music","local":"' . $new . '/Music"}]', ''], $this->column('SELECT path_mappings_json FROM api_tokens ORDER BY id'));
        self::assertSame('{"paths":["' . $new . '/Music"],"widths":{}}', $this->column("SELECT setting_value FROM app_settings WHERE setting_key = 'layout'")[0]);
    }

    /** A file long gone at the new location leaves its path to the row that moves there. */
    public function testStoredNfoFilesMoveOverWhatIsStoredAtTheNewLocation(): void
    {
        foreach (['1' => self::OLD . '/Music/a.nfo', '2' => $this->newRoot . '/Music/a.nfo', '3' => '/srv/library/media2/a.nfo'] as $id => $path) {
            $this->insertRow('nfo_files', ['id' => (string) $id, 'file_path' => $path, 'role_kind' => 'movie', 'file_size' => '1', 'file_mtime' => '1', 'created_at' => 'n', 'updated_at' => 'n']);
            $this->insertRow('nfo_titles', ['nfo_file_id' => (string) $id, 'created_at' => 'n', 'updated_at' => 'n']);
        }
        $this->db->exec("UPDATE nfo_files SET deleted_at = 'n' WHERE id = 2");

        self::assertSucceeded($this->repository()->rewrite($this->move(self::OLD, $this->newRoot)));

        self::assertSame([[1, $this->newRoot . '/Music/a.nfo'], [3, '/srv/library/media2/a.nfo']], $this->rows('SELECT id, file_path FROM nfo_files ORDER BY id'));
        self::assertSame(['1', '3'], $this->column('SELECT nfo_file_id FROM nfo_titles ORDER BY id'));
    }

    /** A `.plexmatch` the app wrote is known at the new location. */
    public function testTheFoldersOfPlexmatchFilesMoveAlong(): void
    {
        foreach ([self::OLD . '/TV/Show', $this->newRoot . '/TV/Show', '/srv/library/media2/Show'] as $i => $folder) {
            $this->insertRow('plexmatch_files', ['folder_path' => $folder, 'state_kind' => 'written', 'content_hash' => 'h' . $i, 'lines_json' => '[]', 'episode_order' => '', 'written_at' => 'n']);
        }

        self::assertSucceeded($this->repository()->rewrite($this->move(self::OLD, $this->newRoot)));

        self::assertSame([['/srv/library/media2/Show', 'h2'], [$this->newRoot . '/TV/Show', 'h0']], $this->rows("SELECT folder_path, content_hash FROM plexmatch_files ORDER BY content_hash DESC"));
    }

    /** The path dialog asks about moved files only for a real move away from live files. */
    public function testFilesLeftBehindCountsLiveFilesOnlyForAMove(): void
    {
        $mover = $this->mover();

        self::assertSame([3, 0, 0, 0], [
            self::assertSucceeded($mover->filesLeftBehind(self::OLD . '/Music', $this->newRoot . '/Music')),
            self::assertSucceeded($mover->filesLeftBehind(self::OLD . '/Music', self::OLD . '/Music/')),
            self::assertSucceeded($mover->filesLeftBehind(self::OLD . '/Music', self::OLD . '/Music/Artist')),
            self::assertSucceeded($mover->filesLeftBehind('/srv/nothing', '/srv/else')),
        ]);
    }

    /** A move onto the tasks folder would make every library write there. */
    public function testPreviewRefusesAMoveOntoTheAppsOwnFiles(): void
    {
        $preview = self::assertSucceeded($this->mover()->preview($this->move(self::OLD, AppDataRoot::tasksDir())));

        self::assertFalse($preview->canRun());
        self::assertStringContainsString('A library or an import cannot use', implode(' ', $preview->refusals));
    }

    public function testPreviewRefusesAMoveThatCoversNoLibraryPath(): void
    {
        $preview = self::assertSucceeded($this->mover()->preview($this->move('/srv/nothing', $this->newRoot)));

        self::assertSame(['No library path is at or under /srv/nothing.'], $preview->refusals);
        self::assertFalse($preview->canRun());
    }

    public function testPreviewRefusesAMoveThatSplitsALibraryPath(): void
    {
        $preview = self::assertSucceeded($this->mover()->preview($this->move(self::OLD . '/Music/Artist', $this->newRoot)));

        self::assertCount(1, $preview->refusals);
        self::assertStringContainsString('lies inside the library path ' . self::OLD . '/Music', $preview->refusals[0]);
    }

    /** A move scoped to one library may not carry another library's path along with it. */
    public function testAScopedPreviewRefusesAFolderHoldingAnotherLibrarysPath(): void
    {
        $this->db->exec("INSERT INTO library_paths (id, library_id, path) VALUES (4, 2, '" . self::OLD . "/Films')");

        $scoped = self::assertSucceeded($this->mover()->preview($this->move(self::OLD, $this->newRoot, 1)));
        $everyLibrary = self::assertSucceeded($this->mover()->preview($this->move(self::OLD, $this->newRoot)));

        self::assertSame([self::OLD . ' also holds 1 library path of other libraries, such as ' . self::OLD . NameMark::fromStars("/Films. Change each library's location on its own, or use *Change Location for All Libraries*.")], $scoped->refusals);
        self::assertSame([], $everyLibrary->refusals);
    }

    public function testAScopedPreviewOfTheLibrarysOwnPathRuns(): void
    {
        $this->db->exec("INSERT INTO library_paths (id, library_id, path) VALUES (4, 2, '" . self::OLD . "/Films')");

        $preview = self::assertSucceeded($this->mover()->preview($this->move(self::OLD . '/Music', $this->newRoot . '/Music', 1)));

        self::assertSame([], $preview->refusals);
        self::assertSame([self::OLD . '/Music'], $preview->libraryPaths);
    }

    public function testPreviewRefusesANewLocationTheIndexAlreadyHolds(): void
    {
        $this->db->exec("INSERT INTO media_files (file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ('{$this->newRoot}/Music/early.mp3', 'early.mp3', 'mp3', 1, 1, '2026-10-27 00:00:00')");

        $preview = self::assertSucceeded($this->mover()->preview($this->move(self::OLD, $this->newRoot)));

        self::assertSame([$this->newRoot . ' already holds 1 file, 0 titles, and 0 library paths in the index, such as ' . $this->newRoot . '/Music/early.mp3, so the move would leave two rows for one file.'], $preview->refusals);
    }

    /**
     * A refusal names library paths first, then titles, then files, three at most. The titles hold a
     * live file each, because a title without one refuses nothing.
     */
    public function testARefusalNamesTheFirstRowsInTheWay(): void
    {
        $new = $this->newRoot;
        $this->db->exec("INSERT INTO library_paths (library_id, path) VALUES (2, '{$new}/Old')");
        $this->db->exec("INSERT INTO library_paths (library_id, path, deleted_at) VALUES (2, '{$new}/Gone', '2026-10-01 00:00:00')");
        $this->db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (31, '{$new}/Music/A', '2026-10-27', '2026-10-27'), (32, '{$new}/Music/B', '2026-10-27', '2026-10-27')");
        $this->insertFile($new . '/Music/A/01.mp3', 1, 1, false);
        $this->insertFile($new . '/Music/B/01.mp3', 1, 1, false);
        $this->linkFilesToTitle(31);
        $this->linkFilesToTitle(32);

        $preview = self::assertSucceeded($this->mover()->preview($this->move(self::OLD, $new)));

        self::assertSame([$new . ' already holds 2 files, 2 titles, and 1 library path in the index, such as ' . $new . '/Old, ' . $new . '/Music/A, ' . $new . '/Music/B, so the move would leave two rows for one file.'], $preview->refusals);
    }

    /**
     * A path that a person removed from a library holds no name, so a library moves back to a location
     * it once had. The moved row then takes the place of the removed one, as it does when a person adds
     * the path in the library's dialog: it keeps its own first scan and media servers, and takes the
     * start of a first scan from the removed row only when it has none. A removed row of another
     * library stays as it is.
     */
    public function testALibraryMovesBackToAPathThatWasRemovedFromIt(): void
    {
        $new = $this->newRoot;
        $this->db->exec("INSERT INTO library_paths (id, library_id, path, deleted_at, first_scan_started_at) VALUES
            (21, 1, '{$new}/Music', '2026-10-01 00:00:00', '2026-09-01 00:00:00'),
            (22, 2, '{$new}/Music', '2026-10-01 00:00:00', '2026-09-02 00:00:00'),
            (23, 1, '{$new}/Retired', '2026-09-30 00:00:00', NULL)");
        $this->db->exec("INSERT INTO connections (id, config_key, name, type, enabled, address, port, api_key) VALUES (6, 'plex_main', 'Plex', 'plex', 1, 'plex.invalid', 32400, ''), (7, 'emby_main', 'Emby', 'emby', 1, 'emby.invalid', 8096, '')");
        $this->db->exec('INSERT INTO library_path_media_servers (library_path_id, connection_id) VALUES (21, 6), (21, 7), (1, 6)');

        $preview = self::assertSucceeded($this->mover()->preview($this->move(self::OLD, $new)));
        self::assertSame([], $preview->refusals);
        self::assertSucceeded($this->mover()->move($this->move(self::OLD, $new)));

        self::assertSame([
            [1, 1, $new . '/Music', null, '2026-09-01 00:00:00'],
            [2, 2, '/srv/library/media2/Other', null, null],
            [22, 2, $new . '/Music', '2026-10-01 00:00:00', '2026-09-02 00:00:00'],
            [23, 1, $new . '/Retired', '2026-09-30 00:00:00', null],
        ], $this->rows('SELECT id, library_id, path, deleted_at, first_scan_started_at FROM library_paths ORDER BY id'));
        self::assertSame([[1, 6]], $this->rows('SELECT library_path_id, connection_id FROM library_path_media_servers'), 'The servers are those of the moved path.');
    }

    /** The first scan and the media servers of the moved path are its own where it has them. */
    public function testAMovedPathKeepsItsOwnFirstScan(): void
    {
        $this->db->exec("UPDATE library_paths SET first_scan_started_at = '2026-10-02 00:00:00', first_scanned_at = '2026-10-03 00:00:00' WHERE id = 1");
        $this->db->exec("INSERT INTO library_paths (id, library_id, path, deleted_at, first_scan_started_at) VALUES (21, 1, '{$this->newRoot}/Music', '2026-10-01 00:00:00', '2026-11-01 00:00:00')");

        self::assertSucceeded($this->mover()->move($this->move(self::OLD, $this->newRoot)));

        self::assertSame([[1, '2026-10-02 00:00:00', '2026-10-03 00:00:00']], $this->rows("SELECT id, first_scan_started_at, first_scanned_at FROM library_paths WHERE path = '{$this->newRoot}/Music'"));
    }

    /**
     * What stands at a removed path refuses the move as it did: a title that holds a live file, here one
     * kept outside the new location, a live file, and the same path in use by another library.
     */
    #[\PHPUnit\Framework\Attributes\TestWith(["INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (31, '{new}/Music/A', '2026-10-27', '2026-10-27'); INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES (31, 31, 1, '2026-10-27', '2026-10-27'); INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (31, '/srv/elsewhere/a.mp3', 'a.mp3', 'mp3', 1, 1, '2026-10-27')", '0 files, 1 title, and 0 library paths', '/Music/A'])]
    #[\PHPUnit\Framework\Attributes\TestWith(["INSERT INTO media_files (file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ('{new}/Music/a.mp3', 'a.mp3', 'mp3', 1, 1, '2026-10-27')", '1 file, 0 titles, and 0 library paths', '/Music/a.mp3'])]
    #[\PHPUnit\Framework\Attributes\TestWith(["INSERT INTO library_paths (library_id, path) VALUES (2, '{new}/Music')", '0 files, 0 titles, and 1 library path', '/Music'])]
    public function testWhatStandsAtARemovedPathStillRefusesTheMove(string $standing, string $counts, string $example): void
    {
        $new = $this->newRoot;
        $this->db->exec("INSERT INTO library_paths (library_id, path, deleted_at) VALUES (1, '{$new}/Music', '2026-10-01 00:00:00')");
        $this->db->exec(str_replace('{new}', $new, $standing));

        $preview = self::assertSucceeded($this->mover()->preview($this->move(self::OLD, $new)));

        self::assertSame($new . ' already holds ' . $counts . ' in the index, such as ' . $new . $example . ', so the move would leave two rows for one file.', $preview->refusals[0] ?? '');
    }

    /**
     * A library moved to a location that held it before finds the titles that were merged into its own
     * titles still named there. They are the same titles, so they refuse nothing, and each gets the
     * folder its own title leaves. A title merged into a title of another location holds no file and
     * stands where no title of the move goes, so it refuses nothing either and stays where it is.
     */
    public function testALibraryMovesBackToALocationThatOnlyItsMergedTitlesName(): void
    {
        $new = $this->newRoot;
        $this->db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at, merged_into_id) VALUES (11, '{$new}/Music/Artist', '2026-10-27', '2026-10-27', 1), (12, '{$new}/Other', '2026-10-27', '2026-10-27', 2)");

        self::assertSame([], self::assertSucceeded($this->mover()->preview($this->move(self::OLD, $new)))->refusals);
        self::assertSucceeded($this->repository()->rewrite($this->move(self::OLD, $new), 72));

        self::assertSame([[1, $new . '/Music/Artist', null], [11, self::OLD . '/Music/Artist', 1]], $this->rows('SELECT id, title_path, merged_into_id FROM media_titles WHERE id IN (1, 11) ORDER BY id'));
        self::assertSame(
            [[1, self::OLD . '/Music/Artist', 0, 72], [11, $new . '/Music/Artist', 0, 72]],
            $this->rows('SELECT media_title_id, value, actor, job_id FROM media_title_events WHERE action = 1 ORDER BY media_title_id'),
        );
    }

    /**
     * A library moved to a location where one of its titles was left without a file finds that title
     * at the folder its own title takes. The title without a file joins the title that moves there, as
     * a merge does, so the move runs, the Title History names it, and Split Apart takes it back. A title
     * without a file where no title of the move goes stays as it is and refuses nothing.
     */
    public function testATitleWithoutAFileJoinsTheTitleThatMovesToItsFolder(): void
    {
        $new = $this->newRoot;
        $this->linkFilesToTitle(1);
        $this->db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (12, '{$new}/Music/Artist', '2026-10-20', '2026-10-20'), (13, '{$new}/Music/Left', '2026-10-20', '2026-10-20')");

        $preview = self::assertSucceeded($this->mover()->preview($this->move(self::OLD, $new)));
        self::assertSame([], $preview->refusals);
        self::assertSucceeded($this->mover()->move($this->move(self::OLD, $new), 72));

        self::assertSame(
            [[1, $new . '/Music/Artist', null], [12, self::OLD . '/Music/Artist', 1], [13, $new . '/Music/Left', null]],
            $this->rows('SELECT id, title_path, merged_into_id FROM media_titles WHERE id IN (1, 12, 13) ORDER BY id'),
        );
        self::assertSame([[1, 12, 'location']], $this->rows("SELECT media_title_id, other_title_id, json_extract(value, '$.evidence') FROM media_title_events WHERE action = " . \App\Library\TitleHistory\TitleEventAction::Merged->value));

        self::assertSucceeded($this->titleMerge()->split(12, \App\Library\TitleHistory\TitleChangeCause::person(), true, '2026-10-29 00:00:00'));
        self::assertSame([[12, null]], $this->rows('SELECT id, merged_into_id FROM media_titles WHERE id = 12'));
    }

    /**
     * A title without a file at the folder a title of the move takes, that cannot join it because it is
     * merged into another title, still refuses, because one folder belongs to one title. A title there
     * with a live file refuses as before.
     */
    public function testATitleWithoutAFileThatCannotJoinStillRefusesTheMove(): void
    {
        $new = $this->newRoot;
        $this->linkFilesToTitle(1);
        $this->db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at, merged_into_id) VALUES (12, '{$new}/Music/Artist', '2026-10-20', '2026-10-20', 2)");

        $preview = self::assertSucceeded($this->mover()->preview($this->move(self::OLD, $new)));

        self::assertSame([$new . ' already holds 0 files, 1 title, and 0 library paths in the index, such as ' . $new . '/Music/Artist, so the move would leave two rows for one file.'], $preview->refusals);
    }

    /** A season folder renamed inside its title folder is held up by no title merged into that title that still names the new season folder. */
    public function testASeasonFolderTakesTheNameAMergedTitleStillHas(): void
    {
        $title = self::OLD . '/Music/Artist';
        $this->db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at, merged_into_id) VALUES (11, '{$title}/Season 01', '2026-10-27', '2026-10-27', 1)");

        self::assertSame(1, $this->repository()->conflictsUnder($title . '/Season 01')->getValue()['titles']);
        self::assertSame(0, $this->repository()->conflictsUnder($title . '/Season 01', $title . '/Season 1')->getValue()['titles']);
        self::assertSucceeded($this->repository()->rewrite($this->move($title . '/Season 1', $title . '/Season 01')));
        self::assertSame([$title, $title . '/Season 1'], $this->column('SELECT title_path FROM media_titles WHERE id IN (1, 11) ORDER BY id'));
    }

    /** A queued job moves with the location, and a job that ran or a queued second move keeps it. */
    public function testQueuedJobsMoveAndASecondQueuedMoveKeepsItsLocation(): void
    {
        $old = self::OLD;
        $new = $this->newRoot;
        $this->insertRow('jobs', ['task_key' => 'f728f9a2', 'status' => 'running', 'options_json' => '{"old_prefix":"' . $old . '","new_prefix":"' . $new . '"}']);
        $runningId = (int) $this->db->lastInsertRowID();
        StoredRuns::open($this->db);
        $this->insertRow('stored_runs', ['task_key' => 'bb3ab062', 'status' => 'queued', 'target_paths_json' => '["' . $old . '/Music"]', 'options_json' => '{"output_dir":"' . $old . '/Music/out","limits":{}}', 'plan_json' => '[{"path":"' . $old . '/Music/Artist/01.mp3"}]']);
        $this->insertRow('stored_runs', ['task_key' => 'bb3ab062', 'status' => 'completed', 'target_paths_json' => '["' . $old . '/Music"]']);
        $this->insertRow('jobs', ['task_key' => 'f728f9a2', 'status' => 'queued', 'options_json' => '{"old_prefix":"' . $old . '","new_prefix":"/srv/other"}']);

        $report = self::assertSucceeded($this->mover()->move($this->move($old, $new), $runningId));

        self::assertSame(1, $report['rows']['jobs.queued']);
        self::assertSame([
            ['running', null, '{"old_prefix":"' . $old . '","new_prefix":"' . $new . '"}', null],
            ['queued', '["' . $new . '/Music"]', '{"output_dir":"' . $new . '/Music/out","limits":{}}', '[{"path":"' . $new . '/Music/Artist/01.mp3"}]'],
            ['completed', '["' . $old . '/Music"]', '{}', null],
            ['queued', null, '{"old_prefix":"' . $old . '","new_prefix":"/srv/other"}', null],
        ], array_map(static fn(array $row): array => array_values($row), $this->rows('SELECT status, target_paths_json, options_json, plan_json FROM stored_runs ORDER BY id')));
    }

    /** A saved path pattern that names the old location is listed and left as written. */
    public function testPathPatternsNamingTheOldLocationAreListedAndKept(): void
    {
        $old = self::OLD;
        $anchored = '#^' . $old . '/Music/Specials#';
        $escaped = '/^' . str_replace('/', '\\/', $old) . '\\/Music/';
        $options = ['exclude_paths' => [$anchored, $escaped, '#/srv/library/media2/#']];
        $this->insertRow('task_presets', ['preset_name' => 'Skip', 'task_key' => 'bb3ab062', 'options_json' => (string) Json::encodeValue($options)]);

        $preview = self::assertSucceeded($this->mover()->preview($this->move($old, $this->newRoot)));
        self::assertSucceeded($this->mover()->move($this->move($old, $this->newRoot)));

        self::assertContains('2 saved path patterns name ' . $old . ' and stay as written, such as ' . $anchored . '. Edit them after the move.', $preview->hazards);
        self::assertSame($options, Json::decodeObjectOrEmpty($this->column("SELECT options_json FROM task_presets WHERE preset_name = 'Skip'")[0]));
    }

    /** A move records itself until it commits, and refuses while another move holds the record. */
    public function testAMoveRefusesWhileAnotherMoveHoldsItsRecord(): void
    {
        $journalPath = $this->tempDir . '/media-location-move.json';
        $running = new MediaLocationMoveJournal($journalPath);
        self::assertSucceeded($running->begin([], 'running'));
        try {
            $refused = $this->mover()->move($this->move(self::OLD, $this->newRoot));
        } finally {
            $running->end();
        }

        self::assertTrue($refused->isInvalidArgumentFailure());
        self::assertSame('Another media location move is running.', $refused->getMessage());
        self::assertSame(self::OLD . '/Music/Artist/01.mp3', $this->column('SELECT file_path FROM media_files ORDER BY id')[0]);

        self::assertSucceeded($this->mover()->move($this->move(self::OLD, $this->newRoot)));
        self::assertFileDoesNotExist($journalPath);
    }

    public function testPreviewRefusesANewLocationThatDoesNotOpen(): void
    {
        $missing = $this->newRoot . '-missing';

        $preview = self::assertSucceeded($this->mover()->preview($this->move(self::OLD, $missing)));

        self::assertCount(1, $preview->refusals);
        self::assertStringStartsWith($missing . ' does not open as a folder.', $preview->refusals[0]);
        self::assertSame(0, $preview->sampled);
    }

    public function testAMoveWhoseSampleMostlyMissesChangesNothing(): void
    {
        file_put_contents($this->newRoot . '/Music/Artist/02.mp3', 'resized');
        touch($this->newRoot . '/Music/Artist/02.mp3', 1_700_000_002);

        $result = $this->mover()->move($this->move(self::OLD, $this->newRoot));

        self::assertTrue($result->isInvalidArgumentFailure(), $result->getMessage());
        self::assertStringContainsString('2 of 3 sampled files are at the new location', $result->getMessage());
        self::assertSame(self::OLD . '/Music/Artist/01.mp3', $this->column('SELECT file_path FROM media_files ORDER BY id')[0]);
    }

    public function testAFailureBeforeTheCommitPutsBothStoresBack(): void
    {
        $before = Json::decodeObjectOrEmpty((string) file_get_contents($this->configPath));
        // The database refuses the record of the commit, so the transaction is taken back.
        $this->db->exec("CREATE TRIGGER refuse_commit_mark BEFORE INSERT ON app_settings WHEN NEW.setting_key = 'media_location.committed_move' BEGIN SELECT RAISE(ABORT, 'refused'); END");

        $result = $this->mover()->move($this->move(self::OLD, $this->newRoot));

        self::assertTrue($result->isFailure());
        self::assertSame(self::OLD . '/Music/Artist/01.mp3', $this->column('SELECT file_path FROM media_files ORDER BY id')[0]);
        self::assertSame([self::OLD . '/Music/Artist'], $this->column('SELECT folder_path FROM runtime.mediamanager_artist_folders'));
        self::assertSame(['1'], $this->column("SELECT json_extract(settings_json, '$.path_mappings') IS NULL FROM connections WHERE config_key = 'sonarr_main'"));
        self::assertSame($before, Json::decodeObjectOrEmpty((string) file_get_contents($this->configPath)));
        self::assertFileDoesNotExist($this->tempDir . '/media-location-move.json');
    }

    /** A move whose process stopped after config.json was written and before the commit has config.json put back at the next start. */
    public function testTheNextStartPutsBackTheConfigJsonOfAMoveThatNeverCommitted(): void
    {
        $before = Json::decodeObjectOrEmpty((string) file_get_contents($this->configPath));
        $journal = new MediaLocationMoveJournal($this->tempDir . '/media-location-move.json');
        self::assertTrue($journal->begin($before, 'never committed')->isSuccess());
        $journal->end(keep: true);
        $moved = $before;
        $moved['path_mappings'] = ['client_mounts' => ['X:' => '/srv/library/downloads']] + (is_array($before['path_mappings'] ?? null) ? $before['path_mappings'] : []);
        file_put_contents($this->configPath, Json::encodeValue($moved));

        self::assertTrue($this->mover()->settleInterrupted()->isSuccess());

        self::assertSame($before['path_mappings'], Json::decodeObjectOrEmpty((string) file_get_contents($this->configPath))['path_mappings'] ?? null);
    }

    /** A move that committed before its process stopped keeps the config.json it wrote. */
    public function testTheNextStartKeepsTheConfigJsonOfAMoveThatCommitted(): void
    {
        $before = Json::decodeObjectOrEmpty((string) file_get_contents($this->configPath));
        $journal = new MediaLocationMoveJournal($this->tempDir . '/media-location-move.json');
        self::assertTrue($journal->begin($before, 'committed')->isSuccess());
        $journal->end(keep: true);
        $this->db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('media_location.committed_move', 'committed')");
        $moved = $before;
        $moved['path_mappings'] = ['client_mounts' => ['X:' => '/srv/library/downloads']] + (is_array($before['path_mappings'] ?? null) ? $before['path_mappings'] : []);
        file_put_contents($this->configPath, Json::encodeValue($moved));

        self::assertTrue($this->mover()->settleInterrupted()->isSuccess());

        $after = Json::decodeObjectOrEmpty((string) file_get_contents($this->configPath));
        self::assertIsArray($after['path_mappings'] ?? null);
        self::assertSame(['X:' => '/srv/library/downloads'], $after['path_mappings']['client_mounts'] ?? null);
    }

    public function testWindowsHazardsCountLongPathsReservedNamesAndCasePairs(): void
    {
        $long = self::OLD . '/Music/' . str_repeat('a', 250) . '.mp3';
        foreach ([$long, self::OLD . '/Music/Thumbs.db:encryptable', self::OLD . '/Music/Artist/Cover.jpg', self::OLD . '/Music/Artist/cover.jpg'] as $path) {
            $this->insertFile($path, 0, 0, false);
        }

        $hazards = self::assertSucceeded($this->repository()->windowsHazards($this->move(self::OLD, 'Z:'), true));

        self::assertSame(['long_paths' => 1, 'longest' => mb_strlen($long) - 16, 'reserved_names' => 1, 'case_pairs' => 1], $hazards);
    }

    /** A hazard counted once reads in the singular, verb included. */
    public function testOneHazardEachReadsInTheSingular(): void
    {
        $long = self::OLD . '/Music/' . str_repeat('a', 250) . '.mp3';
        $this->insertFile($long, 0, 0, false);
        $this->insertFile(self::OLD . '/Music/Thumbs.db:encryptable', 0, 0, false);

        $preview = self::assertSucceeded($this->mover()->preview($this->move(self::OLD, 'Q:/library')));

        self::assertSame([
            sprintf('1 path reaches 260 characters or more after the move, the longest %d. Windows tools that lack long path support cannot open them.', mb_strlen($long) - mb_strlen(self::OLD) + mb_strlen('Q:/library')),
            '1 path holds a character Windows does not allow in a name, such as a colon.',
        ], $preview->hazards);
    }

    public function testRewriteCountsCharactersInAMultibytePrefix(): void
    {
        $this->insertFile('/médiа/库/Show/ep.mkv', 0, 0, false);

        self::assertSucceeded($this->repository()->rewrite($this->move('/médiа/库', '/srv/新')));

        self::assertContains('/srv/新/Show/ep.mkv', $this->column('SELECT file_path FROM media_files'));
    }

    public function testTheSampleSpreadsThroughTheWholeFolder(): void
    {
        for ($index = 10; $index < 40; $index++) {
            $this->insertFile(self::OLD . '/Videos/' . $index . '.mkv', 1, 1, false);
        }

        $sample = self::assertSucceeded($this->repository()->sampleLiveFiles(self::OLD . '/Videos', 5));

        self::assertSame(['10', '16', '22', '28', '34'], array_map(static fn(array $file): string => basename($file['path'], '.mkv'), $sample));
    }

    private function seed(): void
    {
        $this->db->exec("INSERT INTO libraries (id, config_key, name) VALUES (1, 'music', 'Music'), (2, 'other', 'Other')");
        $this->db->exec("INSERT INTO library_paths (id, library_id, path) VALUES (1, 1, '" . self::OLD . "/Music'), (2, 2, '/srv/library/media2/Other')");
        $this->db->exec("INSERT INTO library_paths (id, library_id, path, deleted_at) VALUES (3, 1, '" . self::OLD . "/Retired', '2026-10-01 00:00:00')");
        $this->db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '" . self::OLD . "/Music/Artist', '2026-10-27 00:00:00', '2026-10-27 00:00:00'), (2, '/srv/library/media2/Other', '2026-10-27 00:00:00', '2026-10-27 00:00:00')");

        mkdir($this->newRoot . '/Music/Artist', 0777, true);
        foreach (['01', '02', '03'] as $index => $name) {
            $file = $this->newRoot . '/Music/Artist/' . $name . '.mp3';
            file_put_contents($file, str_repeat('x', 10 + $index));
            touch($file, 1_700_000_000 + $index);
            $this->insertFile(self::OLD . '/Music/Artist/' . $name . '.mp3', 10 + $index, 1_700_000_000 + $index, false);
        }
        $goneId = $this->insertFile(self::OLD . '/Music/Artist/gone.mp3', 5, 5, true);
        $this->insertFile('/srv/library/media2/Other/x.mkv', 1, 1, false);
        $this->db->exec("INSERT INTO media_file_trash_entries (media_file_id, trashed_path) VALUES ({$goneId}, '" . self::OLD . "/Trash/gone.mp3')");
        $this->db->exec("INSERT INTO task_trash_copies (media_file_id, source_path, library_root, job_id, task_key, role, trash_path, original_path, created_at)
            VALUES ({$goneId}, '" . self::OLD . "/Music/Artist/gone.mp3', '" . self::OLD . "/Music', 1, 'task', 'original_subtitle', '" . self::OLD . "/Trash/gone.lrc', '" . self::OLD . "/Music/Artist/gone.lrc', '2026-10-27 00:00:00'),
                   ({$goneId}, '/srv/library/media2/Other/x.mkv', NULL, 1, 'task', 'original_subtitle', '/srv/trash/x.srt', NULL, '2026-10-27 00:00:00')");

        $this->db->exec("INSERT INTO schedules (schedule_name, task_key, next_due_at, target_paths_json) VALUES ('Nightly', 'bb3ab062', '2026-10-28 00:00:00', '[\"" . self::OLD . "/Music\",\"/elsewhere\"]')");
        $this->db->exec("INSERT INTO task_presets (preset_name, task_key, options_json) VALUES ('Out', 'bb3ab062', '{\"output_dir\":\"" . self::OLD . "/Music/out\",\"count\":1}')");
        $this->db->exec("INSERT INTO runtime.mediamanager_artist_folders (connection_id, folder_path, remote_artist_id, checked_at) VALUES (1, '" . self::OLD . "/Music/Artist', 7, '2026-10-27 00:00:00')");
        $this->db->exec("INSERT INTO runtime.cache_mkvmerge_entries (path, modified, filesize, payload_json) VALUES ('" . self::OLD . "/Music/Artist/01.mp3', 1, 1, 'old'), ('{$this->newRoot}/Music/Artist/01.mp3', 1, 1, 'stale')");
        $this->db->exec("INSERT INTO runtime.directory_write_probes (path, kind, status, probed_at, probed_by) VALUES ('" . self::OLD . "/Music', 'library', 'writable', '2026-10-27 00:00:00', 'test'), ('/srv/elsewhere', 'library', 'writable', '2026-10-27 00:00:00', 'test')");
        $this->db->exec("INSERT INTO app_settings (setting_key, setting_value, created_at, updated_at) VALUES ('path_nav_recent_paths', '[{\"path\":\"" . self::OLD . "/Music/Artist\",\"at\":1}]', '2026-10-27', '2026-10-27'), ('track_preset_builder.sample_file', '" . self::OLD . "/Music/Artist/01.mp3', '2026-10-27', '2026-10-27'), ('theme', 'dark', '2026-10-27', '2026-10-27')");

        $this->db->exec("INSERT INTO connections (id, config_key, name, type, enabled, address, port, api_key) VALUES (5, 'sonarr_main', 'Sonarr Main', 'sonarr', 1, 'sonarr.invalid', 8989, '')");
        $this->db->exec("UPDATE library_paths SET media_manager_connection_id = 5, media_type = 'series' WHERE id = 1");
        file_put_contents($this->configPath, Json::encodeValue([
            'schema_version' => 5,
            'global_config' => [],
            // The display mount's client side is the new root, so after the move it reads itself.
            'path_mappings' => ['client_mounts' => [$this->newRoot => self::OLD, 'X:' => '/srv/library/downloads'], 'client_filesystem' => 'windows'],
        ]));
    }

    /** Gives title `$titleId` one item and puts every file under its folder on it. */
    private function linkFilesToTitle(int $titleId): void
    {
        $now = '2026-10-27 00:00:00';
        $this->db->exec("INSERT INTO media_volumes (media_title_id, number, created_at, updated_at) VALUES ({$titleId}, 1, '{$now}', '{$now}')");
        $this->db->exec("INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at) VALUES ((SELECT id FROM media_volumes WHERE media_title_id = {$titleId}), {$titleId}, 1, '{$now}', '{$now}')");
        $this->db->exec("INSERT INTO media_items (media_title_id, part_number, created_at, updated_at) VALUES ({$titleId}, 1, '{$now}', '{$now}')");
        $this->db->exec("UPDATE media_files SET media_item_id = (SELECT id FROM media_items WHERE media_title_id = {$titleId})
            WHERE file_path >= (SELECT title_path FROM media_titles WHERE id = {$titleId}) || '/' AND file_path < (SELECT title_path FROM media_titles WHERE id = {$titleId}) || '0'");
    }

    private function titleMerge(): \App\Library\Identity\TitleMerge
    {
        $factory = new SqliteRunnerFactory();
        $transaction = new \App\Library\Files\MediaWriteTransaction($this->main, $this->logger, $factory);

        return new \App\Library\Identity\TitleMerge(
            $transaction,
            new \App\Library\Identity\TitleMergeRepository($this->main, $this->logger, $factory),
            new \App\Library\Identity\TitleFoldRepository($this->main, $this->logger, $factory),
            new \App\Library\Identity\MediaIdentityRepository($this->main, $this->logger, $factory),
            (new \Tests\Support\TitleTagStackFactory($this->main, $this->logger, $factory, $transaction))->changes,
            new \App\Library\TitleHistory\TitleHistory($this->main, $this->logger, $factory),
            $this->logger,
            new \App\Core\Database\WriteLockTurns(new \App\Core\Utils\SystemMonotonicClock()),
        );
    }

    private function insertFile(string $path, int $size, int $mtime, bool $deleted): int
    {
        $statement = $this->db->prepare('INSERT INTO media_files (file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason) VALUES (:path, :name, :ext, :size, :mtime, :created, :deleted, :reason)');
        self::assertNotFalse($statement);
        $statement->bindValue(':path', $path, SQLITE3_TEXT);
        $statement->bindValue(':name', basename($path), SQLITE3_TEXT);
        $statement->bindValue(':ext', pathinfo($path, PATHINFO_EXTENSION), SQLITE3_TEXT);
        $statement->bindValue(':size', $size, SQLITE3_INTEGER);
        $statement->bindValue(':mtime', $mtime, SQLITE3_INTEGER);
        $statement->bindValue(':created', '2026-10-27 00:00:00', SQLITE3_TEXT);
        $statement->bindValue(':deleted', $deleted ? '2026-10-27 00:00:00' : null, $deleted ? SQLITE3_TEXT : SQLITE3_NULL);
        $statement->bindValue(':reason', $deleted ? 'missing' : null, $deleted ? SQLITE3_TEXT : SQLITE3_NULL);
        self::assertNotFalse($statement->execute());

        return (int) $this->db->lastInsertRowID();
    }

    /** @param array<string, string> $values */
    private function insertRow(string $table, array $values): void
    {
        $statement = $this->db->prepare(sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $table,
            implode(', ', array_keys($values)),
            implode(', ', array_map(static fn(string $column): string => ':' . $column, array_keys($values))),
        ));
        self::assertNotFalse($statement);
        foreach ($values as $column => $value) {
            $statement->bindValue(':' . $column, $value, SQLITE3_TEXT);
        }
        self::assertNotFalse($statement->execute());
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        return array_map(static fn(array $row): string => Cast::toString(reset($row)), $this->rows($sql, SQLITE3_ASSOC));
    }

    /** @return list<array<int|string, mixed>> */
    private function rows(string $sql, int $mode = SQLITE3_NUM): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray($mode)) !== false) {
            $rows[] = $row;
        }
        $result->finalize();

        return $rows;
    }

    private function move(string $old, string $new, int $libraryId = 0): MediaLocationMove
    {
        return self::assertSucceeded(MediaLocationMove::fromInput($old, $new, $libraryId));
    }

    private function repository(): MediaLocationMoveRepository
    {
        return new MediaLocationMoveRepository($this->main, $this->logger, new SqliteRunnerFactory());
    }

    private function mover(): MediaLocationMover
    {
        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->configPath);
        $handler = new ResultHandler($this->logger);
        $stored = new StoredLibrariesAndConnections($this->main, new SqliteRunnerFactory(), $this->logger);

        return new MediaLocationMover(
            $this->repository(),
            new MediaLocationMoveJournal($this->tempDir . '/media-location-move.json'),
            new MediaLocationFileCheck(),
            new AppSettingsRepository($this->main, $this->logger, new SqliteRunnerFactory(), $this->cache, $handler),
            new ConfigJsonStore(new ConfigDocumentLoader(), new ConfigNormalizer(), $this->cache, $handler),
            $config,
            $stored,
            new ConnectionRepository($this->main, new SqliteRunnerFactory(), $this->logger, self::createStub(ConnectionTypeChangePurge::class), self::createStub(ConnectionDataClearRepository::class)),
            new LibrariesAndConnectionsCopy($config, $stored, $this->logger),
            $this->cache,
            $handler,
            $this->logger,
            $this->main,
            new SqliteRunnerFactory(),
            $this->titleMerge(),
        );
    }

    /** The value at a key path, asserting every level on the way is an array that has the key. */
    private static function at(mixed $value, int|string ...$keys): mixed
    {
        foreach ($keys as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }
}
