<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database\Schema;

use App\Config\Config;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V279TableChangeCounts;
use App\Core\Database\Migration\Steps\V280FilterTableChangeCounts;
use App\Core\Database\Migration\Steps\V284FetchTimesCountedWhenSet;
use App\Core\Database\Migration\Steps\V286FileSignaturesCounted;
use App\Core\Database\Migration\Steps\V288LibrariesCounted;
use App\Core\Database\Migration\Steps\V320MediaServerLibraryOrdersCounted;
use App\Core\Database\Migration\Steps\V365FileFirstModifiedTimes;
use App\Core\Database\Migration\Steps\V366OwedWorkFromRuntimeIndexes;
use App\Core\Database\Migration\Steps\V370CastSourceChangesCounted;
use App\Core\Database\Migration\Steps\V373EpisodeMapTitles;
use App\Core\Database\Migration\Steps\V375SourceJudgmentTables;
use App\Core\Database\Migration\Steps\V377StoredFigures;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\SharedCountsOnTheDatabase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Schema/TableChangeCounts.php
 *
 * On the schema a fresh install builds, each watched table either raises its sequence on an
 * insert or has a trigger that counts it, every column a count names is a column of its table,
 * a write to a watched table moves its count and only its count, and V279, V280, and V284 give an
 * older database what a fresh one has.
 */
final class TableChangeCountsTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use SharedCountsOnTheDatabase;

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('table-change-counts');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
        self::assertTrue($this->db->exec("ATTACH DATABASE '" . $dir . "/runtime.db' AS runtime"));
        (new RuntimeSchema())->ensure($this->db);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * An insert moves a count only through the sequence or a trigger, so each table needs one of
     * them, and a table with a sequence has a trigger as well only when an upsert writes it.
     */
    public function testEachWatchedTableHasASequenceOrAnInsertTrigger(): void
    {
        foreach (['main' => TableChangeCounts::MAIN, 'runtime' => TableChangeCounts::RUNTIME] as $schema => $tables) {
            foreach ($tables as $table => $watch) {
                $sql = RowCast::string($this->db->querySingle("SELECT sql FROM \"$schema\".sqlite_master WHERE type = 'table' AND name = '$table'"));
                self::assertNotSame('', $sql, "$schema.$table exists");
                self::assertTrue($watch['inserts'] || str_contains(strtoupper($sql), 'AUTOINCREMENT'), "$schema.$table has a sequence or an insert trigger");
                $triggers = RowCast::int($this->db->querySingle("SELECT COUNT(*) FROM \"$schema\".sqlite_master WHERE type = 'trigger' AND name GLOB 'app_table_changes_{$table}_*'"));
                self::assertSame($watch['inserts'] ? 3 : 2, $triggers, "$schema.$table has its triggers");
            }
        }
    }

    /**
     * The probe counts a table only while every write to it moves its count, and on the schema a
     * fresh install builds that holds for every watched table, so the memo keeps what it reads.
     */
    public function testTheProbeCountsEveryWatchedTableOfAFreshDatabase(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $probe = new ConnectionChangeProbe($this->main, new SqliteRunnerFactory(), $logger, new ResultHandler($logger));
        $expected = [];
        foreach (array_keys(TableChangeCounts::MAIN) as $table) {
            $expected[] = 'main.' . $table;
        }
        foreach (array_keys(TableChangeCounts::RUNTIME) as $table) {
            $expected[] = 'runtime.' . $table;
        }
        sort($expected);

        $counted = array_keys($probe->changeCounts() ?? []);
        sort($counted);

        self::assertSame($expected, $counted);
    }

    public function testEveryColumnACountNamesIsAColumnOfItsTable(): void
    {
        foreach (TableChangeCounts::MAIN as $table => $watch) {
            $columns = [];
            $info = $this->db->query("SELECT name FROM pragma_table_xinfo('$table')");
            self::assertNotFalse($info);
            while ($row = $info->fetchArray(SQLITE3_ASSOC)) {
                $columns[] = RowCast::string($row['name']);
            }
            $info->finalize();
            self::assertSame([], array_values(array_diff($watch['columns'] ?? [], $columns)), $table);
        }
    }

    /**
     * A file's size, time, and edge hash are counted, so a total size and a duplicate count are
     * kept on the count, which costs almost nothing because the INSERT of a row writes them and a
     * scan writes an edge hash again only into a row that has none. A deletion moves the count too.
     */
    public function testOnlyACountedColumnOfAFileMovesTheFilesCount(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO media_files (file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ('/m/a.mkv', 'a.mkv', 'mkv', 1, 1, 'now')"));
        $start = $this->counts();

        self::assertTrue($this->db->exec('UPDATE media_files SET edge_hash = x\'00\''));
        self::assertTrue($this->db->exec('UPDATE media_files SET file_size = 2'));
        self::assertTrue($this->db->exec('UPDATE media_files SET file_mtime = 2'));
        self::assertTrue($this->db->exec("UPDATE media_files SET deleted_at = 'now', deleted_reason = 'missing'"));
        $now = $this->counts();
        self::assertSame($start['main.media_files'] + 4, $now['main.media_files']);
        unset($start['main.media_files'], $now['main.media_files']);
        self::assertSame($start, $now, 'No other table moved.');
    }

    /**
     * A provider fetch writes its fetch times again on every row it reads, so they move no count
     * while each stays set or stays empty. A first fetch, a forgotten fetch, and a new value in any
     * other column move the count of their table.
     */
    public function testAFetchThatOnlyWritesItsTimesAgainMovesNoCount(): void
    {
        $this->seedProviderRows();
        $start = $this->counts();

        self::assertTrue($this->db->exec("UPDATE metadataprovider_titles SET fetched_at = 'a', updated_at = 'a', episodes_fetched_at = 'a', episode_lists_fetched_at = 'a'"));
        $fetched = $this->counts();
        self::assertSame($start['main.metadataprovider_titles'] + 1, $fetched['main.metadataprovider_titles'], 'A first fetch moves the count.');

        self::assertTrue($this->db->exec("UPDATE metadataprovider_titles SET fetched_at = 'b', updated_at = 'b', episodes_fetched_at = 'b', episode_lists_fetched_at = 'b', refetch_due_by = 'c', title = title, failed_at = NULL"));
        self::assertTrue($this->db->exec("UPDATE metadataprovider_volumes SET fetched_at = 'b', updated_at = 'b', episode_count = episode_count"));
        self::assertTrue($this->db->exec("UPDATE metadataprovider_episode_orders SET fetched_at = 'b', updated_at = 'b', seasons_json = seasons_json"));
        self::assertSame($fetched, $this->counts(), 'A fetch that writes its times again and the values the rows hold moves nothing.');

        self::assertTrue($this->db->exec("UPDATE metadataprovider_titles SET title = 'Another Name'"));
        self::assertTrue($this->db->exec('UPDATE metadataprovider_volumes SET episode_count = 11'));
        self::assertTrue($this->db->exec("UPDATE metadataprovider_episode_orders SET seasons_json = '[1]'"));
        self::assertTrue($this->db->exec('UPDATE metadataprovider_titles SET episodes_fetched_at = NULL'));
        $now = $this->counts();
        self::assertSame($fetched['main.metadataprovider_titles'] + 2, $now['main.metadataprovider_titles'], 'A new name and a forgotten episodes fetch each move the count.');
        self::assertSame($fetched['main.metadataprovider_volumes'] + 1, $now['main.metadataprovider_volumes']);
        self::assertSame($fetched['main.metadataprovider_episode_orders'] + 1, $now['main.metadataprovider_episode_orders']);
    }

    /**
     * A count that asks only whether a title was fetched reads the generated `fetched` column,
     * which is counted, so it is kept across a fetch that writes the time again and read again
     * once the fetch is forgotten. A value that reads the time itself is read each time.
     */
    public function testACountOfFetchedTitlesIsKeptAcrossAFetchThatWritesItsTimeAgain(): void
    {
        $this->seedProviderRows();
        self::assertTrue($this->db->exec("UPDATE metadataprovider_titles SET fetched_at = 'a'"));
        $logger = self::createStub(LoggerInterface::class);
        $memo = $this->sharedCounts($this->main, $logger);
        $runner = (new SqliteRunnerFactory())->createStatementRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
        $reads = ['set' => 0, 'time' => 0];
        $set = static function () use ($runner, &$reads): Result {
            $reads['set']++;

            return $runner->fetchScalarInt('SELECT COUNT(*) FROM metadataprovider_titles WHERE fetched = 1', [], 'fetched titles', LogCategory::forClass(self::class));
        };
        $time = static function () use ($runner, &$reads): Result {
            $reads['time']++;

            return $runner->fetchScalarInt('SELECT COUNT(*) FROM metadataprovider_titles WHERE fetched_at > \'0\'', [], 'titles fetched since', LogCategory::forClass(self::class));
        };

        self::assertSame(1, $memo->remember('set', $set)->getValue());
        self::assertTrue($memo->remember('time', $time)->isSuccess());
        self::assertTrue($this->db->exec("UPDATE metadataprovider_titles SET fetched_at = 'b', updated_at = 'b'"));
        self::assertSame(1, $memo->remember('set', $set)->getValue());
        self::assertTrue($memo->remember('time', $time)->isSuccess());
        self::assertSame(['set' => 1, 'time' => 2], $reads, 'The count of fetched titles was kept, and the read of the time was not.');

        self::assertTrue($this->db->exec('UPDATE metadataprovider_titles SET fetched_at = NULL'));
        self::assertSame(0, $memo->remember('set', $set)->getValue());
        self::assertSame(2, $reads['set'], 'A forgotten fetch had the count read again.');
    }

    /**
     * A total size, as the Posters view's Total Size and a folder's size read it, is kept across a
     * commit to a table it does not read, such as a setting, and is read again when a new file
     * arrives.
     */
    public function testATotalSizeIsKeptAcrossACommitItDoesNotRead(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO media_files (file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ('/m/a.mkv', 'a.mkv', 'mkv', 5, 1, 'now')"));
        $logger = self::createStub(LoggerInterface::class);
        $memo = $this->sharedCounts($this->main, $logger);
        $runner = (new SqliteRunnerFactory())->createStatementRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
        $reads = 0;
        $total = static function () use ($runner, &$reads): Result {
            $reads++;

            return $runner->fetchScalarInt('SELECT COALESCE(SUM(file_size), 0) FROM media_files WHERE deleted_at IS NULL', [], 'total size', LogCategory::forClass(self::class));
        };

        self::assertSame(5, $memo->remember('total', $total)->getValue());
        self::assertTrue($this->db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('x', 'y')"));
        self::assertSame(5, $memo->remember('total', $total)->getValue());
        self::assertSame(1, $reads, 'The total was kept across a write it does not read.');

        self::assertTrue($this->db->exec("INSERT INTO media_files (file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ('/m/b.mkv', 'b.mkv', 'mkv', 7, 1, 'now')"));
        self::assertSame(12, $memo->remember('total', $total)->getValue());
        self::assertSame(2, $reads, 'A new file had the total read again.');
    }

    /** A choice is inserted by a decision, and its table has no sequence, so its trigger counts it. */
    public function testADecisionMovesTheChoicesCount(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'A', '/m/A', 'movie', 'now', 'now')"));
        $start = $this->counts();
        self::assertTrue($this->db->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, hidden_at) VALUES (1, 'themoviedb', 'now')"));
        self::assertTrue($this->db->exec('UPDATE metadataprovider_title_choices SET hidden_at = NULL'));
        self::assertTrue($this->db->exec('DELETE FROM metadataprovider_title_choices'));

        self::assertSame($start['main.metadataprovider_title_choices'] + 3, $this->counts()['main.metadataprovider_title_choices']);
    }

    /** V279, V280, V284, V286, V288, V320, V365, V366, V370, V373, V375, and V377 give a database without the counts the table, the rows and the triggers a fresh one has, and a second run changes nothing. */
    public function testTheStepGivesAnOlderDatabaseWhatAFreshOneHas(): void
    {
        $fresh = $this->countObjects();
        foreach (array_keys($fresh) as $name) {
            if ($name !== 'app_table_changes') {
                self::assertTrue($this->db->exec('DROP TRIGGER main."' . $name . '"'));
            }
        }
        self::assertTrue($this->db->exec('DROP TABLE main.app_table_changes'));
        // V279 counts the moved title pairs, which a database of its day held and V331 drops.
        self::assertTrue($this->db->exec('CREATE TABLE main.media_title_move_pairs (id INTEGER PRIMARY KEY, media_title_id INTEGER NOT NULL, new_media_title_id INTEGER NOT NULL, found_at TEXT NOT NULL, kept_apart_at TEXT)'));
        $steps = [new V279TableChangeCounts(), new V280FilterTableChangeCounts(), new V284FetchTimesCountedWhenSet(), new V286FileSignaturesCounted(), new V288LibrariesCounted(), new V320MediaServerLibraryOrdersCounted(), new V365FileFirstModifiedTimes(), new V366OwedWorkFromRuntimeIndexes(), new V370CastSourceChangesCounted(), new V373EpisodeMapTitles(), new V375SourceJudgmentTables(), new V377StoredFigures()];
        $logger = self::createStub(LoggerInterface::class);
        self::assertSame(279, $steps[0]->targetVersion());

        foreach ($steps as $step) {
            self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess());
        }
        $counts = $this->counts();
        // V284 names the provider rows' counted columns as they were until V373 took eight of them
        // away, and V373 names them with `id_conflict`, which V375 took away, so a run of either after
        // the step that took a column names it again and moves the count, which no update does.
        foreach (array_filter($steps, static fn(object $step): bool => !$step instanceof V284FetchTimesCountedWhenSet && !$step instanceof V373EpisodeMapTitles) as $step) {
            self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess());
        }

        self::assertSame($counts, $this->counts());
        // V331 drops the pairs table with its triggers and its count.
        self::assertTrue($this->db->exec('DROP TABLE main.media_title_move_pairs'));
        self::assertTrue($this->db->exec("DELETE FROM main.app_table_changes WHERE name = 'media_title_move_pairs'"));

        self::assertSame($fresh, $this->countObjects());
        self::assertCount(count(TableChangeCounts::MAIN) + count(TableChangeCounts::RUNTIME), $this->counts());
    }

    /** @return iterable<string, array{string}> Each main table V280 and the later steps count, keyed `main.name`. */
    public static function tablesCountedSinceV280(): iterable
    {
        $v279 = ['connections', 'media_files', 'media_items', 'media_title_move_pairs', 'media_titles', 'metadataprovider_title_choices', 'metadataprovider_titles', 'media_entries', 'media_title_details', 'mediaserver_entries', 'mediaserver_order_changes', 'mediaserver_titles', 'metadataprovider_entries', 'metadataprovider_episode_orders', 'metadataprovider_volumes'];
        // V331 dropped media_title_move_pairs, which V279 counted.
        foreach (array_diff(array_keys(TableChangeCounts::MAIN), $v279) as $table) {
            yield 'main.' . $table => ['main.' . $table];
        }
    }

    /**
     * A value that reads a table V280 or a later step counts is kept across a write to a table it did not
     * read, and is read again once the table's update trigger is gone, because a write could then
     * land without moving its count.
     */
    #[DataProvider('tablesCountedSinceV280')]
    public function testAKeptValueOfANewlyCountedTableIsReadAgainWhenItsTriggersAreGone(string $table): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $memo = $this->sharedCounts($this->main, $logger);
        $runner = (new SqliteRunnerFactory())->createStatementRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
        $reads = 0;
        $read = static function () use ($runner, $table, &$reads): Result {
            $reads++;

            /* sql-identifier: a table name from the test's own list */
            return $runner->fetchScalarInt('SELECT COUNT(*) FROM ' . $table . self::countedRowsOf($table), [], 'kept count', LogCategory::forClass(self::class));
        };
        self::assertTrue($this->db->exec('CREATE TABLE elsewhere (n INTEGER)'));

        self::assertTrue($memo->remember('count', $read)->isSuccess());
        self::assertTrue($this->db->exec('INSERT INTO elsewhere (n) VALUES (1)'));
        self::assertTrue($memo->remember('count', $read)->isSuccess());
        self::assertSame(1, $reads, 'A write to a table the value did not read kept it.');

        [$schema, $name] = explode('.', $table);
        self::assertTrue($this->db->exec('DROP TRIGGER "' . $schema . '"."app_table_changes_' . $name . '_updated"'));
        self::assertTrue($memo->remember('count', $read)->isSuccess());

        self::assertSame(2, $reads, 'The value was read again once a write could land uncounted.');
    }

    /** The condition that reads only the rows a table counts, for a table that counts one value's rows. */
    private static function countedRowsOf(string $table): string
    {
        $only = TableChangeCounts::MAIN[substr($table, 5)]['only'] ?? null;

        return $only === null ? '' : " WHERE {$only[0]} = '{$only[1]}'";
    }

    /**
     * Only Metadata Priority is counted among the settings, so a save of another setting moves no count,
     * and a value that read any other setting is covered by none and is read again each time.
     */
    public function testOnlyMetadataPriorityIsCountedAmongTheSettings(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $probe = new ConnectionChangeProbe($this->main, new SqliteRunnerFactory(), $logger, new ResultHandler($logger));
        $priority = "SELECT setting_value FROM app_settings WHERE setting_key = 'metadata.source_precedence'";
        $start = $this->counts()['main.app_settings'];

        self::assertTrue($this->db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('scan.other', '1')"));
        self::assertTrue($this->db->exec("UPDATE app_settings SET setting_value = '2' WHERE setting_key = 'scan.other'"));
        self::assertTrue($this->db->exec("UPDATE app_settings SET setting_value = setting_value, updated_at = 'later' WHERE setting_key = 'metadata.source_precedence'"));
        self::assertSame($start, $this->counts()['main.app_settings']);
        self::assertTrue($this->db->exec("UPDATE app_settings SET setting_value = '[]' WHERE setting_key = 'metadata.source_precedence'"));
        self::assertTrue($this->db->exec("DELETE FROM app_settings WHERE setting_key = 'metadata.source_precedence'"));
        self::assertSame($start + 2, $this->counts()['main.app_settings']);

        self::assertSame(['main.app_settings'], array_keys($probe->watch([$priority]) ?? []));
        self::assertNull($probe->watch(["SELECT setting_value FROM app_settings WHERE setting_key = 'scan.other'"]));
        self::assertNull($probe->watch([$priority . ' UNION ALL SELECT setting_value FROM app_settings']));
        self::assertNull($probe->watch([str_replace("= 'metadata", "<> 'metadata", $priority)]));
    }

    /** One series with a TVDB row, never fetched, one season, and one episode order. */
    private function seedProviderRows(): void
    {
        foreach ([
            "INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'A', '/m/A', 'series', 'now', 'now')",
            "INSERT INTO connections (id, config_key, name, type) VALUES (9, 'thetvdb', 'TVDB', 'thetvdb')",
            "INSERT INTO metadataprovider_titles (id, media_title_id, connection_id, service, provider_id, match_kind, title, created_at, updated_at) VALUES (1, 1, 9, 'thetvdb', '7', 'search', 'A', 'now', 'now')",
            "INSERT INTO metadataprovider_volumes (media_title_id, connection_id, service, season_number, episode_count, fetched_at, created_at, updated_at) VALUES (1, 9, 'thetvdb', 1, 10, 'a', 'now', 'now')",
            "INSERT INTO metadataprovider_episode_orders (media_title_id, connection_id, service, episode_order, order_id, seasons_json, fetched_at, created_at, updated_at, members_json) VALUES (1, 9, 'thetvdb', 'aired', '1', '[]', 'a', 'now', 'now', '[]')",
        ] as $sql) {
            self::assertTrue($this->db->exec($sql), $sql);
        }
    }

    /** @return array<string, int> Each watched table's changes, keyed `main.name` or `runtime.name`. */
    private function counts(): array
    {
        $rows = $this->db->query("SELECT 'main.' || name AS name, changes FROM main.app_table_changes UNION ALL SELECT 'runtime.' || name, changes FROM runtime.app_table_changes ORDER BY 1");
        self::assertNotFalse($rows);
        $counts = [];
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            $counts[RowCast::string($row['name'])] = RowCast::int($row['changes']);
        }
        $rows->finalize();

        return $counts;
    }

    /** @return array<string, string> The SQL of the main database's counting table and triggers, by name. */
    private function countObjects(): array
    {
        $rows = $this->db->query("SELECT name, sql FROM main.sqlite_master WHERE name = 'app_table_changes' OR name GLOB 'app_table_changes_*' ORDER BY name");
        self::assertNotFalse($rows);
        $objects = [];
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            $objects[RowCast::string($row['name'])] = RowCast::string($row['sql']);
        }
        $rows->finalize();

        return $objects;
    }
}
