<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Migration\Steps\V251TabularrDefaultLeavesFileTypeIcons;
use App\Core\Database\Migration\Steps\V256TabularrDefaultReadableColors;
use App\Core\Database\Migration\Steps\V260TabularrDefaultStylesProviderFacts;
use App\Core\Database\Migration\Steps\V263TabularrDefaultReadableMeters;
use App\Core\Database\Migration\Steps\V265TabularrDefaultLeavesTvdbRatingTmdb;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V263 lights the middle of the meters of a Tabularr Default that still holds exactly what a new
 * install saved in `warning-icon`, as the template now does, and leaves every other style preset
 * as it is.
 *
 * An unchanged Tabularr Default holds one of three texts at v262: the three forms V260 writes from
 * the three V256 leaves, which come from the three V251 knows, because no other step touches a
 * style preset. The test makes the three by running V251, V256, and V260 on V251's own fixtures, so
 * each is the exact text this step reads, and each comes out as a form V265 knows. A preset with
 * any change, a renamed one, and every other preset keep their text, and a second run changes
 * nothing more.
 */
final class V263TabularrDefaultReadableMetersTest extends TestCase
{
    private const string V251_FIXTURES = '/tests/Fixtures/Styles/TabularrDefaultWithFileTypeIcons/';

    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = self::presetTable();
    }

    public function testItTargetsTwoHundredSixtyTwo(): void
    {
        self::assertSame(263, (new V263TabularrDefaultReadableMeters())->targetVersion());
    }

    /** @return iterable<string, array{string}> */
    public static function shippedForms(): iterable
    {
        yield 'the first template' => ['first.json'];
        yield 'the template with the bars behind size and bitrate' => ['second.json'];
        yield 'the template with the language and country columns' => ['third.json'];
    }

    #[DataProvider('shippedForms')]
    public function testAnUntouchedTabularrDefaultLightsItsMetersInTheWarningIconColorAndNothingElse(string $fixture): void
    {
        $shipped = self::formAtV262($fixture);
        self::assertContains(hash('sha256', $shipped), V263TabularrDefaultReadableMeters::SHIPPED_FORMS, 'the step knows the form');
        $id = $this->insert('style', 'Tabularr Default', $shipped);

        $this->apply();
        $this->apply();

        $expected = self::decode($shipped);
        $recolored = [];
        foreach ($expected['styles'] as $index => $rule) {
            $decoration = $rule['decoration'] ?? null;
            $display = is_array($decoration) ? ($decoration['display'] ?? null) : null;
            if (is_array($decoration) && is_array($display) && ($display['scale'] ?? null) === ['style-red', 'style-amber', 'style-green']) {
                $display['scale'] = ['style-red', 'warning-icon', 'style-green'];
                $decoration['display'] = $display;
                $expected['styles'][$index]['decoration'] = $decoration;
                $recolored[] = $rule['id'];
            }
        }
        self::assertSame(['cm', 'msm'], $recolored, 'the shipped form holds the two meters with the old amber');
        self::assertSame($expected, self::decode($this->config($id)));
        self::assertNotSame('2026-11-25 10:00:00', $this->db->querySingle('SELECT updated_at FROM ui_presets WHERE id = ' . $id));
    }

    /** The next step that rewrites Tabularr Default knows the text, so the chain reaches what a new install saves. */
    #[DataProvider('shippedForms')]
    public function testEachFormBecomesOneTheNextStepKnows(string $fixture): void
    {
        $id = $this->insert('style', 'Tabularr Default', self::formAtV262($fixture));

        $this->apply();

        self::assertContains(hash('sha256', $this->config($id)), V265TabularrDefaultLeavesTvdbRatingTmdb::SHIPPED_FORMS);
    }

    /** @return iterable<string, array{string}> */
    public static function oneChange(): iterable
    {
        yield 'a meter turned off' => ['turn off'];
        yield 'a meter given another middle color' => ['recolor'];
        yield 'a rule removed' => ['remove'];
        yield 'a rule added' => ['add'];
    }

    #[DataProvider('oneChange')]
    public function testATabularrDefaultWithOneChangeKeepsItsMeters(string $change): void
    {
        $edited = Json::encodeValue(self::changed(self::decode(self::formAtV262('third.json')), $change), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        self::assertIsString($edited);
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
        foreach ($styles as $index => $rule) {
            if ($rule['id'] !== 'cm') {
                continue;
            }
            if ($change === 'turn off') {
                $styles[$index] = ['enabled' => false] + $rule;
            }
            if ($change === 'recolor' && is_array($rule['decoration'])) {
                $decoration = $rule['decoration'];
                $decoration['display'] = ['scale' => ['style-red', 'style-yellow', 'style-green']] + (is_array($decoration['display'] ?? null) ? $decoration['display'] : []);
                $styles[$index]['decoration'] = $decoration;
            }
        }
        match ($change) {
            'remove' => array_pop($styles),
            'add' => $styles[] = ['id' => 'mine'] + $first,
            default => null,
        };
        $config['styles'] = $styles;

        return $config;
    }

    public function testTheSameRulesUnderAnotherNameOrAnotherKindStay(): void
    {
        $shipped = self::formAtV262('third.json');
        $renamed = $this->insert('style', 'My Styles', $shipped);
        $column = $this->insert('column', 'Tabularr Default', $shipped);

        $this->apply();

        self::assertSame($shipped, $this->config($renamed));
        self::assertSame($shipped, $this->config($column));
    }

    public function testNoTabularrDefaultChangesNothing(): void
    {
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply();

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    public function testFailurePreservesThePreviousDatabase(): void
    {
        $this->insert('style', 'Tabularr Default', self::formAtV262('third.json'));
        $this->db->failNext('prepare', 'UPDATE ui_presets');
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = self::runStep(new V263TabularrDefaultReadableMeters(), $this->db);

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    /**
     * The text an unchanged Tabularr Default holds at v262 when a new install saved the given V251
     * fixture: V251's output as V256 and V260 rewrite it, since no other step touches a style preset.
     */
    private static function formAtV262(string $fixture): string
    {
        $text = file_get_contents(dirname(__DIR__, 6) . self::V251_FIXTURES . $fixture);
        self::assertIsString($text);
        $db = self::presetTable();
        $statement = $db->prepare("INSERT INTO ui_presets (kind, name, config_json) VALUES ('style', 'Tabularr Default', :config)");
        self::assertNotFalse($statement);
        $statement->bindValue(':config', $text, SQLITE3_TEXT);
        $statement->execute();
        $statement->close();
        foreach ([new V251TabularrDefaultLeavesFileTypeIcons(), new V256TabularrDefaultReadableColors(), new V260TabularrDefaultStylesProviderFacts()] as $step) {
            $result = self::runStep($step, $db);
            self::assertTrue($result->isSuccess(), $result->getMessage());
        }

        return Cast::toString($db->querySingle('SELECT config_json FROM ui_presets'));
    }

    private static function presetTable(): MigrationFailureConnection
    {
        $db = new MigrationFailureConnection(':memory:');
        $db->exec(<<<'SQL'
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

        return $db;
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
        $result = self::runStep(new V263TabularrDefaultReadableMeters(), $this->db);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private static function runStep(MigrationStep $step, MigrationFailureConnection $db): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);

        return $step->apply($db, new SchemaDdlOperations($main, $logger), $logger);
    }
}
