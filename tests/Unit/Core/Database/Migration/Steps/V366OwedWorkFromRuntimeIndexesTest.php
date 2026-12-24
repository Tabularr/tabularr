<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V366OwedWorkFromRuntimeIndexes;
use App\Core\Database\Migration\Steps\V377StoredFigures;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V366OwedWorkFromRuntimeIndexes.php
 *
 * A database of v365 has the ledger without the indexes of the owed work it takes from runtime.db,
 * and its writes are not counted. The step gives it what a fresh database has, and a second run
 * changes nothing.
 */
final class V366OwedWorkFromRuntimeIndexesTest extends TestCase
{
    private const array INDEXES = ['idx_scan_owed_work_items_speech', 'idx_scan_owed_work_items_due', 'idx_scan_owed_work_items_server_library'];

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
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheStepGivesADatabaseOfV365WhatAFreshOneHas(): void
    {
        $fresh = $this->objects();
        foreach (self::INDEXES as $index) {
            self::assertTrue($this->db->exec('DROP INDEX ' . $index));
        }
        foreach (['inserted', 'updated', 'deleted'] as $event) {
            self::assertTrue($this->db->exec('DROP TRIGGER app_table_changes_scan_owed_work_items_' . $event));
        }
        self::assertTrue($this->db->exec("DELETE FROM app_table_changes WHERE name = 'scan_owed_work_items'"));
        self::assertNotSame($fresh, $this->objects());

        $step = new V366OwedWorkFromRuntimeIndexes();
        self::assertSame(366, $step->targetVersion());
        // This step counts every write to the ledger, and V377 replaces its triggers with ones that count
        // the media manager's reads alone, so both run before the comparison with a fresh database.
        foreach (['first', 'second'] as $run) {
            foreach ([$step, new V377StoredFigures()] as $applied) {
                self::assertTrue($applied->apply($this->db, $this->ddl, $this->logger)->isSuccess());
            }
            self::assertSame($fresh, $this->objects(), 'After the ' . $run . ' run.');
        }
    }

    /** A write to the ledger moves its count, so a count that reads the media manager reads is read again. */
    public function testAWriteToTheLedgerMovesItsCount(): void
    {
        $before = RowCast::int($this->db->querySingle("SELECT changes FROM app_table_changes WHERE name = 'scan_owed_work_items'"));

        self::assertTrue($this->db->exec("INSERT INTO scan_owed_work_items (reason, subject_path, written_at, written_seq) VALUES ('media-manager-read', '/m/Album', 'now', 1)"));

        self::assertSame($before + 1, RowCast::int($this->db->querySingle("SELECT changes FROM app_table_changes WHERE name = 'scan_owed_work_items'")));
    }

    /** @return array<string, string> The ledger's indexes and the count's triggers and row, by name. */
    private function objects(): array
    {
        $objects = [];
        $result = $this->db->query("SELECT name, sql FROM sqlite_master WHERE (tbl_name = 'scan_owed_work_items' AND type IN ('index', 'trigger')) OR name LIKE 'app_table_changes_scan_owed_work_items%' ORDER BY name");
        self::assertNotFalse($result);
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $objects[RowCast::string($row['name'] ?? null)] = RowCast::string($row['sql'] ?? null);
        }
        $objects['count'] = (string) RowCast::int($this->db->querySingle("SELECT COUNT(*) FROM app_table_changes WHERE name = 'scan_owed_work_items'"));

        return $objects;
    }
}
