<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database\Migration;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

final class ConfigurationConstraintsTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        (new CurrentSchema($main, new SchemaDdlOperations($main, self::createStub(LoggerInterface::class))))->create();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testActiveLibraryNameRejectsADuplicateAndAllowsARetiredName(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO libraries (name) VALUES ('Movies')"));
        self::assertFalse($this->db->exec("INSERT INTO libraries (name) VALUES ('Movies')"));
        self::assertTrue($this->db->exec("UPDATE libraries SET deleted_at = CURRENT_TIMESTAMP WHERE name = 'Movies'"));
        self::assertTrue($this->db->exec("INSERT INTO libraries (name) VALUES ('Movies')"));
    }

    public function testActiveLibraryPathRejectsADuplicateAndAllowsARetiredPath(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO libraries (id, name) VALUES (1, 'Movies')"));
        self::assertTrue($this->db->exec("INSERT INTO library_paths (library_id, path) VALUES (1, '/movies')"));
        self::assertFalse($this->db->exec("INSERT INTO library_paths (library_id, path) VALUES (1, '/movies')"));
        self::assertTrue($this->db->exec("UPDATE library_paths SET deleted_at = CURRENT_TIMESTAMP WHERE id = 1"));
        self::assertTrue($this->db->exec("INSERT INTO library_paths (library_id, path) VALUES (1, '/movies')"));
    }

    public function testATagMappingNamesItsConnectionAndHoldsARemoteTagOncePerConnection(): void
    {
        $insert = "INSERT INTO tag_mappings (direction, connection_id, remote_key, tag_id, created_at, updated_at)
            VALUES ('%s', %s, '%s', 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)";
        self::assertFalse($this->db->exec(sprintf($insert, 'inbound', 'NULL', 'Anime')));
        self::assertTrue($this->db->exec(sprintf($insert, 'inbound', '1', 'Anime')));
        // Another direction is the same remote tag, and a label compares without case.
        self::assertFalse($this->db->exec(sprintf($insert, 'outbound', '1', 'anime')));
        self::assertTrue($this->db->exec(sprintf($insert, 'inbound', '2', 'Anime')));
    }
}
