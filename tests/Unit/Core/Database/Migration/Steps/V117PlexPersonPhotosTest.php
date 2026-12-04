<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V117PlexPersonPhotos;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** Checks that upgrading existing people preserves their data and accepts shared Plex keys. */
final class V117PlexPersonPhotosTest extends TestCase
{
    public function testExistingPeopleGainNullableMetadataAndANonUniqueKeyIndex(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE people (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
        $db->exec("INSERT INTO people (id, name) VALUES (1, 'First Person'), (2, 'Second Person')");
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        $ddl = new SchemaDdlOperations($library, $logger);
        $step = new V117PlexPersonPhotos();

        $result = $step->apply($db, $ddl, $logger);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(2, $db->querySingle('SELECT COUNT(*) FROM people WHERE plex_person_key IS NULL AND photo_url IS NULL'));
        self::assertSame('First Person', $db->querySingle('SELECT name FROM people WHERE id = 1'));
        self::assertTrue($db->exec("UPDATE people SET plex_person_key = 'shared-key'"));
        self::assertSame(2, $db->querySingle("SELECT COUNT(*) FROM people WHERE plex_person_key = 'shared-key'"));
        self::assertSame(0, $db->querySingle("SELECT \"unique\" FROM pragma_index_list('people') WHERE name = 'idx_people_plex_person_key'"));
        $repeat = $step->apply($db, $ddl, $logger);
        self::assertTrue($repeat->isSuccess(), $repeat->getMessage());
        $db->close();
    }
}
