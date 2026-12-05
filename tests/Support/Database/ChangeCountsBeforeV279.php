<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use App\Core\Database\Migration\Steps\V279TableChangeCounts;
use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\Assert;

/**
 * Drops the triggers that count each table's changes, and those of the change journal that V292,
 * V295, and V297 add, from a freshly built database, so a test of a step older than
 * {@see V279TableChangeCounts} meets its tables without them, as that step was written against. A
 * trigger whose `WHEN` compares a column's old and new value names that column, so SQLite refuses
 * to drop the column while the trigger is there.
 */
final class ChangeCountsBeforeV279
{
    public static function main(SqliteConnection $db): void
    {
        $result = $db->query("SELECT name FROM sqlite_master WHERE type = 'trigger' AND (name LIKE 'app\\_table\\_changes\\_%' ESCAPE '\\' OR name LIKE 'media\\_changes\\_%' ESCAPE '\\')");
        Assert::assertNotFalse($result, $db->lastErrorMsg());
        $names = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $names[] = RowCast::string($row[0]);
        }
        $result->finalize();
        foreach ($names as $name) {
            Assert::assertTrue($db->exec('DROP TRIGGER "' . $name . '"'), $db->lastErrorMsg());
        }
    }
}
