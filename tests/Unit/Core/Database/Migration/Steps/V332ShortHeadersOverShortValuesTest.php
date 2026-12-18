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
 * V332 gives a column preset that holds exactly what an install saved from its template the
 * template's short headers and the widths that go with them, and leaves every other preset as it is.
 *
 * Each template's form at v331 is the file as v331 shipped it, which
 * `tests/Fixtures/TemplateCopies/templates-at-v331.json` keeps. It goes into the database through the
 * repository's own import, the path Templates takes, and must come out as the import stores the
 * template v332 shipped, the last version before step 333 changed it. A copy of the version 0.1.0-beta
 * shipped takes steps 313 to 332 and comes out the same, and a copy under a name its template had
 * before gets the new headers too. A copy one byte different, a renamed copy, a person's own preset
 * under a template's name, and a starter preset that follows its template keep what they hold, a fresh
 * install has nothing to rewrite, and a second run changes nothing more.
 */
final class V332ShortHeadersOverShortValuesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string AT_V347 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v347.json';
    private const string AT_V312 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v312.json';
    private const string AT_V320 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v320.json';
    private const string AT_V331 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v331.json';
    private const string AT_V332 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v332.json';

    private SqliteConnection $db;
    private UiPresetRepository $repo;

    protected function setUp(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->createTemporaryDirectory('v332-presets'));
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

    public function testItTargetsThreeHundredThirtyTwo(): void
    {
        self::assertSame(332, (new V332ShortHeadersOverShortValues())->targetVersion());
    }

    /** @return iterable<string, array{string}> */
    public static function fixedTemplates(): iterable
    {
        foreach (array_keys(self::fixture(self::AT_V331)) as $id) {
            yield $id => [$id];
        }
    }

    /**
     * A copy saved at v331 holds afterwards what the import stores of the template v332
     * shipped, under the same name and with the same description.
     */
    #[DataProvider('fixedTemplates')]
    public function testAnUnchangedCopyTakesItsTemplatesShortHeaders(string $id): void
    {
        $then = self::fixture(self::AT_V331)[$id];
        $now = self::present($id);
        self::assertNotSame(json_encode($then['config']), json_encode($now['config']), $id . ' changed in v332');
        $this->import([['type' => 'column', 'name' => $then['name'], 'config' => $then['config'], 'description' => $then['description']]]);

        $this->apply(new V332ShortHeadersOverShortValues());

        $this->assertIsTemplate($id, $then['name']);
    }

    /** A copy of the version 0.1.0-beta shipped takes every step to 332 and ends as the template v332 shipped. */
    public function testACopyOfTheBetaTakesEveryStepAndEndsAsToday(): void
    {
        $beta = array_intersect_key(self::fixture(self::AT_V312), self::fixture(self::AT_V331));
        self::assertGreaterThanOrEqual(5, count($beta));
        foreach ($beta as $then) {
            $this->import([['type' => 'column', 'name' => $then['name'], 'config' => $then['config'], 'description' => $then['description']]]);
        }

        $this->apply(new V313TemplateCopiesTakeTheirFixes());
        $this->apply(new V314TemplateCopiesTakeTheSecondFixes());
        $this->apply(new V315TemplateCopiesTakeTheThirdFixes());
        $this->apply(new V318MediaTracksCopiesShowFormats());
        $this->apply(new V321RatingColumnsSayTheyAreRatings());
        $this->apply(new V332ShortHeadersOverShortValues());

        foreach ($beta as $id => $then) {
            $this->assertIsTemplate($id, $then['name']);
        }
    }

    /**
     * Plex Details was Plex details once, a name step 321 did not know, so a copy under it still has
     * the form of v320 and takes the new header all the same.
     */
    public function testACopyUnderAnEarlierNameTakesTheShortHeaders(): void
    {
        $then = self::fixture(self::AT_V320)['column/plex-details'];
        $this->import([['type' => 'column', 'name' => 'Plex details', 'config' => $then['config'], 'description' => $then['description']]]);

        $this->apply(new V332ShortHeadersOverShortValues());

        $columns = array_column(Cast::toList(json_decode($this->stored('column', 'Plex details')[0], true)), null, 'key');
        $audience = Cast::toStringKeyedArray($columns['plex_title.rating_audience'] ?? []);
        self::assertSame(['Audience', '100px'], [$audience['label'] ?? null, $audience['width'] ?? null]);
        self::assertSame('Rating', Cast::toStringKeyedArray($columns['plex_title.content_rating'] ?? [])['label'] ?? null, 'Every other column keeps its header.');
    }

    /**
     * A copy with one width changed, a copy a person renamed, and a preset a person made under a
     * template's name keep what they hold, byte for byte.
     */
    public function testAChangedCopyARenamedCopyAndAPersonsOwnPresetStay(): void
    {
        $tracks = self::fixture(self::AT_V331)['column/media-tracks'];
        $changed = array_map(Cast::toStringKeyedArray(...), Cast::toList($tracks['config']));
        $changed[7]['width'] = '161px';
        $this->import([
            ['type' => 'column', 'name' => 'Media Tracks', 'config' => $changed, 'description' => $tracks['description']],
            ['type' => 'column', 'name' => 'My Media Tracks', 'config' => $tracks['config'], 'description' => $tracks['description']],
            ['type' => 'column', 'name' => 'File Basics', 'config' => [['key' => 'entry.volume_plus_entry', 'label' => 'Season and Episode', 'width' => 'auto', 'format' => 'x_plain', 'pinned' => false, 'wrap' => false, 'enabled' => true]]],
        ]);
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply(new V332ShortHeadersOverShortValues());

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    /** A starter preset that follows its template is left to the starter follow. */
    public function testAStarterPresetThatFollowsItsTemplateStays(): void
    {
        $then = self::fixture(self::AT_V331)['column/media-tracks'];
        $this->import([['type' => 'column', 'name' => 'Media Tracks', 'config' => $then['config'], 'description' => $then['description']]]);
        $this->db->exec("UPDATE ui_presets SET source_json = '{\"starter\":{\"template\":\"media-tracks\"}}' WHERE kind = 'column' AND name = 'Media Tracks'");
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply(new V332ShortHeadersOverShortValues());

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    /** A fresh install has no preset to rewrite, and a second run changes nothing more. */
    public function testAFreshInstallAndASecondRunChangeNothing(): void
    {
        $fresh = MigrationDatabaseSnapshot::read($this->db);
        $this->apply(new V332ShortHeadersOverShortValues());
        self::assertSame($fresh, MigrationDatabaseSnapshot::read($this->db));

        $rows = [];
        foreach (self::fixture(self::AT_V331) as $then) {
            $rows[] = ['type' => 'column', 'name' => $then['name'], 'config' => $then['config'], 'description' => $then['description']];
        }
        $this->import($rows);
        $this->apply(new V332ShortHeadersOverShortValues());
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply(new V332ShortHeadersOverShortValues());

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    public function testFailurePreservesThePreviousDatabase(): void
    {
        $then = self::fixture(self::AT_V331)['column/jellyfin-details'];
        $this->import([['type' => 'column', 'name' => 'Jellyfin Details', 'config' => $then['config']]]);
        $stored = $this->stored('column', 'Jellyfin Details')[0];
        $db = new MigrationFailureConnection(':memory:');
        $db->exec("CREATE TABLE ui_presets (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, name TEXT NOT NULL, config_json TEXT NOT NULL, description TEXT NOT NULL DEFAULT '', source_json TEXT NOT NULL DEFAULT '', updated_at TEXT NOT NULL DEFAULT '2026-12-12 10:00:00')");
        $statement = $db->prepare("INSERT INTO ui_presets (kind, name, config_json) VALUES ('column', 'Jellyfin Details', :config)");
        self::assertNotFalse($statement);
        $statement->bindValue(':config', $stored, SQLITE3_TEXT);
        $statement->execute();
        $statement->close();
        $db->failNext('prepare', 'UPDATE ui_presets');
        $before = MigrationDatabaseSnapshot::read($db);

        $result = $this->runStep($db, new V332ShortHeadersOverShortValues());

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

    /** Asserts that the preset of a name holds what the import stores of a template v332 shipped. */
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

    /** @return array{name: string, description: string, config: array<array-key, mixed>} A template as v332 shipped it, from its fixture where step 333 changed it, or else as v347 shipped it, which `templates-at-v347.json` keeps. */
    private static function present(string $id): array
    {
        $atV332 = self::fixture(self::AT_V332);
        if (isset($atV332[$id])) {
            return $atV332[$id];
        }

        /** @var array<string, array{name: string, description: string, config: array<array-key, mixed>}> $atV347 */
        $atV347 = json_decode((string) file_get_contents(self::AT_V347), true, 512, JSON_THROW_ON_ERROR);

        return $atV347[$id];
    }
}
