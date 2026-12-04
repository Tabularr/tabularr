<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V249MovePairsMatchedWhileAway;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * V249 adds `media_title_move_pairs.matched_while_away`. Every existing pair keeps 0, so each
 * is offered as it was, and applying the step twice changes nothing.
 */
final class V249MovePairsMatchedWhileAwayTest extends TestCase
{
    public function testItTargetsTwoHundredFortyNine(): void
    {
        self::assertSame(249, (new V249MovePairsMatchedWhileAway())->targetVersion());
    }

    public function testEveryExistingPairKeepsNoMatch(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $db->exec('CREATE TABLE media_title_move_pairs (id INTEGER PRIMARY KEY, media_title_id INTEGER NOT NULL, new_media_title_id INTEGER NOT NULL, found_at TEXT NOT NULL, kept_apart_at TEXT)');
        $db->exec("INSERT INTO media_title_move_pairs (media_title_id, new_media_title_id, found_at, kept_apart_at) VALUES (1, 2, '2026-11-01 00:00:00', NULL), (3, 4, '2026-11-02 00:00:00', '2026-11-03 00:00:00')");
        $step = new V249MovePairsMatchedWhileAway();

        self::assertTrue($step->apply($db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess());
        self::assertTrue($step->apply($db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess());

        self::assertSame(2, $db->querySingle('SELECT COUNT(*) FROM media_title_move_pairs WHERE matched_while_away = 0'));
        self::assertSame('2026-11-03 00:00:00', $db->querySingle('SELECT kept_apart_at FROM media_title_move_pairs WHERE id = 2'));
        $db->close();
    }
}
