<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\QueryPlanAuditor;
use App\Core\Database\QueryPlanViolation;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Behavioral spec for {@see QueryPlanAuditor}, run against the REAL migrated task
 * schema (same in-memory recipe as {@see \Tests\Unit\Tasks\Storage\JobFilesQueryPlanTest})
 * so the plans the auditor reads are the plans SQLite actually chooses in production.
 *
 * The anchor is the resurrection test: the pre-fix job_files statement (the fixed SQL
 * with its `AND media_file_id > 0` literal removed) MUST be flagged, and the fixed
 * statement MUST be clean. Proof the auditor catches the actual saga bug, not a strawman.
 */
final class QueryPlanAuditorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;
    private string $tmpDir;
    private SpyLogger $logger;
    private QueryPlanAuditor $auditor;

    protected function setUp(): void
    {
        $this->tmpDir = $this->createTemporaryDirectory('qpa');

        $this->logger = new SpyLogger();

        $this->db = new SqliteConnection(':memory:');
        // jobs lives in the main DB; the task schema references it.
        $this->db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, task_key TEXT, status TEXT, worker_pid INTEGER, worker_start_mark TEXT NOT NULL DEFAULT \'\')');

        $taskDatabase = new RuntimeDatabase($this->logger, $this->tmpDir);
        $result = $taskDatabase->ensureAttached($this->db);
        self::assertTrue($result->isSuccess(), 'task schema must attach: ' . $result->getMessage());

        $this->auditor = new QueryPlanAuditor($this->logger);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return list<string> the notices auditing $sql produced, the level a blocking finding logs at */
    private function warningsFor(string $sql): array
    {
        $before = $this->logger->messagesAt(LogLevel::Notice);
        $this->auditor->audit($this->db, $sql);
        $after = $this->logger->messagesAt(LogLevel::Notice);

        return array_slice($after, count($before));
    }

    //  The resurrection test. The whole point of the auditor

    public function testPreFixJobFilesStatementIsFlaggedAsSeekIncomplete(): void
    {
        // The production statement with its planner-required `AND media_file_id > 0`
        // literal removed. Exactly the bug the saga chased for five rounds.
        $preFix = 'UPDATE "runtime"."job_files" SET status = :status WHERE job_id = :job_id AND media_file_id = :media_file_id';

        $warnings = $this->warningsFor($preFix);

        self::assertCount(1, $warnings, 'the pre-fix statement must produce exactly one notice');
        self::assertStringContainsString('seek-incomplete', $warnings[0]);
        self::assertStringContainsString('job_files', $warnings[0]);
        // A plan finding is the developer's to fix, so it stays off the Events page.
        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning));
    }

    public function testFixedJobFilesStatementIsClean(): void
    {
        $fixed = 'UPDATE "runtime"."job_files" SET status = :status WHERE job_id = :job_id AND media_file_id = :media_file_id AND media_file_id > 0';

        self::assertSame([], $this->warningsFor($fixed), 'the fixed statement must audit clean');
    }

    public function testPreFixSelectIsAlsoFlagged(): void
    {
        $preFix = 'SELECT id FROM "runtime"."job_files" WHERE job_id = :job_id AND media_file_id = :media_file_id';

        $warnings = $this->warningsFor($preFix);

        self::assertCount(1, $warnings);
        self::assertStringContainsString('seek-incomplete', $warnings[0]);
    }

    //  Rule 1: SCAN of a watchlist table (advisory, not blocking)

    public function testFullScanOfWatchlistTableIsADebugAdvisoryNotAWarning(): void
    {
        $sql = 'SELECT raw_output FROM "runtime"."job_files" WHERE raw_output IS NOT NULL';

        QueryPlanAuditor::startCollecting();
        $warnings = $this->warningsFor($sql);
        $collected = QueryPlanAuditor::stopCollecting();

        // A scan is collected (so the gate can count it) and logged at debug, but never
        // at warning. A full read of a hot table is legitimate as often as not.
        self::assertCount(1, $collected);
        self::assertSame(QueryPlanViolation::RULE_SCAN, $collected[0]->rule);
        self::assertFalse($collected[0]->isBlocking(), 'a scan must not be a blocking violation');
        self::assertSame([], $warnings, 'a scan must not warn');

        $debug = $this->logger->messagesAt(LogLevel::Debug);
        self::assertNotSame([], array_filter($debug, static fn(string $m): bool => str_contains($m, 'scan')));
    }

    public function testAllowMarkerSuppressesAScan(): void
    {
        $sql = 'SELECT raw_output FROM "runtime"."job_files" WHERE raw_output IS NOT NULL /* plan-audit-allow */';

        QueryPlanAuditor::startCollecting();
        $this->auditor->audit($this->db, $sql);
        $collected = QueryPlanAuditor::stopCollecting();

        self::assertSame([], $collected, 'the allow marker must suppress every rule');
    }

    public function testScanOfNonWatchlistTableIsIgnored(): void
    {
        // `jobs` is not on the watchlist; a full scan of it must produce nothing.
        QueryPlanAuditor::startCollecting();
        $this->auditor->audit($this->db, 'SELECT id FROM jobs WHERE status = :s');
        self::assertSame([], QueryPlanAuditor::stopCollecting());
    }

    //  Rule 2 false-positive guards

    public function testKeyColumnInSetClauseDoesNotTriggerSeekRule(): void
    {
        // media_file_id is assigned in SET, only job_id is in WHERE. The seek rule
        // must read the WHERE-portion only, or it would falsely demand media_file_id
        // in the seek parens (this statement plans as `… (job_id=?)`).
        $sql = 'UPDATE "runtime"."job_files" SET media_file_id = :m WHERE job_id = :job_id';

        self::assertSame([], $this->warningsFor($sql), 'a key column in SET must not arm the seek rule');
    }

    public function testAliasedPreFixStatementIsFlagged(): void
    {
        $sql = 'SELECT jf.id FROM "runtime"."job_files" jf WHERE jf.job_id = :job_id AND jf.media_file_id = :media_file_id';

        $warnings = $this->warningsFor($sql);

        self::assertCount(1, $warnings, 'an aliased table must still be resolved and flagged');
        self::assertStringContainsString('seek-incomplete', $warnings[0]);
    }

    public function testAQualifiedUnresolvedPathStillRequiresItsPartialIndexPredicate(): void
    {
        $sql = 'SELECT jf.id FROM runtime.job_files jf WHERE jf.job_id = :job AND jf.file_path = :path';

        self::assertStringContainsString('(job_id, file_path)', $this->warningsFor($sql)[0]);
        $pathWarnings = array_filter($this->warningsFor($sql . ' AND jf.media_file_id = 0'), static fn(string $warning): bool => str_contains($warning, '(job_id, file_path)'));
        self::assertSame([], $pathWarnings);
    }

    /**
     * A statement that constrains two key sets with `=` and seeks the whole of one of them is
     * not a seek of a prefix. Move Files deletes a listed row of a file with no library row by
     * its job and path, with `media_file_id = 0`, which seeks the path index in full and cannot
     * use the media index, whose rows all have `media_file_id > 0`.
     */
    public function testASeekOfAnotherWholeKeySetIsNotAPrefix(): void
    {
        $delete = 'DELETE FROM "runtime"."job_files" WHERE job_id = :job_id AND file_path = :path AND media_file_id = 0 AND status = :listed';

        self::assertSame([], $this->warningsFor($delete));
        self::assertSame([], $this->warningsFor('SELECT id FROM "runtime"."job_files" WHERE job_id = :job_id AND file_path = :path AND media_file_id = 0'));
        self::assertCount(2, $this->warningsFor('SELECT id FROM "runtime"."job_files" WHERE job_id = :job_id AND file_path = :path AND media_file_id = :media'), 'a bound media id seeks neither index in full, so both key sets are named');
    }

    public function testQuotedKeyColumnsStillRequireACompleteSeek(): void
    {
        $sql = 'SELECT jf.id FROM runtime.job_files jf WHERE "jf"."job_id" = :job AND "jf"."media_file_id" = :file';

        self::assertCount(1, $this->warningsFor($sql));
        self::assertSame([], $this->warningsFor($sql . ' AND jf.media_file_id > 0'));
    }

    //  Memoisation / reentrancy

    public function testAuditingIsNotRecursiveAndDoesNotDoubleCount(): void
    {
        $sql = 'SELECT id FROM "runtime"."job_files" WHERE job_id = :job_id AND media_file_id = :media_file_id';

        // The auditor de-dupes nothing itself (the connection memo does); auditing the
        // same SQL twice through the auditor yields two independent warnings, proving the
        // EXPLAIN prepare it issues did not recurse into a third, fourth, … audit.
        $first = $this->warningsFor($sql);
        $second = $this->warningsFor($sql);

        self::assertCount(1, $first);
        self::assertCount(1, $second, 'each audit call warns exactly once — no runaway recursion');
    }

    //  Never breaks the caller

    public function testUnexplainableSqlIsSkippedSilently(): void
    {
        // Syntactically broken. EXPLAIN prepare fails. The auditor must not throw and
        // must not emit a warning (at most a debug line).
        $this->auditor->audit($this->db, 'SELECT FROM job_files WHERE (');

        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning), 'a broken statement must not warn');
    }

    public function testNonExplainableVerbIsSkipped(): void
    {
        // PRAGMA mentions no table of interest and is not an explainable verb. Skipped
        // before any EXPLAIN is attempted.
        self::assertSame([], $this->warningsFor('PRAGMA table_info(job_files)'));
    }

    //  The collecting sink used by the integration-suite gate

    public function testCollectingSinkGathersViolationsThenReleases(): void
    {
        QueryPlanAuditor::startCollecting();
        $this->auditor->audit(
            $this->db,
            'SELECT id FROM "runtime"."job_files" WHERE job_id = :job_id AND media_file_id = :media_file_id',
        );
        $collected = QueryPlanAuditor::stopCollecting();

        self::assertCount(1, $collected);
        self::assertSame(QueryPlanViolation::RULE_SEEK_INCOMPLETE, $collected[0]->rule);
        self::assertSame('job_files', $collected[0]->table);

        // After release, collecting is off again: a fresh audit is not gathered.
        $this->auditor->audit(
            $this->db,
            'SELECT raw_output FROM "runtime"."job_files" WHERE raw_output IS NOT NULL',
        );
        self::assertSame([], QueryPlanAuditor::stopCollecting(), 'stopCollecting must leave collection disabled');
    }
}
