<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V156FilterClearSettings;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V156 renames the two Clear Filters keys that keep their meaning and deletes the four that
 * retire, in every state.
 *
 * Applying twice changes nothing, and a failing statement leaves the v155 database as it was.
 */
final class V156FilterClearSettingsTest extends TestCase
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
            INSERT INTO app_settings (setting_key, setting_value) VALUES ('path_nav.show_filter_chips', '1');
            SQL);
    }

    public function testItTargetsOneHundredFiftySix(): void
    {
        self::assertSame(156, (new V156FilterClearSettings())->targetVersion());
    }

    /** @return iterable<string, array{string, string}> */
    public static function renames(): iterable
    {
        yield 'top search' => ['ui.top_search_clear_filters', 'ui.top_search_all_libraries'];
        yield 'tag' => ['path_nav.clear_filters_on_tag', 'ui.tags_all_libraries'];
    }

    #[DataProvider('renames')]
    public function testARenameWithNoTargetRowCarriesTheValue(string $old, string $new): void
    {
        $this->insert($old, '0');

        $this->apply();
        $this->apply();

        $expected = [['path_nav.show_filter_chips', '1'], [$new, '0']];
        sort($expected);
        self::assertSame($expected, $this->rows());
    }

    #[DataProvider('renames')]
    public function testARenameWhereTheTargetExistsKeepsTheTarget(string $old, string $new): void
    {
        $this->insert($new, '1');
        $this->insert($old, '0');

        $this->apply();

        $expected = [['path_nav.show_filter_chips', '1'], [$new, '1']];
        sort($expected);
        self::assertSame($expected, $this->rows());
    }

    public function testASoftDeletedTargetBlocksTheRenameAndTheOldRowGoes(): void
    {
        $this->insert('ui.tags_all_libraries', '1');
        $this->db->exec("UPDATE app_settings SET deleted_at = CURRENT_TIMESTAMP WHERE setting_key = 'ui.tags_all_libraries'");
        $this->insert('path_nav.clear_filters_on_tag', '0');

        $this->apply();

        self::assertSame([['path_nav.show_filter_chips', '1'], ['ui.tags_all_libraries', '1']], $this->rows());
        self::assertNotNull($this->db->querySingle("SELECT deleted_at FROM app_settings WHERE setting_key = 'ui.tags_all_libraries'"));
    }

    public function testTheRetiredKeysAreDeletedInEveryState(): void
    {
        foreach ([
            'path_nav.clear_filters_on_new_path',
            'path_nav.clear_filters_on_recent_path',
            'path_nav.clear_filters_on_favorite_path',
            'path_nav.clear_filters_on_switch_library',
        ] as $key) {
            $this->insert($key, '1');
        }
        $this->db->exec("UPDATE app_settings SET deleted_at = CURRENT_TIMESTAMP WHERE setting_key = 'path_nav.clear_filters_on_recent_path'");

        $this->apply();

        self::assertSame([['path_nav.show_filter_chips', '1']], $this->rows());
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM app_settings'));
    }

    public function testFailurePreservesThePreviousDatabase(): void
    {
        $this->insert('ui.top_search_clear_filters', '0');
        $this->insert('path_nav.clear_filters_on_new_path', '1');
        $this->db->failNext('prepare', 'DELETE FROM app_settings');
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run156();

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
        $result = $this->run156();
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run156(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return (new V156FilterClearSettings())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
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
