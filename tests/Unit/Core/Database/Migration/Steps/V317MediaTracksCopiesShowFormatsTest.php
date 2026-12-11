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
use App\Core\Database\Migration\Steps\V317MediaTracksCopiesShowFormats;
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
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;
use Tests\Support\MigrationStates;
use Tests\Support\ReadsFolders;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * V317 gives a Media Tracks, Video Tracks, Audio Tracks, or Subtitle Tracks column preset that holds
 * exactly what an install saved from its template the template's audio and subtitle Format columns,
 * no video Codec column, and the video ID headed ID, and leaves every other preset as it is.
 *
 * The template's form at v316 is the file as v316 shipped it, which
 * `tests/Fixtures/TemplateCopies/templates-at-v316.json` keeps. It goes into the database through the
 * repository's own import, the path a new install and Templates take, and must come out as the import
 * stores the template this version ships. A copy of the version 0.1.0-beta shipped takes steps 314,
 * 315, and 317 and comes out the same. A copy one byte different, a renamed copy, and a starter preset
 * that follows its template keep what they hold, a fresh install has nothing to rewrite, and a second
 * run changes nothing more.
 */
#[ReadsFolders('web/assets/templates/column')]
final class V317MediaTracksCopiesShowFormatsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string TEMPLATE = __DIR__ . '/../../../../../../web/assets/templates/column/media-tracks.json';
    private const string AT_V313 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v313.json';
    private const string AT_V316 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v316.json';

    private SqliteConnection $db;
    private UiPresetRepository $repo;

    protected function setUp(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->createTemporaryDirectory('v317-presets'));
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

    public function testItTargetsThreeHundredSeventeen(): void
    {
        self::assertSame(317, (new V317MediaTracksCopiesShowFormats())->targetVersion());
    }

    /**
     * A copy saved at v316 holds afterwards what the import stores of the template this version
     * ships, under the same name and with the same description.
     */
    public function testAnUnchangedCopyTakesTheTemplatesFormatColumns(): void
    {
        $then = self::atV316();
        $now = self::present();
        self::assertNotSame(json_encode($then['config']), json_encode($now['config']), 'Media Tracks changed in this version');
        $this->import([['type' => 'column', 'name' => 'Media Tracks', 'config' => $then['config'], 'description' => $then['description']]]);
        $this->import([['type' => 'column', 'name' => 'Present Media Tracks', 'config' => $now['config'], 'description' => $now['description']]]);

        $this->apply(new V317MediaTracksCopiesShowFormats());

        [$config, $description] = $this->stored('column', 'Media Tracks');
        [$expected, $expectedDescription] = $this->stored('column', 'Present Media Tracks');
        self::assertSame(
            V313TemplateCopiesTakeTheirFixes::canonical('column', json_decode($expected, true)),
            V313TemplateCopiesTakeTheirFixes::canonical('column', json_decode($config, true)),
        );
        self::assertSame($expectedDescription, $description);
        $columns = array_column(Cast::toList(json_decode($config, true)), null, 'key');
        self::assertSame('auto', Cast::toStringKeyedArray($columns['text.format'] ?? [])['format'] ?? null, 'Subtitle Format shows the format as it is.');
        self::assertArrayNotHasKey('video.codec_id', $columns);
    }

    /** @return iterable<string, array{0: string}> */
    public static function narrowerForms(): iterable
    {
        yield 'video' => ['video-tracks'];
        yield 'audio' => ['audio-tracks'];
        yield 'subtitles' => ['subtitle-tracks'];
    }

    /** An unchanged copy of a narrower form ends as its template this version ships, description included. */
    #[\PHPUnit\Framework\Attributes\DataProvider('narrowerForms')]
    public function testAnUnchangedCopyOfANarrowerFormTakesItsTemplate(string $file): void
    {
        $then = self::atV316($file);
        $now = self::present($file);
        self::assertNotSame(json_encode($then['config']), json_encode($now['config']), $now['name'] . ' changed in this version');
        $this->import([['type' => 'column', 'name' => $then['name'], 'config' => $then['config'], 'description' => $then['description']]]);
        $this->import([['type' => 'column', 'name' => 'Present ' . $now['name'], 'config' => $now['config'], 'description' => $now['description']]]);

        $this->apply(new V317MediaTracksCopiesShowFormats());

        [$config, $description] = $this->stored('column', $then['name']);
        [$expected] = $this->stored('column', 'Present ' . $now['name']);
        self::assertSame(
            V313TemplateCopiesTakeTheirFixes::canonical('column', json_decode($expected, true)),
            V313TemplateCopiesTakeTheirFixes::canonical('column', json_decode($config, true)),
        );
        self::assertSame($now['description'], $description);
    }

    /** A copy of the version 0.1.0-beta shipped takes steps 314, 315, and 317 and ends as today's template. */
    public function testACopyOfTheBetaTakesEveryStepAndEndsAsToday(): void
    {
        $then = self::atV313();
        $now = self::present();
        $this->import([['type' => 'column', 'name' => 'Media Tracks', 'config' => $then['config'], 'description' => $then['description']]]);
        $this->import([['type' => 'column', 'name' => 'Present Media Tracks', 'config' => $now['config'], 'description' => $now['description']]]);

        $this->apply(new V314TemplateCopiesTakeTheSecondFixes());
        $this->apply(new V315TemplateCopiesTakeTheThirdFixes());
        $this->apply(new V317MediaTracksCopiesShowFormats());

        self::assertSame(
            V313TemplateCopiesTakeTheirFixes::canonical('column', json_decode($this->stored('column', 'Present Media Tracks')[0], true)),
            V313TemplateCopiesTakeTheirFixes::canonical('column', json_decode($this->stored('column', 'Media Tracks')[0], true)),
        );
    }

    /** A copy one byte different and a copy a person renamed keep what they hold. */
    public function testAChangedCopyAndARenamedCopyStay(): void
    {
        $then = self::atV316();
        $changed = Cast::toList($then['config']);
        $first = Cast::toStringKeyedArray($changed[0]);
        $first['label'] = 'File';
        $changed[0] = $first;
        $this->import([
            ['type' => 'column', 'name' => 'Media Tracks', 'config' => $changed, 'description' => $then['description']],
            ['type' => 'column', 'name' => 'My Media Tracks', 'config' => $then['config'], 'description' => $then['description']],
        ]);
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply(new V317MediaTracksCopiesShowFormats());

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    /** A starter preset that follows its template is left to the starter follow. */
    public function testAStarterPresetThatFollowsItsTemplateStays(): void
    {
        $then = self::atV316();
        $this->import([['type' => 'column', 'name' => 'Media Tracks', 'config' => $then['config'], 'description' => $then['description']]]);
        $this->db->exec("UPDATE ui_presets SET source_json = '{\"starter\":{\"template\":\"column/media-tracks\"}}' WHERE kind = 'column' AND name = 'Media Tracks'");
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply(new V317MediaTracksCopiesShowFormats());

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    /** A fresh install has no preset to rewrite, and a second run changes nothing more. */
    public function testAFreshInstallAndASecondRunChangeNothing(): void
    {
        $fresh = MigrationDatabaseSnapshot::read($this->db);
        $this->apply(new V317MediaTracksCopiesShowFormats());
        self::assertSame($fresh, MigrationDatabaseSnapshot::read($this->db));

        $then = self::atV316();
        $this->import([['type' => 'column', 'name' => 'Media Tracks', 'config' => $then['config'], 'description' => $then['description']]]);
        $this->apply(new V317MediaTracksCopiesShowFormats());
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply(new V317MediaTracksCopiesShowFormats());

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    public function testFailurePreservesThePreviousDatabase(): void
    {
        $then = self::atV316();
        $this->import([['type' => 'column', 'name' => 'Media Tracks', 'config' => $then['config']]]);
        $stored = $this->stored('column', 'Media Tracks')[0];
        $db = new MigrationFailureConnection(':memory:');
        $db->exec("CREATE TABLE ui_presets (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, name TEXT NOT NULL, config_json TEXT NOT NULL, description TEXT NOT NULL DEFAULT '', source_json TEXT NOT NULL DEFAULT '', updated_at TEXT NOT NULL DEFAULT '2026-12-10 10:00:00')");
        $statement = $db->prepare("INSERT INTO ui_presets (kind, name, config_json) VALUES ('column', 'Media Tracks', :config)");
        self::assertNotFalse($statement);
        $statement->bindValue(':config', $stored, SQLITE3_TEXT);
        $statement->execute();
        $statement->close();
        $db->failNext('prepare', 'UPDATE ui_presets');
        $before = MigrationDatabaseSnapshot::read($db);

        $result = $this->runStep($db, new V317MediaTracksCopiesShowFormats());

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

    /** @return array{name: string, description: string, config: array<array-key, mixed>} Media Tracks as 0.1.0-beta shipped it. */
    private static function atV313(): array
    {
        /** @var array<string, array{name: string, description: string, config: array<array-key, mixed>}> $all */
        $all = json_decode((string) file_get_contents(self::AT_V313), true, 512, JSON_THROW_ON_ERROR);

        return $all['column/media-tracks'];
    }

    /** @return array{name: string, description: string, config: array<array-key, mixed>} A template, Media Tracks unless named, as v316 shipped it. */
    private static function atV316(string $file = 'media-tracks'): array
    {
        /** @var array<string, array{name: string, description: string, config: array<array-key, mixed>}> $all */
        $all = json_decode((string) file_get_contents(self::AT_V316), true, 512, JSON_THROW_ON_ERROR);

        return $all['column/' . $file];
    }

    /** @return array{name: string, description: string, config: array<array-key, mixed>} A template, Media Tracks unless named, as this version ships it. */
    private static function present(string $file = 'media-tracks'): array
    {
        /** @var array{name: string, description: string, config: array<array-key, mixed>} */
        return json_decode((string) file_get_contents(dirname(self::TEMPLATE) . '/' . $file . '.json'), true, 512, JSON_THROW_ON_ERROR);
    }
}
