<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V313TemplateCopiesTakeTheirFixes;
use App\Core\Database\Migration\Steps\V314TemplateCopiesTakeTheSecondFixes;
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
 * V314 gives a column, filter, or style preset that holds exactly what an install saved from a fixed
 * template the template's fixes, its new name among them, and leaves every other preset as it is.
 *
 * Each template's form at v313 is the file this version fixed, as v313 shipped it, which
 * `tests/Fixtures/TemplateCopies/templates-at-v313.json` keeps. It goes into the database through the
 * repository's own import, the path a new install and Templates take, so the text the step reads is the
 * text a real install stored, and it must come out as the import stores the template this version ships,
 * with the template's name. A copy saved at v312 takes schema step 313 and then this one and comes out
 * the same. A copy with one change, a renamed copy, a preset a person made under a template's name, a
 * copy whose description a person wrote, and a starter preset that follows its template keep what a
 * person chose, a new name that another preset already has is left to that preset, and a second run
 * changes nothing more.
 */
final class V314TemplateCopiesTakeTheSecondFixesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string AT_V347 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v347.json';
    private const string AT_V312 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v312.json';
    private const string AT_V313 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v313.json';
    private const string AT_V314 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v314.json';
    private const string AT_V320 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v320.json';
    private const string AT_V331 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v331.json';
    private const string AT_V332 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v332.json';

    private SqliteConnection $db;
    private UiPresetRepository $repo;

    protected function setUp(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->createTemporaryDirectory('v314-presets'));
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

    public function testItTargetsThreeHundredFourteen(): void
    {
        self::assertSame(314, (new V314TemplateCopiesTakeTheSecondFixes())->targetVersion());
    }

    /** @return iterable<string, array{string}> */
    public static function fixedTemplates(): iterable
    {
        foreach (array_keys(self::atV313()) as $id) {
            yield $id => [$id];
        }
    }

    /**
     * A copy saved at v313 holds afterwards what the import stores of the template this version ships,
     * under the template's name and with its description.
     */
    #[DataProvider('fixedTemplates')]
    public function testAnUnchangedCopyTakesTheFixesOfItsTemplate(string $id): void
    {
        [$kind] = explode('/', $id);
        $then = self::atV313()[$id];
        $now = self::present($id);
        $this->import([['type' => $kind, 'name' => $then['name'], 'config' => $then['config'], 'description' => $then['description']]]);
        $this->import([['type' => $kind, 'name' => 'Present ' . $now['name'], 'config' => $now['config'], 'description' => $now['description']]]);

        $this->apply();

        self::assertSame([], $this->names($kind, $then['name'] === $now['name'] ? 'none' : $then['name']), $id . ' leaves no copy under its old name');
        [$config, $description] = $this->stored($kind, $now['name']);
        [$expected, $expectedDescription] = $this->stored($kind, 'Present ' . $now['name']);
        self::assertSame(
            V313TemplateCopiesTakeTheirFixes::canonical($kind, json_decode($expected, true)),
            V313TemplateCopiesTakeTheirFixes::canonical($kind, json_decode($config, true)),
            $id,
        );
        self::assertSame($expectedDescription, $description, $id);
    }

    /** @return iterable<string, array{string}> */
    public static function templatesFixedTwice(): iterable
    {
        foreach (array_keys(array_intersect_key(self::atV313(), self::atV312())) as $id) {
            yield $id => [$id];
        }
    }

    /** A copy saved at v312 takes schema step 313 and then this one, and holds the template this version ships. */
    #[DataProvider('templatesFixedTwice')]
    public function testACopyFromBeforeStep313TakesBothStepsFixes(string $id): void
    {
        [$kind] = explode('/', $id);
        $then = self::atV312()[$id];
        $now = self::present($id);
        $this->import([['type' => $kind, 'name' => $then['name'], 'config' => $then['config'], 'description' => $then['description']]]);
        $this->import([['type' => $kind, 'name' => 'Present ' . $now['name'], 'config' => $now['config'], 'description' => $now['description']]]);

        self::assertTrue($this->runStep($this->db, new V313TemplateCopiesTakeTheirFixes())->isSuccess());
        $this->apply();

        self::assertSame(
            V313TemplateCopiesTakeTheirFixes::canonical($kind, json_decode($this->stored($kind, 'Present ' . $now['name'])[0], true)),
            V313TemplateCopiesTakeTheirFixes::canonical($kind, json_decode($this->stored($kind, $now['name'])[0], true)),
            $id,
        );
    }

    /**
     * A copy someone widened, a renamed copy, a filter someone made under a template's name, a style
     * someone recolored, and a copy saved from this version's template keep their text.
     */
    public function testAChangedCopyARenamedCopyAPersonsOwnPresetAndAFixedCopyStay(): void
    {
        $links = self::atV313()['column/library-links'];
        $widened = array_map(Cast::toStringKeyedArray(...), Cast::toList($links['config']));
        $widened[2]['width'] = '90px';
        $marks = self::atV313()['style/yes-and-no-marks'];
        $recolored = Cast::toStringKeyedArray($marks['config']);
        $styles = array_map(Cast::toStringKeyedArray(...), Cast::toList($recolored['styles']));
        $styles[0]['decoration'] = ['iconColor' => 'style-purple'] + Cast::toStringKeyedArray($styles[0]['decoration']);
        $recolored['styles'] = $styles;
        $people = self::present('column/people-and-ratings');
        $this->import([
            ['type' => 'column', 'name' => 'Library Links', 'config' => $widened, 'description' => $links['description']],
            ['type' => 'column', 'name' => 'My Links', 'config' => $links['config'], 'description' => $links['description']],
            ['type' => 'filter', 'name' => 'Recent Movies', 'config' => ['rules' => [['source' => 'title', 'field' => 'release_year', 'operator' => 'gte', 'values' => ['2015']]], 'additional_files' => ''], 'description' => 'Finds movies released in 2020 or later.'],
            ['type' => 'style', 'name' => 'Yes and No Marks', 'config' => $recolored, 'description' => $marks['description']],
            ['type' => 'column', 'name' => 'People and Ratings', 'config' => $people['config'], 'description' => $people['description']],
        ]);
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply();

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    public function testACopyWhoseDescriptionAPersonWroteTakesTheFixAndKeepsTheirDescription(): void
    {
        $then = self::atV313()['filter/recent-movies'];
        $this->import([['type' => 'filter', 'name' => $then['name'], 'config' => $then['config'], 'description' => 'My new films.']]);

        $this->apply();

        [$config, $description] = $this->stored('filter', 'Released in the Last 5 Years');
        self::assertStringContainsString('5 years ago', $config);
        self::assertSame('My new films.', $description);
    }

    /**
     * An unchanged copy whose new name another preset of its kind already has takes the rest of the
     * fixes and keeps its name, because two presets under one name could not be told apart.
     */
    public function testACopyKeepsItsNameWhenAnotherPresetHasTheNewOne(): void
    {
        $then = self::atV313()['filter/recent-movies'];
        $this->import([
            ['type' => 'filter', 'name' => 'Released in the Last 5 Years', 'config' => ['rules' => [['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['series']]], 'additional_files' => '']],
            ['type' => 'filter', 'name' => $then['name'], 'config' => $then['config'], 'description' => $then['description']],
        ]);

        $this->apply();

        self::assertStringContainsString('5 years ago', $this->stored('filter', 'Recent Movies')[0]);
        self::assertStringContainsString('series', $this->stored('filter', 'Released in the Last 5 Years')[0]);
    }

    /** A starter preset that holds a starter record follows its template on the next boot instead. */
    public function testAStarterPresetThatFollowsItsTemplateStays(): void
    {
        $tracks = self::atV313()['column/media-tracks'];
        $this->import([['type' => 'column', 'name' => 'Media Tracks', 'config' => $tracks['config'], 'description' => $tracks['description']]]);
        $this->db->exec("UPDATE ui_presets SET source_json = '{\"origin\":\"included\",\"starter\":{\"template\":\"media-tracks\",\"template_fingerprint\":\"" . str_repeat('a', 64) . "\",\"saved_fingerprint\":\"" . str_repeat('b', 64) . "\"}}' WHERE name = 'Media Tracks'");
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply();

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    public function testASecondRunChangesNothing(): void
    {
        $rows = [];
        foreach (self::atV313() as $id => $then) {
            $rows[] = ['type' => explode('/', $id)[0], 'name' => $then['name'], 'config' => $then['config'], 'description' => $then['description']];
        }
        $this->import($rows);
        $this->apply();
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply();

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    public function testFailurePreservesThePreviousDatabase(): void
    {
        $then = self::atV313()['column/people-and-ratings'];
        $this->import([['type' => 'column', 'name' => $then['name'], 'config' => $then['config']]]);
        $stored = $this->stored('column', $then['name'])[0];
        $db = new MigrationFailureConnection(':memory:');
        $db->exec("CREATE TABLE ui_presets (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, name TEXT NOT NULL, config_json TEXT NOT NULL, description TEXT NOT NULL DEFAULT '', source_json TEXT NOT NULL DEFAULT '', updated_at TEXT NOT NULL DEFAULT '2026-12-08 10:00:00')");
        $statement = $db->prepare("INSERT INTO ui_presets (kind, name, config_json) VALUES ('column', 'People and Ratings', :config)");
        self::assertNotFalse($statement);
        $statement->bindValue(':config', $stored, SQLITE3_TEXT);
        $statement->execute();
        $statement->close();
        $db->failNext('prepare', 'UPDATE ui_presets');
        $before = MigrationDatabaseSnapshot::read($db);

        $result = $this->runStep($db, new V314TemplateCopiesTakeTheSecondFixes());

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($db));
    }

    private function apply(): void
    {
        $result = $this->runStep($this->db, new V314TemplateCopiesTakeTheSecondFixes());
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function runStep(SqliteConnection $db, V313TemplateCopiesTakeTheirFixes|V314TemplateCopiesTakeTheSecondFixes $step): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);

        return $step->apply($db, new SchemaDdlOperations($main, $logger), $logger);
    }

    /** @param list<array<string, mixed>> $rows */
    private function import(array $rows): void
    {
        $imported = $this->repo->importUserPresets($rows);
        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame(count($rows), $imported->getValue());
    }

    /** @return list<string> The IDs of the presets of a kind and name. */
    private function names(string $kind, string $name): array
    {
        $statement = $this->db->prepare('SELECT id FROM ui_presets WHERE kind = :kind AND name = :name');
        self::assertNotFalse($statement);
        $statement->bindValue(':kind', $kind, SQLITE3_TEXT);
        $statement->bindValue(':name', $name, SQLITE3_TEXT);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $ids = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $ids[] = Cast::toString($row[0]);
        }
        $statement->close();

        return $ids;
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

    /** @return array<string, array{name: string, description: string, config: array<array-key, mixed>}> */
    private static function atV313(): array
    {
        /** @var array<string, array{name: string, description: string, config: array<array-key, mixed>}> */
        return json_decode((string) file_get_contents(self::AT_V313), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The template this version ships: its form at v314 that
     * `tests/Fixtures/TemplateCopies/templates-at-v314.json` keeps, where step 315 changed it, or else
     * its form at v320 that `templates-at-v320.json` keeps, where step 321 changed it, or else its
     * form at v331 that `templates-at-v331.json` keeps, where step 332 changed it, or else
     * its form at v332 that `templates-at-v332.json` keeps, where step 333 changed it, or else its
     * form at v347 that `templates-at-v347.json` keeps, so a later fix of the template changes no test here.
     *
     * @return array{name: string, description: string, config: array<array-key, mixed>}
     */
    private static function present(string $id): array
    {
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
