<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database\Migration;

use App\Core\Database\BuiltQuery;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\Schema\GeneralSearchIndexSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Core\Utils\TitleNormalizer;
use App\Web\Query\GeneralSearchNames;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MigrationV81Fixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Pins that a library from the oldest schema an upgrade starts at reaches the current one with
 * every search index holding exactly the rows of its table, and that the index follows the
 * writes made after it.
 */
final class GeneralSearchIndexMigrationTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** Names with odd letters, marks and separators, each in a title, an entry and a person. */
    private const array NAMES = ['Amélie', "Ame\u{0301}lie", 'ŁÓDŹ', '東京物語', 'Spider-Man: Homecoming', 'O\'Brien & Sons', 'straße', '¿Qué?', 'Ǆungla', 'x265.1080p'];

    public function testAnOldLibraryReachesTheCurrentSchemaWithEveryIndexMatchingItsTable(): void
    {
        $db = $this->migratedFromV81();

        foreach (GeneralSearchIndexSchema::tableNames() as $table) {
            self::assertTrue($db->exec("INSERT INTO {$table}({$table}, rank) VALUES ('integrity-check', 1)"), $table . ': ' . $db->lastErrorMsg());
        }
        self::assertSame(count(self::NAMES), (int) $db->querySingle('SELECT count(*) FROM fts5_search_titles'));
        self::assertSame(count(self::NAMES), (int) $db->querySingle('SELECT count(*) FROM fts5_search_entries'));
        self::assertSame(count(self::NAMES), (int) $db->querySingle('SELECT count(*) FROM fts5_search_people'));
        self::assertSame([1, 2], $this->ids($db, GeneralSearchNames::titlesHolding('title_normalized : (' . GeneralSearchNames::expression(TitleNormalizer::normalize('amélie')) . ')', 10)), 'Both Unicode forms fold to one name.');
        self::assertSame([4], $this->ids($db, GeneralSearchNames::entriesHolding(GeneralSearchNames::expression('東京物語'), 10)));
        self::assertSame([5], $this->ids($db, GeneralSearchNames::peopleHolding(GeneralSearchNames::expression('homecoming'), 10)));
    }

    public function testTheIndexFollowsRenamesDeletesAndAMergeAfterTheUpgrade(): void
    {
        $db = $this->migratedFromV81();
        self::assertTrue($db->exec("UPDATE media_titles SET title = 'Renamed', title_normalized = 'renamed' WHERE id = 2"));
        self::assertTrue($db->exec("UPDATE media_entries SET name = 'Renamed entry' WHERE id = 3"));
        self::assertTrue($db->exec("UPDATE people SET name = 'Renamed person' WHERE id = 6"));
        // A merge moves one title's entries to another and deletes it.
        self::assertTrue($db->exec('PRAGMA foreign_keys = OFF'));
        self::assertTrue($db->exec('UPDATE media_volumes SET media_title_id = 1, number = 2 WHERE media_title_id = 7'), $db->lastErrorMsg());
        self::assertTrue($db->exec('UPDATE media_entries SET media_title_id = 1 WHERE media_title_id = 7'));
        self::assertTrue($db->exec('DELETE FROM media_titles WHERE id = 7'));
        self::assertTrue($db->exec('DELETE FROM people WHERE id = 8'));
        self::assertTrue($db->exec('DELETE FROM media_entries WHERE id = 9'));

        foreach (GeneralSearchIndexSchema::tableNames() as $table) {
            self::assertTrue($db->exec("INSERT INTO {$table}({$table}, rank) VALUES ('integrity-check', 1)"), $table . ': ' . $db->lastErrorMsg());
        }
        self::assertSame([2], $this->ids($db, GeneralSearchNames::titlesHolding('title_normalized : ("renamed"*)', 10)));
        $merged = GeneralSearchNames::expression(TitleNormalizer::normalize(self::NAMES[6]));
        self::assertSame([], $this->ids($db, GeneralSearchNames::titlesHolding('title_normalized : (' . $merged . ')', 10)), 'The title merged away is gone.');
        self::assertSame([7], $this->ids($db, GeneralSearchNames::entriesHolding(GeneralSearchNames::expression(self::NAMES[6]), 10)), 'Its entry stays, under the title it moved to.');
        self::assertSame([], $this->ids($db, GeneralSearchNames::peopleHolding(GeneralSearchNames::expression('que'), 10)));
        self::assertSame([], $this->ids($db, GeneralSearchNames::entriesHolding(GeneralSearchNames::expression(TitleNormalizer::normalize(self::NAMES[8])), 10)));
    }

    private function migratedFromV81(): SqliteConnection
    {
        $root = $this->createTemporaryDirectory('search-index-migration');
        $db = new SqliteConnection($root . '/tabularr.db');
        MigrationV81Fixture::load($db);
        foreach (self::NAMES as $index => $name) {
            $id = $index + 1;
            $statement = $db->prepare(
                "INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
                 VALUES (:id, :name, :normalized, :path, 'series', '2026-01-01', '2026-01-01')",
            );
            self::assertNotFalse($statement);
            $statement->bindValue(':id', $id, SQLITE3_INTEGER);
            $statement->bindValue(':name', $name, SQLITE3_TEXT);
            $statement->bindValue(':normalized', TitleNormalizer::normalize($name), SQLITE3_TEXT);
            $statement->bindValue(':path', '/tv/' . $id, SQLITE3_TEXT);
            self::assertNotFalse($statement->execute());
            self::assertTrue($db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES ({$id}, {$id}, 1, '2026-01-01', '2026-01-01')"));
            $entry = $db->prepare("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, created_at, updated_at) VALUES (:id, :id, :id, 1, :name, '2026-01-01', '2026-01-01')");
            $person = $db->prepare("INSERT INTO people (id, name, created_at, updated_at) VALUES (:id, :name, '2026-01-01', '2026-01-01')");
            foreach ([$entry, $person] as $insert) {
                self::assertNotFalse($insert);
                $insert->bindValue(':id', $id, SQLITE3_INTEGER);
                $insert->bindValue(':name', $name, SQLITE3_TEXT);
                self::assertNotFalse($insert->execute());
            }
        }
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $main->method('getDatabasePath')->willReturn($root . '/tabularr.db');
        $logger = new SpyLogger();
        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $main,
            $logger,
            new RuntimeDatabase($logger, $root),
            new CacheSchema($logger),
            new MigrationState($root . '/migration.json'),
            new MigrationLock($root . '/migration.lock'),
        ))->migrate();
        self::assertSame(SchemaMigrator::SCHEMA_VERSION, (int) $db->querySingle('PRAGMA user_version'));

        return $db;
    }

    /** @return list<int> */
    private function ids(SqliteConnection $db, BuiltQuery $query): array
    {
        $statement = $db->prepare($query->sql);
        self::assertNotFalse($statement);
        foreach ($query->bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $result = $statement->execute();
        self::assertNotFalse($result);
        $ids = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $ids[] = RowCast::int($row[0] ?? null);
        }
        sort($ids);

        return $ids;
    }
}
