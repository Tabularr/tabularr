<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V169RetiredMediaTableSettings;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V169 deletes the stored rows of Rows Per Page and the Rendering Diagnostics settings.
 *
 * Every other setting stays, Pinned Columns among them, and applying the step twice changes
 * nothing.
 */
final class V169RetiredMediaTableSettingsTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec('CREATE TABLE app_settings (id INTEGER PRIMARY KEY, setting_key TEXT NOT NULL, setting_value TEXT, deleted_at TEXT)');
    }

    public function testItTargetsOneHundredSixtyNine(): void
    {
        self::assertSame(169, (new V169RetiredMediaTableSettings())->targetVersion());
    }

    /** The keys are gone from the registry, so nothing reads the rows the step deletes. */
    public function testNoKeyIsDeclaredAnyMore(): void
    {
        foreach (V169RetiredMediaTableSettings::SETTING_KEYS as $key) {
            self::assertArrayNotHasKey($key, SettingsRegistry::SETTING_DEFAULTS, $key);
        }
    }

    public function testOnlyTheRetiredSettingsAreDeleted(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO app_settings (id, setting_key, setting_value, deleted_at) VALUES
                (1, 'ui.default_rows_per_page', '200', NULL),
                (2, 'ui.table_cell_wrapper', '1', NULL),
                (3, 'ui.table_ellipsis_tooltips', '1', NULL),
                (4, 'ui.table_sticky_header', '1', '2026-10-01 00:00:00'),
                (5, 'ui.table_row_hover_highlight', '1', NULL),
                (6, 'ui.table_transitions', '0', NULL),
                (7, 'ui.table_virtual_page_span', '3', NULL),
                (8, 'ui.table_pinned_columns', '1', NULL),
                (9, 'ui.table_auto_expand_columns', '1', NULL);
            SQL);

        $this->apply();
        $this->apply();

        self::assertSame(
            [[8, 'ui.table_pinned_columns'], [9, 'ui.table_auto_expand_columns']],
            $this->rows('SELECT id, setting_key FROM app_settings ORDER BY id'),
        );
    }

    /** Failed statements leave every row at the previous version. */
    #[DataProvider('failureStatements')]
    public function testFailurePreservesThePreviousDatabase(string $operation, string $statement): void
    {
        $this->db->exec("INSERT INTO app_settings (id, setting_key, setting_value) VALUES (1, 'ui.default_rows_per_page', '200')");
        if ($operation === 'trigger') {
            $this->db->exec($statement);
        } else {
            $this->db->failNext($operation, $statement);
        }
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run169();

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertStringContainsString('migration_failure_probe', $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    /** @return iterable<string, array{string, string}> */
    public static function failureStatements(): iterable
    {
        yield 'delete' => ['prepare', 'DELETE FROM app_settings'];
        yield 'trigger' => ['trigger', 'CREATE TRIGGER reject_settings BEFORE DELETE ON app_settings BEGIN SELECT RAISE(ABORT, \'migration_failure_probe\'); END'];
    }

    public function testAMissingTableIsSkipped(): void
    {
        $this->db->exec('DROP TABLE app_settings');

        $this->apply();

        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'app_settings'"));
    }

    private function apply(): void
    {
        $result = $this->run169();

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run169(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        return (new V169RetiredMediaTableSettings())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);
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
