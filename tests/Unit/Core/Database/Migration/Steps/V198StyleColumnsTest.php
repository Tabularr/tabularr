<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V198StyleColumns;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationFailureConnection;

/**
 * V198 turns a style's `source` and `field` into a list of one column and gives it empty Only
 * When rules. A second run changes nothing, other presets keep their bytes, and a failing
 * statement leaves the database as it was.
 */
final class V198StyleColumnsTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        (new CurrentSchema($main, new SchemaDdlOperations($main, self::createStub(LoggerInterface::class))))->create();
        self::assertTrue($this->db->exec('PRAGMA user_version = 197'));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsOneHundredNinetyEight(): void
    {
        self::assertSame(198, (new V198StyleColumns())->targetVersion());
    }

    public function testASavedStyleKeepsItsColumnTrackAndDecoration(): void
    {
        $this->preset(50, 'style', ['version' => 1, 'styles' => [self::style(['track' => 2]), self::style(['enabled' => false])]]);

        self::assertTrue($this->apply()->isSuccess());
        $once = $this->config(50);
        self::assertTrue($this->apply()->isSuccess());

        $expected = [
            'id' => 's', 'enabled' => true, 'columns' => [['source' => 'audio', 'field' => 'language']],
            'operator' => 'eq', 'values' => ['en'],
            'decoration' => ['icon' => 'utf:🇺🇸', 'iconOnly' => false], 'track' => 2, 'when' => [],
        ];
        self::assertEquals(['version' => 2, 'styles' => [$expected, ['enabled' => false] + array_diff_key($expected, ['track' => 2])]], $once);
        self::assertSame($once, $this->config(50));
    }

    public function testAnEmptyPresetTakesTheNewVersion(): void
    {
        $this->preset(50, 'style', ['version' => 1, 'styles' => []]);

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(['version' => 2, 'styles' => []], $this->config(50));
    }

    public function testOtherPresetsAndUnreadableOnesKeepTheirBytes(): void
    {
        $rules = ['rules' => [['source' => 'audio', 'field' => 'language', 'operator' => 'eq', 'values' => ['en']]]];
        $this->preset(50, 'filter', $rules);
        $this->preset(51, 'style', ['version' => 2, 'styles' => [['id' => 's', 'columns' => [], 'when' => []]]]);
        self::assertTrue($this->db->exec("INSERT INTO ui_presets (id, kind, name, config_json) VALUES (52, 'style', 'Broken', '{not json')"));

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame($rules, $this->config(50));
        self::assertSame(['version' => 2, 'styles' => [['id' => 's', 'columns' => [], 'when' => []]]], $this->config(51));
        self::assertSame('{not json', $this->db->querySingle('SELECT config_json FROM ui_presets WHERE id = 52'));
    }

    public function testAFailureLeavesThePresetsAsTheyWere(): void
    {
        $this->preset(50, 'style', ['version' => 1, 'styles' => [self::style([])]]);
        self::assertTrue($this->db->exec("CREATE TRIGGER refuse BEFORE UPDATE ON ui_presets BEGIN SELECT RAISE(ABORT, 'refused'); END"));

        $result = @$this->apply();

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('refused', $result->getMessage());
        self::assertSame(['version' => 1, 'styles' => [self::style([])]], $this->config(50));
    }

    /**
     * @param array<string, mixed> $over
     * @return array<string, mixed>
     */
    private static function style(array $over): array
    {
        return $over + [
            'id' => 's', 'enabled' => true, 'source' => 'audio', 'field' => 'language', 'operator' => 'eq',
            'values' => ['en'], 'decoration' => ['icon' => 'utf:🇺🇸', 'iconOnly' => false],
        ];
    }

    /** @param array<array-key, mixed> $config */
    private function preset(int $id, string $kind, array $config): void
    {
        $statement = $this->db->prepare('INSERT INTO ui_presets (id, kind, name, config_json) VALUES (:id, :kind, :name, :config)');
        self::assertNotFalse($statement);
        $statement->bindValue(':id', $id, SQLITE3_INTEGER);
        $statement->bindValue(':kind', $kind, SQLITE3_TEXT);
        $statement->bindValue(':name', 'Preset ' . $id, SQLITE3_TEXT);
        $statement->bindValue(':config', json_encode($config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
        $statement->close();
    }

    /** @return array<array-key, mixed> */
    private function config(int $id): array
    {
        return Json::decodeArrayOrEmpty(Cast::toString($this->db->querySingle('SELECT config_json FROM ui_presets WHERE id = ' . $id)));
    }

    /** @return Result<null> */
    private function apply(): Result
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);

        return (new V198StyleColumns())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
    }
}
