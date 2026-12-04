<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V251TabularrDefaultLeavesFileTypeIcons;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V251 takes the File Type Icons rule out of a Tabularr Default that still holds exactly what a
 * new install saved, and leaves every other style preset as it is.
 *
 * The fixtures are the three forms a Tabularr Default with the rule takes on an install at v250,
 * one for each version of the template that held the rule. Each was saved by the starter seeder
 * of its own version and then brought to v249 by the update, so each is the exact text this step
 * reads. A preset with any change, a renamed one, and every other preset keep their text byte for
 * byte, and applying twice changes nothing more.
 */
final class V251TabularrDefaultLeavesFileTypeIconsTest extends TestCase
{
    private const string FIXTURES = '/tests/Fixtures/Styles/TabularrDefaultWithFileTypeIcons/';

    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec(<<<'SQL'
            CREATE TABLE ui_presets (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                kind TEXT NOT NULL,
                name TEXT NOT NULL,
                is_system INTEGER NOT NULL DEFAULT 0,
                is_hidden INTEGER NOT NULL DEFAULT 0,
                config_json TEXT NOT NULL DEFAULT '[]',
                created_at TEXT NOT NULL DEFAULT '2026-11-25 10:00:00',
                updated_at TEXT NOT NULL DEFAULT '2026-11-25 10:00:00',
                source_json TEXT NOT NULL DEFAULT '',
                uid TEXT
            );
            SQL);
    }

    public function testItTargetsTwoHundredFiftyOne(): void
    {
        self::assertSame(251, (new V251TabularrDefaultLeavesFileTypeIcons())->targetVersion());
    }

    /** @return iterable<string, array{string}> */
    public static function shippedForms(): iterable
    {
        yield 'the first template' => ['first.json'];
        yield 'the template with the bars behind size and bitrate' => ['second.json'];
        yield 'the template with the language and country columns' => ['third.json'];
    }

    #[DataProvider('shippedForms')]
    public function testAnUntouchedTabularrDefaultLosesOnlyTheFileTypeIconsRule(string $fixture): void
    {
        $shipped = self::fixture($fixture);
        $id = $this->insert('style', 'Tabularr Default', $shipped);

        $this->apply();
        $this->apply();

        $expected = self::decode($shipped);
        $expected['styles'] = array_values(array_filter(
            $expected['styles'],
            static fn(array $rule): bool => $rule['id'] !== 'fti',
        ));
        self::assertSame($expected, self::decode($this->config($id)));
        self::assertCount(count(self::decode($shipped)['styles']) - 1, $expected['styles'], 'the shipped form held the rule once');
        self::assertNotSame('2026-11-25 10:00:00', $this->db->querySingle('SELECT updated_at FROM ui_presets WHERE id = ' . $id));
    }

    /** @return iterable<string, array{string}> */
    public static function oneChange(): iterable
    {
        yield 'a rule turned off' => ['turn off'];
        yield 'the File Type Icons rule given a color' => ['color'];
        yield 'a rule removed' => ['remove'];
        yield 'a rule added' => ['add'];
        yield 'two rules swapped' => ['swap'];
    }

    #[DataProvider('oneChange')]
    public function testATabularrDefaultWithOneChangeKeepsEveryRule(string $change): void
    {
        $edited = json_encode(self::changed(self::decode(self::fixture('third.json')), $change), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $id = $this->insert('style', 'Tabularr Default', $edited);

        $this->apply();

        self::assertSame($edited, $this->config($id));
    }

    /**
     * The shipped config with the one change a person made in the Style Preset Builder.
     *
     * @param array{version: int, styles: list<array<string, mixed>>} $config
     * @return array{version: int, styles: list<array<string, mixed>>}
     */
    private static function changed(array $config, string $change): array
    {
        $styles = $config['styles'];
        $first = $styles[0];
        switch ($change) {
            case 'turn off':
                $styles[0] = ['enabled' => false] + $first;
                break;
            case 'color':
                foreach ($styles as $index => $rule) {
                    if ($rule['id'] === 'fti' && is_array($rule['decoration'])) {
                        $styles[$index]['decoration'] = ['iconColor' => 'teal'] + $rule['decoration'];
                    }
                }
                break;
            case 'remove':
                array_pop($styles);
                break;
            case 'add':
                $styles[] = ['id' => 'mine'] + $first;
                break;
            case 'swap':
                [$styles[0], $styles[1]] = [$styles[1], $first];
                break;
        }
        $config['styles'] = $styles;

        return $config;
    }

    public function testTheSameRulesUnderAnotherNameOrAnotherKindStay(): void
    {
        $shipped = self::fixture('third.json');
        $renamed = $this->insert('style', 'My Styles', $shipped);
        $column = $this->insert('column', 'Tabularr Default', $shipped);
        $essentials = $this->insert('style', 'Essentials', '{"version":2,"styles":[{"id":"fti","enabled":true}]}');

        $this->apply();

        self::assertSame($shipped, $this->config($renamed));
        self::assertSame($shipped, $this->config($column));
        self::assertSame('{"version":2,"styles":[{"id":"fti","enabled":true}]}', $this->config($essentials));
    }

    public function testNoTabularrDefaultChangesNothing(): void
    {
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply();

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    public function testFailurePreservesThePreviousDatabase(): void
    {
        $this->insert('style', 'Tabularr Default', self::fixture('third.json'));
        $this->db->failNext('prepare', 'UPDATE ui_presets');
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run251();

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    private static function fixture(string $name): string
    {
        $text = file_get_contents(dirname(__DIR__, 6) . self::FIXTURES . $name);
        self::assertIsString($text);

        return $text;
    }

    /** @return array{version: int, styles: list<array<string, mixed>>} */
    private static function decode(string $json): array
    {
        /** @var array{version: int, styles: list<array<string, mixed>>} */
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    private function insert(string $kind, string $name, string $config): int
    {
        $statement = $this->db->prepare('INSERT INTO ui_presets (kind, name, config_json) VALUES (:kind, :name, :config)');
        self::assertNotFalse($statement);
        $statement->bindValue(':kind', $kind, SQLITE3_TEXT);
        $statement->bindValue(':name', $name, SQLITE3_TEXT);
        $statement->bindValue(':config', $config, SQLITE3_TEXT);
        $statement->execute();
        $statement->close();

        return $this->db->lastInsertRowID();
    }

    private function config(int $id): string
    {
        return Cast::toString($this->db->querySingle('SELECT config_json FROM ui_presets WHERE id = ' . $id));
    }

    private function apply(): void
    {
        $result = $this->run251();
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run251(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return (new V251TabularrDefaultLeavesFileTypeIcons())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
    }
}
