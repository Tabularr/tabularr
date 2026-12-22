<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R129SubtitleTaskPairHandles;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** An event of a renamed subtitle task takes the handle of the task's new label, and its message stays as it was written. */
final class R129SubtitleTaskPairHandlesTest extends TestCase
{
    public function testEventsOfTheRenamedTaskTakeItsNewHandleAndKeepTheirMessages(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.events (id INTEGER PRIMARY KEY, source_tag TEXT, message TEXT)'));
        self::assertTrue($main->exec("INSERT INTO runtime.events VALUES (1, 'convert-embedded-image-based-subtitles-to-srt-files', 'a'), (2, 'convert-embedded-ass-to-srt', 'b'), (3, 'library-scan', 'c')"));
        $step = new R129SubtitleTaskPairHandles();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(129, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());

        self::assertSame(
            'add-srt-files-from-image-based-subtitles:a|convert-ass-subtitles-to-srt-tracks:b|library-scan:c',
            $main->querySingle("SELECT group_concat(source_tag || ':' || message, '|') FROM (SELECT * FROM runtime.events ORDER BY id)"),
        );
        $main->close();
    }
}
