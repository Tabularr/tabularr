<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R59TaskHandles;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** An event takes its system task's new handle, and its message stays as it was written. */
final class R59TaskHandlesTest extends TestCase
{
    public function testEventsTakeTheRenamedHandlesAndKeepTheirMessages(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.events (id INTEGER PRIMARY KEY, source_tag TEXT, message TEXT)'));
        self::assertTrue($main->exec("INSERT INTO runtime.events VALUES
            (1, 'system-mediainfo-sync', 'a'), (2, 'system-library-stats', 'Started ''System: Library Stats''.'), (3, 'system-install-update', 'c'), (4, 'library-scan', 'd')"));
        $step = new R59TaskHandles();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(59, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());

        self::assertSame(
            "sync-mediainfo:a|update-library-statistics:Started 'System: Library Stats'.|install-update:c|library-scan:d",
            $main->querySingle("SELECT group_concat(source_tag || ':' || message, '|') FROM (SELECT * FROM runtime.events ORDER BY id)"),
        );
        $main->close();
    }
}
