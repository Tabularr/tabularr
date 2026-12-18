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
use App\Core\Database\Migration\Steps\V318MediaTracksCopiesShowFormats;
use App\Core\Database\Migration\Steps\V321RatingColumnsSayTheyAreRatings;
use App\Core\Database\Migration\Steps\V332ShortHeadersOverShortValues;
use App\Core\Database\Migration\Steps\V333ColumnWidthsLeftToAuto;
use App\Core\Database\Migration\Steps\V334TwoWideColumnsGetALimit;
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
 * V334 gives Commercial Name in an unchanged saved copy of Audio Review, and TMDB Spoken Languages in
 * one of Languages Overview, the fixed width its template has, and leaves every other preset as it is.
 *
 * Each template's form at v333 is the file as v333 shipped it, which
 * `tests/Fixtures/TemplateCopies/templates-at-v333.json` keeps. It goes into the database through the
 * repository's own import, the path Templates takes, and must come out as the import stores the
 * template this version ships. A copy of the version 0.1.0-beta shipped takes steps 313 to 334 and
 * comes out the same. A copy with one width changed, a renamed copy, a person's own preset under a
 * template's name, and a starter preset that follows its template keep what they hold, a fresh install
 * has nothing to rewrite, and a second run changes nothing more.
 */
final class V334TwoWideColumnsGetALimitTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string AT_V347 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v347.json';
    private const string AT_V312 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v312.json';
    private const string AT_V333 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v333.json';

    private SqliteConnection $db;
    private UiPresetRepository $repo;

    protected function setUp(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->createTemporaryDirectory('v334-presets'));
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

    public function testItTargetsThreeHundredThirtyFour(): void
    {
        self::assertSame(334, (new V334TwoWideColumnsGetALimit())->targetVersion());
    }

    /** @return iterable<string, array{string}> */
    public static function fixedTemplates(): iterable
    {
        foreach (array_keys(self::fixture(self::AT_V333)) as $id) {
            yield $id => [$id];
        }
    }

    /**
     * A copy saved at v333 holds afterwards what the import stores of the template this version
     * ships, under the same name and with the same description.
     */
    #[DataProvider('fixedTemplates')]
    public function testAnUnchangedCopyTakesItsTemplatesWidths(string $id): void
    {
        $then = self::fixture(self::AT_V333)[$id];
        $now = self::present($id);
        self::assertNotSame(json_encode($then['config']), json_encode($now['config']), $id . ' changed in this version');
        $this->import([['type' => 'column', 'name' => $then['name'], 'config' => $then['config'], 'description' => $then['description']]]);

        $this->apply(new V334TwoWideColumnsGetALimit());

        $this->assertIsTemplate($id, $then['name']);
    }

    /** A copy of the version 0.1.0-beta shipped takes every step since and ends as today's template. */
    public function testACopyOfTheBetaTakesEveryStepAndEndsAsToday(): void
    {
        $beta = array_intersect_key(self::fixture(self::AT_V312), self::fixture(self::AT_V333));
        self::assertCount(2, $beta);
        foreach ($beta as $then) {
            $this->import([['type' => 'column', 'name' => $then['name'], 'config' => $then['config'], 'description' => $then['description']]]);
        }

        $this->apply(new V313TemplateCopiesTakeTheirFixes());
        $this->apply(new V314TemplateCopiesTakeTheSecondFixes());
        $this->apply(new V315TemplateCopiesTakeTheThirdFixes());
        $this->apply(new V318MediaTracksCopiesShowFormats());
        $this->apply(new V321RatingColumnsSayTheyAreRatings());
        $this->apply(new V332ShortHeadersOverShortValues());
        $this->apply(new V333ColumnWidthsLeftToAuto());
        $this->apply(new V334TwoWideColumnsGetALimit());

        foreach ($beta as $id => $then) {
            $this->assertIsTemplate($id, $then['name']);
        }
    }

    /** Audio Review was Audio review once, and a copy under that name gets the limit too, on one column alone. */
    public function testACopyUnderAnEarlierNameGetsTheLimitOnOneColumn(): void
    {
        $then = self::fixture(self::AT_V333)['column/audio-review'];
        $this->import([['type' => 'column', 'name' => 'Audio review', 'config' => $then['config'], 'description' => $then['description']]]);
        $before = Cast::toList(json_decode($this->stored('column', 'Audio review')[0], true));

        $this->apply(new V334TwoWideColumnsGetALimit());

        $changed = [];
        foreach (Cast::toList(json_decode($this->stored('column', 'Audio review')[0], true)) as $place => $column) {
            foreach (Cast::toStringKeyedArray($column) as $setting => $value) {
                if ($value !== (Cast::toStringKeyedArray($before[$place])[$setting] ?? null)) {
                    $changed[] = [Cast::toStringKeyedArray($column)['key'] ?? '', $setting, $value];
                }
            }
        }
        self::assertSame([['audio.format_commercial_if_any', 'width', '260px']], $changed);
    }

    /**
     * A copy with one width changed, a copy a person renamed, and a preset a person made under a
     * template's name keep what they hold, byte for byte.
     */
    public function testAChangedCopyARenamedCopyAndAPersonsOwnPresetStay(): void
    {
        $audio = self::fixture(self::AT_V333)['column/audio-review'];
        $changed = array_map(Cast::toStringKeyedArray(...), Cast::toList($audio['config']));
        $changed[2]['width'] = '91px';
        $this->import([
            ['type' => 'column', 'name' => 'Audio Review', 'config' => $changed, 'description' => $audio['description']],
            ['type' => 'column', 'name' => 'My Audio Review', 'config' => $audio['config'], 'description' => $audio['description']],
            ['type' => 'column', 'name' => 'Languages Overview', 'config' => [['key' => 'audio.channels', 'label' => 'Channels', 'width' => '90px', 'format' => 'auto', 'pinned' => false, 'wrap' => false, 'enabled' => true]]],
        ]);
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply(new V334TwoWideColumnsGetALimit());

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    /** A starter preset that follows its template is left to the starter follow. */
    public function testAStarterPresetThatFollowsItsTemplateStays(): void
    {
        $then = self::fixture(self::AT_V333)['column/audio-review'];
        $this->import([['type' => 'column', 'name' => 'Audio Review', 'config' => $then['config'], 'description' => $then['description']]]);
        $this->db->exec("UPDATE ui_presets SET source_json = '{\"starter\":{\"template\":\"audio-review\"}}' WHERE kind = 'column' AND name = 'Audio Review'");
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply(new V334TwoWideColumnsGetALimit());

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    /** A fresh install has no preset to rewrite, and a second run changes nothing more. */
    public function testAFreshInstallAndASecondRunChangeNothing(): void
    {
        $fresh = MigrationDatabaseSnapshot::read($this->db);
        $this->apply(new V334TwoWideColumnsGetALimit());
        self::assertSame($fresh, MigrationDatabaseSnapshot::read($this->db));

        $rows = [];
        foreach (self::fixture(self::AT_V333) as $then) {
            $rows[] = ['type' => 'column', 'name' => $then['name'], 'config' => $then['config'], 'description' => $then['description']];
        }
        $this->import($rows);
        $this->apply(new V334TwoWideColumnsGetALimit());
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply(new V334TwoWideColumnsGetALimit());

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    public function testFailurePreservesThePreviousDatabase(): void
    {
        $then = self::fixture(self::AT_V333)['column/languages-overview'];
        $this->import([['type' => 'column', 'name' => 'Languages Overview', 'config' => $then['config']]]);
        $stored = $this->stored('column', 'Languages Overview')[0];
        $db = new MigrationFailureConnection(':memory:');
        $db->exec("CREATE TABLE ui_presets (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, name TEXT NOT NULL, config_json TEXT NOT NULL, description TEXT NOT NULL DEFAULT '', source_json TEXT NOT NULL DEFAULT '', updated_at TEXT NOT NULL DEFAULT '2026-12-12 10:00:00')");
        $statement = $db->prepare("INSERT INTO ui_presets (kind, name, config_json) VALUES ('column', 'Languages Overview', :config)");
        self::assertNotFalse($statement);
        $statement->bindValue(':config', $stored, SQLITE3_TEXT);
        $statement->execute();
        $statement->close();
        $db->failNext('prepare', 'UPDATE ui_presets');
        $before = MigrationDatabaseSnapshot::read($db);

        $result = $this->runStep($db, new V334TwoWideColumnsGetALimit());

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

    /** Asserts that the preset of a name holds what the import stores of a template this version ships. */
    private function assertIsTemplate(string $id, string $name): void
    {
        $now = self::present($id);
        $this->import([['type' => 'column', 'name' => 'Present ' . $now['name'], 'config' => $now['config'], 'description' => $now['description']]]);
        [$config, $description] = $this->stored('column', $name);
        [$expected, $expectedDescription] = $this->stored('column', 'Present ' . $now['name']);
        self::assertSame(
            V313TemplateCopiesTakeTheirFixes::canonical('column', json_decode($expected, true)),
            V313TemplateCopiesTakeTheirFixes::canonical('column', json_decode($config, true)),
            $id,
        );
        self::assertSame($expectedDescription, $description, $id);
    }

    /** @return array<string, array{name: string, description: string, config: array<array-key, mixed>}> */
    private static function fixture(string $path): array
    {
        /** @var array<string, array{name: string, description: string, config: array<array-key, mixed>}> */
        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array{name: string, description: string, config: array<array-key, mixed>} A template as v347 shipped it, which `templates-at-v347.json` keeps, so a later fix of the template changes no test here. */
    private static function present(string $id): array
    {
        /** @var array<string, array{name: string, description: string, config: array<array-key, mixed>}> $atV347 */
        $atV347 = json_decode((string) file_get_contents(self::AT_V347), true, 512, JSON_THROW_ON_ERROR);

        return $atV347[$id];
    }
}
