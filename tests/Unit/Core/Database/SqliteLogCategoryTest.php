<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogChannel;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/** Pins the category on SQL failures and the operation context their logged line names. */
final class SqliteLogCategoryTest extends TestCase
{
    public function testOmittedCategoryDerivesFromRunnerClass(): void
    {
        $logger = new SpyLogger();
        $db = new SqliteConnection(':memory:');
        $runner = new SqliteStatementRunner($db, $logger);
        $result = $runner->fetchAll('SELECT * FROM missing', [], 'custom lookup');

        self::assertTrue($result->isDatabaseFailure());
        self::assertNotEmpty($logger->entries);
        self::assertSame('SqliteStatementRunner', $logger->entries[0]['category']);
        self::assertSame('custom lookup: prepare failed (1): no such table: missing | SQL: SELECT * FROM missing', $logger->entries[0]['message']);
        self::assertStringContainsString('missing', $result->getMessage());
        $db->close();
    }

    public function testDeclaredCategorySurvivesSqlAndResultForwarding(): void
    {
        $logger = new SpyLogger();
        $db = new SqliteConnection(':memory:');
        $runner = new SqliteStatementRunner($db, $logger);
        $result = $runner->fetchAll('SELECT * FROM missing', [], 'custom lookup', LogChannel::SUBTITLE_PLAN);

        self::assertTrue($result->isDatabaseFailure());
        self::assertSame('SubtitlePlan', $result->getCategory());
        self::assertNotEmpty($logger->entries);
        self::assertSame('SubtitlePlan', $logger->entries[0]['category']);
        $db->close();
    }
}
