<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\SqliteConnection;
use PHPUnit\Framework\Assert;

/**
 * Builds a database at schema v81, the migration floor, from the schema of a real v81 install.
 *
 * The schema is `tests/Fixtures/Schema/main-v81.sql`, read off a database that was walked
 * forward through every step rather than built fresh, so it carries the column order and the
 * appended columns a real upgrade meets. It holds no rows.
 */
final class MigrationV81Fixture
{
    public const int VERSION = 81;

    /** Creates the v81 schema on an empty connection and stamps it v81. */
    public static function load(SqliteConnection $db): void
    {
        $sql = file_get_contents(dirname(__DIR__) . '/Fixtures/Schema/main-v81.sql');
        Assert::assertIsString($sql, 'The v81 schema fixture is readable.');
        Assert::assertTrue($db->exec($sql), 'The v81 schema fixture loads: ' . $db->lastErrorMsg());
        Assert::assertTrue($db->exec('PRAGMA user_version = ' . self::VERSION));
    }
}
