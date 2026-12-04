<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V132JobReviewMark;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The reviewed mark migration keeps every job, indexes the new columns and can run twice. */
final class V132JobReviewMarkTest extends TestCase
{
    public function testAddsTheThreeEmptyColumnsAndBothIndexesAndPreservesRows(): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec("CREATE TABLE jobs(id INTEGER PRIMARY KEY, status TEXT); INSERT INTO jobs VALUES (1, 'failed'), (2, 'completed')"));
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $ddl = new SchemaDdlOperations($main, $logger);
        $step = new V132JobReviewMark();

        self::assertSame(132, $step->targetVersion());
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());

        foreach (['reviewed_at', 'review_source', 'retry_of_job_id'] as $column) {
            self::assertTrue($ddl->columnExists('jobs', $column), $column);
        }
        self::assertSame(2, $db->querySingle('SELECT COUNT(*) FROM jobs WHERE reviewed_at IS NULL AND review_source IS NULL AND retry_of_job_id IS NULL'));
        self::assertSame(1, $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'idx_jobs_retry_of'"));
        self::assertSame(1, $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'idx_jobs_unreviewed_errors'"));
        self::assertSame('jobs', $db->querySingle("SELECT \"table\" FROM pragma_foreign_key_list('jobs') WHERE \"from\" = 'retry_of_job_id'"));
        $db->close();
    }

    /** The partial index answers the Health alert's count of unreviewed failures from its cursor. */
    public function testThePlannerUsesThePartialIndexForTheUnreviewedFailureCount(): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec('CREATE TABLE jobs(id INTEGER PRIMARY KEY, status TEXT, failure_cause TEXT)'));
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        self::assertTrue((new V132JobReviewMark())->apply($db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess());

        $plan = $db->querySingle("EXPLAIN QUERY PLAN SELECT COUNT(*) FROM jobs WHERE status IN ('failed', 'completed_with_errors') AND id > 0 AND failure_cause IS NULL AND reviewed_at IS NULL", true);

        self::assertIsArray($plan);
        self::assertIsString($plan['detail'] ?? null);
        self::assertStringContainsString('idx_jobs_unreviewed_errors', $plan['detail']);
        $db->close();
    }
}
