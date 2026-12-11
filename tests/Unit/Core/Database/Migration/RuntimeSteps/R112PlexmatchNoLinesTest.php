<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSchemaMigrator;
use App\Core\Database\Migration\RuntimeSteps\R112PlexmatchNoLines;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The step creates the table of the series a run of Write .plexmatch Files found no line for, it
 * starts empty, a second run keeps what it holds, and it keeps one row per series and connection.
 */
final class R112PlexmatchNoLinesTest extends TestCase
{
    public function testTheStepCreatesTheTableOnce(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R112PlexmatchNoLines();
        self::assertSame(112, $step->targetVersion());
        self::assertSame(112, RuntimeSchemaMigrator::SCHEMA_VERSION);

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertSame(0, $main->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_plexmatch_no_lines'), 'the table starts empty');
        $row = "INSERT INTO runtime.mediaserver_plexmatch_no_lines (media_title_id, connection_id, cause, order_name, fingerprint, found_at) VALUES (7, 2, 'taken_shown_right', 'TMDB Aired', 'abc', '2026-12-11 18:00:00')";
        self::assertTrue($main->exec($row));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_plexmatch_no_lines'), 'a second run keeps the rows');
        self::assertFalse(@$main->exec($row), 'one row per series and connection');
        $main->close();
    }
}
