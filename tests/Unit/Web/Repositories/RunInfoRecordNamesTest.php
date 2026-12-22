<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\RecordKind;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaServer\EpisodeOrders\KeptOrderRead;
use App\MediaServer\EpisodeOrders\KeptOrderRepository;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShowOrder;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\LookForNewOrdersSystemTask;
use App\Tasks\System\SetEpisodeOrderSystemTask;
use App\Tasks\System\WatchHistoryRestoreSystemTask;
use App\Web\Repositories\RunInfoRecordNames;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Run info names the rows of this installation that a run's options hold by their ids: a series
 * with its order by the series title and the order's name, a title by its title, and a file by its
 * file name, so a person never reads "12=order:tmdbGroup-5b29e5d40e0a265fed0027dd".
 */
final class RunInfoRecordNamesTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private const string THEN = '2026-12-22 00:00:00';

    private SqliteConnection $db;
    private RunInfoRecordNames $names;
    private KeptOrderRepository $kept;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('run-info-record-names');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $main->getDb();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        self::assertSucceeded((new RuntimeDatabase($logger, $dir))->ensureAttached($this->db));
        foreach ([12 => 'Dragon Ball Super', 13 => 'Naruto', 14 => 'Hamtaro'] as $id => $title) {
            self::assertTrue($this->db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$id}, '{$title}', '/tv/{$title}', 'series', '" . self::THEN . "', '" . self::THEN . "')"));
        }
        $this->kept = new KeptOrderRepository($main, $logger, new SqliteRunnerFactory());
        $this->names = new RunInfoRecordNames($main, $logger, new SqliteRunnerFactory(), $this->kept, new ResultHandler($logger));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * An order named by its id reads as the media server named it when Tabularr last read the
     * series there, then as the TMDB episode group Tabularr holds, then by its kind, and an order
     * asked for by its kind reads as the dialog names it.
     */
    public function testEachSeriesReadsAsItsTitleAndTheNameOfItsOrder(): void
    {
        self::assertSucceeded($this->kept->keep(3, 12, new KeptOrderRead('server', 1, [self::show('The Movie Database (Sagas)')], [])));
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'tmdb', 'TMDB', 'themoviedb')"), $this->db->lastErrorMsg());
        self::assertTrue($this->db->exec("INSERT INTO metadataprovider_episode_orders (media_title_id, connection_id, service, episode_order, order_id, name, seasons_json, members_json, fetched_at, created_at, updated_at)
            VALUES (13, 1, 'themoviedb', 'alternate', '638e16530e64af00deabedd4', 'Story Arcs', '[]', '[]', 'now', 'now', 'now')"), $this->db->lastErrorMsg());

        $names = $this->names->of(self::schema(SetEpisodeOrderSystemTask::class), [
            SetEpisodeOrderSystemTask::OPTION_CONNECTION => ['3'],
            SetEpisodeOrderSystemTask::OPTION_SERIES     => ['12=order:tmdbGroup-5b29e5d40e0a265fed0027dd', '13=order:tmdbGroup-638e16530e64af00deabedd4', '14=order:tvdbDvd', '15=best', '14=library'],
            SetEpisodeOrderSystemTask::OPTION_PRESERVE   => ['13', '99'],
        ]);

        self::assertSame([
            SetEpisodeOrderSystemTask::OPTION_SERIES   => ['Dragon Ball Super: The Movie Database (Sagas)', 'Naruto: TMDB Story Arcs', 'Hamtaro: TVDB DVD', 'Removed Record: Closest Order', 'Hamtaro: Library Default'],
            SetEpisodeOrderSystemTask::OPTION_PRESERVE => ['Naruto', 'Removed Record'],
        ], $names);
    }

    /**
     * A TMDB episode group the server no longer lists reads as the group's name Tabularr holds, such
     * as "TMDB Story Arcs", though Tabularr keeps a read of the series on that server, because the
     * kept read names only the orders it lists. A series that is gone, and a group Tabularr holds no
     * name of, read by their kind.
     */
    public function testAGroupTheKeptReadNoLongerListsReadsAsItsStoredName(): void
    {
        self::assertSucceeded($this->kept->keep(3, 13, new KeptOrderRead('server', 1, [self::show('The Movie Database (Sagas)')], [])));
        self::assertSucceeded($this->kept->keep(3, 14, new KeptOrderRead('server', 1, [self::show('The Movie Database (Sagas)')], [])));
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'tmdb', 'TMDB', 'themoviedb')"), $this->db->lastErrorMsg());
        self::assertTrue($this->db->exec("INSERT INTO metadataprovider_episode_orders (media_title_id, connection_id, service, episode_order, order_id, name, seasons_json, members_json, fetched_at, created_at, updated_at)
            VALUES (13, 1, 'themoviedb', 'alternate', '638e16530e64af00deabedd4', 'Story Arcs', '[]', '[]', 'now', 'now', 'now')"), $this->db->lastErrorMsg());

        $names = $this->names->of(self::schema(SetEpisodeOrderSystemTask::class), [
            SetEpisodeOrderSystemTask::OPTION_CONNECTION => ['3'],
            SetEpisodeOrderSystemTask::OPTION_SERIES     => [
                '99=order:tmdbGroup-638e16530e64af00deabedd4',
                '13=order:tmdbGroup-638e16530e64af00deabedd4',
                '14=order:tmdbGroup-aaaaaaaaaaaaaaaaaaaaaaaa',
                '13=order:tmdbGroup-5b29e5d40e0a265fed0027dd',
            ],
        ]);

        self::assertSame([SetEpisodeOrderSystemTask::OPTION_SERIES => [
            'Removed Record: TMDB Episode Group',
            'Naruto: TMDB Story Arcs',
            'Hamtaro: TMDB Episode Group',
            'Naruto: The Movie Database (Sagas)',
        ]], $names);
    }

    /** A title option of another task, and a file option, read the same way. */
    public function testTitlesAndFilesReadByTheirNames(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (40, '/tv/Naruto/Season 01/Naruto - S01E01.mkv', 'Naruto - S01E01.mkv', 'mkv', 1, 1, 'n')"));

        self::assertSame(
            [WatchHistoryRestoreSystemTask::OPTION_TITLES => ['Hamtaro', 'Dragon Ball Super']],
            $this->names->of(self::schema(WatchHistoryRestoreSystemTask::class), [WatchHistoryRestoreSystemTask::OPTION_TITLES => ['14', '12']]),
        );
        self::assertSame(
            [LookForNewOrdersSystemTask::OPTION_SERIES => ['Naruto']],
            $this->names->of(self::schema(LookForNewOrdersSystemTask::class), [LookForNewOrdersSystemTask::OPTION_SERIES => '13']),
        );
        self::assertSame(
            ['restore_media_file_id' => ['Naruto - S01E01.mkv']],
            $this->names->of([['key' => 'restore_media_file_id', RecordKind::KEY => RecordKind::MediaFile]], ['restore_media_file_id' => 40]),
        );
        self::assertSame([], $this->names->of(self::schema(SetEpisodeOrderSystemTask::class), [SetEpisodeOrderSystemTask::OPTION_PRESERVE => []]));
    }

    /**
     * A trash copy reads as its file name in the trash, a calibration run as "Run #N", and an option
     * that holds a JSON list as how many it holds, so a person never reads a copy id or the JSON.
     * A copy or a run that is gone reads as such.
     */
    public function testACopyARunAndTheJsonListsReadAsANameAndACount(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO task_trash_copies (id, media_file_id, source_path, job_id, task_key, role, trash_path, created_at)
            VALUES (7, 40, '/tv/Naruto/Season 01/Naruto - S01E01.mkv', 3, 'k', 'backup', '/trash/.trash/Convert/Naruto - S01E01.mkv.trashed', 'n')"), $this->db->lastErrorMsg());
        $upgrades = '[{"type":"sonarr","file":"/tv/a.mkv","title":"/tv","upgrade":"/tv/b.mkv","id":"1"},{"type":"sonarr","file":"/tv/c.mkv","title":"/tv","upgrade":"/tv/d.mkv","id":"2"}]';

        self::assertSame(['restore_copy_id' => ['Naruto - S01E01.mkv']], $this->names->of(self::schema(\App\Tasks\System\BackupCopyRestoreSystemTask::class), ['restore_copy_id' => 7]));
        self::assertSame(['restore_copy_id' => ['Removed Record']], $this->names->of(self::schema(\App\Tasks\System\BackupCopyRestoreSystemTask::class), ['restore_copy_id' => 8]));
        self::assertTrue($this->db->exec("INSERT INTO runtime.metadataprovider_calibration_runs (id, provider, level, scope, styles_json, state, started_at) VALUES (12, 'tmdb', 'full', 'all', '[]', 'finished', 'n')"), $this->db->lastErrorMsg());
        self::assertSame(['rescore_run' => ['Run #12']], $this->names->of(self::schema(\App\Tasks\System\MatcherCalibrationSystemTask::class), ['rescore_run' => 12]));
        self::assertSame(['rescore_run' => ['Removed Record']], $this->names->of(self::schema(\App\Tasks\System\MatcherCalibrationSystemTask::class), ['rescore_run' => 13]));
        self::assertSame(['upgrades_json' => ['2 replaced files']], $this->names->of(self::schema(\App\Tasks\System\CleanUpAfterUpgradesSystemTask::class), ['upgrades_json' => $upgrades]));
        self::assertSame(['trash_selection' => ['3 rows']], $this->names->of(self::schema(\App\Tasks\System\TrashEmptySystemTask::class), ['trash_selection' => '["file:4","copy:7","copy:9"]']));
        self::assertSame(['trash_selection' => ['1 row']], $this->names->of(self::schema(\App\Tasks\System\TrashEmptySystemTask::class), ['trash_selection' => '["file:4"]']));
        self::assertSame([], $this->names->of(self::schema(\App\Tasks\System\TrashEmptySystemTask::class), ['trash_selection' => '']));
    }

    /**
     * Matcher Calibration's Title Scope reads in words, and a library path by its folder, so a person
     * never reads "sample", "all", or "path:3". A library path that is gone reads as such, and a
     * scope that is none of the three shows as it is.
     */
    public function testTheTitleScopeReadsInWords(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO libraries (id, config_key, name) VALUES (1, 'tv', 'TV')"), $this->db->lastErrorMsg());
        self::assertTrue($this->db->exec("INSERT INTO library_paths (id, library_id, path) VALUES (3, 1, '/media/TV Shows')"), $this->db->lastErrorMsg());
        self::assertTrue($this->db->exec("INSERT INTO library_paths (id, library_id, path, deleted_at) VALUES (4, 1, '/media/Old Shows', '" . self::THEN . "')"), $this->db->lastErrorMsg());
        $schema = self::schema(\App\Tasks\System\MatcherCalibrationSystemTask::class);

        self::assertSame(['scope' => ['A Sample of Titles']], $this->names->of($schema, ['scope' => 'sample']));
        self::assertSame(['scope' => ['Every Movie and Series']], $this->names->of($schema, ['scope' => 'all']));
        self::assertSame(['scope' => ['/media/TV Shows']], $this->names->of($schema, ['scope' => 'path:3']));
        self::assertSame(['scope' => ['Removed Folder']], $this->names->of($schema, ['scope' => 'path:4']));
        self::assertSame(['scope' => ['Removed Folder']], $this->names->of($schema, ['scope' => 'path:99']));
        self::assertSame(['scope' => ['everything']], $this->names->of($schema, ['scope' => 'everything']));
        // The task reads the scope in lower case and without the spaces around it, so a typed one reads as what it runs.
        self::assertSame(['scope' => ['Every Movie and Series']], $this->names->of($schema, ['scope' => ' ALL ']));
        self::assertSame(['scope' => ['A Sample of Titles']], $this->names->of($schema, ['scope' => 'Sample']));
        self::assertSame(['scope' => ['/media/TV Shows']], $this->names->of($schema, ['scope' => 'PATH:3']));
        self::assertSame(['scope' => ['Everything']], $this->names->of($schema, ['scope' => 'Everything']));
    }

    /** Every option that holds the ids of titles or files of this installation says which, so Run info names them. */
    public function testTheOptionsThatHoldTitlesOrFilesDeclareWhichTheyHold(): void
    {
        $declared = [];
        foreach ((new TaskRegistry())->all() as $definition) {
            foreach ($definition->getOptionsSchema() as $field) {
                if (is_array($field) && RecordKind::ofField($field) !== null) {
                    $declared[$definition->getKey() . ' ' . \App\Core\Utils\Cast::toString($field['key'] ?? '')] = RecordKind::ofField($field);
                }
            }
        }

        self::assertSame(RecordKind::SeriesOrder, $declared[TaskKeys::of(SetEpisodeOrderSystemTask::class) . ' ' . SetEpisodeOrderSystemTask::OPTION_SERIES] ?? null);
        self::assertSame(RecordKind::Title, $declared[TaskKeys::of(SetEpisodeOrderSystemTask::class) . ' ' . SetEpisodeOrderSystemTask::OPTION_PRESERVE] ?? null);
        self::assertSame(RecordKind::Title, $declared[TaskKeys::of(LookForNewOrdersSystemTask::class) . ' ' . LookForNewOrdersSystemTask::OPTION_SERIES] ?? null);
        self::assertSame(RecordKind::Title, $declared[TaskKeys::of(WatchHistoryRestoreSystemTask::class) . ' ' . WatchHistoryRestoreSystemTask::OPTION_TITLES] ?? null);
        self::assertSame(2, count(array_filter($declared, static fn(RecordKind $kind): bool => $kind === RecordKind::MediaFile)));
        self::assertSame(RecordKind::TrashCopy, $declared[TaskKeys::of(\App\Tasks\System\BackupCopyRestoreSystemTask::class) . ' restore_copy_id'] ?? null);
        self::assertSame(RecordKind::CalibrationRun, $declared[TaskKeys::of(\App\Tasks\System\MatcherCalibrationSystemTask::class) . ' rescore_run'] ?? null);
        self::assertSame(RecordKind::CalibrationScope, $declared[TaskKeys::of(\App\Tasks\System\MatcherCalibrationSystemTask::class) . ' scope'] ?? null);
        self::assertSame(RecordKind::Upgrades, $declared[TaskKeys::of(\App\Tasks\System\CleanUpAfterUpgradesSystemTask::class) . ' upgrades_json'] ?? null);
        self::assertSame(RecordKind::TrashRows, $declared[TaskKeys::of(\App\Tasks\System\TrashEmptySystemTask::class) . ' trash_selection'] ?? null);
    }

    /** @return array<mixed> */
    private static function schema(string $class): array
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of($class));
        self::assertNotNull($definition);

        return $definition->getOptionsSchema();
    }

    private static function show(string $groupName): ServerShow
    {
        return new ServerShow('100', 'plex://show/1', 'Dragon Ball Super', 2015, '2', 'TV Shows', '', [ShowOrder::of('tmdbGroup-5b29e5d40e0a265fed0027dd', $groupName)], 'tmdbAiring', 1, 3);
    }
}
