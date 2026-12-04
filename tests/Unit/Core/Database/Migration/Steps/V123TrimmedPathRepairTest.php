<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V123TrimmedPathRepair;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V123 gives back the trailing whitespace an older scan trimmed from a stored path.
 *
 * A file row is rebuilt from the `filename` it kept, and a title from the folder its files
 * name. Rows change in place, so every id and link stays, and a row the step cannot read back
 * with certainty is left as it was.
 */
final class V123TrimmedPathRepairTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY, title_path TEXT NOT NULL UNIQUE)');
        $this->db->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER NOT NULL)');
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, media_item_id INTEGER, file_path TEXT NOT NULL, filename TEXT NOT NULL)');
    }

    public function testItTargetsOneHundredTwentyThree(): void
    {
        self::assertSame(123, (new V123TrimmedPathRepair())->targetVersion());
    }

    /** A file row stored trimmed gets its whitespace back, and every other row stays. */
    public function testAFilePathGetsBackTheWhitespaceItsNameKept(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO media_titles (id, title_path) VALUES (1, '/lib/Show (2020)');
            INSERT INTO media_items (id, media_title_id) VALUES (10, 1);
            INSERT INTO media_files (id, media_item_id, file_path, filename) VALUES
                (100, 10, '/lib/Show (2020)/Season 01/E01 - Trailing Space.mkv', 'E01 - Trailing Space.mkv '),
                (101, 10, '/lib/Show (2020)/Season 01/E02 - Tab.mkv', 'E02 - Tab.mkv' || char(9)),
                (102, 10, '/lib/Show (2020)/Season 01/E03 - Plain.mkv', 'E03 - Plain.mkv'),
                (103, 10, '/lib/Show (2020)/Season 01/E04 - Healed.mkv ', 'E04 - Healed.mkv '),
                (104, 10, '/lib/Show (2020)/Season 01/E05 - Other.mkv', 'E06 - Elsewhere.mkv '),
                (105, 10, '/lib/Show (2020)/Season 01', ' ');
            SQL);

        $this->apply();
        $this->apply();

        self::assertSame(
            [
                [100, 10, '/lib/Show (2020)/Season 01/E01 - Trailing Space.mkv '],
                [101, 10, "/lib/Show (2020)/Season 01/E02 - Tab.mkv\t"],
                [102, 10, '/lib/Show (2020)/Season 01/E03 - Plain.mkv'],
                [103, 10, '/lib/Show (2020)/Season 01/E04 - Healed.mkv '],
                [104, 10, '/lib/Show (2020)/Season 01/E05 - Other.mkv'],
                [105, 10, '/lib/Show (2020)/Season 01'],
            ],
            $this->rows('SELECT id, media_item_id, file_path FROM media_files ORDER BY id'),
        );
    }

    /**
     * A title stored trimmed takes the folder its files name, and a title the files do not
     * name with certainty keeps its path.
     */
    public function testATitlePathGetsBackTheFolderItsFilesName(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO media_titles (id, title_path) VALUES
                (1, '/lib/Spaced'),
                (2, '/lib/Both'),
                (3, '/lib/Taken'),
                (4, '/lib/Taken '),
                (5, '/lib/Sequel'),
                (6, '/lib/Movie.mkv');
            INSERT INTO media_items (id, media_title_id) VALUES (10, 1), (20, 2), (30, 3), (40, 4), (50, 5), (60, 6);
            INSERT INTO media_files (id, media_item_id, file_path, filename) VALUES
                (100, 10, '/lib/Spaced /Season 01/E01.mkv', 'E01.mkv'),
                (101, 10, '/lib/Spaced /E02.mkv', 'E02.mkv'),
                (200, 20, '/lib/Both/E01.mkv', 'E01.mkv'),
                (201, 20, '/lib/Both /E02.mkv', 'E02.mkv'),
                (300, 30, '/lib/Taken /E01.mkv', 'E01.mkv'),
                (500, 50, '/lib/Sequel 2/E01.mkv', 'E01.mkv'),
                (600, 60, '/lib/Movie.mkv', 'Movie.mkv ');
            SQL);

        $this->apply();
        $this->apply();

        self::assertSame(
            [
                [1, '/lib/Spaced '],
                [2, '/lib/Both'],
                [3, '/lib/Taken'],
                [4, '/lib/Taken '],
                [5, '/lib/Sequel'],
                [6, '/lib/Movie.mkv '],
            ],
            $this->rows('SELECT id, title_path FROM media_titles ORDER BY id'),
        );
        self::assertSame(
            [[10, 1], [20, 2], [30, 3], [40, 4], [50, 5], [60, 6]],
            $this->rows('SELECT id, media_title_id FROM media_items ORDER BY id'),
            'identity rows keep their ids and links',
        );
    }

    /** @return iterable<string, array{string, string, ?string}> */
    public static function filePaths(): iterable
    {
        yield 'trailing space' => ['/a/b.mkv', 'b.mkv ', '/a/b.mkv '];
        yield 'two trailing spaces' => ['/a/b.mkv', 'b.mkv  ', '/a/b.mkv  '];
        yield 'name intact' => ['/a/b.mkv', 'b.mkv', null];
        yield 'already untrimmed' => ['/a/b.mkv ', 'b.mkv ', null];
        yield 'other name' => ['/a/c.mkv', 'b.mkv ', null];
        yield 'suffix of a longer name' => ['/a/xb.mkv', 'b.mkv ', null];
        yield 'whitespace name' => ['/a', ' ', null];
    }

    #[DataProvider('filePaths')]
    public function testTheFilePathReadBack(string $stored, string $filename, ?string $expected): void
    {
        self::assertSame($expected, V123TrimmedPathRepair::untrimmedFilePath($stored, $filename));
    }

    /** Failed statements leave every row at the previous version. */
    #[DataProvider('failureStatements')]
    public function testFailurePreservesThePreviousDatabase(string $operation, string $statement): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO media_titles (id, title_path) VALUES (1, '/lib/Show');
            INSERT INTO media_items (id, media_title_id) VALUES (10, 1);
            INSERT INTO media_files (id, media_item_id, file_path, filename) VALUES (100, 10, '/lib/Show /E01.mkv', 'E01.mkv ');
            SQL);
        if ($operation === 'trigger') {
            $this->db->exec($statement);
        } else {
            $this->db->failNext($operation, $statement);
        }
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run123();

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertStringContainsString('migration_failure_probe', $result->getMessage());
        if ($statement !== 'BEGIN IMMEDIATE') {
            self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function failureStatements(): iterable
    {
        yield 'begin' => ['exec', 'BEGIN IMMEDIATE'];
        yield 'file read' => ['prepare', 'SELECT id, file_path, filename FROM media_files'];
        yield 'title read' => ['prepare', 'SELECT t.id, t.title_path, f.file_path'];
        yield 'file write' => ['trigger', 'CREATE TRIGGER reject_files BEFORE UPDATE ON media_files BEGIN SELECT RAISE(ABORT, \'migration_failure_probe\'); END'];
        yield 'title write' => ['trigger', 'CREATE TRIGGER reject_titles BEFORE UPDATE ON media_titles BEGIN SELECT RAISE(ABORT, \'migration_failure_probe\'); END'];
        yield 'commit' => ['exec', 'COMMIT'];
    }

    public function testAMissingTableIsSkipped(): void
    {
        $this->db->exec('DROP TABLE media_files');

        $this->apply();

        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'media_files'"));
    }

    private function apply(): void
    {
        $result = $this->run123();

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run123(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        return (new V123TrimmedPathRepair())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);
    }

    /** @return list<list<mixed>> */
    private function rows(string $sql): array
    {
        $rows = [];
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }
}
