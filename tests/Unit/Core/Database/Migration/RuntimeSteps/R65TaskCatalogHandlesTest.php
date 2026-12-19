<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R65TaskCatalogHandles;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * An event a renamed task wrote under its former handle takes the new handle, so the Events
 * page shows it under the source the new ones carry, and an event of any other source keeps
 * its own.
 */
final class R65TaskCatalogHandlesTest extends TestCase
{
    public function testAnEventOfARenamedTaskTakesTheNewHandleAndTheOthersKeepTheirs(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.events (id INTEGER PRIMARY KEY, source_tag TEXT, message TEXT)'));
        self::assertTrue($main->exec("INSERT INTO runtime.events (source_tag, message) VALUES
            ('sync-recent-changes', 'Sync Recent Changes read 3 changes.'),
            ('shorten-filenames', 'Shortened 2 names.'),
            ('add-locking-tags', 'Tagged 4 titles.'),
            ('task-worker', 'Started.')"));
        $step = new R65TaskCatalogHandles();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(65, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());

        $rows = [];
        $result = $main->query('SELECT source_tag, message FROM runtime.events ORDER BY id');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = $row;
        }
        self::assertSame([
            ['get-recent-changes-from-managers-and-servers', 'Sync Recent Changes read 3 changes.'],
            ['shorten-long-filenames', 'Shortened 2 names.'],
            ['add-release-group-tags', 'Tagged 4 titles.'],
            ['task-worker', 'Started.'],
        ], $rows, 'An event keeps the message it was written with.');
        $main->close();
    }
}
