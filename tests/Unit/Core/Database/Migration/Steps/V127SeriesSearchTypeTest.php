<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V127SeriesSearchType;
use App\Core\Database\Migration\Steps\V232SearchFileType;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Web\Config\GeneralSearchTypeCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V127 renames the show type to series in the stored top search filter.
 *
 * Only a whole `show` entry of that one setting changes, every other value and setting stays,
 * and applying the step twice changes nothing.
 */
final class V127SeriesSearchTypeTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec('CREATE TABLE app_settings (id INTEGER PRIMARY KEY, setting_key TEXT NOT NULL, setting_value TEXT, deleted_at TEXT)');
    }

    public function testItTargetsOneHundredTwentySeven(): void
    {
        self::assertSame(127, (new V127SeriesSearchType())->targetVersion());
    }

    public function testTheKeyAndTheNewTypeAreTheOnesTheCodeReads(): void
    {
        self::assertSame(GeneralSearchTypeCatalog::SETTING_KEY, V127SeriesSearchType::SETTING_KEY);
        self::assertContains(V127SeriesSearchType::NEW_TYPE, GeneralSearchTypeCatalog::all());
        self::assertNotContains(V127SeriesSearchType::OLD_TYPE, GeneralSearchTypeCatalog::all());
    }

    /**
     * The default of then, renamed and with files added by V232, is every type. The registry's
     * default ticks five types now, and a stored every-type filter is a saved choice it keeps.
     */
    public function testThePreviousDefaultBecomesEveryType(): void
    {
        self::assertSame(
            'movie,series,episode,artist,album,track,person,file',
            V232SearchFileType::withFiles((string) V127SeriesSearchType::renamed('movie,show,episode,artist,album,track,person')),
        );
    }

    public function testOnlyAWholeShowEntryOfTheFilterIsRenamed(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO app_settings (id, setting_key, setting_value, deleted_at) VALUES
                (1, 'ui.top_search_types', 'movie,show,episode', NULL),
                (2, 'ui.top_search_types', 'show', '2026-10-01 00:00:00'),
                (3, 'ui.top_search_types', 'movie,showcase,episode', NULL),
                (4, 'ui.top_search_types', '', NULL),
                (5, 'ui.default_header_visibility', 'show', NULL),
                (6, 'ui.top_search_types', NULL, NULL);
            SQL);

        $this->apply();
        $this->apply();

        self::assertSame(
            [
                [1, 'movie,series,episode'],
                [2, 'series'],
                [3, 'movie,showcase,episode'],
                [4, ''],
                [5, 'show'],
                [6, null],
            ],
            $this->rows('SELECT id, setting_value FROM app_settings ORDER BY id'),
        );
    }

    /** Failed statements leave every row at the previous version. */
    #[DataProvider('failureStatements')]
    public function testFailurePreservesThePreviousDatabase(string $operation, string $statement): void
    {
        $this->db->exec("INSERT INTO app_settings (id, setting_key, setting_value) VALUES (1, 'ui.top_search_types', 'show')");
        if ($operation === 'trigger') {
            $this->db->exec($statement);
        } else {
            $this->db->failNext($operation, $statement);
        }
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run127();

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
        yield 'select' => ['prepare', 'SELECT id, setting_value FROM app_settings'];
        yield 'update' => ['prepare', 'UPDATE app_settings SET setting_value'];
        yield 'trigger' => ['trigger', 'CREATE TRIGGER reject_settings BEFORE UPDATE ON app_settings BEGIN SELECT RAISE(ABORT, \'migration_failure_probe\'); END'];
        yield 'commit' => ['exec', 'COMMIT'];
    }

    public function testAMissingTableIsSkipped(): void
    {
        $this->db->exec('DROP TABLE app_settings');

        $this->apply();

        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'app_settings'"));
    }

    private function apply(): void
    {
        $result = $this->run127();

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run127(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        return (new V127SeriesSearchType())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);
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
