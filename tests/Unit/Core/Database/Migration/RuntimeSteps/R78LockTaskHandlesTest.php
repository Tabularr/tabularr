<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R78LockTaskHandles;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** An event takes its lock task's new handle, and its message stays as it was written. */
final class R78LockTaskHandlesTest extends TestCase
{
    public function testEventsTakeTheRenamedHandlesAndKeepTheirMessages(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.events (id INTEGER PRIMARY KEY, source_tag TEXT, message TEXT)'));
        self::assertTrue($main->exec("INSERT INTO runtime.events VALUES
            (1, 'lock-episode-titles-and-summaries-in-plex', 'Locked.'), (2, 'unlock-episode-titles-and-summaries-in-plex', 'b'),
            (3, 'library-scan', 'c')"));
        $step = new R78LockTaskHandles();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(78, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());

        self::assertSame(
            'lock-titles-and-summaries-in-plex:Locked.|unlock-titles-and-summaries-in-plex:b|library-scan:c',
            $main->querySingle("SELECT group_concat(source_tag || ':' || message, '|') FROM (SELECT * FROM runtime.events ORDER BY id)"),
        );
        $main->close();
    }
}
