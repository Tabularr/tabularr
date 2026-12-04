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
use App\Core\Database\Migration\Steps\V277TabularrDefaultBarsUnderNumber;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\MediaTable\Presets\StylePresetCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V277 draws the file size and bitrate bars of a Tabularr Default that still holds exactly what a
 * new install saved under their number, in the row's own text color, as the template now does, and
 * leaves every other style preset as it is.
 *
 * An unchanged Tabularr Default holds one of three texts at v276: the three forms V265 writes from
 * the three V263 leaves, which come from the three V251 knows, because no later step touches a
 * style preset that holds no `plex_not_sent`. The test makes the three by running V251, V256, V260,
 * V263, and V265 on V251's own fixtures, so each is the exact text this step reads. The newest of
 * them comes out as the text a new install of this version saved, byte for byte, which is the template
 * without the styles a later version added only for new installs. A preset with any
 * change, a renamed one, and every other preset keep their text, and a second run changes nothing.
 */
final class V277TabularrDefaultBarsUnderNumberTest extends TestCase
{
    private const string V251_FIXTURES = '/tests/Fixtures/Styles/TabularrDefaultWithFileTypeIcons/';

    private const string TEMPLATE = '/web/assets/templates/style/tabularr-default.json';

    private const array BARS = ['fsb_movie', 'fsb_series', 'fsb_album', 'bb_movie', 'bb_series', 'bb_album'];

    /**
     * The template's styles that came after this step: the gray X for No in Default and Forced. No
     * migration step carries them, because a starter preset an earlier version saved stays as it is,
     * so a new install alone has them.
     */
    private const array LATER_STYLES = ['tf_no_default_audio', 'tf_no_forced_audio', 'tf_no_default_text', 'tf_no_forced_text'];

    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = self::presetTable();
    }

    public function testItTargetsTwoHundredSeventySeven(): void
    {
        self::assertSame(277, (new V277TabularrDefaultBarsUnderNumber())->targetVersion());
    }

    /** @return iterable<string, array{string}> */
    public static function shippedForms(): iterable
    {
        yield 'the first template' => ['first.json'];
        yield 'the template with the bars behind size and bitrate' => ['second.json'];
        yield 'the template with the language and country columns' => ['third.json'];
    }

    #[DataProvider('shippedForms')]
    public function testAnUntouchedTabularrDefaultDrawsItsBarsUnderTheNumberAndChangesNothingElse(string $fixture): void
    {
        $shipped = self::formAtV276($fixture);
        self::assertContains(hash('sha256', $shipped), V277TabularrDefaultBarsUnderNumber::SHIPPED_FORMS, 'the step knows the form');
        $id = $this->insert('style', 'Tabularr Default', $shipped);

        $this->apply();
        $this->apply();

        $expected = self::decode($shipped);
        $moved = [];
        foreach ($expected['styles'] as $index => $rule) {
            if (!in_array($rule['id'] ?? null, self::BARS, true)) {
                continue;
            }
            $decoration = is_array($rule['decoration'] ?? null) ? $rule['decoration'] : [];
            $display = is_array($decoration['display'] ?? null) ? $decoration['display'] : [];
            if (($display['form'] ?? null) !== 'behind') {
                continue;
            }
            $moved[] = Cast::toString($rule['id']);
            $display['form'] = 'under';
            $decoration['display'] = $display;
            $decoration['textColor'] = '';
            $expected['styles'][$index]['decoration'] = $decoration;
        }
        self::assertSame(self::BARS, $moved, 'every shipped form draws the six bars behind the number');
        self::assertSame($expected, self::decode($this->config($id)));
        self::assertNotSame('2026-11-25 10:00:00', $this->db->querySingle('SELECT updated_at FROM ui_presets WHERE id = ' . $id));
    }

    public function testTheNewestFormBecomesWhatANewInstallSaves(): void
    {
        $id = $this->insert('style', 'Tabularr Default', self::formAtV276('third.json'));

        $this->apply();

        self::assertSame(self::newInstallText(), $this->config($id));
    }

    /** @return iterable<string, array{string}> */
    public static function oneChange(): iterable
    {
        yield 'a bar given another form' => ['beside'];
        yield 'a bar given another color' => ['color'];
        yield 'a rule removed' => ['remove'];
    }

    #[DataProvider('oneChange')]
    public function testATabularrDefaultWithOneChangeKeepsItsBars(string $change): void
    {
        $edited = Json::encodeValue(self::changed(self::decode(self::formAtV276('third.json')), $change), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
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
        foreach ($styles as $index => $rule) {
            $decoration = $rule['decoration'] ?? null;
            $display = is_array($decoration) ? ($decoration['display'] ?? null) : null;
            if ($rule['id'] !== 'fsb_movie' || !is_array($decoration) || !is_array($display)) {
                continue;
            }
            match ($change) {
                'beside' => $display['form'] = 'beside',
                'color' => $display['color'] = 'style-green',
                default => null,
            };
            $decoration['display'] = $display;
            $styles[$index]['decoration'] = $decoration;
        }
        if ($change === 'remove') {
            array_pop($styles);
        }
        $config['styles'] = $styles;

        return $config;
    }

    public function testTheSameRulesUnderAnotherNameOrAnotherKindStay(): void
    {
        $shipped = self::formAtV276('third.json');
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
        $this->insert('style', 'Tabularr Default', self::formAtV276('third.json'));
        $this->db->failNext('prepare', 'UPDATE ui_presets');
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = self::runStep(new V277TabularrDefaultBarsUnderNumber(), $this->db);

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    /**
     * The text an unchanged Tabularr Default holds at v276 when a new install saved the given V251
     * fixture: V251's output as V256, V260, V263, and V265 rewrite it.
     */
    private static function formAtV276(string $fixture): string
    {
        $text = file_get_contents(dirname(__DIR__, 6) . self::V251_FIXTURES . $fixture);
        self::assertIsString($text);
        $db = self::presetTable();
        $statement = $db->prepare("INSERT INTO ui_presets (kind, name, config_json) VALUES ('style', 'Tabularr Default', :config)");
        self::assertNotFalse($statement);
        $statement->bindValue(':config', $text, SQLITE3_TEXT);
        $statement->execute();
        $statement->close();
        foreach ([
            new V251TabularrDefaultLeavesFileTypeIcons(), new V256TabularrDefaultReadableColors(), new V260TabularrDefaultStylesProviderFacts(),
            new V263TabularrDefaultReadableMeters(), new V265TabularrDefaultLeavesTvdbRatingTmdb(),
        ] as $step) {
            $result = self::runStep($step, $db);
            self::assertTrue($result->isSuccess(), $result->getMessage());
        }

        return Cast::toString($db->querySingle('SELECT config_json FROM ui_presets'));
    }

    /** The text a new install saves for Tabularr Default: the template as the style preset save checks and stores it. */
    private static function newInstallText(): string
    {
        $template = json_decode((string) file_get_contents(dirname(__DIR__, 6) . self::TEMPLATE), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($template);
        $config = $template['config'] ?? null;
        self::assertIsArray($config);
        self::assertIsArray($config['styles'] ?? null);
        $later = array_filter($config['styles'], static fn(mixed $style): bool => is_array($style) && in_array($style['id'] ?? null, self::LATER_STYLES, true));
        self::assertCount(count(self::LATER_STYLES), $later, 'the template holds each later style');
        $config['styles'] = array_values(array_diff_key($config['styles'], $later));
        $checked = StylePresetCheck::forImport($config);
        self::assertTrue($checked->isSuccess(), $checked->getMessage());
        $text = Json::encodeValue($checked->getValue()['config'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        self::assertIsString($text);

        return $text;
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
        $result = self::runStep(new V277TabularrDefaultBarsUnderNumber(), $this->db);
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
