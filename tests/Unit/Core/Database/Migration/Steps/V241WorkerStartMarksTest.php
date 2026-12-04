<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V241WorkerStartMarks;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;

/**
 * V241 adds `jobs.worker_start_mark`. A started run with a worker takes the mark of the
 * earlier version, every other run keeps an empty one, and applying it twice changes nothing.
 */
final class V241WorkerStartMarksTest extends TestCase
{
    public function testItTargetsTwoHundredFortyOne(): void
    {
        self::assertSame(241, (new V241WorkerStartMarks())->targetVersion());
    }

    public function testOnlyAStartedRunWithAWorkerBelongsToTheEarlierVersion(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, status TEXT NOT NULL, worker_pid INTEGER)');
        $db->exec("INSERT INTO jobs (id, status, worker_pid) VALUES
            (1, 'running', 4242), (2, 'starting', 4243), (3, 'cancel_requested', 4244),
            (4, 'starting', 0), (5, 'running', NULL), (6, 'queued', NULL),
            (7, 'completed', 4245), (8, 'failed', 4246), (9, 'canceled', 4247)");
        $step = new V241WorkerStartMarks();

        self::assertTrue($step->apply($db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess());
        self::assertTrue($step->apply($db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess());

        $marks = [];
        $rows = $db->query('SELECT id, worker_pid, worker_start_mark FROM jobs ORDER BY id');
        self::assertNotFalse($rows);
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $marks[RowCast::int($row['id'] ?? null)] = [$row['worker_pid'] ?? null, $row['worker_start_mark'] ?? null];
        }
        $earlier = ProcessIdentity::EARLIER_VERSION_MARK;
        self::assertSame([
            1 => [4242, $earlier], 2 => [4243, $earlier], 3 => [4244, $earlier],
            4 => [0, ''], 5 => [null, ''], 6 => [null, ''],
            7 => [4245, ''], 8 => [4246, ''], 9 => [4247, ''],
        ], $marks);
        $db->close();
    }
}
