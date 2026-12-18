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
use App\Core\Database\Migration\Steps\V348TemplateCopiesFollowTheirTemplate;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaTable\Presets\PresetOrigin;
use App\MediaTable\Presets\PresetSource;
use App\MediaTable\Presets\TemplateRecord;
use App\MediaTable\Presets\UiPresetRepository;
use App\Web\Services\IncludedPresets;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * V348 gives every saved copy of a template that nobody changed a record of its template and of itself,
 * so it follows its template, and leaves every preset a person made or changed as it is.
 *
 * A copy goes into the database through the repository's own import, the path Templates takes, at a form
 * `tests/Fixtures/TemplateCopies` keeps: the form 0.1.0-beta shipped, which `templates-at-v312.json`
 * keeps, through every earlier step since, and the form of v347, which `templates-at-v347.json` keeps.
 * A copy saved before sources were kept gets the app's source. A starter preset's earlier record is kept
 * in the new form while the starter holds what it was saved with and a name its template had, and is
 * dropped otherwise. A fresh install has nothing to note, and a second run changes nothing more.
 */
final class V348TemplateCopiesFollowTheirTemplateTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string AT_V312 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v312.json';
    private const string AT_V331 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v331.json';
    private const string AT_V347 = __DIR__ . '/../../../../../Fixtures/TemplateCopies/templates-at-v347.json';

    private SqliteConnection $db;
    private UiPresetRepository $repo;

    protected function setUp(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->createTemporaryDirectory('v348-presets'));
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

    public function testItTargetsThreeHundredFortyEight(): void
    {
        self::assertSame(348, (new V348TemplateCopiesFollowTheirTemplate())->targetVersion());
    }

    /**
     * A copy added from Templates at v347, whose template this version ships as it was, keeps its source
     * and gains a record that holds the fingerprint of the template file, so the follow leaves it as it is.
     */
    public function testACopyAtThisVersionsFormRecordsTheTemplateFile(): void
    {
        $now = self::fixture(self::AT_V347)['column/audio-review'];
        $this->import('column', $now['name'], $now['config'], $now['description']);
        $included = PresetSource::included(IncludedPresets::id('column', 'audio-review'))->json();
        $this->setSource('column', $now['name'], $included);

        $this->apply(new V348TemplateCopiesFollowTheirTemplate());

        $row = $this->row('column', $now['name']);
        $source = PresetSource::stored($row['source_json']);
        self::assertSame(PresetOrigin::Included, $source?->origin);
        self::assertFalse($source->isChanged);
        $record = $source->templateRecord;
        self::assertNotNull($record);
        self::assertSame('audio-review', $record->template);
        self::assertSame('Audio Review', $record->templateName);
        $fingerprint = TemplateRecord::fingerprintOf(Cast::toList(json_decode($row['config_json'], true)), $row['description'], $row['name']);
        self::assertSame($fingerprint, $record->savedFingerprint, 'The record holds the copy as it is, as the live code fingerprints it.');
        self::assertSame(TemplateRecord::fingerprintOf($now['config'], $now['description'], $now['name']), $record->templateFingerprint, 'The record holds the template file as the follow fingerprints it.');
    }

    /** Every copy of a template at the form this version ships records that template's file. */
    public function testEveryCopyAtThisVersionsFormRecordsItsTemplateFile(): void
    {
        $now = self::fixture(self::AT_V347);
        foreach ($now as $id => $form) {
            $this->import(explode('/', $id)[0], $form['name'], $form['config'], $form['description']);
        }

        $this->apply(new V348TemplateCopiesFollowTheirTemplate());

        $wrong = [];
        foreach ($this->rows() as $row) {
            $record = PresetSource::stored($row['source_json'])?->templateRecord;
            $form = $now[$row['kind'] . '/' . ($record->template ?? '')] ?? null;
            if ($form === null || $record?->templateFingerprint !== TemplateRecord::fingerprintOf($form['config'], $form['description'], $form['name'])) {
                $wrong[] = $row['kind'] . ' ' . $row['name'];
            }
        }
        self::assertSame([], $wrong);
        self::assertCount(count($now), $this->rows());
    }

    /** A copy saved before sources were kept gets the source of the template it holds. */
    public function testACopySavedBeforeSourcesWereKeptGetsTheAppsSource(): void
    {
        $now = self::fixture(self::AT_V347)['filter/recent-movies'];
        $this->import('filter', $now['name'], $now['config'], $now['description']);
        $this->setSource('filter', $now['name'], '');

        $this->apply(new V348TemplateCopiesFollowTheirTemplate());

        $source = PresetSource::stored($this->row('filter', $now['name'])['source_json']);
        self::assertSame(IncludedPresets::id('filter', 'recent-movies'), $source?->id);
        self::assertSame('Tabularr', $source->author);
        self::assertSame('recent-movies', $source->templateRecord?->template);
    }

    /**
     * A copy of every template the version 0.1.0-beta shipped, which steps 313 to 334 brought up to date,
     * and a copy of every template a later version changed, follows its template after this step.
     */
    public function testACopyOfEveryEarlierFormFollowsAfterTheEarlierSteps(): void
    {
        $then = self::fixture(self::AT_V312);
        $later = array_diff_key(self::fixture(self::AT_V331), $then);
        foreach ($then as $id => $form) {
            $this->import(explode('/', $id)[0], $form['name'], $form['config'], $form['description']);
        }
        foreach ([new V313TemplateCopiesTakeTheirFixes(), new V314TemplateCopiesTakeTheSecondFixes(), new V315TemplateCopiesTakeTheThirdFixes(), new V318MediaTracksCopiesShowFormats(), new V321RatingColumnsSayTheyAreRatings()] as $step) {
            $this->apply($step);
        }
        foreach ($later as $id => $form) {
            $this->import(explode('/', $id)[0], $form['name'], $form['config'], $form['description']);
        }
        foreach ([new V332ShortHeadersOverShortValues(), new V333ColumnWidthsLeftToAuto(), new V334TwoWideColumnsGetALimit(), new V348TemplateCopiesFollowTheirTemplate()] as $step) {
            $this->apply($step);
        }

        $now = self::fixture(self::AT_V347);
        $unnoted = [];
        foreach ($this->rows() as $row) {
            $record = PresetSource::stored($row['source_json'])?->templateRecord;
            $form = $now[$row['kind'] . '/' . ($record->template ?? '')] ?? null;
            $file = $form === null ? '' : TemplateRecord::fingerprintOf($form['config'], $form['description'], $form['name']);
            // A copy at an older form records itself, so the follow gives it the present form, and one at
            // the present form records the template file, so the follow leaves it as it is.
            if ($record === null || !in_array($record->templateFingerprint, [$record->savedFingerprint, $file], true)) {
                $unnoted[] = $row['kind'] . ' ' . $row['name'];
            }
        }
        self::assertSame([], $unnoted);
        self::assertCount(count($then) + count($later), $this->rows());
    }

    /**
     * A copy with one width changed, one with a description of the person's own, one whose source says
     * it was changed, a renamed copy, and a preset a person made under a template's name keep what they
     * hold, byte for byte.
     */
    public function testAPersonsPresetsStayAsTheyAre(): void
    {
        $audio = self::fixture(self::AT_V347)['column/audio-review'];
        $changed = array_map(Cast::toStringKeyedArray(...), Cast::toList($audio['config']));
        $changed[2]['width'] = '91px';
        $this->import('column', 'Audio Review', $changed, $audio['description']);
        $languages = self::fixture(self::AT_V347)['column/languages-overview'];
        $this->import('column', $languages['name'], $languages['config'], 'My own words.');
        $recent = self::fixture(self::AT_V347)['filter/recent-movies'];
        $this->import('filter', $recent['name'], $recent['config'], $recent['description']);
        $this->setSource('filter', $recent['name'], PresetSource::included(IncludedPresets::id('filter', 'recent-movies'))->changed()->json());
        $this->import('filter', 'My Recent Movies', $recent['config'], $recent['description']);
        $this->import('style', 'Yes and No Marks', ['styles' => []], '');
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply(new V348TemplateCopiesFollowTheirTemplate());

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    /**
     * A starter preset's record from before this version is kept in the new form while the starter holds
     * what it was saved with and its template's name, and is dropped from a renamed or a changed starter.
     */
    public function testAStarterRecordIsKeptInTheNewFormOrDropped(): void
    {
        $tracks = self::fixture(self::AT_V347)['column/media-tracks'];
        $movies = self::fixture(self::AT_V347)['column/movie-browser'];
        $episodes = self::fixture(self::AT_V347)['column/tv-episode-browser'];
        $this->import('column', $tracks['name'], $tracks['config'], $tracks['description']);
        $this->import('column', 'My Movies', $movies['config'], $movies['description']);
        $this->import('column', $episodes['name'], $episodes['config'], $episodes['description']);
        $this->setStarterSource('media-tracks', $tracks['name'], true);
        $this->setStarterSource('movie-browser', 'My Movies', true);
        $this->setStarterSource('tv-episode-browser', $episodes['name'], false);

        $this->apply(new V348TemplateCopiesFollowTheirTemplate());

        $kept = $this->decodedSource('column', $tracks['name']);
        self::assertArrayNotHasKey('starter', $kept);
        self::assertSame('media-tracks', PresetSource::stored($this->row('column', $tracks['name'])['source_json'])?->templateRecord?->template);
        foreach (['My Movies', $episodes['name']] as $name) {
            $dropped = $this->decodedSource('column', $name);
            self::assertArrayNotHasKey('starter', $dropped, $name);
            self::assertArrayNotHasKey('template', $dropped, $name);
            self::assertSame('included', $dropped['origin'] ?? null, $name);
        }
    }

    /** A fresh install has no preset to note, and a second run changes nothing more. */
    public function testAFreshInstallAndASecondRunChangeNothing(): void
    {
        $fresh = MigrationDatabaseSnapshot::read($this->db);
        $this->apply(new V348TemplateCopiesFollowTheirTemplate());
        self::assertSame($fresh, MigrationDatabaseSnapshot::read($this->db));

        foreach (self::fixture(self::AT_V347) as $id => $form) {
            $this->import(explode('/', $id)[0], $form['name'], $form['config'], $form['description']);
        }
        $this->apply(new V348TemplateCopiesFollowTheirTemplate());
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply(new V348TemplateCopiesFollowTheirTemplate());

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    public function testFailurePreservesThePreviousDatabase(): void
    {
        $now = self::fixture(self::AT_V347)['column/audio-review'];
        $this->import('column', $now['name'], $now['config'], $now['description']);
        $stored = $this->row('column', $now['name']);
        $db = new MigrationFailureConnection(':memory:');
        $db->exec("CREATE TABLE ui_presets (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, name TEXT NOT NULL, is_system INTEGER NOT NULL DEFAULT 0, config_json TEXT NOT NULL, description TEXT NOT NULL DEFAULT '', source_json TEXT NOT NULL DEFAULT '')");
        $statement = $db->prepare("INSERT INTO ui_presets (kind, name, config_json, description) VALUES ('column', :name, :config, :description)");
        self::assertNotFalse($statement);
        $statement->bindValue(':name', $now['name'], SQLITE3_TEXT);
        $statement->bindValue(':config', $stored['config_json'], SQLITE3_TEXT);
        $statement->bindValue(':description', $stored['description'], SQLITE3_TEXT);
        $statement->execute();
        $statement->close();
        $db->failNext('prepare', 'UPDATE ui_presets');
        $before = MigrationDatabaseSnapshot::read($db);

        $result = $this->runStep($db, new V348TemplateCopiesFollowTheirTemplate());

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

    /** @param array<array-key, mixed> $config */
    private function import(string $kind, string $name, array $config, string $description): void
    {
        $imported = $this->repo->importUserPresets([['type' => $kind, 'name' => $name, 'config' => $config, 'description' => $description]]);
        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame(1, $imported->getValue(), $kind . ' ' . $name);
    }

    private function setSource(string $kind, string $name, string $source): void
    {
        $statement = $this->db->prepare('UPDATE ui_presets SET source_json = :source WHERE kind = :kind AND name = :name');
        self::assertNotFalse($statement);
        $statement->bindValue(':source', $source, SQLITE3_TEXT);
        $statement->bindValue(':kind', $kind, SQLITE3_TEXT);
        $statement->bindValue(':name', $name, SQLITE3_TEXT);
        $statement->execute();
        $statement->close();
    }

    /** Gives a column preset the source a starter preset had before this version, saved as it is now or with another config. */
    private function setStarterSource(string $template, string $name, bool $unchanged): void
    {
        $row = $this->row('column', $name);
        $saved = $unchanged
            ? V348TemplateCopiesFollowTheirTemplate::fingerprint(['config' => Cast::toList(json_decode($row['config_json'], true)), 'description' => $row['description']])
            : str_repeat('c', 64);
        $source = PresetSource::included(IncludedPresets::id('column', $template))->toArray()
            + ['starter' => ['template' => $template, 'template_fingerprint' => str_repeat('a', 64), 'saved_fingerprint' => $saved]];
        $this->setSource('column', $name, (string) json_encode($source, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** @return array<string, mixed> */
    private function decodedSource(string $kind, string $name): array
    {
        return Cast::toStringKeyedArray(json_decode($this->row($kind, $name)['source_json'], true));
    }

    /** @return array{kind: string, name: string, description: string, config_json: string, source_json: string} */
    private function row(string $kind, string $name): array
    {
        $statement = $this->db->prepare('SELECT kind, name, description, config_json, source_json FROM ui_presets WHERE kind = :kind AND name = :name');
        self::assertNotFalse($statement);
        $statement->bindValue(':kind', $kind, SQLITE3_TEXT);
        $statement->bindValue(':name', $name, SQLITE3_TEXT);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        $statement->close();
        self::assertIsArray($row, $kind . ' ' . $name);

        return [
            'kind'        => Cast::toString($row['kind']),
            'name'        => Cast::toString($row['name']),
            'description' => Cast::toString($row['description']),
            'config_json' => Cast::toString($row['config_json']),
            'source_json' => Cast::toString($row['source_json']),
        ];
    }

    /** @return list<array{kind: string, name: string, source_json: string}> */
    private function rows(): array
    {
        $result = $this->db->query('SELECT kind, name, source_json FROM ui_presets WHERE is_system = 0 ORDER BY id');
        self::assertNotFalse($result);
        $rows = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = ['kind' => Cast::toString($row['kind']), 'name' => Cast::toString($row['name']), 'source_json' => Cast::toString($row['source_json'])];
        }
        $result->finalize();

        return $rows;
    }

    /** @return array<string, array{name: string, description: string, config: array<array-key, mixed>}> */
    private static function fixture(string $path): array
    {
        /** @var array<string, array{name: string, description: string, config: array<array-key, mixed>}> */
        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }
}
