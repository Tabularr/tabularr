<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Artwork;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Library\Artwork\TitleAgeRepository;
use PHPUnit\Framework\TestCase;

/** The newest title is the one that joined the library last, as the Recently Added strip orders them. */
final class TitleAgeRepositoryTest extends TestCase
{
    public function testTitlesAreReadByTheDateTheyWereAdded(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY, added_at INTEGER)');
        $db->exec('INSERT INTO media_titles VALUES (1, 900), (2, NULL), (3, 500), (4, 900), (5, 700)');
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($db);
        $titles = new TitleAgeRepository($database, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));

        self::assertSame([4, 1, 5, 3, 2], $titles->newestFirst()->getValue());

        $db->exec('DROP TABLE media_titles');
        self::assertTrue($titles->newestFirst()->isFailure());
    }
}
