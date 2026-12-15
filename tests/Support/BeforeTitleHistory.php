<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\Migration\Steps\V331TitleMergeAndHistory;
use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\Assert;

/**
 * Takes the Title History's triggers off a freshly built database, as it was before
 * {@see V331TitleMergeAndHistory}, so a test of an older step can drop a column of a table they
 * read, which SQLite refuses while a trigger names the table's columns.
 */
final class BeforeTitleHistory
{
    public static function main(SqliteConnection $db): void
    {
        $result = $db->query("SELECT name FROM sqlite_master WHERE type = 'trigger' AND name LIKE 'title_history_%'");
        Assert::assertNotFalse($result, $db->lastErrorMsg());
        $names = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $names[] = RowCast::string($row[0] ?? null);
        }
        $result->finalize();
        Assert::assertNotSame([], $names, 'The fresh database has no Title History triggers to take off.');
        foreach ($names as $name) {
            /* sql-identifier: the names sqlite_master gives for the Title History's triggers */
            Assert::assertTrue($db->exec('DROP TRIGGER ' . $name), $db->lastErrorMsg());
        }
    }
}
