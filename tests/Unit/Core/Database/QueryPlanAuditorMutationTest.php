<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\QueryPlanAuditor;
use App\Core\Database\QueryPlanViolation;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Verifies complete plan findings for automatic indexes and mixed-case aliases in temporary databases. */
final class QueryPlanAuditorMutationTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use AssertsResults;

    private SqliteConnection $db;
    private QueryPlanAuditor $auditor;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('plan-mutation');
        $logger = self::createStub(LoggerInterface::class);
        $this->db = new SqliteConnection($dir . '/main.db');
        self::assertSucceeded((new RuntimeDatabase($logger, $dir))->ensureAttached($this->db));
        $this->auditor = new QueryPlanAuditor($logger);
    }

    protected function tearDown(): void
    {
        QueryPlanAuditor::stopCollecting();
        $this->db->close();
    }

    public function testAnAutomaticIndexAndTheOtherTableScanAreBothReported(): void
    {
        QueryPlanAuditor::startCollecting();
        $this->auditor->audit(
            $this->db,
            'SELECT a.id FROM runtime.job_files a JOIN runtime.job_files b ON b.raw_output = a.raw_output',
        );
        $violations = QueryPlanAuditor::stopCollecting();
        self::assertSame(
            [QueryPlanViolation::RULE_SCAN, QueryPlanViolation::RULE_AUTOMATIC_INDEX],
            array_map(static fn(QueryPlanViolation $violation): string => $violation->rule, $violations),
        );
        self::assertSame(['job_files', 'job_files'], array_map(
            static fn(QueryPlanViolation $violation): string => $violation->table,
            $violations,
        ));
    }

    public function testCollectingRetainsEveryIndependentStatement(): void
    {
        QueryPlanAuditor::startCollecting();
        $this->auditor->audit($this->db, 'SELECT raw_output FROM runtime.job_files');
        $this->auditor->audit($this->db, 'SELECT raw_output FROM runtime.job_files WHERE raw_output IS NOT NULL');
        self::assertCount(2, QueryPlanAuditor::stopCollecting());
    }

    public function testMixedCaseAliasesAndMultilineWhereClausesStillExposeIncompleteSeeks(): void
    {
        QueryPlanAuditor::startCollecting();
        $this->auditor->audit(
            $this->db,
            "SELECT JF.id FROM runtime.JOB_FILES AS JF where\nJF.job_id = :job AND\nJF.media_file_id = :file",
        );
        $violations = QueryPlanAuditor::stopCollecting();
        self::assertCount(1, $violations);
        self::assertSame(QueryPlanViolation::RULE_SEEK_INCOMPLETE, $violations[0]->rule);
        self::assertSame('job_files', $violations[0]->table);
    }

    public function testTwoAliasesRemainAvailableWhenOnlyTheSecondUsesAnAutomaticIndex(): void
    {
        QueryPlanAuditor::startCollecting();
        $this->auditor->audit(
            $this->db,
            'SELECT first.id FROM runtime.job_files first JOIN runtime.job_files second ON second.raw_output = first.raw_output',
        );
        $violations = QueryPlanAuditor::stopCollecting();
        self::assertCount(2, $violations);
        self::assertSame(QueryPlanViolation::RULE_AUTOMATIC_INDEX, $violations[1]->rule);
    }
}
