<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database;

use App\Config\Config;
use App\Core\Database\IdSequenceFloor;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class IdSequenceFloorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * Every runtime column named like an id is either a reference to a main table, or says why
     * it is not one. A new runtime table that keeps a job or a file by its id joins the list,
     * or a restore hands its rows to the next job or file that takes the number.
     */
    public function testEveryRuntimeIdColumnIsAccountedFor(): void
    {
        [$db] = $this->currentSchema();
        $listed = IdSequenceFloor::NOT_MAIN_IDS;
        foreach (IdSequenceFloor::RUNTIME_REFERENCES as $references) {
            foreach ($references as $table => $columns) {
                foreach ($columns as $column) {
                    $listed[$table . '.' . $column] = 'reference';
                }
            }
        }
        foreach (IdSequenceFloor::RUNTIME_JSON_REFERENCES as $references) {
            foreach ($references as $table => $column) {
                $listed[$table . '.' . $column] = 'reference';
            }
        }

        $found = [];
        foreach ($this->runtimeColumns($db) as $table => $columns) {
            foreach ($columns as $column) {
                if ($column !== 'id' && preg_match('/(^|_)ids?(_json)?$/', $column) === 1) {
                    $found[$table . '.' . $column] = true;
                }
            }
        }
        self::assertNotEmpty($found, 'The runtime schema was not built, so nothing was compared.');

        self::assertSame([], array_values(array_diff(array_keys($found), array_keys($listed))), 'Runtime id columns nobody listed.');
        self::assertSame([], array_values(array_diff(array_keys($listed), array_keys($found))), 'Listed columns the runtime schema does not have.');
    }

    /** Every main table a reference names numbers its rows with AUTOINCREMENT, so its sequence can be raised. */
    public function testEveryReferencedMainTableHasASequence(): void
    {
        [$db] = $this->currentSchema();
        foreach (array_keys(IdSequenceFloor::RUNTIME_REFERENCES) as $table) {
            $sql = Cast::toString($db->querySingle("SELECT sql FROM main.sqlite_master WHERE type = 'table' AND name = '" . $table . "'"));
            self::assertStringContainsStringIgnoringCase('AUTOINCREMENT', $sql, $table);
        }
    }

    public function testTheCeilingsAreTheHighestIdsAcrossEveryReference(): void
    {
        [$db] = $this->currentSchema();
        $db->exec("INSERT INTO runtime.job_logs (job_id, raw_output) VALUES (40, 'log')");
        $db->exec("INSERT INTO runtime.events (created_at, last_at, level, kind, message, source_tag, pid, job_id, match_key) VALUES ('t', 't', 'info', 'k', 'm', 's', 1, 77, 'k')");
        $db->exec("INSERT INTO runtime.job_files (job_id, media_file_id, new_media_file_id, output_media_file_ids_json) VALUES (12, 300, 310, '[305, 990, \"x\"]')");
        $db->exec("INSERT INTO runtime.job_files (job_id, media_file_id, output_media_file_ids_json) VALUES (13, 301, 'not json')");
        $db->exec("INSERT INTO runtime.trigger_refusals (trigger_id) VALUES (6)");

        $ceilings = IdSequenceFloor::runtimeCeilings($db, 'runtime');

        self::assertTrue($ceilings->isSuccess(), $ceilings->getMessage());
        self::assertSame(['jobs' => 77, 'media_files' => 990, 'triggers' => 6], $this->sorted($ceilings->getValue()));
    }

    public function testATableOrColumnTheRuntimeSchemaLacksIsPassedBy(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE job_logs (id INTEGER PRIMARY KEY, job_id INTEGER)');
        $db->exec('CREATE TABLE job_files (id INTEGER PRIMARY KEY, job_id INTEGER)');
        $db->exec('INSERT INTO job_logs (job_id) VALUES (9)');
        $db->exec('INSERT INTO job_files (job_id) VALUES (4)');

        $ceilings = IdSequenceFloor::runtimeCeilings($db, 'main');

        self::assertTrue($ceilings->isSuccess(), $ceilings->getMessage());
        self::assertSame(['jobs' => 9], $ceilings->getValue());
    }

    public function testRaiseLiftsOnlyLowerSequencesOfTablesThatNumberWithAutoincrement(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, v TEXT)');
        $db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY AUTOINCREMENT, v TEXT)');
        $db->exec('CREATE TABLE plain (id INTEGER PRIMARY KEY, v TEXT)');
        $db->exec("INSERT INTO jobs (id, v) VALUES (50, 'a')");

        $raised = IdSequenceFloor::raise($db, ['jobs' => 80, 'media_files' => 7, 'plain' => 99, 'gone' => 5]);
        self::assertTrue($raised->isSuccess(), $raised->getMessage());
        self::assertSame(['jobs' => 80, 'media_files' => 7], $raised->getValue());

        $lower = IdSequenceFloor::raise($db, ['jobs' => 60]);
        self::assertTrue($lower->isSuccess(), $lower->getMessage());
        self::assertSame([], $lower->getValue(), 'A floor below the sequence changes nothing.');

        $db->exec("INSERT INTO jobs (v) VALUES ('b')");
        $db->exec("INSERT INTO media_files (v) VALUES ('c')");
        self::assertSame(81, (int) $db->querySingle("SELECT id FROM jobs WHERE v = 'b'"));
        self::assertSame(8, (int) $db->querySingle("SELECT id FROM media_files WHERE v = 'c'"));
        self::assertSame(0, (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_sequence WHERE name IN ('plain', 'gone')"));
    }

    /**
     * The property the restore needs, against the slow answer: after raising to the runtime
     * ceilings, no new row of a referenced table takes an id runtime.db holds, whatever ids the
     * restored table and runtime.db held.
     */
    public function testNoNewIdIsOneRuntimeHoldsWhateverTheOverlap(): void
    {
        mt_srand(20261125);
        for ($round = 0; $round < 25; $round++) {
            $db = new SqliteConnection(':memory:');
            $db->exec("ATTACH DATABASE ':memory:' AS runtime");
            $db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, v TEXT)');
            $db->exec('CREATE TABLE runtime.job_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id INTEGER NOT NULL UNIQUE)');
            $db->exec('CREATE TABLE runtime.job_listed_files (job_id INTEGER NOT NULL, seq INTEGER NOT NULL, media_file_id INTEGER NOT NULL, PRIMARY KEY (job_id, seq))');
            $restored = mt_rand(0, 40);
            for ($id = 1; $id <= $restored; $id++) {
                $db->exec("INSERT INTO jobs (id, v) VALUES ($id, 'old')");
            }
            $held = [];
            for ($i = mt_rand(0, 30); $i > 0; $i--) {
                $held[mt_rand(1, 80)] = true;
            }
            foreach (array_keys($held) as $index => $jobId) {
                $db->exec($index % 2 === 0
                    ? "INSERT INTO runtime.job_logs (job_id) VALUES ($jobId)"
                    : "INSERT INTO runtime.job_listed_files (job_id, seq, media_file_id) VALUES ($jobId, 1, 1)");
            }

            $ceilings = IdSequenceFloor::runtimeCeilings($db, 'runtime');
            self::assertTrue($ceilings->isSuccess(), $ceilings->getMessage());
            $raised = IdSequenceFloor::raise($db, $ceilings->getValue());
            self::assertTrue($raised->isSuccess(), $raised->getMessage());

            for ($i = 0; $i < 5; $i++) {
                $db->exec("INSERT INTO jobs (v) VALUES ('new')");
                $newId = $db->lastInsertRowID();
                self::assertArrayNotHasKey($newId, $held, 'Round ' . $round . ' gave a new job the id ' . $newId . ' runtime.db holds.');
            }
            $db->close();
        }
    }

    /**
     * The main database with the current schema and runtime.db attached to it.
     *
     * @return array{SqliteConnection, MainDatabase}
     */
    private function currentSchema(): array
    {
        $dir = $this->createTemporaryDirectory('id-floor');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $main = new MainDatabase(new SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        (new CurrentSchema($main, new SchemaDdlOperations($main, self::createStub(LoggerInterface::class))))->create();
        $runtime = new RuntimeDatabase(self::createStub(LoggerInterface::class), $dir);
        self::assertTrue($runtime->ensureAttached($main->getDb())->isSuccess());

        return [$main->getDb(), $main];
    }

    /** @return array<string, list<string>> */
    private function runtimeColumns(SqliteConnection $db): array
    {
        $tables = [];
        $rows = $db->query("SELECT name FROM runtime.sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'");
        self::assertNotFalse($rows);
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            $tables[] = Cast::toString($row['name'] ?? '');
        }
        $rows->finalize();

        $columns = [];
        foreach ($tables as $table) {
            $info = $db->query('PRAGMA runtime.table_info("' . $table . '")');
            self::assertNotFalse($info);
            while ($row = $info->fetchArray(SQLITE3_ASSOC)) {
                $columns[$table][] = Cast::toString($row['name'] ?? '');
            }
            $info->finalize();
        }

        return $columns;
    }

    /**
     * @param array<string, int> $list
     * @return array<string, int>
     */
    private function sorted(array $list): array
    {
        ksort($list);

        return $list;
    }
}
