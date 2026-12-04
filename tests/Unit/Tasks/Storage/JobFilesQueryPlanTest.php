<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Storage;

use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Pins the query plan of every hot per-file statement on a run's file list to its index.
 *
 * The indexes that find a file by its media_files id are partial (`WHERE media_file_id > 0`),
 * and SQLite cannot prove a bound parameter satisfies one. So each statement carries a literal
 * `media_file_id > 0` term. Without it the planner scans every row of the job per call, which
 * is quadratic across a run (measured live: a 34k-file skip run spent 150 of its 154 seconds in
 * exactly that scan). A file listed by its path is found the same way through
 * `media_file_id = 0`.
 *
 * Each statement is asserted to still exist in its source file (whitespace-normalized) before
 * it is EXPLAINed, so the tested SQL can never drift from what production runs.
 */
final class JobFilesQueryPlanTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = $this->createTemporaryDirectory('job-files-plan');

        $this->db = new SqliteConnection(':memory:');
        // jobs lives in the main DB; the task schema references it.
        $this->db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, task_key TEXT, status TEXT, worker_pid INTEGER, worker_start_mark TEXT NOT NULL DEFAULT \'\')');

        $taskDatabase = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tmpDir);
        $result = $taskDatabase->ensureAttached($this->db);
        $this->assertTrue($result->isSuccess(), 'task schema must attach: ' . $result->getMessage());
    }

    protected function tearDown(): void
    {
        $this->db->close();
        @unlink($this->tmpDir . '/tasks.db');
    }

    /**
     * Every statement that finds a run's file by its media_files id, with the index it seeks.
     *
     * @return iterable<string, array{string, string, string}> [source file, SQL, index]
     */
    public static function statementProvider(): iterable
    {
        $root = dirname(__DIR__, 3) . '/../src/';

        yield 'JobListedFileRepository listedRow (every result write)' => [
            $root . 'Tasks/Execution/History/JobListedFileRepository.php',
            'SELECT seq, state, job_file_id FROM "runtime"."job_listed_files"
             WHERE media_file_id = :media_file_id AND job_id = :job_id AND media_file_id > 0',
            'idx_job_listed_files_media',
        ];
        yield 'TaskQueueRepository claim UPDATE' => [
            $root . 'Tasks/Jobs/TaskQueueRepository.php',
            'UPDATE "runtime"."job_listed_files" SET state = 1
                        WHERE media_file_id = :mid AND job_id = :job_id AND media_file_id > 0 AND state IN (0, 1)',
            'idx_job_listed_files_media',
        ];
        yield 'TaskQueueRepository release UPDATE' => [
            $root . 'Tasks/Jobs/TaskQueueRepository.php',
            'UPDATE "runtime"."job_listed_files" SET state = 0
                 WHERE media_file_id = :mid AND job_id = :job_id AND media_file_id > 0 AND state = 1',
            'idx_job_listed_files_media',
        ];
        yield 'TaskLogRepository latest-file-log SELECT' => [
            $root . 'Tasks/Logging/TaskLogRepository.php',
            'SELECT raw_output
             FROM "runtime"."job_files"
             WHERE job_id = :job_id
               AND media_file_id = :media_file_id
               AND media_file_id > 0
               AND raw_output IS NOT NULL
             ORDER BY id DESC',
            'idx_job_files_job_media',
        ];
    }

    #[DataProvider('statementProvider')]
    public function testStatementUsesTheMediaIndex(string $sourceFile, string $sql, string $index): void
    {
        $plan = $this->plan($sourceFile, $sql);
        $this->assertStringContainsString(
            $index,
            $plan,
            'the statement must hit the partial media index; a plan of "' . $plan
            . '" means the literal media_file_id > 0 term is missing and the query scans every row of the job',
        );
    }

    /**
     * Every statement that finds a run's file by its path, which has no media_files id yet.
     *
     * @return iterable<string, array{string, string}> [source file, SQL]
     */
    public static function pathStatementProvider(): iterable
    {
        $root = dirname(__DIR__, 3) . '/../src/';

        yield 'JobListedFileRepository listedRow by path' => [
            $root . 'Tasks/Execution/History/JobListedFileRepository.php',
            '/* plan-audit-allow */ SELECT l.seq, l.state, l.job_file_id
                 FROM "runtime"."job_files" jf
                 JOIN "runtime"."job_listed_files" l INDEXED BY idx_job_listed_files_path ON l.job_id = jf.job_id AND l.job_file_id = jf.id AND l.media_file_id = 0
                 WHERE jf.job_id = :job_id AND jf.file_path = :file_path AND jf.media_file_id = 0',
        ];
        yield 'TaskQueueRepository claim by path UPDATE' => [
            $root . 'Tasks/Jobs/TaskQueueRepository.php',
            'UPDATE "runtime"."job_listed_files" INDEXED BY idx_job_listed_files_path SET state = 1
                        WHERE job_id = :job_id AND media_file_id = 0 AND state IN (0, 1)
                          AND job_file_id = (
                              SELECT id FROM "runtime"."job_files" WHERE job_id = :job_id AND file_path = :path AND media_file_id = 0
                          )',
        ];
        yield 'TaskQueueRepository release by path UPDATE' => [
            $root . 'Tasks/Jobs/TaskQueueRepository.php',
            'UPDATE "runtime"."job_listed_files" INDEXED BY idx_job_listed_files_path SET state = 0
             WHERE job_id = :job_id AND media_file_id = 0 AND state = 1
               AND job_file_id = (
                   SELECT id FROM "runtime"."job_files" WHERE job_id = :job_id AND file_path = :path AND media_file_id = 0
               )',
        ];
    }

    /** A seek on the job alone scans the job's rows once per file the run lists by path. */
    #[DataProvider('pathStatementProvider')]
    public function testPathStatementSeeksThePathIndexes(string $sourceFile, string $sql): void
    {
        $plan = $this->plan($sourceFile, $sql);
        $this->assertStringContainsString('idx_job_files_job_path (job_id=? AND file_path=?)', $plan);
        $this->assertStringContainsString('idx_job_listed_files_path (job_id=? AND job_file_id=?)', $plan);
    }

    /** The statement's plan, after asserting the source still runs it verbatim. */
    private function plan(string $sourceFile, string $sql): string
    {
        $source = file_get_contents($sourceFile);
        $this->assertNotFalse($source, 'source file must be readable: ' . $sourceFile);
        $this->assertStringContainsString(
            self::normalize($sql),
            self::normalize(str_replace('\\"', '"', $source)),
            'the tested SQL must match the statement in ' . basename($sourceFile) . ' verbatim (whitespace-insensitive), so update this test whenever the statement changes',
        );

        $stmt = $this->db->prepare('EXPLAIN QUERY PLAN ' . $sql);
        $this->assertNotFalse($stmt, 'EXPLAIN prepare failed: ' . $this->db->lastErrorMsg());
        $planResult = $stmt->execute();
        $this->assertNotFalse($planResult);
        $details = [];
        while ($row = $planResult->fetchArray(SQLITE3_ASSOC)) {
            $details[] = Cast::toString($row['detail'] ?? '');
        }
        $planResult->finalize();

        return implode(' | ', $details);
    }

    private static function normalize(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }
}
