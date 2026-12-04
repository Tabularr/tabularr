<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V245FolderRowStyle;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V245 turns Dim Folder Rows into Folder Row Style: on becomes Dim, anything else Normal, a row
 * of the new key wins, and the old row goes.
 *
 * Applying twice changes nothing, and a failing statement leaves the v244 database as it was.
 */
final class V245FolderRowStyleTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec(<<<'SQL'
            CREATE TABLE app_settings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                setting_key TEXT NOT NULL,
                setting_value TEXT NOT NULL,
                deleted_at TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE UNIQUE INDEX idx_app_settings_key ON app_settings(setting_key);
            INSERT INTO app_settings (setting_key, setting_value) VALUES ('ui.table_grid_lines', '1');
            SQL);
    }

    public function testItTargetsTwoHundredFortyFive(): void
    {
        self::assertSame(245, (new V245FolderRowStyle())->targetVersion());
    }

    /** @return iterable<string, array{string, string}> */
    public static function storedSwitches(): iterable
    {
        yield 'on' => ['1', 'dim'];
        yield 'true, padded' => [' TRUE ', 'dim'];
        yield 'yes' => ['yes', 'dim'];
        yield 'off' => ['0', 'normal'];
        yield 'false' => ['false', 'normal'];
        yield 'empty' => ['', 'normal'];
        yield 'garbage' => ['maybe', 'normal'];
    }

    #[DataProvider('storedSwitches')]
    public function testEachInstallationKeepsTheLookItHad(string $stored, string $expected): void
    {
        $this->insert('ui.dim_folder_rows', $stored);

        $this->apply();
        $this->apply();

        self::assertSame([['ui.folder_row_style', $expected], ['ui.table_grid_lines', '1']], $this->rows());
    }

    #[DataProvider('storedSwitches')]
    public function testABundleRowBecomesTheStyleTheMigrationGives(string $stored, string $expected): void
    {
        self::assertSame(['ui.folder_row_style', $expected], V245FolderRowStyle::currentSetting('ui.dim_folder_rows', $stored));
    }

    public function testABundleRowOfAnotherKeyPassesAsItIs(): void
    {
        self::assertSame(['ui.table_grid_lines', '0'], V245FolderRowStyle::currentSetting('ui.table_grid_lines', '0'));
    }

    public function testARowOfTheNewKeyWinsAndTheOldRowGoes(): void
    {
        $this->insert('ui.folder_row_style', 'accent');
        $this->insert('ui.dim_folder_rows', '0');

        $this->apply();

        self::assertSame([['ui.folder_row_style', 'accent'], ['ui.table_grid_lines', '1']], $this->rows());
    }

    public function testADeletedRowStaysDeletedUnderTheNewKey(): void
    {
        $this->insert('ui.dim_folder_rows', '1');
        $this->db->exec("UPDATE app_settings SET deleted_at = CURRENT_TIMESTAMP WHERE setting_key = 'ui.dim_folder_rows'");

        $this->apply();

        self::assertNotNull($this->db->querySingle("SELECT deleted_at FROM app_settings WHERE setting_key = 'ui.folder_row_style'"));
    }

    public function testNoOldRowChangesNothing(): void
    {
        $this->apply();

        self::assertSame([['ui.table_grid_lines', '1']], $this->rows());
    }

    public function testFailurePreservesThePreviousDatabase(): void
    {
        $this->insert('ui.dim_folder_rows', '1');
        $this->db->failNext('prepare', 'DELETE FROM app_settings');
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run245();

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    private function insert(string $key, string $value): void
    {
        $statement = $this->db->prepare('INSERT INTO app_settings (setting_key, setting_value) VALUES (:key, :value)');
        self::assertNotFalse($statement);
        $statement->bindValue(':key', $key, SQLITE3_TEXT);
        $statement->bindValue(':value', $value, SQLITE3_TEXT);
        $statement->execute();
        $statement->close();
    }

    private function apply(): void
    {
        $result = $this->run245();
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run245(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return (new V245FolderRowStyle())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
    }

    /** @return list<array{string, string}> */
    private function rows(): array
    {
        $result = $this->db->query('SELECT setting_key, setting_value FROM app_settings ORDER BY setting_key');
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = [Cast::toString($row[0]), Cast::toString($row[1])];
        }

        return $rows;
    }
}
