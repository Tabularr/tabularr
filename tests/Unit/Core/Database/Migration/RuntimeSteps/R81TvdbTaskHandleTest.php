<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R81TvdbTaskHandle;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** An event takes the new handle of Get Latest from TVDB, and its message stays as it was written. */
final class R81TvdbTaskHandleTest extends TestCase
{
    public function testEventsTakeTheRenamedHandleAndKeepTheirMessages(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.events (id INTEGER PRIMARY KEY, source_tag TEXT, message TEXT)'));
        self::assertTrue($main->exec("INSERT INTO runtime.events VALUES
            (1, 'get-latest-from-thetvdb', 'TheTVDB did not answer.'), (2, 'get-latest-from-tmdb', 'b'), (3, 'library-scan', 'c')"));
        $step = new R81TvdbTaskHandle();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(81, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());

        self::assertSame(
            'get-latest-from-tvdb:TheTVDB did not answer.|get-latest-from-tmdb:b|library-scan:c',
            $main->querySingle("SELECT group_concat(source_tag || ':' || message, '|') FROM (SELECT * FROM runtime.events ORDER BY id)"),
        );
        $main->close();
    }
}
