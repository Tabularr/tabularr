<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R109TemporaryEpisodeTitlesHandle;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** An event of Rename Temporary Episode Names takes the handle of Rename Temporary Episode Titles, and its message stays as it was written. */
final class R109TemporaryEpisodeTitlesHandleTest extends TestCase
{
    public function testEventsOfTheRenamedTaskTakeItsNewHandleAndKeepTheirMessages(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.events (id INTEGER PRIMARY KEY, source_tag TEXT, message TEXT)'));
        self::assertTrue($main->exec("INSERT INTO runtime.events VALUES (1, 'rename-temporary-episode-names', 'Renamed 2 files.'), (2, 'library-scan', 'c')"));
        $step = new R109TemporaryEpisodeTitlesHandle();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(109, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());

        self::assertSame(
            'rename-temporary-episode-titles:Renamed 2 files.|library-scan:c',
            $main->querySingle("SELECT group_concat(source_tag || ':' || message, '|') FROM (SELECT * FROM runtime.events ORDER BY id)"),
        );
        $main->close();
    }
}
