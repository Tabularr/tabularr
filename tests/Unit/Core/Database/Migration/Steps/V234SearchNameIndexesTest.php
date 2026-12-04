<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V234SearchNameIndexes;
use App\Core\Database\Schema\GeneralSearchIndexSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationFailureConnection;

/** V234 adds the name indexes the top search reads from. Applying it twice changes nothing more. */
final class V234SearchNameIndexesTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY, title_normalized TEXT, kind TEXT, release_year INTEGER, artist TEXT)');
        $this->db->exec('CREATE TABLE media_title_names (id INTEGER PRIMARY KEY, media_title_id INTEGER, name_normalized TEXT)');
        $this->db->exec('CREATE TABLE media_entries (id INTEGER PRIMARY KEY, name TEXT)');
    }

    public function testItAddsEveryNameIndexOnce(): void
    {
        self::assertSame(234, (new V234SearchNameIndexes())->targetVersion());
        self::assertTrue($this->run234());
        self::assertTrue($this->run234());

        self::assertSame(
            [
                'idx_media_entries_search_name', 'idx_media_title_names_search_name',
                'idx_media_titles_search_artist', 'idx_media_titles_search_name',
            ],
            $this->indexes(),
        );
        self::assertCount(4, GeneralSearchIndexSchema::nameIndexes());
    }

    public function testAnIndexThatCannotBeBuiltFailsTheStep(): void
    {
        $this->db->exec('DROP TABLE media_entries');

        self::assertFalse(@$this->run234());
    }

    private function run234(): bool
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return (new V234SearchNameIndexes())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess();
    }

    /** @return list<string> */
    private function indexes(): array
    {
        $result = $this->db->query("SELECT name FROM sqlite_master WHERE type = 'index' ORDER BY name");
        self::assertNotFalse($result);

        return array_map(RowCast::string(...), array_column($result->fetchAll(SQLITE3_ASSOC) ?: [], 'name'));
    }
}
