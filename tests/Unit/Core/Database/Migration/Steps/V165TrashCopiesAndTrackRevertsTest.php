<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V165TrashCopiesAndTrackReverts;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationFailureConnection;

/** V165 creates both record tables and their indexes, a second run changes nothing, and a failed create is a failure. */
final class V165TrashCopiesAndTrackRevertsTest extends TestCase
{
    public function testCreatesBothTablesOnce(): void
    {
        $db = new MigrationFailureConnection(':memory:');
        $step = new V165TrashCopiesAndTrackReverts();

        self::assertSame(165, $step->targetVersion());
        self::assertTrue($this->apply($step, $db)->isSuccess());
        self::assertTrue($db->exec("INSERT INTO task_trash_copies (media_file_id, source_path, job_id, task_key, role, trash_path, created_at)
            VALUES (1, '/tv/a.mkv', 2, 'task', 'original_subtitle', '/tv/.trash/a.srt', '2026-11-05 00:00:00')"));
        self::assertTrue($this->apply($step, $db)->isSuccess());

        self::assertSame(1, $db->querySingle('SELECT COUNT(*) FROM task_trash_copies'), 'A second run keeps the rows.');
        self::assertSame(
            'idx_task_track_reverts_output,idx_task_trash_copies_media,idx_task_trash_copies_run',
            $db->querySingle("SELECT group_concat(name) FROM (SELECT name FROM sqlite_master WHERE type = 'index' AND name LIKE 'idx_task_tra%' ORDER BY name)"),
        );
        $db->close();
    }

    public function testAFailedCreateIsAFailure(): void
    {
        $db = new MigrationFailureConnection(':memory:');
        $db->failNext('exec', 'task_track_reverts');

        $result = $this->apply(new V165TrashCopiesAndTrackReverts(), $db);

        self::assertTrue($result->isDatabaseFailure());
        $db->close();
    }

    /** @return Result<null> */
    private function apply(V165TrashCopiesAndTrackReverts $step, MigrationFailureConnection $db): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);

        return $step->apply($db, new SchemaDdlOperations($main, $logger), $logger);
    }
}
