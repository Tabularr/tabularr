<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V110TaskTimeLimits;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** Exercises each stored JSON copy, including structured run-setting values. */
final class V110TaskTimeLimitsTest extends TestCase
{
    public function testEveryStoredCopyUsesItsTaskScopeAndScanLimitsAreDropped(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $ddl = new SchemaDdlOperations($main, $logger);
        self::assertTrue($db->exec(<<<'SQL'
CREATE TABLE app_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT);
INSERT INTO app_settings VALUES ('tasks.default_timeout_seconds', '1800');
CREATE TABLE jobs (id INTEGER PRIMARY KEY, task_id TEXT, options_json TEXT);
CREATE TABLE task_presets (id INTEGER PRIMARY KEY, task_id TEXT, options_json TEXT);
CREATE TABLE job_preset_snapshots (id INTEGER PRIMARY KEY, task_id TEXT, options_json TEXT);
CREATE TABLE schedules (id INTEGER PRIMARY KEY, task_id TEXT, options_json TEXT);
CREATE TABLE job_settings (job_id INTEGER PRIMARY KEY, settings_json TEXT);
SQL));
        foreach (['remove-non-english-subtitles', 'system-database-backup', 'system-library-scan'] as $index => $task) {
            foreach (['jobs', 'task_presets', 'job_preset_snapshots', 'schedules'] as $table) {
                $statement = $db->prepare('INSERT INTO ' . $table . ' (id, task_id, options_json) VALUES (:id, :task, :json)');
                self::assertNotFalse($statement);
                $statement->bindValue(':id', $index + 1, SQLITE3_INTEGER);
                $statement->bindValue(':task', $task, SQLITE3_TEXT);
                $statement->bindValue(':json', '{"timeout_seconds":7200,"integrity_timeout_seconds":900,"keep":true}', SQLITE3_TEXT);
                self::assertNotFalse($statement->execute());
                $statement->close();
            }
            $statement = $db->prepare('INSERT INTO job_settings VALUES (:id, :json)');
            self::assertNotFalse($statement);
            $statement->bindValue(':id', $index + 1, SQLITE3_INTEGER);
            $statement->bindValue(':json', '{"timeout_seconds":{"value":7200,"source":"preset"},"keep":{"value":true,"source":"engine"}}', SQLITE3_TEXT);
            self::assertNotFalse($statement->execute());
            $statement->close();
        }
        $migration = new V110TaskTimeLimits();
        $result = $migration->apply($db, $ddl, $logger);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('1800', $db->querySingle("SELECT setting_value FROM app_settings WHERE setting_key = 'tasks.default_file_time_limit_seconds'"));
        self::assertSame(0, $db->querySingle("SELECT COUNT(*) FROM app_settings WHERE setting_key = 'tasks.default_timeout_seconds'"));
        foreach (['jobs', 'task_presets', 'job_preset_snapshots', 'schedules', 'job_settings'] as $table) {
            $column = $table === 'job_settings' ? 'settings_json' : 'options_json';
            $id = $table === 'job_settings' ? 'job_id' : 'id';
            foreach ([1 => 'file_time_limit_seconds', 2 => 'run_time_limit_seconds', 3 => null] as $row => $key) {
                $json = $db->querySingle('SELECT ' . $column . ' FROM ' . $table . ' WHERE ' . $id . ' = ' . $row);
                self::assertIsString($json);
                $stored = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
                self::assertIsArray($stored);
                self::assertArrayNotHasKey('timeout_seconds', $stored);
                self::assertArrayNotHasKey('integrity_timeout_seconds', $stored);
                self::assertArrayHasKey('keep', $stored);
                if ($key === null) {
                    self::assertArrayNotHasKey('run_time_limit_seconds', $stored);
                } else {
                    self::assertSame($table === 'job_settings' ? ['value' => 7200, 'source' => 'preset'] : 7200, $stored[$key]);
                }
            }
        }
        self::assertTrue($migration->apply($db, $ddl, $logger)->isSuccess());
        $db->close();
    }

    public function testFailureRollsBackTheSettingRename(): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec("CREATE TABLE app_settings (setting_key TEXT PRIMARY KEY); INSERT INTO app_settings VALUES ('tasks.default_timeout_seconds')"));
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $result = (new V110TaskTimeLimits())->apply($db, new SchemaDdlOperations($main, $logger), $logger);
        self::assertTrue($result->isDatabaseFailure());
        self::assertSame('tasks.default_timeout_seconds', $db->querySingle('SELECT setting_key FROM app_settings'));
        $db->close();
    }
}
