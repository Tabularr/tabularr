<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V113TitleTvMazeIds;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** Verifies the step adds the TVmaze id column empty and keeps existing rows. */
final class V113TitleTvMazeIdsTest extends TestCase
{
    public function testMigrationAddsTheColumnEmptyAndIsRepeatable(): void
    {
        $db = new SqliteConnection(':memory:');
        foreach (['media_titles', 'mediamanager_titles', 'mediaserver_titles'] as $table) {
            self::assertTrue($db->exec("CREATE TABLE {$table} (id INTEGER PRIMARY KEY, tvdb_id INTEGER)"));
            self::assertTrue($db->exec("INSERT INTO {$table} (id, tvdb_id) VALUES (1, 301824)"));
        }
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        $ddl = new SchemaDdlOperations($main, $logger);

        $step = new V113TitleTvMazeIds();
        $first = $step->apply($db, $ddl, $logger);
        $second = $step->apply($db, $ddl, $logger);

        self::assertTrue($first->isSuccess(), $first->getMessage());
        self::assertTrue($second->isSuccess(), $second->getMessage());
        self::assertSame(113, $step->targetVersion());
        foreach (['media_titles', 'mediamanager_titles', 'mediaserver_titles'] as $table) {
            self::assertNull($db->querySingle("SELECT tvmaze_id FROM {$table} WHERE id = 1"), $table);
            self::assertSame(301824, $db->querySingle("SELECT tvdb_id FROM {$table} WHERE id = 1"), $table);
        }
        $db->close();
    }
}
