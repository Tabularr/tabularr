<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V135RetiredRowStatusColumn;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V135 deletes the stored row of the retired row status column setting.
 *
 * Every other setting stays, and applying the step twice changes nothing.
 */
final class V135RetiredRowStatusColumnTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec('CREATE TABLE app_settings (id INTEGER PRIMARY KEY, setting_key TEXT NOT NULL, setting_value TEXT, deleted_at TEXT)');
    }

    public function testItTargetsOneHundredThirtyFive(): void
    {
        self::assertSame(135, (new V135RetiredRowStatusColumn())->targetVersion());
    }

    /** The key is gone from the registry, so nothing reads the row the step deletes. */
    public function testTheKeyIsNoLongerDeclared(): void
    {
        self::assertArrayNotHasKey(V135RetiredRowStatusColumn::SETTING_KEY, SettingsRegistry::SETTING_DEFAULTS);
    }

    public function testOnlyTheRetiredSettingIsDeleted(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO app_settings (id, setting_key, setting_value, deleted_at) VALUES
                (1, 'ui.table_row_status_column', '1', NULL),
                (2, 'ui.table_row_status_column', '0', '2026-10-01 00:00:00'),
                (3, 'ui.table_row_hover_highlight', '1', NULL),
                (4, 'ui.table_row_checkboxes', '0', NULL);
            SQL);

        $this->apply();
        $this->apply();

        self::assertSame(
            [[3, 'ui.table_row_hover_highlight'], [4, 'ui.table_row_checkboxes']],
            $this->rows('SELECT id, setting_key FROM app_settings ORDER BY id'),
        );
    }

    /** Failed statements leave every row at the previous version. */
    #[DataProvider('failureStatements')]
    public function testFailurePreservesThePreviousDatabase(string $operation, string $statement): void
    {
        $this->db->exec("INSERT INTO app_settings (id, setting_key, setting_value) VALUES (1, 'ui.table_row_status_column', '1')");
        if ($operation === 'trigger') {
            $this->db->exec($statement);
        } else {
            $this->db->failNext($operation, $statement);
        }
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run135();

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
        $result = $this->run135();

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run135(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        return (new V135RetiredRowStatusColumn())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);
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
