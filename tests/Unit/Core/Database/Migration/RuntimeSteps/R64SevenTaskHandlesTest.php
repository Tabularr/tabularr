<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R64SevenTaskHandles;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** An event takes its system task's new handle, and its message stays as it was written. */
final class R64SevenTaskHandlesTest extends TestCase
{
    public function testEventsTakeTheRenamedHandlesAndKeepTheirMessages(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.events (id INTEGER PRIMARY KEY, source_tag TEXT, message TEXT)'));
        self::assertTrue($main->exec("INSERT INTO runtime.events VALUES
            (1, 'system-maintenance', 'System maintenance finished.'), (2, 'record-trash-volumes', 'b'),
            (3, 'measure-directory-sizes', 'c'), (4, 'library-scan', 'd'), (5, 'system-maintenance-x', 'e')"));
        $step = new R64SevenTaskHandles();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(64, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());

        self::assertSame(
            'prune-history-and-logs:System maintenance finished.|find-trash-folders:b|measure-folder-sizes:c|library-scan:d|system-maintenance-x:e',
            $main->querySingle("SELECT group_concat(source_tag || ':' || message, '|') FROM (SELECT * FROM runtime.events ORDER BY id)"),
        );
        $main->close();
    }
}
