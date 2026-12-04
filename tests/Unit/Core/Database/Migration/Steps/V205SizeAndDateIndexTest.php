<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V205SizeAndDateIndex;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;

/**
 * V205 drops the size and time index, keeps every other index, and applying it twice changes
 * nothing. The reads that could have chosen it keep an index without a sort or a table scan.
 */
final class V205SizeAndDateIndexTest extends TestCase
{
    private SqliteConnection $db;
    private SchemaDdlOperations $ddl;
    private LoggerInterface $logger;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->ddl = new SchemaDdlOperations($main, $this->logger);
        (new CurrentSchema($main, $this->ddl))->create();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItDropsTheOneIndexAndTheReadsThatCouldTakeItKeepAnother(): void
    {
        $step = new V205SizeAndDateIndex();
        self::assertSame(205, $step->targetVersion());
        self::assertGreaterThanOrEqual(205, SchemaMigrator::SCHEMA_VERSION);
        $fresh = $this->indexes();
        self::assertNotContains('idx_media_files_size_mtime_live', $fresh, 'a fresh database never builds it');
        self::assertContains('idx_media_files_sort_size', $fresh);

        $this->db->exec('CREATE INDEX idx_media_files_size_mtime_live ON media_files(file_size, file_mtime) WHERE deleted_at IS NULL');
        self::assertTrue($step->apply($this->db, $this->ddl, $this->logger)->isSuccess());
        self::assertSame($fresh, $this->indexes());
        self::assertTrue($step->apply($this->db, $this->ddl, $this->logger)->isSuccess());
        self::assertSame($fresh, $this->indexes());

        foreach ([
            'SELECT id FROM media_files WHERE deleted_at IS NULL ORDER BY file_size DESC, id ASC LIMIT 100' => 'idx_media_files_sort_size',
            'SELECT id FROM media_files WHERE deleted_at IS NULL AND file_size >= 5 AND file_size < 10' => 'idx_media_files_sort_size',
            'SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL AND file_size = 5' => 'idx_media_files_sort_size',
            "SELECT id FROM media_files WHERE deleted_at IS NULL AND edge_hash = x'00' AND file_size = 5" => 'idx_media_files_edge_live',
        ] as $sql => $index) {
            $plan = $this->plan($sql);
            self::assertCount(1, $plan, implode('; ', $plan));
            self::assertStringContainsString($index, $plan[0]);
            self::assertStringNotContainsString('TEMP B-TREE', $plan[0]);
        }
    }

    /** @return list<string> */
    private function plan(string $sql): array
    {
        $result = $this->db->query('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($result);
        $plan = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $plan[] = Cast::toString($row['detail'] ?? '');
        }

        return $plan;
    }

    /** @return list<string> */
    private function indexes(): array
    {
        $result = $this->db->query("SELECT name FROM sqlite_master WHERE type = 'index' ORDER BY name");
        self::assertNotFalse($result);
        $names = [];
        while (is_array($row = $result->fetchArray(SQLITE3_NUM))) {
            $names[] = Cast::toString($row[0] ?? '');
        }

        return $names;
    }
}
