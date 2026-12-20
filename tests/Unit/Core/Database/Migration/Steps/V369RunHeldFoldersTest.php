<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V369RunHeldFolders;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V369RunHeldFolders.php
 *
 * The step gives a database of v368 the table a fresh one has, and a second run changes nothing.
 */
final class V369RunHeldFoldersTest extends TestCase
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
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheStepGivesADatabaseOfV368WhatAFreshOneHas(): void
    {
        $objects = fn(): string => RowCast::string($this->db->querySingle("SELECT json_group_array(sql) FROM (SELECT sql FROM sqlite_master WHERE tbl_name = 'job_held_folders' AND sql IS NOT NULL ORDER BY name)"));
        $fresh = $objects();
        self::assertStringContainsString('folder_key', $fresh);
        self::assertTrue($this->db->exec('DROP TABLE job_held_folders'));

        $step = new V369RunHeldFolders();
        self::assertSame(369, $step->targetVersion());
        self::assertTrue($step->apply($this->db, $this->ddl, $this->logger)->isSuccess());
        self::assertSame($fresh, $objects());
        self::assertTrue($this->db->exec("INSERT INTO jobs (id, task_key) VALUES (4, 'move')"));
        self::assertTrue($this->db->exec("INSERT INTO job_held_folders (folder_key, job_id, folder) VALUES ('/m/a', 4, '/m/A')"));
        self::assertTrue($step->apply($this->db, $this->ddl, $this->logger)->isSuccess());

        self::assertSame($fresh, $objects());
        self::assertSame('/m/A', $this->db->querySingle('SELECT folder FROM job_held_folders'));
    }
}
