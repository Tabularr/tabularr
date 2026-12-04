<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R56ScanActionHandles;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** An event takes the renamed task's handle, and its message stays as it was written. */
final class R56ScanActionHandlesTest extends TestCase
{
    public function testEventsTakeTheRenamedHandlesAndKeepTheirMessages(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.events (id INTEGER PRIMARY KEY, source_tag TEXT, message TEXT)'));
        self::assertTrue($main->exec("INSERT INTO runtime.events VALUES
            (1, 'rescan-in-media-servers', 'a'), (2, 'update-from-plex', 'Started ''Update from Plex''.'), (3, 'update-mediainfo', 'c'), (4, 'library-scan', 'd')"));
        $step = new R56ScanActionHandles();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(56, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());

        self::assertSame(
            "ask-connections-to-rescan:a|get-latest-from-plex:Started 'Update from Plex'.|re-read-mediainfo:c|library-scan:d",
            $main->querySingle("SELECT group_concat(source_tag || ':' || message, '|') FROM (SELECT * FROM runtime.events ORDER BY id)"),
        );
        $main->close();
    }
}
