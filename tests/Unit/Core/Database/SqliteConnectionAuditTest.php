<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Config\SettingsRegistry;
use App\Core\Database\QueryPlanAuditor;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatement;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Proves the audit wiring of {@see SqliteConnection}: a statement prepared or queried through
 * it reaches the auditor, each distinct SQL text is audited once until the memo evicts it, and
 * the auditor's own EXPLAIN prepare is not audited.
 */
final class SqliteConnectionAuditTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** A `job_files` seek that constrains both key columns and uses one. */
    private const string BAD_SQL
        = 'SELECT id FROM "runtime"."job_files" WHERE job_id = :job_id AND media_file_id = :media_file_id';

    private PreparesCountingSqliteConnection $db;
    private SpyLogger $logger;

    protected function setUp(): void
    {
        $directory = $this->createTemporaryDirectory('sqlite-connection-audit');
        $this->logger = new SpyLogger();

        // The schema is attached before the auditor is set, so its DDL is never audited.
        $this->db = new PreparesCountingSqliteConnection(':memory:');
        $runtime = new RuntimeDatabase($this->logger, $directory);
        self::assertTrue($runtime->ensureAttached($this->db)->isSuccess());

        $this->db->setAuditor(new QueryPlanAuditor($this->logger));
        $this->db->prepared = [];
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testPreparingAuditsTheStatement(): void
    {
        $this->db->prepare(self::BAD_SQL);

        $warnings = $this->warnings();
        self::assertCount(1, $warnings);
        self::assertStringContainsString('seek-incomplete', $warnings[0]);
    }

    public function testQueryAndQuerySingleAuditTheStatement(): void
    {
        $this->db->query('SELECT id FROM "runtime"."job_files" WHERE job_id = 1 AND media_file_id = 2');
        $this->db->querySingle('SELECT id FROM "runtime"."job_files" WHERE job_id = 3 AND media_file_id = 4');

        self::assertCount(2, $this->warnings());
    }

    public function testExecIsNotAudited(): void
    {
        $this->db->exec('SELECT id FROM "runtime"."job_files" WHERE job_id = 1 AND media_file_id = 2');

        self::assertSame([], $this->warnings());
    }

    public function testTheAuditorExplainsThroughTheConnectionWithoutAuditingItself(): void
    {
        $this->db->prepare(self::BAD_SQL);

        self::assertSame(
            [self::BAD_SQL, 'EXPLAIN QUERY PLAN ' . self::BAD_SQL],
            $this->db->prepared,
            'the EXPLAIN reaches prepare() inside the audit and is not audited in turn',
        );
        self::assertCount(1, $this->warnings());
    }

    public function testEachStatementIsAuditedOnceUntilTheMemoEvictsIt(): void
    {
        $this->db->prepare(self::BAD_SQL);
        for ($i = 1; $i < SettingsRegistry::QUERY_PLAN_AUDIT_MEMO_MAX; $i++) {
            $this->db->prepare(self::BAD_SQL . ' /* ' . $i . ' */');
        }
        $this->db->prepare(self::BAD_SQL);
        self::assertCount(SettingsRegistry::QUERY_PLAN_AUDIT_MEMO_MAX, $this->warnings(), 'a full memo still holds the oldest statement');

        $this->db->prepare(self::BAD_SQL . ' /* one past the cap */');
        $this->db->prepare(self::BAD_SQL);
        self::assertCount(
            SettingsRegistry::QUERY_PLAN_AUDIT_MEMO_MAX + 2,
            $this->warnings(),
            'the statement past the cap evicts the oldest, which is audited again',
        );
    }

    /** @return list<string> */
    private function warnings(): array
    {
        // A blocking plan finding logs at notice, which keeps it off the Events page.
        return $this->logger->messagesAt(LogLevel::Notice);
    }
}

/** A connection that records the SQL of every prepare() that reaches it. */
final class PreparesCountingSqliteConnection extends SqliteConnection
{
    /** @var list<string> */
    public array $prepared = [];

    public function prepare(string $query): SqliteStatement|false
    {
        $this->prepared[] = $query;

        return parent::prepare($query);
    }
}
