<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\SameFileOnDisk;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\ScanFoldersOwedRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Tasks\StoredRuns;
use Tests\Support\Tasks\TaskKeys;

/**
 * The query plans of the folders scans owe, over the schema a fresh database gets with many
 * finished runs, so a write that reads every run Tabularr keeps a record of fails here.
 */
final class ScanFoldersOwedQueryPlanTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;
    private ScanFoldersOwedRepository $owed;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->enableExceptions(true);
        self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        (new CurrentSchema($main, new SchemaDdlOperations($main, self::createStub(LoggerInterface::class))))->create();
        (new RuntimeSchema())->ensure($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $this->owed = new ScanFoldersOwedRepository($main, new SqliteRunnerFactory(), $logger, new TaskRegistry(), new ResultHandler($logger), new SameFileOnDisk(null));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * A join forgets the folders of scans that ended by reading the jobs those folders name, so its cost
     * follows the folders that wait and not every run Tabularr keeps a record of.
     */
    public function testAJoinReadsOnlyTheJobsOfTheFoldersThatWait(): void
    {
        $this->db->exec('BEGIN');
        StoredRuns::open($this->db);
        $this->db->exec("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 20000)
            INSERT INTO stored_runs (id, task_key, status, target_paths_json, options_json, finished_at) SELECT 1000 + i, 'other', 'completed', '[]', '{}', '2026-12-18 00:00:00' FROM n");
        $this->db->exec('COMMIT');
        $this->waitingScan(90, ['/media/Movies/One', '/media/Movies/Two']);
        $this->db->exec('ANALYZE');

        [, $statements] = $this->db->recordingStatements(fn() => $this->owed->addAutomaticFolders(['/media/Series/Two']));

        $writes = array_values(array_filter($statements, static fn(string $sql): bool => preg_match('/^\s*(DELETE FROM|UPDATE) (scan_owed_folders|jobs)\b/', $sql) === 1));
        self::assertNotSame([], $writes);
        foreach ($writes as $write) {
            $plan = '';
            $result = $this->db->query('EXPLAIN QUERY PLAN ' . $write);
            self::assertNotFalse($result);
            while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
                $plan .= RowCast::string($row['detail'] ?? null) . "\n";
            }
            self::assertStringNotContainsString('SCAN jobs', $plan, $write . "\n" . $plan);
        }
    }

    /** @param list<string> $folders */
    private function waitingScan(int $id, array $folders): void
    {
        StoredRuns::open($this->db);
        $statement = $this->db->prepare("INSERT INTO stored_runs (id, task_key, status, target_paths_json, trigger_source, origin, writer_handover, options_json)
            VALUES (:id, :task_key, 'queued', :paths, 'watch', 'watch', 0, :options)");
        self::assertNotFalse($statement);
        $statement->bindValue(':id', $id, SQLITE3_INTEGER);
        $statement->bindValue(':task_key', TaskKeys::scan('scan'), SQLITE3_TEXT);
        $statement->bindValue(':paths', Json::encodeStored($folders), SQLITE3_TEXT);
        $statement->bindValue(':options', Json::encodeStored(['scan_gates' => 'scan']), SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());

        self::assertTrue(self::assertSucceeded($this->owed->holdFoldersOf($id, 'watch')));
    }
}
