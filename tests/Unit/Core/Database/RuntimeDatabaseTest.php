<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\Migration\RuntimeSchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class RuntimeDatabaseTest extends TestCase
{
    use AssertsResults;

    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $mainDbPath;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('runtimedb');
        $this->mainDbPath = $this->tempDir . '/main.db';
        $main = new SqliteConnection($this->mainDbPath);
        $main->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, filename TEXT, file_path TEXT)');
        $main->close();
    }

    public function testEnsureAttachedReturnsSuccess(): void
    {
        $main = new SqliteConnection($this->mainDbPath);
        $taskDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);

        $result = $taskDb->ensureAttached($main);

        $this->assertTrue($result->isSuccess());
        $main->close();
    }

    public function testEnsureAttachedSetsRuntimeSynchronousToNormal(): void
    {
        $main = new SqliteConnection($this->mainDbPath);
        self::assertTrue($main->exec('PRAGMA synchronous=FULL'));
        $runtime = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);

        self::assertSucceeded($runtime->ensureAttached($main));

        // 1 is NORMAL and 2 is FULL; main keeps what its connection set.
        self::assertSame(1, $main->querySingle('PRAGMA runtime.synchronous'));
        self::assertSame(2, $main->querySingle('PRAGMA main.synchronous'));
        $main->close();
    }

    public function testLegacyMkvMergeCacheIsCopiedBeforeItsFileIsRemoved(): void
    {
        $legacyPath = $this->tempDir . '/Cache_MKVMerge.db';
        $legacy = new SqliteConnection($legacyPath);
        self::assertTrue($legacy->exec('CREATE TABLE Cache_MKVMerge (
            id INTEGER PRIMARY KEY, path TEXT UNIQUE, modified INTEGER, filesize INTEGER, json TEXT)'));
        self::assertTrue($legacy->exec("INSERT INTO Cache_MKVMerge (path, modified, filesize, json)
            VALUES ('/movie.mkv', 123, 456, '{\"tracks\":[]}')"));
        $legacy->close();

        $main = new SqliteConnection($this->mainDbPath);
        $runtime = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        self::assertTrue($runtime->ensureAttached($main)->isSuccess());
        self::assertSame('{"tracks":[]}', $main->querySingle(
            "SELECT payload_json FROM runtime.cache_mkvmerge_entries WHERE path = '/movie.mkv'",
        ));
        self::assertFileDoesNotExist($legacyPath);
        $main->close();
    }

    public function testEnsureAttachedDoesNotCreateJobsTableInTaskSchema(): void
    {
        // Job metadata lives in the main DB now. Runtime.db must not have it.
        $main = new SqliteConnection($this->mainDbPath);
        $taskDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        self::assertSucceeded($taskDb->ensureAttached($main));

        $result = $main->query("SELECT name FROM \"runtime\".\"sqlite_master\" WHERE type='table' AND name='jobs'");
        $this->assertNotFalse($result);
        $this->assertFalse($result->fetchArray(SQLITE3_NUM));

        $main->close();
    }

    public function testEnsureAttachedCreatesEventsTable(): void
    {
        $main = new SqliteConnection($this->mainDbPath);
        $runtimeDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        self::assertSucceeded($runtimeDb->ensureAttached($main));

        $result = $main->query("SELECT name FROM \"runtime\".\"sqlite_master\" WHERE type='table' AND name='events'");
        $this->assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_NUM);
        $this->assertNotFalse($row);
        $this->assertSame('events', $row[0]);

        $main->close();
    }

    public function testEnsureAttachedCreatesConnectionHealthLedger(): void
    {
        $main = new SqliteConnection($this->mainDbPath);
        $runtimeDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        self::assertSucceeded($runtimeDb->ensureAttached($main));

        $columns = [];
        $info = $main->query('PRAGMA "runtime".table_info(connection_health_states)');
        $this->assertNotFalse($info);
        while ($row = $info->fetchArray(SQLITE3_ASSOC)) {
            $columns[] = $row['name'];
        }
        $info->finalize();

        $this->assertSame(
            ['connection_config_key', 'fingerprint', 'status', 'consecutive_failures', 'last_checked_at', 'state_changed_at', 'failure_message', 'last_answered_at'],
            $columns,
        );
        $main->close();
    }

    public function testEnsureAttachedCreatesJobLogsTable(): void
    {
        $main = new SqliteConnection($this->mainDbPath);
        $taskDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        self::assertSucceeded($taskDb->ensureAttached($main));

        $result = $main->query("SELECT name FROM \"runtime\".\"sqlite_master\" WHERE type='table' AND name='job_logs'");
        $this->assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_NUM);
        $this->assertNotFalse($row);
        $this->assertSame('job_logs', $row[0]);

        $main->close();
    }

    public function testEnsureAttachedCreatesJobFilesTable(): void
    {
        $main = new SqliteConnection($this->mainDbPath);
        $taskDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        self::assertSucceeded($taskDb->ensureAttached($main));

        $result = $main->query("SELECT name FROM \"runtime\".\"sqlite_master\" WHERE type='table' AND name='job_files'");
        $this->assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_NUM);
        $this->assertNotFalse($row);
        $this->assertSame('job_files', $row[0]);

        $main->close();
    }

    public function testEnsureAttachedCreatesJobDataGroupsTable(): void
    {
        $main = new SqliteConnection($this->mainDbPath);
        $taskDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        self::assertSucceeded($taskDb->ensureAttached($main));

        $result = $main->query("SELECT name FROM \"runtime\".\"sqlite_master\" WHERE type='table' AND name='job_data_groups'");
        $this->assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_NUM);
        $this->assertNotFalse($row);
        $this->assertSame('job_data_groups', $row[0]);

        $main->close();
    }

    public function testEnsureAttachedCreatesIndexes(): void
    {
        $main = new SqliteConnection($this->mainDbPath);
        $taskDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        self::assertSucceeded($taskDb->ensureAttached($main));

        $expectedIndexes = [
            'idx_job_files_job_media',
            'idx_job_files_job',
            'idx_job_files_media',
            'idx_job_files_group',
            'idx_job_listed_files_media',
            'idx_job_listed_files_state',
            'idx_job_listed_files_path',
            'idx_job_file_reasons_summary',
            'idx_job_data_groups_job_key',
            'idx_job_data_group_items_list',
            'idx_job_data_group_items_job',
        ];

        $result = $main->query(
            "SELECT name FROM \"runtime\".\"sqlite_master\" WHERE type='index' AND name NOT LIKE 'sqlite_%'",
        );
        $this->assertNotFalse($result);

        $actualIndexes = [];
        while ($row = $result->fetchArray(SQLITE3_NUM)) {
            /** @var array{0: string} $row */
            $actualIndexes[] = $row[0];
        }

        foreach ($expectedIndexes as $expected) {
            $this->assertContains($expected, $actualIndexes, "Missing index: $expected");
        }

        $main->close();
    }

    public function testEnsureAttachedSucceedsOnFreshConnection(): void
    {
        $main = new SqliteConnection($this->mainDbPath);
        $taskDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);

        $result = $taskDb->ensureAttached($main);
        $this->assertTrue($result->isSuccess());

        $main->close();
    }

    public function testJobFilesTableHasExpectedColumns(): void
    {
        $main = new SqliteConnection($this->mainDbPath);
        $taskDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        self::assertSucceeded($taskDb->ensureAttached($main));

        $result = $main->query('PRAGMA "runtime".table_info(job_files)');
        $this->assertNotFalse($result);

        $columns = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            /** @var array{name: string} $row */
            $columns[] = $row['name'];
        }

        $expectedColumns = [
            'id', 'job_id', 'media_file_id', 'file_path', 'new_media_file_id', 'status',
            'matched', 'data_group_id', 'data_json', 'raw_output', 'created_at',
        ];

        foreach ($expectedColumns as $expected) {
            $this->assertContains($expected, $columns, "Missing column: $expected");
        }
        self::assertNotContains('trash_files_json', $columns, 'The trash copies live in the main database.');
        self::assertNotContains('track_revert_json', $columns, 'The track edit records live in the main database.');

        $main->close();
    }

    public function testVersionTenMigrationPreservesResultDataAndConvertsFoundStatus(): void
    {
        $legacy = new SqliteConnection($this->tempDir . '/runtime.db');
        $legacy->exec('CREATE TABLE job_files (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            job_id INTEGER NOT NULL,
            media_file_id INTEGER NOT NULL,
            file_path TEXT,
            new_media_file_id INTEGER,
            status TEXT NOT NULL DEFAULT \'queued\',
            trash_files TEXT,
            data_group_id INTEGER,
            data_json TEXT,
            raw_output TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');
        $legacy->exec("INSERT INTO job_files (job_id, media_file_id, status, data_json)
                       VALUES (7, 70, 'found', '{\"score\":9}')");
        $legacy->exec("INSERT INTO job_files (job_id, media_file_id, status, data_json)
                       VALUES (7, 71, 'evaluated', '{\"context\":true}')");
        $legacy->exec('PRAGMA user_version = 9');
        $legacy->close();

        $main = new SqliteConnection($this->mainDbPath);
        $runtimeDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        $result = $runtimeDb->ensureAttached($main);

        $this->assertTrue($result->isSuccess());
        self::assertSame(RuntimeSchemaMigrator::SCHEMA_VERSION, (int) $main->querySingle('PRAGMA runtime.user_version'));
        self::assertSame(
            ['status' => 'evaluated', 'matched' => 1, 'data_json' => '{"score":9}'],
            $this->fetchOne($main, 'SELECT status, matched, data_json FROM "runtime"."job_files" WHERE media_file_id = 70'),
        );
        self::assertSame(
            ['status' => 'evaluated', 'matched' => null, 'data_json' => '{"context":true}'],
            $this->fetchOne($main, 'SELECT status, matched, data_json FROM "runtime"."job_files" WHERE media_file_id = 71'),
        );
        $main->close();
    }

    /**
     * A version 10 file gains `job_files.effect`, `resolved_at` and `report_json` and keeps
     * its rows. A resolved row takes its `created_at` as when it was resolved, and the two
     * new columns read NULL. The task monitor reads all three.
     */
    public function testVersionTenGainsTheMonitorColumnsAndKeepsItsRows(): void
    {
        $legacy = new SqliteConnection($this->tempDir . '/runtime.db');
        $legacy->exec('CREATE TABLE job_files (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            job_id INTEGER NOT NULL,
            media_file_id INTEGER NOT NULL,
            file_path TEXT,
            new_media_file_id INTEGER,
            status TEXT NOT NULL DEFAULT \'queued\',
            matched INTEGER,
            trash_files TEXT,
            data_group_id INTEGER,
            data_json TEXT,
            raw_output TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');
        $legacy->exec("INSERT INTO job_files (job_id, media_file_id, new_media_file_id, status)
                       VALUES (8, 80, 81, 'evaluated')");
        $legacy->exec('PRAGMA user_version = 10');
        $legacy->close();

        $main = new SqliteConnection($this->mainDbPath);
        $runtimeDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        $result = $runtimeDb->ensureAttached($main);

        $this->assertTrue($result->isSuccess());
        self::assertSame(RuntimeSchemaMigrator::SCHEMA_VERSION, (int) $main->querySingle('PRAGMA runtime.user_version'));
        self::assertSame(0, (int) $main->querySingle(
            "SELECT count(*) FROM \"runtime\".\"sqlite_master\" WHERE type = 'table' AND name = 'job_settings'",
        ), 'R18 moves the run settings to the main database.');
        self::assertSame(
            ['status' => 'evaluated', 'new_media_file_id' => 81, 'effect' => null, 'report_json' => null, 'resolved' => 1],
            $this->fetchOne($main, 'SELECT status, new_media_file_id, effect, report_json, resolved_at = created_at AS resolved FROM "runtime"."job_files" WHERE media_file_id = 80'),
        );
        self::assertNull($main->querySingle('SELECT output_media_file_ids_json FROM "runtime"."job_files" WHERE media_file_id = 80'));
        $main->close();
    }

    public function testRecordedMediaManagerOptionKeysAreRenamed(): void
    {
        $legacy = new SqliteConnection($this->tempDir . '/runtime.db');
        $legacy->exec('CREATE TABLE job_settings (job_id INTEGER PRIMARY KEY, settings_json TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $legacy->exec(<<<'SQL'
            INSERT INTO job_settings (job_id, settings_json) VALUES
                (1, '{"update_servarr":{"value":false,"source":"settings"},"delay":{"value":5,"source":"task"}}'),
                (2, '{"remove_from_servarr":{"value":true,"source":"task"}}')
            SQL);
        $legacy->exec('PRAGMA user_version = 14');
        $legacy->close();

        $main = $this->mainWithJobSettings([1, 2]);
        $runtimeDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        self::assertTrue($runtimeDb->ensureAttached($main)->isSuccess());

        self::assertSame(
            '{"update_media_manager":{"value":false,"source":"settings"},"delay":{"value":5,"source":"task"}}',
            $main->querySingle('SELECT settings_json FROM "main"."job_settings" WHERE job_id = 1'),
        );
        self::assertSame(
            '{"remove_from_media_manager":{"value":true,"source":"task"}}',
            $main->querySingle('SELECT settings_json FROM "main"."job_settings" WHERE job_id = 2'),
        );
        $main->close();
    }

    /**
     * R18 copies each run's settings whose job exists into the main database and drops the
     * runtime table. The run's bare file name names no one copy, so R38 drops it with the
     * column rather than waiting for the main database's trash table.
     */
    public function testRunSettingsMoveToTheMainDatabase(): void
    {
        $this->seedVersionSeventeen();

        $main = $this->mainWithJobSettings([1]);
        self::assertTrue((new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir))->ensureAttached($main)->isSuccess());

        self::assertSame(RuntimeSchemaMigrator::SCHEMA_VERSION, (int) $main->querySingle('PRAGMA runtime.user_version'));
        self::assertSame(
            ['job_id' => 1, 'settings_json' => '{"dry_run":{"value":true,"source":"settings"}}', 'created_at' => '2026-09-01 10:00:00'],
            $this->fetchOne($main, 'SELECT job_id, settings_json, created_at FROM "main"."job_settings"'),
        );
        self::assertSame(1, (int) $main->querySingle('SELECT COUNT(*) FROM "main"."job_settings"'), 'A record whose job is gone is not copied.');
        self::assertSame(0, (int) $main->querySingle(
            "SELECT COUNT(*) FROM \"runtime\".sqlite_master WHERE type = 'table' AND name = 'job_settings'",
        ));
        self::assertFalse((new RuntimeDdlOperations())->columnExists($main, 'job_files', 'trash_files_json'));
        $main->close();
    }

    /**
     * A main database below V94 has `jobs` and no `job_settings`, so the records stay in
     * runtime.db and the step runs again on the next boot.
     */
    public function testRunSettingsStayInRuntimeWhileTheMainDatabaseIsBehind(): void
    {
        $this->seedVersionSeventeen();

        $main = new SqliteConnection($this->mainDbPath);
        self::assertTrue($main->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY)'));
        self::assertTrue($main->exec('INSERT INTO jobs (id) VALUES (1)'));

        self::assertTrue((new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir))->ensureAttached($main)->isFailure());

        self::assertSame(17, (int) $main->querySingle('PRAGMA runtime.user_version'));
        self::assertSame(2, (int) $main->querySingle('SELECT COUNT(*) FROM "runtime"."job_settings"'));
        $main->close();
    }

    /** A runtime.db at version 17, with two run settings records and one trash ledger row. */
    private function seedVersionSeventeen(): void
    {
        $legacy = new SqliteConnection($this->tempDir . '/runtime.db');
        self::assertTrue($legacy->exec('CREATE TABLE job_files (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            job_id INTEGER NOT NULL,
            media_file_id INTEGER NOT NULL,
            file_path TEXT,
            new_media_file_id INTEGER,
            output_media_file_ids_json TEXT,
            status TEXT NOT NULL DEFAULT \'queued\',
            matched INTEGER,
            effect TEXT,
            resolved_at TEXT,
            report_json TEXT,
            trash_files TEXT,
            data_group_id INTEGER,
            data_json TEXT,
            raw_output TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )'));
        self::assertTrue($legacy->exec('INSERT INTO job_files (job_id, media_file_id, trash_files) VALUES (1, 10, \'["Task/a.mkv"]\')'));
        self::assertTrue($legacy->exec('CREATE TABLE job_settings (job_id INTEGER PRIMARY KEY, settings_json TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)'));
        self::assertTrue($legacy->exec(<<<'SQL'
            INSERT INTO job_settings (job_id, settings_json, created_at) VALUES
                (1, '{"dry_run":{"value":true,"source":"settings"}}', '2026-09-01 10:00:00'),
                (2, '{"dry_run":{"value":false,"source":"task"}}', '2026-09-01 11:00:00')
            SQL));
        self::assertTrue($legacy->exec('PRAGMA user_version = 17'));
        $legacy->close();
    }

    /**
     * A main database holding the given jobs and the `job_settings` table V94 creates.
     *
     * @param list<int> $jobIds
     */
    private function mainWithJobSettings(array $jobIds): SqliteConnection
    {
        $main = new SqliteConnection($this->mainDbPath);
        self::assertTrue($main->exec('PRAGMA foreign_keys = ON'));
        self::assertTrue($main->exec("CREATE TABLE jobs (id INTEGER PRIMARY KEY, status TEXT NOT NULL DEFAULT 'completed')"));
        self::assertTrue($main->exec('CREATE TABLE job_settings (
            job_id INTEGER PRIMARY KEY,
            settings_json TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE CASCADE
        )'));
        foreach ($jobIds as $jobId) {
            self::assertTrue($main->exec('INSERT INTO jobs (id) VALUES (' . $jobId . ')'));
        }

        return $main;
    }

    public function testEnsureAttachedCreatesTasksDbFile(): void
    {
        $main = new SqliteConnection($this->mainDbPath);
        $taskDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        self::assertSucceeded($taskDb->ensureAttached($main));

        $tasksDbPath = $this->tempDir . '/runtime.db';
        $this->assertFileExists($tasksDbPath);

        $main->close();
    }

    //
    // Migration: legacy task.jobs → main.jobs
    //

    //
    // vacuum(). A bare VACUUM on the main connection never reaches an
    // ATTACHed schema, so runtime.db must be vacuumed explicitly.
    //

    public function testVacuumSucceedsOnAttachedTasksDb(): void
    {
        $main = new SqliteConnection($this->mainDbPath);
        $taskDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        self::assertSucceeded($taskDb->ensureAttached($main));

        $result = $taskDb->vacuum($main);

        $this->assertTrue($result->isSuccess());
        $main->close();
    }

    public function testVacuumFailsWhenTaskSchemaNotAttached(): void
    {
        // No ensureAttached() call. The "runtime" schema does not exist, so
        // `VACUUM "runtime"` must fail rather than silently no-op.
        $main = new SqliteConnection($this->mainDbPath);
        $taskDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);

        $result = $taskDb->vacuum($main);

        $this->assertTrue($result->isFailure());
        $main->close();
    }

    //
    // Helpers
    //

    /** @return array<string, mixed>|null */
    private function fetchOne(SqliteConnection $db, string $sql): ?array
    {
        $result = $db->query($sql);
        $this->assertNotFalse($result, 'Query failed: ' . $sql . ' — ' . $db->lastErrorMsg());
        $row = $result->fetchArray(SQLITE3_ASSOC);
        $result->finalize();
        return $row === false ? null : $row;
    }
}
