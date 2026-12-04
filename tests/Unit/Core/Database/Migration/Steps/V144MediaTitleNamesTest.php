<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V144MediaTitleNames;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/** Stored original and alternate titles move into the searchable names table, and the JSON column goes. */
final class V144MediaTitleNamesTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec(<<<'SQL'
            CREATE TABLE media_titles (id INTEGER PRIMARY KEY, title TEXT);
            CREATE TABLE connections (id INTEGER PRIMARY KEY);
            CREATE TABLE mediamanager_titles (
                id INTEGER PRIMARY KEY,
                media_title_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                title TEXT,
                original_title TEXT,
                alternate_titles_json TEXT,
                tvmaze_id INTEGER
            );
            SQL);
    }

    public function testStoredNamesMoveAndAreFoundByTheSearchIndex(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO mediamanager_titles (id, media_title_id, connection_id, title, original_title, alternate_titles_json) VALUES
                (1, 10, 1, 'Amélie', 'Le Fabuleux Destin d''Amélie Poulain', '["Amelie from Montmartre","AMÉLIE","le fabuleux destin d''amélie poulain","","アメリ"]'),
                (2, 11, 2, 'The Melancholy of Haruhi Suzumiya', NULL, '[]'),
                (3, 12, 2, 'Frasier', 'Frasier', NULL),
                (4, 13, 1, 'Broken', NULL, 'not json');
            SQL);

        self::assertSame(144, (new V144MediaTitleNames())->targetVersion());
        $first = $this->runStep();
        self::assertTrue($first->isSuccess(), $first->getMessage());
        $snapshot = MigrationDatabaseSnapshot::read($this->db);
        $second = $this->runStep();
        self::assertTrue($second->isSuccess(), $second->getMessage());
        self::assertSame($snapshot, MigrationDatabaseSnapshot::read($this->db));

        // The original comes first, and case repeats, blanks and the main title are dropped.
        self::assertSame([
            '10|1|original|Le Fabuleux Destin d\'Amélie Poulain|le fabuleux destin d\'amelie poulain',
            '10|1|alternate|Amelie from Montmartre|amelie from montmartre',
            '10|1|alternate|アメリ|ameri',
        ], $this->column("SELECT media_title_id || '|' || connection_id || '|' || kind || '|' || name || '|' || name_normalized FROM media_title_names ORDER BY id"));
        self::assertSame(['Amelie from Montmartre'], $this->column("SELECT n.name FROM fts5_search_title_names JOIN media_title_names n ON n.id = fts5_search_title_names.rowid WHERE fts5_search_title_names MATCH 'montm*'"));

        $columns = $this->column("SELECT name FROM pragma_table_info('mediamanager_titles')");
        self::assertNotContains('alternate_titles_json', $columns);
        self::assertSame(['episode_order', 'episode_order_name', 'metadata_language'], array_slice($columns, -3));
        self::assertSame("Le Fabuleux Destin d'Amélie Poulain", $this->db->querySingle('SELECT original_title FROM mediamanager_titles WHERE id = 1'));
    }

    /** The read pages by row id, so a row past the first page still moves. */
    public function testEveryPageOfRowsMoves(): void
    {
        $this->db->exec(<<<'SQL'
            WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 4003)
            INSERT INTO mediamanager_titles (id, media_title_id, connection_id, title, alternate_titles_json)
            SELECT i, i, 1, 'Title ' || i, '["Other ' || i || '"]' FROM n;
            SQL);

        $result = $this->runStep();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(4003, $this->db->querySingle('SELECT COUNT(*) FROM media_title_names'));
        self::assertSame('Other 4003', $this->db->querySingle('SELECT name FROM media_title_names WHERE media_title_id = 4003'));
    }

    #[DataProvider('failures')]
    public function testFailureLeavesTheStoredTitlesUntouched(string $operation, string $statement): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO mediamanager_titles (id, media_title_id, connection_id, title, original_title, alternate_titles_json) VALUES
                (1, 10, 1, 'Amélie', 'Le Fabuleux Destin', '["Amelie from Montmartre"]');
            SQL);
        $this->db->failNext($operation, $statement);
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->runStep();

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    /** @return iterable<string, array{string, string}> */
    public static function failures(): iterable
    {
        yield 'names table' => ['exec', 'CREATE TABLE IF NOT EXISTS media_title_names'];
        yield 'names read' => ['prepare', 'SELECT id, media_title_id'];
        yield 'names write' => ['prepare', 'INSERT INTO media_title_names'];
        yield 'column drop' => ['exec', 'DROP COLUMN alternate_titles_json'];
    }

    public function testAMissingTableIsSkipped(): void
    {
        $this->db->exec('DROP TABLE mediamanager_titles');

        $result = $this->runStep();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'media_title_names'"));
    }

    /** @return list<mixed> */
    private function column(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $values = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $values[] = $row[0];
        }

        return $values;
    }

    /** @return Result<null> */
    private function runStep(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        return (new V144MediaTitleNames())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);
    }
}
