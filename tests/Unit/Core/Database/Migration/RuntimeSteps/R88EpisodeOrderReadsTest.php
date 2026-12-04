<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R88EpisodeOrderReads;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The step creates the two tables of the kept Set Episode Order in Plex reads, they start empty,
 * a second run keeps what they hold, and each keeps one row per series or listing.
 */
final class R88EpisodeOrderReadsTest extends TestCase
{
    public function testTheStepCreatesBothTablesOnce(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R88EpisodeOrderReads();
        self::assertSame(88, $step->targetVersion());

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertSame(0, $main->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_order_reads'), 'the reads start empty');
        self::assertSame(0, $main->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_order_listings'), 'the listings start empty');
        self::assertTrue($main->exec("INSERT INTO runtime.mediaserver_order_reads (connection_id, media_title_id, server_id, fingerprint, remote_ids, read_at, shows_json, episodes_json) VALUES (2, 7, 'a', 'f', '900', 1, '[]', '{}')"));
        self::assertTrue($main->exec("INSERT INTO runtime.mediaserver_order_listings VALUES (2, 'abc', 'tmdbAiring', 1, '[]')"));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_order_reads'), 'a second run keeps the reads');
        self::assertSame('{}', $main->querySingle('SELECT summaries_json FROM runtime.mediaserver_order_reads'), 'a read starts with no summary');
        self::assertFalse(@$main->exec("INSERT INTO runtime.mediaserver_order_reads (connection_id, media_title_id, server_id, fingerprint, remote_ids, read_at, shows_json, episodes_json) VALUES (2, 7, 'b', 'g', '900', 2, '[]', '{}')"), 'one read per series and connection');
        self::assertFalse(@$main->exec("INSERT INTO runtime.mediaserver_order_listings VALUES (2, 'abc', 'tmdbAiring', 2, '[]')"), 'one listing per show and order');
        $main->close();
    }
}
