<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V252PostersView;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The Media Table's Titles view is called Posters, and the step carries a person's choices over to
 * the new names: the view they opened last or chose to open with, the size of its cards, the column
 * preset it remembers, and the view a tag workspace opens in.
 */
final class V252PostersViewTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec(
            'CREATE TABLE app_settings (
                id INTEGER PRIMARY KEY AUTOINCREMENT, setting_key TEXT NOT NULL, setting_value TEXT NOT NULL,
                deleted_at TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
        );
        $this->db->exec('CREATE UNIQUE INDEX idx_app_settings_key ON app_settings(setting_key)');
        $this->db->exec(
            "CREATE TABLE ui_presets (
                id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, name TEXT NOT NULL,
                is_system INTEGER NOT NULL DEFAULT 0, is_hidden INTEGER NOT NULL DEFAULT 0,
                config_json TEXT NOT NULL DEFAULT '[]', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testEveryChoiceOfThePersonMovesToTheNewNames(): void
    {
        $this->setting('ui.titles_card_size', 'large');
        $this->setting('media_table.last_titles_column_preset_id', '17');
        $this->setting('ui.default_view_mode', 'titles');
        $this->setting('media_table.last_view', 'titles');
        $this->setting('ui.default_sort_field', 'titles');

        $this->apply();

        self::assertSame(
            [
                'media_table.last_posters_column_preset_id' => '17',
                'media_table.last_view' => 'posters',
                'ui.default_sort_field' => 'titles',
                'ui.default_view_mode' => 'posters',
                'ui.posters_card_size' => 'large',
            ],
            $this->settings(),
            'A setting that only holds the word titles and names no view keeps it.',
        );
    }

    public function testAnotherViewAndASettingDeletedEarlierKeepWhatTheyHold(): void
    {
        $this->setting('ui.default_view_mode', 'tree');
        $this->setting('media_table.last_view', 'flat');
        $this->setting('ui.titles_card_size', 'small', deleted: true);

        $this->apply();

        self::assertSame(
            ['media_table.last_view' => 'flat', 'ui.default_view_mode' => 'tree', 'ui.posters_card_size' => 'small'],
            $this->settings(),
        );
        self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM app_settings WHERE deleted_at IS NOT NULL"), 'The row stays deleted under its new name.');
    }

    public function testARowAlreadyUnderTheNewNameWinsAndTheOldOneGoes(): void
    {
        $this->setting('ui.titles_card_size', 'large');
        $this->setting('ui.posters_card_size', 'small');

        $this->apply();

        self::assertSame(['ui.posters_card_size' => 'small'], $this->settings());
    }

    public function testATagWorkspaceThatOpensInTheViewOpensInPosters(): void
    {
        $titles = $this->preset('tag_workspace', '{"version":1,"tag_key":"kids","view":"titles"}');
        $tree = $this->preset('tag_workspace', '{"version":1,"tag_key":"anime","view":"tree"}');
        $column = $this->preset('column', '{"view":"titles","columns":[]}');
        $broken = $this->preset('tag_workspace', '{not json');

        $this->apply();

        self::assertSame(['version' => 1, 'tag_key' => 'kids', 'view' => 'posters'], json_decode($this->config($titles), true));
        self::assertSame('{"version":1,"tag_key":"anime","view":"tree"}', $this->config($tree));
        self::assertSame('{"view":"titles","columns":[]}', $this->config($column), 'Only a tag workspace names a view.');
        self::assertSame('{not json', $this->config($broken));
    }

    public function testASecondRunChangesNothing(): void
    {
        $this->setting('ui.titles_card_size', 'large');
        $this->setting('ui.default_view_mode', 'titles');
        $workspace = $this->preset('tag_workspace', '{"view":"titles"}');
        $this->apply();
        $settings = $this->settings();
        $config = $this->config($workspace);

        $this->apply();

        self::assertSame($settings, $this->settings());
        self::assertSame($config, $this->config($workspace));
    }

    public function testADatabaseWithoutTheTablesIsLeftAlone(): void
    {
        $this->db->exec('DROP TABLE app_settings');
        $this->db->exec('DROP TABLE ui_presets');

        $this->apply();

        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'"));
    }

    private function apply(): void
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $result = new V252PostersView()->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    private function setting(string $key, string $value, bool $deleted = false): void
    {
        $statement = $this->db->prepare('INSERT INTO app_settings (setting_key, setting_value, deleted_at) VALUES (:key, :value, :deleted)');
        self::assertNotFalse($statement);
        $statement->bindValue(':key', $key, SQLITE3_TEXT);
        $statement->bindValue(':value', $value, SQLITE3_TEXT);
        $statement->bindValue(':deleted', $deleted ? '2026-11-01 00:00:00' : null, $deleted ? SQLITE3_TEXT : SQLITE3_NULL);
        self::assertNotFalse($statement->execute());
        $statement->close();
    }

    private function preset(string $kind, string $config): int
    {
        $statement = $this->db->prepare("INSERT INTO ui_presets (kind, name, config_json) VALUES (:kind, 'A preset', :config)");
        self::assertNotFalse($statement);
        $statement->bindValue(':kind', $kind, SQLITE3_TEXT);
        $statement->bindValue(':config', $config, SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
        $statement->close();

        return $this->db->lastInsertRowID();
    }

    private function config(int $id): string
    {
        $value = $this->db->querySingle('SELECT config_json FROM ui_presets WHERE id = ' . $id);
        self::assertIsString($value);

        return $value;
    }

    /** @return array<string, string> */
    private function settings(): array
    {
        $rows = $this->db->query('SELECT setting_key, setting_value FROM app_settings ORDER BY setting_key');
        self::assertNotFalse($rows);
        $settings = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            self::assertIsString($row['setting_key']);
            self::assertIsString($row['setting_value']);
            $settings[$row['setting_key']] = $row['setting_value'];
        }
        $rows->finalize();

        return $settings;
    }
}
