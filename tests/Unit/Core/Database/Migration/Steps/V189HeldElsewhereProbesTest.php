<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V189HeldElsewhereProbes;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * V189 adds `mediamanager_title_probes.held_by_media_title_id` and its index, and every row it
 * finds stays a plain no match. Applying it twice changes nothing.
 */
final class V189HeldElsewhereProbesTest extends TestCase
{
    public function testItTargetsOneHundredEightyEight(): void
    {
        self::assertSame(189, (new V189HeldElsewhereProbes())->targetVersion());
    }

    public function testExistingRowsStayPlainNoMatches(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $ddl = new SchemaDdlOperations($main, $logger);
        self::assertTrue($db->exec(
            "CREATE TABLE mediamanager_title_probes (media_title_id INTEGER PRIMARY KEY, probed_at TEXT NOT NULL);
             INSERT INTO mediamanager_title_probes VALUES (7, '2026-11-17 10:00:00');",
        ));
        $step = new V189HeldElsewhereProbes();

        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());

        $row = $db->querySingle('SELECT media_title_id, held_by_media_title_id FROM mediamanager_title_probes', true);
        self::assertSame(['media_title_id' => 7, 'held_by_media_title_id' => null], $row);
        self::assertSame(1, $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'idx_mediamanager_title_probes_held_by'"));
        $db->close();
    }
}
