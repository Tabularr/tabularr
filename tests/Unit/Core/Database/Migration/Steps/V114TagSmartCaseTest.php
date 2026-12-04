<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V114TagSmartCase;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The setting rename preserves enabled and disabled choices without retaining the old column. */
final class V114TagSmartCaseTest extends TestCase
{
    public function testMigrationPreservesEachConnectionsCaseOption(): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec('CREATE TABLE tag_sync_connections (connection_id INTEGER PRIMARY KEY, title_case INTEGER NOT NULL)'));
        self::assertTrue($db->exec('INSERT INTO tag_sync_connections VALUES (7, 1), (8, 0)'));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);

        $result = (new V114TagSmartCase())->apply($db, new SchemaDdlOperations($main, $logger), $logger);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $db->querySingle('SELECT smart_case FROM tag_sync_connections WHERE connection_id = 7'));
        self::assertSame(0, $db->querySingle('SELECT smart_case FROM tag_sync_connections WHERE connection_id = 8'));
        self::assertSame(0, $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('tag_sync_connections') WHERE name = 'title_case'"));
        $db->close();
    }
}
