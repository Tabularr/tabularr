<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\Migration\Steps\V282EpisodeOrderGroups;
use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\Assert;

/**
 * Takes the stored Episodes groups that {@see V282EpisodeOrderGroups} adds out of a freshly built
 * database, so a test of an older step can drop a column that one of its triggers reads, which
 * SQLite refuses while the trigger exists.
 */
final class BeforeEpisodeOrderGroups
{
    public static function main(SqliteConnection $db): void
    {
        $result = $db->query("SELECT name FROM sqlite_master WHERE type = 'trigger' AND name LIKE 'cache\\_episode\\_order\\_groups\\_%' ESCAPE '\\'");
        Assert::assertNotFalse($result, $db->lastErrorMsg());
        $names = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $names[] = RowCast::string($row['name'] ?? null);
        }
        $result->finalize();
        Assert::assertNotSame([], $names, 'A fresh database has the triggers of the stored Episodes groups.');
        foreach ($names as $name) {
            Assert::assertTrue($db->exec('DROP TRIGGER ' . $name), $db->lastErrorMsg());
        }
        Assert::assertTrue($db->exec('DROP TABLE cache_episode_order_groups'), $db->lastErrorMsg());
        Assert::assertTrue($db->exec('DROP TABLE cache_episode_order_group_marks'), $db->lastErrorMsg());
    }
}
