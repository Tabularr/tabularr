<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R52LibraryFillsPerConnection;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Core\Database\Migration\LibraryFillFixture;

/**
 * A library a scan settled stays settled for each media server that serves it and holds one of
 * its titles, with its time and open stamp, and a media manager that holds a title of a library
 * bound to it is recorded as having filled it. A connection that holds no title of a library it
 * serves is left for the next plain scan to fill.
 */
final class R52LibraryFillsPerConnectionTest extends TestCase
{
    public function testEachServingConnectionThatHoldsATitleKeepsTheLibraryFilled(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        LibraryFillFixture::create($main);
        self::assertTrue($main->exec('CREATE TABLE runtime.mediaserver_library_fills (library_id INTEGER NOT NULL PRIMARY KEY, filled_at TEXT NOT NULL, open_since TEXT) WITHOUT ROWID'));
        self::assertTrue($main->exec("INSERT INTO runtime.mediaserver_library_fills VALUES (1, '2026-11-01 00:00:00', '2026-11-02 00:00:00'), (2, '2026-11-01 00:00:00', NULL)"));
        $step = new R52LibraryFillsPerConnection();

        self::assertSame(52, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame([[1, 1]], LibraryFillFixture::rows($main, 'mediaserver_library_fills'), 'Jellyfin and the empty library hold no title');
        self::assertSame('2026-11-01 00:00:00|2026-11-02 00:00:00', $main->querySingle("SELECT filled_at || '|' || open_since FROM runtime.mediaserver_library_fills"), 'the time and the open stamp carry over');
        self::assertSame([[1, 3]], LibraryFillFixture::rows($main, 'mediamanager_library_fills'));
        self::assertSame(0, (int) $main->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE name = 'mediaserver_library_fills_r51'"));

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess(), 'a second run finds the new shape and changes nothing');
        self::assertSame([[1, 1]], LibraryFillFixture::rows($main, 'mediaserver_library_fills'));
        $main->close();
    }

    /** A library no scan settled stays unsettled for every server. */
    public function testALibraryNoScanSettledStaysUnsettled(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        LibraryFillFixture::create($main);
        self::assertTrue($main->exec('CREATE TABLE runtime.mediaserver_library_fills (library_id INTEGER NOT NULL PRIMARY KEY, filled_at TEXT NOT NULL, open_since TEXT) WITHOUT ROWID'));

        self::assertTrue((new R52LibraryFillsPerConnection())->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame([], LibraryFillFixture::rows($main, 'mediaserver_library_fills'));
        $main->close();
    }
}
