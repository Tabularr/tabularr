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
 * V321 gives a People and Ratings, Plex Details, Jellyfin Details, or Emby Details column preset
 * that holds exactly what an install saved from its template the template's rating headers and
 * widths, and leaves every other preset as it is.
 *
 * The template's form at v320 is the file as v320 shipped it, which
 * `tests/Fixtures/TemplateCopies/templates-at-v320.json` keeps. It goes into the database through the
 * repository's own import, the path a new install and Templates take, and must come out as the import
 * stores the template v331 shipped, the last version before step 332 changed it. A copy of the version 0.1.0-beta shipped takes steps 313 to
 * 321 and comes out the same. A copy one byte different, a renamed copy, and a starter preset that
 * follows its template keep what they hold, a fresh install has nothing to rewrite, and a second run
 * changes nothing more.
 */
final class V321RatingColumnsSayTheyAreRatingsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string AT_V313 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v313.json';
    private const string AT_V320 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v320.json';
    private const string AT_V331 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v331.json';

    private SqliteConnection $db;
    private UiPresetRepository $repo;

    protected function setUp(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->createTemporaryDirectory('v321-presets'));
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

    public function testItTargetsThreeHundredTwentyOne(): void
    {
        self::assertSame(321, (new V321RatingColumnsSayTheyAreRatings())->targetVersion());
    }

    /** @return iterable<string, array{0: string}> */
    public static function templates(): iterable
    {
        yield 'People and Ratings' => ['people-and-ratings'];
        yield 'Plex Details' => ['plex-details'];
        yield 'Jellyfin Details' => ['jellyfin-details'];
        yield 'Emby Details' => ['emby-details'];
    }

    /**
     * A copy saved at v320 holds afterwards what the import stores of the template v331
     * shipped, under the same name and with the same description.
     */
    #[DataProvider('templates')]
    public function testAnUnchangedCopyTakesTheTemplatesRatingHeaders(string $file): void
    {
        $then = self::atV320($file);
        $now = self::present($file);
        self::assertNotSame(json_encode($then['config']), json_encode($now['config']), $now['name'] . ' changed in this version');
        $this->import([['type' => 'column', 'name' => $then['name'], 'config' => $then['config'], 'description' => $then['description']]]);
        $this->import([['type' => 'column', 'name' => 'Present ' . $now['name'], 'config' => $now['config'], 'description' => $now['description']]]);

        $this->apply(new V321RatingColumnsSayTheyAreRatings());

        [$config, $description] = $this->stored('column', $then['name']);
        [$expected, $expectedDescription] = $this->stored('column', 'Present ' . $now['name']);
        self::assertSame(
            V313TemplateCopiesTakeTheirFixes::canonical('column', json_decode($expected, true)),
            V313TemplateCopiesTakeTheirFixes::canonical('column', json_decode($config, true)),
        );
        self::assertSame($expectedDescription, $description);
    }

    /** A copy of People and Ratings as 0.1.0-beta shipped it takes every step and ends as the template v331 shipped. */
    public function testACopyOfTheBetaTakesEveryStepAndEndsAsToday(): void
    {
        $then = self::atV313();
        $now = self::present('people-and-ratings');
        $this->import([['type' => 'column', 'name' => 'People and Ratings', 'config' => $then['config'], 'description' => $then['description']]]);
        $this->import([['type' => 'column', 'name' => 'Present People and Ratings', 'config' => $now['config'], 'description' => $now['description']]]);

        $this->apply(new V313TemplateCopiesTakeTheirFixes());
        $this->apply(new V314TemplateCopiesTakeTheSecondFixes());
        $this->apply(new V315TemplateCopiesTakeTheThirdFixes());
        $this->apply(new V318MediaTracksCopiesShowFormats());
        $this->apply(new V321RatingColumnsSayTheyAreRatings());

        $columns = array_column(Cast::toList(json_decode($this->stored('column', 'People and Ratings')[0], true)), 'label', 'key');
        self::assertSame('IMDb Rating', $columns['title.rating_imdb'] ?? null);
        self::assertSame(
            V313TemplateCopiesTakeTheirFixes::canonical('column', json_decode($this->stored('column', 'Present People and Ratings')[0], true)),
            V313TemplateCopiesTakeTheirFixes::canonical('column', json_decode($this->stored('column', 'People and Ratings')[0], true)),
        );
    }

    /** A copy one byte different and a copy a person renamed keep what they hold. */
    public function testAChangedCopyAndARenamedCopyStay(): void
    {
        $then = self::atV320('people-and-ratings');
        $changed = Cast::toList($then['config']);
        $first = Cast::toStringKeyedArray($changed[0]);
        $first['label'] = 'File';
        $changed[0] = $first;
        $this->import([
            ['type' => 'column', 'name' => 'People and Ratings', 'config' => $changed, 'description' => $then['description']],
            ['type' => 'column', 'name' => 'My People and Ratings', 'config' => $then['config'], 'description' => $then['description']],
        ]);
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply(new V321RatingColumnsSayTheyAreRatings());

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    /** A starter preset that follows its template is left to the starter follow. */
    public function testAStarterPresetThatFollowsItsTemplateStays(): void
    {
        $then = self::atV320('plex-details');
        $this->import([['type' => 'column', 'name' => 'Plex Details', 'config' => $then['config'], 'description' => $then['description']]]);
        $this->db->exec("UPDATE ui_presets SET source_json = '{\"starter\":{\"template\":\"column/plex-details\"}}' WHERE kind = 'column' AND name = 'Plex Details'");
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply(new V321RatingColumnsSayTheyAreRatings());

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    /** A fresh install has no preset to rewrite, and a second run changes nothing more. */
    public function testAFreshInstallAndASecondRunChangeNothing(): void
    {
        $fresh = MigrationDatabaseSnapshot::read($this->db);
        $this->apply(new V321RatingColumnsSayTheyAreRatings());
        self::assertSame($fresh, MigrationDatabaseSnapshot::read($this->db));

        $then = self::atV320('emby-details');
        $this->import([['type' => 'column', 'name' => 'Emby Details', 'config' => $then['config'], 'description' => $then['description']]]);
        $this->apply(new V321RatingColumnsSayTheyAreRatings());
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply(new V321RatingColumnsSayTheyAreRatings());

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    public function testFailurePreservesThePreviousDatabase(): void
    {
        $then = self::atV320('jellyfin-details');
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

        $result = $this->runStep($db, new V321RatingColumnsSayTheyAreRatings());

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

    /** @return array{name: string, description: string, config: array<array-key, mixed>} People and Ratings as 0.1.0-beta shipped it. */
    private static function atV313(): array
    {
        /** @var array<string, array{name: string, description: string, config: array<array-key, mixed>}> $all */
        $all = json_decode((string) file_get_contents(self::AT_V313), true, 512, JSON_THROW_ON_ERROR);

        return $all['column/people-and-ratings'];
    }

    /** @return array{name: string, description: string, config: array<array-key, mixed>} A template as v320 shipped it. */
    private static function atV320(string $file): array
    {
        /** @var array<string, array{name: string, description: string, config: array<array-key, mixed>}> $all */
        $all = json_decode((string) file_get_contents(self::AT_V320), true, 512, JSON_THROW_ON_ERROR);

        return $all['column/' . $file];
    }

    /** @return array{name: string, description: string, config: array<array-key, mixed>} A template as step 332 found it. */
    private static function present(string $file): array
    {
        /** @var array<string, array{name: string, description: string, config: array<array-key, mixed>}> $all */
        $all = json_decode((string) file_get_contents(self::AT_V331), true, 512, JSON_THROW_ON_ERROR);

        return $all['column/' . $file];
    }
}
