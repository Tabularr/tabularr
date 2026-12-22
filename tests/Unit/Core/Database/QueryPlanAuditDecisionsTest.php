<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\QueryPlanAuditor;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The statements that answer {@see QueryPlanAuditor}'s SCAN advisory with
 * "correct as written", and the proof that each one's silence is the marker's
 * doing rather than the planner's.
 *
 * A full 27-hour library scan logged sixteen advisory lines over six distinct
 * statements. Two were bugs and were fixed (the scoped duplicate-path dedupe.
 * see {@see MediaFilesScopeQueryPlanTest}; and the orphan prune's table scan,
 * below). The rest read a whole table because reading a whole table is what they
 * are for, and this pins that judgment:
 *
 *  - `media_titles` id list. `mergeAll()`'s contract is "every title".
 *  - the two entry-link backfills. An ABSENCE question ("which items have no
 *    entry link?") has no index to seek; every seekable part of them already seeks.
 *  - the orphan prune. "is my job_id gone from `jobs`?" is a question about
 *    every row. Marked, but still improved: it now scans a COVERING index instead
 *    of the raw_output-laden table (159.7 ms -> 27.6 ms on a 500K-row synthetic).
 *
 * Every case is asserted twice. Marked (silent) and unmarked (advisory raised).
 * because a marker that happens to sit on a statement the planner already seeks
 * would assert nothing, and would quietly license the next one.
 *
 * Runs against a real migrated schema (empty): the plan shape the auditor reacts
 * to is fixed at prepare time and does not depend on data volume, and the
 * migration is what ATTACHes runtime.db as `runtime` so the orphan prune's
 * cross-schema statement can be explained at all.
 */
final class QueryPlanAuditDecisionsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string MARKER = '/* plan-audit-allow */';

    /** The sweep of a canceled run's claim rows, as {@see \App\Tasks\Execution\History\JobListedFileRepository::resolveUnreached()} builds it. */
    private const string CLAIM_SWEEP_LIST = self::MARKER . ' DELETE FROM "runtime"."job_listed_files" INDEXED BY idx_job_listed_files_path
                 WHERE job_id = :job_id AND media_file_id = 0 AND state = 1 AND job_file_id IN (
                     SELECT id FROM "runtime"."job_files" INDEXED BY idx_job_files_job WHERE job_id = :job_id AND media_file_id = 0 AND status = :claimed
                 )';

    private const string CLAIM_SWEEP_FILES = self::MARKER . ' DELETE FROM "runtime"."job_files" INDEXED BY idx_job_files_job WHERE job_id = :job_id AND media_file_id = 0 AND status = :claimed';

    private string $tmpDir;
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->tmpDir = $this->createTemporaryDirectory('qpa-decisions');
        $this->db = $this->migratedSchema();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * @return iterable<string, array{string, string, string}>
     *         [source file, the marked statement, source-drift needle]
     */
    public static function allowedStatementProvider(): iterable
    {
        $root = dirname(__DIR__, 3) . '/../src/';

        yield 'MetadataMergeService mergeAll ids' => [
            $root . 'Library/Merge/MetadataMergeService.php',
            'SELECT ' . self::MARKER . ' id FROM media_titles ORDER BY id',
            "'SELECT " . self::MARKER . " id FROM media_titles ORDER BY id'",
        ];

        yield 'TaskHistoryPruner orphan prune (job_files)' => [
            $root . 'Tasks/Housekeeping/TaskHistoryPruner.php',
            'DELETE ' . self::MARKER . ' FROM "runtime"."job_files" INDEXED BY idx_job_files_job
                 WHERE job_id IS NOT NULL
                   AND job_id NOT IN (SELECT id FROM jobs)',
            'DELETE ' . self::MARKER . ' FROM \\"runtime\\".\\"{$table}\\"{$hint}',
        ];

        yield 'JobListedFileRepository sweep of what a claim listed (job_listed_files)' => [
            $root . 'Tasks/Execution/History/JobListedFileRepository.php',
            self::CLAIM_SWEEP_LIST,
            "'" . self::CLAIM_SWEEP_LIST,
        ];

        yield 'JobListedFileRepository sweep of what a claim listed (job_files)' => [
            $root . 'Tasks/Execution/History/JobListedFileRepository.php',
            self::CLAIM_SWEEP_FILES,
            "'" . self::CLAIM_SWEEP_FILES . "'",
        ];
    }

    /**
     * The sweep of a canceled run's claim rows reads that run's rows alone: the list rows on the
     * path index by the run and the job_files row, and the job_files rows on the index of the run.
     * Without the hints the planner seeks the job_files rows by a media_file_id of 0, which reads
     * the path rows of every run.
     */
    public function testTheSweepOfAClaimReadsOnlyTheRunsRows(): void
    {
        $list = $this->explain(str_replace(self::MARKER . ' ', '', self::CLAIM_SWEEP_LIST));
        $this->assertStringContainsString('USING INDEX idx_job_listed_files_path (job_id=? AND job_file_id=?)', $list, 'Plan was: ' . $list);
        $this->assertStringContainsString('idx_job_files_job (job_id=?)', $list, 'Plan was: ' . $list);

        $files = $this->explain(str_replace(self::MARKER . ' ', '', self::CLAIM_SWEEP_FILES));
        $this->assertStringContainsString('idx_job_files_job (job_id=?)', $files, 'Plan was: ' . $files);

        $unhinted = $this->explain('DELETE FROM "runtime"."job_files" WHERE job_id = :job_id AND media_file_id = 0 AND status = :claimed');
        $this->assertStringContainsString('idx_job_files_media (media_file_id=?)', $unhinted, 'unhinted, the planner is expected to read every run\'s path rows, which the hint fixes. Plan was: ' . $unhinted);
    }

    /**
     * The marker is in the source, the marked statement is silent, and the SAME
     * statement without the marker is not. So the silence is attributable.
     */
    #[DataProvider('allowedStatementProvider')]
    public function testTheAllowedStatementIsSilentOnlyBecauseItIsMarked(
        string $sourceFile,
        string $sql,
        string $needle,
    ): void {
        $source = file_get_contents($sourceFile);
        $this->assertNotFalse($source, 'source file must be readable: ' . $sourceFile);
        $this->assertStringContainsString(
            self::normalize($needle),
            self::normalize($source),
            'the tested statement must still be built this way in ' . basename($sourceFile)
            . ' — update this test whenever the statement changes',
        );

        $this->assertSame(
            [],
            $this->auditLinesFor($sql),
            'a marked statement must raise nothing',
        );

        $unmarked = str_replace(self::MARKER . ' ', '', $sql);
        $this->assertNotSame($sql, $unmarked, 'the marker must actually have been removed');
        $this->assertNotSame(
            [],
            $this->auditLinesFor($unmarked),
            'without its marker this statement must still raise the advisory. If it does not, the '
            . 'marker is decorative — it is suppressing nothing, and it licenses the next one that '
            . 'is genuinely hiding a scan.',
        );
    }

    /**
     * The orphan prune is marked, but it was not left alone: `INDEXED BY` moves
     * the WHERE onto a covering index so the sweep stops reading every
     * `raw_output` blob to test a column the index already carries.
     */
    public function testTheOrphanPruneScansACoveringIndexNotTheTable(): void
    {
        $hinted = $this->explain(
            'DELETE FROM "runtime"."job_files" INDEXED BY idx_job_files_job'
            . ' WHERE job_id IS NOT NULL AND job_id NOT IN (SELECT id FROM jobs)',
        );
        $this->assertStringContainsString(
            'COVERING INDEX idx_job_files_job',
            $hinted,
            'the hinted prune must evaluate its WHERE from the index. Plan was: ' . $hinted,
        );

        $unhinted = $this->explain(
            'DELETE FROM "runtime"."job_files"'
            . ' WHERE job_id IS NOT NULL AND job_id NOT IN (SELECT id FROM jobs)',
        );
        $this->assertStringNotContainsString(
            'COVERING INDEX',
            $unhinted,
            'unhinted, SQLite is expected to read the base table — that is what the hint fixes, and '
            . 'if it stops being true the hint is no longer earning its hard constraint. Plan was: '
            . $unhinted,
        );
    }

    /**
     * `job_logs` carries no index on `job_id`, so it must keep getting an empty
     * hint. `INDEXED BY` is a hard constraint: naming an index that does not
     * exist fails `prepare()`, and this prune's failure path is a logged
     * databaseFailure on every maintenance run.
     */
    public function testTheOrphanPruneHintsOnlyTablesThatHaveTheIndex(): void
    {
        foreach (['job_files', 'job_data_groups', 'job_logs'] as $table) {
            $hints = [
                'job_files' => ' INDEXED BY idx_job_files_job',
                'job_data_groups' => ' INDEXED BY idx_job_data_groups_job_key',
                'job_logs' => '',
            ];
            $stmt = @$this->db->prepare(
                'DELETE FROM "runtime"."' . $table . '"' . $hints[$table]
                . ' WHERE job_id IS NOT NULL AND job_id NOT IN (SELECT id FROM jobs)',
            );
            $this->assertNotFalse(
                $stmt,
                $table . ' orphan prune must prepare — ' . $this->db->lastErrorMsg(),
            );
        }
    }

    /**
     * A CTE statement is as explainable as the statement it wraps, and used not
     * to be audited at all. The leading keyword decided, so `WITH` was a blanket
     * exemption nobody chose. Both halves matter: the auditor must reach a CTE
     * that hides a scan, and must stay quiet on one that does not.
     */
    public function testACteStatementIsAuditedRatherThanSkippedForItsLeadingVerb(): void
    {
        $scanning = 'WITH ids(v) AS (VALUES (1))'
            . ' SELECT mf.id FROM ids JOIN media_files mf ON mf.file_size = ids.v';
        $lines = $this->auditLinesFor($scanning);
        $this->assertNotSame([], $lines, 'a CTE hiding a media_files scan must be reported');
        $this->assertStringContainsString("full SCAN of hot table 'media_files'", $lines[0]);

        $seeking = 'WITH ids(v) AS (VALUES (1))'
            . ' SELECT mf.id FROM ids JOIN media_files mf ON mf.id = ids.v';
        $this->assertSame(
            [],
            $this->auditLinesFor($seeking),
            'a CTE that seeks must not be reported merely for having a CO-ROUTINE line in its plan',
        );
    }

    /**
     * A table with no alias must not swallow the keyword that follows it.
     *
     * The alias parser used to consume the alias slot, so `FROM ids JOIN media_files mf`
     * parsed as one clause. Table `ids`, alias `JOIN`. And `media_files` never entered
     * the alias map. `SCAN mf` then resolved to the literal `mf`, matched nothing on the
     * watchlist, and a genuine hot-table scan went unreported. Aliased first tables (the
     * overwhelmingly common shape) were never affected, which is why widening the verb
     * list to `WITH` is what exposed it: a CTE is where an unaliased table shows up.
     */
    public function testAnUnaliasedTableDoesNotHideTheTableJoinedAfterIt(): void
    {
        $lines = $this->auditLinesFor(
            'SELECT mf.id FROM (SELECT 1 AS v) JOIN media_files mf ON mf.file_size = v',
        );

        $this->assertNotSame(
            [],
            $lines,
            'the joined media_files scan must be attributed even though the first table carries no alias',
        );
        $this->assertStringContainsString("full SCAN of hot table 'media_files'", $lines[0]);
    }

    /** Widening the verb list must not have made unexplainable statements reach EXPLAIN. */
    public function testNonExplainableStatementsAreStillSkipped(): void
    {
        foreach (['PRAGMA table_info(media_files)', 'BEGIN IMMEDIATE', 'VACUUM'] as $sql) {
            $this->assertSame([], $this->auditLinesFor($sql), $sql . ' must be skipped');
        }
    }

    /**
     * Run the real auditor over $sql and return only its own advisory lines.
     *
     * @return list<string>
     */
    private function auditLinesFor(string $sql): array
    {
        $spy = new SpyLogger();
        (new QueryPlanAuditor($spy))->audit($this->db, $sql);

        $lines = [];
        foreach ($spy->entries as $entry) {
            $message = $entry['message'];
            if (!is_string($message) || ($entry['category'] ?? '') !== 'QueryPlanAuditor') {
                continue;
            }
            // The auditor also debug-logs its own skips ("EXPLAIN prepare failed",
            // "audit skipped"); only rule hits carry a rule name and a plan.
            if (str_contains($message, '| plan: ')) {
                $lines[] = $message;
            }
        }

        return $lines;
    }

    private function explain(string $sql): string
    {
        $stmt = $this->db->prepare('EXPLAIN QUERY PLAN ' . $sql);
        $this->assertNotFalse($stmt, 'EXPLAIN prepare failed: ' . $this->db->lastErrorMsg());

        $result = $stmt->execute();
        $this->assertNotFalse($result);
        $details = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $detail = $row['detail'] ?? null;
            if (is_string($detail)) {
                $details[] = $detail;
            }
        }
        $result->finalize();

        return implode(' | ', $details);
    }

    private static function normalize(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    private function migratedSchema(): SqliteConnection
    {
        $mainDatabase = $this->mainDatabase();

        $migrator = new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $mainDatabase,
            $this->silentLogger(),
            new RuntimeDatabase($this->silentLogger(), $this->tmpDir),
            new CacheSchema($this->silentLogger()),
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        );
        $migrator->migrate();

        return $mainDatabase->getDb();
    }

    private function mainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tmpDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, $this->silentLogger());
    }

    private function silentLogger(): LoggerInterface
    {
        return self::createStub(LoggerInterface::class);
    }
}
