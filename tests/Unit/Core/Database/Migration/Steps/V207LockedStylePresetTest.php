<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V207LockedStylePreset;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationFailureConnection;

/**
 * V207 deletes the empty locked style preset and takes its id out of every saved choice, keeps a
 * filled one as a hidden preset under the same id, and touches no other preset.
 */
final class V207LockedStylePresetTest extends TestCase
{
    private const string FILLED = '{"version":2,"styles":[{"id":"a"}]}';

    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec(<<<'SQL'
            CREATE TABLE ui_presets (
                id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, name TEXT NOT NULL,
                is_system INTEGER NOT NULL DEFAULT 0, is_hidden INTEGER NOT NULL DEFAULT 0, config_json TEXT NOT NULL DEFAULT '[]'
            );
            CREATE TABLE app_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT);
            INSERT INTO ui_presets VALUES
                (1, 'style', 'Default', 1, 0, '{"version":2,"styles":[]}'),
                (2, 'rename', 'Scene cleanup', 1, 0, '{"version":1,"rules":{}}'),
                (5, 'style', 'Mine', 0, 0, '{"version":2,"styles":[]}'),
                (6, 'style', 'Put away', 0, 1, '{"version":2,"styles":[{"id":"b"}]}'),
                (7, 'tag_workspace', 'Anime', 0, 0, '{"version":1,"tag_key":"anime","style_preset_ids":["1","5"],"view":"flat"}'),
                (8, 'tag_workspace', 'Kids', 0, 0, '{"version":1,"tag_key":"kids","style_preset_ids":["1"],"view":"tree"}'),
                (9, 'tag_workspace', 'All', 0, 0, '{"version":1,"tag_key":"all","style_preset_ids":["__all__"]}'),
                (10, 'tag_workspace', 'Broken', 0, 0, '{"style_preset_ids":');
            SQL);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsTwoHundredAndSeven(): void
    {
        self::assertSame(207, (new V207LockedStylePreset())->targetVersion());
    }

    public function testTheEmptyLockedPresetIsGoneAndEveryOtherPresetIsLeft(): void
    {
        $before = $this->presets();

        self::assertTrue($this->apply()->isSuccess());

        unset($before[1]);
        $before[7]['config'] = str_replace('["1","5"]', '["5"]', $before[7]['config']);
        $before[8]['config'] = str_replace('["1"]', '[]', $before[8]['config']);
        self::assertSame($before, $this->presets());

        self::assertTrue($this->apply()->isSuccess());
        self::assertSame($before, $this->presets(), 'A second run changes nothing.');
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function choices(): array
    {
        return [
            'only the locked preset' => ['1', '__none__', ''],
            'the locked preset first' => ['1,5', '5', '5'],
            'the locked preset last, with spaces' => ['6, 5 ,1', '6,5', '6,5'],
            'other presets' => ['5,6', '5,6', '5,6'],
            'a longer id that starts with it' => ['11', '11', '11'],
            'all styles' => ['__all__', '__all__', '__all__'],
            'no styles' => ['__none__', '__none__', '__none__'],
            'last used' => ['last_used', 'last_used', 'last_used'],
            'nothing stored' => ['', '', ''],
        ];
    }

    #[DataProvider('choices')]
    public function testASavedChoiceKeepsItsOtherStyles(string $stored, string $default, string $lastUsed): void
    {
        $this->db->exec("INSERT INTO app_settings VALUES ('ui.default_style_presets', '" . $stored . "'), ('media_table.last_style_preset_ids', '" . $stored . "'), ('ui.default_column_preset', '1')");

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame($default, $this->setting('ui.default_style_presets'));
        self::assertSame($lastUsed, $this->setting('media_table.last_style_preset_ids'));
        self::assertSame('1', $this->setting('ui.default_column_preset'), 'A column choice names no style preset.');
    }

    public function testATagWorkspaceKeepsItsOtherStyles(): void
    {
        self::assertTrue($this->apply()->isSuccess());

        self::assertSame('{"version":1,"tag_key":"anime","style_preset_ids":["5"],"view":"flat"}', $this->presets()[7]['config']);
        self::assertSame('{"version":1,"tag_key":"kids","style_preset_ids":[],"view":"tree"}', $this->presets()[8]['config']);
        self::assertSame('{"version":1,"tag_key":"all","style_preset_ids":["__all__"]}', $this->presets()[9]['config']);
    }

    /** All Styles left it out and its own id turned it on, which is what a hidden preset does. */
    public function testAFilledLockedPresetIsKeptHiddenUnderItsId(): void
    {
        $this->db->exec("UPDATE ui_presets SET config_json = '" . self::FILLED . "' WHERE id = 1");
        $this->db->exec("INSERT INTO app_settings VALUES ('ui.default_style_presets', '1,5'), ('media_table.last_style_preset_ids', '1')");

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(['kind' => 'style', 'name' => 'Default', 'system' => 0, 'hidden' => 1, 'config' => self::FILLED], $this->presets()[1]);
        self::assertSame('1,5', $this->setting('ui.default_style_presets'));
        self::assertSame('1', $this->setting('media_table.last_style_preset_ids'));
        self::assertStringContainsString('"1","5"', $this->presets()[7]['config']);
    }

    /** A settings bundle finds a preset by its name, so the kept one takes a name of its own. */
    public function testAKeptPresetTakesAFreeName(): void
    {
        $this->db->exec("UPDATE ui_presets SET config_json = '" . self::FILLED . "' WHERE id = 1");
        $this->db->exec("UPDATE ui_presets SET name = 'DEFAULT' WHERE id = 5");
        $this->db->exec("UPDATE ui_presets SET name = 'Default (1)' WHERE id = 6");

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame('Default (2)', $this->presets()[1]['name']);
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function configs(): array
    {
        return [
            'no styles' => ['{"version":1,"styles":[]}', false],
            'the list it was first seeded with' => ['[]', false],
            'a version alone' => ['{"version":2}', false],
            'styles' => [self::FILLED, true],
            'rows of an older shape' => ['[{"field":"video.format"}]', true],
            'another key' => ['{"version":1,"styles":[],"rules":[1]}', true],
            'not readable' => ['{"version":', true],
        ];
    }

    #[DataProvider('configs')]
    public function testOnlyAPresetThatHoldsNothingIsDeleted(string $config, bool $kept): void
    {
        $this->db->exec("UPDATE ui_presets SET config_json = '" . $config . "' WHERE id = 1");

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame($kept, isset($this->presets()[1]));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function statements(): array
    {
        return [
            'begin' => ['exec', 'BEGIN IMMEDIATE'],
            'the presets' => ['prepare', "kind = 'style'"],
            'the deletion' => ['prepare', 'DELETE FROM ui_presets'],
            'a setting read' => ['prepare', 'SELECT setting_value'],
            'a setting write' => ['prepare', 'UPDATE app_settings'],
            'the workspaces' => ['prepare', "kind = 'tag_workspace'"],
            'a workspace write' => ['prepare', 'SET config_json'],
            'commit' => ['exec', 'COMMIT'],
        ];
    }

    #[DataProvider('statements')]
    public function testAFailingStatementLeavesEverythingAsItWas(string $operation, string $statement): void
    {
        $this->db->exec("INSERT INTO app_settings VALUES ('ui.default_style_presets', '1'), ('media_table.last_style_preset_ids', '1')");
        $before = $this->presets();
        $this->db->failNext($operation, $statement);

        self::assertTrue(@$this->apply()->isFailure());

        self::assertSame($before, $this->presets());
        self::assertSame('1', $this->setting('ui.default_style_presets'));
        self::assertTrue($this->apply()->isSuccess(), 'The next start runs the step again.');
    }

    public function testAFailureToUnlockLeavesThePresetLocked(): void
    {
        $this->db->exec("UPDATE ui_presets SET config_json = '" . self::FILLED . "' WHERE id = 1");
        $this->db->failNext('prepare', 'SET is_system');

        self::assertTrue(@$this->apply()->isFailure());

        self::assertSame(1, $this->presets()[1]['system']);
    }

    /** @return array<int, array{kind: string, name: string, system: int, hidden: int, config: string}> */
    private function presets(): array
    {
        $presets = [];
        $rows = $this->db->querySingle('SELECT json_group_array(json_array(id, kind, name, is_system, is_hidden, config_json)) FROM (SELECT * FROM ui_presets ORDER BY id)');
        foreach (Json::decodeArrayOrEmpty(Cast::toString($rows)) as $row) {
            [$id, $kind, $name, $system, $hidden, $config] = (is_array($row) ? array_values($row) : []) + [0, '', '', 0, 0, ''];
            $presets[Cast::toInt($id)] = ['kind' => Cast::toString($kind), 'name' => Cast::toString($name), 'system' => Cast::toInt($system), 'hidden' => Cast::toInt($hidden), 'config' => Cast::toString($config)];
        }

        return $presets;
    }

    private function setting(string $key): string
    {
        return Cast::toString($this->db->querySingle("SELECT setting_value FROM app_settings WHERE setting_key = '" . $key . "'"));
    }

    /** @return Result<null> */
    private function apply(): Result
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);

        return (new V207LockedStylePreset())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
    }
}
