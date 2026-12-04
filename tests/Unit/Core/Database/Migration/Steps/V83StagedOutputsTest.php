<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V83StagedOutputs;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;

/**
 * V83 adds `staged_outputs`, where one task holds at most one staged output per original.
 */
final class V83StagedOutputsTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTargetVersionIs83(): void
    {
        self::assertSame(83, (new V83StagedOutputs())->targetVersion());
    }

    public function testCreatesTheTableAndTheJobIndex(): void
    {
        $this->apply();

        self::assertSame(1, RowCast::int($this->db->querySingle(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'staged_outputs'",
        )));
        self::assertSame(1, RowCast::int($this->db->querySingle(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'idx_staged_outputs_job'",
        )));
    }

    public function testOneTaskHoldsOneStagedOutputPerOriginal(): void
    {
        $this->apply();

        self::assertTrue($this->insert('split-multi-episode-file', 7));
        self::assertFalse($this->insert('split-multi-episode-file', 7), 'a second row for the same task and file must be refused');
        self::assertTrue($this->insert('convert-to-mkv', 7), 'another task may hold its own output for the same file');
    }

    public function testApplyingTwiceKeepsTheRows(): void
    {
        $this->apply();
        $this->insert('split-multi-episode-file', 7);

        $this->apply();

        self::assertSame(1, RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM staged_outputs')));
    }

    private function insert(string $taskId, int $mediaFileId): bool
    {
        $stmt = $this->db->prepare(
            "INSERT OR IGNORE INTO staged_outputs (job_id, task_id, media_file_id, source_path, source_size, source_mtime, outputs_json, staged_at)
             VALUES (1, :task, :file, '/lib/a.mkv', 10, 20, '[]', '2026-09-24 10:00:00')",
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':task', $taskId, SQLITE3_TEXT);
        $stmt->bindValue(':file', $mediaFileId, SQLITE3_INTEGER);

        self::assertNotFalse($stmt->execute());

        return $this->db->changes() === 1;
    }

    private function apply(): void
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);

        $result = (new V83StagedOutputs())->apply(
            $this->db,
            new SchemaDdlOperations($mainDatabase, $logger),
            $logger,
        );

        self::assertTrue($result->isSuccess(), 'migration failed: ' . $result->getMessage());
    }
}
