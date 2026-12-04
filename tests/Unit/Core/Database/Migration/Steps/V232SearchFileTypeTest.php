<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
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
 * V232 adds files to a stored top search filter that holds every type of before.
 *
 * A filter of only some types, a filter that has files, and every other setting stay, and
 * applying the step twice changes nothing more.
 */
final class V232SearchFileTypeTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec('CREATE TABLE app_settings (id INTEGER PRIMARY KEY, setting_key TEXT NOT NULL, setting_value TEXT, deleted_at TEXT)');
    }

    public function testItTargetsTwoHundredThirtyTwo(): void
    {
        self::assertSame(232, (new V232SearchFileType())->targetVersion());
    }

    /**
     * The seven types of before and files are the types the code has. The menu lists them in
     * another order now, and its default ticks five, so the every-type filter this step writes
     * is a saved choice of all eight that the newer default leaves as it is.
     */
    public function testTheKeyAndTheTypesAreTheOnesTheCodeReads(): void
    {
        self::assertSame(GeneralSearchTypeCatalog::SETTING_KEY, V232SearchFileType::SETTING_KEY);
        self::assertEqualsCanonicalizing([...V232SearchFileType::OLD_TYPES, V232SearchFileType::NEW_TYPE], GeneralSearchTypeCatalog::all());
        self::assertSame(
            'movie,series,episode,artist,album,track,person,file',
            V232SearchFileType::withFiles(implode(',', V232SearchFileType::OLD_TYPES)),
        );
        self::assertNotSame(
            SettingsRegistry::defaultFor(GeneralSearchTypeCatalog::SETTING_KEY),
            V232SearchFileType::withFiles(implode(',', V232SearchFileType::OLD_TYPES)),
        );
    }

    public function testOnlyAFilterOfEveryTypeGainsFiles(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO app_settings (id, setting_key, setting_value, deleted_at) VALUES
                (1, 'ui.top_search_types', 'movie,series,episode,artist,album,track,person', NULL),
                (2, 'ui.top_search_types', 'movie, series,episode,artist,album,person,track', '2026-10-01 00:00:00'),
                (3, 'ui.top_search_types', 'movie,series,episode,artist,album,track', NULL),
                (4, 'ui.top_search_types', '', NULL),
                (5, 'ui.other', 'movie,series,episode,artist,album,track,person', NULL),
                (6, 'ui.top_search_types', NULL, NULL),
                (7, 'ui.top_search_types', 'file', NULL);
            SQL);

        $this->apply();
        $this->apply();

        self::assertSame(
            [
                [1, 'movie,series,episode,artist,album,track,person,file'],
                [2, 'movie, series,episode,artist,album,person,track,file'],
                [3, 'movie,series,episode,artist,album,track'],
                [4, ''],
                [5, 'movie,series,episode,artist,album,track,person'],
                [6, null],
                [7, 'file'],
            ],
            $this->rows('SELECT id, setting_value FROM app_settings ORDER BY id'),
        );
    }

    /** Failed statements leave every row at the previous version. */
    #[DataProvider('failureStatements')]
    public function testFailurePreservesThePreviousDatabase(string $operation, string $statement): void
    {
        $this->db->exec("INSERT INTO app_settings (id, setting_key, setting_value) VALUES (1, 'ui.top_search_types', 'movie,series,episode,artist,album,track,person')");
        if ($operation === 'trigger') {
            $this->db->exec($statement);
        } else {
            $this->db->failNext($operation, $statement);
        }
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run232();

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
        $result = $this->run232();

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run232(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        return (new V232SearchFileType())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);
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
