<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V83StagedOutputs;
use App\Core\Database\Migration\Steps\V84StagedOutputReviewReason;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * V84 adds `staged_outputs.review_reason`. Rows staged before it read NULL, which means they
 * wait only because auto-accept was off, and applying it twice changes nothing.
 */
final class V84StagedOutputReviewReasonTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec(V83StagedOutputs::ddl());
        $this->db->exec("INSERT INTO staged_outputs (job_id, task_id, media_file_id, source_path, source_size, source_mtime, outputs_json, staged_at)
            VALUES (1, 'split-multi-episode-file', 7, '/tv/a.mkv', 1, 1, '[]', '2026-09-24 10:00:00')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTargetVersionIs84(): void
    {
        self::assertSame(84, (new V84StagedOutputReviewReason())->targetVersion());
    }

    public function testAnExistingRowReadsNoReasonAndANewOneKeepsIt(): void
    {
        $this->apply();
        $this->apply();

        self::assertNull($this->db->querySingle('SELECT review_reason FROM staged_outputs WHERE media_file_id = 7'));
        $this->db->exec("INSERT INTO staged_outputs (job_id, task_id, media_file_id, source_path, source_size, source_mtime, outputs_json, staged_at, review_reason)
            VALUES (1, 'split-multi-episode-file', 8, '/tv/b.mkv', 1, 1, '[]', '2026-09-24 10:00:00', 'No black screen near 22:31.')");
        self::assertSame('No black screen near 22:31.', $this->db->querySingle('SELECT review_reason FROM staged_outputs WHERE media_file_id = 8'));
    }

    private function apply(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        self::assertTrue((new V84StagedOutputReviewReason())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger)->isSuccess());
    }
}
