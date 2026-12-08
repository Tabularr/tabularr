<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R105RenamedTaskHandles;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** An event takes the new handle of a task renamed in this version, and its message stays as it was written. */
final class R105RenamedTaskHandlesTest extends TestCase
{
    public function testEventsOfTheLockTasksTakeTheirNewHandlesAndKeepTheirMessages(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.events (id INTEGER PRIMARY KEY, source_tag TEXT, message TEXT)'));
        self::assertTrue($main->exec("INSERT INTO runtime.events VALUES
            (1, 'lock-titles-and-summaries-in-plex', 'Locked 3 titles.'), (2, 'unlock-titles-and-summaries-in-plex', 'b'), (3, 'library-scan', 'c'), (4, 'set-episode-order-in-plex', 'Set 1 series.')"));
        $step = new R105RenamedTaskHandles();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(105, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());

        self::assertSame(
            'lock-titles-and-summaries-in-media-servers:Locked 3 titles.|unlock-titles-and-summaries-in-media-servers:b|library-scan:c|set-episode-order-in-media-servers:Set 1 series.',
            $main->querySingle("SELECT group_concat(source_tag || ':' || message, '|') FROM (SELECT * FROM runtime.events ORDER BY id)"),
        );
        $main->close();
    }
}
