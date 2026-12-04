<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V88RetiredRuntimeCaches;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** Preserves finished job history while removing every runnable Dopus task reference. */
final class V88RetiredRuntimeCachesTest extends TestCase
{
    public function testRetirementRewritesHistoryAndRemovesLaunches(): void
    {
        $db = new SqliteConnection(':memory:');
        foreach ([
            'CREATE TABLE jobs (id INTEGER PRIMARY KEY, task_id TEXT, schedule_id INTEGER)',
            'CREATE TABLE schedules (id INTEGER PRIMARY KEY, task_id TEXT)',
            'CREATE TABLE task_presets (id INTEGER PRIMARY KEY, task_id TEXT)',
            'CREATE TABLE schedule_task_presets (schedule_id INTEGER, preset_id INTEGER)',
            'CREATE TABLE job_preset_snapshots (job_id INTEGER, task_id TEXT, source_preset_id INTEGER)',
            'CREATE TABLE lidarr_artist_folders (connection_id INTEGER)',
            "INSERT INTO schedules VALUES (7, 'create-mediainfo-files')",
            "INSERT INTO task_presets VALUES (8, 'create-mediainfo-files')",
            'INSERT INTO schedule_task_presets VALUES (7, 8)',
            "INSERT INTO jobs VALUES (9, 'create-mediainfo-files', 7)",
            "INSERT INTO job_preset_snapshots VALUES (9, 'create-mediainfo-files', 8)",
        ] as $sql) {
            self::assertTrue($db->exec($sql), $db->lastErrorMsg());
        }

        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $step = new V88RetiredRuntimeCaches();
        $ddl = new SchemaDdlOperations($main, $logger);

        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        self::assertSame('retired-create-mediainfo-files', $db->querySingle('SELECT task_id FROM jobs WHERE id = 9'));
        self::assertSame(null, $db->querySingle('SELECT schedule_id FROM jobs WHERE id = 9'));
        self::assertSame('retired-create-mediainfo-files', $db->querySingle('SELECT task_id FROM job_preset_snapshots WHERE job_id = 9'));
        self::assertSame(0, (int) $db->querySingle('SELECT COUNT(*) FROM schedules'));
        self::assertSame(0, (int) $db->querySingle('SELECT COUNT(*) FROM task_presets'));
        self::assertSame(0, (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'lidarr_artist_folders'"));
    }
}
