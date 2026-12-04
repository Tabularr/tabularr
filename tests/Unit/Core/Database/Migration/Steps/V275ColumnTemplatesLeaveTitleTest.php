<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V275ColumnTemplatesLeaveTitle;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaTable\Presets\ColumnShowsFor;
use App\MediaTable\Presets\UiPresetRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;
use Tests\Support\MigrationStates;
use Tests\Support\ReadsFolders;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * V275 takes the Title column out of a column preset that holds exactly what an install saved from
 * a column template, and leaves every other column preset as it is.
 *
 * Each template's form at v274 is the template as it is shipped now with its Title column put back
 * as the second column, where every template had it, and it goes into the database through the
 * repository's own import, the path a new install and Templates take, so the text the step reads is
 * the text a real install stored. A copy of the first Movie Browser, as earlier updates left it with
 * two columns this version no longer knows dropped and two formats rewritten, takes the change too.
 * A preset with one change, a renamed one, and the two templates that keep their Title column keep
 * their text, and a second run changes nothing more.
 */
#[ReadsFolders('web/assets/templates/column')]
final class V275ColumnTemplatesLeaveTitleTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string DIR = __DIR__ . '/../../../../../../web/assets/templates/column/';

    /** The label each template gave its Title column, where it was not "Title". */
    private const array TITLE_LABELS = ['Episode Anomalies' => 'Series', 'Season Consistency' => 'Series', 'TV Episode Browser' => 'Series'];

    /**
     * The widths a template's columns had at v274 where the template has changed them since, because
     * a copy saved then holds the old width: each Size column below was 100 pixels until it became
     * 110 so that "1,023.99 MB" fits.
     */
    private const array WIDTHS_AT_V274 = [
        'Episode Anomalies'  => ['file.file_size' => '100px'],
        'Folder Review'      => ['file.file_size' => '100px'],
        'Movie Browser'      => ['file.file_size' => '100px'],
        'Music Browser'      => ['file.file_size' => '100px'],
        'Playback Summary'   => ['file.file_size' => '100px'],
        'Quality Review'     => ['file.file_size' => '100px'],
        'Season Consistency' => ['file.file_size' => '100px'],
        'Storage Review'     => ['file.file_size' => '100px'],
        'TV Episode Browser' => ['file.file_size' => '100px'],
    ];

    /**
     * Movie Browser as the template of 2026-07-11 saved it, after the updates since: its Year and
     * Codec columns named keys this version no longer knows, and its formats became `auto`.
     */
    private const array FIRST_MOVIE_BROWSER = [
        ['key' => 'file.filename', 'label' => 'Filename', 'format' => 'auto', 'width' => 'auto', 'pinned' => true, 'wrap' => false, 'enabled' => true],
        ['key' => 'title.title', 'label' => 'Title', 'format' => 'auto', 'width' => 'auto', 'pinned' => false, 'wrap' => false, 'enabled' => true],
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
        $config->method('getDbDir')->willReturn($this->createTemporaryDirectory('v275-presets'));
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

    public function testItTargetsTwoHundredSeventyFour(): void
    {
        self::assertSame(275, (new V275ColumnTemplatesLeaveTitle())->targetVersion());
    }

    public function testEveryUnchangedCopyOfATemplateLeavesOutTheTitleAndKeepsEveryOtherColumn(): void
    {
        $names = self::currentNames();
        $this->import(array_map(fn(string $name): array => ['type' => 'column', 'name' => $name, 'config' => self::formAtV274($name)], $names));

        $this->apply();

        foreach ($names as $name) {
            self::assertSame(self::shippedKeys($name), array_column($this->stored($name), 'key'), $name);
        }
    }

    public function testACopyOfAnEarlierVersionThatUpdatesChangedLeavesOutTheTitleToo(): void
    {
        $this->import([['type' => 'column', 'name' => 'Movie Browser', 'config' => self::FIRST_MOVIE_BROWSER]]);

        $this->apply();

        $expected = self::FIRST_MOVIE_BROWSER;
        array_splice($expected, 1, 1);
        self::assertSame(array_column($expected, 'key'), array_column($this->stored('Movie Browser'), 'key'));
        self::assertSame('datetime', $this->stored('Movie Browser')[4]['format'] ?? null, 'every other column keeps its settings');
    }

    public function testTheShippedFormsAreTheTemplatesThatShowedTheTitle(): void
    {
        $leaving = [];
        $keeping = [];
        foreach (glob(self::DIR . '*.json') ?: [] as $path) {
            $template = self::template($path);
            $name = Cast::toString($template['name']);
            if (in_array(basename($path), ['metadata-compare.json', 'plex-metadata-provider.json'], true)) {
                $keeping[] = $name;
            } elseif (!in_array('title.title', array_column((array) ($template['config'] ?? []), 'key'), true) && isset(V275ColumnTemplatesLeaveTitle::SHIPPED_FORMS[$name])) {
                $leaving[] = $name;
            }
        }

        self::assertCount(21, $leaving, 'every template that left out the Title column has its shipped forms');
        self::assertSame([], array_intersect($keeping, array_keys(V275ColumnTemplatesLeaveTitle::SHIPPED_FORMS)));
    }

    public function testACopyWithOneChangeARenamedCopyAndTheTemplatesThatKeepTheTitleStay(): void
    {
        $wider = self::formAtV274('Audio Review');
        $wider[2]['width'] = '120px';
        $this->import([
            ['type' => 'column', 'name' => 'Audio Review', 'config' => $wider],
            ['type' => 'column', 'name' => 'My Audio', 'config' => self::formAtV274('Audio Review')],
            ['type' => 'column', 'name' => 'Metadata Compare', 'config' => self::columns(self::template(self::DIR . 'metadata-compare.json'))],
            ['type' => 'column', 'name' => 'Tabularr Metadata Provider', 'config' => self::columns(self::template(self::DIR . 'plex-metadata-provider.json'))],
        ]);
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply();

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    public function testASecondRunChangesNothing(): void
    {
        $this->import([['type' => 'column', 'name' => 'Movie Browser', 'config' => self::formAtV274('Movie Browser')]]);
        $this->apply();
        $before = MigrationDatabaseSnapshot::read($this->db);

        $this->apply();

        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    public function testFailurePreservesThePreviousDatabase(): void
    {
        $this->import([['type' => 'column', 'name' => 'Quality Review', 'config' => self::formAtV274('Quality Review')]]);
        $stored = Cast::toString($this->db->querySingle("SELECT config_json FROM ui_presets WHERE kind = 'column' AND name = 'Quality Review'"));
        $db = new MigrationFailureConnection(':memory:');
        $db->exec("CREATE TABLE ui_presets (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, name TEXT NOT NULL, config_json TEXT NOT NULL, updated_at TEXT NOT NULL DEFAULT '2026-11-25 10:00:00')");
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

        return (new V275ColumnTemplatesLeaveTitle())->apply($db, new SchemaDdlOperations($main, $logger), $logger);
    }

    /** @param list<array<string, mixed>> $rows */
    private function import(array $rows): void
    {
        $imported = $this->repo->importUserPresets($rows);
        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame(count($rows), $imported->getValue());
    }

    /** @return list<array<string, mixed>> */
    private function stored(string $name): array
    {
        $statement = $this->db->prepare("SELECT config_json FROM ui_presets WHERE kind = 'column' AND name = :name");
        self::assertNotFalse($statement);
        $statement->bindValue(':name', $name, SQLITE3_TEXT);
        $row = $statement->execute();
        self::assertNotFalse($row);
        $config = $row->fetchArray(SQLITE3_ASSOC);
        $statement->close();
        self::assertIsArray($config, $name);
        /** @var list<array<string, mixed>> */
        return json_decode(Cast::toString($config['config_json']), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The columns a template had at v274: the shipped columns with the Title column second, without
     * the marks of video and music columns, which the templates took on later, and with the widths
     * of WIDTHS_AT_V274.
     *
     * @return list<array<string, mixed>>
     */
    private static function formAtV274(string $name): array
    {
        $columns = array_map(
            static function (array $column) use ($name): array {
                $width = self::WIDTHS_AT_V274[$name][Cast::toString($column['key'] ?? '')] ?? null;

                return array_diff_key($width === null ? $column : ['width' => $width] + $column, [ColumnShowsFor::KEY => true]);
            },
            self::columns(self::byName($name)),
        );
        array_splice($columns, 1, 0, [[
            'key' => 'title.title', 'label' => self::TITLE_LABELS[$name] ?? 'Title', 'width' => 'auto', 'format' => 'auto',
            'pinned' => false, 'wrap' => false, 'enabled' => true,
        ]]);

        return $columns;
    }

    /** @return list<string> The names of the 21 templates as they ship now. */
    private static function currentNames(): array
    {
        $names = [];
        foreach (glob(self::DIR . '*.json') ?: [] as $path) {
            $name = Cast::toString(self::template($path)['name']);
            if (isset(V275ColumnTemplatesLeaveTitle::SHIPPED_FORMS[$name])) {
                $names[] = $name;
            }
        }
        self::assertCount(21, $names);

        return $names;
    }

    /** @return list<string> */
    private static function shippedKeys(string $name): array
    {
        return array_map(static fn(array $column): string => Cast::toString($column['key'] ?? ''), self::columns(self::byName($name)));
    }

    /** @return array<string, mixed> */
    private static function byName(string $name): array
    {
        foreach (glob(self::DIR . '*.json') ?: [] as $path) {
            $template = self::template($path);
            if (($template['name'] ?? null) === $name) {
                return $template;
            }
        }
        self::fail('No column template is named ' . $name);
    }

    /** @return array<string, mixed> */
    private static function template(string $path): array
    {
        /** @var array<string, mixed> */
        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $template
     * @return list<array<string, mixed>>
     */
    private static function columns(array $template): array
    {
        /** @var list<array<string, mixed>> */
        return array_values(array_filter(
            (array) ($template['config'] ?? []),
            static fn(mixed $column): bool => is_array($column) && ($column['key'] ?? null) !== 'title.title' || in_array($template['name'] ?? '', ['Metadata Compare', 'Tabularr Metadata Provider'], true),
        ));
    }
}
