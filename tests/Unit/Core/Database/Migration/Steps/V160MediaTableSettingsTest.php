<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V160MediaTableSettings;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V160 moves every `media_browser.*` setting to `media_table.*`, values and deleted rows
 * included, and leaves every other key alone.
 *
 * Applying twice changes nothing, and a failing statement leaves the v159 database as it was.
 */
final class V160MediaTableSettingsTest extends TestCase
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
            INSERT INTO app_settings (setting_key, setting_value) VALUES ('ui.media_panel_ratings', '1');
            SQL);
    }

    public function testItTargetsOneHundredSixty(): void
    {
        self::assertSame(160, (new V160MediaTableSettings())->targetVersion());
    }

    public function testTheSixPageSettingsKeepTheirValuesUnderTheNewName(): void
    {
        $this->insert('media_browser.detail_shell_visible', '1');
        $this->insert('media_browser.last_column_preset_id', '8');
        $this->insert('media_browser.last_filter_preset_id', '__none__');
        $this->insert('media_browser.last_library_ids', '');
        $this->insert('media_browser.last_style_preset_ids', '__all__');
        $this->insert('media_browser.last_view', 'folder');

        $this->apply();
        $this->apply();

        self::assertSame(
            [
                ['media_table.detail_shell_visible', '1'],
                ['media_table.last_column_preset_id', '8'],
                ['media_table.last_filter_preset_id', '__none__'],
                ['media_table.last_library_ids', ''],
                ['media_table.last_style_preset_ids', '__all__'],
                ['media_table.last_view', 'folder'],
                ['ui.media_panel_ratings', '1'],
            ],
            $this->rows(),
        );
    }

    public function testADeletedRowMovesAndStaysDeleted(): void
    {
        $this->insert('media_browser.last_view', 'tree');
        $this->db->exec("UPDATE app_settings SET deleted_at = CURRENT_TIMESTAMP WHERE setting_key = 'media_browser.last_view'");

        $this->apply();

        self::assertNotNull($this->db->querySingle("SELECT deleted_at FROM app_settings WHERE setting_key = 'media_table.last_view'"));
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM app_settings WHERE setting_key LIKE 'media\\_browser.%' ESCAPE '\\'"));
    }

    public function testARowAlreadyUnderTheNewNameWins(): void
    {
        $this->insert('media_table.last_view', 'flat');
        $this->insert('media_browser.last_view', 'folder');

        $this->apply();

        self::assertSame([['media_table.last_view', 'flat'], ['ui.media_panel_ratings', '1']], $this->rows());
    }

    public function testAKeyThatOnlyContainsThePrefixIsLeftAlone(): void
    {
        $this->insert('ui.media_browser.last_view', 'folder');

        $this->apply();

        self::assertSame([['ui.media_browser.last_view', 'folder'], ['ui.media_panel_ratings', '1']], $this->rows());
    }

    public function testCurrentKeyMapsOnlyTheOldPrefix(): void
    {
        self::assertSame('media_table.last_view', V160MediaTableSettings::currentKey('media_browser.last_view'));
        self::assertSame('media_table.last_view', V160MediaTableSettings::currentKey('media_table.last_view'));
        self::assertSame('ui.media_browser.x', V160MediaTableSettings::currentKey('ui.media_browser.x'));
    }

    public function testFailurePreservesThePreviousDatabase(): void
    {
        $this->insert('media_browser.last_view', 'folder');
        $this->db->failNext('prepare', 'UPDATE app_settings');
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run160();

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
        $result = $this->run160();
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run160(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return (new V160MediaTableSettings())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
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
