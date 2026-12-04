<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V171MediaManagerOwedPaths;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** V171 creates `mediamanager_owed_paths` with its lookup index, and applying it twice changes nothing. */
final class V171MediaManagerOwedPathsTest extends TestCase
{
    public function testItTargetsOneHundredSeventyOne(): void
    {
        self::assertSame(171, (new V171MediaManagerOwedPaths())->targetVersion());
    }

    public function testTheTableAndItsIndexAreCreatedOnce(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $step = new V171MediaManagerOwedPaths();

        self::assertTrue($step->apply($db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess());
        $db->exec("INSERT INTO mediamanager_owed_paths (media_title_id, connection_id, remote_id, from_path, owed_at) VALUES (1, 1, '5', '/tv/Old', '2026-11-11 10:00:00')");
        self::assertTrue($step->apply($db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess());

        self::assertSame(1, $db->querySingle('SELECT COUNT(*) FROM mediamanager_owed_paths'));
        self::assertSame('idx_mediamanager_owed_paths_remote', $db->querySingle("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'mediamanager_owed_paths' AND sql IS NOT NULL"));
        $db->close();
    }
}
