<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V313TemplateCopiesTakeTheirFixes;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaTable\Presets\UiPresetRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * V313 gives a column or filter preset that holds exactly what an install saved from a fixed template
 * the template's fixes, and leaves every other preset as it is.
 *
 * Each template's form at v312 is the file this version fixed, as v312 shipped it, which
 * `tests/Fixtures/TemplateCopies/templates-at-v312.json` keeps. It goes into the database through the
 * repository's own import, the path a new install and Templates take, so the text the step reads is the
 * text a real install stored, and it must come out as the import stores the template this version ships.
 * A copy with one change, a renamed copy, a preset a person made under a template's name, a copy whose
 * description a person wrote, and a starter preset that follows its template keep what a person chose,
 * and a second run changes nothing more.
 */
final class V313TemplateCopiesTakeTheirFixesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string AT_V347 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v347.json';
    private const string AT_V312 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v312.json';
    private const string AT_V313 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v313.json';
    private const string AT_V314 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v314.json';
    private const string AT_V320 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v320.json';
    private const string AT_V331 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v331.json';
    private const string AT_V332 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v332.json';

    /**
     * Movie Browser as V275 leaves the template of 2026-07-11: its Year and Codec columns named keys
     * that version no longer knew, an update made its formats `auto`, and V275 took its Title out.
     */
    private const array FIRST_MOVIE_BROWSER = [
        ['key' => 'file.filename', 'label' => 'Filename', 'format' => 'auto', 'width' => 'auto', 'pinned' => true, 'wrap' => false, 'enabled' => true],
        ['key' => 'video.width', 'label' => 'Resolution', 'format' => 'auto', 'width' => '100px', 'pinned' => false, 'wrap' => false, 'enabled' => true],
        ['key' => 'general.duration', 'label' => 'Duration', 'format' => 'auto', 'width' => '100px', 'pinned' => false, 'wrap' => false, 'enabled' => true],
        ['key' => 'file.file_size', 'label' => 'Size', 'format' => 'auto', 'width' => '100px', 'pinned' => false, 'wrap' => false, 'enabled' => true],
        ['key' => 'file.file_mtime', 'label' => 'Modified', 'format' => 'datetime', 'width' => '160px', 'pinned' => false, 'wrap' => false, 'enabled' => true],
    ];

    private SqliteConnection $db;
    private UiPresetRepository $repo;

    protected function setUp(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->createTemporaryDirectory('v313-presets'));
        $main = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        $this->db = $main->getDb();
        $runtime = self::createStub(RuntimeDatabase::class);
        $runtime->method('ensureAttached')->willReturn(Result::success());
        $cache = self::createStub(CacheSchema::class);
        $cache->method('ensure')->willReturn(Result::success());
        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $main,
            self::createStub(LoggerInterface::class),
            $runtime,
            $cache,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
        $this->repo = new UiPresetRepository($main, self::createStub(LoggerInterface::class), new ResultHandler(self::createStub(LoggerInterface::class)), new SqliteRunnerFactory());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsThreeHundredThirteen(): void
    {
        self::assertSame(313, (new V313TemplateCopiesTakeTheirFixes())->targetVersion());
    }

    /** @return iterable<string, array{string}> */
    public static function fixedTemplates(): iterable
    {
        foreach (array_keys(self::atV312()) as $id) {
            yield $id => [$id];
        }
    }

    /**
     * A copy saved at v312 holds afterwards what the import stores of the template this version ships,
     * its description included.
     */
    #[DataProvider('fixedTemplates')]
    public function testAnUnchangedCopyTakesTheFixesOfItsTemplate(string $id): void
    {
        [$kind] = explode('/', $id);
        $then = self::atV312()[$id];
        $now = self::present($id);
        $this->import([['type' => $kind, 'name' => $then['name'], 'config' => $then['config'], 'description' => $then['description']]]);
        $this->import([['type' => $kind, 'name' => 'Present ' . $now['name'], 'config' => $now['config'], 'description' => $now['description']]]);

        $this->apply();

        [$config, $description] = $this->stored($kind, $then['name']);
        [$expected, $expectedDescription] = $this->stored($kind, 'Present ' . $now['name']);
        self::assertSame(
            V313TemplateCopiesTakeTheirFixes::canonical($kind, json_decode($expected, true)),
            V313TemplateCopiesTakeTheirFixes::canonical($kind, json_decode($config, true)),
            $id,
        );
        self::assertSame($expectedDescription, $description, $id);
    }

    public function testAnEarlierFormTakesTheResolutionColumnAndKeepsItsOtherColumns(): void
    {
        $this->import([['type' => 'column', 'name' => 'Movie Browser', 'config' => self::FIRST_MOVIE_BROWSER]]);

        $this->apply();

        $columns = array_map(Cast::toStringKeyedArray(...), Cast::toList(json_decode($this->stored('column', 'Movie Browser')[0], true)));
        $expected = self::FIRST_MOVIE_BROWSER;
        $expected[1]['key'] = 'video.resolution';
        self::assertSame(array_column($expected, 'key'), array_column($columns, 'key'));
        self::assertSame(array_column($expected, 'label'), array_column($columns, 'label'));
        self::assertSame('datetime', $columns[4]['format'] ?? null, 'every other column keeps its settings');
    }

    /**
     * A copy someone widened, a renamed copy, a preset someone made under a template's name, and a copy
     * saved from this version's template keep their text.
     */
    public function testAChangedCopyARenamedCopyAPersonsOwnPresetAndAFixedCopyStay(): void
    {
        $movie = self::atV312()['column/movie-browser'];
        $widened = array_map(Cast::toStringKeyedArray(...), Cast::toList($movie['config']));
        $widened[3]['width'] = '120px';
        $lossless = self::atV312()['filter/lossless-audio'];
        $this->import([
            ['type' => 'column', 'name' => 'Movie Browser', 'config' => $widened, 'description' => $movie['description']],
            ['type' => 'column', 'name' => 'My Movies', 'config' => $movie['config'], 'description' => $movie['description']],
            ['type' => 'column', 'name' => 'TV Episode Browser', 'config' => [['key' => 'file.filename', 'label' => 'Filename', 'width' => 'auto', 'format' => 'auto', 'pinned' => true, 'wrap' => false, 'enabled' => true], ['key' => 'video.width', 'label' => 'Resolution', 'width' => '100px', 'format' => 'auto', 'pinned' => false, 'wrap' => false, 'enabled' => true]]],
            ['type' => 'filter', 'name' => 'Lossless Audio', 'config' => ['rules' => [['source' => 'audio', 'field' => 'format', 'operator' => 'eq', 'values' => ['FLAC']]], 'additional_files' => ''], 'description' => $lossless['description']],
            ['type' => 'column', 'name' => 'Audio Review', 'config' => self::present('column/audio-review')['config'], 'description' => self::present('column/audio-review')['description']],
        ]);
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply();

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    public function testACopyWhoseDescriptionAPersonWroteTakesTheFixAndKeepsTheirDescription(): void
    {
        $movie = self::atV312()['column/movie-browser'];
        $this->import([['type' => 'column', 'name' => 'Movie Browser', 'config' => $movie['config'], 'description' => 'My films.']]);

        $this->apply();

        [$config, $description] = $this->stored('column', 'Movie Browser');
        self::assertContains('video.resolution', array_column(Cast::toList(json_decode($config, true)), 'key'));
        self::assertSame('My films.', $description);
    }

    /** A starter preset that holds a starter record follows its template on the next boot instead. */
    public function testAStarterPresetThatFollowsItsTemplateStays(): void
    {
        $movie = self::atV312()['column/movie-browser'];
        $this->import([['type' => 'column', 'name' => 'Movie Browser', 'config' => $movie['config'], 'description' => $movie['description']]]);
        $this->db->exec("UPDATE ui_presets SET source_json = '{\"origin\":\"included\",\"starter\":{\"template\":\"movie-browser\",\"template_fingerprint\":\"" . str_repeat('a', 64) . "\",\"saved_fingerprint\":\"" . str_repeat('b', 64) . "\"}}' WHERE name = 'Movie Browser'");
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply();

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    public function testASecondRunChangesNothing(): void
    {
        $then = self::atV312()['filter/dts-hd-audio'];
        $this->import([['type' => 'filter', 'name' => $then['name'], 'config' => $then['config'], 'description' => $then['description']]]);
        $this->apply();
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply();

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    public function testFailurePreservesThePreviousDatabase(): void
    {
        $then = self::atV312()['column/quality-review'];
        $this->import([['type' => 'column', 'name' => $then['name'], 'config' => $then['config']]]);
        $stored = $this->stored('column', $then['name'])[0];
        $db = new MigrationFailureConnection(':memory:');
        $db->exec("CREATE TABLE ui_presets (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, name TEXT NOT NULL, config_json TEXT NOT NULL, description TEXT NOT NULL DEFAULT '', source_json TEXT NOT NULL DEFAULT '', updated_at TEXT NOT NULL DEFAULT '2026-12-08 10:00:00')");
        $statement = $db->prepare("INSERT INTO ui_presets (kind, name, config_json) VALUES ('column', 'Quality Review', :config)");
        self::assertNotFalse($statement);
        $statement->bindValue(':config', $stored, SQLITE3_TEXT);
        $statement->execute();
        $statement->close();
        $db->failNext('prepare', 'UPDATE ui_presets');
        $before = MigrationDatabaseSnapshot::read($db);

        $result = $this->runStep($db);

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($db));
    }

    private function apply(): void
    {
        $result = $this->runStep($this->db);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function runStep(SqliteConnection $db): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);

        return (new V313TemplateCopiesTakeTheirFixes())->apply($db, new SchemaDdlOperations($main, $logger), $logger);
    }

    /** @param list<array<string, mixed>> $rows */
    private function import(array $rows): void
    {
        $imported = $this->repo->importUserPresets($rows);
        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame(count($rows), $imported->getValue());
    }

    /** @return array{string, string} The stored config and description of the preset of a kind and name. */
    private function stored(string $kind, string $name): array
    {
        $statement = $this->db->prepare('SELECT config_json, description FROM ui_presets WHERE kind = :kind AND name = :name');
        self::assertNotFalse($statement);
        $statement->bindValue(':kind', $kind, SQLITE3_TEXT);
        $statement->bindValue(':name', $name, SQLITE3_TEXT);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        $statement->close();
        self::assertIsArray($row, $kind . ' ' . $name);

        return [Cast::toString($row['config_json']), Cast::toString($row['description'])];
    }

    /** @return array<string, array{name: string, description: string, config: array<array-key, mixed>}> */
    private static function atV312(): array
    {
        /** @var array<string, array{name: string, description: string, config: array<array-key, mixed>}> */
        return json_decode((string) file_get_contents(self::AT_V312), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The template this version ships: its form at v313 that
     * `tests/Fixtures/TemplateCopies/templates-at-v313.json` keeps, where a later version changed it,
     * or else its form at v314 that `templates-at-v314.json` keeps, where step 315 changed it, or else
     * its form at v320 that `templates-at-v320.json` keeps, where step 321 changed it, or else its
     * form at v331 that `templates-at-v331.json` keeps, where step 332 changed it, or else
     * its form at v332 that `templates-at-v332.json` keeps, where step 333 changed it, or else its
     * form at v347 that `templates-at-v347.json` keeps, so a later fix of the template changes no test here.
     *
     * @return array{name: string, description: string, config: array<array-key, mixed>}
     */
    private static function present(string $id): array
    {
        /** @var array<string, array{name: string, description: string, config: array<array-key, mixed>}> $atV313 */
        $atV313 = json_decode((string) file_get_contents(self::AT_V313), true, 512, JSON_THROW_ON_ERROR);
        if (isset($atV313[$id])) {
            return $atV313[$id];
        }
        /** @var array<string, array{name: string, description: string, config: array<array-key, mixed>}> $atV314 */
        $atV314 = json_decode((string) file_get_contents(self::AT_V314), true, 512, JSON_THROW_ON_ERROR);
        if (isset($atV314[$id])) {
            return $atV314[$id];
        }
        /** @var array<string, array{name: string, description: string, config: array<array-key, mixed>}> $atV320 */
        $atV320 = json_decode((string) file_get_contents(self::AT_V320), true, 512, JSON_THROW_ON_ERROR);
        if (isset($atV320[$id])) {
            return $atV320[$id];
        }
        /** @var array<string, array{name: string, description: string, config: array<array-key, mixed>}> $atV331 */
        $atV331 = json_decode((string) file_get_contents(self::AT_V331), true, 512, JSON_THROW_ON_ERROR);
        if (isset($atV331[$id])) {
            return $atV331[$id];
        }
        /** @var array<string, array{name: string, description: string, config: array<array-key, mixed>}> $atV332 */
        $atV332 = json_decode((string) file_get_contents(self::AT_V332), true, 512, JSON_THROW_ON_ERROR);
        if (isset($atV332[$id])) {
            return $atV332[$id];
        }

        /** @var array<string, array{name: string, description: string, config: array<array-key, mixed>}> $atV347 */
        $atV347 = json_decode((string) file_get_contents(self::AT_V347), true, 512, JSON_THROW_ON_ERROR);

        return $atV347[$id];
    }
}
