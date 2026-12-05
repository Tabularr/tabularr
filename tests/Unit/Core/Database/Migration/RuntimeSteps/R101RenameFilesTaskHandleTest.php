<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R101RenameFilesTaskHandle;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** An event takes the new handle of Rename Files to Episode Order, and its message stays as it was written. */
final class R101RenameFilesTaskHandleTest extends TestCase
{
    public function testEventsTakeTheRenamedHandleAndKeepTheirMessages(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.events (id INTEGER PRIMARY KEY, source_tag TEXT, message TEXT)'));
        self::assertTrue($main->exec("INSERT INTO runtime.events VALUES
            (1, 'rename-to-episode-order', 'Renamed 3 files.'), (2, 'rename-files', 'b'), (3, 'library-scan', 'c')"));
        $step = new R101RenameFilesTaskHandle();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(101, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());

        self::assertSame(
            'rename-files-to-episode-order:Renamed 3 files.|rename-files:b|library-scan:c',
            $main->querySingle("SELECT group_concat(source_tag || ':' || message, '|') FROM (SELECT * FROM runtime.events ORDER BY id)"),
        );
        $main->close();
    }
}
