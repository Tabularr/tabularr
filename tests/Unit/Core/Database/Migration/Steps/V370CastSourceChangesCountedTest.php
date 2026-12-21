<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V370CastSourceChangesCounted;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\EpisodeMapOnTheProviderRow;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V370CastSourceChangesCounted.php
 *
 * A database of v369 counts no change of Metadata Priority or of the source put first for a title. The
 * step gives it what a fresh database has, and a second run changes nothing.
 */
final class V370CastSourceChangesCountedTest extends TestCase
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
        // The step was written against the count of `app_settings` before V373 counted the Year field's order too.
        EpisodeMapOnTheProviderRow::settingsCounts($this->db);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheStepGivesADatabaseOfV369WhatAFreshOneHas(): void
    {
        $fresh = $this->objects();
        self::assertCount(7, $fresh);
        foreach (['app_settings', 'media_title_metadata_choices'] as $table) {
            foreach (['inserted', 'updated', 'deleted'] as $event) {
                self::assertTrue($this->db->exec('DROP TRIGGER app_table_changes_' . $table . '_' . $event));
            }
            self::assertTrue($this->db->exec("DELETE FROM app_table_changes WHERE name = '$table'"));
        }
        self::assertNotSame($fresh, $this->objects());

        $step = new V370CastSourceChangesCounted();
        self::assertSame(370, $step->targetVersion());
        self::assertTrue($step->apply($this->db, $this->ddl, $this->logger)->isSuccess());
        self::assertSame($fresh, $this->objects());
        self::assertTrue($step->apply($this->db, $this->ddl, $this->logger)->isSuccess());
        self::assertSame($fresh, $this->objects());
    }

    /** @return array<string, string> The triggers of the two tables, by name, and how many of them have a count. */
    private function objects(): array
    {
        $objects = [];
        $result = $this->db->query("SELECT name, sql FROM sqlite_master WHERE type = 'trigger' AND tbl_name IN ('app_settings', 'media_title_metadata_choices') AND name LIKE 'app_table_changes_%' ORDER BY name");
        self::assertNotFalse($result);
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $objects[RowCast::string($row['name'] ?? null)] = RowCast::string($row['sql'] ?? null);
        }
        $objects['counts'] = (string) RowCast::int($this->db->querySingle("SELECT COUNT(*) FROM app_table_changes WHERE name IN ('app_settings', 'media_title_metadata_choices')"));

        return $objects;
    }
}
