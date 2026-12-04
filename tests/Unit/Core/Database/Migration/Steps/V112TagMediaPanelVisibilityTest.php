<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V112TagMediaPanelVisibility;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** Verifies visibility defaults preserve existing tags and connection settings. */
final class V112TagMediaPanelVisibilityTest extends TestCase
{
    public function testMigrationKeepsExistingRowsShownAndAllowsHidden(): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY)'));
        self::assertTrue($db->exec('CREATE TABLE tag_sync_connections (connection_id INTEGER PRIMARY KEY)'));
        self::assertTrue($db->exec('INSERT INTO tags VALUES (1)'));
        self::assertTrue($db->exec('INSERT INTO tag_sync_connections VALUES (7)'));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);

        $result = (new V112TagMediaPanelVisibility())->apply($db, new SchemaDdlOperations($main, $logger), $logger);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $db->querySingle('SELECT show_in_media_panel FROM tags WHERE id = 1'));
        self::assertSame(1, $db->querySingle('SELECT show_in_media_panel FROM tag_sync_connections WHERE connection_id = 7'));
        self::assertTrue($db->exec('UPDATE tags SET show_in_media_panel = 0 WHERE id = 1'));
        self::assertSame(0, $db->querySingle('SELECT show_in_media_panel FROM tags WHERE id = 1'));
        $db->close();
    }
}
