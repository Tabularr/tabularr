<?php

declare(strict_types=1);

namespace Tests\Unit\Support\PlanGate;

use App\Core\Database\QueryPlanViolation;
use PHPUnit\Framework\TestCase;
use Tests\Support\PlanGate\QueryPlanGateReport;

/**
 * The gate's pass/fail decision, isolated from the `exit()`-calling subscriber:
 * seek-incomplete / automatic-index fail the build; scans are non-blocking advisories.
 */
final class QueryPlanGateReportTest extends TestCase
{
    private static function violation(string $rule, string $sql = 'SELECT 1'): QueryPlanViolation
    {
        return new QueryPlanViolation($rule, 'job_files', $sql, 'detail', 'message');
    }

    public function testNoViolationsIsClean(): void
    {
        $report = QueryPlanGateReport::build([]);

        self::assertFalse($report->hasBlocking());
        self::assertSame(0, $report->advisoryCount());
        self::assertSame('', $report->blockingReport());
        self::assertSame('', $report->advisoryNotice());
    }

    public function testSeekIncompleteFailsTheGate(): void
    {
        $report = QueryPlanGateReport::build([self::violation(QueryPlanViolation::RULE_SEEK_INCOMPLETE)]);

        self::assertTrue($report->hasBlocking(), 'a seek-incomplete violation must fail the gate');
        self::assertStringContainsString('QUERY-PLAN GATE FAILED', $report->blockingReport());
    }

    public function testAutomaticIndexFailsTheGate(): void
    {
        $report = QueryPlanGateReport::build([self::violation(QueryPlanViolation::RULE_AUTOMATIC_INDEX)]);

        self::assertTrue($report->hasBlocking(), 'an automatic-index violation must fail the gate');
    }

    public function testScanAloneIsAdvisoryAndDoesNotFailTheGate(): void
    {
        $report = QueryPlanGateReport::build([
            self::violation(QueryPlanViolation::RULE_SCAN, 'SELECT COUNT(*) FROM media_files'),
        ]);

        self::assertFalse($report->hasBlocking(), 'a scan alone must never fail the gate');
        self::assertSame(1, $report->advisoryCount());
        self::assertStringContainsString('non-blocking', $report->advisoryNotice());
    }

    public function testDistinctByRuleAndSqlDeduplicates(): void
    {
        // The same blocking statement exercised by many tests counts once.
        $sql = 'SELECT id FROM job_files WHERE job_id = ? AND media_file_id = ?';
        $report = QueryPlanGateReport::build([
            self::violation(QueryPlanViolation::RULE_SEEK_INCOMPLETE, $sql),
            self::violation(QueryPlanViolation::RULE_SEEK_INCOMPLETE, $sql),
            self::violation(QueryPlanViolation::RULE_SEEK_INCOMPLETE, $sql),
        ]);

        self::assertStringContainsString('1 distinct statement', $report->blockingReport());
    }

    public function testBlockingAndAdvisoryCoexist(): void
    {
        $report = QueryPlanGateReport::build([
            self::violation(QueryPlanViolation::RULE_SCAN, 'SELECT COUNT(*) FROM media_files'),
            self::violation(QueryPlanViolation::RULE_SEEK_INCOMPLETE, 'SELECT ... bad'),
        ]);

        self::assertTrue($report->hasBlocking());
        self::assertSame(1, $report->advisoryCount(), 'the advisory count is independent of the blocking failure');
    }
}
