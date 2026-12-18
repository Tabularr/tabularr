<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V313TemplateCopiesTakeTheirFixes;
use App\Core\Database\Migration\Steps\V314TemplateCopiesTakeTheSecondFixes;
use App\Core\Database\Migration\Steps\V315TemplateCopiesTakeTheThirdFixes;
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
 * V315 gives a column, filter, or style preset that holds exactly what an install saved from a fixed
 * template the template's third fixes, and leaves every other preset as it is.
 *
 * Each template's form at v314 is the file this version fixed, as v314 shipped it, which
 * `tests/Fixtures/TemplateCopies/templates-at-v314.json` keeps. It goes into the database through the
 * repository's own import, the path a new install and Templates take, and must come out as the import
 * stores the template this version ships, with the template's name. A copy of the version 0.1.0-beta
 * shipped takes steps 314 and 315 and comes out the same. A copy one byte different, a renamed copy, a
 * preset a person made under a template's name, and a starter preset that follows its template keep
 * what a person chose, a new name another preset has is left to that preset, a fresh install has
 * nothing to rewrite, and a second run changes nothing more.
 */
final class V315TemplateCopiesTakeTheThirdFixesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string AT_V347 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v347.json';
    private const string AT_V313 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v313.json';
    private const string AT_V314 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v314.json';
    private const string AT_V316 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v316.json';
    private const string AT_V331 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v331.json';
    private const string AT_V332 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v332.json';

    private SqliteConnection $db;
    private UiPresetRepository $repo;

    protected function setUp(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->createTemporaryDirectory('v315-presets'));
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

    public function testItTargetsThreeHundredFifteen(): void
    {
        self::assertSame(315, (new V315TemplateCopiesTakeTheThirdFixes())->targetVersion());
    }

    /** @return iterable<string, array{string}> */
    public static function fixedTemplates(): iterable
    {
        foreach (array_keys(self::atV314()) as $id) {
            yield $id => [$id];
        }
    }

    /**
     * A copy saved at v314 holds afterwards what the import stores of the template this version ships,
     * under the template's name and with its description.
     */
    #[DataProvider('fixedTemplates')]
    public function testAnUnchangedCopyTakesTheFixesOfItsTemplate(string $id): void
    {
        [$kind] = explode('/', $id);
        $then = self::atV314()[$id];
        $now = self::present($id);
        self::assertNotSame(json_encode($then), json_encode(['name' => $now['name'], 'description' => $now['description'], 'config' => $now['config']]), $id . ' changed in this version');
        $this->import([['type' => $kind, 'name' => $then['name'], 'config' => $then['config'], 'description' => $then['description']]]);
        $this->import([['type' => $kind, 'name' => 'Present ' . $now['name'], 'config' => $now['config'], 'description' => $now['description']]]);

        $this->apply(new V315TemplateCopiesTakeTheThirdFixes());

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

    /** A copy of the version 0.1.0-beta shipped takes steps 314 and 315 and ends as today's template. */
    public function testACopyOfTheBetaTakesBothStepsAndEndsAsToday(): void
    {
        foreach (['style/yes-and-no-marks', 'style/yes-and-no-dots', 'column/media-tracks', 'column/video-tracks'] as $id) {
            [$kind] = explode('/', $id);
            $then = self::atV313()[$id];
            $now = self::present($id);
            $this->import([['type' => $kind, 'name' => $then['name'], 'config' => $then['config'], 'description' => $then['description']]]);
            $this->import([['type' => $kind, 'name' => 'Present ' . $now['name'], 'config' => $now['config'], 'description' => $now['description']]]);
        }

        $this->apply(new V314TemplateCopiesTakeTheSecondFixes());
        $this->apply(new V315TemplateCopiesTakeTheThirdFixes());

        foreach (['style/yes-and-no-marks', 'style/yes-and-no-dots', 'column/media-tracks', 'column/video-tracks'] as $id) {
            [$kind] = explode('/', $id);
            $now = self::present($id);
            self::assertSame(
                V313TemplateCopiesTakeTheirFixes::canonical($kind, json_decode($this->stored($kind, 'Present ' . $now['name'])[0], true)),
                V313TemplateCopiesTakeTheirFixes::canonical($kind, json_decode($this->stored($kind, $now['name'])[0], true)),
                $id,
            );
        }
    }

    /**
     * A copy one byte different, a copy a person renamed, and a preset a person made under a
     * template's name keep what they hold.
     */
    public function testAChangedCopyARenamedCopyAndAPersonsOwnPresetStay(): void
    {
        $marks = self::atV314()['style/yes-and-no-marks'];
        $changed = Cast::toStringKeyedArray($marks['config']);
        $styles = array_map(Cast::toStringKeyedArray(...), Cast::toList($changed['styles']));
        $styles[0]['decoration'] = ['iconColor' => 'style-purple'] + Cast::toStringKeyedArray($styles[0]['decoration']);
        $changed['styles'] = $styles;
        $basics = self::atV314()['column/file-basics'];
        $this->import([
            ['type' => 'style', 'name' => 'Yes and No Marks', 'config' => $changed, 'description' => $marks['description']],
            ['type' => 'column', 'name' => 'My File Basics', 'config' => $basics['config'], 'description' => $basics['description']],
            ['type' => 'filter', 'name' => 'AAC Video', 'config' => ['rules' => [['source' => 'audio', 'field' => 'format', 'operator' => 'eq', 'values' => ['AAC']]], 'additional_files' => '']],
        ]);
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply(new V315TemplateCopiesTakeTheThirdFixes());

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    /** A copy keeps its name when another preset of its kind has the new one already. */
    public function testACopyKeepsItsNameWhenAnotherPresetHasTheNewOne(): void
    {
        $aac = self::atV314()['filter/aac-video'];
        $this->import([
            ['type' => 'filter', 'name' => 'AAC Video', 'config' => $aac['config'], 'description' => $aac['description']],
            ['type' => 'filter', 'name' => 'Video with Only AAC Audio', 'config' => ['rules' => [['source' => 'audio', 'field' => 'format', 'operator' => 'eq', 'values' => ['AAC']]], 'additional_files' => '']],
        ]);

        $this->apply(new V315TemplateCopiesTakeTheThirdFixes());

        self::assertCount(1, $this->names('filter', 'AAC Video'));
        self::assertCount(1, $this->names('filter', 'Video with Only AAC Audio'));
    }

    /** A starter preset that follows its template is left to the starter follow. */
    public function testAStarterPresetThatFollowsItsTemplateStays(): void
    {
        $tracks = self::atV314()['column/media-tracks'];
        $this->import([['type' => 'column', 'name' => 'Media Tracks', 'config' => $tracks['config'], 'description' => $tracks['description']]]);
        $this->db->exec("UPDATE ui_presets SET source_json = '{\"starter\":{\"template\":\"column/media-tracks\"}}' WHERE kind = 'column' AND name = 'Media Tracks'");
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply(new V315TemplateCopiesTakeTheThirdFixes());

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    /** A fresh install has no preset to rewrite, and a second run changes nothing more. */
    public function testAFreshInstallAndASecondRunChangeNothing(): void
    {
        $fresh = MigrationDatabaseSnapshot::read($this->db);
        $this->apply(new V315TemplateCopiesTakeTheThirdFixes());
        self::assertSame($fresh, MigrationDatabaseSnapshot::read($this->db));

        $rows = [];
        foreach (self::atV314() as $id => $then) {
            $rows[] = ['type' => explode('/', $id)[0], 'name' => $then['name'], 'config' => $then['config'], 'description' => $then['description']];
        }
        $this->import($rows);
        $this->apply(new V315TemplateCopiesTakeTheThirdFixes());
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply(new V315TemplateCopiesTakeTheThirdFixes());

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    public function testFailurePreservesThePreviousDatabase(): void
    {
        $then = self::atV314()['column/file-basics'];
        $this->import([['type' => 'column', 'name' => $then['name'], 'config' => $then['config']]]);
        $stored = $this->stored('column', $then['name'])[0];
        $db = new MigrationFailureConnection(':memory:');
        $db->exec("CREATE TABLE ui_presets (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, name TEXT NOT NULL, config_json TEXT NOT NULL, description TEXT NOT NULL DEFAULT '', source_json TEXT NOT NULL DEFAULT '', updated_at TEXT NOT NULL DEFAULT '2026-12-09 10:00:00')");
        $statement = $db->prepare("INSERT INTO ui_presets (kind, name, config_json) VALUES ('column', 'File Basics', :config)");
        self::assertNotFalse($statement);
        $statement->bindValue(':config', $stored, SQLITE3_TEXT);
        $statement->execute();
        $statement->close();
        $db->failNext('prepare', 'UPDATE ui_presets');
        $before = MigrationDatabaseSnapshot::read($db);

        $result = $this->runStep($db, new V315TemplateCopiesTakeTheThirdFixes());

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($db));
    }

    private function apply(MigrationStep $step): void
    {
        $result = $this->runStep($this->db, $step);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function runStep(SqliteConnection $db, MigrationStep $step): Result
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
    private static function atV313(): array
    {
        /** @var array<string, array{name: string, description: string, config: array<array-key, mixed>}> */
        return json_decode((string) file_get_contents(self::AT_V313), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, array{name: string, description: string, config: array<array-key, mixed>}> */
    private static function atV314(): array
    {
        /** @var array<string, array{name: string, description: string, config: array<array-key, mixed>}> */
        return json_decode((string) file_get_contents(self::AT_V314), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The template this version ships: its form at v316 that
     * `tests/Fixtures/TemplateCopies/templates-at-v316.json` keeps, where step 318 changed it, or else
     * its form at v331 that `templates-at-v331.json` keeps, where step 332 changed it, or else
     * its form at v332 that `templates-at-v332.json` keeps, where step 333 changed it, or else its
     * form at v347 that `templates-at-v347.json` keeps, so a later fix of the template changes no test here.
     *
     * @return array{name: string, description: string, config: array<array-key, mixed>}
     */
    private static function present(string $id): array
    {
        /** @var array<string, array{name: string, description: string, config: array<array-key, mixed>}> $atV316 */
        $atV316 = json_decode((string) file_get_contents(self::AT_V316), true, 512, JSON_THROW_ON_ERROR);
        if (isset($atV316[$id])) {
            return $atV316[$id];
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
