<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V338ReleasedTitles;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V338ReleasedTitles.php
 *
 * V338 creates `mediamanager_released_titles` with its index, and applying it twice changes nothing.
 */
final class V338ReleasedTitlesTest extends TestCase
{
    public function testTheTableIsCreatedOnceAndKeepsItsRows(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $step = new V338ReleasedTitles();
        self::assertSame(338, $step->targetVersion());
        self::assertNotSame('', $step->describe());

        self::assertTrue($step->apply($db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess());
        $db->exec("INSERT INTO mediamanager_released_titles (media_title_id, connection_id, service, released_at) VALUES (1, 1, 'sonarr', '2026-12-15 10:00:00')");
        self::assertTrue($step->apply($db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess());

        self::assertSame(1, $db->querySingle('SELECT COUNT(*) FROM mediamanager_released_titles'));
        self::assertSame('idx_mediamanager_released_titles_connection', $db->querySingle("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'mediamanager_released_titles' AND sql IS NOT NULL"));
        $db->close();
    }
}
