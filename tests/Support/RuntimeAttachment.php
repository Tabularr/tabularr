<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use PHPUnit\Framework\Assert;

/**
 * Attaches an in-memory runtime database to a test connection that has none, with the title tag
 * history table, because every change to a title's tags writes its history there.
 */
final class RuntimeAttachment
{
    public static function ensure(SqliteConnection $db): void
    {
        $names = $db->query('PRAGMA database_list');
        Assert::assertNotFalse($names);
        $attached = false;
        while (($row = $names->fetchArray(SQLITE3_ASSOC)) !== false) {
            $attached = $attached || $row['name'] === 'runtime';
        }
        $names->finalize();
        if (!$attached) {
            Assert::assertTrue($db->exec("ATTACH DATABASE ':memory:' AS runtime"), $db->lastErrorMsg());
        }
        foreach (RuntimeSchema::titleTagChangeStatements() as $statement) {
            Assert::assertTrue($db->exec($statement), $db->lastErrorMsg());
        }
    }
}
