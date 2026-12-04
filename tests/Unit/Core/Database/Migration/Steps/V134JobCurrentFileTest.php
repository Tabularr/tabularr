<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V134JobCurrentFile;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The file-in-flight migration keeps existing jobs and can run again after a partial application. */
final class V134JobCurrentFileTest extends TestCase
{
    public function testAddsAnEmptyCurrentFileAndKeepsExistingRows(): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec("CREATE TABLE jobs(id INTEGER PRIMARY KEY, status TEXT); INSERT INTO jobs VALUES (1, 'running')"));
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $ddl = new SchemaDdlOperations($main, $logger);
        $step = new V134JobCurrentFile();

        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        self::assertTrue($ddl->columnExists('jobs', 'current_media_file_id'));
        self::assertSame('running', $db->querySingle('SELECT status FROM jobs'));
        self::assertNull($db->querySingle('SELECT current_media_file_id FROM jobs'));
        $db->close();
    }
}
