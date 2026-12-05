<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R94KeptFolderViews;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Database/Migration/RuntimeSteps/R94KeptFolderViews.php
 *
 * The step creates the three tables of the kept Folder views as a fresh runtime.db has them, and a
 * second run changes nothing.
 */
final class R94KeptFolderViewsTest extends TestCase
{
    public function testTheStepCreatesTheTablesAFreshRuntimeDatabaseHas(): void
    {
        $fresh = new SqliteConnection(':memory:');
        self::assertTrue($fresh->exec("ATTACH DATABASE ':memory:' AS runtime"));
        (new RuntimeSchema())->ensure($fresh);
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R94KeptFolderViews();
        self::assertSame(94, $step->targetVersion());

        foreach ([1, 2] as $run) {
            self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess(), 'Run ' . $run);
            self::assertSame(self::tables($fresh), self::tables($main), 'Run ' . $run);
        }
        $fresh->close();
        $main->close();
    }

    /** @return list<string> */
    private static function tables(SqliteConnection $db): array
    {
        $tables = [];
        $result = $db->query("SELECT name, sql FROM runtime.sqlite_master WHERE tbl_name IN ('cache_folder_views', 'cache_folder_view_dirs', 'cache_folder_view_members') ORDER BY name");
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            // An index SQLite makes for a UNIQUE or PRIMARY KEY constraint has no SQL of its own.
            $sql = is_string($row['sql']) ? $row['sql'] : '';
            self::assertIsString($row['name']);
            $tables[] = $row['name'] . ' ' . $sql;
        }

        return $tables;
    }
}
