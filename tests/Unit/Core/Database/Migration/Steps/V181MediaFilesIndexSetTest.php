<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V181MediaFilesIndexSet;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * V181 swaps the deleted_at index for one holding only deleted rows and drops the two
 * duplicates, a live read can no longer seek deleted_at, and applying it twice changes nothing.
 */
final class V181MediaFilesIndexSetTest extends TestCase
{
    public function testItTargetsOneHundredSeventyNine(): void
    {
        self::assertSame(181, (new V181MediaFilesIndexSet())->targetVersion());
    }

    public function testTheIndexSetChangesAndALiveReadCannotSeekDeletedAt(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT NOT NULL, filename TEXT NOT NULL,'
            . ' file_size INTEGER NOT NULL, file_mtime INTEGER NOT NULL, deleted_at TEXT,'
            . " directory TEXT GENERATED ALWAYS AS (COALESCE(substr(file_path, 1, length(file_path) - length(filename) - 1), '') COLLATE NOCASE) VIRTUAL)");
        $db->exec('CREATE INDEX idx_media_files_live_deleted_at ON media_files(deleted_at)');
        $db->exec('CREATE INDEX idx_media_files_group_dir ON media_files(directory) WHERE deleted_at IS NULL');
        $db->exec('CREATE INDEX idx_media_files_fast_live ON media_files(file_path, file_size, file_mtime) WHERE deleted_at IS NULL');
        $db->exec("INSERT INTO media_files (id, file_path, filename, file_size, file_mtime, deleted_at) VALUES
            (1, '/m/a.mkv', 'a.mkv', 1, 1, NULL), (2, '/m/b.mkv', 'b.mkv', 1, 1, '2026-11-14 10:00:00')");
        $step = new V181MediaFilesIndexSet();

        self::assertTrue($step->apply($db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess());
        self::assertTrue($step->apply($db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess());

        $indexes = [];
        $result = $db->query("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'media_files' ORDER BY name");
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $indexes[] = $row[0];
        }
        self::assertSame(['idx_media_files_deleted_at'], $indexes);

        $livePlan = $db->querySingle('EXPLAIN QUERY PLAN SELECT id FROM media_files WHERE deleted_at IS NULL', true);
        self::assertIsArray($livePlan);
        self::assertSame('SCAN media_files', $livePlan['detail']);
        $deletedPlan = $db->querySingle("EXPLAIN QUERY PLAN SELECT id FROM media_files WHERE deleted_at IS NOT NULL AND deleted_at < '2026-12-01'", true);
        self::assertIsArray($deletedPlan);
        self::assertIsString($deletedPlan['detail']);
        self::assertStringContainsString('idx_media_files_deleted_at', $deletedPlan['detail']);
        self::assertSame(2, $db->querySingle("SELECT id FROM media_files WHERE deleted_at IS NOT NULL AND deleted_at < '2026-12-01'"));
        $db->close();
    }
}
