<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R27JobFileMonitorIndexes;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** Runtime v26 rows receive stable names and the generated outcome, in one transaction. */
final class R27JobFileMonitorIndexesTest extends TestCase
{
    use AssertsResults;

    public function testV26RowsReceiveTheirNamesAndOutcomes(): void
    {
        $db = $this->v26();
        self::assertTrue($db->exec("INSERT INTO media_files VALUES
            (10, 'recorded.mkv', '/media/path.mkv'), (11, '', 'C:\\media\\empty.mkv')"));
        self::assertTrue($db->exec("INSERT INTO runtime.job_files(job_id, media_file_id, file_path, status) VALUES
            (1, 10, '/snapshot/old.mkv', 'failed'), (1, 0, 'C:\\missing\\unresolved.mkv', 'queued'),
            (1, 99, '/purged/gone.mkv', 'evaluated'), (1, 11, '/snapshot/other.mkv', 'skipped'),
            (1, 0, NULL, 'evaluated')"));
        self::assertSucceeded((new R27JobFileMonitorIndexes())->apply($db, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class)));
        self::assertSame('["recorded.mkv","unresolved.mkv","gone.mkv","empty.mkv",""]', $db->querySingle(
            'SELECT json_group_array(sort_name) FROM (SELECT sort_name FROM runtime.job_files ORDER BY id)',
        ));
        self::assertSame(0, $db->querySingle('SELECT COUNT(*) FROM runtime.job_files WHERE sort_name IS NULL'));
        self::assertSame('["failed",null,"unchanged","skipped","unchanged"]', $db->querySingle(
            'SELECT json_group_array(outcome) FROM (SELECT outcome FROM runtime.job_files ORDER BY id)',
        ));
        self::assertSame(2, $db->querySingle(
            "SELECT COUNT(*) FROM runtime.sqlite_master WHERE name IN ('idx_job_files_job_outcome_name', 'idx_job_files_job_name')",
        ));
        self::assertSucceeded((new R27JobFileMonitorIndexes())->apply($db, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class)));
        self::assertTrue((new RuntimeDdlOperations())->columnExists($db, 'job_files', 'outcome'));
        $db->close();
    }

    public function testAFailedIndexBuildRollsBackColumnsAndNames(): void
    {
        $db = $this->v26();
        $db->setAuthorizer(static fn(int $action): int => $action === \SQLite3::CREATE_INDEX ? \SQLite3::DENY : \SQLite3::OK);
        $result = (new R27JobFileMonitorIndexes())->apply($db, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class));
        self::assertTrue($result->isFailure());
        $db->setAuthorizer(null);
        self::assertFalse((new RuntimeDdlOperations())->columnExists($db, 'job_files', 'sort_name'));
        self::assertFalse((new RuntimeDdlOperations())->columnExists($db, 'job_files', 'outcome'));
        self::assertSame(26, $db->querySingle('PRAGMA runtime.user_version'));
        $db->close();
    }

    /** Opens the frozen v26 job-file schema on an attached database with no application functions. */
    private function v26(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, filename TEXT, file_path TEXT)');
        $db->exec("ATTACH DATABASE ':memory:' AS runtime");
        $sql = file_get_contents(dirname(__DIR__, 5) . '/Fixtures/Schema/runtime-v26-job-files.sql');
        self::assertIsString($sql);
        self::assertTrue($db->exec($sql));
        $db->exec('PRAGMA runtime.user_version = 26');
        return $db;
    }
}
