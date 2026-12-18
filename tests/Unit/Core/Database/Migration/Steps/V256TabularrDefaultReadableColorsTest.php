<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V251TabularrDefaultLeavesFileTypeIcons;
use App\Core\Database\Migration\Steps\V256TabularrDefaultReadableColors;
use App\Core\Database\Migration\Steps\V260TabularrDefaultStylesProviderFacts;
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
 * V256 gives a Tabularr Default that still holds exactly what a new install saved the colors the
 * template now has, and leaves every other style preset as it is.
 *
 * An unchanged Tabularr Default holds one of three texts at v255: the three forms V251 knows, each
 * without File Type Icons, because V252 to V255 leave style presets alone. The test makes the
 * three by running V251 on its own fixtures, so each is the exact text this step reads. Each comes
 * out as a text V260 knows, which carries the newest on to what a new install saves. A preset with
 * any change, a renamed one, and every other preset keep their text, and a second run changes
 * nothing more.
 */
final class V256TabularrDefaultReadableColorsTest extends TestCase
{
    private const string V251_FIXTURES = '/tests/Fixtures/Styles/TabularrDefaultWithFileTypeIcons/';

    /** The color each rule takes, by the key of its decoration, as the template now has them. */
    private const array NEW_COLORS = [
        'fsb_movie' => ['textColor' => 'contrast'],
        'fsb_series' => ['textColor' => 'contrast'],
        'fsb_album' => ['textColor' => 'contrast'],
        'bb_movie' => ['textColor' => 'contrast'],
        'bb_series' => ['textColor' => 'contrast'],
        'bb_album' => ['textColor' => 'contrast'],
        'tf_forced_text' => ['iconColor' => 'warning-icon'],
        'tf_forced_audio' => ['iconColor' => 'warning-icon'],
        'tf_commentary' => ['iconColor' => 'warning-icon'],
        'tf_sdh' => ['iconColor' => 'info'],
        'pr_interlace' => ['iconColor' => 'warning-icon'],
        'pr_vfr' => ['iconColor' => 'warning-icon'],
        'mid_title_tvdb_id' => ['iconColor' => 'warning-icon'],
        'mid_title_tmdb_id' => ['iconColor' => 'warning-icon'],
        'mid_title_imdb_id' => ['iconColor' => 'warning-icon'],
        'mid_title_tvmaze_id' => ['iconColor' => 'warning-icon'],
        'mid_title_musicbrainz_artist_id' => ['iconColor' => 'warning-icon'],
        'mid_title_musicbrainz_release_group_id' => ['iconColor' => 'warning-icon'],
        'mid_title_musicbrainz_release_id' => ['iconColor' => 'warning-icon'],
    ];

    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = self::presetTable();
    }

    public function testItTargetsTwoHundredFiftySix(): void
    {
        self::assertSame(256, (new V256TabularrDefaultReadableColors())->targetVersion());
    }

    /** @return iterable<string, array{string}> */
    public static function shippedForms(): iterable
    {
        yield 'the first template' => ['first.json'];
        yield 'the template with the bars behind size and bitrate' => ['second.json'];
        yield 'the template with the language and country columns' => ['third.json'];
    }

    #[DataProvider('shippedForms')]
    public function testAnUntouchedTabularrDefaultTakesTheNewColorsAndNothingElse(string $fixture): void
    {
        $shipped = self::formAtV255($fixture);
        self::assertContains(hash('sha256', $shipped), V256TabularrDefaultReadableColors::SHIPPED_FORMS, 'the step knows the form');
        $id = $this->insert('style', 'Tabularr Default', $shipped);

        $this->apply();
        $this->apply();

        $expected = self::decode($shipped);
        $changed = 0;
        foreach ($expected['styles'] as $index => $rule) {
            $colors = self::NEW_COLORS[Cast::toString($rule['id'] ?? '')] ?? null;
            $decoration = $rule['decoration'] ?? null;
            if ($colors !== null && is_array($decoration)) {
                $rule['decoration'] = array_replace($decoration, $colors);
                $expected['styles'][$index] = $rule;
                $changed++;
            }
        }
        self::assertSame(count(self::NEW_COLORS), $changed, 'the shipped form holds every rule once');
        self::assertSame($expected, self::decode($this->config($id)));
        self::assertNotSame('2026-11-25 10:00:00', $this->db->querySingle('SELECT updated_at FROM ui_presets WHERE id = ' . $id));
    }

    /** The next step that rewrites Tabularr Default knows the text, so the chain reaches what a new install saves. */
    #[DataProvider('shippedForms')]
    public function testEachFormBecomesOneTheNextStepKnows(string $fixture): void
    {
        $id = $this->insert('style', 'Tabularr Default', self::formAtV255($fixture));

        $this->apply();

        self::assertContains(hash('sha256', $this->config($id)), V260TabularrDefaultStylesProviderFacts::SHIPPED_FORMS);
    }

    /** @return iterable<string, array{string}> */
    public static function oneChange(): iterable
    {
        yield 'a rule turned off' => ['turn off'];
        yield 'the File Size bar given black text' => ['black'];
        yield 'a missing ID mark given another color' => ['mark'];
        yield 'a rule removed' => ['remove'];
        yield 'a rule added' => ['add'];
        yield 'two rules swapped' => ['swap'];
    }

    #[DataProvider('oneChange')]
    public function testATabularrDefaultWithOneChangeKeepsItsColors(string $change): void
    {
        $edited = Json::encodeValue(self::changed(self::decode(self::formAtV255('third.json')), $change), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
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
            if (!is_array($rule['decoration'])) {
                continue;
            }
            if ($change === 'black' && $rule['id'] === 'fsb_movie') {
                $styles[$index]['decoration'] = ['textColor' => '#000000'] + $rule['decoration'];
            }
            if ($change === 'mark' && $rule['id'] === 'mid_title_imdb_id') {
                $styles[$index]['decoration'] = ['iconColor' => 'style-red'] + $rule['decoration'];
            }
        }
        match ($change) {
            'turn off' => $styles[0] = ['enabled' => false] + $first,
            'remove' => array_pop($styles),
            'add' => $styles[] = ['id' => 'mine'] + $first,
            'swap' => [$styles[0], $styles[1]] = [$styles[1], $first],
            default => null,
        };
        $config['styles'] = $styles;

        return $config;
    }

    public function testTheSameRulesUnderAnotherNameOrAnotherKindStay(): void
    {
        $shipped = self::formAtV255('third.json');
        $renamed = $this->insert('style', 'My Styles', $shipped);
        $column = $this->insert('column', 'Tabularr Default', $shipped);
        $essentials = $this->insert('style', 'Essentials', '{"version":2,"styles":[{"id":"fsb_movie","decoration":{"textColor":""}}]}');

        $this->apply();

        self::assertSame($shipped, $this->config($renamed));
        self::assertSame($shipped, $this->config($column));
        self::assertSame('{"version":2,"styles":[{"id":"fsb_movie","decoration":{"textColor":""}}]}', $this->config($essentials));
    }

    public function testNoTabularrDefaultChangesNothing(): void
    {
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply();

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    public function testFailurePreservesThePreviousDatabase(): void
    {
        $this->insert('style', 'Tabularr Default', self::formAtV255('third.json'));
        $this->db->failNext('prepare', 'UPDATE ui_presets');
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run256();

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    /**
     * The text an unchanged Tabularr Default holds at v255 when a new install saved the given
     * V251 fixture: V251's own output, since no later step touches a style preset.
     */
    private static function formAtV255(string $fixture): string
    {
        $text = file_get_contents(dirname(__DIR__, 6) . self::V251_FIXTURES . $fixture);
        self::assertIsString($text);
        $db = self::presetTable();
        $statement = $db->prepare("INSERT INTO ui_presets (kind, name, config_json) VALUES ('style', 'Tabularr Default', :config)");
        self::assertNotFalse($statement);
        $statement->bindValue(':config', $text, SQLITE3_TEXT);
        $statement->execute();
        $statement->close();
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $result = (new V251TabularrDefaultLeavesFileTypeIcons())->apply($db, new SchemaDdlOperations($main, $logger), $logger);
        self::assertTrue($result->isSuccess(), $result->getMessage());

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
        $result = $this->run256();
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run256(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return (new V256TabularrDefaultReadableColors())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
    }
}
