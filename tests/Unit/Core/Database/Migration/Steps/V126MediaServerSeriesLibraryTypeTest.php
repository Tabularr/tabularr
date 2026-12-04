<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Model\MediaKind;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V126MediaServerSeriesLibraryType;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V126 rewrites the `show` a media server series title row stored to `series`, the title
 * kind the adapters write from v126.
 *
 * Every other title row, and every `mediaserver_libraries` row, keeps its value, and applying
 * the step twice changes nothing.
 */
final class V126MediaServerSeriesLibraryTypeTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec('CREATE TABLE mediaserver_titles (id INTEGER PRIMARY KEY, library_type TEXT)');
        $this->db->exec('CREATE TABLE mediaserver_libraries (remote_library_id TEXT PRIMARY KEY, library_type TEXT)');
    }

    public function testItTargetsOneHundredTwentySix(): void
    {
        self::assertSame(126, (new V126MediaServerSeriesLibraryType())->targetVersion());
    }

    public function testTheNewValueIsTheSeriesTitleKind(): void
    {
        self::assertSame(MediaKind::Series->titleKind(), V126MediaServerSeriesLibraryType::CURRENT);
    }

    public function testASeriesTitleRowStoresSeries(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO mediaserver_titles (id, library_type) VALUES
                (1, 'show'), (2, 'movie'), (3, 'album'), (4, NULL), (5, 'show'), (6, 'Show');
            INSERT INTO mediaserver_libraries (remote_library_id, library_type) VALUES
                ('1', 'show'), ('2', 'tvshows');
            SQL);

        $this->apply();
        $this->apply();

        self::assertSame(
            [[1, 'series'], [2, 'movie'], [3, 'album'], [4, null], [5, 'series'], [6, 'Show']],
            $this->rows('SELECT id, library_type FROM mediaserver_titles ORDER BY id'),
        );
        self::assertSame(
            [['1', 'show'], ['2', 'tvshows']],
            $this->rows('SELECT remote_library_id, library_type FROM mediaserver_libraries ORDER BY remote_library_id'),
        );
    }

    /** Failed statements leave every row at the previous version. */
    #[DataProvider('failureStatements')]
    public function testFailurePreservesThePreviousDatabase(string $operation, string $statement): void
    {
        $this->db->exec("INSERT INTO mediaserver_titles (id, library_type) VALUES (1, 'show')");
        if ($operation === 'trigger') {
            $this->db->exec($statement);
        } else {
            $this->db->failNext($operation, $statement);
        }
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run126();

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
        yield 'prepare' => ['prepare', 'UPDATE mediaserver_titles SET library_type'];
        yield 'trigger' => ['trigger', 'CREATE TRIGGER reject_type BEFORE UPDATE ON mediaserver_titles BEGIN SELECT RAISE(ABORT, \'migration_failure_probe\'); END'];
        yield 'commit' => ['exec', 'COMMIT'];
    }

    public function testAMissingTableIsSkipped(): void
    {
        $this->db->exec('DROP TABLE mediaserver_titles');

        $this->apply();

        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'mediaserver_titles'"));
    }

    private function apply(): void
    {
        $result = $this->run126();

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run126(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        return (new V126MediaServerSeriesLibraryType())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);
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
