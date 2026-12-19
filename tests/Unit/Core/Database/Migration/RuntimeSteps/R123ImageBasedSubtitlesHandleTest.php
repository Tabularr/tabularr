<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R123ImageBasedSubtitlesHandle;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** An event of Convert Embedded Picture Subtitles to SRT Files takes the handle of Convert Embedded Image-Based Subtitles to SRT Files, and its message stays as it was written. */
final class R123ImageBasedSubtitlesHandleTest extends TestCase
{
    public function testEventsOfTheRenamedTaskTakeItsNewHandleAndKeepTheirMessages(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.events (id INTEGER PRIMARY KEY, source_tag TEXT, message TEXT)'));
        self::assertTrue($main->exec("INSERT INTO runtime.events VALUES (1, 'convert-embedded-picture-subtitles-to-srt-files', 'Read 1 picture subtitle track as text'), (2, 'library-scan', 'c')"));
        $step = new R123ImageBasedSubtitlesHandle();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(123, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());

        self::assertSame(
            'convert-embedded-image-based-subtitles-to-srt-files:Read 1 picture subtitle track as text|library-scan:c',
            $main->querySingle("SELECT group_concat(source_tag || ':' || message, '|') FROM (SELECT * FROM runtime.events ORDER BY id)"),
        );
        $main->close();
    }
}
