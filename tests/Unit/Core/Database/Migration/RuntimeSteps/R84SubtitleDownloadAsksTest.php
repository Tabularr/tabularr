<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R84SubtitleDownloadAsks;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;

/**
 * The step creates the table of the subtitles a New Subtitles page asked the background to read,
 * it starts empty, and a second run changes nothing.
 */
final class R84SubtitleDownloadAsksTest extends TestCase
{
    public function testTheStepCreatesTheAskTableOnce(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R84SubtitleDownloadAsks();
        self::assertSame(84, $step->targetVersion());

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertSame(0, $main->querySingle('SELECT COUNT(*) FROM runtime.media_subtitle_download_asks'), 'the table starts empty');
        self::assertTrue($main->exec("INSERT INTO runtime.media_subtitle_download_asks VALUES (7, '2026-12-01 00:00:00')"));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.media_subtitle_download_asks'), 'a second run keeps the rows');
        $columns = [];
        $info = $main->query('PRAGMA runtime.table_info(media_subtitle_download_asks)');
        self::assertNotFalse($info);
        while ($row = $info->fetchArray(SQLITE3_ASSOC)) {
            $columns[] = RowCast::string($row['name']);
        }
        $info->finalize();
        self::assertSame(['new_subtitle_id', 'asked_at'], $columns);
        self::assertFalse(@$main->exec("INSERT INTO runtime.media_subtitle_download_asks VALUES (7, '2026-12-01 00:00:01')"), 'one row per New Subtitles row');
        $main->close();
    }
}
