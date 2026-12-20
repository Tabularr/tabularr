<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V350OwedWork;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V350OwedWork.php
 *
 * An update loses no folder and no merge debt: every queued scan a launch could join hands its
 * folders to the folders scans owe, under its trigger source, and holds none of its own, while a
 * schedule's run, a retry, a Run for Real, a run with a plan, a scan of every library, a run that
 * is no scan, and a run that started keep theirs. Every merge debt becomes a row of the ledger.
 */
final class V350OwedWorkTest extends TestCase
{
    private SqliteConnection $db;
    private SchemaDdlOperations $ddl;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->ddl = new SchemaDdlOperations($main, self::createStub(LoggerInterface::class));
        (new CurrentSchema($main, $this->ddl))->create();
        // The database as version 349 left it.
        foreach (['scan_owed_folders', 'scan_owed_work_items', 'scan_owed_sequences'] as $table) {
            self::assertTrue($this->db->exec('DROP TABLE ' . $table));
        }
        self::assertTrue($this->db->exec('DROP TABLE job_inputs'));
        foreach (["target_paths_json TEXT NOT NULL DEFAULT '[]'", 'plan_json TEXT'] as $column) {
            self::assertTrue($this->db->exec('ALTER TABLE jobs ADD COLUMN ' . $column));
        }
        self::assertTrue($this->db->exec('CREATE TABLE scan_owed_merges (job_id INTEGER PRIMARY KEY, owed_at TEXT NOT NULL)'));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testEveryJoinableQueuedScanHandsItsFoldersToTheTable(): void
    {
        $scan = '{"scan_gates":"scan"}';
        $this->job(1, 'queued', '["/media/Movies/One","/media/Movies/Two"]', $scan, 'watch');
        $this->job(2, 'queued', '["/media/Series/A/E01.mkv"]', $scan, 'sonarr');
        $this->job(3, 'queued', '["/media/Series/B"]', '{"scan_gates":"scan-and-update"}', 'manual', 'manual');
        $this->job(4, 'queued', '["/media/Series/C"]', $scan, '');
        $this->job(10, 'queued', '["/media/Series"]', $scan, 'schedule', 'schedule', scheduleId: 3);
        $this->job(11, 'queued', '["/media/Series"]', $scan, 'schedule-catchup', 'schedule-catchup');
        $this->job(12, 'queued', '["/media/Series/D"]', $scan, 'retry', retryOf: 9);
        $this->job(13, 'queued', '["/media/Series/E"]', $scan, 'auto', plan: '[{"path":"/media/Series/E"}]');
        $this->job(14, 'queued', '[]', '{"scan_gates":"scan","run_all":true}', 'watch');
        $this->job(15, 'queued', '["/media/Movies/F.mkv"]', '{}', 'sonarr');
        $this->job(16, 'running', '["/media/Movies/G"]', $scan, 'watch');

        self::assertTrue((new V350OwedWork())->apply($this->db, $this->ddl, self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame([
            [1, '/media/Movies/One', 'watch'],
            [1, '/media/Movies/Two', 'watch'],
            [2, '/media/Series/A/E01.mkv', 'sonarr'],
            [3, '/media/Series/B', 'manual'],
            [4, '/media/Series/C', 'manual'],
        ], $this->rows('SELECT job_id, folder, source FROM scan_owed_folders ORDER BY job_id, id'));
        foreach ([1, 2, 3, 4] as $moved) {
            self::assertSame('[]', $this->db->querySingle('SELECT target_paths_json FROM jobs WHERE id = ' . $moved));
            self::assertTrue(Json::decodeArrayOrEmpty(Cast::toString($this->db->querySingle('SELECT options_json FROM jobs WHERE id = ' . $moved)))['owed_folders'] ?? false);
        }
        foreach ([10, 11, 12, 13, 15, 16] as $kept) {
            self::assertNotSame('[]', $this->db->querySingle('SELECT target_paths_json FROM jobs WHERE id = ' . $kept), 'Job #' . $kept . ' keeps its folders.');
            self::assertNull($this->db->querySingle("SELECT json_extract(options_json, '$.owed_folders') FROM jobs WHERE id = " . $kept));
        }
        self::assertSame(1, $this->db->querySingle("SELECT value FROM scan_owed_sequences WHERE name = 'scan_owed_folders'"));
        self::assertSame(1, $this->db->querySingle('SELECT MAX(written_seq) FROM scan_owed_folders'));
    }

    public function testEveryMergeDebtBecomesARowOfTheLedger(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO scan_owed_merges (job_id, owed_at) VALUES (0, '2026-12-01 10:00:00'), (42, '2026-12-02 11:00:00')"));

        self::assertTrue((new V350OwedWork())->apply($this->db, $this->ddl, self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame([
            ['canonical-merge', 0, '2026-12-01 10:00:00', 1],
            ['canonical-merge', 42, '2026-12-02 11:00:00', 1],
        ], $this->rows('SELECT reason, subject_id, written_at, written_seq FROM scan_owed_work_items ORDER BY subject_id'));
        self::assertNull($this->db->querySingle("SELECT 1 FROM sqlite_master WHERE name = 'scan_owed_merges'"));
    }

    /** A database the step already moved runs it again without a change, as a step that stopped partway is run again. */
    public function testASecondRunChangesNothing(): void
    {
        $this->job(1, 'queued', '["/media/Movies/One"]', '{"scan_gates":"scan"}', 'watch');
        $step = new V350OwedWork();
        self::assertTrue($step->apply($this->db, $this->ddl, self::createStub(LoggerInterface::class))->isSuccess());

        self::assertTrue($step->apply($this->db, $this->ddl, self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame([[1, '/media/Movies/One']], $this->rows('SELECT job_id, folder FROM scan_owed_folders'));
        self::assertSame('[]', $this->db->querySingle('SELECT target_paths_json FROM jobs WHERE id = 1'));
    }

    private function job(int $id, string $status, string $paths, string $options, string $source, string $origin = '', ?int $scheduleId = null, ?int $retryOf = null, ?string $plan = null): void
    {
        $statement = $this->db->prepare('INSERT INTO jobs (id, task_key, status, target_paths_json, options_json, trigger_source, origin, schedule_id, retry_of_job_id, plan_json)
            VALUES (:id, :key, :status, :paths, :options, :source, :origin, :schedule, :retry, :plan)');
        self::assertNotFalse($statement);
        $statement->bindValue(':id', $id, SQLITE3_INTEGER);
        $statement->bindValue(':key', 'library-scan', SQLITE3_TEXT);
        $statement->bindValue(':status', $status, SQLITE3_TEXT);
        $statement->bindValue(':paths', $paths, SQLITE3_TEXT);
        $statement->bindValue(':options', $options, SQLITE3_TEXT);
        $statement->bindValue(':source', $source, SQLITE3_TEXT);
        $statement->bindValue(':origin', $origin === '' ? $source : $origin, SQLITE3_TEXT);
        $statement->bindValue(':schedule', $scheduleId, $scheduleId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $statement->bindValue(':retry', $retryOf, $retryOf === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $statement->bindValue(':plan', $plan, $plan === null ? SQLITE3_NULL : SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
    }

    /** @return list<list<mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = $row;
        }
        $result->finalize();

        return $rows;
    }
}
