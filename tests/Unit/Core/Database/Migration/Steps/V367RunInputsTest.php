<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V367RunInputs;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V367RunInputs.php
 *
 * A database of v366 holds each run's list of files, its plan, and a waiting scan's watched files in
 * the run's row. The step moves them to a table of their own and leaves every other value as it was.
 */
final class V367RunInputsTest extends TestCase
{
    private SqliteConnection $db;

    private SchemaDdlOperations $ddl;

    private LoggerInterface $logger;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->logger = self::createStub(LoggerInterface::class);
        $this->ddl = new SchemaDdlOperations($main, $this->logger);
        (new CurrentSchema($main, $this->ddl))->create();
        // The state of v366.
        $this->db->exec('DROP TABLE job_inputs');
        foreach (array_keys(CurrentSchema::JOB_INPUT_MARKS) as $column) {
            $this->db->exec('ALTER TABLE jobs DROP COLUMN ' . $column);
        }
        $this->db->exec('ALTER TABLE jobs ADD COLUMN target_paths_json TEXT');
        $this->db->exec('ALTER TABLE jobs ADD COLUMN plan_json TEXT');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testEachRunKeepsItsListItsPlanAndItsWatchedFiles(): void
    {
        $this->storedRun(1, 'completed', '["/m/a.mkv","/m/b.mkv"]', '{"version":1,"entries":[{"path":"/m/a.mkv"}]}');
        $this->storedRun(2, 'queued', '[]', null, '{"scan_gates":"scan","owed_folders":true,"watched_files":["/m/x.mkv","/m/y.mkv"]}');
        $this->storedRun(3, 'running', null, '{}');
        $this->storedRun(4, 'running', null, null, '{"run_all":true}');

        $this->apply();

        self::assertSame(
            '[[1,["/m/a.mkv","/m/b.mkv"],null,{"version":1,"entries":[{"path":"/m/a.mkv"}]}],[2,null,["/m/x.mkv","/m/y.mkv"],null]]',
            $this->db->querySingle('SELECT json_group_array(json_array(job_id, json(target_paths_json), json(watched_files_json), json(plan_json))) FROM job_inputs'),
        );
        self::assertSame(
            '[[1,2,1,"completed",{}],[2,0,0,"queued",{"scan_gates":"scan","owed_folders":true}],[3,0,0,"running",{}],[4,0,0,"running",{"run_all":true}]]',
            $this->db->querySingle('SELECT json_group_array(json_array(id, target_count, has_plan, status, json(options_json))) FROM jobs'),
        );
        self::assertFalse($this->ddl->columnExists('jobs', 'target_paths_json'));
        self::assertFalse($this->ddl->columnExists('jobs', 'plan_json'));
    }

    /** A damaged list or plan moves as it is and its run is marked, so the run says so rather than working on everything. */
    public function testADamagedListAndADamagedPlanKeepTheirMark(): void
    {
        $this->storedRun(1, 'queued', '["/m/a.mkv"', null);
        $this->storedRun(2, 'queued', null, '{"entries":[');
        $this->storedRun(3, 'queued', null, null, '{"watched_files":["/m/x.mkv"');

        $this->apply();

        self::assertSame('[[1,1,0],[2,0,1],[3,0,0]]', $this->db->querySingle('SELECT json_group_array(json_array(id, target_count, has_plan)) FROM jobs'));
        self::assertSame('["/m/a.mkv"', $this->db->querySingle('SELECT target_paths_json FROM job_inputs WHERE job_id = 1'));
        self::assertSame('{"entries":[', $this->db->querySingle('SELECT plan_json FROM job_inputs WHERE job_id = 2'));
        self::assertSame('{"watched_files":["/m/x.mkv"', $this->db->querySingle('SELECT options_json FROM jobs WHERE id = 3'));
    }

    /** A step stopped between two groups leaves each run whole in one place, and the next start moves the rest. */
    public function testAStepStoppedPartwayMovesTheRestOnTheNextStart(): void
    {
        for ($id = 1; $id <= 450; $id++) {
            $this->storedRun($id, 'completed', '["/m/' . $id . '.mkv"]', null);
        }
        $this->db->exec(CurrentSchema::JOB_INPUTS);
        $this->db->exec("CREATE TRIGGER stop_here BEFORE INSERT ON job_inputs WHEN NEW.job_id = 300 BEGIN SELECT RAISE(ABORT, 'stopped'); END");

        self::assertTrue((new V367RunInputs())->apply($this->db, $this->ddl, $this->logger)->isFailure());
        self::assertSame(200, $this->db->querySingle('SELECT COUNT(*) FROM job_inputs'));
        self::assertSame(250, $this->db->querySingle('SELECT COUNT(*) FROM jobs WHERE target_paths_json IS NOT NULL'));

        $this->db->exec('DROP TRIGGER stop_here');
        $this->apply();

        self::assertSame(450, $this->db->querySingle("SELECT COUNT(*) FROM job_inputs i JOIN jobs j ON j.id = i.job_id WHERE i.target_paths_json = '[\"/m/' || i.job_id || '.mkv\"]' AND j.target_count = 1"));
    }

    /** A step stopped between the two drops finds one column gone and drops the other. */
    public function testAStepStoppedBetweenTheTwoDropsEnds(): void
    {
        $this->storedRun(1, 'completed', '["/m/a.mkv"]', null);
        $this->apply();
        $this->db->exec('ALTER TABLE jobs ADD COLUMN plan_json TEXT');

        $this->apply();

        self::assertFalse($this->ddl->columnExists('jobs', 'plan_json'));
        self::assertSame('["/m/a.mkv"]', $this->db->querySingle('SELECT target_paths_json FROM job_inputs'));
        self::assertSame(1, $this->db->querySingle('SELECT target_count FROM jobs'));
    }

    private function apply(): void
    {
        $step = new V367RunInputs();
        self::assertSame(367, $step->targetVersion());
        $result = $step->apply($this->db, $this->ddl, $this->logger);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    private function storedRun(int $id, string $status, ?string $targets, ?string $plan, string $options = '{}'): void
    {
        $statement = $this->db->prepare("INSERT INTO jobs (id, task_key, status, target_paths_json, plan_json, options_json) VALUES (:id, 'k', :status, :targets, :plan, :options)");
        self::assertNotFalse($statement);
        $statement->bindValue(':id', $id, SQLITE3_INTEGER);
        $statement->bindValue(':status', $status, SQLITE3_TEXT);
        $statement->bindValue(':targets', $targets, $targets === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $statement->bindValue(':plan', $plan, $plan === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $statement->bindValue(':options', $options, SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
    }
}
