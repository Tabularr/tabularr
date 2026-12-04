<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V257ProviderDetailRows;
use App\Core\Database\Schema\ProviderDetailSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The step adds the Detailed tables and the two name columns, leaves every existing name as it
 * was with the new columns empty, and runs a second time without harm. A Detailed row goes with
 * the provider row it hangs off.
 */
final class V257ProviderDetailRowsTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->db->exec('CREATE TABLE metadataprovider_titles (id INTEGER PRIMARY KEY AUTOINCREMENT, media_title_id INTEGER NOT NULL, connection_id INTEGER NOT NULL)');
        $this->db->exec("CREATE TABLE media_title_names (id INTEGER PRIMARY KEY AUTOINCREMENT, media_title_id INTEGER NOT NULL, connection_id INTEGER,
            kind TEXT NOT NULL, language TEXT, name TEXT NOT NULL, name_normalized TEXT NOT NULL)");
        $this->db->exec("INSERT INTO media_title_names (media_title_id, connection_id, kind, language, name, name_normalized) VALUES (1, 4, 'alternate', 'German', 'Der Name', 'der name')");
        $this->db->exec('INSERT INTO metadataprovider_titles (media_title_id, connection_id) VALUES (1, 4), (2, 4)');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAddsTheTablesAndLeavesEveryNameAsItWas(): void
    {
        $this->apply();
        $this->apply();

        $tables = [];
        $result = $this->db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'metadataprovider_%' AND name != 'metadataprovider_titles' ORDER BY name");
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $tables[] = $row['name'];
        }
        $expected = ProviderDetailSchema::TABLES;
        sort($expected);
        self::assertSame($expected, $tables);

        $name = $this->db->querySingle('SELECT kind, language, name, country, name_kind FROM media_title_names', true);
        self::assertSame(['kind' => 'alternate', 'language' => 'German', 'name' => 'Der Name', 'country' => null, 'name_kind' => null], $name);
    }

    public function testADetailedRowGoesWithItsProviderRow(): void
    {
        $this->apply();
        $this->db->exec("INSERT INTO metadataprovider_releases (provider_title_id, position, country, release_date, release_kind) VALUES (1, 0, 'US', '1999-10-15', 3), (2, 0, 'GB', '1999-11-12', 3)");
        $this->db->exec("INSERT INTO metadataprovider_links (provider_title_id, official_site) VALUES (1, 'https://example.com/')");

        $this->db->exec('DELETE FROM metadataprovider_titles WHERE id = 1');

        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM metadataprovider_releases'));
        self::assertSame('GB', $this->db->querySingle('SELECT country FROM metadataprovider_releases'));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM metadataprovider_links'));
    }

    private function apply(): void
    {
        self::assertSucceeded((new V257ProviderDetailRows())->apply($this->db, $this->ddl(), self::createStub(LoggerInterface::class)));
    }

    private function ddl(): SchemaDdlOperations
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return new SchemaDdlOperations($main, self::createStub(LoggerInterface::class));
    }
}
